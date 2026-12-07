# aFinaStripe

A Stripe payment provider for the aFina Finance layer on Evolution CMS. It opens a hosted
Stripe Checkout Session, and the payer is redirected to Stripe. Card and bank details never
reach your server. Money is recorded only from verified Stripe webhooks.

## Payment methods

Each payment uses one method code. Stripe Checkout offers only that method
(`allowed_payment_method_types`).

| Code         | Method             | Currencies | Confirmation                   |
|--------------|--------------------|------------|--------------------------------|
| `card`       | Cards              | any        | immediate                      |
| `sepa_debit` | SEPA Direct Debit  | EUR only   | delayed, several business days |

A payment without a method code opens a card Checkout. Unsupported codes are refused before
any call to Stripe (`method_not_supported`), and so is SEPA Direct Debit in a currency other
than euro (`currency_not_supported`). Stripe checks whether the IBAN belongs to a SEPA country
on its own Checkout page. No customer country or address is sent from here.

To offer a method in sCommerce, add it from the **live** connection. Test orders automatically
use the test connection of the same provider:

```sh
php artisan afina:scommerce-payment-method <connection> card --title="Card"
php artisan afina:scommerce-payment-method <connection> sepa_debit --title="SEPA Direct Debit"
```

The row's icon defaults to the method code (`sepa_debit`) and its brand to `Stripe`. The CSS
class is `afina-payment afina-payment--sepa_debit`. You can override all three in the sCommerce
manager. The manifest declares SEPA Direct Debit for euro only, so with aFina's per-method
currencies the checkout lists it as unavailable for another currency and refuses it with
`AFINA_CURRENCY_NOT_SUPPORTED` before any payment is opened.

## SEPA Direct Debit: delayed confirmation

The payer gives a mandate on Stripe's page and returns to the shop at once, but the money
arrives days later. While the debit is processing:

- the payment stays `pending`, and the order is not marked paid;
- pressing pay again for the same order and method returns the same payment and Checkout
  Session, so no second debit is created;
- the order is paid only when Stripe confirms the debit (`PaymentCaptured`);
- a bounced debit fails the payment (`PaymentFailed`), and paying again opens a new one.

## Webhook events

Subscribe the endpoint to these events:

| Stripe event | Result |
|---|---|
| `checkout.session.completed`, `payment_status=paid` | capture: one `PaymentCaptured` |
| `checkout.session.completed`, `payment_status=unpaid` | pending (SEPA processing), no money |
| `checkout.session.async_payment_succeeded` | capture: one `PaymentCaptured` |
| `checkout.session.async_payment_failed` | failure `failure:<session id>`: the pending payment fails, one `PaymentFailed` |
| `checkout.session.expired` | expiry `expired:<session id>`: the pending payment fails (reason `expired`), one `PaymentFailed` |
| `payment_intent.succeeded` | the same capture, a fallback if a session event is lost |
| `payment_intent.payment_failed`, SEPA Direct Debit | failure `failure:<PaymentIntent id>` with Stripe's code as reason (e.g. `insufficient_funds`) |
| `payment_intent.payment_failed`, card | nothing: the Checkout Session stays open for another card; its expiry fails the payment |

All capture paths share one identity, the PaymentIntent id. Repeated, re-sent or out-of-order
events therefore produce exactly one capture. Refunds, disputes and other events record no
money.

Failures are facts for aFina Finance, which fails only a `pending` payment, once, and publishes
one `PaymentFailed` (outcome `failure` or `expired`). A bounced SEPA debit reports both
`async_payment_failed` and `payment_intent.payment_failed`; whichever comes first is recorded and
the other changes nothing. A captured payment, or one whose create is still unknown, stays as it
is. Only the failure code is kept from a failed PaymentIntent, never its message or the payer's
details. Paying again after a failure opens a new Checkout Session under the next attempt key.
An expired Checkout never counts toward aFina's failed attempts limit, so abandoned sessions
never lock an order; only declines and refused creates do.

## Testing against stripe-mock

Set `AFINA_STRIPE_API_BASE` to a stripe-mock URL to send API calls there. This applies to
`sk_test_` keys only, so a live key is never sent anywhere but Stripe. stripe-mock accepts
`allowed_payment_method_types[]=sepa_debit`. It does not send webhooks, so the test suite uses
synthetic events shaped after Stripe's documentation.

```sh
AFINA_PATH_TEST=../aFina EVO_CORE_PATH_TEST=../evolution/core php <evo-core>/vendor/pestphp/pest/bin/pest --no-coverage
```

## License

GPL-3.0-or-later.
