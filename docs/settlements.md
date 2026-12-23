# Settlements

Back to the [README](../README.md).

Stripe keeps fees, refunds, disputes and reserves back before it pays out, so a deposit at the bank is not what the shop
sold. With settlements on, aFinaStripe reads what moved the Stripe balance and aFina checks, per currency and day:

    opening balance + movements = closing balance

A cent nobody explains is shown in aFina under **Reviews**. How aFina records, compares and decides is in its
[settlements documentation](https://github.com/elcreator/aFina/blob/main/docs/settlements.md).

Nothing here charges, refunds or pays out, and no movement becomes a payment or a sale in the shop.

## Turning it on

It is off by default, because a restricted key made for payments lacks the permissions it needs.

1. Use an aFina that has settlements. With an older one the settings below do nothing.
2. In the Stripe Dashboard, edit the key of the **live** connection and add, as Stripe's
   [permissions reference](https://docs.stripe.com/keys/permissions-reference) names them:

   | Permission | What for |
   | --- | --- |
   | `balance_read` | balance transactions |
   | `payout_read` | payouts |
   | `report_runs_and_report_types_read` | opening and closing balances, from the balance summary report |

   An unrestricted key has them. The reference names no permission for downloading the report file. If Stripe refuses the
   download, the message asks for `file_read`. A key that may also read charges, refunds and disputes gives the
   [rates](#what-becomes-what) of payments in other currencies; without it everything else is read.
3. Set `settlements.enabled` to `true`, or `AFINASTRIPE_SETTLEMENTS=true`.
4. Run `php artisan afina:stripe:settlements` once and read its output. A missing permission is named there. Payments,
   refunds and subscriptions work with or without these permissions.

## Reading

The CMS scheduler runs `afina:stripe:settlements` daily at 13:00 server time, for every active live connection.

```sh
php artisan afina:stripe:settlements                                     # the last seven days, as far as they are not done
php artisan afina:stripe:settlements <connection id> --from=2027-01-01   # from a day on, up to the last one Stripe has
php artisan afina:stripe:settlements --from=2027-01-01 --to=2027-01-31 --again
```

- Each UTC day is a statement of its own. Stripe has a day complete by noon of the next one.
- A day is read again until three days after its end, since Stripe may still be listing what a payout carried. Then it is
  done and skipped, unless you say `--again`. A day with an automatic payout that Stripe still reports as being reconciled
  is not done, however late: it is read again until Stripe has finished listing what the payout carried.
- A run that was stopped goes on with the first day that is not done. What it read stays, and reading it again counts
  nothing twice. With aFina 0.1.85 it goes on within that day, with the page it stopped at; `--again` reads each day from its
  start. With an older aFina a stopped day begins at its start.
- A day older than the window is not read by itself. If the site was off for longer, give `--from`.
- Every request has a bounded answer: 100 movements at a time. One run waits up to ten minutes per day for Stripe to
  prepare the report. Reading asks Stripe to create that report; nothing else is written there.

### A day that is not complete

With aFina 0.1.85 the day's case under **Reviews** says why, and so does the command:

| Reason | When | What happens next |
| --- | --- | --- |
| `permission_missing` | the key lacks a permission, which the note names (a long name as `report_runs_and_report_types (read)`) | the command stops reading this connection and fails; add the permission and run it again |
| `report_not_ready` | Stripe's balance report does not cover the day yet, is still being prepared, or failed | the next run looks again; a failed report is asked for anew after 15 minutes, a pending one after 12 hours |
| `unreadable_movement` | a balance transaction or payout could not be read; the note has its id | no movement of that page of 100 is recorded, and the rest of the day waits; later days are read, and the next run asks that page again |
| `other` | the report could not be read, or begins after the day does | see the note |

An older aFina shows only that the day is not complete, and the command prints the reason. There the readable movements of the
day are recorded.

## What becomes what

| Stripe | aFina |
| --- | --- |
| `charge`, `payment` | `charge` |
| `refund`, `payment_refund`; failed refunds | `refund`; `refund_reversal` |
| disputes; disputes won | `dispute`; `dispute_reversal` |
| `stripe_fee`, `stripe_fx_fee`, `tax_fee` and the reporting category `fee` | `fee` |
| `reserved_funds`, `reserve_hold`, `reserve_release`, reserves of payment networks, of Connect and of a minimum balance | `reserve_hold`, `reserve_release` |
| `currency_conversion` | `conversion` |
| `payout`; failed or canceled payouts | `payout`; `payout_reversal` |
| `topup`, `topup_reversal` | `topup` |
| `charge_failure`: debits that bounced | `charge_failure`; `adjustment` with an aFina before 0.1.85 |
| parts of an authorization never captured, other adjustments | `adjustment` |
| anything else, such as Connect transfers, Issuing or Capital | `other`: it counts, and the accountant says what it is |

- **Fees** inside a movement come from its `fee_details`. If they do not add up to its `fee`, the fees are unknown, and the
  net amount Stripe gave still counts.
- **Payouts.** Stripe's balance report takes an automatic payout off the balance on its arrival date and a manual one
  when it is made, so they are posted on these days. An automatic payout on its way is not listed yet.
- **What a payout carried** is known for automatic payouts, once Stripe has finished listing it. For manual payouts Stripe
  [cannot tell](https://docs.stripe.com/payouts/reconciliation).
- **Rates.** With aFina 0.1.85 a charge, refund or dispute in another currency keeps Stripe's `exchange_rate`, with the digits
  Stripe sent and without the amount in that currency. Stripe's multiplier is for the smallest units, so it is recorded for
  major units: 0.64 from JPY to USD is "100 JPY = 0.64 USD". The transaction does not name the customer's currency, so a page
  that has a rate is asked a second time with the objects behind it. Only their currency is used. If the key may not read
  them, the rate stays unknown.
- **Reserves** stay within the one balance per currency, because Stripe's
  [report](https://docs.stripe.com/reports/balance#report-sections) counts available, pending and reserved funds together.
  The debit and the matching credit of the reserve cancel out there. This was read in the documentation and not seen on an
  account with a reserve; if it is different, the reserve shows as a difference.
- **Reversals** name what they take back when Stripe lists exactly one such movement for the same object.
- Stripe's ids are kept as references. Descriptions, names and addresses are not stored.

## What is not covered

- No real Stripe account was read. The mapping follows Stripe's documentation, read on 2026-12-20, and the tests use a
  made-up account.
- **Test mode has no balances.** Stripe documents the report for live keys, so a test connection, read only when you name
  it, has movements and an open review about its balance.
- **Amounts in the customer's currency.** A charge in another currency counts with the amount and fee Stripe settled. The
  amount the customer paid is not recorded. The rate is not either when the key may not read charges, or for conversions,
  payouts and other movements. What Stripe answers when a key may not read the objects behind a list was not seen: a refusal
  (403 or 400) is taken for that.
- Whether both sides of a `currency_conversion` name the same object is not documented. If they do not, each stays open for
  review.
- Balances other than payments and reserves, such as Issuing, are lines of their own without opening and closing balances.
- If Stripe moves the arrival date of a payout after it was recorded, the payout is shown as corrected. Canceling an automatic
  payout before it arrives can put both movements on different days than Stripe's report does.
- A hold and its release, and two parts of a partly won dispute, are not joined.
- Accounts connected to a Connect platform are not read through the platform.
- A key is not checked to belong to the account id of its connection.
- Movements are not linked to the payments aFina recorded, nor payouts to deposits at the bank.
- The records have no automatic deletion.
