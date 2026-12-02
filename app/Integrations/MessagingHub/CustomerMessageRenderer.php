<?php

namespace App\Integrations\MessagingHub;

use App\MessagingHub\Contracts\MessageRenderer;
use App\Models\Customer;
use App\Services\Messaging\TemplateRenderer;

/** Textos del sistema con las variables del CRM ({{empresa}}, {{horario}}, {{nombre}}…). */
class CustomerMessageRenderer implements MessageRenderer
{
    public function __construct(private TemplateRenderer $renderer) {}

    public function render(string $text, ?int $contactId = null): string
    {
        return $this->renderer->render($text, $contactId ? Customer::find($contactId) : null);
    }
}
