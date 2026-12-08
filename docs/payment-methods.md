# Payment methods

Back to the [README](../README.md).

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
