<?php

namespace App\Integrations\MessagingHub;

use App\MessagingHub\Contracts\ContactDirectory;
use App\Models\Customer;

/** Identifica al cliente del CRM por su número de WhatsApp (prefiere clientes activos). */
class CustomerContactDirectory implements ContactDirectory
{
    public function findByPhone(string $phone): ?int
    {
        return Customer::where('whatsapp_number', $phone)->orderByRaw("status = 'active' desc")->value('id');
    }
}
