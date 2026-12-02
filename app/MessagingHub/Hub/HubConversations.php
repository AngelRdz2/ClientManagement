<?php

namespace App\MessagingHub\Hub;

use App\Enums\SenderType;
use App\MessagingHub\Contracts\UpstreamConversations;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Lleva al hub las acciones de la bandeja local sobre conversaciones que atiende el hub
 * (POST /api/v1/conversations/{id}/take | return-to-bot | close). Si el hub no responde, la acción local se mantiene
 * y queda un aviso en la línea de tiempo para el asesor.
 */
class HubConversations implements UpstreamConversations
{
    public function __construct(private HubClient $hub) {}

    public function taken(Conversation $conversation, User $agent): void
    {
        $this->call($conversation, 'take', ['agent' => $this->agent($agent)]);
    }

    public function returnedToBot(Conversation $conversation, User $by, bool $notifyCustomer): bool
    {
        return $this->call($conversation, 'return-to-bot', ['agent' => $this->agent($by), 'notify_customer' => $notifyCustomer]);
    }

    public function closed(Conversation $conversation, User $by): void
    {
        $this->call($conversation, 'close', ['agent' => $this->agent($by)]);
    }

    /** @param array<string, mixed> $data */
    private function call(Conversation $conversation, string $action, array $data): bool
    {
        if ($conversation->provider !== 'hub' || ! $conversation->hub_conversation_id || $conversation->is_simulated || ! $this->hub->isConfigured()) {
            return false;
        }

        try {
            $response = $this->hub->post("conversations/{$conversation->hub_conversation_id}/{$action}", $data);
            if ($response->successful()) {
                return true;
            }
            $error = (string) ($response->json('message') ?? 'HTTP '.$response->status());
        } catch (ConnectionException $e) {
            $error = $e->getMessage();
        }

        Log::warning('Hub de mensajería: no se pudo sincronizar la conversación', ['conversation' => $conversation->id, 'action' => $action, 'error' => $error]);
        ConversationMessage::create([
            'conversation_id' => $conversation->id,
            'type' => 'event',
            'sender_type' => SenderType::System,
            'body' => "⚠️ No se pudo avisar al hub ({$action}): {$error}. Revisa que el bot del hub no siga respondiendo.",
        ]);

        return false;
    }

    /** @return array{ref: string, name: string} */
    private function agent(User $user): array
    {
        return ['ref' => (string) $user->id, 'name' => $user->name];
    }
}
