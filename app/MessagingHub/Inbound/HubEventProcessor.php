<?php

namespace App\MessagingHub\Inbound;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\SenderType;
use App\MessagingHub\Contracts\ContactDirectory;
use App\MessagingHub\Conversations\ConversationService;
use App\MessagingHub\Events\ContactOptedOut;
use App\MessagingHub\WhatsApp\Data\StatusUpdate;
use App\MessagingHub\WhatsApp\Providers\HubProvider;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Message;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\NotificationService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Eventos del hub de mensajería (POST /api/hub/webhook). Con el proveedor "hub", el hub atiende a los clientes y su bot
 * responde; aquí se mantiene la copia local de conversaciones y mensajes para la bandeja, la ficha del cliente,
 * las campañas y los reportes. El bot local NO responde estas conversaciones.
 *
 * Cada evento es idempotente (el hub reintenta si no recibe 2xx).
 */
class HubEventProcessor
{
    public function __construct(
        private ConversationService $conversations,
        private StatusUpdateService $statuses,
        private NotificationService $notifications,
        private ContactDirectory $contacts,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(string $event, array $data): void
    {
        match ($event) {
            'message.received' => $this->received($data),
            'message.sent' => $this->sent($data),
            'message.status' => $this->status($data),
            'conversation.handoff_requested' => $this->handoff($data),
            'contact.opted_out' => $this->optedOut($data),
            default => null, // eventos que esta versión no usa
        };
    }

    /** Mensaje de un cliente. */
    private function received(array $data): void
    {
        $hubMessage = (array) ($data['message'] ?? []);
        $providerId = HubProvider::ID_PREFIX.($hubMessage['id'] ?? '');
        $phone = Phone::normalize((string) ($hubMessage['phone'] ?? ''));
        if (! isset($hubMessage['id']) || ! $phone || Message::where('provider_message_id', $providerId)->exists()) {
            return;
        }

        [$conversation, $isNew] = DB::transaction(function () use ($data, $hubMessage, $providerId, $phone) {
            [$conversation, $isNew] = $this->mirrorConversation($phone, (array) ($data['conversation'] ?? []), $hubMessage, inbound: true);

            $message = Message::create([
                'customer_id' => $conversation->customer_id,
                'conversation_id' => $conversation->id,
                'direction' => MessageDirection::Inbound,
                'sender_type' => SenderType::Customer,
                'phone' => $phone,
                'body' => (string) ($hubMessage['body'] ?? ''),
                'provider' => 'hub',
                'provider_message_id' => $providerId,
                'status' => MessageStatus::Received,
            ]);
            ConversationMessage::create([
                'conversation_id' => $conversation->id, 'message_id' => $message->id, 'type' => 'message',
                'sender_type' => SenderType::Customer, 'body' => $message->body,
            ]);

            return [$conversation, $isNew];
        });

        if ($isNew) {
            $this->notifications->toPermission('conversations.attend', new SystemNotification(
                'new_conversation', 'Nueva conversación de WhatsApp',
                'Nueva conversación con '.$conversation->displayName().'.',
                'message-circle', 'blue', route('conversations.index', ['c' => $conversation->id]),
            ));
        }
    }

    /** Respuesta que envió el hub (su bot o un aviso del sistema). */
    private function sent(array $data): void
    {
        $hubMessage = (array) ($data['message'] ?? []);
        $providerId = HubProvider::ID_PREFIX.($hubMessage['id'] ?? '');
        $phone = Phone::normalize((string) ($hubMessage['phone'] ?? ''));
        if (! isset($hubMessage['id']) || ! $phone || Message::where('provider_message_id', $providerId)->exists()) {
            return;
        }

        DB::transaction(function () use ($data, $hubMessage, $providerId, $phone) {
            [$conversation] = $this->mirrorConversation($phone, (array) ($data['conversation'] ?? []), $hubMessage, inbound: false);
            $sender = SenderType::tryFrom((string) ($hubMessage['sender_type'] ?? '')) ?? SenderType::Bot;
            $status = MessageStatus::tryFrom((string) ($hubMessage['status'] ?? '')) ?? MessageStatus::Sent;

            $message = Message::create([
                'customer_id' => $conversation->customer_id,
                'conversation_id' => $conversation->id,
                'direction' => MessageDirection::Outbound,
                'sender_type' => $sender,
                'phone' => $phone,
                'body' => (string) ($hubMessage['body'] ?? ''),
                'provider' => 'hub',
                'provider_message_id' => $providerId,
                'status' => $status,
                'sent_at' => $status !== MessageStatus::Failed ? now() : null,
                'delivered_at' => in_array($status, [MessageStatus::Delivered, MessageStatus::Read], true) ? now() : null,
                'failed_at' => $status === MessageStatus::Failed ? now() : null,
                'error_message' => $hubMessage['error_message'] ?? null,
            ]);
            ConversationMessage::create([
                'conversation_id' => $conversation->id, 'message_id' => $message->id, 'type' => 'message',
                'sender_type' => $sender, 'body' => $message->body,
            ]);
        });
    }

    /** Estado de un mensaje que el CRM envió por el hub (campañas, mensajes directos, asesores). */
    private function status(array $data): void
    {
        $hubMessage = (array) ($data['message'] ?? []);
        $status = MessageStatus::tryFrom((string) ($hubMessage['status'] ?? ''));
        if (! isset($hubMessage['id']) || ! in_array($status, [MessageStatus::Sent, MessageStatus::Delivered, MessageStatus::Read, MessageStatus::Failed], true)) {
            return;
        }

        $this->statuses->apply(new StatusUpdate(
            providerMessageId: HubProvider::ID_PREFIX.$hubMessage['id'],
            status: $status,
            occurredAt: CarbonImmutable::now(),
            errorCode: $hubMessage['error_code'] ?? null,
            errorMessage: $hubMessage['error_message'] ?? null,
        ));
    }

    /** El cliente pidió un asesor: el hub ya le respondió; aquí se marca la conversación y se alerta al equipo. */
    private function handoff(array $data): void
    {
        $hubConversation = (array) ($data['conversation'] ?? []);
        $phone = Phone::normalize((string) ($hubConversation['phone'] ?? ''));
        if (! $phone) {
            return;
        }

        $conversation = DB::transaction(fn () => $this->mirrorConversation($phone, $hubConversation, [], inbound: false, syncStatus: false)[0]);
        $this->conversations->requestAgent($conversation, (string) ($data['reason'] ?? 'El cliente solicitó hablar con un asesor'), notifyCustomer: false);
    }

    private function optedOut(array $data): void
    {
        $phone = Phone::normalize((string) ($data['phone'] ?? ''));
        if (! $phone) {
            return;
        }

        $conversation = Conversation::where('phone', $phone)->first();
        $ref = $data['contact_ref'] ?? null;
        $contactId = $conversation?->customer_id
            ?? (is_numeric($ref) ? (int) $ref : null)
            ?? $this->contacts->findByPhone($phone);

        ContactOptedOut::dispatch($phone, $contactId);
        if ($conversation) {
            $this->conversations->event($conversation, '🚫 El cliente solicitó la baja de mensajes masivos.');
        }
    }

    /**
     * Crea o actualiza la conversación local con los datos del hub.
     * El hub decide si atiende el bot o espera un asesor; qué usuario la atiende lo decide la bandeja del CRM.
     *
     * @param  array<string, mixed>  $hubConversation
     * @param  array<string, mixed>  $hubMessage
     * @return array{0: Conversation, 1: bool}
     */
    private function mirrorConversation(string $phone, array $hubConversation, array $hubMessage, bool $inbound, bool $syncStatus = true): array
    {
        $conversation = Conversation::lockForUpdate()->firstOrNew(['phone' => $phone]);
        $isNew = ! $conversation->exists;

        if ($isNew) {
            $conversation->fill(['status' => ConversationStatus::Bot, 'is_simulated' => false]);
        }
        if ($syncStatus) {
            $this->applyHubStatus($conversation, ConversationStatus::tryFrom((string) ($hubConversation['status'] ?? '')), $hubConversation);
        }

        $body = (string) ($hubMessage['body'] ?? '');
        $conversation->fill(array_filter([
            'provider' => 'hub',
            'hub_conversation_id' => $hubConversation['id'] ?? $conversation->hub_conversation_id,
            'customer_id' => $conversation->customer_id ?? $this->contacts->findByPhone($phone),
            'contact_name' => ($hubConversation['contact_name'] ?? null) ?: $conversation->contact_name,
            'last_message_at' => $body !== '' ? now() : null,
            'last_message_preview' => $body !== '' ? Str::limit($body, 120) : null,
            'last_inbound_at' => $inbound ? now() : null,
            'unread_count' => $inbound ? $conversation->unread_count + 1 : null,
        ], fn ($value) => $value !== null))->save();

        return [$conversation, $isNew];
    }

    /** @param array<string, mixed> $hubConversation */
    private function applyHubStatus(Conversation $conversation, ?ConversationStatus $status, array $hubConversation): void
    {
        if ($status === null) {
            return;
        }

        if (in_array($status, [ConversationStatus::Assigned, ConversationStatus::InProgress], true)) {
            // Tomada en el hub (normalmente por un asesor de este CRM): se conserva la asignación local si ya existe.
            if (! in_array($conversation->status, [ConversationStatus::Assigned, ConversationStatus::InProgress], true)) {
                $ref = $hubConversation['assigned_agent']['ref'] ?? null;
                $conversation->status = ConversationStatus::InProgress;
                $conversation->assigned_to = is_numeric($ref) && User::whereKey((int) $ref)->exists() ? (int) $ref : null;
            }

            return;
        }

        $conversation->status = $status;
        $conversation->assigned_to = null;
        $conversation->closed_at = $status === ConversationStatus::Closed ? ($conversation->closed_at ?? now()) : null;
    }
}
