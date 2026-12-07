<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Security\SecretMask;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Stripe\WebhookSignature;

/**
 * Stripe provider. create() opens a hosted Checkout Session for one method code, card or
 * sepa_debit (full redirect, card and bank data never touch this server); query() and
 * recovery() read it back. Webhook handling is verified and normalized here. Money facts
 * come only from verified webhooks.
 */
final class StripeProvider implements PaymentProviderInterface, WebhookPaymentProvider, RecoversCreate
{
    public const ID = 'stripe';

    /** Secret connection fields; the kernel encrypts them and never shows them back. */
    public const SECRET_FIELDS = ['secret_key', 'webhook_secret'];

    /** Most pages of recent sessions recovery scans before giving up as inconclusive. */
    private const RECOVERY_PAGES = 5;

    /** Seconds a signed timestamp may differ from now (Stripe's default window). */
    private const SIGNATURE_TOLERANCE = 300;

    /** Method codes this provider opens, with the currencies each accepts (empty: any). */
    public const METHODS = [
        'card' => [],
        'sepa_debit' => ['EUR'],
    ];

    /** Methods whose PaymentIntent fails for good after the Checkout Session completed (debits that bounce). */
    private const DELAYED_METHODS = ['sepa_debit'];

    private const SESSION_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    private const ASYNC_FAILED = 'checkout.session.async_payment_failed';

    private const EXPIRED = 'checkout.session.expired';

    private const INTENT_SUCCEEDED = 'payment_intent.succeeded';

    private const INTENT_FAILED = 'payment_intent.payment_failed';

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
            paymentMethods: array_keys(self::METHODS),
            methodCurrencies: self::METHODS,
            // The kernel SDK offers create and webhooks only; query is a provider method for recovery.
            // No capture, refund or cancel in the MVP.
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS],
            limits: ['idempotent_mutations' => true],
            sandbox: true,
            webhookAuth: 'signature',
            apiVersions: [StripeApi::API_VERSION],
            documentation: ['https://docs.stripe.com/webhooks', 'https://docs.stripe.com/api/idempotent_requests', 'https://docs.stripe.com/payments/sepa-debit'],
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

    /**
     * Authenticates the exact raw body with the connection's signing secret and a timestamp
     * tolerance, then keeps only the identifiers and amounts normalize() needs: no billing
     * details, email or names are retained in the receipt.
     */
    public function verify(WebhookRequest $request): VerifiedNotification
    {
        $secret = (string) $request->credentials->get('webhook_secret');

        // Unreadable secret is not a forgery: the kernel answers 503 so Stripe retries.
        if ($secret === '') {
            throw new \RuntimeException('The webhook signing secret is not available.');
        }

        try {
            WebhookSignature::verifyHeader($request->rawBody, (string) $request->header('Stripe-Signature'), $secret, self::SIGNATURE_TOLERANCE);
        } catch (SignatureVerificationException) {
            throw new WebhookVerificationException('Invalid Stripe signature.');
        }

        $event = json_decode($request->rawBody, true);
        $object = is_array($event) ? ($event['data']['object'] ?? null) : null;

        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)
            || !is_bool($event['livemode'] ?? null) || !is_array($object)) {
            throw new WebhookVerificationException('Malformed Stripe event.');
        }

        try {
            return new VerifiedNotification(
                $event['id'],
                $event['type'],
                $event['livemode'] ? 'live' : 'test',
                is_string($event['account'] ?? null) ? $event['account'] : '',
                VerifiedNotification::hashBody($request->rawBody),
                self::minimalData($event['type'], $object, (int) ($event['created'] ?? 0)),
            );
        } catch (FinanceException) {
            throw new WebhookVerificationException('Malformed Stripe event.');
        }
    }

    /**
     * Money facts come from Checkout Session events, linked by the session id the kernel stored
     * as the remote payment id, and from payment_intent.succeeded, linked by the afina_payment_id
     * the session copied onto its PaymentIntent, so a lost session event does not lose the capture.
     * The fact identity is the PaymentIntent id on both paths, so they never yield two facts.
     * Other payment_intent.* (except payment_failed below) and charge.* events, refunds included, yield no fact.
     *
     * Delayed methods (SEPA Direct Debit): checkout.session.completed with payment_status=unpaid
     * is only PENDING; checkout.session.async_payment_succeeded captures.
     *
     * Failures (Finance fails only a pending payment, once, and publishes PaymentFailed):
     * checkout.session.async_payment_failed is FAILURE `failure:<session id>`, checkout.session.expired
     * is EXPIRED `expired:<session id>`, and payment_intent.payment_failed is FAILURE
     * `failure:<PaymentIntent id>` only for a delayed method. A declined card leaves the Checkout
     * Session open for another try, so it is no failure; the session's expiry is.
     */
    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        $d = $notification->data;

        if ($notification->eventType === self::INTENT_SUCCEEDED) {
            return $this->intentCapture($d);
        }

        if ($notification->eventType === self::INTENT_FAILED) {
            return $this->intentFailure($d);
        }

        if (!in_array($notification->eventType, self::SESSION_EVENTS, true) || !is_string($d['session'] ?? null)) {
            return ProviderFacts::none();
        }

        if ($notification->eventType === self::ASYNC_FAILED || $notification->eventType === self::EXPIRED) {
            $kind = $notification->eventType === self::EXPIRED ? FactKind::EXPIRED : FactKind::FAILURE;

            return new ProviderFacts(new ProviderFact($kind, $kind->value . ':' . $d['session'], $d['session'],
                is_string($d['payment_ref'] ?? null) ? $d['payment_ref'] : null, null,
                gmdate('Y-m-d\TH:i:s.000\Z', (int) ($d['created'] ?? 0)), self::methodOf($d), array_filter([
                    'checkout_session' => $d['session'],
                    'payment_intent' => $d['payment_intent'] ?? null,
                    'payment_status' => $d['payment_status'] ?? null,
                ], static fn ($v) => $v !== null)));
        }

        $paid = $notification->eventType === 'checkout.session.async_payment_succeeded'
            || in_array($d['payment_status'] ?? '', ['paid', 'no_payment_required'], true);
        $intent = $d['payment_intent'] ?? null;
        $ref = is_string($d['payment_ref'] ?? null) ? $d['payment_ref'] : null;
        $method = self::methodOf($d);
        $at = gmdate('Y-m-d\TH:i:s.000\Z', (int) ($d['created'] ?? 0));
        $evidence = array_filter([
            'checkout_session' => $d['session'],
            'payment_intent' => $intent,
            'payment_status' => $d['payment_status'] ?? null,
        ], static fn ($v) => $v !== null);

        if (!$paid) {
            // Delayed method: the session completed but money has not moved yet.
            return $notification->eventType === 'checkout.session.completed'
                ? new ProviderFacts(new ProviderFact(FactKind::PENDING, $d['session'], $d['session'], $ref, null, $at, $method, $evidence))
                : ProviderFacts::none();
        }

        // Nothing to capture without a PaymentIntent (e.g. a fully discounted session).
        if (!is_string($intent) || $intent === '') {
            return ProviderFacts::none();
        }

        return new ProviderFacts(new ProviderFact(FactKind::CAPTURE, $intent, $d['session'], $ref, self::captured($d), $at, $method, $evidence));
    }

    /** Only a PaymentIntent carrying our payment id is ours: other integrations may share the account. */
    private function intentCapture(array $d): ProviderFacts
    {
        $intent = $d['payment_intent'] ?? null;
        $ref = $d['payment_ref'] ?? null;

        if (!is_string($intent) || $intent === '' || !is_string($ref) || $ref === '') {
            return ProviderFacts::none();
        }

        $at = gmdate('Y-m-d\TH:i:s.000\Z', (int) ($d['created'] ?? 0));

        return new ProviderFacts(new ProviderFact(FactKind::CAPTURE, $intent, $intent, $ref, self::captured($d), $at, self::methodOf($d), ['payment_intent' => $intent]));
    }

    /** A failed PaymentIntent of ours whose method fails only for good; anything else (a card decline) is no fact. */
    private function intentFailure(array $d): ProviderFacts
    {
        $intent = $d['payment_intent'] ?? null;
        $ref = $d['payment_ref'] ?? null;
        $method = self::methodOf($d);

        if (!is_string($intent) || $intent === '' || !is_string($ref) || $ref === '' || !in_array($method, self::DELAYED_METHODS, true)) {
            return ProviderFacts::none();
        }

        return new ProviderFacts(new ProviderFact(FactKind::FAILURE, 'failure:' . $intent, $intent, $ref, null,
            gmdate('Y-m-d\TH:i:s.000\Z', (int) ($d['created'] ?? 0)), $method, ['payment_intent' => $intent], (string) ($d['reason'] ?? '')));
    }

    /** Stripe's machine code of a failed payment (decline_code, else code) when it is a valid reason. */
    private static function reasonOf(mixed $error): ?string
    {
        if (!is_array($error)) {
            return null;
        }

        foreach (['decline_code', 'code'] as $key) {
            $code = $error[$key] ?? null;

            if (is_string($code) && preg_match(ProviderFact::REASON, $code)) {
                return $code;
            }
        }

        return null;
    }

    /** The method code Stripe reports when it is exactly one we offer; '' lets Finance keep the payment's own. */
    private static function methodOf(array $d): string
    {
        $method = $d['method'] ?? '';

        return is_string($method) && isset(self::METHODS[$method]) ? $method : '';
    }

    /** @return string|null the single payment method type of a Stripe object, if it names exactly one */
    private static function singleMethod(array $object): ?string
    {
        $types = $object['allowed_payment_method_types'] ?? $object['payment_method_types'] ?? null;

        return is_array($types) && count($types) === 1 && is_string($types[0] ?? null) ? $types[0] : null;
    }

    private static function captured(array $d): Money
    {
        $money = is_int($d['amount'] ?? null) && is_string($d['currency'] ?? null) ? StripeAmount::fromStripe($d['amount'], $d['currency']) : null;

        return $money ?? throw new FinanceException('The Stripe capture amount is not representable.');
    }

    /** @return array<string, scalar|null> */
    private static function minimalData(string $type, array $object, int $created): array
    {
        if (($type === self::INTENT_SUCCEEDED || $type === self::INTENT_FAILED) && is_string($object['id'] ?? null)) {
            $ref = $object['metadata']['afina_payment_id'] ?? null;
            $failed = $type === self::INTENT_FAILED;

            // Of last_payment_error only the code: its message and payment method carry the payer's details.
            return array_filter([
                'payment_intent' => $object['id'],
                'payment_ref' => is_string($ref) ? $ref : null,
                'amount' => !$failed && is_int($object['amount_received'] ?? null) ? $object['amount_received'] : null,
                'currency' => !$failed && is_string($object['currency'] ?? null) ? $object['currency'] : null,
                'method' => self::singleMethod($object),
                'reason' => $failed ? self::reasonOf($object['last_payment_error'] ?? null) : null,
                'created' => $created,
            ], static fn ($v) => $v !== null);
        }

        if (!in_array($type, self::SESSION_EVENTS, true) || !is_string($object['id'] ?? null)) {
            return [];
        }

        $ref = $object['metadata']['afina_payment_id'] ?? $object['client_reference_id'] ?? null;

        return array_filter([
            'session' => $object['id'],
            'payment_intent' => is_string($object['payment_intent'] ?? null) ? $object['payment_intent'] : null,
            'payment_ref' => is_string($ref) ? $ref : null,
            'payment_status' => is_string($object['payment_status'] ?? null) ? $object['payment_status'] : null,
            'amount' => is_int($object['amount_total'] ?? null) ? $object['amount_total'] : null,
            'currency' => is_string($object['currency'] ?? null) ? $object['currency'] : null,
            'method' => self::singleMethod($object),
            'created' => $created,
        ], static fn ($v) => $v !== null);
    }

    private function client(string $secret): StripeClient
    {
        if ($this->http !== null) {
            ApiRequestor::setHttpClient($this->http);
        }

        $config = [
            'api_key' => $secret,
            'stripe_version' => StripeApi::API_VERSION,
            // Retries belong to the kernel operation, which reuses the same idempotency key.
            'max_network_retries' => 0,
        ];
        $base = self::testApiBase($secret);

        if ($base !== null) {
            $config['api_base'] = $base;
        }

        return new StripeClient($config);
    }

    /**
     * `AFINA_STRIPE_API_BASE` (e.g. a stripe-mock URL) applies to test keys only, so a live
     * key is never sent anywhere but Stripe.
     */
    private static function testApiBase(string $secret): ?string
    {
        $base = getenv('AFINA_STRIPE_API_BASE');

        if (!is_string($base) || $base === '' || !str_starts_with($secret, 'sk_test_')) {
            return null;
        }

        return filter_var($base, FILTER_VALIDATE_URL) !== false ? rtrim($base, '/') : null;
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

        $currencies = self::METHODS[self::methodCode($request)] ?? null;

        if ($currencies === null) {
            return 'method_not_supported';
        }

        if ($currencies !== [] && !in_array($request->money->currency, $currencies, true)) {
            return 'currency_not_supported';
        }

        return StripeAmount::toStripe($request->money) === null ? 'amount_not_representable' : null;
    }

    /** An unspecified method opens a card Checkout, as before method codes existed. */
    private static function methodCode(PaymentRequest $request): string
    {
        return $request->methodCode === '' ? 'card' : $request->methodCode;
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
            // API 2026-09-30 and later: `payment_method_types` was removed from Checkout Session create.
            'allowed_payment_method_types' => [self::methodCode($request)],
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
