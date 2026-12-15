<?php

namespace Tests\Feature;

use App\Interfaces\PaymentGatewayInterface;
use App\Models\Payments;
use App\Models\Tickets;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListenerTicketTest extends TestCase
{
    use RefreshDatabase;

    private $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.pricing.ticket' => 99, 'services.pricing.ticket_refund_after_minutes' => 30]);

        $this->gateway = new class implements PaymentGatewayInterface {
            public array $refunded = [];
            public bool $fail = false;
            public int $orders = 0;
            public function createOrder($amount, $currency, array $notes = []) { return ['id' => 'order_' . (++$this->orders), 'amount' => $amount]; }
            public function verifyPayment($attributes) { return true; }
            public function fetchOrder(string $orderId) { return []; }
            public function fetchCapturedPayment(string $orderId) { return null; }
            public function hasPendingPayment(string $id) { return false; }
            public function refundPayment(string $paymentId, array $notes = [])
            {
                if ($this->fail) {
                    throw new \RuntimeException('gateway down');
                }
                $this->refunded[] = $paymentId;
                return ['id' => 'rfnd_1', 'status' => 'pending'];
            }
        };
        $this->app->instance(PaymentGatewayInterface::class, $this->gateway);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => $role, 'email' => $role . '@example.com', 'password' => 'secret-pass',
            'anonymous_id' => (string) \Illuminate\Support\Str::uuid(), 'role' => $role, 'language' => 'en',
        ]);
    }

    private function createTicket(User $user): Tickets
    {
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/v1/tickets/create', ['subject' => 'I am feeling sad'])
            ->assertOk()->json('data.ticket.ticket_id');

        return Tickets::where('ticket_id', $id)->firstOrFail();
    }

    private function pay(Tickets $ticket): void
    {
        $this->postJson('/api/v1/tickets/pay-confirm', [
            'ticket_id' => $ticket->ticket_id, 'payment_id' => 'pay_1', 'signature' => 'sig',
        ])->assertOk();
    }

    public function test_price_and_refund_window_come_from_the_server(): void
    {
        Sanctum::actingAs($this->user('anonymous'));

        $this->getJson('/api/v1/tickets/info')
            ->assertOk()
            ->assertJsonPath('data.price', 99)
            ->assertJsonPath('data.refund_after_minutes', 30);
    }

    public function test_paid_request_stays_visible_while_waiting_even_the_next_day(): void
    {
        $user = $this->user('anonymous');
        $ticket = $this->createTicket($user);
        $this->pay($ticket);

        $this->travel(1)->days();

        $this->getJson('/api/v1/tickets/current')
            ->assertOk()
            ->assertJsonPath('data.ticket_id', $ticket->ticket_id)
            ->assertJsonPath('data.status', 'open');
        $this->postJson('/api/v1/tickets/create', ['subject' => 'again'])->assertStatus(400);
    }

    public function test_accepting_notifies_the_user_and_stops_the_refund(): void
    {
        $user = $this->user('anonymous');
        $ticket = $this->createTicket($user);
        $this->pay($ticket);

        Sanctum::actingAs($this->user('listener'));
        $this->postJson("/api/v1/tickets/{$ticket->id}/accept")->assertOk();

        $this->assertSame(1, $user->notifications()->count());
        $this->travel(2)->hours();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();
        $this->assertSame([], $this->gateway->refunded);
        $this->assertSame('in_progress', $ticket->fresh()->status);
    }

    public function test_unanswered_request_is_refunded_once_after_the_window(): void
    {
        $user = $this->user('anonymous');
        $ticket = $this->createTicket($user);
        $this->pay($ticket);

        $this->travel(29)->minutes();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();
        $this->assertSame([], $this->gateway->refunded);

        $this->travel(2)->minutes();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();

        $this->assertSame(['pay_1'], $this->gateway->refunded);
        $fresh = $ticket->fresh();
        $this->assertSame('closed', $fresh->status);
        $this->assertSame('rfnd_1', $fresh->refund_id);
        $this->assertSame('refunded', Payments::first()->status);
        $this->assertSame(1, $user->notifications()->count());
        $this->getJson('/api/v1/tickets/current')->assertJsonPath('data.refund_id', 'rfnd_1');
    }

    public function test_failed_refund_leaves_the_request_waiting_for_the_next_run(): void
    {
        $ticket = $this->createTicket($this->user('anonymous'));
        $this->pay($ticket);
        $this->travel(31)->minutes();

        $this->gateway->fail = true;
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();
        $this->assertSame('open', $ticket->fresh()->status);

        $this->gateway->fail = false;
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_only_the_owner_can_cancel_and_only_before_paying(): void
    {
        $user = $this->user('anonymous');
        $ticket = $this->createTicket($user);

        Sanctum::actingAs($this->user('listener'));
        $this->postJson("/api/v1/tickets/{$ticket->ticket_id}/cancel")->assertStatus(422);

        Sanctum::actingAs($user);
        $this->postJson("/api/v1/tickets/{$ticket->ticket_id}/cancel")->assertOk();
        $this->assertSame('closed', $ticket->fresh()->status);

        $paid = $this->createTicket($user);
        $this->pay($paid);
        $this->postJson("/api/v1/tickets/{$paid->ticket_id}/cancel")->assertStatus(422);
    }

    private function webhook(Tickets $ticket): \Illuminate\Testing\TestResponse
    {
        config(['services.razorpay.webhook_secret' => 'whsec']);
        $body = json_encode(['event' => 'order.paid', 'payload' => [
            'order' => ['entity' => ['id' => $ticket->razorpay_order_id, 'amount' => 9900, 'notes' => ['type' => 'ticket']]],
            'payment' => ['entity' => ['id' => 'pay_hook']],
        ]]);

        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
        ], $body);
    }

    public function test_webhook_opens_a_paid_request_the_app_never_confirmed(): void
    {
        $ticket = $this->createTicket($this->user('anonymous'));

        $this->webhook($ticket)->assertOk();
        $this->webhook($ticket)->assertOk();

        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame(1, Payments::count());
    }

    public function test_payment_for_a_cancelled_request_is_refunded(): void
    {
        $ticket = $this->createTicket($this->user('anonymous'));
        $this->postJson("/api/v1/tickets/{$ticket->ticket_id}/cancel")->assertOk();

        $this->webhook($ticket)->assertOk();

        $this->assertSame(['pay_hook'], $this->gateway->refunded);
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_history_lists_only_the_users_finished_paid_chats_without_any_text(): void
    {
        $user = $this->user('anonymous');
        $done = $this->createTicket($user);
        $this->pay($done);
        Sanctum::actingAs($listener = $this->user('listener'));
        $this->postJson("/api/v1/tickets/{$done->id}/accept")->assertOk();
        \App\Models\ListerMessages::create(['ticket_id' => $done->ticket_id, 'sender_id' => $user->id, 'message' => 'secret words']);
        \App\Models\ListerMessages::create(['ticket_id' => $done->ticket_id, 'sender_id' => $listener->id, 'message' => 'reply']);
        $this->postJson('/api/v1/listener/end-session', ['ticket_id' => $done->ticket_id])->assertOk();

        // Refunded: nobody came.
        Sanctum::actingAs($user);
        $refunded = $this->createTicket($user);
        $this->pay($refunded);
        $this->travel(2)->hours();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();

        // Abandoned before paying, and a still-waiting one, must not show.
        $abandoned = $this->createTicket($user);
        $this->postJson("/api/v1/tickets/{$abandoned->ticket_id}/cancel")->assertOk();

        $response = $this->getJson('/api/v1/tickets/history')->assertOk();
        $rows = collect($response->json('data'));

        $this->assertSame(2, $rows->count());
        $this->assertEqualsCanonicalizing([$done->ticket_id, $refunded->ticket_id], $rows->pluck('ticket_id')->all());
        $this->assertSame(2, $rows->firstWhere('ticket_id', $done->ticket_id)['message_count']);
        $this->assertTrue($rows->firstWhere('ticket_id', $refunded->ticket_id)['refunded']);
        $this->assertFalse($rows->firstWhere('ticket_id', $done->ticket_id)['refunded']);
        $this->assertStringNotContainsString('secret words', $response->getContent());
        $this->assertStringNotContainsString('feeling sad', $response->getContent());
    }

    public function test_history_never_shows_another_users_chats(): void
    {
        $owner = $this->user('anonymous');
        $ticket = $this->createTicket($owner);
        $this->pay($ticket);
        $this->travel(2)->hours();
        $this->artisan('app:refund-unanswered-tickets')->assertSuccessful();

        Sanctum::actingAs($this->user('doctor'));
        $this->getJson('/api/v1/tickets/history')->assertOk()->assertJsonCount(0, 'data');
    }
}
