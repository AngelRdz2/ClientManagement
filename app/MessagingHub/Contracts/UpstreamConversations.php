<?php

namespace App\MessagingHub\Contracts;

use App\Models\Conversation;
use App\Models\User;

/**
 * Avisa a quien atiende la conversación "río arriba" (el hub de mensajería) lo que hacen los asesores en la bandeja local.
 * Para conversaciones de otros proveedores no hace nada.
 */
interface UpstreamConversations
{
    /** Un asesor quedó a cargo: el bot del hub deja de responder. */
    public function taken(Conversation $conversation, User $agent): void;

    /** Se devolvió al bot. true = el hub ya le escribió al cliente (no repetir el mensaje localmente). */
    public function returnedToBot(Conversation $conversation, User $by, bool $notifyCustomer): bool;

    public function closed(Conversation $conversation, User $by): void;
}
