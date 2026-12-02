<?php

namespace App\MessagingHub\Events;

use App\Models\Message;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un mensaje saliente terminó su intento de envío o el proveedor informó un nuevo estado (entregado, leído, fallido).
 * Fase 2: webhook "message.status" hacia el sistema que envió el mensaje.
 */
final class MessageStatusChanged
{
    use Dispatchable;

    public function __construct(public readonly Message $message) {}
}
