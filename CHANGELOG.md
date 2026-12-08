# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Earlier releases are described by their
tags and pull requests.

## [Unreleased]

### Changed

- Requires aFina 0.1.9, which tells the provider which refunds of a payment it has already recorded.
- `refunds.dashboard = manual`: a site refund adopts the held Dashboard refund of exactly its
  amount, partial or full. If several have that amount, the oldest goes first. A Stripe refund
  that aFina has already recorded is never adopted. aFina is asked again right before the
  adoption. If it cannot confirm the refund is still unrecorded, nothing is written and the
  refund is left `unknown`. The refusal `dashboard_refund_unconfirmed` is gone.
- `refunds.dashboard = webhook`: a site refund asked while a Dashboard refund's webhook is still
  unprocessed sends nothing and is left `unknown`. The webhook records the Dashboard refund, and
  the site refund ends as `not_received` once its window is over. Before, a site refund of the
  same partial amount was sent as a second refund. A full Dashboard refund is no longer adopted
  in this mode: the site refund is refused as `already_refunded`.
- A refund carrying this refund's metadata whose id aFina holds under another refund is never
  answered as this refund, by `refund()` or by `findRefund()`.
