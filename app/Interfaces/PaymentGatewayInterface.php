<?php

namespace App\Interfaces;

interface PaymentGatewayInterface
{
    /**
     * Create a gateway order. $amount is in the smallest currency unit (paise).
     * Returns at least ['id' => ..., 'amount' => ..., 'currency' => ...].
     */
    public function createOrder($amount, $currency, array $notes = []);

    /**
     * $attributes: order_id, payment_id, signature.
     */
    public function verifyPayment($attributes);

    /**
     * Fetch an existing order (amount, notes, status).
     */
    public function fetchOrder(string $orderId);

    /**
     * The id of the captured payment on an order, or null if it has not been paid.
     */
    public function fetchCapturedPayment(string $orderId);

    /**
     * Whether a recent payment attempt on the order is still undecided.
     */
    public function hasPendingPayment(string $orderId);

    /**
     * Fully refund a captured payment to its original payment method.
     * Returns ['id' => refundId, 'status' => ...]; throws if the gateway rejects it.
     */
    public function refundPayment(string $paymentId, array $notes = []);
}
