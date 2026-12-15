<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aFinaStripe',

    'field_secret_key' => 'Secret key',
    'help_secret_key' => 'The restricted or secret API key of your Stripe account (sk_… or rk_…), of the same mode as the environment. It is stored encrypted and never shown again.',
    'field_webhook_secret' => 'Webhook signing secret',
    'help_webhook_secret' => 'The signing secret of the webhook endpoint, starting with whsec_. Stripe shows it once the endpoint exists, so it is entered after the connection is created.',
    'field_account_id' => 'Account ID',
    'help_account_id' => 'Your Stripe account ID, starting with acct_. Webhooks from other accounts are refused.',
    'field_environment' => 'Environment',
];
