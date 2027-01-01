# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Earlier releases are described by their
tags and pull requests.

## [Unreleased]

### Added

- The *Edit* page of a connection lists the webhook events to subscribe to, next to its address. Needs aFina 0.1.101.

### Fixed

- *Check connection* works. It always failed with "Not implemented yet.", and aFina keeps the outcome as the connection's
  status, so a Stripe connection made in the manager never became active and checking a working one stopped its
  payments. It now asks Stripe whether the key works, is of the connection's mode, belongs to its account and has the
  permissions that payments and refunds need. Permissions that only subscriptions need are named when missing. When
  Stripe does not answer, only a connection whose current keys were already checked stays active.
  A connection whose status is `error` for this reason becomes active with the next check.

### Added

- A pending one-time payment is looked up at Stripe (`ReportsPaymentStatus`) when `afina:finance:recover` runs and when a
  customer retries a checkout: a lost webhook no longer leaves a card payment or an expired Checkout pending, and an
  expired session is replaced by a new one. A paid SEPA debit is still recorded only by its webhook, since Stripe does not
  say in a lookup when it succeeded. See [docs/recovery.md](docs/recovery.md#a-pending-payment).
- An operator can cancel a pending payment (`CancelsPayment`): its open Checkout Session is expired. Money the customer
  paid at that moment is recorded instead. See [docs/recovery.md](docs/recovery.md#canceling-a-pending-payment).
- Settlements with aFina 0.1.85 ([docs](docs/settlements.md#a-day-that-is-not-complete)); with an older one they work as
  before:
  - An incomplete day says why in aFina's review: `permission_missing`, `report_not_ready`, `unreadable_movement` or
    `other`, with a note. A page with a movement that cannot be read records none of its movements and is read again.
  - `afina:stripe:settlements` goes on with the page a day stopped at. `--again` reads each day from its start.
  - The `exchange_rate` of a charge, refund or dispute is kept, when the key may read these objects.
  - `charge_failure` is a kind of its own instead of an adjustment. A bounced debit recorded as an adjustment before is
    shown as corrected once, when its day is read again.
- Settlements (`settlements.enabled`, off by default): `afina:stripe:settlements` reads the balance transactions, payouts
  and balance summaries of a Stripe account day by day, and aFina reconciles them per currency. It needs an aFina with
  settlements and a key with the permissions `balance_read`, `payout_read` and `report_runs_and_report_types_read`.
  Without them nothing changes. See [docs/settlements.md](docs/settlements.md).
- A refund whose webhooks were lost is found: `ReportsRefunds` lists a payment's refunds (`GET /v1/refunds`) when
  `afina:finance:recover` asks, and gives the facts their webhooks give, so each refund is recorded once. With
  `refunds.dashboard` = `manual` a Dashboard refund is still recorded only by the site refund that adopts it.
- The connection form checks the keys and the account id before anything is stored, takes the account from the account id,
  and asks for the webhook signing secret once the connection exists (with aFina 0.1.72).
- Manager icon constants `MODULE_ICON` (Tabler, for 3.6) and `MODULE_ICON_FALLBACK` (Font Awesome 5, for 3.5).

### Changed

- Requires aFina 0.1.98. Until then an agent, and a role without the capture permission, could cancel a payment as soon as
  a provider supports it.
- `afina:finance:recover` sends one or two requests to Stripe for each pending payment that is due. A restricted key needs
  read access to PaymentIntents and Charges for payments the customer completed; without it webhooks record them as before.
- Docs: money is recorded from verified webhooks and authenticated lookups, not from webhooks only.
- Docs: one configuration reference, `docs/configuration.md`.
- README starts with a one-sentence pitch.

### Added

- `enabled` config key (`AFINASTRIPE_ENABLED`): `false` registers nothing of the package in the core.
- `ExpiresCheckout`: subscription checkouts carry Stripe's `expires_at`, and `expireCheckout()` closes
  an open subscription Checkout of this site (confirmed when already expired, `checkout_completed`
  when the customer finished it, `unsupported_checkout` for any other session).
- `ChangesPriceWhenPaid`: `changePriceNow(whenPaid: true)` sends the same `pending_if_incomplete`
  update as before; the state names the new price and the unpaid invoice (`latest_invoice`) as
  `pendingUpdate` until Stripe applies or drops the update.
- Refunds that name order lines carry them as Stripe metadata `afina_lines` (or
  `afina_lines_count`), without changing the amount. A refunded subscription period's
  `PaymentRefunded` names its invoice (`invoice_ref`).
- README: Known limits. A refund never cancels the subscription; see the cancel-after-refund pattern
  in docs/subscriptions.md.

### Changed

- Requires aFina 0.1.15 for its recurring contract. A Stripe trial is reported as `trialing` with
  `trial_end` as `trialEndsAt`, no longer as `active`; aFina shows it as active while
  `subscriptions.trialing_as_active` is on (the default), so consumers see what they saw before.
- Requires aFina 0.1.10 (now 0.1.15, above), which tells the provider which refunds of a payment it has already recorded,
  links each Stripe refund to one aFina refund, and reserves pending refunds made outside aFina.
- `refunds.dashboard = manual`: a site refund adopts the held Dashboard refund of exactly its
  amount, partial or full. If several have that amount, the oldest goes first. A Stripe refund
  that aFina has already recorded is never adopted. aFina is asked again right before the
  adoption. If it cannot confirm the refund is still unrecorded, nothing is written and the
  refund is left `unknown`. The refusal `dashboard_refund_unconfirmed` is gone.
- `refunds.dashboard = manual`: a refund without aFina metadata is never recorded from a webhook,
  a replayed held receipt included; only the site refund that adopts it records it.
- `refunds.dashboard = webhook`: a site refund asked while a Dashboard refund's webhook is still
  unprocessed sends nothing and fails at once as `dashboard_refund_unrecorded`, keeping nothing
  reserved; the webhook records the Dashboard refund. Before, a site refund of the same partial
  amount was sent as a second refund.
- `refunds.dashboard = webhook`: a pending Dashboard refund (SEPA) is reported as a pending refund, so
  aFina reserves its amount until Stripe settles it and site refunds of the rest go out.
- The mode is read when a receipt is processed. An adoption that loses the race to a webhook
  recording the same Stripe refund ends as `refund_recorded_elsewhere`, with the money recorded once. A full Dashboard refund is no longer adopted
  in this mode: the site refund is refused as `already_refunded`.
- A refund carrying this refund's metadata whose id aFina holds under another refund is answered
  `RefundResult::recordedElsewhere()` by `refund()` and `findRefund()`, which releases this refund.
