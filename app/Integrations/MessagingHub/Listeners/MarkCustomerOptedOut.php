<?php

namespace App\Integrations\MessagingHub\Listeners;

use App\MessagingHub\Events\ContactOptedOut;
use App\Models\Customer;
use App\Services\ActivityLogger;

/** El cliente pidió la baja: deja de recibir promociones y mensajes masivos. */
class MarkCustomerOptedOut
{
    public function handle(ContactOptedOut $event): void
    {
        $customer = $event->contactId ? Customer::find($event->contactId) : null;
        if (! $customer) {
            return;
        }

        $customer->update(['whatsapp_opted_out_at' => now(), 'accepts_promotions' => false, 'promotions_consent_at' => null]);
        ActivityLogger::log('customer.opted_out', "{$customer->full_name} solicitó la baja de mensajes por WhatsApp", $customer, [], null);
    }
}
