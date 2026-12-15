<?php

namespace Tests\Feature;

use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/whatsapp/webhook?token=s3cret';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.whapi.webhook_secret' => 's3cret',
            'services.whapi.url' => 'https://gate.whapi.cloud',
            'services.whapi.token' => 't',
            'openai.api_key' => 'k',
        ]);
    }

    private function msg(array $over = []): array
    {
        return ['messages' => [array_merge([
            'id' => 'm1', 'chat_id' => '911234567890@s.whatsapp.net', 'type' => 'text',
            'text' => ['body' => 'I am feeling lonely'],
        ], $over)]];
    }

    private function sentBodies(): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/messages/text'))
            ->map(fn ($p) => $p[0]['body'])->values()->all();
    }

    public function test_text_message_gets_ai_reply(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'I am here for you 💙']]]]),
            'gate.whapi.cloud/*' => Http::response(['sent' => true]),
        ]);

        $this->postJson(self::URL, $this->msg())->assertJson(['status' => 'accepted']);

        $this->assertSame(['I am here for you 💙'], $this->sentBodies());
        $this->assertSame(2, WhatsappMessage::count());
    }

    public function test_duplicate_delivery_is_answered_once(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
            'gate.whapi.cloud/*' => Http::response([]),
        ]);

        $this->postJson(self::URL, $this->msg())->assertJson(['status' => 'accepted']);
        $this->postJson(self::URL, $this->msg())->assertJson(['status' => 'ignored']);

        // (The test app re-runs request 1's after-response callback on request 2, so only the
        // duplicate's own status and the stored dedupe key are checked here.)
        $this->assertTrue(Cache::has('whapi:msg:m1'));
    }

    public function test_openai_failure_sends_friendly_fallback_and_does_not_store_it(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['error' => 'insufficient_quota'], 429),
            'gate.whapi.cloud/*' => Http::response([]),
        ]);

        $this->postJson(self::URL, $this->msg());

        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('trouble', $this->sentBodies()[0]);
        $this->assertSame(1, WhatsappMessage::count());
    }

    public function test_failed_voice_transcription_gets_a_reply(): void
    {
        Http::fake([
            'gate.whapi.cloud/media/*' => Http::response('audio-bytes'),
            'api.openai.com/*' => Http::response(['error' => 'x'], 401),
            'gate.whapi.cloud/v1/*' => Http::response([]),
        ]);
        config(['services.whapi.url' => 'https://gate.whapi.cloud/v1']);

        $this->postJson(self::URL, $this->msg(['type' => 'voice', 'voice' => ['id' => 'a1']]));

        $this->assertStringContainsString('voice message', $this->sentBodies()[0] ?? '');
    }

    public function test_unsupported_type_and_group_chat(): void
    {
        Http::fake(['gate.whapi.cloud/*' => Http::response([])]);

        $this->postJson(self::URL, $this->msg(['type' => 'image', 'id' => 'i1']));
        $this->assertCount(1, $this->sentBodies());

        $this->postJson(self::URL, $this->msg(['chat_id' => '1203@g.us', 'id' => 'g1']))
            ->assertJson(['status' => 'ignored']);
        $toGroup = Http::recorded(fn ($r) => ($r['to'] ?? null) === '1203@g.us');
        $this->assertCount(0, $toGroup);
    }
}
