# Refunds

Back to the [README](../README.md).

A manager refunds a captured payment from aFina (for example from the sCommerce order screen).
Card and SEPA Direct Debit payments can be refunded in full or in part, in several refunds up to
the captured amount.

- aFina reserves the amount first, then the provider sends `POST /v1/refunds` for the payment's
  PaymentIntent. The request carries an `Idempotency-Key` derived from aFina's refund key, the
  amount, and only opaque references as metadata: `afina_refund` (aFina refund id) and
  `afina_payment` (aFina payment id). When the refund names order lines, they are added as
  `afina_lines` (JSON of line key, quantity and amount), or as `afina_lines_count` when the JSON is
  longer than 500 characters; the amount stays the refund's own. An adopted Dashboard refund
  gets only the two ids. The manager's note is never sent. Stripe's reason
  `requested_by_customer` is sent only when the note is exactly that code.
- Before anything is sent, the key mode (`sk_test_`/`sk_live_`) must match the payment's
  environment and the connection, and the connection's account must be the payment's. Otherwise
  the refund fails as `environment_mismatch` or `account_mismatch` and Stripe is not called.
- Refunds also happen in the Stripe Dashboard, so before the `POST` the provider lists the
  PaymentIntent's refunds and reads the PaymentIntent (see [Dashboard refunds](#dashboard-refunds)).
  A refund that Stripe can no longer cover fails as `already_refunded` or
  `refund_exceeds_remaining` and nothing is sent. If these reads fail, nothing was sent, so the
  refund fails with the error's code (`connection_error`, `refund_lookup_incomplete`, ...) and can
  be asked again.
- Stripe's answer: `succeeded` confirms the refund. `pending` and `requires_action` keep it
  pending: SEPA Direct Debit refunds finish days later, and so do card refunds waiting for
  balance. The webhook confirms or fails them then. `failed` and `canceled` fail it with Stripe's
  code, for example `declined`, and a 4xx error fails it with Stripe's error code. Stripe's
  `charge_already_refunded` is looked at again first: a Dashboard refund it can adopt is the
  answer, otherwise the refund fails as `already_refunded`. Messages are never stored.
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

## Dashboard refunds

The handling is set by `refunds.dashboard` (see [Configuration](configuration.md#config-file)).

People with Stripe access who are not site managers (an accountant, say) refund in the Stripe
Dashboard. Such a refund has no aFina metadata. When its event arrives, the provider finds its
payment by the PaymentIntent: by the aFina payment id Checkout put on it, or, for a subscription
invoice, by the invoice it paid (`GET /v1/invoice_payments?payment[type]=payment_intent&payment[payment_intent]=…`
with the invoice expanded, 100 per page up to 10 pages), whose subscription carries aFina's metadata.
A refund of a PaymentIntent that aFina did not create records nothing. If these reads fail, the
webhook answers 503 and Stripe retries; a list that cannot be read to the end, or names two
invoices of ours, quarantines the event.

What happens next is the setting `cms.settings.aFinaStripe.refunds.dashboard` (defaults in
`config/aFinaStripe.php`):

| Value | A Dashboard refund | A later refund of the same money on the site |
|---|---|---|
| `webhook` (default) | recorded at once on its payment, without an aFina operation: `PaymentRefunded` for that payment's order, for a subscription the order of that period only | refused as `already_refunded` or `refund_exceeds_remaining` when Stripe can no longer cover it; refused as `dashboard_refund_unrecorded` while the Dashboard refund's webhook is still unprocessed |
| `manual` | held: the event's receipt is quarantined as `dashboard_refund_held`, the order is untouched | adopts the held Dashboard refund of exactly that amount, partial or full, instead of sending a second one |

Any other value acts as `manual`. The default is `webhook`: the money is already back with the
customer, so the order should say so without waiting for someone to repeat the refund on the site,
and the payment of one period carries it to that period's order only.

Before every refund from the site, in both modes, the provider compares what Stripe holds with
the request and with the refunds aFina has already recorded for the payment, which aFina hands to
the provider with each refund:

- A refund already carrying this refund's id is the answer; nothing is sent again.
- A refund with aFina metadata is known to aFina. A refund without it was made outside aFina. It
  is recorded when aFina holds its id, from its webhook or from an earlier adoption, and
  unrecorded otherwise. A recorded refund is never taken as the answer to another refund.
- In `manual` mode the unrecorded refund of exactly the requested amount, partial or full, is
  adopted. If several have that amount, the oldest is adopted, and the next site refund of that
  amount takes the next one. An unrecorded refund of another amount is not this refund. Adopting
  puts this refund's metadata on the Stripe refund (`POST /v1/refunds/{id}` under its own
  `Idempotency-Key`), so its later events link to it.
- Right before adopting, the provider asks aFina again. Nothing is written and the refund is left
  `unknown` when a webhook has recorded the Stripe refund meanwhile, when aFina's refunds cannot be
  read, or when another site refund of the same amount is still open without a Stripe id. An
  `unknown` refund that was never sent ends as `not_received` once its window is over, and the
  manager can ask again.
- aFina links each Stripe refund to one refund only. If a webhook still records the Stripe refund
  between that check and Stripe's answer to the adoption, the site refund records nothing: it is
  left `unknown` with `refund_recorded_elsewhere`, and `afina:finance:recover` releases it with that
  code once it finds the Stripe refund recorded under the Dashboard refund. The money is recorded
  once.
- Otherwise the amount must fit what Stripe still holds: the amount received minus succeeded,
  pending and `requires_action` refunds. An unknown refund status or another currency refuses.
- In `webhook` mode an unrecorded refund means its webhook has not been processed yet. A site
  refund sent now could return the same money twice, so nothing is sent and the refund fails at
  once as `dashboard_refund_unrecorded`, keeping nothing reserved. The webhook records the
  Dashboard refund. If a refund on top of it is wanted, ask again after the Dashboard refund shows
  on the order.
- In `webhook` mode a Dashboard refund that is still pending (SEPA Direct Debit refunds take days)
  is reserved from its webhook: aFina holds its amount, without `PaymentRefunded`, until Stripe
  reports it succeeded (one `PaymentRefunded`) or failed (released). Meanwhile a site refund of
  the rest of the payment goes out.

Held refunds are quarantined webhook receipts (`dashboard_refund_held`). aFina lists them on its
Payments tab and with `php artisan afina:finance-receipts --list`. In `manual` mode a refund
without aFina metadata is never recorded from a webhook, a replayed one included: replaying a held
receipt holds it again, and only the site refund that adopts the Stripe refund records it. After
that, close the receipt with `--dismiss=<id> --reason="..."`.

The mode is read when a receipt is processed, not when it arrives. A receipt held in `manual` mode
and replayed after a switch to `webhook` is recorded.

**Current limits:**

- In `webhook` mode site refunds of a payment are refused as `dashboard_refund_unrecorded` while a
  Dashboard refund's webhook is quarantined, for
  example a receipt held in `manual` mode before a switch to `webhook`. Replay it with
  `afina:finance-receipts --replay=<id>`. A dismissed receipt cannot be replayed, and an event that
  never reached the site (refund events not subscribed, or Stripe gave up retrying) has no receipt
  at all: aFina finds those refunds itself while it still asks about the payment (see
  [Lost refund events](#lost-refund-events)). To settle one sooner or later than that, switch to
  `manual` and refund exactly that amount on the site: the site refund adopts the Dashboard refund.
- Switching the mode while refunds are in flight never records a Stripe refund twice. A site
  refund that adopts a Dashboard refund just as another process, still in `webhook` mode, records
  it ends as `refund_recorded_elsewhere` (see above). Its Stripe refund then carries that site
  refund's metadata, so Stripe's event for the metadata is quarantined as `refund_mismatch` and
  changes nothing; dismiss it.
- Switching from `webhook` to `manual` keeps Dashboard refunds recorded before as they are. A
  Dashboard refund reserved as pending before the switch is held when it succeeds, and its
  reservation stays until the receipt is replayed in `webhook` mode. After 30 days aFina shows it
  to the operator as `provider_pending_expired`.

## Lost refund events

When Stripe's refund events never reach the site, `afina:finance:recover` still finds the refund. It
asks about each captured payment that is not fully refunded, first 24 hours after the capture and
then at growing pauses of at most 3 days, for 30 days after the last capture (aFina's
[refund reconciliation settings](https://github.com/elcreator/aFina/blob/main/docs/finance.md#refund-reconciliation)).
One-time payments and subscription periods are asked about the same way.

- The provider lists the refunds of the payment's PaymentIntent (`GET /v1/refunds?payment_intent=…`,
  100 per page, up to 10 pages). It only reads and never sends or changes a refund.
- Each refund gives what its webhook gives, under the same refund id, so a refund reported both ways
  is recorded once. Only `succeeded` records money. A `pending` or `requires_action` Dashboard refund
  reserves its amount, and `failed` or `canceled` releases it. A refund of aFina is linked by its
  metadata to the refund it belongs to and is never taken for a Dashboard refund.
- The refund's time is the one Stripe created it at, as a Refund object names no time of success.
- In `manual` mode a Dashboard refund found this way is not recorded and aFina shows no notice of it, as
  there is no receipt to hold. The site refund of that amount still adopts it.
- Nothing is recorded, and aFina asks again later, when the list cannot be read in full, when the key or
  the account is not the payment's, or when Stripe does not know the PaymentIntent
  (`resource_missing`). A timeout, a rate limit, a Stripe 5xx or a refused key also logs a warning.
- A refund aFina cannot record safely (another currency, or more than was captured) is logged as a
  warning and does not stop the others.

Unverified: this lookup has been tested only against synthetic answers shaped after Stripe's
documentation, not against Stripe, including the `resource_missing` answer for a PaymentIntent of
another account.

For refunds to settle, subscribe the endpoint to `refund.created`, `refund.updated` and
`refund.failed`. The restricted key needs write access to Refunds and read access to
PaymentIntents and Invoices (invoice payments): a Dashboard refund of a PaymentIntent without aFina's
payment id is looked up by its invoice, and without that access its event is quarantined as
`invoice_read_forbidden`.
