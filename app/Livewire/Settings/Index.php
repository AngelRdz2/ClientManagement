<?php

namespace App\Livewire\Settings;

use App\MessagingHub\Hub\HubClient;
use App\MessagingHub\WhatsApp\Webhooks;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Services\ActivityLogger;
use App\Services\Settings;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Title('Configuración')]
class Index extends Component
{
    #[Url(except: 'company')]
    public string $tab = 'company';

    public array $values = [];

    /** Credenciales secretas: solo se envían si el usuario escribe un valor nuevo. */
    public array $secrets = [];

    public array $schedule = [];

    public string $testNumber = '';

    public const TABS = [
        'company' => ['Empresa', 'building-2', ['company.name', 'company.phone', 'company.email', 'company.address', 'company.website']],
        'whatsapp' => ['WhatsApp', 'smartphone', ['whatsapp.provider', 'whatsapp.rate_limit_per_minute', 'whatsapp.simulator_failure_rate', 'whatsapp.hub_url', 'whatsapp.hub_channel']],
        'hours' => ['Horario de atención', 'clock', ['hours.timezone']],
        'notifications' => ['Notificaciones', 'bell', ['notifications.agent_requested', 'notifications.new_conversation', 'notifications.campaign_finished', 'notifications.import_failed', 'notifications.messages_failed', 'notifications.conversation_assigned']],
        'communication' => ['Comunicación', 'message-circle', ['communication.opt_out_keywords', 'communication.opt_out_message', 'communication.collection_send_from', 'communication.collection_send_until', 'communication.min_hours_between_collection_messages']],
        'collection' => ['Cobranza', 'hand-coins', ['collection.auto_recalculate_enabled']],
    ];

    public const SECRET_KEYS = ['whatsapp.hub_api_key', 'whatsapp.hub_webhook_secret'];

    /**
     * Proveedores que se eligen en pantalla. Los números de WhatsApp (Meta, Twilio) y sus credenciales se configuran
     * en el panel del hub; aquí solo se conecta el CRM al hub (o al simulador para pruebas locales).
     */
    public const SELECTABLE_PROVIDERS = ['hub', 'simulator'];

    /** @var array{ok: bool, message: string}|null resultado de la última verificación de conexión con el hub */
    public ?array $hubStatus = null;

    public const DAYS = ['mon' => 'Lunes', 'tue' => 'Martes', 'wed' => 'Miércoles', 'thu' => 'Jueves', 'fri' => 'Viernes', 'sat' => 'Sábado', 'sun' => 'Domingo'];

    public function mount(): void
    {
        $this->authorize('settings.manage');
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'company';
        }
        $this->load();
    }

    protected function load(): void
    {
        foreach (self::TABS as [, , $keys]) {
            foreach ($keys as $key) {
                $this->values[$this->k($key)] = setting($key);
            }
        }
        foreach (self::SECRET_KEYS as $key) {
            $this->secrets[$this->k($key)] = '';
        }
        $saved = (array) setting('hours.schedule', []);
        foreach (self::DAYS as $day => $label) {
            $range = $saved[$day] ?? null;
            $this->schedule[$day] = ['open' => is_array($range), 'from' => $range[0] ?? '08:00', 'to' => $range[1] ?? '17:00'];
        }
    }

    /** Las claves con punto no se pueden usar directamente en wire:model. */
    private function k(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    public function save(Settings $settings): void
    {
        $rules = match ($this->tab) {
            'company' => ['values.company__name' => ['required', 'string', 'max:150'], 'values.company__email' => ['nullable', 'email'], 'values.company__phone' => ['nullable', 'string', 'max:30'], 'values.company__address' => ['nullable', 'string', 'max:300'], 'values.company__website' => ['nullable', 'url']],
            'whatsapp' => ['values.whatsapp__provider' => ['required', 'in:'.implode(',', self::SELECTABLE_PROVIDERS)], 'values.whatsapp__rate_limit_per_minute' => ['required', 'integer', 'min:1', 'max:1000'], 'values.whatsapp__simulator_failure_rate' => ['required', 'integer', 'min:0', 'max:100'], 'values.whatsapp__hub_url' => ['nullable', 'url', 'max:300'], 'values.whatsapp__hub_channel' => ['nullable', 'string', 'max:40']],
            'hours' => ['schedule.*.from' => ['required', 'date_format:H:i'], 'schedule.*.to' => ['required', 'date_format:H:i']],
            'communication' => ['values.communication__opt_out_keywords' => ['required', 'string', 'max:500'], 'values.communication__collection_send_from' => ['required', 'date_format:H:i'], 'values.communication__collection_send_until' => ['required', 'date_format:H:i', 'after:values.communication__collection_send_from'], 'values.communication__min_hours_between_collection_messages' => ['required', 'integer', 'min:0', 'max:720']],
            default => [],
        };
        if ($rules !== []) {
            $this->validate($rules, attributes: ['values.company__name' => 'nombre de la empresa', 'values.communication__collection_send_until' => 'hora de fin', 'values.whatsapp__provider' => 'proveedor', 'values.whatsapp__hub_url' => 'URL del hub']);
        }

        foreach (self::TABS[$this->tab][2] as $key) {
            if ($settings->isFromEnv($key)) {
                continue;
            }
            $settings->set($key, $this->values[$this->k($key)] ?? null);
        }

        if ($this->tab === 'whatsapp') {
            foreach (self::SECRET_KEYS as $key) {
                $value = trim((string) ($this->secrets[$this->k($key)] ?? ''));
                if ($value !== '' && ! $settings->isFromEnv($key)) {
                    $settings->set($key, $value); // se almacena cifrado
                }
            }
            app(WhatsAppManager::class)->forget();
        }

        if ($this->tab === 'whatsapp' && setting('whatsapp.provider') === 'hub') {
            $this->checkHub(app(HubClient::class), $settings);
        }

        if ($this->tab === 'hours') {
            $settings->set('hours.schedule', collect($this->schedule)->map(fn ($d) => $d['open'] ? [$d['from'], $d['to']] : null)->all());
        }

        ActivityLogger::log('settings.updated', 'Actualizó la configuración: '.self::TABS[$this->tab][0]);
        $this->load();
        $this->dispatch('toast', type: 'success', message: 'Configuración guardada');
    }

    /**
     * Verifica la llave y el número con el hub (GET /api/v1/channels) y guarda el proveedor real de ese número
     * (Meta/Twilio), que define qué id de plantilla aprobada se envía.
     */
    public function checkHub(HubClient $hub, Settings $settings): void
    {
        $fail = fn (string $message) => $this->hubStatus = ['ok' => false, 'message' => $message];

        if (! $hub->isConfigured()) {
            $fail('Falta la URL o la llave de API del hub.');

            return;
        }

        try {
            $response = $hub->get('channels');
        } catch (ConnectionException $e) {
            $fail('No se pudo conectar con el hub: '.$e->getMessage());

            return;
        }

        if ($response->status() === 401) {
            $fail('El hub rechazó la llave de API (revisa la llave o si la empresa está activa en el hub).');

            return;
        }
        if (! $response->successful()) {
            $fail('El hub respondió con un error (HTTP '.$response->status().').');

            return;
        }

        $channels = collect((array) $response->json('data', []))->where('is_active', true)->values();
        $key = $hub->channel();
        $channel = $key ? $channels->firstWhere('key', $key) : ($channels->count() === 1 ? $channels->first() : null);
        if (! $channel) {
            $fail($key
                ? "El hub no tiene un número activo con la key {$key} para esta empresa."
                : ($channels->isEmpty() ? 'La empresa no tiene números activos en el hub.' : 'La empresa tiene varios números en el hub: indica cuál usar (key del número).'));

            return;
        }

        $settings->set('whatsapp.hub_upstream', (string) $channel['provider']);
        $providers = ['meta' => 'WhatsApp Cloud API (Meta)', 'twilio' => 'Twilio', 'simulator' => 'simulador'];
        $this->hubStatus = ['ok' => true, 'message' => sprintf(
            'Conectado al número “%s” (%s%s) · bot: %s.',
            $channel['name'] ?? $channel['key'],
            $providers[$channel['provider']] ?? $channel['provider'],
            ! empty($channel['phone_number']) ? ', '.$channel['phone_number'] : '',
            $channel['bot_role'] ?? 'sin bot',
        )];
    }

    public function clearSecret(string $key, Settings $settings): void
    {
        abort_unless(in_array($key, self::SECRET_KEYS, true), 404);
        $settings->set($key, null);
        ActivityLogger::log('settings.secret_cleared', "Eliminó la credencial {$key}");
        $this->dispatch('toast', type: 'success', message: 'Credencial eliminada');
    }

    public function sendTest(WhatsAppManager $whatsapp): void
    {
        $this->validate(['testNumber' => ['required', 'regex:/^[\d\s\-\+\(\)]{8,20}$/']], attributes: ['testNumber' => 'número de prueba']);
        $provider = $whatsapp->provider();
        $result = $provider->sendText((string) Phone::normalize($this->testNumber), 'Mensaje de prueba de '.setting('company.name').' ('.$provider->label().'). Si lo recibiste, la integración funciona correctamente.');
        ActivityLogger::log('settings.whatsapp_test', 'Envió un mensaje de prueba por '.$provider->label().' a '.Phone::mask($this->testNumber), null, ['success' => $result->success, 'error' => $result->errorMessage]);

        $result->success
            ? $this->dispatch('alert', type: 'success', title: 'Mensaje enviado', message: ($provider->isSimulation() ? 'Simulación: no se envió a WhatsApp real. ' : '').'ID del proveedor: '.$result->providerMessageId)
            : $this->dispatch('alert', type: 'error', title: 'No se pudo enviar', message: "{$result->errorCode}: {$result->errorMessage}");
    }

    public function render(Settings $settings, WhatsAppManager $whatsapp)
    {
        $secretStatus = [];
        foreach (self::SECRET_KEYS as $key) {
            $secretStatus[$key] = ['env' => $settings->isFromEnv($key), 'set' => filled($settings->get($key))];
        }

        $current = (string) setting('whatsapp.provider');

        return view('livewire.settings.index', [
            'tabs' => self::TABS,
            'providers' => collect(self::SELECTABLE_PROVIDERS)->mapWithKeys(fn (string $name) => [$name => $whatsapp->provider($name)])->all(),
            // Proveedor directo de antes (Meta/Twilio en el CRM): se avisa que ahora se configura en el hub.
            'legacyProvider' => in_array($current, self::SELECTABLE_PROVIDERS, true) ? null
                : (isset(WhatsAppManager::PROVIDERS[$current]) ? $whatsapp->provider($current)->label() : $current),
            'secretStatus' => $secretStatus,
            'envKeys' => collect(Settings::ENV_OVERRIDES)->filter(fn ($env, $key) => $settings->isFromEnv($key))->keys()->all(),
            'webhooks' => ['hub' => Webhooks::hub('webhook'), 'hub_tools' => Webhooks::hub('tools')],
        ]);
    }
}
