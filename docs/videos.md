# Videos

Back to the [README](../README.md).

Recorded on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: an Evolution CMS 3.5 shop with sCommerce, aFina with aFinaStripe (card and SEPA Direct Debit), aDolibarr, aVoucher and eMCP. Payments run on a local Stripe Checkout mock with signed webhooks: no real money. Click a clip for the MP4. The full gallery is in [elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo).

## The buyer

### Payment methods at checkout

Details filled in from the account; card and SEPA Direct Debit come from aFina, the gift card from aVoucher, in the order the admin set.

[![Payment methods at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.mp4)

### Card payment

Stripe Checkout (the local mock) takes the payment, the signed webhook reaches aFina, the worker books it and the thank-you page turns paid.

[![Card payment](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

### SEPA Direct Debit

The second method: the mandate is accepted and the debit is processing until the bank confirms it; then the order is paid.

[![SEPA Direct Debit](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.mp4)

### Paying the rest

The part the gift card did not cover is paid by card: two payments, one paid order.

[![Paying the rest](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.mp4)

## The seller

### The order's payments ledger

HOME-1001 paid by card: one captured row, recorded by aFina from the signed webhook.

[![Payments ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.mp4)

### Two payments, one order

HOME-1003: a gift card and a card, two ledger rows, balance due 0.00.

[![Two payments](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.mp4)

### Switching a payment method off

SEPA is unpublished in sCommerce without losing its settings; the checkout no longer offers it.

[![Disable a payment method](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.mp4)

### Renaming a payment method

Title and brand text are edited in sCommerce; the storefront shows them.

[![Rename a payment method](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.mp4)

### Connections without secrets

Stripe test and live and Dolibarr: credentials present, never shown; the Stripe methods offered to the sCommerce checkout.

[![aFina connections](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.mp4)

## AI agents through eMCP

### Payment methods

`afina.scommerce.payment_methods`: card and SEPA, both available.

[![MCP payment methods](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.mp4)
