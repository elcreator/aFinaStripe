# Refunds

Back to the [README](../README.md).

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
