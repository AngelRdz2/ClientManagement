<?php

namespace Tests\Feature;

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\RecipientStatus;
use App\Enums\SenderType;
use App\Integrations\MessagingHub\DirectMessageService;
use App\Livewire\Conversations\Inbox;
use App\MessagingHub\Hub\HubSignature;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Models\Campaign;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\CustomerArticle;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Messaging\CampaignService;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * CRM conectado al hub de mensajería (proveedor "hub"): los envíos salen por la API del hub, el bot del hub atiende
 * y consulta las herramientas del CRM, y los eventos del hub mantienen la copia local de las conversaciones.
 */
class HubIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const SECRET = 'whsec_prueba';

    private const MARIA_PHONE = '50370123456';

    private int $nextHubId = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase(demoCustomers: 15);
        app(Settings::class)->setMany([
            'whatsapp.provider' => 'hub',
            'whatsapp.hub_url' => self::HUB,
            'whatsapp.hub_api_key' => 'hub_llave_de_prueba',
            'whatsapp.hub_channel' => 'ch_cobranza',
            'whatsapp.hub_webhook_secret' => self::SECRET,
            'whatsapp.hub_upstream' => 'meta',
        ]);
        app(WhatsAppManager::class)->forget();
        Http::preventStrayRequests();
    }

    /** El hub acepta cada mensaje y devuelve su id. */
    private function fakeHub(?int $conversationId = null): void
    {
        Http::fake([
            self::HUB.'/api/v1/messages' => fn () => Http::response(['data' => ['id' => ++$this->nextHubId, 'status' => 'queued', 'conversation_id' => $conversationId]], 202),
            self::HUB.'/api/v1/conversations/*' => Http::response(['data' => ['id' => $conversationId]]),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function signedPost(string $uri, array $payload, ?string $secret = self::SECRET)
    {
        $body = json_encode($payload);
        $timestamp = time();
        $headers = ['Content-Type' => 'application/json', 'X-Hub-Timestamp' => (string) $timestamp, 'X-Hub-Signature' => HubSignature::sign($body, (string) $secret, $timestamp)];

        return $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function hubEvent(string $event, array $data, ?string $secret = self::SECRET)
    {
        return $this->signedPost('/api/hub/webhook', ['id' => (string) Str::uuid(), 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data], $secret);
    }

    private function hubConversation(int $id = 77, string $status = 'bot', string $phone = self::MARIA_PHONE): array
    {
        return ['id' => $id, 'channel' => 'ch_cobranza', 'phone' => $phone, 'contact_ref' => null, 'contact_name' => 'María', 'status' => $status];
    }

    private function tool(string $tool, array $data, string $phone = self::MARIA_PHONE)
    {
        return $this->signedPost('/api/hub/tools/'.$tool, ['tool' => $tool, 'conversation' => $this->hubConversation(phone: $phone)] + $data);
    }

    public function test_campaign_messages_go_through_the_hub_and_statuses_come_back(): void
    {
        $this->fakeHub();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00:00', 'America/El_Salvador'));
        MessageTemplate::query()->update(['provider_template_name' => 'cobranza_estado']);

        $campaign = Campaign::create([
            'name' => 'Cobranza por el hub', 'type' => CampaignType::Collection, 'use_status_templates' => true, 'filters' => [],
            'status' => CampaignStatus::Draft, 'created_by' => $this->admin()->id,
        ]);
        app(CampaignService::class)->launch($campaign);

        $campaign->refresh();
        $this->assertSame(CampaignStatus::Completed, $campaign->status);
        $this->assertSame($campaign->total_recipients - $campaign->skipped_count, $campaign->sent_count, 'Aceptado por el hub = enviado');

        $maria = Customer::where('dui', '01234567-8')->firstOrFail();
        $message = Message::where('campaign_id', $campaign->id)->where('customer_id', $maria->id)->firstOrFail();
        $this->assertStringStartsWith('hub_', $message->provider_message_id);
        $this->assertSame('hub', $message->provider);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/messages'
            && $r->hasHeader('Authorization', 'Bearer hub_llave_de_prueba')
            && $r['channel'] === 'ch_cobranza'
            && $r['type'] === 'campaign'
            && $r['idempotency_key'] === 'crm-'.$message->id
            && $r['to'] === self::MARIA_PHONE
            && $r['template']['name'] === 'cobranza_estado'
            && $r['contact_ref'] === (string) $maria->id
            && $r['metadata']['campaign_id'] === $campaign->id
            && ! isset($r['record_in_conversation']));

        // El hub avisa que no se pudo entregar
        $this->hubEvent('message.status', ['message' => ['id' => (int) Str::after($message->provider_message_id, 'hub_'), 'status' => 'failed', 'error_code' => '131026', 'error_message' => 'No entregable']])->assertOk();
        $this->assertSame(MessageStatus::Failed, $message->fresh()->status);
        $this->assertSame(RecipientStatus::Failed, $campaign->recipients()->where('customer_id', $maria->id)->first()->status);
    }

    public function test_hub_events_keep_a_local_copy_without_the_local_bot(): void
    {
        Http::fake();
        $maria = Customer::where('whatsapp_number', self::MARIA_PHONE)->firstOrFail();
        $received = ['message' => ['id' => 501, 'phone' => self::MARIA_PHONE, 'body' => 'Hola, ¿cuánto debo?', 'sender_type' => 'customer', 'status' => 'received'], 'conversation' => $this->hubConversation(), 'is_new_conversation' => true];

        $this->hubEvent('message.received', $received, 'otro-secreto')->assertForbidden();
        $this->hubEvent('message.received', $received)->assertOk();
        $this->hubEvent('message.received', $received)->assertOk(); // reintento del hub

        $c = Conversation::where('phone', self::MARIA_PHONE)->firstOrFail();
        $this->assertSame('hub', $c->provider);
        $this->assertSame(77, $c->hub_conversation_id);
        $this->assertSame($maria->id, $c->customer_id);
        $this->assertSame(1, $c->unread_count);
        $this->assertSame(1, $c->messages()->where('direction', MessageDirection::Inbound)->count());
        $this->assertSame(0, $c->messages()->where('direction', MessageDirection::Outbound)->count(), 'El bot local no responde: lo hace el hub');
        $this->assertTrue(User::where('email', 'asesor@crm.test')->first()->notifications()->where('type', 'new_conversation')->exists());

        // Respuesta del bot del hub
        $this->hubEvent('message.sent', ['message' => ['id' => 502, 'phone' => self::MARIA_PHONE, 'body' => 'Para consultar tu saldo ingresa tu DUI.', 'sender_type' => 'bot', 'status' => 'delivered'], 'conversation' => $this->hubConversation()])->assertOk();
        $this->assertTrue($c->entries()->where('sender_type', SenderType::Bot)->where('body', 'Para consultar tu saldo ingresa tu DUI.')->exists());

        // El cliente pidió un asesor: el hub ya le respondió; aquí se alerta al equipo
        $this->hubEvent('conversation.handoff_requested', ['conversation' => $this->hubConversation(status: 'pending_agent'), 'reason' => 'El cliente solicitó hablar con un asesor', 'within_business_hours' => true])->assertOk();
        $this->assertSame(ConversationStatus::PendingAgent, $c->fresh()->status);
        $this->assertTrue(User::where('email', 'asesor@crm.test')->first()->notifications()->where('type', 'agent_requested')->exists());
        $this->assertSame(1, $c->messages()->where('direction', MessageDirection::Outbound)->count(), 'El CRM no repite el aviso al cliente');

        // Baja
        $this->hubEvent('contact.opted_out', ['phone' => self::MARIA_PHONE, 'contact_ref' => null, 'conversation_id' => 77])->assertOk();
        $this->assertNotNull($maria->fresh()->whatsapp_opted_out_at);

        Http::assertNothingSent();
    }

    public function test_cobranza_tools_verify_and_answer_for_the_hub_bot(): void
    {
        $maria = Customer::where('dui', '01234567-8')->firstOrFail();

        $this->signedPost('/api/hub/tools/answer', ['conversation' => $this->hubConversation(), 'contact_ref' => (string) $maria->id], 'otro-secreto')->assertForbidden();
        $this->signedPost('/api/hub/tools/borrar-todo', ['conversation' => $this->hubConversation()])->assertNotFound();

        $this->tool('identity/begin', ['input' => '0123'])->assertOk()->assertJsonPath('outcome', 'invalid');
        $this->tool('identity/begin', ['input' => '01234567-8'], '50379998888')->assertOk()
            ->assertJsonPath('outcome', 'failed')
            ->assertJsonMissingPath('contact_ref');

        $this->tool('identity/begin', ['input' => '01234567-8'])->assertOk()
            ->assertJsonPath('outcome', 'verified')
            ->assertJsonPath('contact_ref', (string) $maria->id)
            ->assertJsonPath('method_label', 'número registrado');
        $this->assertSame($maria->id, Conversation::where('phone', self::MARIA_PHONE)->value('customer_id'));

        $answer = $this->tool('answer', ['intent' => 'balance', 'contact_ref' => (string) $maria->id, 'just_verified' => true])->assertOk();
        $this->assertStringContainsString('Hemos encontrado tu información', $answer->json('text'));
        $this->assertStringContainsString('Saldo total pendiente: $430.00', $answer->json('text'));
        $this->assertCount(2, $answer->json('options'));

        $detail = $this->tool('option', ['contact_ref' => (string) $maria->id, 'option_id' => $answer->json('options.0')])->assertOk();
        $this->assertStringContainsString('Contrato:', $detail->json('text'));

        // Un artículo de otro cliente no se muestra aunque se pida su id
        $foreign = CustomerArticle::where('customer_id', '!=', $maria->id)->value('id');
        $this->tool('option', ['contact_ref' => (string) $maria->id, 'option_id' => $foreign])->assertOk()->assertJsonPath('text', null);
    }

    public function test_inbox_actions_are_relayed_to_the_hub(): void
    {
        $this->fakeHub(conversationId: 77);
        $agent = User::where('email', 'asesor@crm.test')->firstOrFail();
        $this->hubEvent('message.received', ['message' => ['id' => 601, 'phone' => self::MARIA_PHONE, 'body' => 'Necesito ayuda', 'sender_type' => 'customer', 'status' => 'received'], 'conversation' => $this->hubConversation(status: 'pending_agent')])->assertOk();
        $c = Conversation::where('phone', self::MARIA_PHONE)->firstOrFail();

        Livewire::actingAs($agent)->test(Inbox::class)->call('select', $c->id)->call('take')
            ->set('body', 'Hola María, soy del equipo de cobros.')->call('send')->assertHasNoErrors();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/conversations/77/take' && $r['agent']['ref'] === (string) $agent->id);
        $reply = Message::where('conversation_id', $c->id)->where('sender_type', SenderType::Agent)->firstOrFail();
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/messages'
            && $r['record_in_conversation'] === true
            && $r['agent']['name'] === $agent->name
            && $r['idempotency_key'] === 'crm-'.$reply->id);
        $this->assertStringStartsWith('hub_', $reply->fresh()->provider_message_id);

        $outboundBefore = Message::where('conversation_id', $c->id)->where('direction', MessageDirection::Outbound)->count();
        Livewire::actingAs($agent)->test(Inbox::class)->call('select', $c->id)->call('returnToBot');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/conversations/77/return-to-bot' && $r['notify_customer'] === true);
        $this->assertSame($outboundBefore, Message::where('conversation_id', $c->id)->where('direction', MessageDirection::Outbound)->count(), 'El aviso al cliente lo envía el hub');

        Livewire::actingAs($agent)->test(Inbox::class)->call('select', $c->id)->call('close');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/conversations/77/close');
    }

    public function test_hub_failure_on_inbox_action_is_visible_to_the_agent(): void
    {
        Http::fake([self::HUB.'/api/v1/conversations/*' => Http::response(['message' => 'Mantenimiento'], 503)]);
        $this->hubEvent('message.received', ['message' => ['id' => 701, 'phone' => self::MARIA_PHONE, 'body' => 'Hola', 'sender_type' => 'customer', 'status' => 'received'], 'conversation' => $this->hubConversation()])->assertOk();
        $c = Conversation::where('phone', self::MARIA_PHONE)->firstOrFail();

        Livewire::actingAs(User::where('email', 'asesor@crm.test')->first())->test(Inbox::class)->call('select', $c->id)->call('take');

        $this->assertSame(ConversationStatus::InProgress, $c->fresh()->status);
        $this->assertTrue($c->entries()->where('body', 'like', '%No se pudo avisar al hub (take): Mantenimiento%')->exists());
    }

    public function test_direct_message_from_customer_page_uses_approved_template_and_links_hub_conversation(): void
    {
        $this->fakeHub(conversationId: 88);
        $maria = Customer::where('dui', '01234567-8')->firstOrFail();
        $template = MessageTemplate::query()->firstOrFail();
        $template->update(['provider_template_name' => 'recordatorio_pago', 'is_active' => true]);

        $message = app(DirectMessageService::class)->send($maria, $this->admin(), 'Hola María, le recordamos su pago.', $template);

        $this->assertStringStartsWith('hub_', $message->fresh()->provider_message_id);
        $this->assertSame(88, Conversation::where('phone', self::MARIA_PHONE)->value('hub_conversation_id'));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::HUB.'/api/v1/messages'
            && $r['template']['name'] === 'recordatorio_pago'
            && $r['record_in_conversation'] === true
            && $r['type'] === 'direct');
    }
}
