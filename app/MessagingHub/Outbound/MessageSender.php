<?php

namespace App\MessagingHub\Outbound;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\SenderType;
use App\MessagingHub\Contracts\ApprovedTemplateResolver;
use App\MessagingHub\WhatsApp\Contracts\SendsWithContext;
use App\MessagingHub\WhatsApp\Contracts\WhatsAppProvider;
use App\MessagingHub\WhatsApp\Data\SendResult;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Message;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Punto único de salida de mensajes de WhatsApp. Registra cada mensaje, evita duplicados mediante
 * claves de idempotencia y delega el envío al proveedor activo.
 */
class MessageSender
{
    public function __construct(
        private WhatsAppManager $whatsapp,
        private ApprovedTemplateResolver $templates,
    ) {}

    /**
     * Crea el mensaje y lo encola. Si ya existe un mensaje con la misma clave de idempotencia, lo devuelve sin duplicarlo.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function queue(string $phone, string $body, SenderType $sender, array $attributes = [], ?string $idempotencyKey = null): Message
    {
        $message = $this->create($phone, $body, $sender, $attributes, $idempotencyKey);

        if ($message->wasRecentlyCreated) {
            $this->enqueue($message);
        }

        return $message;
    }

    public function enqueue(Message $message): void
    {
        $message->update(['status' => MessageStatus::Queued]);
        SendWhatsAppMessageJob::dispatch($message->id)->onQueue('whatsapp');
    }

    /**
     * Envío inmediato (respuestas del bot y de asesores dentro de una conversación).
     * Registra además la entrada en la línea de tiempo de la conversación.
     */
    public function replyInConversation(Conversation $conversation, string $body, SenderType $sender, ?User $user = null, array $attributes = []): Message
    {
        $message = $this->create($conversation->phone, $body, $sender, array_merge([
            'customer_id' => $conversation->customer_id,
            'conversation_id' => $conversation->id,
            'user_id' => $user?->id,
            // Las conversaciones del simulador nunca se envían por un proveedor real.
            'provider' => $conversation->is_simulated ? 'simulator' : $this->whatsapp->activeName(),
        ], $attributes));

        ConversationMessage::create([
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'type' => 'message',
            'sender_type' => $sender,
            'user_id' => $user?->id,
            'body' => $body,
        ]);

        $conversation->forceFill([
            'last_message_at' => now(),
            'last_message_preview' => Str::limit($body, 120),
        ])->save();

        return $this->deliver($message);
    }

    /** @param array<string, mixed> $attributes */
    public function create(string $phone, string $body, SenderType $sender, array $attributes = [], ?string $idempotencyKey = null): Message
    {
        $data = array_merge([
            'direction' => MessageDirection::Outbound,
            'sender_type' => $sender,
            'phone' => Phone::normalize($phone) ?? $phone,
            'body' => $body,
            'provider' => $this->whatsapp->activeName(),
            'status' => MessageStatus::Pending,
            'idempotency_key' => $idempotencyKey,
        ], $attributes);

        if ($idempotencyKey === null) {
            return Message::create($data);
        }

        try {
            return Message::firstOrCreate(['idempotency_key' => $idempotencyKey], $data);
        } catch (UniqueConstraintViolationException) {
            return Message::where('idempotency_key', $idempotencyKey)->firstOrFail();
        }
    }

    /**
     * Entrega el mensaje al proveedor. Seguro ante reintentos: un mensaje ya enviado no se vuelve a enviar.
     */
    public function deliver(Message $message): Message
    {
        $lock = Cache::lock('whatsapp:message:'.$message->id, 60);
        if (! $lock->get()) {
            return $message;
        }

        try {
            $message->refresh();
            if (! in_array($message->status, [MessageStatus::Pending, MessageStatus::Queued], true) || $message->provider_message_id) {
                return $message;
            }

            $provider = $this->whatsapp->provider($message->provider);
            $message->increment('attempts');

            try {
                $result = $this->dispatchToProvider($message, $provider);
            } catch (Throwable $e) {
                report($e);
                $result = SendResult::failed('EXCEPTION', Str::limit($e->getMessage(), 450), retryable: true);
            }

            $this->applyResult($message, $result);

            return $message;
        } finally {
            $lock->release();
        }
    }

    public function applyResult(Message $message, SendResult $result): void
    {
        if ($result->success) {
            $message->forceFill([
                'status' => $result->status,
                'provider_message_id' => $result->providerMessageId,
                'sent_at' => now(),
                'delivered_at' => in_array($result->status, [MessageStatus::Delivered, MessageStatus::Read], true) ? now() : null,
                'error_code' => null,
                'error_message' => null,
            ])->save();

            return;
        }

        $message->forceFill([
            'status' => $result->retryable ? $message->status : MessageStatus::Failed,
            'error_code' => $result->errorCode,
            'error_message' => Str::limit((string) $result->errorMessage, 490),
            'failed_at' => $result->retryable ? null : now(),
            'meta' => array_merge($message->meta ?? [], ['retryable' => $result->retryable]),
        ])->save();
    }

    public function markFailed(Message $message, string $reason): void
    {
        $message->forceFill([
            'status' => MessageStatus::Failed,
            'failed_at' => now(),
            'error_message' => $message->error_message ?? $reason,
        ])->save();
    }

    /**
     * Fuera de la ventana de 24 h, WhatsApp solo permite plantillas aprobadas. Si el sistema de negocio indica que el
     * mensaje corresponde a una plantilla aprobada en el proveedor (nombre en Meta o Content SID en Twilio), se envía
     * como plantilla con los valores de sus variables ({{1}}, {{2}}…).
     */
    private function dispatchToProvider(Message $message, WhatsAppProvider $provider): SendResult
    {
        // El hub recibe el mensaje completo y decide él si corresponde usar la plantilla (ventana de 24 h).
        if ($provider instanceof SendsWithContext) {
            return $provider->sendMessage($message, $this->templates->resolve($message, $provider->name()));
        }

        $message->loadMissing('conversation');
        $insideWindow = $message->conversation?->withinServiceWindow() ?? false;

        if (! $provider->isSimulation() && ! $insideWindow) {
            $template = $this->templates->resolve($message, $provider->name());
            if ($template) {
                return $provider->sendTemplate($message->phone, $template->name, $template->language, $template->parameters, $message->body);
            }
        }

        return $provider->sendText($message->phone, $message->body);
    }
}
