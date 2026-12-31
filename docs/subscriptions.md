# Subscriptions (Stripe Billing)

Back to the [README](../README.md).

aFinaStripe implements aFina's recurring contract (`RecurringProvider`, capability `recurring`, aFina 0.1.8 or
later). Stripe charges, renews and retries on its own; aFina records what Stripe reports. Plans, access levels,
grace periods and e-mails belong to a subscriptions package, which calls the provider only through aFina's
`RecurringPayments`.

## Prices

The provider knows no plans. Every call names a Stripe Price id (`price_…`) that the caller maps from its own
configuration, so any number of levels and prices works without a change here. A plan code, or anything else
that is not a `price_…` id, is refused before Stripe is called (`invalid_price`). The VAT a price includes is
part of the Stripe Price (for example `tax_behavior=inclusive`).

## Calls

| Call | Stripe | Result |
|---|---|---|
| `checkout()` | `POST /v1/checkout/sessions` with `mode=subscription`, the price and quantity, card payments | pending, with the Checkout page to redirect to and Stripe's `expires_at` as `expiresAt` |
| `expireCheckout()` | `GET /v1/checkout/sessions/{id}`, then `POST /v1/checkout/sessions/{id}/expire` while it is open | confirmed when closed or already expired; rejected `checkout_completed` when the customer finished it |
| `changePriceNow()` (upgrade, monthly to yearly), with or without `whenPaid` | `POST /v1/subscriptions/{id}` with `proration_behavior=always_invoice` and `payment_behavior=pending_if_incomplete` | confirmed with the new price; pending while the prorated invoice waits for payment, the state naming it as `pendingUpdate` |
| `schedulePriceChange()` (downgrade) | a Subscription Schedule: the current price until the period end, then the new one, `end_behavior=release` | confirmed, the state carries the pending change and its date |
| `cancel()` at the period end | `cancel_at_period_end=true` | confirmed, access stays until the period end |
| `cancel()` now | `DELETE /v1/subscriptions/{id}` | confirmed, canceled |
| `resume()` | `cancel_at_period_end=false` | confirmed |
| `subscription()` | `GET /v1/subscriptions/{id}` with its schedule | the state |

- **Checkout.** Only opaque references go to Stripe: metadata `afina_local_ref` (the subscriber reference the
  caller passed) on the session and, through `subscription_data`, on the subscription and every invoice it
  raises. No name or e-mail is sent; Stripe asks the customer on its own page. An existing customer is passed by
  its `cus_…` id. Access starts with the paid invoice's webhook, never with the customer's return to the site.
- **Upgrade.** The renewal date stays, and the difference is invoiced at once. With
  `pending_if_incomplete` Stripe keeps the old price until that invoice is paid, so a declined card upgrades
  nothing. The item keeps its quantity. An upgrade drops a downgrade scheduled before. To the current price it
  only drops that downgrade. Meanwhile the state keeps the old price and names the new one and the unpaid
  invoice (the subscription's `latest_invoice`) as `pendingUpdate`. Once it is paid
  (`customer.subscription.pending_update_applied`) or not paid in time (`pending_update_expired`) the next state
  carries the new or the old price, without a pending update. Stripe always works this way, so
  `changePriceNow(whenPaid: true)` and the plain call send the same request.
- **Closing a Checkout.** `expireCheckout()` closes only a subscription Checkout this site opened (others are
  refused as `unsupported_checkout`, an unknown one as `resource_missing`). It reads the session first, so a
  repeat answers from its status without writing; a session finished between the read and the write is read
  again. Nothing is charged or refunded.
- **Downgrade.** Stripe applies the new price at the period end itself, so the renewal is billed at the lower
  price whatever the site does. A new scheduled change replaces the previous one. A subscription that cancels at
  the period end is refused (`subscription_canceling`); resume it first. Canceling at the period end drops a
  scheduled downgrade, and a resume does not restore it.
- **What a downgrade keeps.** Both phases are built from the current phase as Stripe holds it (made from the
  subscription when it has no schedule yet): quantity, applied discounts, default and item tax rates, automatic
  tax, collection method, default payment method, invoice settings, billing cycle anchor, Connect fields and
  metadata. The new phase differs only in the price; a trial stays in the current phase. The schedule's default
  settings are not touched, so both phases keep inheriting them. What cannot be carried safely is refused, and a
  schedule made for that change is released again (two writes, so Stripe sends its schedule webhooks):
  - `trial_spans_change`: the trial ends after the period end;
  - `discount_not_carried`: a coupon or promotion code with no applied discount behind it; in a new phase
    Stripe would redeem it into a new discount, restarting it;
  - `unsupported_schedule`: one-off invoice items on the current phase, or a phase setting this provider does
    not know.
- **Checks before writing.** The key mode must match the connection and the caller's environment; the
  subscription must be one this site opened (metadata `afina_local_ref`), of the connection's mode, with exactly
  one item with a quantity (`unsupported_subscription_shape`). A new price must be active, recurring and in the subscription's currency (`price_not_recurring`,
  `currency_mismatch`). Each refusal names its code and changes nothing.
- **Retries.** A call that needs several requests reads the subscription first and skips what is done already.
  Each write carries an `Idempotency-Key` made of aFina's key, the step and its parameters. A timeout, a
  connection error or a Stripe 5xx after a write, or a refusal after an earlier write took effect, leaves the
  call unknown. A failure before any write refuses it, so the caller can try again with a new key.
- **State.** Every answer is read back from Stripe last and timed by Stripe's clock (the response `Date`), so it
  ranks correctly against the webhooks of the same change. Without that header the call answers pending and
  the webhook brings the state.

## Webhooks

Subscribe the endpoint to the events in [Webhook events](webhooks.md#subscriptions). Times come from Stripe, never
from the time an event arrived:

- **Subscription events** report the state: `trialing` stays `trialing` with `trial_end` as `trialEndsAt` (aFina
  shows it as `active` while `subscriptions.trialing_as_active` is on, the default); `active` is `active`;
  `past_due`, `unpaid` and `paused` are `past_due`; `incomplete` stays `incomplete`; `canceled` and `incomplete_expired` are `canceled`.
  The period comes from the subscription item. An event is a snapshot that may arrive late, so the provider reads
  the subscription again with its schedule (`GET /v1/subscriptions/{id}?expand[]=schedule`) and reports that
  state, timed by the response `Date`. A late event then reports what Stripe holds now and cannot undo a change
  answered in the same second, and a scheduled downgrade is reported as the state's pending change. A timeout,
  a Stripe 5xx or an answer without `Date` makes the webhook answer 503, so Stripe retries. A subscription Stripe
  no longer returns (404), or returns without our metadata, as another id or of the other mode, quarantines the
  event as `invalid_event`. aFina keeps the newest state per subscription, whatever order the events arrive in.
- **A paid invoice** opens one aFina payment, keyed by its PaymentIntent, and publishes
  `SubscriptionInvoicePaid` with the billing reason (`create`, `cycle`, `update`), the service period and the
  price. If the event does not include the invoice's payments, or cuts the list short (`has_more`), they are
  listed in full (`GET /v1/invoice_payments`, up to 10 pages of 100). A list longer than that, or a malformed
  page, quarantines the event; a timeout or a Stripe 5xx answers 503. The invoice must be paid by exactly one PaymentIntent whose amount and currency
  match the invoice; otherwise the event is quarantined for an operator. `PaymentCaptured` waits until the
  subscriptions package allocates the invoice to the order of its period. A zero invoice (a trial or a full
  discount) moves no money and records nothing.
- **A failed attempt** (`invoice.payment_failed`, or `invoice.payment_action_required` as
  `authentication_required`) publishes `SubscriptionInvoiceFailed` once per attempt number. Failures after the
  invoice is paid change nothing.
- Subscriptions and invoices without metadata `afina_local_ref` belong to another integration and are ignored.
  An authentic event of ours that cannot be read safely (an unknown status, several items, a missing period) is
  quarantined as `invalid_event`, never guessed.

## Refunds

A paid period is refunded through aFina like any payment, from the order of that period: the refund goes to the
invoice's PaymentIntent and leaves the other periods untouched, and `PaymentRefunded` names the invoice as
`invoice_ref`. Order lines the refund names go to Stripe as metadata `afina_lines` (JSON), or as
`afina_lines_count` when they do not fit a metadata value; they never change the amount. See [Refunds](refunds.md).

A refund never cancels the subscription. A package that refunds a period and then ends the subscription calls
`cancel()` itself and follows aFina's
[required pattern for a cancel after a refund](https://github.com/elcreator/aFina/blob/main/docs/integration/subscriptions-saas.md#required-pattern-cancel-at-the-provider-after-a-refund):
remember the cancel with the refund, retry it with a new key, alert the operator until it is confirmed, and never
refund again.

A refund of a period made in the Stripe Dashboard is linked through the invoice its PaymentIntent paid. With
`cms.settings.aFinaStripe.refunds.dashboard` = `webhook` (the default) it is recorded at once and
`PaymentRefunded` names that period's order only; with `manual` it is held for the operator, and refunding that
period on the site with the same amount, partial or full, adopts it instead of refunding twice. Either way a
site refund never returns money Stripe has already returned, and in `webhook` mode a site refund is refused while a
Dashboard refund's webhook is still unprocessed. See [Dashboard refunds](refunds.md#dashboard-refunds).

## Restricted key

Besides the access in the [Quick start](../README.md#quick-start), a restricted key needs write access to
Subscriptions and Subscription Schedules and read access to Prices and Invoices (invoice payments).
*Check connection* names what is missing; the connection still takes one-time payments without it.
