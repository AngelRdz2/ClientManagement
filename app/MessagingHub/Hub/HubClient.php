<?php

namespace App\MessagingHub\Hub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API del hub de mensajería (proyecto messaging-hub).
 * Configuración: whatsapp.hub_url, whatsapp.hub_api_key y whatsapp.hub_channel (o HUB_URL, HUB_API_KEY, HUB_CHANNEL).
 */
class HubClient
{
    public function isConfigured(): bool
    {
        return filled(setting('whatsapp.hub_url')) && filled(setting('whatsapp.hub_api_key'));
    }

    /** Key del canal (número) del hub que usa este sistema; vacío = el único canal de la empresa. */
    public function channel(): ?string
    {
        return setting('whatsapp.hub_channel') ?: null;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ConnectionException
     */
    public function post(string $path, array $data = []): Response
    {
        return $this->request()->post($this->url($path), $data);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectionException
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->request()->get($this->url($path), $query);
    }

    private function request()
    {
        return Http::withToken((string) setting('whatsapp.hub_api_key'))->acceptJson()->asJson()->timeout(20);
    }

    private function url(string $path): string
    {
        return rtrim((string) setting('whatsapp.hub_url'), '/').'/api/v1/'.ltrim($path, '/');
    }
}
