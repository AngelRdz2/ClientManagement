<?php

namespace App\MessagingHub\Contracts;

use App\MessagingHub\Data\ApprovedTemplate;
use App\Models\Message;

/**
 * Puerto: fuera de la ventana de 24 h, WhatsApp solo admite plantillas aprobadas. El sistema de negocio indica si el
 * mensaje corresponde a una plantilla aprobada en el proveedor y con qué valores se llenan sus variables.
 * Fase 2: estos datos llegarán en la propia petición de envío (POST /v1/messages).
 */
interface ApprovedTemplateResolver
{
    public function resolve(Message $message, string $provider): ?ApprovedTemplate;
}
