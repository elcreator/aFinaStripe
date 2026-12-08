# A create that timed out

Back to the [README](../README.md).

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
