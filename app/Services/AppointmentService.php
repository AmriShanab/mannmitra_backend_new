<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\User;
use App\Support\Language;
use Carbon\Carbon;
use Exception;
use App\Interfaces\PaymentGatewayInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AppointmentService
{
    public function __construct(protected PaymentGatewayInterface $paymentGateway)
    {
    }

    public function price(): int
    {
        return (int) config('services.pricing.appointment');
    }

    public function refundHours(): int
    {
        return max(1, (int) config('services.pricing.appointment_refund_hours', 2));
    }

    /**
     * Starts a booking, or picks up the patient's unpaid one so that retrying a failed
     * payment never creates a second booking.
     *
     * @return array{appointment: Appointment, order_id: string, amount: int}
     */
    public function startBooking($user, array $data): array
    {
        $amount = $this->price() * 100;

        // The last attempt may have been paid even though the app saw an error.
        $last = $this->unpaidFor($user->id);
        if ($last && $this->reconcile($last)->status === 'pending') {
            throw new Exception('Your earlier payment went through, so your appointment is already booked.', 409);
        }

        return DB::transaction(function () use ($user, $data, $amount) {
            // One booking request at a time per patient (double taps, two devices).
            User::whereKey($user->id)->lockForUpdate()->first();

            $active = Appointment::where('user_id', $user->id)
                ->whereIn('status', ['pending', 'confirmed'])
                ->where('scheduled_at', '>', Carbon::now('Asia/Kolkata')->subHour()->format('Y-m-d H:i:s'))
                ->exists();
            if ($active) {
                throw new Exception('You already have an active appointment.', 409);
            }

            $unpaid = $this->unpaidFor($user->id);
            if ($unpaid) {
                $order = $this->paymentGateway->fetchOrder($unpaid->razorpay_order_id);
                if (($order['amount'] ?? null) == $amount) {
                    $unpaid->update([
                        'scheduled_at' => $this->wallClock($data['scheduled_at']),
                        'mode' => $data['mode'] ?? 'video',
                        'notes' => $data['notes'] ?? null,
                    ]);
                    return ['appointment' => $unpaid, 'order_id' => $unpaid->razorpay_order_id, 'amount' => $amount];
                }
                // The price changed since: that order can no longer be used.
                $unpaid->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            }

            $order = $this->paymentGateway->createOrder($amount, 'INR', [
                'type' => 'appointment',
                'user_id' => (string) $user->id,
            ]);

            return ['appointment' => $this->createRequest($user, $data, $order['id']), 'order_id' => $order['id'], 'amount' => $amount];
        });
    }

    public function createRequest($user, $data, $razorpayOrderId)
    {
        return Appointment::create([
            'appointment_id' => 'APT-' . strtoupper(Str::random(8)),
            'user_id' => $user->id,
            'scheduled_at' => $this->wallClock($data['scheduled_at']),
            'mode' => $data['mode'] ?? 'video',
            'notes' => $data['notes'] ?? null,
            'meeting_link' => 'MEET-' . strtoupper(Str::random(12)),
            'status' => 'pending_payment',
            'razorpay_order_id' => $razorpayOrderId,
        ]);
    }

    /**
     * Records a verified payment. Safe to call repeatedly (app, webhook and scheduler all do).
     * Money that arrives for a booking that was cancelled, or whose time has passed, is refunded.
     * Replaying a payment never revives an appointment.
     */
    public function processPayment($appointmentId, $paymentId)
    {
        $late = false;

        $appointment = DB::transaction(function () use ($appointmentId, $paymentId, &$late) {
            $appointment = Appointment::where('appointment_id', $appointmentId)->lockForUpdate()->firstOrFail();

            if ($appointment->razorpay_payment_id === $paymentId) {
                return $appointment;
            }
            if ($appointment->razorpay_payment_id || !in_array($appointment->status, ['pending_payment', 'cancelled'], true)) {
                throw new Exception('This appointment has already been paid for or is no longer active.', 409);
            }

            $late = $appointment->status === 'cancelled' || $this->startsAt($appointment)->isPast();

            $appointment->fill(['razorpay_payment_id' => $paymentId, 'paid_at' => now()]);
            $appointment->transaction_id = $paymentId;

            if ($late) {
                $appointment->save();
                $this->cancelAndRefund($appointment);
            } else {
                $appointment->status = 'pending';
                $appointment->save();
            }

            return $appointment;
        });

        if ($late) {
            $this->notifyRefunded($appointment);
        }

        return $appointment->fresh();
    }

    /** Asks the gateway about an unpaid booking, in case the app never reported the payment. */
    public function reconcile(Appointment $appointment): Appointment
    {
        if (!$appointment->razorpay_payment_id && $appointment->razorpay_order_id) {
            $paymentId = $this->paymentGateway->fetchCapturedPayment($appointment->razorpay_order_id);
            if ($paymentId) {
                return $this->processPayment($appointment->appointment_id, $paymentId);
            }
        }

        return $appointment->fresh();
    }

    public function reconcileUnpaid(): int
    {
        $rows = Appointment::whereIn('status', ['pending_payment', 'cancelled'])
            ->whereNull('razorpay_payment_id')
            ->whereNotNull('razorpay_order_id')
            ->where('created_at', '>', now()->subDays(3))
            ->get();

        $count = 0;
        foreach ($rows as $row) {
            try {
                $count += $this->reconcile($row)->razorpay_payment_id ? 1 : 0;
            } catch (\Throwable $e) {
                Log::error('Appointment reconcile failed', ['appointment' => $row->appointment_id, 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /**
     * When a paid request that no therapist has accepted is refunded: some hours before the
     * session. Short-notice bookings get that long after payment, but never past the session.
     */
    public function refundDeadline(Appointment $appointment): Carbon
    {
        $hours = $this->refundHours();
        $start = $this->startsAt($appointment);
        $paid = Carbon::parse($appointment->paid_at ?? $appointment->created_at);

        $before = $start->copy()->subHours($hours);
        $grace = $paid->copy()->addHours($hours)->min($start);

        return $before->max($grace);
    }

    public function refundUnaccepted(): int
    {
        $rows = Appointment::where('status', 'pending')
            ->whereNull('psychiatrist_id')
            ->whereNotNull('razorpay_payment_id')
            ->get()
            ->filter(fn (Appointment $a) => $this->refundDeadline($a)->isPast());

        $count = 0;
        foreach ($rows as $row) {
            try {
                $done = DB::transaction(function () use ($row) {
                    $appointment = Appointment::whereKey($row->id)->lockForUpdate()->first();
                    // A therapist may have accepted it in the meantime.
                    if (!$appointment || $appointment->status !== 'pending' || $appointment->psychiatrist_id) {
                        return null;
                    }
                    $this->cancelAndRefund($appointment);
                    return $appointment;
                });

                if ($done) {
                    $this->notifyRefunded($done);
                    $count++;
                }
            } catch (\Throwable $e) {
                Log::error('Appointment auto refund failed', ['appointment' => $row->appointment_id, 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /** The booking the patient still has to know about: unpaid, or recently refunded. */
    public function currentAttention(int $userId): ?Appointment
    {
        $unpaid = $this->unpaidFor($userId);
        if ($unpaid) {
            try {
                $unpaid = $this->reconcile($unpaid);
            } catch (\Throwable $e) {
                Log::warning('Appointment status check failed: ' . $e->getMessage());
            }
            if ($unpaid->status === 'pending_payment' && $this->startsAt($unpaid)->isFuture()) {
                return $unpaid;
            }
        }

        $latest = Appointment::where('user_id', $userId)->latest('updated_at')->latest('id')->first();

        return $latest && $latest->status === 'cancelled' && $latest->refund_id
            && $latest->cancelled_at && Carbon::parse($latest->cancelled_at)->gt(now()->subDays(7))
            ? $latest : null;
    }

    private function unpaidFor(int $userId): ?Appointment
    {
        return Appointment::where('user_id', $userId)
            ->where('status', 'pending_payment')
            ->whereNotNull('razorpay_order_id')
            ->latest('id')
            ->first();
    }

    /** scheduled_at is stored as Indian wall-clock time. */
    private function wallClock(string $value): string
    {
        return Carbon::parse($value, 'Asia/Kolkata')->format('Y-m-d H:i:s');
    }

    private function startsAt(Appointment $appointment): Carbon
    {
        return Carbon::parse($appointment->scheduled_at, 'Asia/Kolkata');
    }

    private function notifyRefunded(Appointment $appointment): void
    {
        try {
            $user = $appointment->user;
            if ($user?->fcmToken) {
                app(NotificationService::class)->sendToUser(
                    $user->fcmToken,
                    Language::text('push.appointment_refunded_title', $user->language),
                    Language::text('push.appointment_refunded_body', $user->language),
                    ['type' => 'appointment_refund'],
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Appointment refund notification failed: ' . $e->getMessage());
        }
    }

    public function acceptRequest($appointmentId, $psychiatristId)
    {
        // Conditional update so two psychiatrists accepting at once cannot both win.
        $updated = Appointment::where('appointment_id', $appointmentId)
            ->where('status', 'pending')
            ->whereNull('psychiatrist_id')
            ->update([
                'psychiatrist_id' => $psychiatristId,
                'status' => 'confirmed',
            ]);

        if (!$updated) {
            throw new \Exception('The Appointment is no longer available.', 400);
        }

        return Appointment::where('appointment_id', $appointmentId)->firstOrFail();
    }

    /**
     * Patient asks to cancel. Before a psychiatrist has accepted, nobody needs to approve, so it is
     * cancelled and refunded straight away. After acceptance, the psychiatrist must allow it.
     *
     * @return array{result: string, appointment: Appointment}  result: 'cancelled' | 'requested'
     */
    public function requestCancellation(string $appointmentId, int $userId): array
    {
        $unpaid = Appointment::where('appointment_id', $appointmentId)
            ->where('user_id', $userId)->where('status', 'pending_payment')->first();
        if ($unpaid) {
            // If it was paid after all, carry on below and refund it.
            $this->reconcile($unpaid);
        }

        return DB::transaction(function () use ($appointmentId, $userId) {
            $appointment = Appointment::where('appointment_id', $appointmentId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$appointment) {
                throw new Exception('Appointment not found.', 404);
            }
            if ($appointment->status === 'pending_payment') {
                $appointment->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                return ['result' => 'discarded', 'appointment' => $appointment->fresh()];
            }
            if (!in_array($appointment->status, ['pending', 'confirmed'], true)) {
                throw new Exception('This appointment can no longer be cancelled.', 422);
            }
            if (Carbon::parse($appointment->scheduled_at, 'Asia/Kolkata')->lte(Carbon::now('Asia/Kolkata'))) {
                throw new Exception('This appointment has already started.', 422);
            }

            if ($appointment->status === 'pending') {
                $this->cancelAndRefund($appointment);
                return ['result' => 'cancelled', 'appointment' => $appointment->fresh()];
            }

            if (!$appointment->cancel_requested_at) {
                $appointment->update(['cancel_requested_at' => now()]);
            }

            return ['result' => 'requested', 'appointment' => $appointment->fresh()];
        });
    }

    /**
     * The assigned psychiatrist allows or declines a cancellation request.
     * Approving cancels the appointment and starts a full refund. If the refund call fails,
     * nothing changes, so the psychiatrist can simply try again.
     */
    public function decideCancellation(string $appointmentId, int $psychiatristId, bool $approve): Appointment
    {
        return DB::transaction(function () use ($appointmentId, $psychiatristId, $approve) {
            $appointment = Appointment::where('appointment_id', $appointmentId)
                ->where('psychiatrist_id', $psychiatristId)
                ->lockForUpdate()
                ->first();

            if (!$appointment) {
                throw new Exception('Appointment not found.', 404);
            }
            if ($appointment->status !== 'confirmed' || !$appointment->cancel_requested_at) {
                throw new Exception('There is no open cancellation request for this appointment.', 422);
            }

            if (!$approve) {
                $appointment->update(['cancel_requested_at' => null]);
                return $appointment->fresh();
            }

            $this->cancelAndRefund($appointment);
            return $appointment->fresh();
        });
    }

    /** Marks the appointment cancelled and refunds the payment in full. Throws if the refund fails. */
    private function cancelAndRefund(Appointment $appointment): void
    {
        $refund = null;

        if ($appointment->razorpay_payment_id && !$appointment->refund_id) {
            try {
                $refund = $this->paymentGateway->refundPayment($appointment->razorpay_payment_id, [
                    'appointment_id' => $appointment->appointment_id,
                    'reason' => 'appointment_cancelled',
                ]);
            } catch (\Throwable $e) {
                // Already refunded on the Razorpay side: carry on and just cancel.
                if (!str_contains(strtolower($e->getMessage()), 'fully refunded')) {
                    Log::error('Appointment refund failed', ['appointment' => $appointment->appointment_id, 'error' => $e->getMessage()]);
                    throw new Exception('The refund could not be started (' . $e->getMessage() . '). Nothing was changed.', 502);
                }
            }
        }

        $appointment->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancel_requested_at' => null,
            'refund_id' => $refund['id'] ?? $appointment->refund_id,
            'refund_status' => $refund || $appointment->refund_id ? 'initiated' : null,
            'refund_initiated_at' => $refund ? now() : $appointment->refund_initiated_at,
        ]);
    }
}
