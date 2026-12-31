=== StegoPay Crypto Payments for WooCommerce ===
Contributors: stegopay
Tags: crypto, usdt, bitcoin, payments, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take USDT, USDC, Bitcoin and other coins at checkout. Non-custodial: the money goes to wallets whose keys are on your own server.

== Description ==

Customers choose "Cryptocurrency" at checkout, pay on a hosted page, and the order completes when the payment confirms. StegoPay never holds the money: it goes to your own wallets, signed for by software you run.

* Works with the block checkout and the classic checkout, and with HPOS.
* Orders priced in other currencies are converted to US dollars with the European Central Bank's daily rate (frankfurter.dev).
* Test mode with test keys, no real coins.

== External services ==

* **StegoPay API** (https://api.stegopay.com): creates each payment and confirms it before an order is marked paid. Sends the order number, total, currency and order key. Terms: https://stegopay.com/terms, privacy: https://stegopay.com/privacy
* **Frankfurter** (https://api.frankfurter.dev): only for stores not in US dollars, to fetch the day's exchange rate. Sends the currency code only.

== Changelog ==

= 0.2.0 =
* A small "Powered by StegoPay" line under the payment option at checkout (classic and block checkout). On by default; switch it off under Settings > Payments > Cryptocurrency.

= 0.1.1 =
* A second payment for an order already paid (an older checkout) no longer puts the order on hold; it gets a note to refund it.
* Each payment is recorded once even when two webhooks for it arrive at the same moment (own table, made on update).

= 0.1.0 =
* First version.
