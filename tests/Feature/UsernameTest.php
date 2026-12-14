<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Nickname;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsernameTest extends TestCase
{
    use RefreshDatabase;

    private function assertFriendly(string $name): void
    {
        $feelings = implode('|', Nickname::FEELINGS);
        $words = implode('|', Nickname::WORDS);
        $this->assertMatchesRegularExpression("/^($feelings)($words)\d{3}$/", $name);
    }

    public function test_registration_gives_a_friendly_username(): void
    {
        $name = $this->postJson('/api/v1/sessions/start', ['languageCode' => 'en', 'fcmToken' => 'token-1'])
            ->assertOk()->json('data.user.name');

        $this->assertFriendly($name);
    }

    public function test_profile_returns_it_and_it_can_be_shuffled(): void
    {
        $user = User::create([
            'name' => 'CalmDiya100', 'role' => 'anonymous', 'language' => 'en',
            'anonymous_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1')->assertOk()->assertJsonPath('data.name', 'CalmDiya100');

        $new = $this->postJson('/api/v1/username')->assertOk()->json('data.name');
        $this->assertFriendly($new);
        $this->assertSame($new, $user->fresh()->name);
    }

    public function test_staff_cannot_shuffle_their_name(): void
    {
        $doctor = User::create([
            'name' => 'Dr Asha', 'role' => 'doctor', 'language' => 'en', 'email' => 'd@example.com',
            'password' => 'secret-pass', 'anonymous_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        Sanctum::actingAs($doctor);

        $this->postJson('/api/v1/username')->assertStatus(403);
        $this->assertSame('Dr Asha', $doctor->fresh()->name);
    }
}
