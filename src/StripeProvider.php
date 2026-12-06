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
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Security\SecretMask;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\RateLimitException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/**
 * Stripe provider. create() opens a hosted Checkout Session (full redirect, card data
 * never touches this server); query() and recovery() read it back. Webhook handling
 * arrives in the next cards. Money facts come only from verified webhooks.
 */
final class StripeProvider implements PaymentProviderInterface, WebhookPaymentProvider
{
    public const ID = 'stripe';

    /** Secret connection fields; the kernel encrypts them and never shows them back. */
    public const SECRET_FIELDS = ['secret_key', 'webhook_secret'];

    /** Most pages of recent sessions recovery scans before giving up as inconclusive. */
    private const RECOVERY_PAGES = 5;

    /** @param ClientInterface|null $http test seam; null uses the SDK's cURL client */
    public function __construct(private ?ClientInterface $http = null)
    {
    }

    /** Stripe idempotency key for a kernel operation key: same input, same output, on every retry. */
    public static function stripeIdempotencyKey(string $operationKey): string
    {
        return 'afina_' . hash('sha256', $operationKey);
    }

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
        $secret = (string) $request->credentials->get('secret_key');

        try {
            $rejection = $this->validate($request, $secret);

            if ($rejection !== null) {
                return new PaymentResult(OutcomeStatus::REJECTED, errorCode: $rejection);
            }

            $session = $this->client($secret)->checkout->sessions->create(
                $this->sessionParams($request),
                ['idempotency_key' => self::stripeIdempotencyKey($request->idempotencyKey)],
            );

            return $this->sessionResult($session);
        } catch (\Throwable $e) {
            return $this->failure($e, $secret);
        }
    }

    /**
     * Recovery callback for an unknown create: finds the Checkout Session this payment
     * opened, so a timeout never leads to a second one.
     *
     * @return \Closure(OperationContext): Recovery
     */
    public function recovery(PaymentRequest $request): \Closure
    {
        return fn (OperationContext $op): Recovery => $this->recoverCreate($request->credentials, $request->paymentId, $op->idempotencyKey);
    }

    public function recoverCreate(ScopedCredentials $credentials, string $paymentId, string $operationKey): Recovery
    {
        $secret = (string) $credentials->get('secret_key');

        try {
            $client = $this->client($secret);
            $params = ['limit' => 100, 'created' => ['gte' => time() - 86400]];
            $hash = self::operationHash($operationKey);

            for ($page = 0; $page < self::RECOVERY_PAGES; $page++) {
                $list = $client->checkout->sessions->all($params);
                $last = null;

                foreach ($list->data as $session) {
                    $last = $session;
                    $meta = $session->metadata;

                    if (($meta['afina_payment_id'] ?? null) === $paymentId && ($meta['afina_operation'] ?? null) === $hash) {
                        return Recovery::found($this->sessionResult($session)->toArray());
                    }
                }

                if (!$list->has_more || $last === null) {
                    return Recovery::absent();
                }

                $params['starting_after'] = $last->id;
            }

            return Recovery::inconclusive('Too many recent sessions to scan.');
        } catch (\Throwable $e) {
            return Recovery::inconclusive(SecretMask::scrub($e->getMessage(), [$secret]));
        }
    }

    /**
     * Read-only status of a Checkout Session (cs_) or PaymentIntent (pi_). It is evidence
     * for recovery and reconciliation; the ledger moves only on verified webhook facts.
     */
    public function query(ScopedCredentials $credentials, string $remoteId): PaymentResult
    {
        $secret = (string) $credentials->get('secret_key');

        try {
            $client = $this->client($secret);

            if (str_starts_with($remoteId, 'pi_')) {
                $intent = $client->paymentIntents->retrieve($remoteId);
                $status = match ($intent->status) {
                    'succeeded' => OutcomeStatus::CONFIRMED,
                    'canceled' => OutcomeStatus::REJECTED,
                    default => OutcomeStatus::PENDING,
                };

                return new PaymentResult($status, (string) $intent->id, null, $status === OutcomeStatus::REJECTED ? 'payment_canceled' : null, [
                    'payment_intent' => (string) $intent->id,
                    'intent_status' => (string) $intent->status,
                    'livemode' => (bool) $intent->livemode,
                ]);
            }

            if (!str_starts_with($remoteId, 'cs_')) {
                return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'unsupported_remote_id');
            }

            return $this->sessionResult($client->checkout->sessions->retrieve($remoteId));
        } catch (\Throwable $e) {
            return $this->failure($e, $secret);
        }
    }

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        throw new WebhookVerificationException('Stripe webhook verification is not implemented yet.');
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        return ProviderFacts::none();
    }

    private function client(string $secret): StripeClient
    {
        if ($this->http !== null) {
            ApiRequestor::setHttpClient($this->http);
        }

        return new StripeClient([
            'api_key' => $secret,
            'stripe_version' => StripeApi::API_VERSION,
            // Retries belong to the kernel operation, which reuses the same idempotency key.
            'max_network_retries' => 0,
        ]);
    }

    /** @return string|null a rejection code when the request cannot be sent at all */
    private function validate(PaymentRequest $request, string $secret): ?string
    {
        if ($secret === '') {
            return 'missing_credentials';
        }

        // A test key must never open live payments and vice versa.
        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m) || $m[1] !== $request->context->environment) {
            return 'environment_mismatch';
        }

        foreach (['success_url', 'cancel_url'] as $key) {
            $url = $request->metadata[$key] ?? null;

            $scheme = $request->context->environment === 'live' ? 'https' : 'https?';

            if (!is_string($url) || !preg_match('~^' . $scheme . '://[^\s]+$~i', $url)) {
                return 'invalid_return_url';
            }
        }

        return StripeAmount::toStripe($request->money) === null ? 'amount_not_representable' : null;
    }

    /** @return array<string, mixed> */
    private function sessionParams(PaymentRequest $request): array
    {
        // Opaque references only: no customer name, email or address reaches Stripe metadata.
        $metadata = [
            'afina_payment_id' => $request->paymentId,
            'afina_operation' => self::operationHash($request->idempotencyKey),
        ];

        return [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'client_reference_id' => $request->paymentId,
            'success_url' => $request->metadata['success_url'],
            'cancel_url' => $request->metadata['cancel_url'],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($request->money->currency),
                    'unit_amount' => StripeAmount::toStripe($request->money),
                    'product_data' => ['name' => 'Order ' . $request->orderLocalId],
                ],
            ]],
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
        ];
    }

    private static function operationHash(string $operationKey): string
    {
        return substr(hash('sha256', $operationKey), 0, 32);
    }

    private function sessionResult(object $session): PaymentResult
    {
        $id = (string) ($session->id ?? '');

        // A success without an id or redirect cannot be used, but the session may exist.
        if ($id === '' || (($session->status ?? 'open') === 'open' && empty($session->url))) {
            return new PaymentResult(OutcomeStatus::UNKNOWN, errorCode: 'incomplete_response');
        }

        $status = (string) ($session->status ?? 'open');
        $paid = in_array($session->payment_status ?? '', ['paid', 'no_payment_required'], true);
        $outcome = match (true) {
            $status === 'expired' => OutcomeStatus::REJECTED,
            $status === 'complete' && $paid => OutcomeStatus::CONFIRMED,
            default => OutcomeStatus::PENDING,
        };

        return new PaymentResult($outcome, $id, $status === 'open' ? (string) $session->url : null, $outcome === OutcomeStatus::REJECTED ? 'session_expired' : null, array_filter([
            'checkout_session' => $id,
            'session_status' => $status,
            'payment_status' => (string) ($session->payment_status ?? ''),
            'payment_intent' => is_string($session->payment_intent ?? null) ? $session->payment_intent : null,
            'livemode' => (bool) ($session->livemode ?? false),
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    /** Maps an error to an outcome; ambiguity is UNKNOWN, and no message carrying a secret leaves here. */
    private function failure(\Throwable $e, string $secret): PaymentResult
    {
        if ($e instanceof ApiConnectionException || $e instanceof RateLimitException || $e instanceof IdempotencyException) {
            return new PaymentResult(OutcomeStatus::UNKNOWN, errorCode: $e instanceof ApiConnectionException ? 'connection_error' : 'stripe_retryable');
        }

        if ($e instanceof ApiErrorException) {
            if (($e->getHttpStatus() ?? 500) >= 500) {
                return new PaymentResult(OutcomeStatus::UNKNOWN, errorCode: 'stripe_server_error');
            }

            $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $e->getStripeCode())) ?: 'stripe_rejected';

            return new PaymentResult(OutcomeStatus::REJECTED, errorCode: substr($code, 0, 64));
        }

        // Not chained: a previous exception's trace could carry the key.
        throw new \RuntimeException(SecretMask::redact(SecretMask::scrub($e->getMessage(), [$secret])));
    }
}
