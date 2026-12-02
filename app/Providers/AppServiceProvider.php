<?php

namespace App\Providers;

use App\Integrations\MessagingHub\Collections\CollectionsBotRole;
use App\Integrations\MessagingHub\CustomerContactDirectory;
use App\Integrations\MessagingHub\CustomerMessageRenderer;
use App\Integrations\MessagingHub\CustomerTemplateResolver;
use App\Integrations\MessagingHub\Listeners\MarkCustomerOptedOut;
use App\Integrations\MessagingHub\Listeners\RecordCampaignResult;
use App\MessagingHub\Contracts\ApprovedTemplateResolver;
use App\MessagingHub\Contracts\BotRole;
use App\MessagingHub\Contracts\ContactDirectory;
use App\MessagingHub\Contracts\MessageRenderer;
use App\MessagingHub\Events\ContactOptedOut;
use App\MessagingHub\Events\MessageStatusChanged;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Settings::class);

        // Lo que el módulo de mensajería necesita del CRM (en la fase 2 serán llamadas entre el hub y el CRM).
        $this->app->bind(ContactDirectory::class, CustomerContactDirectory::class);
        $this->app->bind(MessageRenderer::class, CustomerMessageRenderer::class);
        $this->app->bind(ApprovedTemplateResolver::class, CustomerTemplateResolver::class);
        $this->app->bind(BotRole::class, CollectionsBotRole::class);
    }

    public function boot(): void
    {
        // Detecta consultas N+1 y asignaciones masivas silenciosas durante el desarrollo.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Lo que el módulo de mensajería le avisa al CRM (en la fase 2 serán webhooks del hub).
        Event::listen(MessageStatusChanged::class, RecordCampaignResult::class);
        Event::listen(ContactOptedOut::class, MarkCustomerOptedOut::class);
    }
}
