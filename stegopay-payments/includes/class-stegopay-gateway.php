<?php
/**
 * The WooCommerce payment gateway. Customers see the title you set ("Cryptocurrency" by default), with a small
 * "Powered by StegoPay" line under it unless you switch that off, and are sent to the hosted checkout.
 */

if (!defined('ABSPATH')) {
    exit;
}

use StegoPay\Woo\Client;
use StegoPay\Woo\Logic;
use StegoPay\Woo\WooStore;

class WC_Gateway_StegoPay extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'stegopay';
        $this->method_title = 'StegoPay (crypto)';
        $this->method_description = 'Take USDT, USDC, Bitcoin and other coins through StegoPay. The money goes to wallets whose keys are on your own server.';
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();
        $this->has_fields = $this->settingsFor()['powered_by'];   // so the box under the option shows even with no description
        $this->title = $this->get_option('title', 'Cryptocurrency');
        $this->description = $this->get_option('description', 'Pay with USDT, USDC, Bitcoin and other coins.');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_api_stegopay', [$this, 'webhook']);
    }

    public function init_form_fields()
    {
        $hook = WC()->api_request_url('stegopay');
        $this->form_fields = [
            'enabled' => ['title' => 'Enable', 'type' => 'checkbox', 'label' => 'Take crypto payments', 'default' => 'no'],
            'title' => ['title' => 'Title', 'type' => 'text', 'default' => 'Cryptocurrency', 'desc_tip' => true,
                        'description' => 'What customers see at checkout.'],
            'description' => ['title' => 'Description', 'type' => 'textarea', 'default' => 'Pay with USDT, USDC, Bitcoin and other coins.'],
            'live_api_key' => ['title' => 'Live API key', 'type' => 'password', 'description' => 'Starts with stego_live_. StegoPay dashboard > API keys.'],
            'live_webhook_secret' => ['title' => 'Live webhook secret', 'type' => 'password',
                'description' => 'In the StegoPay dashboard, set your webhook URL to <code>' . esc_html($hook) . '</code> and paste its secret here.'],
            'test_mode' => ['title' => 'Test mode', 'type' => 'checkbox', 'label' => 'Use the test keys (no real coins)', 'default' => 'no'],
            'test_api_key' => ['title' => 'Test API key', 'type' => 'password', 'description' => 'Starts with stego_test_.'],
            'test_webhook_secret' => ['title' => 'Test webhook secret', 'type' => 'password', 'description' => 'The test account\'s webhook secret, same webhook URL.'],
            'accept_late' => ['title' => 'Late payments', 'type' => 'checkbox', 'default' => 'yes',
                'label' => 'Complete orders paid in full after the 30-minute price window',
                'description' => 'Off: such orders go on hold for you to check, since the coin\'s price may have moved.'],
            'powered_by' => ['title' => 'Powered by', 'type' => 'checkbox', 'default' => 'yes',
                'label' => 'Show a small "Powered by StegoPay" line under the payment option at checkout'],
            'notes' => ['title' => 'Good to know', 'type' => 'title', 'description' =>
                'Prices are charged in US dollars. A store in another currency is converted with the European Central Bank\'s daily rate (frankfurter.dev), cached for an hour. '
                . 'Refunds aren\'t automatic: send them from your own wallet and note them on the order.'],
        ];
    }

    /** Under the option at checkout: the description, then the powered-by line (fixed HTML, or nothing). */
    public function payment_fields()
    {
        parent::payment_fields();
        echo Logic::poweredBy($this->settingsFor()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, no input in it
    }

    private function settingsFor(?bool $test = null): array
    {
        return Logic::settings($this->settings, $test);
    }

    public function is_available()
    {
        $s = $this->settingsFor();
        return parent::is_available() && $s['key'] !== '' && $s['secret'] !== '';
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        $s = $this->settingsFor();
        try {
            $url = Logic::startPayment((int) $order_id, ['success' => $this->get_return_url($order), 'cancel' => $order->get_checkout_payment_url()],
                                       $s, new Client($s['api'], $s['key']), new WooStore(), time());
        } catch (\RuntimeException $e) {
            wc_add_notice($e->getMessage(), 'error');
            return ['result' => 'failure'];
        }
        return ['result' => 'success', 'redirect' => $url];
    }

    /** ?wc-api=stegopay: StegoPay's signed webhooks. */
    public function webhook()
    {
        $raw = (string) file_get_contents('php://input');
        $ts = isset($_SERVER['HTTP_X_STEGO_TIMESTAMP']) ? (string) wp_unslash($_SERVER['HTTP_X_STEGO_TIMESTAMP']) : null;
        $sig = isset($_SERVER['HTTP_X_STEGO_SIGNATURE']) ? (string) wp_unslash($_SERVER['HTTP_X_STEGO_SIGNATURE']) : null;
        $now = time();
        $s = Logic::webhookMode($this->settings, $raw, $ts, $sig, $now);
        if ($s === null) {
            list($code, $text) = [401, 'bad signature'];
        } else {
            $store = new WooStore();
            try {
                list($code, $text) = Logic::webhook($raw, $ts, $sig, $s, new Client($s['api'], $s['key']), $store, $now);
            } catch (\Throwable $e) {
                $store->log('error', 'webhook failed: ' . $e->getMessage());
                list($code, $text) = [500, 'error'];   // StegoPay retries it
            }
        }
        status_header($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo esc_html($text);
        exit;
    }
}
