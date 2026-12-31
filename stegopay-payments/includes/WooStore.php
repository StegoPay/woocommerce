<?php
/**
 * The Store interface on top of WooCommerce. Works with both order storage modes (HPOS and posts): orders are
 * only touched through WC_Order.
 */

namespace StegoPay\Woo;

if (!defined('ABSPATH')) {
    exit;
}

final class WooStore implements Store
{
    const META = '_stegopay_payment';
    const DB_OPTION = 'stegopay_woo_db_version';
    const DB_VERSION = '1';
    const LEGACY_CLAIM = 'stegopay_done_';
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily

    public function order(int $id): ?array
    {
        $o = wc_get_order($id);
        if (!$o instanceof \WC_Order) {
            return null;
        }
        return [
            'id' => $o->get_id(),
            'key' => $o->get_order_key(),
            'total' => wc_format_decimal($o->get_total(), wc_get_price_decimals()),
            'currency' => $o->get_currency(),
            // on hold: waiting for the rest of a short payment, or held by this plugin; a full payment still completes it
            'needs_payment' => $o->needs_payment() || $o->has_status('on-hold'),
            'status' => $o->get_status(),
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $key = 'stegopay_usd_per_' . strtolower($currency);
        $cached = get_transient($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $r = wp_remote_get(add_query_arg(['base' => $currency, 'symbols' => 'USD'], self::RATES), ['timeout' => 8]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $j = json_decode(wp_remote_retrieve_body($r), true);
        $usd = $j['rates']['USD'] ?? null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        set_transient($key, $rate, HOUR_IN_SECONDS);
        return $rate;
    }

    public function lastPayment(int $orderId): ?array
    {
        $o = wc_get_order($orderId);
        $m = $o ? $o->get_meta(self::META) : null;
        return is_array($m) && isset($m['payment_id']) ? $m : null;
    }

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $o = wc_get_order($orderId);
        if (!$o) {
            return;
        }
        $o->update_meta_data(self::META, ['payment_id' => $paymentId, 'amount_usd' => $amountUsd, 'amount' => $amount,
                                          'currency' => $currency, 'created_at' => $now]);
        $o->save();
    }

    public static function claimTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'stegopay_claims';
    }

    /** Makes the claims table. Runs on activation, and once on an existing install after an update (upgrade()). */
    public static function install(): void
    {
        global $wpdb;
        $ok = $wpdb->query('CREATE TABLE IF NOT EXISTS `' . self::claimTable() . '` (
            `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `created_at` INT UNSIGNED NOT NULL
        ) ' . $wpdb->get_charset_collate());
        if ($ok !== false) {
            update_option(self::DB_OPTION, self::DB_VERSION, true);
        }
    }

    /** Called on every load: one cached option read, and install() when the table isn't made yet. */
    public static function upgrade(): void
    {
        if (get_option(self::DB_OPTION) !== self::DB_VERSION) {
            self::install();
        }
    }

    public function claim(string $paymentId): bool
    {
        global $wpdb;
        if (get_option(self::LEGACY_CLAIM . md5($paymentId)) !== false) {
            return false;   // recorded by version 0.1.0, which kept claims as options
        }
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        $sql = $wpdb->prepare('INSERT IGNORE INTO `' . self::claimTable() . '` (`payment_id`, `created_at`) VALUES (%s, %d)', $paymentId, time());
        $ok = $wpdb->query($sql);
        if ($ok === false) {
            self::install();   // the table is missing (plugin copied in without activation): make it and try once more
            $ok = $wpdb->query($sql);
            if ($ok === false) {
                throw new \RuntimeException('could not record the payment id: ' . $wpdb->last_error);
            }
        }
        return (int) $ok === 1;
    }

    public function unclaim(string $paymentId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . self::claimTable() . '` WHERE `payment_id` = %s', $paymentId));
    }

    public function complete(int $orderId, string $paymentId, string $note): void
    {
        $o = wc_get_order($orderId);
        if (!$o) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        $o->add_order_note($note);
        $o->payment_complete($paymentId);
    }

    public function hold(int $orderId, string $note): void
    {
        $o = wc_get_order($orderId);
        if (!$o) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        $o->has_status('on-hold') ? $o->add_order_note($note) : $o->update_status('on-hold', $note);
    }

    public function note(int $orderId, string $note): void
    {
        $o = wc_get_order($orderId);
        if ($o) {
            $o->add_order_note($note);
        }
    }

    public function log(string $level, string $message, array $context = []): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message . ($context ? ' ' . wp_json_encode($context) : ''), ['source' => 'stegopay']);
        }
    }
}
