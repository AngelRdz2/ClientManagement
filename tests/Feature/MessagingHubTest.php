<?php

namespace Tests\Feature;

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\MessageStatus;
use App\Enums\RecipientStatus;
use App\Enums\SenderType;
use App\Jobs\SendWhatsAppMessageJob;
use App\MessagingHub\Contracts\BotRole;
use App\MessagingHub\Contracts\IdentityVerifier;
use App\MessagingHub\Data\BotAnswer;
use App\MessagingHub\Data\VerificationResult;
use App\MessagingHub\Inbound\InboundMessageService;
use App\MessagingHub\Outbound\MessageSender;
use App\MessagingHub\Outbound\SendWhatsAppMessageJob as QueuedSendJob;
use App\MessagingHub\WhatsApp\Data\InboundMessage;
use App\Models\Campaign;
use App\Models\ChatbotFlow;
use App\Models\Conversation;
use App\Models\Customer;
use App\Services\Messaging\CampaignService;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Módulo de mensajería separado del CRM: el motor del bot funciona con cualquier rol y el CRM recibe
 * los resultados de envío por eventos.
 */
class MessagingHubTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '50370123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase(demoCustomers: 15);
        app(Settings::class)->set('whatsapp.simulator_failure_rate', 0);
    }

    private function say(string $text): Conversation
    {
        app(InboundMessageService::class)->receive(new InboundMessage(self::PHONE, $text, 'sim_in_'.Str::random(12)), 'simulator', simulated: true);

        return Conversation::where('phone', self::PHONE)->firstOrFail();
    }

    private function lastBotReply(Conversation $conversation): string
    {
        return (string) $conversation->entries()->where('sender_type', SenderType::Bot->value)->where('type', 'message')->latest('id')->value('body');
    }

    public function test_bot_engine_works_with_another_role(): void
    {
        $contactId = Customer::where('dui', '01234567-8')->value('id');

        // Un rol distinto al de cobranza (p. ej. un taller automotriz): otra consulta, otra verificación, otras respuestas.
        $verifier = new class($contactId) implements IdentityVerifier
        {
            public function __construct(private int $contactId) {}

            public function prompt(): string
            {
                return 'Escribe la placa de tu vehículo.';
            }

            public function begin(Conversation $conversation, string $input): VerificationResult
            {
                return trim($input) === 'P123456'
                    ? VerificationResult::verified($this->contactId, 'placa registrada')
                    : VerificationResult::failed('Placa no encontrada.');
            }

            public function confirm(Conversation $conversation, int $candidateId, string $input): VerificationResult
            {
                return VerificationResult::restart();
            }
        };

        $this->app->instance(BotRole::class, new class($verifier) implements BotRole
        {
            public function __construct(private IdentityVerifier $verifier) {}

            public function protectedIntents(): array
            {
                return ['vehicle_status'];
            }

            public function identity(): IdentityVerifier
            {
                return $this->verifier;
            }

            public function answer(?string $intent, int $contactId, bool $justVerified = false): BotAnswer
            {
                return new BotAnswer("Tu vehículo está listo para retirar (contacto {$contactId}).", ['cambio-aceite', 'frenos']);
            }

            public function answerOption(int $contactId, int|string $optionId): ?string
            {
                return "Detalle del servicio: {$optionId}";
            }
        });

        ChatbotFlow::create(['intent' => 'vehicle_status', 'name' => 'Estado del vehículo', 'keywords' => ['mi carro'], 'priority' => 80, 'is_active' => true]);

        $c = $this->say('¿Cómo va mi carro?');
        $this->assertSame('Escribe la placa de tu vehículo.', $this->lastBotReply($c));

        $c = $this->say('P999999');
        $this->assertSame('Placa no encontrada.', $this->lastBotReply($c));
        $this->assertFalse($c->chatbotSession->isVerified());

        $c = $this->say('P123456');
        $this->assertSame("Tu vehículo está listo para retirar (contacto {$contactId}).", $this->lastBotReply($c));
        $this->assertTrue($c->chatbotSession->fresh()->isVerified());
        $this->assertTrue($c->entries()->where('body', '🔐 Identidad verificada (placa registrada).')->exists());

        $this->assertSame('Detalle del servicio: frenos', $this->lastBotReply($this->say('2')));
    }

    public function test_campaign_retry_requeues_failed_messages_and_records_results(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00:00', 'America/El_Salvador'));
        app(Settings::class)->set('whatsapp.simulator_failure_rate', 100);

        $campaign = Campaign::create([
            'name' => 'Cobranza con fallas', 'type' => CampaignType::Collection, 'use_status_templates' => true, 'filters' => [],
            'status' => CampaignStatus::Draft, 'created_by' => $this->admin()->id,
        ]);
        $service = app(CampaignService::class);
        $service->launch($campaign);

        $campaign->refresh();
        $this->assertGreaterThan(0, $campaign->failed_count);
        $this->assertSame(0, $campaign->sent_count);

        app(Settings::class)->set('whatsapp.simulator_failure_rate', 0);
        $retried = $service->retryFailed($campaign);

        $campaign->refresh();
        $this->assertSame($retried, $campaign->sent_count + $campaign->failed_count);
        $this->assertGreaterThan(0, $campaign->sent_count);
        $this->assertSame(CampaignStatus::Completed, $campaign->status);
        $this->assertSame(0, $campaign->recipients()->whereIn('status', [RecipientStatus::Pending, RecipientStatus::Queued])->count());
    }

    public function test_jobs_queued_before_the_move_still_send(): void
    {
        $sender = app(MessageSender::class);
        $message = $sender->create(self::PHONE, 'Mensaje en cola antes del cambio', SenderType::System, ['provider' => 'simulator']);

        // La cola guarda el nombre de la clase anterior; al deserializarse debe seguir funcionando.
        $job = unserialize(serialize(new SendWhatsAppMessageJob($message->id)));
        $job->handle($sender);

        $this->assertSame(MessageStatus::Delivered, $message->fresh()->status);
    }

    public function test_message_accepted_by_twilio_is_not_retried_nor_failed(): void
    {
        app(Settings::class)->setMany(['whatsapp.provider' => 'twilio', 'whatsapp.twilio_account_sid' => 'AC123', 'whatsapp.twilio_auth_token' => 'tw-secret', 'whatsapp.twilio_from_number' => '+14155238886']);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123', 'status' => 'queued'], 201)]);

        $message = app(MessageSender::class)->create(self::PHONE, 'Hola', SenderType::System, ['provider' => 'twilio']);
        $job = (new QueuedSendJob($message->id))->withFakeQueueInteractions();
        $job->handle(app(MessageSender::class));

        // Twilio respondió "queued": el mensaje ya salió; no se reprograma ni se marca como fallido.
        $job->assertNotReleased();
        $job->failed(null);
        $message->refresh();
        $this->assertSame('SM123', $message->provider_message_id);
        $this->assertSame(MessageStatus::Queued, $message->status);
        Http::assertSentCount(1);
    }
}
