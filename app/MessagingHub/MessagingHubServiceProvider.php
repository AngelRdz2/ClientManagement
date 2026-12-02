<?php

namespace App\MessagingHub;

use App\MessagingHub\Contracts\UpstreamConversations;
use App\MessagingHub\Hub\HubConversations;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de mensajería (futuro hub): WhatsApp, envío y recepción, conversaciones y motor del bot.
 *
 * Regla del módulo: no conoce los datos del negocio (clientes, artículos, campañas, plantillas). Lo que necesita de
 * ellos lo pide por las interfaces de App\MessagingHub\Contracts y avisa lo que pasa con App\MessagingHub\Events.
 * El sistema de negocio registra sus implementaciones (ver AppServiceProvider). tests/Unit/MessagingHubBoundaryTest
 * verifica esta regla.
 */
class MessagingHubServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WhatsAppManager::class);

        // Acciones de la bandeja hacia el hub (solo aplica a conversaciones del proveedor "hub").
        $this->app->bind(UpstreamConversations::class, HubConversations::class);
    }

    public function boot(): void
    {
        // Límite de envíos al proveedor de WhatsApp (configurable desde el sistema).
        RateLimiter::for('whatsapp-outbound', function () {
            return Limit::perMinute(max(1, (int) setting('whatsapp.rate_limit_per_minute', 60)));
        });

        // Límite de webhooks entrantes por IP.
        RateLimiter::for('webhooks', fn ($request) => Limit::perMinute(600)->by($request->ip()));
    }
}
