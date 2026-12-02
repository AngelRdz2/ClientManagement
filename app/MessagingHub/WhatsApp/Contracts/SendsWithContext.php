<?php

namespace App\MessagingHub\WhatsApp\Contracts;

use App\MessagingHub\Data\ApprovedTemplate;
use App\MessagingHub\WhatsApp\Data\SendResult;
use App\Models\Message;

/**
 * Proveedor que necesita el mensaje completo para enviarlo (el hub: clave de idempotencia, conversación, asesor,
 * datos para los webhooks). La plantilla aprobada se le pasa siempre que exista: el proveedor decide si la usa.
 */
interface SendsWithContext
{
    public function sendMessage(Message $message, ?ApprovedTemplate $template): SendResult;
}
