# Shipping Desk for WooCommerce

Buy, print and refund **EasyPost**, **Shippo** or **Veeqo** shipping labels from the
WooCommerce orders screen. Three providers, one workflow, and the ability to switch
between them without losing the ability to print or refund labels you already bought.

Requires WooCommerce 7.0+, WordPress 6.0+, PHP 7.4+. Licensed GPL-2.0-or-later.
HPOS (High-Performance Order Storage) compatible.

## What it does

**Rate shopping** — one request per order across every carrier the provider has enabled.
The service matching the order's chosen shipping method is preselected ("Best match"),
with the cheapest as the fallback. Quotes are cached with their expiry so revisiting an
order doesn't pay for a second quote.

**Address validation** — runs before rates when an address has no ZIP+4. The operator sees
the standardised address next to the one as entered and decides; nothing is rewritten
silently.

**Buying** — box presets with weight auto-filled from the products plus box tare, signature
confirmation and declared value priced into the quote where the provider allows it, and
bulk buy with per-order results: one failed label never takes a batch down.

**Box suggestions** — the box a label was bought with is remembered against the exact
combination of items and quantities on that order. A later order with the same items opens
with that box already chosen, its tare already added to the weight, plus any packaging weight
the operator typed over the calculation last time, and a line saying how many past orders it is
based on. It is a suggestion, not a rule: changing the box is one click and removes the line, a
one-off "Manual..." box is never remembered, and a box you later delete or re-size stops being
suggested rather than being guessed at.

**Printing** — browser printing or silent server-side printing through
[PrintNode](https://www.printnode.com/) or CloudPrint. The reference printed in the carrier's
reference field is configurable: the order number (default), the customer's ship-to
name, or a fixed string of your own. Both paths receive the same file: labels are bought
as 4x6 PDFs, and carriers that return a different page size — UPS at 4x7, FedEx on a US
letter page — are cropped to a true 4x6 page box, so a 4x6 thermal printer prints at 100%
instead of scaling the label down to a quarter of the stock. Bulk Print and Buy + Print
merge their labels into one multi-page PDF and send a single print job (one per chunk of
up to ten), so the printer's start-up wait is paid once; a label that cannot be merged
safely is printed as its own job, as before.

**Refunds** — refund or cancel through the provider that sold the label, including the ones
bought before you switched providers. Each order records who sold its label.

## Installation

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip through
   **Plugins → Add New → Upload Plugin**.
2. Activate **Shipping Desk**.
3. Open **Shipping Desk → Settings**, paste the API key for the provider you use, and pick
   the test or production key mode next to the provider selector.
4. Optional, for silent printing: add a PrintNode API key, refresh the printer list and
   choose a printer.

## Providers

| Provider | Keys | Notes |
|---|---|---|
| EasyPost | test `EZTK…` and production `EZAK…`, side by side | also used for address validation |
| Shippo | test and production, side by side | includes the V2 address validator |
| Veeqo | a single API key | the original provider |

Rate limits differ by provider and by key: Shippo allows 500 POSTs a minute on a live key
but 50 on a test key, and EasyPost publishes no writes-per-second figure. Bulk work is paced
to match, and an HTTP 429 slows the rest of a run rather than being retried at the same pace
that caused it.

## Development

No Composer, no PHPUnit: twenty-four standalone checks that run anywhere PHP runs.

```bash
php tests/address-apply-test.php
php tests/block-checkout-test.php
php tests/button-style-test.php
php tests/checkout-validator-test.php
php tests/easypost-client-test.php
php tests/easypost-provider-test.php
php tests/header-layout-test.php
php tests/helpers-test.php
php tests/label-actions-test.php
php tests/input-style-test.php
php tests/lookup-test.php
php tests/manual-box-test.php
php tests/orders-screen-test.php
php tests/rate-column-test.php
php tests/purchase-lock-test.php
php tests/quote-store-test.php
php tests/rate-payload-test.php
php tests/rebrand-guard-test.php    # fails if a pre-1.0 internal name returns
php tests/row-alignment-test.php
php tests/settings-forms-test.php
php tests/shippo-client-reflection-test.php
php tests/tracking-relay-test.php
php tests/update-checker-test.php
php tests/veeqo-client-rate-test.php
```

Each exits 0 on success. They stub the WordPress HTTP layer, so they exercise the real
payloads — the shipment bodies, the option and meta keys, the retry and backoff behaviour —
without a WordPress install or an API key.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
