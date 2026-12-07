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

## A create that timed out

If the request that opens a Checkout Session times out, aFina keeps the payment `unknown` and
asks the provider later what became of it. The provider lists Checkout Sessions created from
the time aFina recorded the operation (minus 60 s for clock differences) to the end of the
dispatch window of its latest attempt (the time aFina last sent it, plus the operation lease and
60 s), and matches the payment and operation in their metadata. The session is found at any age, even after Stripe pruned the idempotency key, so a
late recovery never opens a second session for a payment that was already paid or is still
processing. The window ends at aFina's `operations.lease_seconds` setting, which the provider
reads too.

- Found: the payment continues with that session.
- Not found: aFina may send the create again under the same idempotency key. This happens only
  when the whole window was read and is over.
- Otherwise the payment stays `unknown` and the lookup runs again later: while the create may
  still reach Stripe, when more than 500 sessions fall in the window, on an error, and when the
  operation time is unknown (an older aFina). In that last case the provider scans the last
  24 hours and still adopts a session it finds there. With an aFina that records the record time
  but not the send time, the window is counted from the record time, and after a second attempt
  the scan runs up to now.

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
| `refund.created`, `refund.updated`, status `succeeded` | refund `<refund id>`: one `PaymentRefunded` |
| `refund.created`, `refund.updated`, status `pending` or `requires_action` | nothing yet: the refund stays reserved |
| `refund.failed`, or a refund with status `failed` or `canceled` | refund failure `<refund id>` with Stripe's `failure_reason`: the reservation is released |
| `charge.refunded` | the same refunds, only when the payload lists them (Stripe sends the list only on request); otherwise nothing |

All capture paths share one identity, the PaymentIntent id. Repeated, re-sent or out-of-order
events therefore produce exactly one capture. Every refund path shares the refund id (`re_…`),
so the refund answer, a lookup and each of its events produce exactly one refund. Disputes and
other events record no money.

Failures are facts for aFina Finance, which fails only a `pending` payment, once, and publishes
one `PaymentFailed` (outcome `failure` or `expired`). A bounced SEPA debit reports both
`async_payment_failed` and `payment_intent.payment_failed`; whichever comes first is recorded and
the other changes nothing. A captured payment, or one whose create is still unknown, stays as it
is. Only the failure code is kept from a failed PaymentIntent, never its message or the payer's
details. Paying again after a failure opens a new Checkout Session under the next attempt key.
An expired Checkout never counts toward aFina's failed attempts limit, so abandoned sessions
never lock an order; only declines and refused creates do.

## Refunds

A manager refunds a captured payment from aFina (for example from the sCommerce order screen).
Card and SEPA Direct Debit payments can be refunded in full or in part, in several refunds up to
the captured amount.

- aFina reserves the amount first, then the provider sends `POST /v1/refunds` for the payment's
  PaymentIntent. The request carries an `Idempotency-Key` derived from aFina's refund key, the
  amount, and only opaque references as metadata: `afina_refund` (aFina refund id) and
  `afina_payment` (aFina payment id). The manager's note is never sent. Stripe's reason
  `requested_by_customer` is sent only when the note is exactly that code.
- Before anything is sent, the key mode (`sk_test_`/`sk_live_`) must match the payment's
  environment and the connection, and the connection's account must be the payment's. Otherwise
  the refund fails as `environment_mismatch` or `account_mismatch` and Stripe is not called.
- Stripe's answer: `succeeded` confirms the refund. `pending` and `requires_action` keep it
  pending: SEPA Direct Debit refunds finish days later, and so do card refunds waiting for
  balance. The webhook confirms or fails them then. `failed` and `canceled` fail it with Stripe's
  code, for example `declined`, and a 4xx error fails it with Stripe's error code, for example
  `charge_already_refunded`. Messages are never stored.
- A timeout, a connection error, a rate limit or a Stripe 5xx leaves the refund `unknown` and
  reserved. It is never sent again under the same key. Instead, aFina's retry or
  `afina:finance:recover` lists the PaymentIntent's refunds (`GET /v1/refunds?payment_intent=…`)
  and matches `metadata[afina_refund]`. Stripe may prune idempotency keys after 24 hours, so the
  lookup does not depend on the key. The refund is failed as `not_received`, and the reservation
  released, only when every page was read without a match and the dispatch window is over. The
  window is aFina's operation lease plus a 60 s clock margin (360 s with the default lease of
  300 s), counted from when aFina last sent the refund, or from when it recorded the operation if
  the send time is unknown. Before that the request may still be running at Stripe. An error, a
  malformed page, more than 1000 refunds on one payment, or no operation time at all keeps it
  unknown.
- A refund that succeeded and later fails (`refund.failed`) is quarantined for reconciliation.
  It is not reversed automatically.
- A refund made in the Stripe Dashboard has no aFina metadata. When its event arrives, the
  provider reads its PaymentIntent once to find the aFina payment, then records the refund
  without an aFina operation. A refund of a PaymentIntent that aFina did not create records
  nothing. If the PaymentIntent cannot be read, the webhook answers 503 and Stripe retries.

For refunds to settle, subscribe the endpoint to `refund.created`, `refund.updated` and
`refund.failed`. The restricted key needs write access to Refunds and read access to
PaymentIntents.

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
