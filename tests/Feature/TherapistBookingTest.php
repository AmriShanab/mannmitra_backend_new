<?php

namespace Tests\Feature;

use App\Interfaces\PaymentGatewayInterface;
use App\Models\Appointment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TherapistBookingTest extends TestCase
{
    use RefreshDatabase;

    private $gateway;
    private User $doctor;
    private User $patient;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, 08:00 India time.
        $this->travelTo(Carbon::parse('2027-01-04 08:00:00', 'Asia/Kolkata')->utc());
        config(['services.pricing.appointment' => 499, 'services.pricing.appointment_minutes' => 60]);

        $this->gateway = new class implements PaymentGatewayInterface {
            public array $refunded = [];
            public array $pending = [];
            private int $n = 0;
            private array $orders = [];
            public function createOrder($amount, $currency, array $notes = [])
            {
                $id = 'order_' . (++$this->n);
                return $this->orders[$id] = ['id' => $id, 'amount' => $amount];
            }
            public function verifyPayment($attributes) { return true; }
            public function fetchOrder(string $orderId) { return $this->orders[$orderId]; }
            public function fetchCapturedPayment(string $orderId) { return null; }
            public function hasPendingPayment(string $orderId) { return in_array($orderId, $this->pending, true); }
            public function refundPayment(string $paymentId, array $notes = [])
            {
                $this->refunded[] = $paymentId;
                return ['id' => 'rfnd_1', 'status' => 'pending'];
            }
        };
        $this->app->instance(PaymentGatewayInterface::class, $this->gateway);

        $this->doctor = $this->user('doctor');
        $this->patient = $this->user('anonymous');

        Sanctum::actingAs($this->doctor);
        $this->putJson('/api/v1/therapist/me', [
            'qualification' => 'MD Psychiatry',
            'hours' => [['weekday' => 1, 'start' => '09:00', 'end' => '13:00']],
        ])->assertOk();
        Sanctum::actingAs($this->patient);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => $role . Str::random(3), 'email' => Str::random(8) . '@example.com', 'password' => 'secret-pass',
            'anonymous_id' => (string) Str::uuid(), 'role' => $role, 'language' => 'en',
        ]);
    }

    private function slots(): array
    {
        return $this->getJson("/api/v1/therapists/{$this->doctor->id}/slots")->assertOk()->json('data.slots');
    }

    private function book(string $time = '2027-01-04 11:00:00')
    {
        return $this->postJson('/api/v1/appointments/create', [
            'scheduled_at' => $time, 'psychiatrist_id' => $this->doctor->id,
        ]);
    }

    private function pay(string $appointmentId, string $paymentId = 'pay_1')
    {
        return $this->postJson('/api/v1/appointments/pay-confirm', [
            'appointment_id' => $appointmentId, 'payment_id' => $paymentId, 'signature' => 'sig',
        ]);
    }

    public function test_only_therapists_with_hours_are_listed(): void
    {
        $this->user('doctor');

        $this->getJson('/api/v1/therapists')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.qualification', 'MD Psychiatry');
    }

    public function test_slots_follow_weekly_hours_with_two_hours_notice(): void
    {
        $slots = $this->slots();

        // Today 09:00 is too soon; 10:00 is exactly two hours away.
        $this->assertSame(['2027-01-04 10:00:00', '2027-01-04 11:00:00', '2027-01-04 12:00:00', '2027-01-11 09:00:00'], array_slice($slots, 0, 4));
    }

    public function test_patients_cannot_edit_therapist_hours(): void
    {
        $this->putJson('/api/v1/therapist/me', ['hours' => []])->assertStatus(403);
    }

    public function test_payment_confirms_the_appointment_without_acceptance(): void
    {
        $id = $this->book()->assertCreated()->json('data.appointment.appointment_id');

        $this->pay($id)->assertOk()->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.psychiatrist.name', $this->doctor->name);

        $this->assertSame(1, $this->patient->notifications()->count());
        $this->assertSame(1, $this->doctor->notifications()->count());
        $this->assertNotContains('2027-01-04 11:00:00', $this->slots());
    }

    public function test_a_slot_is_held_while_someone_pays_then_released(): void
    {
        $this->book()->assertCreated();

        Sanctum::actingAs($this->user('anonymous'));
        $this->assertNotContains('2027-01-04 11:00:00', $this->slots());
        $this->book()->assertStatus(409);

        $this->travel(11)->minutes();
        $this->book()->assertCreated();
    }

    public function test_times_outside_the_hours_are_rejected(): void
    {
        $this->book('2027-01-04 15:00:00')->assertStatus(409);
        $this->book('2027-01-05 11:00:00')->assertStatus(409);
        $this->assertSame(0, Appointment::count());
    }

    public function test_late_payer_is_refunded_when_the_slot_was_sold(): void
    {
        $first = $this->book()->json('data.appointment.appointment_id');

        $this->travel(11)->minutes();
        Sanctum::actingAs($this->user('anonymous'));
        $second = $this->book()->json('data.appointment.appointment_id');
        $this->pay($second, 'pay_2')->assertOk();

        Sanctum::actingAs($this->patient);
        $this->pay($first)->assertStatus(409);
        $this->assertSame(['pay_1'], $this->gateway->refunded);
    }

    public function test_pending_payment_blocks_a_second_charge(): void
    {
        $this->book()->assertCreated();
        $this->gateway->pending = ['order_1'];

        $this->getJson('/api/v1/appointments/current')->assertJsonPath('data.payment_state', 'processing')
            ->assertJsonPath('data.psychiatrist.name', $this->doctor->name);
        $this->book()->assertStatus(409);
    }

    public function test_unpaid_booking_cannot_be_joined(): void
    {
        $id = $this->book()->json('data.appointment.appointment_id');

        $this->getJson("/api/v1/appointments/{$id}/join")->assertStatus(403);
    }

    public function test_therapist_cancellation_refunds_the_patient(): void
    {
        $id = $this->book()->json('data.appointment.appointment_id');
        $this->pay($id)->assertOk();

        Sanctum::actingAs($this->user('doctor'));
        $this->postJson("/api/v1/appointments/{$id}/therapist-cancel")->assertStatus(404);

        Sanctum::actingAs($this->doctor);
        $this->postJson("/api/v1/appointments/{$id}/therapist-cancel")->assertOk();

        $this->assertSame(['pay_1'], $this->gateway->refunded);
        $this->assertSame('cancelled', Appointment::first()->status);
    }
}
