<?php

use App\Integrations\MessagingHub\HubToolsController;
use App\MessagingHub\Http\HubWebhookController;
use App\MessagingHub\Http\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Webhooks de proveedores de WhatsApp (sin sesión ni CSRF; se validan por firma del proveedor).
|   Meta:   https://<dominio>/api/webhooks/whatsapp/meta    (GET verificación + POST eventos)
|   Twilio: https://<dominio>/api/webhooks/whatsapp/twilio  (POST mensajes y StatusCallback)
*/
Route::middleware('throttle:webhooks')->prefix('webhooks/whatsapp')->group(function () {
    Route::get('{provider}', [WhatsAppWebhookController::class, 'verify'])->name('webhooks.whatsapp.verify');
    Route::post('{provider}', [WhatsAppWebhookController::class, 'receive'])->name('webhooks.whatsapp');
});

/*
| Hub de mensajería (proveedor "hub"). Peticiones firmadas con el secreto de la empresa en el hub.
|   Eventos:      https://<dominio>/api/hub/webhook        → webhook_url de la empresa en el hub
|   Herramientas: https://<dominio>/api/hub/tools          → tools_url del rol "Cobranza" en el hub
*/
Route::middleware('throttle:webhooks')->prefix('hub')->group(function () {
    Route::post('webhook', HubWebhookController::class)->name('hub.webhook');
    Route::post('tools/{tool}', HubToolsController::class)
        ->where('tool', 'identity/begin|identity/confirm|answer|option')
        ->name('hub.tools');
});
