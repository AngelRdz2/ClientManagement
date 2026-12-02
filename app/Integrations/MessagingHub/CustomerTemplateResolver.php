<?php

namespace App\Integrations\MessagingHub;

use App\MessagingHub\Contracts\ApprovedTemplateResolver;
use App\MessagingHub\Data\ApprovedTemplate;
use App\Models\Message;
use App\Services\Messaging\TemplateRenderer;

/**
 * Plantilla aprobada de un mensaje del CRM: nombre en Meta o Content SID en Twilio, con los valores de sus variables
 * en orden de aparición ({{1}}, {{2}}…) calculados con los datos actuales del cliente.
 */
class CustomerTemplateResolver implements ApprovedTemplateResolver
{
    public function __construct(private TemplateRenderer $renderer) {}

    public function resolve(Message $message, string $provider): ?ApprovedTemplate
    {
        if (! $message->message_template_id) {
            return null;
        }

        $message->loadMissing(['template', 'customer']);
        $template = $message->template;
        $approvedId = $template?->approvedIdFor($provider);
        if (! $approvedId) {
            return null;
        }

        return new ApprovedTemplate(
            $approvedId,
            $template->provider_template_language ?: 'es',
            $this->renderer->orderedValues($template->body, $message->customer),
        );
    }
}
