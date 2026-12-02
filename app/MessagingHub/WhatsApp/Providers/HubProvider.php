<?php

namespace App\MessagingHub\WhatsApp\Providers;

use App\Enums\MessageStatus;
use App\Enums\SenderType;
use App\MessagingHub\Data\ApprovedTemplate;
use App\MessagingHub\Hub\HubClient;
use App\MessagingHub\WhatsApp\Contracts\SendsWithContext;
use App\MessagingHub\WhatsApp\Contracts\WhatsAppProvider;
use App\MessagingHub\WhatsApp\Data\SendResult;
use App\MessagingHub\WhatsApp\Data\WebhookPayload;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hub de mensajería (API separada). Los envíos salen por POST /api/v1/messages del hub; el hub entrega por su número
 * (Meta/Twilio) y su bot atiende las conversaciones. Los eventos del hub llegan a POST /api/hub/webhook (HubWebhookController),
 * no a /api/webhooks/whatsapp/hub.
 */
class HubProvider implements SendsWithContext, WhatsAppProvider
{
    /** Prefijo del id de los mensajes del hub en messages.provider_message_id. */
    public const ID_PREFIX = 'hub_';

    public function __construct(private HubClient $hub) {}

    public function name(): string
    {
        return 'hub';
    }

    public function label(): string
    {
        return 'Hub de mensajería';
    }

    public function isSimulation(): bool
    {
        return false;
    }

    public function isConfigured(): bool
    {
        return $this->hub->isConfigured();
    }

    public function sendMessage(Message $message, ?ApprovedTemplate $template): SendResult
    {
        $message->loadMissing('user:id,name');

        $result = $this->send(array_filter([
            'to' => $message->phone,
            'text' => $message->body,
            'type' => $message->sender_type === SenderType::Campaign ? 'campaign' : 'direct',
            // Si el CRM reintenta, el hub devuelve el mismo mensaje en lugar de enviarlo dos veces.
            'idempotency_key' => 'crm-'.$message->id,
            'template' => $template ? ['name' => $template->name, 'language' => $template->language, 'parameters' => $template->parameters] : null,
            'contact_ref' => $message->customer_id ? (string) $message->customer_id : null,
            // Mensajes de una conversación (asesor, mensaje directo): quedan en la conversación del hub y el bot deja de responder.
            'record_in_conversation' => $message->conversation_id !== null,
            'agent' => $message->user ? ['ref' => (string) $message->user->id, 'name' => $message->user->name] : null,
            'metadata' => array_filter(['crm_message_id' => $message->id, 'campaign_id' => $message->campaign_id, 'customer_id' => $message->customer_id]),
        ], fn ($value) => $value !== null && $value !== false));

        // Conversación iniciada desde el CRM: se guarda su id en el hub para tomarla, devolverla al bot o cerrarla allá.
        $hubConversationId = $result->raw['data']['conversation_id'] ?? null;
        if ($result->success && $hubConversationId && $message->conversation_id) {
            Conversation::whereKey($message->conversation_id)->whereNull('hub_conversation_id')->update(['hub_conversation_id' => $hubConversationId]);
        }

        return $result;
    }

    public function sendText(string $to, string $body): SendResult
    {
        return $this->send(['to' => (string) Phone::normalize($to), 'text' => $body]);
    }

    public function sendTemplate(string $to, string $templateName, string $language, array $parameters = [], ?string $fallbackBody = null): SendResult
    {
        return $this->send([
            'to' => (string) Phone::normalize($to),
            'text' => $fallbackBody ?? $templateName,
            'template' => ['name' => $templateName, 'language' => $language ?: 'es', 'parameters' => array_values($parameters)],
        ]);
    }

    public function verificationChallenge(Request $request): ?Response
    {
        return null;
    }

    /** Los eventos del hub tienen su propia ruta (POST /api/hub/webhook). */
    public function validateWebhookSignature(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): WebhookPayload
    {
        return new WebhookPayload;
    }

    /** @param array<string, mixed> $payload */
    private function send(array $payload): SendResult
    {
        if (! $this->isConfigured()) {
            return SendResult::failed('NOT_CONFIGURED', 'El hub de mensajería no está configurado (faltan la URL o la llave de API).');
        }

        if ($channel = $this->hub->channel()) {
            $payload['channel'] = $channel;
        }

        try {
            $response = $this->hub->post('messages', $payload);
        } catch (ConnectionException $e) {
            return SendResult::failed('HUB_UNREACHABLE', 'No fue posible conectar con el hub: '.$e->getMessage(), retryable: true);
        }

        return $this->toResult($response);
    }

    private function toResult(HttpResponse $response): SendResult
    {
        $json = $response->json() ?? [];
        $data = $json['data'] ?? null;

        if ($response->successful() && isset($data['id'])) {
            $status = MessageStatus::tryFrom((string) ($data['status'] ?? '')) ?? MessageStatus::Queued;
            if ($status === MessageStatus::Failed) {
                return SendResult::failed((string) ($data['error_code'] ?? 'HUB_FAILED'), (string) ($data['error_message'] ?? 'El hub no pudo entregar el mensaje.'), raw: $json);
            }

            return SendResult::ok(self::ID_PREFIX.$data['id'], in_array($status, [MessageStatus::Pending, MessageStatus::Received], true) ? MessageStatus::Queued : $status, $json);
        }

        $code = (string) ($json['code'] ?? $response->status());
        $message = (string) ($json['message'] ?? 'Error desconocido del hub');
        Log::warning('Hub de mensajería: envío rechazado', ['status' => $response->status(), 'code' => $code, 'message' => $message]);

        // 429 y 5xx son temporales; 401/404/422 son de configuración o de reglas de WhatsApp.
        return SendResult::failed($code, $message, $response->status() === 429 || $response->serverError(), $json);
    }
}
