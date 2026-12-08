<?php

/**
 * aFinaStripe settings, read as `cms.settings.aFinaStripe`. A site overrides a key in its own
 * `cms.settings.aFinaStripe` config; keys it leaves out keep these defaults.
 */
return [
    'refunds' => [
        /*
         * Refunds made in the Stripe Dashboard, outside aFina:
         * - 'webhook': recorded from their webhooks on the payment of their PaymentIntent (the period's order for a
         *   subscription invoice), so the order shows the refund without anyone acting on the site; a site refund
         *   asked while such a webhook is still unprocessed is refused (`dashboard_refund_unrecorded`);
         * - 'manual': held for the operator (the webhook receipt is quarantined as `dashboard_refund_held`); a site
         *   refund of exactly the same amount adopts the unrecorded Stripe refund instead of sending a second one
         *   (see docs/refunds.md#dashboard-refunds).
         * Any other value acts as 'manual'. Read when a receipt is processed; do not switch it while refunds are in
         * flight (see docs/refunds.md#dashboard-refunds).
         */
        'dashboard' => 'webhook',
    ],
];
