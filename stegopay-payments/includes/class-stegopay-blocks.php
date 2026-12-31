<?php
/**
 * The payment method in WooCommerce's block checkout (the default checkout since WooCommerce 8.3).
 */

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class StegoPay_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'stegopay';

    public function initialize()
    {
        $this->settings = get_option('woocommerce_stegopay_settings', []);
    }

    public function is_active()
    {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        return isset($gateways['stegopay']) && $gateways['stegopay']->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script('stegopay-blocks', plugins_url('assets/blocks.js', STEGOPAY_WOO_FILE),
                           ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'], STEGOPAY_WOO_VERSION, true);
        return ['stegopay-blocks'];
    }

    public function get_payment_method_data()
    {
        return [
            'title' => $this->get_setting('title', 'Cryptocurrency'),
            'description' => $this->get_setting('description', 'Pay with USDT, USDC, Bitcoin and other coins.'),
            'supports' => ['products'],
            'poweredBy' => \StegoPay\Woo\Logic::settings((array) $this->settings)['powered_by'],
        ];
    }
}
