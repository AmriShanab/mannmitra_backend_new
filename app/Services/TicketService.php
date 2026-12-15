<?php

namespace App\Services;

use App\Interfaces\PaymentGatewayInterface;
use App\Interfaces\TicketRepositoryInterface;
use App\Models\Payments;
use App\Models\Tickets;
use App\Notifications\TicketUpdate;
use App\Support\Language;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TicketService
{
    public function __construct(
        protected TicketRepositoryInterface $ticketRepo,
        protected PaymentGatewayInterface $paymentGateway
    ) {
    }

    /** Minutes a paid request may wait for a listener before it is refunded. */
    public function refundAfterMinutes(): int
    {
        return max(1, (int) config('services.pricing.ticket_refund_after_minutes', 30));
    }

    public function initTicket($userId, $subject, $razorpayOrderId)
    {
        return $this->ticketRepo->createTicket([
            'ticket_id' => "TKT-" . strtoupper(Str::random(10)),
            'user_id' => $userId,
            'subject' => $subject,
            'status' => 'pending_payment',
            'razorpay_order_id' => $razorpayOrderId,
        ]);
    }

    /**
     * Records a verified payment and puts the request in the listener pool. Safe to call twice
     * (the app and the Razorpay webhook both do). A payment that arrives for a request the user
     * already cancelled is refunded.
     */
    public function processPayment(string $ticketCode, string $paymentId, $amount): Tickets
    {
        return DB::transaction(function () use ($ticketCode, $paymentId, $amount) {
            $ticket = Tickets::where('ticket_id', $ticketCode)->lockForUpdate()->firstOrFail();

            if ($ticket->payment_verified) {
                return $ticket;
            }

            $cancelled = $ticket->status !== 'pending_payment';

            $ticket->update([
                'status' => $cancelled ? $ticket->status : 'open',
                'payment_verified' => true,
                'razorpay_payment_id' => $paymentId,
                'paid_at' => now(),
            ]);

            Payments::create([
                'user_id' => $ticket->user_id,
                'ticket_id' => $ticket->id,
                'transaction_id' => $paymentId,
                'amount' => $amount,
                'status' => 'paid',
            ]);

            if ($cancelled) {
                $this->refund($ticket);
            }

            return $ticket;
        });
    }

    /** Cancels a request that has not been paid for. */
    public function cancelUnpaid(string $ticketCode, int $userId): Tickets
    {
        $updated = Tickets::where('ticket_id', $ticketCode)
            ->where('user_id', $userId)
            ->where('status', 'pending_payment')
            ->update(['status' => 'closed']);

        if (!$updated) {
            throw new Exception('This request can no longer be cancelled.', 422);
        }

        return Tickets::where('ticket_id', $ticketCode)->firstOrFail();
    }

    public function acceptTicket($ticketId, $listnerId)
    {
        $result = $this->ticketRepo->assignListener($ticketId, $listnerId);
        if (!$result) {
            throw new Exception("This request is no longer waiting", 400);
        }

        $this->notifyUser($result, 'push.listener_joined_title', 'push.listener_joined_body');

        return $result;
    }

    /**
     * Refunds every paid request that no listener accepted in time.
     *
     * @return int number of requests refunded
     */
    public function refundUnanswered(): int
    {
        $cutoff = now()->subMinutes($this->refundAfterMinutes());

        $ids = Tickets::where('status', 'open')
            ->whereNull('listener_id')
            ->where('payment_verified', true)
            ->whereRaw('COALESCE(paid_at, updated_at) <= ?', [$cutoff])
            ->pluck('id');

        $count = 0;

        foreach ($ids as $id) {
            try {
                $ticket = DB::transaction(function () use ($id) {
                    // Locked so a listener cannot accept while the refund is being made.
                    $ticket = Tickets::whereKey($id)->lockForUpdate()->first();
                    if (!$ticket || $ticket->status !== 'open' || $ticket->listener_id) {
                        return null;
                    }
                    $this->refund($ticket);

                    return $ticket;
                });
            } catch (\Throwable $e) {
                // Nothing changed, so the next run tries again.
                Log::error('Listener ticket refund failed', ['ticket' => $id, 'error' => $e->getMessage()]);
                continue;
            }

            if ($ticket) {
                $count++;
                $this->notifyUser($ticket, 'push.ticket_refunded_title', 'push.ticket_refunded_body');
            }
        }

        return $count;
    }

    /** Full refund; closes the request. Throws if the gateway rejects it. */
    private function refund(Tickets $ticket): void
    {
        // Tickets paid before the payment id was stored on the ticket only have the payments row.
        $paymentId = $ticket->razorpay_payment_id
            ?: Payments::where('ticket_id', $ticket->id)->latest('id')->value('transaction_id');

        if (!$paymentId) {
            throw new Exception('No payment id is stored for this ticket.');
        }

        $refundId = null;
        try {
            $refundId = $this->paymentGateway->refundPayment($paymentId, [
                'ticket_id' => $ticket->ticket_id,
                'reason' => 'no_listener',
            ])['id'] ?? null;
        } catch (\Throwable $e) {
            // Already refunded on the Razorpay side: carry on and just close.
            if (!str_contains(strtolower($e->getMessage()), 'fully refunded')) {
                throw $e;
            }
        }

        $ticket->update([
            'status' => 'closed',
            'refund_id' => $refundId,
            'refunded_at' => now(),
        ]);

        Payments::where('ticket_id', $ticket->id)->update(['status' => 'refunded']);
    }

    /** In-app and push notification. A failure here never undoes the action that caused it. */
    private function notifyUser(Tickets $ticket, string $titleKey, string $bodyKey): void
    {
        try {
            $user = $ticket->user;
            if (!$user) {
                return;
            }

            $title = Language::text($titleKey, $user->language);
            $body = Language::text($bodyKey, $user->language);

            $user->notify(new TicketUpdate($title, $body, $ticket->ticket_id));

            if ($user->fcmToken) {
                app(NotificationService::class)->sendToUser($user->fcmToken, $title, $body, [
                    'type' => 'ticket_status',
                    'ticket_id' => $ticket->ticket_id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning("Ticket notification failed for {$ticket->ticket_id}: " . $e->getMessage());
        }
    }

    public function getPool()
    {
        return $this->ticketRepo->getUnassignedTickets();
    }

    public function getUserActiveTicket($userId)
    {
        return $this->ticketRepo->getActiveTicketByUser($userId);
    }

    /** What the app shows: the live request, or else one that was refunded in the last day. */
    public function getCurrentTicket(int $userId): ?Tickets
    {
        return $this->ticketRepo->getActiveTicketByUser($userId)
            ?? Tickets::where('user_id', $userId)
                ->where('refunded_at', '>=', now()->subDay())
                ->latest('refunded_at')
                ->first();
    }

    /**
     * A user's finished listener chats, newest first: sessions that were paid for and are now
     * closed (held, or refunded because no listener came). Carries no message text and no
     * subject, so a list of them reveals nothing private.
     */
    public function history(int $userId, int $limit = 50): array
    {
        return Tickets::where('user_id', $userId)
            ->where('status', 'closed')
            ->whereNotNull('paid_at')
            ->withCount(['messages as message_count'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (Tickets $t) => [
                'ticket_id' => $t->ticket_id,
                'created_at' => $t->created_at,
                'ended_at' => $t->updated_at,
                'refunded' => $t->refunded_at !== null,
                'message_count' => (int) $t->message_count,
            ])
            ->all();
    }

    public function getUserTicketsByStatus($userId, $status)
    {
        $validStatuses = ['open', 'closed', 'pending_payment', 'in_progress'];

        if (!in_array($status, $validStatuses)) {
            throw new \Exception("Invalid status provided. Allowed: " . implode(', ', $validStatuses), 400);
        }

        return $this->ticketRepo->getTicketsByUserIdAndStatus($userId, $status);
    }
}
