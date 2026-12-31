# Configuration reference

Every option of aFinaStripe in one place. For the options of the aFina kernel (for example the
operations lease), see [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

aFinaStripe has three places for settings: the connection form in the manager, one config file and the environment variables below.
It registers no manager module, EVO system setting, snippet, plugin parameter or permission of its own.

## Connection fields (manager)

Set in the EVO manager: Modules > aFina > Connections > *Add connection* > Stripe. Create one connection per environment.
Changes apply to the next request; no restart or cache clear is needed. The worker reads the stored
connection each time it runs an operation.

| Field | Key | Type | Required | Meaning |
| --- | --- | --- | --- | --- |
| Secret key | `secret_key` | secret | yes | Restricted or secret Stripe API key (`sk_test_`, `rk_test_`, `sk_live_`, `rk_live_`). Its mode must match the connection's environment. Stored encrypted, never shown again. |
| Webhook signing secret | `webhook_secret` | secret | yes | Signing secret (`whsec_`) of the webhook endpoint. Stored encrypted, never shown again. |
| Account ID | `account_id` | string | yes | Stripe account ID (`acct_`). Webhooks from other accounts are refused. |
| Environment | `environment` | `test` or `live` | yes | Which Stripe mode the connection uses. |

See [Quick start](../README.md#quick-start) for the setup steps and [Webhook events](webhooks.md) for the endpoint.

### Permissions of a restricted key

| Stripe resource | Access | What for | Without it |
| --- | --- | --- | --- |
| Checkout Sessions | write | open a payment, find it again, look up a pending one, [cancel](recovery.md#canceling-a-pending-payment) an open one | no payment is opened; with read access only, a cancel changes nothing |
| Refunds | write | [refunds](refunds.md) and their lookup | refunds are refused |
| PaymentIntents | read | refunds; the lookup and cancel of a payment whose Checkout the customer completed | such a lookup records nothing and such a cancel changes nothing; webhooks still record the payment |
| Charges | read | the time of a card capture found by a lookup: the PaymentIntent is read with its latest charge | the same |

Subscriptions and [settlements](settlements.md#turning-it-on) need more.

## Config file

Defaults are in `config/aFinaStripe.php`. A site overrides a key in its own `cms.settings.aFinaStripe` config;
keys it leaves out keep the package default. The value is read when a payment provider is created, so restart
the queue worker (and clear the config cache if the site caches config) after a change.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `enabled` | bool | `true` (env `AFINASTRIPE_ENABLED`) | `false` turns the package off: no payment provider is registered, so Stripe webhooks are rejected and no payment is created. Migrations, config and lang stay. See [Turning the package off](../README.md#turning-the-package-off). |
| `refunds.dashboard` | string: `webhook` or `manual` | `webhook` | How a refund made in the Stripe Dashboard is handled. `webhook` records it from its webhooks; `manual` holds it for the operator, and a site refund of the same amount adopts it. Any other value acts as `manual`. See [Dashboard refunds](refunds.md#dashboard-refunds). |
| `settlements.enabled` | bool | `false` (env `AFINASTRIPE_SETTLEMENTS`) | `true` reads what moved the Stripe balance once a day, for aFina's reconciliation. The Stripe key needs more permissions for it. See [Settlements](settlements.md). |

## Environment variables

Set in the process environment of the web server and of the queue worker. Restart both after a change.

| Variable | Type | Default | Meaning |
| --- | --- | --- | --- |
| `AFINASTRIPE_ENABLED` | bool | `true` | Sets `enabled`. `false` turns the package off, for example on a staging copy of a live site. |
| `AFINASTRIPE_SETTLEMENTS` | bool | `false` | Sets `settlements.enabled`. |
| `AFINA_STRIPE_API_BASE` | URL | unset | Sends Stripe API calls to this base URL (for example stripe-mock). Applies to test keys (`sk_test_`) only, so a live key is never sent anywhere but Stripe. An invalid URL is ignored. See [Testing against stripe-mock](testing.md). |

## Kernel options this package reads

How often a pending payment is looked up follows aFina's `finance.pending_poll_after_minutes` (default 10) and
`finance.recover_max_minutes` (default 360): see [A pending payment](recovery.md#a-pending-payment).

aFinaStripe also reads `cms.settings.aFina.operations.lease_seconds` (default 300) so that its recovery windows follow
the kernel runner's lease. It is an aFina option: see the
[aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

## Precedence

- `refunds.dashboard`: the site's `cms.settings.aFinaStripe` value wins over the package default.
- `AFINA_STRIPE_API_BASE`: no other source. It is ignored for live keys.
