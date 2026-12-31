# Webhook events

Back to the [README](../README.md).

Money is recorded only from these verified events and from authenticated lookups: of a refund, and of a
[pending payment](recovery.md#a-pending-payment) whose event was lost. A lookup gives the ids below, so nothing is recorded twice.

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
| `refund.created`, `refund.updated`, status `pending` or `requires_action` | a refund of aFina: nothing yet, it stays reserved. A Dashboard refund in `webhook` mode: pending refund `<refund id>`, which reserves its amount without `PaymentRefunded` |
| `refund.failed`, or a refund with status `failed` or `canceled` | refund failure `<refund id>` with Stripe's `failure_reason`: the reservation is released |
| `charge.refunded` | the same refunds, only when the payload lists them (Stripe sends the list only on request); otherwise nothing |

All capture paths share one identity, the PaymentIntent id. Repeated, re-sent or out-of-order
events therefore produce exactly one capture. Every refund path shares the refund id (`re_…`),
so the refund answer, a lookup (also the one for [lost refund events](refunds.md#lost-refund-events)) and
each of its events produce exactly one refund. Disputes and
other events record no money.

Failures are facts for aFina Finance, which fails only a `pending` payment, once, and publishes
one `PaymentFailed` (outcome `failure` or `expired`). A bounced SEPA debit reports both
`async_payment_failed` and `payment_intent.payment_failed`; whichever comes first is recorded and
the other changes nothing. A captured payment, or one whose create is still unknown, stays as it
is. Only the failure code is kept from a failed PaymentIntent, never its message or the payer's
details. Paying again after a failure opens a new Checkout Session under the next attempt key.
When an operator [cancels a pending payment](recovery.md#canceling-a-pending-payment), Stripe also sends `checkout.session.expired`;
it is the same expiry, recorded once.
An expired Checkout never counts toward aFina's failed attempts limit, so abandoned sessions
never lock an order; only declines and refused creates do.

A Checkout Session in `subscription` mode records nothing itself: its subscription and invoice events do.

## Subscriptions

| Stripe event | Result |
|---|---|
| `customer.subscription.created`, `.updated`, `.deleted`, `.trial_will_end`, `.paused`, `.resumed`, `.pending_update_applied`, `.pending_update_expired` | the subscription's state as Stripe holds it when the event is verified (read again, timed by Stripe's clock): one `SubscriptionChanged` when it changed |
| `invoice.paid` | capture keyed by the invoice's PaymentIntent: one payment per invoice, one `SubscriptionInvoicePaid`; `PaymentCaptured` once the invoice is allocated to its order |
| `invoice.payment_failed` | failed attempt `failure:<invoice id>:<attempt>`: one `SubscriptionInvoiceFailed` per attempt |
| `invoice.payment_action_required` | the same, with reason `authentication_required` |
| `invoice.finalized` | nothing: no money moved |

See [Subscriptions](subscriptions.md) for the mapping of statuses, periods and prices.
