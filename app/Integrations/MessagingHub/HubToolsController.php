<?php

namespace App\Integrations\MessagingHub;

use App\Enums\ConversationStatus;
use App\Integrations\MessagingHub\Collections\CollectionsBotRole;
use App\MessagingHub\Contracts\ContactDirectory;
use App\MessagingHub\Data\VerificationOutcome;
use App\MessagingHub\Data\VerificationResult;
use App\MessagingHub\Hub\HubSignature;
use App\Models\Conversation;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Herramientas del rol "Cobranza" que el bot del hub consulta (POST /api/hub/tools/{herramienta}):
 *   identity/begin    {conversation, input}                → verificación por DUI
 *   identity/confirm  {conversation, candidate_ref, input} → segundo factor (OTP / contrato)
 *   answer            {conversation, intent, contact_ref, just_verified} → saldo, artículos, cuotas, fechas
 *   option            {conversation, contact_ref, option_id}             → detalle de un artículo
 *
 * Las peticiones vienen firmadas por el hub. contact_ref en answer/option es el cliente que el hub verificó con
 * identity/begin|confirm; el hub nunca deja que el cliente lo elija.
 */
class HubToolsController
{
    public function __construct(
        private CollectionsBotRole $role,
        private ContactDirectory $contacts,
    ) {}

    public function __invoke(Request $request, string $tool): JsonResponse
    {
        if (! HubSignature::isValid($request)) {
            return response()->json(['message' => 'Firma inválida'], 403);
        }

        $phone = Phone::normalize((string) $request->input('conversation.phone'));
        if (! $phone) {
            return response()->json(['message' => 'Falta el teléfono de la conversación'], 422);
        }

        return match ($tool) {
            'identity/begin' => $this->verification($this->conversation($phone, $request), fn (Conversation $c) => $this->role->identity()->begin($c, (string) $request->input('input'))),
            'identity/confirm' => $this->verification($this->conversation($phone, $request), fn (Conversation $c) => $this->role->identity()->confirm($c, (int) $request->input('candidate_ref'), (string) $request->input('input'))),
            'answer' => $this->answer($request),
            'option' => $this->option($request),
        };
    }

    /** @param callable(Conversation): VerificationResult $verify */
    private function verification(Conversation $conversation, callable $verify): JsonResponse
    {
        $result = $verify($conversation);

        // La conversación local queda vinculada con el cliente verificado.
        if ($result->outcome === VerificationOutcome::Verified && $conversation->customer_id === null) {
            $conversation->forceFill(['customer_id' => $result->contactId])->save();
        }

        return response()->json(array_filter([
            'outcome' => $result->outcome->value,
            'message' => $result->message,
            'contact_ref' => $result->contactId !== null ? (string) $result->contactId : null,
            'method_label' => $result->methodLabel,
            'keep_state' => $result->keepState ?: null,
        ], fn ($value) => $value !== null));
    }

    private function answer(Request $request): JsonResponse
    {
        $answer = $this->role->answer($request->input('intent'), $this->contactRef($request), $request->boolean('just_verified'));

        return response()->json(['text' => $answer->text, 'options' => $answer->options]);
    }

    private function option(Request $request): JsonResponse
    {
        $optionId = $request->input('option_id');
        abort_unless(is_int($optionId) || (is_string($optionId) && ctype_digit($optionId)), 422, 'Opción inválida');

        return response()->json(['text' => $this->role->answerOption($this->contactRef($request), $optionId)]);
    }

    private function contactRef(Request $request): int
    {
        $ref = (string) $request->input('contact_ref');
        abort_unless(ctype_digit($ref), 422, 'contact_ref inválido');

        return (int) $ref;
    }

    /** Conversación local del número (la verificación queda registrada contra ella). */
    private function conversation(string $phone, Request $request): Conversation
    {
        return Conversation::firstOrCreate(['phone' => $phone], [
            'provider' => 'hub',
            'hub_conversation_id' => $request->input('conversation.id'),
            'status' => ConversationStatus::Bot,
            'is_simulated' => false,
            'customer_id' => $this->contacts->findByPhone($phone),
            'contact_name' => $request->input('conversation.contact_name'),
        ]);
    }
}
