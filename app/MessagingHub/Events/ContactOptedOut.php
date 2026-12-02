<?php

namespace App\MessagingHub\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * El contacto escribió una palabra de baja (STOP, BAJA…): no quiere recibir más mensajes masivos.
 * Lo emite el módulo cuando atiende la baja o cuando el hub avisa "contact.opted_out".
 */
final class ContactOptedOut
{
    use Dispatchable;

    public function __construct(
        public readonly string $phone,
        public readonly ?int $contactId,
    ) {}
}
