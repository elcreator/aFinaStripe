# Recovery and cancel

Back to the [README](../README.md).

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

## A pending payment

`afina:finance:recover` asks Stripe about every pending one-time payment, from 10 minutes after it was opened, then with
growing pauses of up to 6 hours. aFina's `finance.pending_poll_after_minutes` and `finance.recover_max_minutes` set
both; this package declares no shorter pause (`poll_max_minutes`), since webhooks normally arrive first. A lookup reads
the Checkout Session, and its PaymentIntent with the latest charge once the customer completed it.

| Checkout Session at Stripe | Recorded | Time |
|---|---|---|
| open, also after a declined card | nothing | |
| expired | expiry `expired:<session id>`: the payment fails, one `PaymentFailed` | `expires_at` when it is past, else the time of the lookup: the latest possible time, since Stripe does not tell when a session was expired early |
| completed and paid by card | capture `<PaymentIntent id>` | the charge's `created` |
| completed, a SEPA debit is processing | pending `<session id>`, no money | the time of the lookup |
| completed, the SEPA debit failed | failure `failure:<session id>` with Stripe's code | the time of the lookup |
| completed, the SEPA debit is paid | nothing | |

The ids are those of the [webhooks](webhooks.md), so a state reported both ways, in either order, is recorded once.

- **A paid SEPA debit is recorded only by its webhook.** The session, the PaymentIntent and the charge do not say when a
  debit succeeded, and that is an accounting date. If the webhook was lost, the payment stays pending: resend
  `checkout.session.async_payment_succeeded` from the Stripe Dashboard.
- Nothing is recorded for a session that is not this payment's own: another payment in its metadata, the other mode,
  `subscription` mode, or a session Stripe does not find (404). A subscription or its invoice is never looked up here.
- When Stripe cannot be asked (network, rate limit, a missing permission) nothing changes and aFina asks again later.
- **A retried checkout replaces an expired session.** When the customer pays again and the payment is at least 10
  minutes old, aFina asks Stripe first (at most once a minute). An expired session is replaced by a new one; an open one
  is used again.

## Canceling a pending payment

An operator cancels a pending payment in aFina (Payments tab, *Cancel payment*). The Checkout Session is read, and only an
open one is expired (`POST /v1/checkout/sessions/{id}/expire`), once, under an idempotency key made from aFina's.
Subscription Checkouts and invoice payments are never canceled this way.

| Checkout Session at Stripe | Answer |
|---|---|
| open | expired now: the payment fails once, with the outcome `expired`, as Stripe calls it |
| expired already | the same, and nothing is sent |
| paid by card, also in the moment of the cancel | nothing is canceled: the capture is recorded |
| the SEPA debit failed | nothing is canceled: the failure is recorded |
| the SEPA debit is processing, or paid and waiting for its webhook | nothing is sent and nothing changes; try again later |
| cannot be read, or Stripe refuses the expire (a missing permission, a rate limit) | nothing changed; try again |
| the expire timed out, or Stripe failed on it | unknown: the payment stays pending |

After an unknown answer aFina never sends the cancel again. A repeated click and the scheduled lookup read the session:
if the expire arrived, the payment fails then. If it did not, the customer can still pay in that session until Stripe
expires it (24 hours after it was opened), and the payment is settled by what happened. A code of what stopped a cancel is
kept in the operation's `last_error`, for example `payment_processing`, `delayed_payment_awaits_webhook` or
`permission_missing`.

What the customer sees: Stripe's own page says that the session has expired. The order can be paid again, in a new
session. No e-mail is sent. Money that is reported for the payment after its cancel is recorded and opens aFina's review
of late captures.

### Who writes what

| State | Written by | Repeated or interrupted |
|---|---|---|
| Checkout Session: open to expired, or open to completed | the cancel, Stripe's clock, the customer; Stripe lets one win | the same idempotency key; a closed session is read, not expired |
| aFina payment: pending to failed or captured | the webhook, the lookup, the cancel; each under aFina's lock of the payment | a fact is recorded once by its id |
| aFina's cancel operation | the operator's request, one per payment | not sent: can be sent again. Interrupted after sending: unknown, only looked up |
