# aFinaStripe

aFinaStripe helps Evolution CMS shop owners take card and SEPA Direct Debit payments, and refund and subscribe them, without card data
touching their server, by opening hosted Stripe Checkout Sessions and recording money only from verified Stripe webhooks and authenticated
lookups through the [aFina](https://github.com/elcreator/aFina) Finance layer.

## Features

- Hosted Stripe Checkout for cards and SEPA Direct Debit (euro only), one method per payment.
- SEPA Direct Debit with delayed confirmation: the order is paid only when Stripe confirms the
  debit, and paying again while it is processing creates no second debit.
- Exactly one capture and one refund per Stripe object, however often, late or out of order the
  webhooks arrive.
- Full and partial refunds from aFina, including refunds made in the Stripe Dashboard: recorded
  from their webhooks, or held and adopted by the site refund of the same amount, never sent twice.
  A refund whose webhooks were lost is found by asking Stripe.
- Subscriptions through Stripe Billing for aFina's recurring contract: hosted Checkout, upgrades now
  with an invoiced proration, downgrades that Stripe applies at the period end, cancel and resume,
  and one aFina payment per paid invoice, so each period can be refunded on its own. Trials, upgrades
  that apply only once paid, and closing an open subscription Checkout early.
- Recovery after a timed-out create or refund without ever opening a second session or refund.
- A pending payment whose webhook was lost is [looked up at Stripe](docs/recovery.md#a-pending-payment), and an operator
  can [cancel](docs/recovery.md#canceling-a-pending-payment) one that is still open, so the customer can pay another way.
- Optional [settlements](docs/settlements.md): what moved the Stripe balance (charges, fees, refunds, disputes, reserves,
  payouts), so that aFina can reconcile it to the cent. Off by default, since it needs more permissions.
- Only opaque references go to Stripe, never the customer's address or the manager's note;
  Stripe's messages are never stored.
- Testable against stripe-mock with `sk_test_` keys.

## Requirements

- PHP 8.3+ with `ext-json`
- Evolution CMS 3.5.9+
- aFina (`elcreator/afina`) 0.1.98 or later with its Finance layer, and the CMS scheduler running
  every minute (see aFina's "Scheduled tasks" in its operations docs)
- A Stripe account
- Optional: sCommerce, to offer the methods at checkout

## Install

aFinaStripe is a Composer package that you install into an Evolution CMS core next to aFina. Its
service provider registers itself through Laravel package discovery; Composer also installs
`stripe/stripe-php`.

```sh
cd core
php artisan package:installrequire elcreator/afinastripe "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

## Quick start

1. In the Stripe Dashboard, take your account ID (`acct_…`) and a secret or restricted API key
   for each mode (`sk_test_…`, `sk_live_…`). A restricted key needs write access to Checkout Sessions
   (payments, their recovery and cancel) and to Refunds, and read access to PaymentIntents and Charges
   ([what each is for](docs/configuration.md#permissions-of-a-restricted-key)). Settlements, which are off by
   default, need [three more](docs/settlements.md#turning-it-on).
2. In the EVO manager, open Modules > aFina > Connections > *Add connection*, pick Stripe and enter
   the secret key, the account ID and the environment. *Webhook signing secret* is entered in
   step 3. Create one connection per environment: `test` with the test key, `live` with the live key.
3. For each connection, add a webhook endpoint in the same Stripe mode
   `https://<your site>/afina/finance/webhooks/<public id of the connection>` and subscribe it to
   the events in [Webhook events](docs/webhooks.md). Paste its signing secret (`whsec_…`) into the
   connection's *Webhook signing secret* with *Edit*.
   The connection is checked with Stripe and becomes `active`; until then it takes no payments. *Check connection*
   repeats the check.
4. To offer a method in sCommerce, add it from the **live** connection. Test orders automatically
   use the test connection of the same provider:

   ```sh
   php artisan afina:scommerce-payment-method <connection> card --title="Card"
   php artisan afina:scommerce-payment-method <connection> sepa_debit --title="SEPA Direct Debit"
   ```

5. Pay a test order with one of Stripe's test cards. Once the webhook arrives, aFina records one
   capture and the order is paid.

## Known limits

- A refund never cancels the subscription. A package that refunds a period and then ends the
  subscription calls `RecurringPayments::cancel()` itself and follows aFina's pattern for a cancel
  that fails after a refund (remember it, retry with a new key, alert the operator, never refund
  again). See [Subscriptions](docs/subscriptions.md#refunds).
- Only subscriptions with exactly one priced item are changed, and only card payments open them.

## Turning the package off

Set `enabled` to `false` (environment variable `AFINASTRIPE_ENABLED=false`) and the package registers
nothing in the core: no Stripe payment provider, no recurring-payments provider, no polling of
unfinished Stripe payments. Migrations, config and lang stay. The package keeps no data-subject
listeners of its own, so aFina's erasure and export still cover everything it stored.

- Stripe webhooks are rejected while the package is off. Stripe retries a failed delivery for up to
  3 days, so turn the package back on within that time or events are lost.
- The package has no event consumer of its own, so there is nothing to pause: for a short stop, the
  Stripe retries above are what recovers the events.
- A copy of a site for staging: set `AFINASTRIPE_ENABLED=false`.

## Documentation

- [Configuration reference](docs/configuration.md): every option, where it is set.
- [Payment methods](docs/payment-methods.md): card and SEPA Direct Debit, currencies, sCommerce
  rows, delayed confirmation.
- [Webhook events](docs/webhooks.md): the events to subscribe to and what each records.
- [Refunds](docs/refunds.md): full and partial refunds, pending refunds, recovery, Dashboard refunds.
- [Subscriptions](docs/subscriptions.md): Stripe Billing calls, prices, webhooks and refunds of one period.
- [Settlements](docs/settlements.md): balance, fees and payouts for aFina's reconciliation; permissions and limits.
- [Recovery and cancel](docs/recovery.md): a create that timed out, a pending payment whose webhook was lost, and
  canceling an open payment.
- [Testing against stripe-mock](docs/testing.md): running the suite without Stripe.
- [Videos](docs/videos.md): checkout and payments on a real shop.
- [Changelog](CHANGELOG.md): what changed in each release.

## Videos

[![Card payment](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

Stripe Checkout (the local mock) takes the payment, the signed webhook reaches aFina, the worker
books it and the thank-you page turns paid. More clips of aFinaStripe on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand:
[docs/videos.md](docs/videos.md).

## Contributing

Bug reports and pull requests are welcome on GitHub. The tests run against synthetic Stripe events
and optionally stripe-mock: see [Testing against stripe-mock](docs/testing.md).

## Security

Please do not open a public issue for a security problem. Report it privately through GitHub's
private vulnerability reporting on this repository (Security tab, "Report a vulnerability").

## License

GPL-3.0-or-later.
