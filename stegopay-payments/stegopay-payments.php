<?php
/**
 * Plugin Name:       StegoPay Crypto Payments for WooCommerce
 * Description:       Take USDT, USDC, Bitcoin and other coins at checkout. Non-custodial: the money goes to wallets whose keys are on your own server.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * Author:            StegoPay
 * Author URI:        https://stegopay.com
 * License:           GPL-2.0-or-later
 * Text Domain:       stegopay-payments
 */

if (!defined('ABSPATH')) {
    exit;
}

define('STEGOPAY_WOO_FILE', __FILE__);
define('STEGOPAY_WOO_VERSION', '0.2.0');

// Works with WooCommerce's order tables (HPOS) and its block checkout.
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

register_activation_hook(__FILE__, function () {
    require_once __DIR__ . '/includes/core/Store.php';
    require_once __DIR__ . '/includes/WooStore.php';
    \StegoPay\Woo\WooStore::install();
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    foreach (['core/Money', 'core/Client', 'core/Store', 'core/Logic', 'WooStore', 'class-stegopay-gateway'] as $f) {
        require_once __DIR__ . '/includes/' . $f . '.php';
    }
    \StegoPay\Woo\WooStore::upgrade();   // existing installs get the claims table after an update
    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_StegoPay';
        return $gateways;
    });
});

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }
    require_once __DIR__ . '/includes/class-stegopay-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
        $registry->register(new StegoPay_Blocks());
    });
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=stegopay')) . '">Settings</a>');
    return $links;
});
