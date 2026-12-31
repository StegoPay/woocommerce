# StegoPay for WooCommerce

Crypto payments at WooCommerce checkout through StegoPay. Non-custodial: the money goes to wallets whose keys are on the merchant's own server (their StegoPay signer).

## Install
1. Zip the `stegopay-payments` folder and upload it in WordPress (Plugins > Add New > Upload), or copy it to `wp-content/plugins/`. Activate it.
2. WooCommerce > Settings > Payments > **StegoPay (crypto)**.
3. Paste the live API key. In the StegoPay dashboard set the webhook URL to the one shown under "Live webhook secret" (`https://your-store/?wc-api=stegopay`), and paste its secret.
4. Optional: test keys, then tick **Test mode** to try it without real coins.

Works with the block checkout and the classic one, and with HPOS order storage.

## What customers see
The title you set ("Cryptocurrency" by default), with a small, muted "Powered by StegoPay" line under it that links to stegopay.com. The line is on by default; untick **Powered by** in the settings to hide it. Placing the order sends them to the hosted checkout; paying or going back returns them to your store.

## What happens to the order
| StegoPay says | Order |
|---|---|
| payment seen, confirming | note |
| paid | **Processing** (`payment_complete`, payment id as the transaction id) |
| paid after the 30-minute price window | Processing, or **On hold** if "Late payments" is off |
| paid for an order already processing/completed (paid twice, even for another total) | note to refund the extra one; status unchanged |
| paid, but the order total changed since | On hold, with the difference |
| paid for a cancelled or failed order | On hold |
| ended short | On hold: ask for the rest or refund |
| expired, nothing paid | note (WooCommerce's unpaid-order timer cancels it) |

Every paid webhook is read back from the API with your key before anything changes, and each payment is applied once (its own table, so two webhooks arriving together can't both apply it).

## Currencies
Payments are priced in US dollars. A store in another currency is converted with the European Central Bank's daily rate from frankfurter.dev, cached for an hour.

## Refunds
Not automatic: send them from your wallet, then note them on the order.

## Tests
`php tests/run.php`: the logic with a fake store and API, and the payment-id claim on a stand-in WordPress database (32 tests).

## License
GPL-2.0-or-later. See [LICENSE](LICENSE).
