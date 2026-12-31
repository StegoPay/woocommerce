<?php
/**
 * Everything the plugin needs from WordPress and WooCommerce, behind one interface so the logic can be tested
 * without them.
 */

namespace StegoPay\Woo;

interface Store
{
    /**
     * ['id', 'key' (order key), 'total' (decimal string), 'currency', 'needs_payment' (bool), 'status'] or null.
     */
    public function order(int $id): ?array;

    /** US dollars per one unit of $currency, as a decimal string, or null when no rate can be had right now. */
    public function usdRate(string $currency): ?string;

    /** The newest payment this plugin made for the order: ['payment_id', 'amount_usd', 'amount', 'currency', 'created_at'] or null. */
    public function lastPayment(int $orderId): ?array;

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void;

    /** Atomically mark a payment as handled. True only for the one caller that gets to record it. */
    public function claim(string $paymentId): bool;

    /** Undo claim() when recording failed, so a retried webhook can try again. */
    public function unclaim(string $paymentId): void;

    /** Mark the order paid (WooCommerce's payment_complete) with the payment id as the transaction id. */
    public function complete(int $orderId, string $paymentId, string $note): void;

    /** Put the order on hold for the merchant to look at, with a note saying why. */
    public function hold(int $orderId, string $note): void;

    /** A private order note. */
    public function note(int $orderId, string $note): void;

    /** WooCommerce's log (WooCommerce > Status > Logs, source "stegopay"). */
    public function log(string $level, string $message, array $context = []): void;
}
