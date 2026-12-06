<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;

/**
 * Stripe provider skeleton. create, query and webhook handling arrive in the
 * next cards; until then nothing here talks to Stripe or moves money.
 */
final class StripeProvider implements PaymentProviderInterface, WebhookPaymentProvider
{
    public const ID = 'stripe';

    /** Secret connection fields; the kernel encrypts them and never shows them back. */
    public const SECRET_FIELDS = ['secret_key', 'webhook_secret'];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(
            id: self::ID,
            name: 'Stripe',
            sdkVersion: '1.0',
            package: 'elcreator/afinastripe',
            version: aFinaStripeServiceProvider::VERSION,
            configSchema: [
                ['key' => 'secret_key', 'type' => 'secret', 'label' => 'aFinaStripe::global.field_secret_key', 'required' => true, 'help' => 'aFinaStripe::global.help_secret_key'],
                ['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'aFinaStripe::global.field_webhook_secret', 'required' => true, 'help' => 'aFinaStripe::global.help_webhook_secret'],
                ['key' => 'account_id', 'type' => 'string', 'label' => 'aFinaStripe::global.field_account_id', 'required' => true, 'help' => 'aFinaStripe::global.help_account_id'],
                ['key' => 'environment', 'type' => 'enum', 'label' => 'aFinaStripe::global.field_environment', 'required' => true, 'options' => ['test', 'live']],
            ],
            paymentMethods: ['card'],
            // The kernel SDK offers create and webhooks only; query is a provider method for recovery.
            // No capture, refund or cancel in the MVP.
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS],
            limits: ['idempotent_mutations' => true],
            sandbox: true,
            webhookAuth: 'signature',
            apiVersions: [StripeApi::API_VERSION],
            documentation: ['https://docs.stripe.com/webhooks', 'https://docs.stripe.com/api/idempotent_requests'],
        );
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(false, $connection->environment(), $connection->accountKey(), [], 'Not implemented yet.');
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'not_implemented');
    }

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        throw new WebhookVerificationException('Stripe webhook verification is not implemented yet.');
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        return ProviderFacts::none();
    }
}
