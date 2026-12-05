# NoCustPay for HikaShop (Joomla)

Accept crypto payments in HikaShop through NoCustPay. Payment plugin of the `hikashoppayment` group (`plg_hikashoppayment_nocustpay`). Licence GPL-2.0-or-later.

## Requirements

- HikaShop 6.x on Joomla 5.4 or 6.2
- PHP 8.1 or newer, with `ext-curl` and `ext-json`

## Install

Inside the plugin folder:

```bash
composer install --no-dev --optimize-autoloader
```

Zip the contents of the folder so that `nocustpay.xml` sits at the root of the zip (leave out `composer.json`, `composer.lock`, `README.md`, `CHANGELOG.md`, `.git` and `.DS_Store`). In Joomla go to System > Install > Extensions and upload the zip, enable the plugin under System > Plugins (group `hikashoppayment`), then add it under HikaShop > System > Payment methods > New > NoCustPay Crypto.

Updates: the manifest's `<updateservers>` points at `https://cdn.nocustpay.com/plugins/hikashop/update.xml`, so Joomla's Update view offers new versions.

## Configure

| Setting | Notes |
|---|---|
| Published / name / description | HikaShop's own fields; defaults `Crypto (USDT, USDC, ETH, BTC)` / `Pay with crypto through NoCustPay.` |
| API key | needs `payments:read` and `payments:write`; write-only password input, leave blank to keep the saved key |
| Webhook signing secret | from the Webhooks page of the NoCustPay dashboard; write-only like the API key |
| Sandbox mode | off by default; use your NoCustPay sandbox API key and webhook secret; payments are simulated and no real money moves |
| Debug log | off by default; Joomla log folder, file `nocustpay.log.php` |
| Order status when paid | default `confirmed` |
| Order status when underpaid | default `pending` |
| Order status when expired or cancelled | default `cancelled`; only applied while the order is still in HikaShop's created status |
| Webhook URL | read-only: `index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=nocustpay&tmpl=component`; sent to NoCustPay with every checkout session |

API failures are always written to the log (category `nocustpay`, no keys or bodies). The method is hidden for currencies NoCustPay does not support.

## How an order is confirmed

The plugin creates a NoCustPay checkout session (external id `hikashop-<site>-<order id>-<amount>-<CUR>`, the amount formatted as sent) and redirects the customer to it. If NoCustPay hands back an existing session for that external id that is expired, cancelled or older than the order, a new session is created once with `-<unix time>` appended. If it is already paid, overpaid or underpaid, the customer goes to the plugin's return route instead of the hosted checkout. `onPaymentNotification()` serves both the signed webhook and the customer's return (`&nocustpay_return=1&order_id=..&key=..&session_id=..`, used as both success and cancel URL). The return retrieves the session from the API; both paths end in `OrderConfirmer`, which uses HikaShop's own `modifyOrder()`:

- Paid or overpaid: if the order is already in the paid status or one of HikaShop's invoice statuses (`invoice_order_statuses`), a note is added and nothing else. Otherwise the currency and amount must match the order; on a match the order moves to the paid status with a `Transaction ID: <session id>` history line and the customer is notified, on a mismatch only a note is added.
- Underpaid: the order moves to the underpaid status with a note, unless it is already paid.
- Expired or cancelled: a note; the order moves to the expired/cancelled status only while it is still in the created status (`order_created_status`). The customer's return then goes to `ctrl=order&task=cancel_order`, like HikaShop's own payment plugins.
- Pending: nothing changes; the return shows a "waiting for confirmation" message on HikaShop's `after_end` page.

Every history line starts with `NoCustPay payment <id>: <status>.`, plus the received amount, coin, network and transaction for webhooks. A webhook or return whose id and status are already in the order history is skipped, so the webhook and the return can both arrive without applying anything twice. Both paths take a MySQL named lock (`GET_LOCK('nocustpay_hikashop_<id>', 10)`) around the check and the update, and re-read the order inside it, so a webhook and a return arriving together cannot both apply. If the lock is not free within 10 seconds, the webhook answers 503 so NoCustPay retries, and the return page shows the "waiting for confirmation" message. Any other error while processing a webhook is logged and answered with 500, so NoCustPay retries; the idempotency checks make retries safe.

The webhook signature is verified (`Webhook::verify()`) before the body is used or any order is looked up. The secret lives in each payment method, so the plugin tries the webhook secret of every NoCustPay payment method and answers 401 when none matches. After verification, the order's own payment method must hold the secret that matched, otherwise the webhook is ignored.

The API key and webhook secret fields are rendered by the plugin (`pluginConfigDisplay()`) as empty password inputs, so the stored values never reach the page. Leaving one blank on save keeps the stored value (`onPaymentConfigurationSave()`).

## Data sent to NoCustPay

Billing name and email, order total and currency, `Order #<id> - <site name>`, the order id, the plugin version, a site fingerprint (`site`: `Site::fingerprint(Uri::root())`, the first 16 hex characters of the SHA-256 of the normalised Joomla root URL) and the success, cancel and webhook URLs; the API key accompanies each request. The webhook and the return ignore sessions whose `site` differs, so another Joomla site on the same NoCustPay account cannot touch these orders.

## Testing

Turn on Sandbox mode and use your NoCustPay sandbox API key and webhook secret, or test against the live API with a live key. Run the shop behind ngrok (`ngrok http <port>`) so NoCustPay can deliver webhooks to the plugin's webhook URL, and set the Joomla site's public URL (`$live_site` in `configuration.php`) to the ngrok URL.

Keep the shop URL (scheme and host) the same after setup: sessions are bound to the site fingerprint, so a session created under one URL is ignored under another. When testing with ngrok, use the ngrok URL consistently for setup, checkout and webhooks.

## To verify on a live HikaShop 6 / Joomla 5.4 + 6.2 install

- HikaShop calls `pluginConfigDisplay()` for the custom `nocustpay_secret` type (HikaShop's example plugin declares secrets as `input`, which shows them), the field name `data[payment][payment_params][<key>]` is the one HikaShop saves, and `onPaymentConfigurationSave()` keeps a blank secret.
- The `#__hikashop_payment` table has `payment_type` and `payment_params` (serialized) as used to read every method's webhook secret.
- The database is MySQL or MariaDB (`GET_LOCK`).
- `hikashopPaymentPlugin::modifyOrder()`, `getOrder()` and `loadPaymentParams()` are callable as used (public, `modifyOrder($id, null, $history, false)` writes a history line without changing status).
- `getOrder()` returns `order_currency_info` (serialized or object) and `order_full_price`.
- `$order->customer->user_email` and `$order->cart->billing_address` exist in `onAfterOrderConfirm()`.
- The paid-status list comes from HikaShop's `invoice_order_statuses` config key (default `confirmed,shipped`) and the created status from `order_created_status` (default `created`); confirm the key names and the `hikashop_config()->get()` call.
- Whether `removeCart` must be set in `onAfterOrderConfirm()` (cart kept until `after_end` is assumed).
- Joomla loads `plg_hikashoppayment_nocustpay.ini` for the front end (`$autoloadLanguage`).
- JEDChecker, and Joomla 6 compatibility of the HikaShop base class with the declared `$redirectUrl` / `$errorMessage` properties.

## Sources

HikaShop developer documentation and the example payment plugin (hikashop-nicolas/plg_hikashoppayment_example: `example.php`, `example.xml`, `example_end.php`).

## Releasing

`.github/workflows/release.yml` builds the zip and publishes it to the CDN (`https://cdn.nocustpay.com`).

1. Bump the version in the plugin's own files (the `nocustpay.xml` version must match the tag) and add a `## <version>` section to `CHANGELOG.md`; the workflow stops without it.
2. Push a tag `v<version>`, for example `v1.0.1`. The workflow uploads `plugins/hikashop/<version>/hikashop-<version>.zip` (never overwritten), refreshes `plugins/hikashop/latest/hikashop.zip`, `plugins/hikashop/update.xml` and this plugin's entry in `plugins/manifest.json`, and creates a GitHub release with the zip and the changelog section.

To check a build first, run the workflow by hand (Actions > release > Run workflow) with a version; "Dry run" is on by default. The `cdn` environment holds the bucket secrets `S3_ENDPOINT`, `S3_BUCKET`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`, and the variable `S3_REGION`.
