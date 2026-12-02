<?php

namespace App\Integrations\MessagingHub;

use App\Enums\ConversationStatus;
use App\Enums\SenderType;
use App\Enums\TemplateCategory;
use App\MessagingHub\Conversations\ConversationService;
use App\MessagingHub\Outbound\MessageSender;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\ActivityLogger;
use RuntimeException;

/**
 * Mensaje individual iniciado por un usuario desde la ficha del cliente (no masivo).
 * Las reglas del CRM (número válido, consentimiento de promociones, plantilla aprobada) se validan aquí;
 * el envío y la conversación los maneja el módulo de mensajería.
 * Fase 2: POST /v1/messages + asignación de la conversación en el hub.
 */
class DirectMessageService
{
    public function __construct(
        private ConversationService $conversations,
        private MessageSender $sender,
        private WhatsAppManager $whatsapp,
    ) {}

    /** @throws RuntimeException si no se puede enviar según las reglas de comunicación o del proveedor */
    public function send(Customer $customer, User $user, string $body, ?MessageTemplate $template = null, bool $assignToMe = true): Message
    {
        if (! $customer->whatsapp_number) {
            throw new RuntimeException('El cliente no tiene un número de WhatsApp válido.');
        }
        if ($template?->category === TemplateCategory::Promotion && ! $customer->canReceivePromotions()) {
            throw new RuntimeException('El cliente no autorizó recibir promociones (o solicitó la baja). No se puede enviar una plantilla promocional.');
        }

        $conversation = Conversation::firstOrCreate(
            ['phone' => $customer->whatsapp_number],
            ['customer_id' => $customer->id, 'provider' => $this->whatsapp->activeName(), 'status' => ConversationStatus::Bot, 'is_simulated' => false],
        );
        if ($conversation->customer_id === null) {
            $conversation->forceFill(['customer_id' => $customer->id])->save();
        }

        // Fuera de la ventana de 24 h, WhatsApp (Meta) solo admite plantillas aprobadas.
        $provider = $this->whatsapp->provider($conversation->is_simulated ? 'simulator' : null);
        if (! $provider->isSimulation() && ! $conversation->withinServiceWindow() && ! $template?->approvedIdFor($provider->name())) {
            $where = $provider->name() === 'twilio' ? 'su Content SID de Twilio' : 'su nombre aprobado en Meta';
            throw new RuntimeException("El cliente no ha escrito en las últimas 24 horas. WhatsApp solo permite iniciar la conversación con una plantilla aprobada: elige una plantilla marcada con ✓ (configura {$where} en Plantillas › Editar).");
        }

        // Evita envíos duplicados por doble clic o reintentos.
        $duplicate = Message::query()->where('conversation_id', $conversation->id)->where('sender_type', SenderType::Agent)
            ->where('body', $body)->where('created_at', '>=', now()->subMinute())->exists();
        if ($duplicate) {
            throw new RuntimeException('Este mismo mensaje ya se envió a este cliente hace menos de un minuto.');
        }

        if ($conversation->status === ConversationStatus::Closed) {
            $this->conversations->reopen($conversation, $user);
        }
        if ($assignToMe && $conversation->assigned_to !== $user->id) {
            $conversation->forceFill(['status' => ConversationStatus::InProgress, 'assigned_to' => $user->id, 'closed_at' => null])->save();
            $this->conversations->logAssignment($conversation, 'taken', $user, $user, 'Mensaje directo desde la ficha del cliente');
            $this->conversations->event($conversation, "👤 {$user->name} inició un mensaje directo desde la ficha del cliente.");
        }

        $message = $this->sender->replyInConversation($conversation, $body, SenderType::Agent, $user, [
            'message_template_id' => $template?->id,
            'meta' => ['direct' => true],
        ]);

        ActivityLogger::log('message.direct', "Envió un mensaje directo a {$customer->full_name}".($template ? " (plantilla “{$template->name}”)" : ''), $customer, ['message_id' => $message->id]);

        return $message;
    }
}
