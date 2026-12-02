<?php

namespace App\MessagingHub\Bot;

use App\Enums\ChatbotState;
use App\Enums\SenderType;
use App\MessagingHub\Contracts\BotRole;
use App\MessagingHub\Contracts\MessageRenderer;
use App\MessagingHub\Conversations\ConversationService;
use App\MessagingHub\Data\VerificationOutcome;
use App\MessagingHub\Data\VerificationResult;
use App\MessagingHub\Outbound\MessageSender;
use App\Models\ChatbotFlow;
use App\Models\ChatbotSession;
use App\Models\Conversation;

/**
 * Motor del chatbot basado en reglas, común a todos los roles.
 *
 * El motor maneja la conversación: intenciones (tabla chatbot_flows), menú, transferencia a asesor, estado de la
 * verificación, intentos fallidos y bloqueo. El rol (BotRole) aporta lo que depende del negocio: qué consultas requieren
 * identidad, cómo se verifica y qué se responde.
 *
 * Seguridad: las intenciones protegidas solo se responden con identidad verificada. El id verificado lo guarda el motor
 * en la sesión y se lo entrega al rol; el contacto nunca puede elegir de quién consulta información.
 */
class ChatbotEngine
{
    public function __construct(
        private IntentDetector $detector,
        private MessageSender $sender,
        private MessageRenderer $renderer,
        private ConversationService $conversations,
        private BotRole $role,
    ) {}

    public function handle(Conversation $conversation, string $text): void
    {
        if (! setting('chatbot.enabled', true) || ! $conversation->isBotHandling()) {
            return;
        }

        $session = ChatbotSession::firstOrCreate(['conversation_id' => $conversation->id], ['state' => ChatbotState::Idle]);
        $session->forceFill(['last_interaction_at' => now()])->save();
        $this->expireVerification($session);

        $flow = $this->detector->detect($text);

        // Solicitar asesor siempre tiene prioridad, incluso a mitad de una verificación o con la sesión bloqueada.
        if ($flow?->intent === 'agent') {
            $this->conversations->requestAgent($conversation);

            return;
        }

        if ($session->isLocked()) {
            $this->reply($conversation, 'Por seguridad, la consulta de información está bloqueada temporalmente por varios intentos fallidos. Escribe *asesor* si necesitas ayuda de una persona.');

            return;
        }

        if (in_array($flow?->intent, ['menu', 'greeting'], true) && $session->state !== ChatbotState::Idle) {
            $session->forceFill(['state' => ChatbotState::Idle, 'pending_intent' => null])->save();
        }

        match ($session->state) {
            ChatbotState::AwaitingDui => $this->applyVerification($conversation, $session, $this->role->identity()->begin($conversation, $text)),
            ChatbotState::AwaitingSecondFactor => $this->handleSecondFactor($conversation, $session, $text),
            default => $this->handleIntent($conversation, $session, $flow, $text),
        };
    }

    /* ============================== Intenciones ============================== */

    private function handleIntent(Conversation $conversation, ChatbotSession $session, ?ChatbotFlow $flow, string $text): void
    {
        // Selección de una opción después de un listado ("1", "2"...)
        $options = $session->context['options'] ?? [];
        $digit = IntentDetector::normalize($text);
        if ($options && ctype_digit($digit) && isset($options[(int) $digit - 1]) && $session->isVerified()) {
            $this->clearContext($session, 'options');
            $this->reply($conversation, $this->role->answerOption((int) $session->customer_id, $options[(int) $digit - 1]) ?? (string) setting('chatbot.fallback_message'));

            return;
        }

        if ($flow === null) {
            $this->reply($conversation, (string) setting('chatbot.fallback_message'));

            return;
        }

        if (in_array($flow->intent, $this->role->protectedIntents(), true) || $flow->requires_verification) {
            if (! $session->isVerified()) {
                $session->forceFill(['state' => ChatbotState::AwaitingDui, 'pending_intent' => $flow->intent])->save();
                $this->reply($conversation, $this->role->identity()->prompt());

                return;
            }
            $this->answer($conversation, $session, $flow->intent);

            return;
        }

        match ($flow->intent) {
            'greeting', 'menu' => $this->reply($conversation, $this->renderer->render((string) setting('chatbot.welcome_message'))),
            'logout' => $this->logout($conversation, $session, $flow),
            default => $this->reply($conversation, $this->renderer->render($flow->response ?: (string) setting('chatbot.fallback_message'))),
        };
    }

    /** Respuesta del rol para el contacto verificado; si trae opciones, se recuerdan para el siguiente mensaje. */
    private function answer(Conversation $conversation, ChatbotSession $session, ?string $intent, bool $justVerified = false): void
    {
        $answer = $this->role->answer($intent, (int) $session->customer_id, $justVerified);

        if ($answer->options !== []) {
            $session->forceFill(['context' => array_merge($session->context ?? [], ['options' => $answer->options])])->save();
        }

        $this->reply($conversation, $answer->text);
    }

    private function logout(Conversation $conversation, ChatbotSession $session, ChatbotFlow $flow): void
    {
        $session->forceFill(['customer_id' => null, 'verified_at' => null, 'verification_expires_at' => null, 'state' => ChatbotState::Idle, 'context' => null])->save();
        $this->reply($conversation, $this->renderer->render((string) $flow->response));
    }

    /* =========================== Verificación de identidad =========================== */

    private function handleSecondFactor(Conversation $conversation, ChatbotSession $session, string $text): void
    {
        $candidate = $session->context['candidate_id'] ?? null;
        $result = $candidate !== null
            ? $this->role->identity()->confirm($conversation, (int) $candidate, $text)
            : VerificationResult::restart();

        $this->applyVerification($conversation, $session, $result);
    }

    private function applyVerification(Conversation $conversation, ChatbotSession $session, VerificationResult $result): void
    {
        match ($result->outcome) {
            VerificationOutcome::Invalid => $this->reply($conversation, (string) $result->message),
            VerificationOutcome::Challenge => $this->challenge($conversation, $session, (int) $result->contactId, (string) $result->message),
            VerificationOutcome::Verified => $this->verified($conversation, $session, (int) $result->contactId, (string) $result->methodLabel),
            VerificationOutcome::Failed => $this->fail($conversation, $session, $result->message, $result->keepState),
            VerificationOutcome::Restart => $this->restart($conversation, $session),
        };
    }

    private function challenge(Conversation $conversation, ChatbotSession $session, int $candidateId, string $message): void
    {
        $session->forceFill([
            'state' => ChatbotState::AwaitingSecondFactor,
            'context' => array_merge($session->context ?? [], ['candidate_id' => $candidateId]),
        ])->save();
        $this->reply($conversation, $message);
    }

    private function verified(Conversation $conversation, ChatbotSession $session, int $contactId, string $methodLabel): void
    {
        $intent = $session->pending_intent;
        $session->forceFill([
            'customer_id' => $contactId,
            'verified_at' => now(),
            'verification_expires_at' => now()->addMinutes((int) setting('chatbot.verification_ttl_minutes', 30)),
            'state' => ChatbotState::Idle,
            'pending_intent' => null,
            'failed_attempts' => 0,
            'context' => array_diff_key($session->context ?? [], ['candidate_id' => 1]),
        ])->save();

        // La conversación queda identificada con el contacto verificado.
        if ($conversation->customer_id === null) {
            $conversation->forceFill(['customer_id' => $contactId])->save();
        }

        $this->conversations->event($conversation, '🔐 Identidad verificada ('.$methodLabel.').');
        $this->answer($conversation, $session->fresh(), $intent, justVerified: true);
    }

    private function fail(Conversation $conversation, ChatbotSession $session, ?string $message, bool $keepState): void
    {
        $attempts = $session->failed_attempts + 1;
        $max = (int) setting('chatbot.max_failed_attempts', 3);

        if ($attempts >= $max) {
            $session->forceFill([
                'failed_attempts' => 0, 'state' => ChatbotState::Idle, 'pending_intent' => null,
                'locked_until' => now()->addMinutes((int) setting('chatbot.lock_minutes', 30)), 'context' => null,
            ])->save();
            $this->conversations->event($conversation, '⚠️ Verificación de identidad bloqueada por intentos fallidos.');
            $this->reply($conversation, 'No fue posible verificar tu identidad. Por seguridad bloqueamos la consulta temporalmente. Escribe *asesor* para que una persona de nuestro equipo te ayude.');

            return;
        }

        $session->forceFill(['failed_attempts' => $attempts, 'state' => $keepState ? $session->state : ChatbotState::AwaitingDui])->save();
        // Mensaje genérico: no se revela si el identificador existe o no.
        $this->reply($conversation, $message ?? 'No pudimos verificar tu identidad con los datos proporcionados. Inténtalo de nuevo o escribe *asesor*.');
    }

    /** El candidato de la verificación ya no existe: se vuelve al inicio. */
    private function restart(Conversation $conversation, ChatbotSession $session): void
    {
        $session->forceFill(['state' => ChatbotState::Idle])->save();
        $this->reply($conversation, (string) setting('chatbot.fallback_message'));
    }

    private function expireVerification(ChatbotSession $session): void
    {
        if ($session->customer_id && ! $session->isVerified()) {
            $session->forceFill(['customer_id' => null, 'verified_at' => null, 'verification_expires_at' => null, 'context' => null])->save();
        }
    }

    /* ================================ Utilidades ================================ */

    private function reply(Conversation $conversation, string $text): void
    {
        $this->sender->replyInConversation($conversation, $text, SenderType::Bot);
    }

    private function clearContext(ChatbotSession $session, string $key): void
    {
        $context = $session->context ?? [];
        unset($context[$key]);
        $session->forceFill(['context' => $context ?: null])->save();
    }
}
