<?php

namespace App\Http\Controllers;

use App\Interfaces\PaymentGatewayInterface;
use App\Models\ListenerTickets;
use App\Services\TicketService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Models\Tickets;

class TicketController extends Controller
{
    use ApiResponse;

    protected $ticketService;
    protected $paymentGateway;

    public function __construct(TicketService $ticketService, PaymentGatewayInterface $paymentGateway)
    {
        $this->ticketService = $ticketService;
        $this->paymentGateway = $paymentGateway;
    }

    public function create(Request $request)
    {
        $request->validate(['subject' => 'required|string|max:500']);
        $user = Auth::user();

        if ($this->ticketService->getUserActiveTicket($user->id)) {
            return $this->errorResponse('You already have an active ticket !! Please Continue with the existing ticket', 400);
        }

        $amount = (int) config('services.pricing.ticket');

        try {
            $order = $this->paymentGateway->createOrder($amount * 100, 'INR', [
                'type' => 'ticket',
                'user_id' => (string) $user->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Razorpay order creation failed (ticket): ' . $e->getMessage());
            return $this->errorResponse('Unable to start payment. Please try again.', 502);
        }

        $ticket = $this->ticketService->initTicket($user->id, $request->subject, $order['id']);

        return $this->successResponse([
            'ticket' => $ticket,
            'payment_data' => $order
        ], 'Ticket created successfully');
    }

    public function paymentSuccess(Request $request)
    {
        $request->validate([
            'ticket_id' => 'required',
            'payment_id' => 'required',
            'signature' => 'required'
        ]);

        $ticket = Tickets::where('ticket_id', $request->ticket_id)
            ->where('user_id', Auth::id())
            ->first();

        if (!$ticket || !$ticket->razorpay_order_id) {
            return $this->errorResponse('Ticket not found', 404);
        }

        if ($ticket->payment_verified) {
            return $this->successResponse($ticket, 'Payment already verified');
        }

        $isValid = $this->paymentGateway->verifyPayment([
            'order_id' => $ticket->razorpay_order_id,
            'payment_id' => $request->payment_id,
            'signature' => $request->signature
        ]);

        if (!$isValid) return $this->errorResponse('Invalid payment', 400);

        $ticket = $this->ticketService->processPayment($request->ticket_id, $request->payment_id, config('services.pricing.ticket'));
        return $this->successResponse($ticket, 'Payment verified');
    }

    /** What the app shows before payment. The price is decided here, never in the app. */
    public function info()
    {
        return $this->successResponse([
            'price' => (int) config('services.pricing.ticket'),
            'currency' => 'INR',
            'refund_after_minutes' => $this->ticketService->refundAfterMinutes(),
            'key' => config('services.razorpay.key'),
        ], 'Listener session details');
    }

    public function current()
    {
        return $this->successResponse($this->ticketService->getCurrentTicket(Auth::id()), 'Current request');
    }

    public function cancel($ticketCode)
    {
        try {
            $ticket = $this->ticketService->cancelUnpaid($ticketCode, Auth::id());
            return $this->successResponse($ticket, 'Request cancelled');
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    public function listOpen()
    {
        $tickets = $this->ticketService->getPool();
        return $this->successResponse($tickets, 'Open tickets retrieved successfully');
    }

    public function accept($id)
    {
        try {
            $ticket = $this->ticketService->acceptTicket($id, Auth::id());
            return $this->successResponse($ticket, 'Ticket accepted successfully');
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    public function history()
    {
        return $this->successResponse($this->ticketService->history(Auth::id()), 'Past conversations');
    }

    public function getTicketsByStatus($status)
    {
        try {
            $userId = Auth::id();
            $tickets = $this->ticketService->getUserTicketsByStatus($userId, $status);
            return $this->successResponse($tickets, "Tickets with status '$status' retrieved successfully");
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode() ?: 500);
        }
    }
}
