<?php

namespace Tests\Feature;

use App\Interfaces\PaymentGatewayInterface;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppointmentPaymentTest extends TestCase
{
    use RefreshDatabase;

    private $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pricing.appointment' => 499,
            'services.pricing.appointment_refund_hours' => 2,
            'services.razorpay.webhook_secret' => 'hook-secret',
        ]);

        $this->gateway = new class implements PaymentGatewayInterface {
            public array $orders = [];
            public array $captured = [];
            public array $pending = [];
            public array $refunded = [];
            public function createOrder($amount, $currency, array $notes = [])
            {
                $id = 'order_' . (count($this->orders) + 1);
                $this->orders[$id] = ['id' => $id, 'amount' => $amount, 'notes' => $notes];
                return $this->orders[$id];
            }
            public function verifyPayment($attributes) { return true; }
            public function fetchOrder(string $orderId) { return $this->orders[$orderId]; }
            public function fetchCapturedPayment(string $orderId) { return $this->captured[$orderId] ?? null; }
            public function hasPendingPayment(string $id) { return in_array($id, $this->pending, true); }
            public function refundPayment(string $paymentId, array $notes = [])
            {
                $this->refunded[] = $paymentId;
                return ['id' => 'rfnd_1', 'status' => 'pending'];
            }
        };
        $this->app->instance(PaymentGatewayInterface::class, $this->gateway);

        Sanctum::actingAs(User::create([
            'name' => 'p', 'email' => 'p@example.com', 'password' => 'secret-pass',
            'anonymous_id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'anonymous', 'language' => 'en',
        ]));
    }

    private function book(int $hoursAhead = 48)
    {
        return $this->postJson('/api/v1/appointments/create', [
            'scheduled_at' => now('Asia/Kolkata')->addHours($hoursAhead)->format('Y-m-d H:i:s'),
        ]);
    }

    private function booked(int $hoursAhead = 48): Appointment
    {
        $id = $this->book($hoursAhead)->assertCreated()->json('data.appointment.appointment_id');

        return Appointment::where('appointment_id', $id)->firstOrFail();
    }

    private function confirm(Appointment $apt)
    {
        return $this->postJson('/api/v1/appointments/pay-confirm', [
            'appointment_id' => $apt->appointment_id, 'payment_id' => 'pay_1', 'signature' => 'sig',
        ]);
    }

    private function webhook(Appointment $apt)
    {
        $body = json_encode(['event' => 'order.paid', 'payload' => [
            'order' => ['entity' => ['id' => $apt->razorpay_order_id, 'amount' => 49900, 'notes' => ['type' => 'appointment']]],
            'payment' => ['entity' => ['id' => 'pay_1']],
        ]]);

        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'hook-secret'),
        ], $body);
    }

    public function test_info_gives_the_server_price(): void
    {
        $this->getJson('/api/v1/appointments/info')->assertOk()
            ->assertJsonPath('data.price', 499)->assertJsonPath('data.refund_hours', 2);
    }

    public function test_retrying_reuses_the_unpaid_booking(): void
    {
        $first = $this->booked();
        $second = $this->booked();

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Appointment::count());
        $this->assertCount(1, $this->gateway->orders);
    }

    public function test_unpaid_booking_is_reported_but_not_in_history(): void
    {
        $apt = $this->booked();

        $this->getJson('/api/v1/appointments/current')->assertOk()
            ->assertJsonPath('data.appointment_id', $apt->appointment_id)
            ->assertJsonPath('data.status', 'pending_payment');
        $this->getJson('/api/v1/appointments/my-history')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_webhook_confirms_and_repeats_are_harmless(): void
    {
        $apt = $this->booked();

        $this->webhook($apt)->assertOk();
        $this->webhook($apt)->assertOk();
        $this->confirm($apt)->assertOk();

        $this->assertSame('pending', $apt->fresh()->status);
        $this->assertSame('pay_1', $apt->fresh()->razorpay_payment_id);
        $this->assertSame([], $this->gateway->refunded);
    }

    public function test_payment_the_app_never_reported_is_recovered(): void
    {
        $apt = $this->booked();
        $this->gateway->captured[$apt->razorpay_order_id] = 'pay_1';

        $this->artisan('app:reconcile-appointments')->assertSuccessful();

        $this->assertSame('pending', $apt->fresh()->status);
    }

    public function test_retry_after_a_successful_but_unreported_payment_does_not_charge_again(): void
    {
        $apt = $this->booked();
        $this->gateway->captured[$apt->razorpay_order_id] = 'pay_1';

        $this->book()->assertStatus(409);

        $this->assertSame('pending', $apt->fresh()->status);
        $this->assertCount(1, $this->gateway->orders);
    }

    public function test_second_active_booking_is_rejected(): void
    {
        $this->confirm($this->booked())->assertOk();

        $this->book()->assertStatus(409);
        $this->assertSame(1, Appointment::count());
    }

    public function test_unpaid_booking_can_be_cancelled_without_a_refund(): void
    {
        $apt = $this->booked();

        $this->postJson("/api/v1/appointments/{$apt->appointment_id}/cancel-request")
            ->assertOk()->assertJsonPath('result', 'discarded');

        $this->assertSame('cancelled', $apt->fresh()->status);
        $this->assertSame([], $this->gateway->refunded);
    }

    public function test_money_paid_on_a_cancelled_booking_is_refunded(): void
    {
        $apt = $this->booked();
        $apt->update(['status' => 'cancelled']);

        $this->webhook($apt)->assertOk();

        $this->assertSame('cancelled', $apt->fresh()->status);
        $this->assertSame(['pay_1'], $this->gateway->refunded);
        $this->getJson('/api/v1/appointments/current')->assertJsonPath('data.refund_id', 'rfnd_1');
    }

    public function test_unaccepted_booking_is_refunded_two_hours_before_the_session(): void
    {
        $apt = $this->booked(48);
        $this->confirm($apt)->assertOk();

        $this->travel(45)->hours();
        $this->artisan('app:reconcile-appointments');
        $this->assertSame('pending', $apt->fresh()->status);

        $this->travel(2)->hours();
        $this->artisan('app:reconcile-appointments');
        $this->assertSame('cancelled', $apt->fresh()->status);
        $this->assertSame(['pay_1'], $this->gateway->refunded);
    }

    public function test_short_notice_booking_gets_two_hours_after_payment(): void
    {
        $apt = $this->booked(3);
        $this->confirm($apt)->assertOk();

        $this->travel(90)->minutes();
        $this->artisan('app:reconcile-appointments');
        $this->assertSame('pending', $apt->fresh()->status);

        $this->travel(40)->minutes();
        $this->artisan('app:reconcile-appointments');
        $this->assertSame('cancelled', $apt->fresh()->status);
    }
}
