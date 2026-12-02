<?php

namespace App\MessagingHub\Conversations;

use App\Enums\ChatbotState;
use App\Enums\ConversationStatus;
use App\Enums\SenderType;
use App\MessagingHub\Contracts\MessageRenderer;
use App\MessagingHub\Contracts\UpstreamConversations;
use App\MessagingHub\Outbound\MessageSender;
use App\MessagingHub\Support\BusinessHours;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Models\ChatbotSession;
use App\Models\Conversation;
use App\Models\ConversationAssignment;
use App\Models\ConversationMessage;
use App\Models\Message;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\ActivityLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Operaciones sobre conversaciones: transferencia a asesor, asignación, respuesta manual, devolución al bot y cierre.
 */
class ConversationService
{
    public function __construct(
        private MessageSender $sender,
        private NotificationService $notifications,
        private MessageRenderer $renderer,
        private WhatsAppManager $whatsapp,
        private UpstreamConversations $upstream,
    ) {}

    /**
     * El cliente pidió hablar con una persona: el bot deja de responder y se alerta al equipo.
     * $notifyCustomer = false cuando el hub ya le respondió al cliente (solo se registra y se alerta).
     */
    public function requestAgent(Conversation $conversation, string $reason = 'El cliente solicitó hablar con un asesor', bool $notifyCustomer = true): void
    {
        if (in_array($conversation->status, [ConversationStatus::PendingAgent, ConversationStatus::Assigned, ConversationStatus::InProgress], true)) {
            return;
        }

        DB::transaction(function () use ($conversation, $reason) {
            $conversation->forceFill(['status' => ConversationStatus::PendingAgent, 'agent_requested_at' => now(), 'assigned_to' => null])->save();
            $this->logAssignment($conversation, 'agent_requested', null, null, $reason);
            $this->event($conversation, '🙋 '.$reason.'. El bot dejó de responder.');
            ChatbotSession::where('conversation_id', $conversation->id)->update(['state' => ChatbotState::Idle, 'pending_intent' => null]);
        });

        $open = BusinessHours::isOpen();
        if ($notifyCustomer) {
            $message = $open ? setting('chatbot.agent_transfer_message') : setting('chatbot.out_of_hours_message');
            $this->sender->replyInConversation($conversation, $this->renderer->render((string) $message, $conversation->customer_id), SenderType::Bot);
        }

        // La notificación no incluye información financiera.
        $this->notifications->toPermission('conversations.attend', new SystemNotification(
            'agent_requested',
            'Cliente solicita un asesor',
            $conversation->displayName().' está esperando atención'.($open ? '.' : ' (fuera de horario).'),
            'headset', 'red', route('conversations.index', ['c' => $conversation->id]),
        ));
    }

    public function take(Conversation $conversation, User $user): void
    {
        $this->assign($conversation, $user, $user, 'taken');
    }

    public function assign(Conversation $conversation, User $agent, User $by, string $action = 'assigned'): void
    {
        if (! $agent->can('conversations.attend')) {
            throw new RuntimeException('El usuario seleccionado no tiene permiso para atender conversaciones.');
        }

        DB::transaction(function () use ($conversation, $agent, $by, $action) {
            $conversation->forceFill([
                'status' => $action === 'taken' ? ConversationStatus::InProgress : ConversationStatus::Assigned,
                'assigned_to' => $agent->id,
                'closed_at' => null,
                'unread_count' => $action === 'taken' ? 0 : $conversation->unread_count,
            ])->save();
            $this->logAssignment($conversation, $action, $agent, $by);
            $this->event($conversation, $action === 'taken' ? "👤 {$agent->name} tomó la conversación." : "👤 {$by->name} asignó la conversación a {$agent->name}.");
        });

        ActivityLogger::log('conversation.'.$action, ($action === 'taken' ? "{$agent->name} tomó" : "{$by->name} asignó a {$agent->name}").' la conversación con '.$conversation->displayName(), $conversation, [], $by->id);
        $this->upstream->taken($conversation, $agent);

        if ($action !== 'taken') {
            $this->notifications->toUser($agent, new SystemNotification(
                'conversation_assigned', 'Nueva conversación asignada',
                "{$by->name} te asignó la conversación con {$conversation->displayName()}.",
                'messages-square', 'indigo', route('conversations.index', ['c' => $conversation->id]),
            ));
        }
    }

    /** Respuesta manual de un asesor. */
    public function sendAgentMessage(Conversation $conversation, User $agent, string $body): Message
    {
        $provider = $this->whatsapp->provider($conversation->is_simulated ? 'simulator' : null);
        if (! $provider->isSimulation() && ! $conversation->withinServiceWindow()) {
            throw new RuntimeException('Han pasado más de 24 horas desde el último mensaje del cliente. WhatsApp solo permite enviar una plantilla aprobada fuera de la ventana de atención.');
        }

        if (in_array($conversation->status, [ConversationStatus::Bot, ConversationStatus::PendingAgent, ConversationStatus::Assigned, ConversationStatus::Closed], true)) {
            // Al responder, el asesor queda a cargo de la conversación.
            if ($conversation->assigned_to !== $agent->id || $conversation->status !== ConversationStatus::Assigned) {
                $this->logAssignment($conversation, 'taken', $agent, $agent);
                $this->event($conversation, "👤 {$agent->name} está atendiendo la conversación.");
            }
            $conversation->forceFill(['status' => ConversationStatus::InProgress, 'assigned_to' => $agent->id, 'closed_at' => null])->save();
        }

        $conversation->forceFill(['unread_count' => 0])->save();

        return $this->sender->replyInConversation($conversation, $body, SenderType::Agent, $agent);
    }

    public function addNote(Conversation $conversation, User $user, string $body): void
    {
        ConversationMessage::create([
            'conversation_id' => $conversation->id,
            'type' => 'note',
            'sender_type' => SenderType::Agent,
            'user_id' => $user->id,
            'body' => $body,
        ]);
    }

    /** El asesor devuelve la conversación al bot. */
    public function returnToBot(Conversation $conversation, User $user, bool $notifyCustomer = true): void
    {
        DB::transaction(function () use ($conversation, $user) {
            $conversation->forceFill(['status' => ConversationStatus::Bot, 'assigned_to' => null, 'agent_requested_at' => null, 'closed_at' => null])->save();
            $this->logAssignment($conversation, 'returned_to_bot', null, $user);
            $this->event($conversation, "🤖 {$user->name} devolvió la conversación al bot.");
            ChatbotSession::where('conversation_id', $conversation->id)->update(['state' => ChatbotState::Idle, 'pending_intent' => null]);
        });

        // Con el hub, su bot retoma la conversación y es él quien le escribe al cliente.
        $handledUpstream = $this->upstream->returnedToBot($conversation, $user, $notifyCustomer);
        if ($notifyCustomer && ! $handledUpstream) {
            $this->sender->replyInConversation($conversation, (string) setting('chatbot.returned_to_bot_message'), SenderType::Bot);
        }
    }

    public function close(Conversation $conversation, User $user): void
    {
        DB::transaction(function () use ($conversation, $user) {
            $conversation->forceFill(['status' => ConversationStatus::Closed, 'closed_at' => now(), 'unread_count' => 0])->save();
            $this->logAssignment($conversation, 'closed', $conversation->assignee()->first(), $user);
            $this->event($conversation, "✅ {$user->name} cerró la conversación.");
            ChatbotSession::where('conversation_id', $conversation->id)->update([
                'state' => ChatbotState::Idle, 'pending_intent' => null, 'customer_id' => null, 'verified_at' => null, 'verification_expires_at' => null,
            ]);
        });

        $this->upstream->closed($conversation, $user);
    }

    public function reopen(Conversation $conversation, ?User $user = null): void
    {
        $conversation->forceFill(['status' => ConversationStatus::Bot, 'closed_at' => null, 'assigned_to' => null])->save();
        $this->logAssignment($conversation, 'reopened', null, $user);
        $this->event($conversation, '↩️ La conversación se reabrió'.($user ? " ({$user->name})." : ' por un nuevo mensaje del cliente.'));
    }

    public function event(Conversation $conversation, string $body): void
    {
        ConversationMessage::create([
            'conversation_id' => $conversation->id,
            'type' => 'event',
            'sender_type' => SenderType::System,
            'body' => $body,
        ]);
    }

    /** Historial de asignación: agent_requested | taken | assigned | returned_to_bot | closed | reopened */
    public function logAssignment(Conversation $conversation, string $action, ?User $agent, ?User $by, ?string $notes = null): void
    {
        ConversationAssignment::create([
            'conversation_id' => $conversation->id,
            'user_id' => $agent?->id,
            'performed_by' => $by?->id,
            'action' => $action,
            'notes' => $notes,
        ]);
    }
}
