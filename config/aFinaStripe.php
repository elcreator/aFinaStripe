<?php

/**
 * aFinaStripe settings, read as `cms.settings.aFinaStripe`. A site overrides a key in its own
 * `cms.settings.aFinaStripe` config; keys it leaves out keep these defaults.
 */
return [
    /*
     * Turns the whole package off when false: no payment provider, so no Stripe webhooks are accepted. Nothing
     * of the package is registered in the core; migrations, config and lang stay. See README, "Turning the package off".
     */
    'enabled' => (bool) env('AFINASTRIPE_ENABLED', true),

    'refunds' => [
        /*
         * Refunds made in the Stripe Dashboard, outside aFina:
         * - 'webhook': recorded from their webhooks on the payment of their PaymentIntent (the period's order for a
         *   subscription invoice), so the order shows the refund without anyone acting on the site; a pending one
         *   is reserved until it settles; a site refund asked while such a webhook is still unprocessed is refused
         *   (`dashboard_refund_unrecorded`);
         * - 'manual': held for the operator (the webhook receipt is quarantined as `dashboard_refund_held`); a site
         *   refund of exactly the same amount adopts the unrecorded Stripe refund instead of sending a second one.
         * Any other value acts as 'manual'. Read when a receipt is processed (see docs/refunds.md#dashboard-refunds).
         */
        'dashboard' => 'webhook',
    ],

    'settlements' => [
        /*
         * Reads what moved the Stripe balance (charges, fees, refunds, disputes, reserves, payouts) once a day, so that
         * aFina can reconcile it. Off by default: a restricted key needs the permissions `balance_read`, `payout_read` and
         * `report_runs_and_report_types_read` for it, which payments do not. See docs/settlements.md.
         */
        'enabled' => (bool) env('AFINASTRIPE_SETTLEMENTS', false),
    ],
];
