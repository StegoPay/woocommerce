<?php
/**
 * The plugin's logic, free of WordPress (that lives in WooStore and the gateway class), so it can be tested
 * on its own.
 *
 * Flow: placing an order creates (or reuses) a hosted-checkout payment priced in US dollars and sends the
 * customer there. Webhooks come back to ?wc-api=stegopay. A paid payment is read back through the API with
 * our own key before the order is marked paid, and each payment is recorded once.
 */

namespace StegoPay\Woo;

final class Logic
{
    const VERSION = '0.1.0';
    const POWERED_BY_URL = 'https://stegopay.com';
    const DEFAULT_API = 'https://api.stegopay.com';
    const MIN_USD = '0.50';
    const REUSE_SECONDS = 20 * 3600;   // payment links last 24 h; start a new one well before that
    const SIG_MAX_AGE = 300;
    const OPEN = ['open', 'pending', 'confirming', 'underpaid_pending'];

    /** The settings for the active mode, from the gateway's options. */
    public static function settings(array $o, ?bool $test = null): array
    {
        $yes = function ($v, string $default) {
            return in_array(strtolower((string) ($v ?? $default)), ['yes', 'on', '1', 'true'], true);
        };
        if ($test === null) {
            $test = $yes($o['test_mode'] ?? null, 'no');
        }
        return [
            'test' => $test,
            'key' => trim((string) ($test ? ($o['test_api_key'] ?? '') : ($o['live_api_key'] ?? ''))),
            'secret' => trim((string) ($test ? ($o['test_webhook_secret'] ?? '') : ($o['live_webhook_secret'] ?? ''))),
            'accept_late' => $yes($o['accept_late'] ?? null, 'yes'),
            'powered_by' => $yes($o['powered_by'] ?? null, 'yes'),
            'api' => self::apiBase(trim((string) ($o['api_base'] ?? ''))),
        ];
    }

    /**
     * The small, muted "Powered by StegoPay" line shown under the payment option at checkout, or '' when the merchant
     * switched it off. Fixed HTML: nothing in it comes from the shop or the buyer.
     */
    public static function poweredBy(array $s): string
    {
        if (empty($s['powered_by'])) {
            return '';
        }
        return '<p class="crypto-powered-by" style="margin:4px 0 0;font-size:12px;line-height:1.4;opacity:.7">Powered by '
            . '<a href="' . self::POWERED_BY_URL . '" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline">StegoPay</a></p>';
    }

    private static function apiBase(string $base): string
    {
        if (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $base)) {
            return $base;
        }
        // Local tests only: plain http to this machine, when the server's environment allows it.
        if (getenv('STEGOPAY_WOO_ALLOW_LOCAL_HTTP') === '1' && preg_match('#^http://127\.0\.0\.1:\d+$#', $base)) {
            return $base;
        }
        return self::DEFAULT_API;
    }

    /** Order total -> US dollars. Throws \RuntimeException with a customer-safe message. */
    public static function toUsd(string $amount, string $currency, Store $w): string
    {
        if ($currency === 'USD') {
            return Money::norm($amount);
        }
        $rate = $w->usdRate($currency);
        if ($rate === null) {
            $w->log('error', 'no exchange rate to US dollars for ' . $currency);
            throw new \RuntimeException('Crypto payments are unavailable right now. Please try again in a few minutes.');
        }
        return Money::toUsd(Money::norm($amount), $rate);
    }

    /**
     * The order's checkout link: a payment made for it in the last 20 hours with the same amount and still open,
     * or a new one. Throws \RuntimeException with a customer-safe message.
     *
     * @param array $urls ['success' => thank-you page, 'cancel' => the order's pay page]
     */
    public static function startPayment(int $orderId, array $urls, array $s, Client $api, Store $w, int $now): string
    {
        if ($s['key'] === '' || $s['secret'] === '') {
            throw new \RuntimeException('This payment method is not set up yet. Please choose another one.');
        }
        $o = $w->order($orderId);
        if (!$o) {
            throw new \RuntimeException('Order not found.');
        }
        if (!$o['needs_payment']) {
            throw new \RuntimeException('This order is not awaiting payment.');
        }
        $amount = Money::norm($o['total']);
        $usd = self::toUsd($amount, $o['currency'], $w);
        if (Money::cmp($usd, self::MIN_USD) < 0) {
            throw new \RuntimeException('This amount is too small to pay in crypto.');
        }

        $last = $w->lastPayment($orderId);
        if ($last && $last['amount'] === $amount && $last['currency'] === $o['currency']
            && $now - (int) $last['created_at'] < self::REUSE_SECONDS) {
            try {
                $p = $api->getPayment($last['payment_id']);
                if (in_array($p['status'] ?? '', self::OPEN, true)) {
                    return (string) $p['checkout_url'];
                }
            } catch (ApiError $e) {
                // fall through and start a new payment
            }
        }

        $body = [
            'amount_usd' => $usd,
            'description' => 'Order #' . $orderId,
            'metadata' => ['wc_order_id' => $orderId, 'wc_order_key' => (string) $o['key'], 'amount' => $amount, 'currency' => $o['currency']],
        ];
        foreach (['success' => 'success_url', 'cancel' => 'cancel_url'] as $k => $field) {
            if (isset($urls[$k]) && preg_match('#^https?://#i', (string) $urls[$k])) {
                $body[$field] = (string) $urls[$k];
            }
        }
        try {
            $p = $api->createPayment($body);
        } catch (ApiError $e) {
            $w->log('error', 'could not create the payment: ' . $e->getMessage(), ['order' => $orderId]);
            throw new \RuntimeException('Crypto payments are unavailable right now. Please try again in a few minutes.');
        }
        $w->savePayment($orderId, (string) $p['payment_id'], $usd, $amount, $o['currency'], $now);
        $w->note($orderId, sprintf('Crypto payment %s started for %s USD (%s %s).', $p['payment_id'], $usd, $amount, $o['currency']));
        return (string) $p['checkout_url'];
    }

    // ------------------------------------------------------------------ webhooks

    public static function verify(string $raw, ?string $ts, ?string $sig, string $secret, int $now): bool
    {
        return $secret !== '' && $ts !== null && $sig !== null && preg_match('/^\d{1,12}$/', $ts)
            && abs($now - (int) $ts) <= self::SIG_MAX_AGE
            && hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), strtolower(trim($sig)));
    }

    /** Settings of the mode (live or test) whose webhook secret signed this request, or null. */
    public static function webhookMode(array $o, string $raw, ?string $ts, ?string $sig, int $now): ?array
    {
        foreach ([false, true] as $test) {
            $s = self::settings($o, $test);
            if (self::verify($raw, $ts, $sig, $s['secret'], $now)) {
                return $s;
            }
        }
        return null;
    }

    /** Returns [http status, short text]. */
    public static function webhook(string $raw, ?string $ts, ?string $sig, array $s, Client $api, Store $w, int $now): array
    {
        if (!self::verify($raw, $ts, $sig, $s['secret'], $now)) {
            return [401, 'bad signature'];
        }
        $ev = json_decode($raw, true);
        if (!is_array($ev) || !is_string($ev['type'] ?? null) || !is_array($ev['data'] ?? null)) {
            return [400, 'bad body'];
        }
        $type = $ev['type'];
        if (strpos($type, 'payment.') !== 0) {
            return [200, 'ignored'];
        }
        $pid = (string) ($ev['data']['payment_id'] ?? '');

        // Don't trust the webhook's copy: read the payment back with our own key.
        try {
            $p = $api->getPayment($pid);
        } catch (ApiError $e) {
            return [503, 'could not confirm the payment'];   // retried later
        }
        $meta = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
        $orderId = (int) ($meta['wc_order_id'] ?? 0);
        $o = $orderId > 0 ? $w->order($orderId) : null;
        if (!$o || !is_string($meta['wc_order_key'] ?? null) || !hash_equals((string) $o['key'], $meta['wc_order_key'])
            || !is_string($meta['amount'] ?? null) || !is_string($meta['currency'] ?? null)) {
            $w->log('warning', 'webhook for a payment that is not one of this store\'s orders', self::summary($p));
            return [200, 'ignored'];
        }
        $status = (string) ($p['status'] ?? '');
        $what = self::describe($p);

        if (!in_array($status, ['paid', 'paid_late'], true)) {
            if ($type === 'payment.underpaid' && $status === 'underpaid') {
                $w->hold($orderId, "Crypto payment $pid ended short: $what. Contact the customer for the rest, or refund what arrived.");
            } elseif ($type === 'payment.confirming') {
                $w->note($orderId, "Crypto payment $pid seen, waiting for network confirmations: $what.");
            } elseif ($type === 'payment.expired') {
                $w->note($orderId, "Crypto payment $pid expired with nothing paid.");
            }
            return [200, 'noted'];
        }
        if (!$w->claim($pid)) {
            return [200, 'already recorded'];
        }
        try {
            $amount = Money::norm($meta['amount']);
            if (!$o['needs_payment'] && in_array($o['status'], ['processing', 'completed'], true)) {
                // Paid twice (two checkouts, or an older checkout paid after the order was paid another way).
                // The order keeps its status, whatever this payment's amount: holding an order already being
                // fulfilled would stop it.
                $w->note($orderId, "Crypto payment $pid received for an order that was already {$o['status']}: $what. It was paid twice: refund this one from your wallet.");
                $w->log('warning', "order $orderId paid twice", self::summary($p));
            } elseif ($status === 'paid_late' && !$s['accept_late']) {
                $w->hold($orderId, "Crypto payment $pid arrived in full after its price ran out: $what. Not applied automatically (setting). Check it and complete the order by hand.");
            } elseif ($o['currency'] !== $meta['currency'] || Money::cmp(Money::norm($o['total']), $amount) !== 0) {
                $w->hold($orderId, "Crypto payment $pid paid $amount {$meta['currency']}, but the order is now {$o['total']} {$o['currency']}. Check the difference.");
            } elseif ($o['needs_payment']) {
                $w->complete($orderId, $pid, "Crypto payment $pid received: $what." . ($status === 'paid_late' ? ' It arrived after its price ran out.' : ''));
            } else {
                // The order was cancelled, failed or refunded: WooCommerce has no account credit, so the merchant decides.
                $w->hold($orderId, "Crypto payment $pid received for an order that was already {$o['status']}: $what. Refund it, or keep it and fulfil the order.");
            }
        } catch (\Throwable $e) {
            $w->unclaim($pid);
            $w->log('error', 'could not record the payment: ' . $e->getMessage(), ['order' => $orderId]);
            return [500, 'could not record'];
        }
        return [200, 'ok'];
    }

    private static function describe(array $p): string
    {
        $bits = [];
        if (isset($p['amount_usd'])) {
            $bits[] = $p['amount_usd'] . ' USD';
        }
        if (isset($p['asset']) && is_scalar($p['asset'])) {
            $bits[] = 'paid in ' . $p['asset'];
        }
        return $bits ? implode(', ', $bits) : 'no details';
    }

    private static function summary(array $d): array
    {
        $out = [];
        foreach (['payment_id', 'status', 'amount_usd', 'asset', 'amount', 'received', 'overpaid'] as $k) {
            if (isset($d[$k]) && is_scalar($d[$k])) {
                $out[$k] = (string) $d[$k];
            }
        }
        return $out;
    }
}
