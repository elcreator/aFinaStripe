# Testing against stripe-mock

Back to the [README](../README.md).

All options are listed in [Configuration](configuration.md#environment-variables).

Set `AFINA_STRIPE_API_BASE` to a stripe-mock URL to send API calls there. This applies to
`sk_test_` keys only, so a live key is never sent anywhere but Stripe. stripe-mock accepts
`allowed_payment_method_types[]=sepa_debit`. It does not send webhooks, so the test suite uses
synthetic events shaped after Stripe's documentation.

```sh
AFINA_PATH_TEST=../aFina EVO_CORE_PATH_TEST=../evolution/core php <evo-core>/vendor/pestphp/pest/bin/pest --no-coverage
```
