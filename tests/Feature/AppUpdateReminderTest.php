<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppUpdateReminderTest extends TestCase
{
    use RefreshDatabase;

    private $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new class extends NotificationService {
            public array $sent = [];
            public function __construct() {}
            public function sendToUser($fcmToken, $title, $body, $data = [])
            {
                $this->sent[] = compact('fcmToken', 'title', 'body');
                return true;
            }
        };
        $this->app->instance(NotificationService::class, $this->push);
    }

    private function user(string $role, ?string $token, string $language = 'en'): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => "u$n", 'email' => "u$n@example.com", 'password' => 'secret-pass',
            'anonymous_id' => (string) \Illuminate\Support\Str::uuid(), 'role' => $role,
            'language' => $language, 'fcmToken' => $token,
        ]);
    }

    public function test_every_app_user_with_a_token_gets_it_in_their_own_language(): void
    {
        $this->user('anonymous', 'tok-en', 'en');
        $this->user('anonymous', 'tok-hi', 'hi');
        $this->user('anonymous', 'tok-bn', 'be');
        $this->user('anonymous', null, 'en');          // no token
        $this->user('listener', 'tok-listener', 'en'); // not an app user

        $this->artisan('app:send-update-reminder --force')->assertSuccessful();

        $tokens = collect($this->push->sent)->pluck('fcmToken')->all();
        $this->assertEqualsCanonicalizing(['tok-en', 'tok-hi', 'tok-bn'], $tokens);

        $byToken = collect($this->push->sent)->keyBy('fcmToken');
        $this->assertStringContainsString('Google Play', $byToken['tok-en']['body']);
        $this->assertNotSame($byToken['tok-en']['title'], $byToken['tok-hi']['title']);
        $this->assertNotSame($byToken['tok-hi']['title'], $byToken['tok-bn']['title']);
        $this->assertStringNotContainsString('app_update', $byToken['tok-bn']['title'], 'a real translation, not the key');
    }

    public function test_dry_run_sends_nothing(): void
    {
        $this->user('anonymous', 'tok-1');
        $this->user('anonymous', 'tok-2', 'ta');

        $this->artisan('app:send-update-reminder --dry-run')
            ->expectsOutputToContain('2 users with a push token')
            ->assertSuccessful();

        $this->assertSame([], $this->push->sent);
    }

    public function test_it_can_be_tried_on_a_single_user_first(): void
    {
        $this->user('anonymous', 'tok-other');
        $me = $this->user('anonymous', 'tok-me', 'te');

        $this->artisan("app:send-update-reminder --user={$me->id}")->assertSuccessful();

        $this->assertSame(['tok-me'], collect($this->push->sent)->pluck('fcmToken')->all());
    }

    public function test_a_user_without_a_token_is_reported_not_sent(): void
    {
        $me = $this->user('anonymous', null);

        $this->artisan("app:send-update-reminder --user={$me->id}")->assertFailed();

        $this->assertSame([], $this->push->sent);
    }

    public function test_every_language_has_the_text(): void
    {
        foreach (\App\Support\Language::SUPPORTED as $code) {
            foreach (['push.app_update_title', 'push.app_update_body'] as $key) {
                $text = \App\Support\Language::text($key, $code);
                $this->assertNotSame($key, $text, "$code is missing $key");
            }
        }
    }
}
