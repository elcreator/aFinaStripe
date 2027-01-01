<?php

namespace Elcreator\aFinaStripe;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\ChangesPriceWhenPaid;
use Elcreator\aFina\Finance\Contracts\ExpiresCheckout;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Contracts\RecurringProvider;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Contracts\ReportsRefunds;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\CheckoutExpiryRequest;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Data\RefundScanRequest;
use Elcreator\aFina\Finance\Data\SubscriptionCheckout;
use Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest;
use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Webhooks\NamesWebhookEvents;
use Illuminate\Container\Container;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnknownApiErrorException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Stripe\WebhookSignature;

/**
 * Stripe provider. create() opens a hosted Checkout Session for one method code, card or
 * sepa_debit (full redirect, card and bank data never touch this server); query() and
 * recovery() read it back. refund() returns captured money through the Refunds API and
 * findRefund() looks a refund up again; refundsOf() lists a payment's refunds. Subscriptions are Stripe Billing (StripeBilling for the
 * calls, StripeBillingEvents for their webhooks). Webhook handling is verified and normalized here.
 * paymentStatus() reads what became of a pending one-time payment and cancelPayment() ends an open one.
 * Money is recorded only from verified webhooks and authenticated lookups.
 */
final class StripeProvider implements PaymentProviderInterface, WebhookPaymentProvider, RecoversCreate, Refundable, RecurringProvider,
    ExpiresCheckout, ChangesPriceWhenPaid, ReportsRefunds, ReportsPaymentStatus, CancelsPayment, NamesWebhookEvents
{
    public const ID = 'stripe';

    /** Secret connection fields; the kernel encrypts them and never shows them back. */
    public const SECRET_FIELDS = ['secret_key', 'webhook_secret'];

    /** Most pages of sessions recovery scans before giving up as inconclusive. */
    private const RECOVERY_PAGES = 5;

    /** The kernel's default operation lease (aFina `operations.lease_seconds`). */
    public const DEFAULT_LEASE_SECONDS = 300;

    /** Seconds allowed for clock skew between this server and Stripe; also covers stored times reading back a second early. */
    private const CLOCK_MARGIN = 60;

    /** The SDK's HTTP timeout: a request may reach Stripe this long after it was started. */
    private const HTTP_TIMEOUT = 80;

    /** Lookback when the operation's record time is unknown; such a scan can never prove absence. */
    private const LEGACY_LOOKBACK = 86400;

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
        self::COMPLETED,
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    private const ASYNC_FAILED = 'checkout.session.async_payment_failed';

    private const EXPIRED = 'checkout.session.expired';

    private const COMPLETED = 'checkout.session.completed';

    /**
     * What checkoutState() found when the session gives no final fact; also the code of a cancel that is not sent for it.
     * Only CHECKOUT_OPEN may be expired.
     */
    private const CHECKOUT_OPEN = 'checkout_open';

    private const CHECKOUT_SETTLED = 'checkout_settled';

    private const CHECKOUT_PROCESSING = 'payment_processing';

    private const CHECKOUT_DELAYED_PAID = 'delayed_payment_awaits_webhook';

    private const CHECKOUT_MISMATCH = 'checkout_mismatch';

    private const CHECKOUT_UNCLEAR = 'checkout_unclear';

    private const INTENT_SUCCEEDED = 'payment_intent.succeeded';

    private const INTENT_FAILED = 'payment_intent.payment_failed';

    /** Events whose object is one Refund. */
    private const REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed'];

    private const CHARGE_REFUNDED = 'charge.refunded';

    /** Metadata keys refund() sets on a Refund: the aFina refund and payment uuids. */
    private const META_REFUND = 'afina_refund';

    private const META_PAYMENT = 'afina_payment';

    /** Refund metadata naming the order lines a refund returns (RefundRequest::$lines), as JSON; informative only. */
    private const META_LINES = 'afina_lines';

    /** Refund metadata counting those lines instead, when their JSON is longer than a Stripe metadata value. */
    private const META_LINES_COUNT = 'afina_lines_count';

    /** Most pages of a PaymentIntent's refunds read before the list counts as incomplete. */
    private const REFUND_LOOKUP_PAGES = 10;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** Dashboard refunds (no aFina metadata) of a payment of ours are recorded from their webhooks. */
    public const DASHBOARD_WEBHOOK = 'webhook';

    /** Dashboard refunds are held for the operator; a refund made later on the site adopts an unrecorded one of the same amount. */
    public const DASHBOARD_MANUAL = 'manual';

    /** Refund statuses that take money off the PaymentIntent, or may still do so. */
    private const REFUND_COUNTED = ['succeeded', 'pending', 'requires_action'];

    private const REFUND_STATUSES = ['succeeded', 'pending', 'requires_action', 'failed', 'canceled'];

    private string $dashboardRefunds;

    /**
     * @param ClientInterface|null $http test seam; null uses the SDK's cURL client
     * @param int $leaseSeconds the kernel runner's operation lease: how long after its record time an attempt may still be sent
     * @param string $dashboardRefunds `cms.settings.aFinaStripe.refunds.dashboard`: DASHBOARD_WEBHOOK or DASHBOARD_MANUAL;
     *        anything else is manual, so nothing is applied that the setting did not ask for
     * @param RefundQueries|null $refunds the kernel's refunds of a payment, asked again right before an adoption; null reads the default connection
     * @param ConnectionRepository|null $connections where health() reads the keys; null takes the kernel's from the container
     */
    public function __construct(private ?ClientInterface $http = null, private int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        string $dashboardRefunds = self::DASHBOARD_WEBHOOK, private ?RefundQueries $refunds = null,
        private ?ConnectionRepository $connections = null)
    {
        $this->dashboardRefunds = $dashboardRefunds === self::DASHBOARD_WEBHOOK ? self::DASHBOARD_WEBHOOK : self::DASHBOARD_MANUAL;
    }

    public function dashboardRefunds(): string
    {
        return $this->dashboardRefunds;
    }

    private ?StripeBilling $billing = null;

    /** Stripe idempotency key for a kernel operation key: same input, same output, on every retry. */
    public static function stripeIdempotencyKey(string $operationKey): string
    {
        return 'afina_' . hash('sha256', $operationKey);
    }

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(
            ...(self::formsSupported() ? ['accountField' => 'account_id'] : []),
            id: self::ID,
            name: 'Stripe',
            sdkVersion: '1.0',
            package: 'elcreator/afinastripe',
            version: aFinaStripeServiceProvider::VERSION,
            configSchema: self::fields([
                ['key' => 'secret_key', 'type' => 'secret', 'label' => 'aFinaStripe::global.field_secret_key', 'required' => true, 'help' => 'aFinaStripe::global.help_secret_key',
                    'pattern' => '[sr]k_(test|live)_\S+'],
                ['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'aFinaStripe::global.field_webhook_secret', 'required' => true, 'help' => 'aFinaStripe::global.help_webhook_secret',
                    'pattern' => 'whsec_\S+', 'after_create' => true],
                ['key' => 'account_id', 'type' => 'string', 'label' => 'aFinaStripe::global.field_account_id', 'required' => true, 'help' => 'aFinaStripe::global.help_account_id',
                    'pattern' => 'acct_[A-Za-z0-9_]+'],
                ['key' => 'environment', 'type' => 'enum', 'label' => 'aFinaStripe::global.field_environment', 'required' => true, 'options' => ['test', 'live']],
            ]),
            paymentMethods: array_keys(self::METHODS),
            methodCurrencies: self::METHODS,
            // query is a provider method for recovery; no separate capture. Status lookups and the cancel of a payment are
            // contracts (ReportsPaymentStatus, CancelsPayment), not capabilities.
            // Refunds, partial ones included, for every method (card and sepa_debit).
            // Subscriptions through Stripe Billing: Stripe charges, renews and retries, and applies scheduled price changes.
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND,
                ProviderManifest::CAPABILITY_RECURRING],
            limits: ['idempotent_mutations' => true, ProviderManifest::LIMIT_PARTIAL_REFUND => true],
            sandbox: true,
            webhookAuth: 'signature',
            apiVersions: [StripeApi::API_VERSION],
            documentation: ['https://docs.stripe.com/webhooks', 'https://docs.stripe.com/api/idempotent_requests', 'https://docs.stripe.com/payments/sepa-debit', 'https://docs.stripe.com/refunds',
                'https://docs.stripe.com/billing/subscriptions/webhooks', 'https://docs.stripe.com/billing/subscriptions/subscription-schedules'],
        );
    }

    /**
     * Forms of the values, for aFina 0.1.72 and later; an earlier one refuses attributes it does not know.
     *
     * @param list<array<string, mixed>> $schema
     * @return list<array<string, mixed>>
     */
    private static function fields(array $schema): array
    {
        return self::formsSupported() ? $schema : array_map(static fn (array $f) => array_diff_key($f, ['pattern' => 0, 'after_create' => 0]), $schema);
    }

    private static function formsSupported(): bool
    {
        return property_exists(ProviderManifest::class, 'accountField');
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    /**
     * "Check connection": changes nothing. The key must be of the connection's mode and have the access that
     * payments, their recovery and refunds need; the account it belongs to is compared by the kernel. A restricted key
     * may not be allowed to read the account, and a mock answers with its own: then `account_checked` is false.
     *
     * Without the signing secret the check fails, because a payment would be taken and never recorded. The kernel
     * stores a failed check as the connection's status and takes no payments then, so an answer that says nothing
     * about the connection (a timeout, a rate limit, Stripe being down) leaves a working connection working, but only
     * with the keys its last check accepted: the kernel stores new keys before it checks them.
     */
    public function health(ConnectionInterface $connection): ProviderHealth
    {
        $connections = $this->connections ?? Container::getInstance()->make(ConnectionRepository::class);
        $health = $this->checkKeys($connection, $connections);

        // The kernel records the outcome for whatever keys are stored by then, so a success must not be about older ones.
        if ($health->ok && $connection instanceof Connection
            && $connections->get($connection->id())->credentialsRevision() !== $connection->credentialsRevision()) {
            return $health->failed('keys_unchanged', 'The keys were changed during the check. Check the connection again.');
        }

        return $health;
    }

    private function checkKeys(ConnectionInterface $connection, ConnectionRepository $connections): ProviderHealth
    {
        $keys = $connections->credentials($connection->id());
        $secret = (string) ($keys['secret_key'] ?? '');

        if ($secret === '') {
            return new ProviderHealth(false, checks: ['secret_key' => false], message: 'The secret key is not entered.');
        }

        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m) || $m[1] !== $connection->environment()) {
            return new ProviderHealth(false, checks: ['secret_key' => false],
                message: "The secret key is not a {$connection->environment()} key, but this is a {$connection->environment()} connection.");
        }

        $checks = ['secret_key' => true];

        try {
            $client = $this->client($secret);
            $client->checkout->sessions->all(['limit' => 1]);

            $restricted = $secret[0] === 'r';

            foreach ($restricted ? self::denied(self::paymentAccess($client, $m[1])) : [] as $check => $access) {
                return self::lacksPermission($m[1], $checks, $check, $access);
            }

            $checks['checkout_sessions'] = true;
            // A key for payments only is fine, so this is told and fails nothing.
            $noSubscriptions = $restricted ? iterator_to_array(self::denied(self::subscriptionAccess($client))) : [];
            $checks += array_fill_keys(array_keys($noSubscriptions), false);
            $account = self::testApiBase($secret) === null ? $this->accountOf($client) : null;
        } catch (PermissionException) {
            return self::lacksPermission($m[1], $checks, 'checkout_sessions', 'read Checkout Sessions');
        } catch (\Throwable $e) {
            [$status, $code] = $this->classify($e, $secret);

            if ($status !== OutcomeStatus::UNKNOWN) {
                return new ProviderHealth(false, $m[1], checks: ['secret_key' => false], message: "Stripe refused the secret key ({$code}).");
            }

            $verified = $connection->status() === 'active' && self::keysVerified($connection, $connections->lastCheck($connection->id()));

            return new ProviderHealth($verified, $m[1], checks: $checks + ['reachable' => false],
                message: "Stripe did not answer the check ({$code}). " . ($verified ? 'Try again later.'
                    : 'These keys are not verified yet, so the connection takes no payments until a check succeeds. Try again later.'));
        }

        $checks['account_checked'] = $account !== null;

        if ((string) ($keys['webhook_secret'] ?? '') === '') {
            return new ProviderHealth(false, $m[1], $account, $checks + ['webhook_secret' => false],
                'The key works. Add the webhook in Stripe and enter its signing secret: payments are recorded from webhooks only.');
        }

        return new ProviderHealth(true, $m[1], $account, $checks + ['webhook_secret' => true], ($account === null
            ? 'The key works. This key cannot tell its account, so compare the account ID with the Stripe Dashboard.'
            : 'The key works and belongs to this account.')
            . ($noSubscriptions === [] ? '' : ' It is enough for payments, but not for subscriptions: it may not ' . implode(', ', $noSubscriptions) . '.'));
    }

    /**
     * Whether the last check accepted the keys stored now. Kernels before 0.1.81 do not record which keys a check was
     * about; then they count as not verified.
     *
     * @param array<string, mixed>|null $last
     */
    private static function keysVerified(ConnectionInterface $connection, ?array $last): bool
    {
        return $connection instanceof Connection && ($last['status'] ?? null) === 'active'
            && ($last['credentials_revision'] ?? null) === $connection->credentialsRevision();
    }

    /** @return array<string, array{string, \Closure}> what payments and refunds need: check => [access, request], see denied() */
    private static function paymentAccess(StripeClient $client, string $mode): array
    {
        return [
            'checkout_sessions' => ['write Checkout Sessions', static fn () => $client->checkout->sessions->expire("cs_{$mode}_afina_connection_check")],
            'refunds' => ['write Refunds', static fn () => $client->refunds->update('re_afina_connection_check')],
            'payment_intents' => ['read PaymentIntents', static fn () => $client->paymentIntents->retrieve('pi_afina_connection_check')],
        ];
    }

    /** @return array<string, array{string, \Closure}> what only subscriptions need besides, see docs/subscriptions.md */
    private static function subscriptionAccess(StripeClient $client): array
    {
        return [
            'subscriptions' => ['write Subscriptions', static fn () => $client->subscriptions->update('sub_afina_connection_check')],
            'subscription_schedules' => ['write Subscription Schedules', static fn () => $client->subscriptionSchedules->update('sub_sched_afina_connection_check')],
            'prices' => ['read Prices', static fn () => $client->prices->retrieve('price_afina_connection_check')],
            'invoices' => ['read Invoices', static fn () => $client->invoicePayments->retrieve('inpay_afina_connection_check')],
        ];
    }

    /**
     * The access a restricted key lacks. Each request names an object that cannot exist, so it changes nothing: Stripe
     * answers that there is no such object, or 403.
     *
     * @param array<string, array{string, \Closure}> $access
     * @return \Generator<string, string> check => access
     */
    private static function denied(array $access): \Generator
    {
        foreach ($access as $check => [$name, $request]) {
            try {
                $request();
            } catch (PermissionException) {
                yield $check => $name;
            } catch (InvalidRequestException) {
            }
        }
    }

    /** @param array<string, bool> $checks */
    private static function lacksPermission(string $mode, array $checks, string $check, string $access): ProviderHealth
    {
        return new ProviderHealth(false, $mode, checks: [$check => false] + $checks,
            message: "The key may not {$access}. Give the restricted key write access to Checkout Sessions and Refunds, and read access to PaymentIntents.");
    }

    /** The account a key belongs to, or null when a restricted key may not read it. */
    private function accountOf(StripeClient $client): ?string
    {
        try {
            $id = $client->accounts->retrieve()->id;
        } catch (PermissionException) {
            return null;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function checkout(SubscriptionCheckoutRequest $request): SubscriptionCheckout
    {
        return $this->billing()->checkout($request);
    }

    public function changePriceNow(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->billing()->changePriceNow($request);
    }

    public function changePriceWhenPaid(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->billing()->changePriceNow($request);
    }

    public function expireCheckout(CheckoutExpiryRequest $request): SubscriptionCheckout
    {
        return $this->billing()->expireCheckout($request);
    }

    public function schedulePriceChange(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->billing()->schedulePriceChange($request);
    }

    public function cancel(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->billing()->cancel($request);
    }

    public function resume(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->billing()->resume($request);
    }

    public function subscription(SubscriptionRequest $request): SubscriptionState
    {
        return $this->billing()->subscription($request);
    }

    private function billing(): StripeBilling
    {
        return $this->billing ??= new StripeBilling(fn (string $secret) => $this->client($secret), fn (\Throwable $e, string $secret) => $this->classify($e, $secret));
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
        return fn (OperationContext $op): Recovery => $this->recoverCreate($request->credentials, $request->paymentId, $op->idempotencyKey, $op->createdAt ?? null, $op->attempt, $op->lastDispatchedAt ?? null);
    }

    /**
     * Searches the sessions created from the operation's record time (less a clock margin) to the
     * end of the dispatch window of its latest attempt, so a session is found at any age, also after
     * Stripe pruned the idempotency key. ABSENT only when the whole window was read and is over;
     * without a record time (an old runner) it scans the last 24 hours and a miss stays inconclusive.
     *
     * @param int $attempt attempts made so far; used only without $lastDispatchedAt: after the first,
     *                     a later attempt may have been sent at any time since, so the scan runs up to now
     *                     and a miss stays inconclusive
     * @param \DateTimeImmutable|null $lastDispatchedAt when the latest attempt was handed to create(); null: count from $createdAt
     */
    public function recoverCreate(ScopedCredentials $credentials, string $paymentId, string $operationKey, ?\DateTimeImmutable $createdAt = null, int $attempt = 1, ?\DateTimeImmutable $lastDispatchedAt = null): Recovery
    {
        $secret = (string) $credentials->get('secret_key');

        try {
            $client = $this->client($secret);
            $now = Carbon::now()->getTimestamp();
            $created = $createdAt === null
                ? ['gte' => $now - self::LEGACY_LOOKBACK]
                : ['gte' => $createdAt->getTimestamp() - self::CLOCK_MARGIN];

            $sentAt = $createdAt === null ? null : ($lastDispatchedAt ?? $createdAt);

            if ($sentAt !== null && ($lastDispatchedAt !== null || $attempt <= 1)) {
                $created['lte'] = $this->windowEnd($sentAt);
            }

            $params = ['limit' => 100, 'created' => $created];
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
                    return ($lastDispatchedAt !== null || $attempt <= 1) && $this->windowOver($sentAt, $now)
                        ? Recovery::absent()
                        : Recovery::inconclusive($createdAt === null ? 'The operation time is unknown, so a miss proves nothing.' : 'The create may still be in flight.');
                }

                $params['starting_after'] = $last->id;
            }

            return Recovery::inconclusive('Too many sessions to scan.');
        } catch (\Throwable $e) {
            return Recovery::inconclusive(SecretMask::scrub($e->getMessage(), [$secret]));
        }
    }

    /**
     * Read-only status of a Checkout Session (cs_) or PaymentIntent (pi_). It is evidence
     * for recovery and reconciliation; the ledger moves only on the facts of webhooks and of paymentStatus().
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
     * POST /v1/refunds against the PaymentIntent of the capture (captureRef), under a Stripe idempotency key derived
     * from the kernel's, with the aFina refund and payment uuids as metadata so webhooks and findRefund() link back.
     * A Refund object carries no livemode, so test/live and the account are checked before anything is sent.
     *
     * Refunds also happen in the Stripe Dashboard, so the PaymentIntent's refunds and the PaymentIntent are read
     * first (settledRefund()): a refund already carrying this refund's uuid is the answer; in manual mode an
     * unrecorded Dashboard refund of exactly this amount is adopted; what Stripe still holds (received minus
     * succeeded and pending refunds) must cover the amount, else it is refused (`already_refunded`,
     * `refund_exceeds_remaining`) without a POST; in webhook mode an unrecorded Dashboard refund is refused
     * (`dashboard_refund_unrecorded`) without a POST.
     * A failure of these reads sends nothing, so it refuses. Stripe's `charge_already_refunded` is reconciled the
     * same way, never left as an error that invites another try.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        $secret = (string) $request->credentials->get('secret_key');
        $sent = false;

        try {
            $rejection = self::refundRejection($request, $secret);

            if ($rejection !== null) {
                return RefundResult::rejected($rejection);
            }

            $client = $this->client($secret);
            $settled = $this->settledRefund($client, $request);

            if ($settled !== null) {
                return $settled;
            }

            $params = [
                'payment_intent' => $request->captureRef,
                'amount' => StripeAmount::toStripe($request->money),
                'metadata' => [self::META_REFUND => $request->refundId, self::META_PAYMENT => $request->paymentId] + self::linesMetadata($request->lines),
            ];

            // Only Stripe's own code goes out: the manager's free text may hold personal data.
            if (strtolower(trim($request->reason)) === 'requested_by_customer') {
                $params['reason'] = 'requested_by_customer';
            }

            $sent = true;

            try {
                $refund = $client->refunds->create($params, ['idempotency_key' => self::stripeIdempotencyKey($request->idempotencyKey)]);
            } catch (InvalidRequestException $e) {
                if ($e->getStripeCode() !== 'charge_already_refunded') {
                    throw $e;
                }

                // Refunded meanwhile, e.g. in the Dashboard: Stripe took nothing, so look again.
                return $this->settledRefund($client, $request) ?? RefundResult::rejected('already_refunded');
            }

            return self::refundResult($refund->toArray());
        } catch (BillingRejection $e) {
            return RefundResult::rejected($e->reason);
        } catch (\Throwable $e) {
            [$status, $code] = $this->classify($e, $secret);

            return $status === OutcomeStatus::REJECTED || !$sent ? RefundResult::rejected($code) : RefundResult::unknown();
        }
    }

    /**
     * What Stripe already holds for this refund, or null when a new refund may be sent; BillingRejection when it may not.
     *
     * A refund with aFina metadata is known to the kernel (recorded, or reserved while in flight). One without it was
     * made outside aFina, and it is recorded when its id is in RefundRequest::$recordedRefundRefs; such an id is never
     * this refund's answer. An unmarked refund missing from that list is unrecorded:
     * - manual mode: its webhook is held, so the unrecorded refund of exactly this amount (the oldest of equal ones) is
     *   adopted, whatever Stripe still covers; another amount is not this refund;
     * - webhook mode: its webhook is on its way, so nothing is sent and the refund is refused
     *   (`dashboard_refund_unrecorded`); the webhook records it, and a site refund wanted on top of it is asked again
     *   once it shows.
     */
    private function settledRefund(StripeClient $client, RefundRequest $request): ?RefundResult
    {
        $amount = StripeAmount::toStripe($request->money);
        $currency = strtolower($request->money->currency);
        $counted = 0;
        $unrecorded = [];

        foreach ($this->allRefunds($client, $request->captureRef) as $refund) {
            $status = $refund['status'] ?? null;
            $mark = $refund['metadata'][self::META_REFUND] ?? null;

            if ($mark === $request->refundId) {
                // Adopted while the kernel recorded it under another refund: this refund returned no money of its own.
                return is_string($refund['id'] ?? null) && in_array($refund['id'], $request->recordedRefundRefs, true)
                    ? RefundResult::recordedElsewhere($refund['id']) : self::refundResult($refund);
            }

            if (!in_array($status, self::REFUND_STATUSES, true) || !is_int($refund['amount'] ?? null) || !is_string($refund['id'] ?? null)) {
                throw new BillingRejection('refund_status_unknown');
            }

            if (!in_array($status, self::REFUND_COUNTED, true)) {
                continue;
            }

            if (strtolower((string) ($refund['currency'] ?? '')) !== $currency) {
                throw new BillingRejection('currency_mismatch');
            }

            $counted += $refund['amount'];

            if ($mark === null && !in_array($refund['id'], $request->recordedRefundRefs, true)) {
                $unrecorded[] = $refund;
            }
        }

        $intent = $client->paymentIntents->retrieve($request->captureRef)->toArray();
        $received = $intent['amount_received'] ?? null;

        if (!is_int($received) || strtolower((string) ($intent['currency'] ?? '')) !== $currency) {
            throw new BillingRejection('capture_not_refundable');
        }

        $same = array_values(array_filter($unrecorded, static fn ($r) => $r['amount'] === $amount));

        if ($same !== [] && $this->dashboardRefunds === self::DASHBOARD_MANUAL) {
            // The list is newest first; equal refunds are interchangeable, and the next site refund takes the next one.
            return $this->adopt($client, $request, end($same));
        }

        $remaining = $received - $counted;

        if ($remaining < $amount) {
            throw new BillingRejection($remaining <= 0 ? 'already_refunded' : 'refund_exceeds_remaining');
        }

        if ($unrecorded !== [] && $this->dashboardRefunds === self::DASHBOARD_WEBHOOK) {
            throw new BillingRejection('dashboard_refund_unrecorded');
        }

        return null;
    }

    /**
     * Puts this refund's metadata on a refund made outside aFina, under its own step key, and answers with it. The
     * kernel is asked again first (stillUnrecorded()); when that cannot prove the refund is still nobody's, the answer
     * is UNKNOWN and nothing is written. The write may land even when its answer is lost: that is UNKNOWN too
     * (findRefund() then finds the metadata), and only Stripe's refusal refuses.
     */
    private function adopt(StripeClient $client, RefundRequest $request, array $refund): RefundResult
    {
        if (!$this->stillUnrecorded($request, $refund)) {
            return RefundResult::unknown();
        }

        try {
            $adopted = $client->refunds->update((string) $refund['id'],
                ['metadata' => [self::META_REFUND => $request->refundId, self::META_PAYMENT => $request->paymentId]],
                ['idempotency_key' => self::stripeIdempotencyKey($request->idempotencyKey . '|adopt|' . $refund['id'])]);
        } catch (\Throwable $e) {
            [$status, $code] = $this->classify($e, (string) $request->credentials->get('secret_key'));

            return $status === OutcomeStatus::REJECTED ? RefundResult::rejected($code) : RefundResult::unknown();
        }

        return self::refundResult($adopted->toArray());
    }

    /**
     * The kernel's refunds of the payment, read again right before an adoption: a webhook may have recorded the
     * Dashboard refund since the request was built. True only when this refund is listed, no other refund names
     * the Stripe refund, and no other refund of the same amount without a Stripe id (one that may be adopting it
     * right now) holds money. A failed read is false.
     */
    private function stillUnrecorded(RefundRequest $request, array $refund): bool
    {
        try {
            $records = ($this->refunds ?? new RefundQueries())->forPayment($request->paymentId);
        } catch (\Throwable) {
            return false;
        }

        $listed = false;

        foreach ($records as $record) {
            if ($record->uuid === $request->refundId) {
                $listed = true;
            } elseif ($record->providerRefundId === $refund['id']
                || ($record->providerRefundId === null && $record->status !== RefundStatus::FAILED
                    && $record->amountMinor === $request->money->amount_minor && $record->currency === $request->money->currency)) {
                return false;
            }
        }

        return $listed;
    }

    /** @return list<array> every refund of a PaymentIntent, newest first; BillingRejection when the list cannot be read in full */
    private function allRefunds(StripeClient $client, string $intent): array
    {
        $params = ['payment_intent' => $intent, 'limit' => 100];
        $all = [];

        for ($page = 0; $page < self::REFUND_LOOKUP_PAGES; $page++) {
            $list = $client->refunds->all($params)->toArray();
            $rows = $list['data'] ?? null;
            $last = is_array($rows) && $rows !== [] ? (end($rows)['id'] ?? null) : null;

            if (!is_array($rows) || !is_bool($list['has_more'] ?? null) || ($list['has_more'] && !is_string($last))) {
                break;
            }

            array_push($all, ...$rows);

            if ($list['has_more'] === false) {
                return $all;
            }

            $params['starting_after'] = $last;
        }

        throw new BillingRejection('refund_lookup_incomplete');
    }

    /**
     * Lists every refund of the capture's PaymentIntent and matches metadata afina_refund, so it
     * never depends on the idempotency key, which Stripe may prune after 24 hours. The list API is
     * read-after-write consistent (search is not, so it is not used) and is not filtered by time.
     * Null only when every page was read without a match and the refund's dispatch window, counted
     * from the operation's last dispatch (else its record time), is over: before that the POST may
     * still be running at Stripe. An error, a malformed page, the page cap or an unknown operation
     * time is UNKNOWN.
     */
    public function findRefund(RefundRequest $request): ?RefundResult
    {
        $secret = (string) $request->credentials->get('secret_key');

        try {
            // A key of the other mode or account would list nothing, which proves nothing.
            if (self::refundRejection($request, $secret) !== null) {
                return RefundResult::unknown();
            }

            $client = $this->client($secret);
            $params = ['payment_intent' => $request->captureRef, 'limit' => 100];

            for ($page = 0; $page < self::REFUND_LOOKUP_PAGES; $page++) {
                $list = $client->refunds->all($params);
                $last = null;

                if (!is_array($list->data ?? null)) {
                    return RefundResult::unknown();
                }

                foreach ($list->data as $refund) {
                    $refund = $refund->toArray();
                    $last = $refund['id'] ?? null;

                    if (($refund['metadata'][self::META_REFUND] ?? null) === $request->refundId) {
                        // Recorded under another refund (adopted in a race): this refund returned no money of its own.
                        return is_string($last) && in_array($last, $request->recordedRefundRefs, true)
                            ? RefundResult::recordedElsewhere($last) : self::refundResult($refund);
                    }
                }

                $hasMore = $list->has_more ?? null;

                if ($hasMore === false) {
                    $sentAt = $request->operationLastDispatchedAt ?? $request->operationCreatedAt ?? null;

                    return $this->windowOver($sentAt, Carbon::now()->getTimestamp()) ? null : RefundResult::unknown();
                }

                if ($hasMore !== true || !is_string($last)) {
                    return RefundResult::unknown();
                }

                $params['starting_after'] = $last;
            }

            return RefundResult::unknown();
        } catch (\Throwable) {
            return RefundResult::unknown();
        }
    }

    /**
     * Lists the refunds of the payment's captures, so a refund whose webhooks were lost is still recorded. Each is the
     * fact its webhook gives (refundFact()), timed by the Refund's own `created`: a Refund names no time of success.
     * No facts for a key of the other mode, another account, a PaymentIntent this account does not have or a list that
     * cannot be read in full; any other error throws, and aFina asks again later.
     */
    public function refundsOf(RefundScanRequest $request): ProviderFacts
    {
        $secret = (string) $request->credentials->get('secret_key');

        if (self::accessRejection($request->connection, $request->context, $secret) !== null) {
            return ProviderFacts::none();
        }

        $facts = [];

        foreach ($request->captureRefs as $intent) {
            if (!str_starts_with($intent, 'pi_')) {
                continue;
            }

            try {
                $refunds = $this->allRefunds($this->client($secret), $intent);
            } catch (BillingRejection) {
                return ProviderFacts::none();
            } catch (\Throwable $e) {
                [, $code] = $this->classify($e, $secret);

                if ($code === 'resource_missing') {
                    return ProviderFacts::none();
                }

                // Not chained: a previous exception's trace could carry the key.
                throw new \RuntimeException('Stripe did not list the refunds of a payment: ' . $code);
            }

            foreach ($refunds as $refund) {
                $minimal = is_array($refund) ? self::minimalRefund($refund) : null;
                $created = $refund['created'] ?? null;

                if ($minimal === null || ($minimal['payment_intent'] ?? null) !== $intent || !is_int($created) || $created <= 0) {
                    continue;
                }

                try {
                    $facts[] = $this->refundFact($minimal, self::at($created), $request->payment->id, true);
                } catch (FinanceException) {
                    // An amount aFina cannot represent; it must not hide the payment's other refunds.
                }
            }
        }

        return new ProviderFacts(...array_values(array_filter($facts)));
    }

    /**
     * What Stripe holds for a pending one-time payment, as the fact its webhook gives: a card CAPTURE, PENDING, EXPIRED
     * or FAILURE. No facts while the session is open (a declined card included), for anything that is not this
     * payment's own Checkout Session, for a 404, and for a paid SEPA Direct Debit: Stripe does not say there when the
     * debit succeeded, so its webhook records it. Any other error throws, and aFina asks again later.
     */
    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        $secret = '';

        try {
            $secret = (string) $request->credentials->get('secret_key');

            return $this->checkoutState($request, $secret)[1];
        } catch (\Throwable $e) {
            if ($e instanceof InvalidRequestException && $e->getHttpStatus() === 404) {
                return ProviderFacts::none();
            }

            // Not chained: a previous exception's trace could carry the key.
            throw new \RuntimeException('Stripe did not report the status of a payment: ' . $this->errorCode($e, $secret));
        }
    }

    /**
     * Expires the payment's open Checkout Session, so nobody can pay it any more. The session is read first, and whatever
     * is known to have changed nothing at Stripe is OperationNotSentException with a code, so the cancel can be tried
     * again: a refused or failed read, money on its way, a refusal of the expire. Only an expire that may have
     * landed is unknown(); aFina never sends that one again.
     */
    public function cancelPayment(PaymentStatusRequest $request, string $idempotencyKey): PaymentCancelResult
    {
        $secret = '';

        try {
            $secret = (string) $request->credentials->get('secret_key');
            [$state, $facts] = $this->checkoutState($request, $secret);
        } catch (\Throwable $e) {
            throw new OperationNotSentException($this->errorCode($e, $secret));
        }

        if ($state !== self::CHECKOUT_OPEN) {
            return self::closedCheckout($state, $facts);
        }

        try {
            $client = $this->client($secret);
            $session = $client->checkout->sessions->expire((string) $request->payment->remotePaymentId, [],
                ['idempotency_key' => self::stripeIdempotencyKey($idempotencyKey)])->toArray();
            $facts = ($session['status'] ?? null) === 'expired' ? $this->sessionState($client, $request, $session)[1]->facts : [];

            return $facts === [] ? PaymentCancelResult::unknown() : PaymentCancelResult::canceled(...$facts);
        } catch (PermissionException | AuthenticationException | RateLimitException $e) {
            // Stripe turned the request away before it did anything.
            throw new OperationNotSentException($this->errorCode($e, $secret));
        } catch (InvalidRequestException) {
            // Not open any more (the customer paid at that moment, or it expired): Stripe changed nothing, so look again.
        } catch (\Throwable) {
            return PaymentCancelResult::unknown();
        }

        try {
            [$state, $facts] = $this->checkoutState($request, $secret);
        } catch (\Throwable $e) {
            throw new OperationNotSentException($this->errorCode($e, $secret));
        }

        return self::closedCheckout($state, $facts);
    }

    /** The cancel answer of a session that this cancel did not expire; not sent when its state is not final. */
    private static function closedCheckout(string $state, ProviderFacts $facts): PaymentCancelResult
    {
        if ($state !== self::CHECKOUT_SETTLED) {
            throw new OperationNotSentException($state);
        }

        return $facts->facts[0]->kind === FactKind::EXPIRED ? PaymentCancelResult::canceled(...$facts->facts) : PaymentCancelResult::alreadyFinal(...$facts->facts);
    }

    /**
     * Reads the payment's Checkout Session. Nothing is requested when the key, account or remote id cannot be the
     * payment's.
     *
     * @return array{string, ProviderFacts} CHECKOUT_SETTLED with its one final fact, another CHECKOUT_* state, or the
     *         code of accessRejection()
     */
    private function checkoutState(PaymentStatusRequest $request, string $secret): array
    {
        $id = (string) $request->payment->remotePaymentId;
        $rejection = self::accessRejection($request->connection, $request->context, $secret)
            ?? ($request->payment->connectionId === $request->connection->id() ? null : 'account_mismatch')
            ?? (preg_match('/^cs_(test|live)_[A-Za-z0-9_]{1,180}$/D', $id) ? null : 'unsupported_remote_id');

        if ($rejection !== null) {
            return [$rejection, ProviderFacts::none()];
        }

        $client = $this->client($secret);

        return $this->sessionState($client, $request, $client->checkout->sessions->retrieve($id)->toArray());
    }

    /**
     * A session as its state and fact. The PaymentIntent and its charge are read only once the customer completed the
     * session, so an open or expired one needs no permission beyond Checkout Sessions.
     *
     * @return array{string, ProviderFacts}
     */
    private function sessionState(StripeClient $client, PaymentStatusRequest $request, array $session): array
    {
        $now = Carbon::now()->getTimestamp();
        $live = $request->context->environment === 'live';
        $d = self::minimalData(self::COMPLETED, $session, $now);

        if (($d['session'] ?? null) !== $request->payment->remotePaymentId || ($d['mode'] ?? null) !== 'payment'
            || ($d['payment_ref'] ?? null) !== $request->payment->id || ($session['livemode'] ?? null) !== $live) {
            return [self::CHECKOUT_MISMATCH, ProviderFacts::none()];
        }

        $status = $session['status'] ?? null;

        if ($status === 'expired') {
            $expires = $session['expires_at'] ?? null;

            // Stripe does not tell when a session was expired early: it keeps the planned time. Once that is past it is the latest
            // possible time, and nearer to the real one than the lookup; while it is still to come, the lookup is.
            return [self::CHECKOUT_SETTLED, self::sessionFacts(self::EXPIRED, ['created' => is_int($expires) && $expires > 0 && $expires < $now ? $expires : $now] + $d)];
        }

        if ($status !== 'complete' || !isset($d['payment_intent'])) {
            return [$status === 'open' ? self::CHECKOUT_OPEN : self::CHECKOUT_UNCLEAR, ProviderFacts::none()];
        }

        $intent = $client->paymentIntents->retrieve($d['payment_intent'], ['expand' => ['latest_charge']])->toArray();

        if (($intent['id'] ?? null) !== $d['payment_intent'] || ($intent['livemode'] ?? null) !== $live) {
            return [self::CHECKOUT_MISMATCH, ProviderFacts::none()];
        }

        $charge = is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : [];
        $methods = [$d['method'] ?? null, self::singleMethod($intent), $charge['payment_method_details']['type'] ?? null, $request->payment->methodCode];
        $delayed = array_intersect(self::DELAYED_METHODS, $methods) !== [];
        $paid = ($d['payment_status'] ?? null) === 'paid';
        $succeeded = ($intent['status'] ?? null) === 'succeeded';

        // A debit may also succeed between the two reads. Neither object says when it did, and that is an accounting date.
        if ($delayed && ($paid || $succeeded)) {
            return [self::CHECKOUT_DELAYED_PAID, ProviderFacts::none()];
        }

        if ($paid) {
            $at = $charge['created'] ?? null;

            if (!$succeeded || !in_array('card', $methods, true) || ($charge['status'] ?? null) !== 'succeeded' || !is_int($at) || $at <= 0) {
                return [self::CHECKOUT_UNCLEAR, ProviderFacts::none()];
            }

            try {
                return [self::CHECKOUT_SETTLED, self::sessionFacts(self::COMPLETED, ['created' => $at] + $d)];
            } catch (FinanceException) {
                return [self::CHECKOUT_UNCLEAR, ProviderFacts::none()]; // an amount aFina cannot represent
            }
        }

        if (($d['payment_status'] ?? null) === 'unpaid' && ($intent['status'] ?? null) === 'processing') {
            return [self::CHECKOUT_PROCESSING, self::sessionFacts(self::COMPLETED, $d)];
        }

        if ($delayed && ($d['payment_status'] ?? null) === 'unpaid' && ($intent['status'] ?? null) === 'requires_payment_method'
            && is_array($intent['last_payment_error'] ?? null)) {
            return [self::CHECKOUT_SETTLED, self::sessionFacts(self::ASYNC_FAILED, ['reason' => self::reasonOf($intent['last_payment_error'])] + $d)];
        }

        return [self::CHECKOUT_UNCLEAR, ProviderFacts::none()];
    }

    /** A safe code of an error: never Stripe's message, which may carry the key. */
    private function errorCode(\Throwable $e, string $secret): string
    {
        if ($e instanceof PermissionException || $e instanceof AuthenticationException) {
            return $e instanceof PermissionException ? 'permission_missing' : 'key_refused';
        }

        try {
            return $this->classify($e, $secret)[1];
        } catch (\Throwable) {
            return 'unexpected_error';
        }
    }

    /** Last second at which Stripe may record an attempt sent at $sentAt within the operation's lease. */
    private function windowEnd(\DateTimeImmutable $sentAt): int
    {
        return $sentAt->getTimestamp() + max($this->leaseSeconds, self::HTTP_TIMEOUT) + self::CLOCK_MARGIN;
    }

    /** Whether a lookup that found nothing proves Stripe never got the request: its window is known and over. */
    private function windowOver(?\DateTimeImmutable $sentAt, int $now): bool
    {
        return $sentAt !== null && $now > $this->windowEnd($sentAt);
    }

    /** @return string|null a rejection code when a refund cannot be sent (or looked up) with this key at all */
    /**
     * The order lines as refund metadata; nothing without lines, so a refund sent before they existed replays under
     * its idempotency key with the same parameters. The amount stays the refund's own.
     *
     * @param list<\Elcreator\aFina\Events\Payments\PaymentLine> $lines
     * @return array<string, string>
     */
    private static function linesMetadata(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $json = json_encode(array_map(static fn ($line) => $line->toArray(), $lines), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return mb_strlen($json) <= 500 ? [self::META_LINES => $json] : [self::META_LINES_COUNT => (string) count($lines)];
    }

    private static function refundRejection(RefundRequest $request, string $secret): ?string
    {
        $rejection = self::accessRejection($request->connection, $request->context, $secret);

        if ($rejection !== null) {
            return $rejection;
        }

        // Every capture fact of this provider is a PaymentIntent.
        if (!str_starts_with($request->captureRef, 'pi_')) {
            return 'capture_not_refundable';
        }

        return StripeAmount::toStripe($request->money) === null ? 'amount_not_representable' : null;
    }

    /** Why this key and connection cannot reach the payment's Stripe account and mode; null when they can. */
    private static function accessRejection(ConnectionInterface $connection, ExecutionContext $context, string $secret): ?string
    {
        if ($secret === '') {
            return 'missing_credentials';
        }

        $environment = $context->environment;

        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m) || $m[1] !== $environment || $connection->environment() !== $environment) {
            return 'environment_mismatch';
        }

        return $connection->accountKey() !== $context->accountKey || $connection->id() !== $context->connectionId ? 'account_mismatch' : null;
    }

    /** A Refund object as the kernel's answer: succeeded, pending/requires_action, failed/canceled. */
    private static function refundResult(array $refund): RefundResult
    {
        $id = $refund['id'] ?? null;

        if (!is_string($id) || $id === '' || strlen($id) > 191) {
            return RefundResult::unknown();
        }

        $status = $refund['status'] ?? null;
        $evidence = array_filter([
            'refund' => $id,
            'refund_status' => is_string($status) ? $status : null,
            'payment_intent' => is_string($refund['payment_intent'] ?? null) ? $refund['payment_intent'] : null,
            'charge' => is_string($refund['charge'] ?? null) ? $refund['charge'] : null,
        ], static fn ($v) => $v !== null);
        $created = is_int($refund['created'] ?? null) && $refund['created'] > 0 ? $refund['created'] : time();

        return match ($status) {
            'succeeded' => RefundResult::confirmed($id, self::at($created), $evidence),
            // SEPA Direct Debit refunds, and card refunds waiting for balance, finish later by webhook.
            'pending', 'requires_action' => RefundResult::pending($id, $evidence),
            'failed', 'canceled' => RefundResult::rejected(self::refundFailure($status, $refund['failure_reason'] ?? null), $evidence),
            default => RefundResult::unknown(),
        };
    }

    private static function refundFailure(string $status, mixed $failureReason): string
    {
        return self::code($failureReason) ?? ($status === 'canceled' ? 'refund_canceled' : 'refund_failed');
    }

    /** A Stripe machine code when it is a valid fact reason, else null. */
    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match(ProviderFact::REASON, $value) ? $value : null;
    }

    private static function at(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $timestamp);
    }

    /**
     * Authenticates the exact raw body with the connection's signing secret and a timestamp
     * tolerance, then keeps only the identifiers and amounts normalize() needs: no billing
     * details, email or names are retained in the receipt. A refund event without aFina metadata
     * (a Dashboard refund) also reads its PaymentIntent to link the payment (withIntentRef()).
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

        $data = self::minimalData($event['type'], $object, (int) ($event['created'] ?? 0));

        if (in_array($event['type'], self::REFUND_EVENTS, true)) {
            $data = $this->withIntentRef($data, $request, $event['livemode']);
        }

        if (StripeBillingEvents::isSubscriptionEvent($event['type'])) {
            $data = $this->withFreshSubscription($data, $request, $event['livemode']);
        }

        if ($event['type'] === StripeBillingEvents::INVOICE_PAID) {
            $data = $this->withInvoicePayments($data, $request, $event['livemode']);
        }

        try {
            return new VerifiedNotification(
                $event['id'],
                $event['type'],
                $event['livemode'] ? 'live' : 'test',
                is_string($event['account'] ?? null) ? $event['account'] : '',
                VerifiedNotification::hashBody($request->rawBody),
                $data,
            );
        } catch (FinanceException) {
            throw new WebhookVerificationException('Malformed Stripe event.');
        }
    }

    /**
     * A subscription event is a snapshot that may arrive late, so the subscription of ours is read again (with its
     * schedule, for a pending price change) and its state is taken from that read, timed by the response's `Date`:
     * a delayed event then reports what Stripe holds now and cannot undo a change answered in the same second.
     * A transport failure or a missing `Date` throws (503, Stripe delivers again); a 404, or an answer that is
     * another or no longer our subscription, is flagged so normalize() quarantines the event.
     */
    private function withFreshSubscription(array $data, WebhookRequest $request, bool $livemode): array
    {
        $sub = $data['subscription'] ?? null;

        if (!StripeBillingEvents::ours($sub)) {
            return $data;
        }

        $secret = $this->readSecret($request, $livemode, 'read a subscription');

        if ($secret === null) {
            return $data;
        }

        try {
            $object = $this->client($secret)->subscriptions->retrieve($sub['id'], ['expand' => ['schedule']]);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return ['fresh' => 'unreadable'] + $data;
            }

            throw new \RuntimeException('The subscription could not be read.');
        } catch (\Throwable) {
            throw new \RuntimeException('The subscription could not be read.');
        }

        $observed = StripeBilling::observedAt($object);

        if ($observed === null) {
            throw new \RuntimeException('Stripe answered the subscription read without its clock.');
        }

        $raw = $object->toArray();
        $fresh = StripeBillingEvents::minimalSubscription($raw);
        $schedule = is_array($raw['schedule'] ?? null) ? StripeBillingEvents::minimalSchedule($raw['schedule']) : null;

        if ($fresh === null || $fresh['id'] !== $sub['id'] || ($raw['livemode'] ?? null) !== $livemode || !StripeBillingEvents::ours($fresh)
            || ($fresh['schedule'] !== null && $schedule === null)) {
            return ['fresh' => 'unreadable'] + $data;
        }

        return ['subscription' => $fresh, 'schedule' => $schedule, 'observed_at' => $observed] + $data;
    }

    /**
     * Since API 2025-03-31 an invoice names its PaymentIntent only in `payments`, which events include only on
     * request and may cut short (`has_more`). For a paid invoice of ours without the full list its paid payments
     * are listed, page by page up to REFUND_LOOKUP_PAGES. A transport failure throws (503); a malformed page or a
     * list longer than that is flagged so normalize() quarantines the event.
     */
    private function withInvoicePayments(array $data, WebhookRequest $request, bool $livemode): array
    {
        $invoice = $data['invoice'] ?? null;

        if (!StripeBillingEvents::ours($invoice) || ($invoice['payments'] !== null && ($invoice['payments_complete'] ?? false) === true)
            || $invoice['legacy_intent'] !== null || !is_int($invoice['amount_paid']) || $invoice['amount_paid'] <= 0) {
            return $data;
        }

        $secret = $this->readSecret($request, $livemode, 'read the payments of an invoice');

        if ($secret === null) {
            return $data;
        }

        $params = ['invoice' => $invoice['id'], 'status' => 'paid', 'limit' => 100];
        $payments = [];

        for ($page = 0; $page < self::REFUND_LOOKUP_PAGES; $page++) {
            try {
                $list = $this->client($secret)->invoicePayments->all($params)->toArray();
            } catch (\Throwable) {
                throw new \RuntimeException('The payments of an invoice could not be read.');
            }

            $rows = $list['data'] ?? null;
            $last = is_array($rows) && $rows !== [] ? (end($rows)['id'] ?? null) : null;

            if (!is_array($rows) || !is_bool($list['has_more'] ?? null) || ($list['has_more'] && !is_string($last))) {
                break;
            }

            array_push($payments, ...$rows);

            if ($list['has_more'] === false) {
                $data['invoice']['payments'] = StripeBillingEvents::minimalPayments($payments);
                $data['invoice']['payments_complete'] = true;

                return $data;
            }

            $params['starting_after'] = $last;
        }

        $data['invoice']['payments_unreadable'] = true;

        return $data;
    }

    /**
     * The secret key for a read while verifying an event of $livemode; null when the event is of the other mode
     * than the connection (the kernel quarantines it as a mismatch anyway). Throws when no key of the event's
     * mode is available, so the kernel answers 503.
     */
    private function readSecret(WebhookRequest $request, bool $livemode, string $purpose): ?string
    {
        $secret = (string) $request->credentials->get('secret_key');

        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m)) {
            throw new \RuntimeException("The secret key is not available to {$purpose}.");
        }

        if (($m[1] === 'live') !== $livemode) {
            if ($request->connection->environment() !== ($livemode ? 'live' : 'test')) {
                return null;
            }

            throw new \RuntimeException("The secret key is of the other mode than the connection, so it cannot {$purpose}.");
        }

        return $secret;
    }

    /**
     * A refund made in the Stripe Dashboard has no aFina metadata, but its PaymentIntent has the
     * payment uuid (afina_payment_id, set through Checkout), so it is read once to link the refund.
     * A missing PaymentIntent, or one without that metadata (another integration), stays unlinked
     * and yields no fact. Any other read failure, or a secret key of the connection's other mode,
     * throws, so the kernel answers 503 and Stripe retries until it can be linked.
     */
    private function withIntentRef(array $data, WebhookRequest $request, bool $livemode): array
    {
        $refund = $data['refunds'][0] ?? null;

        if (!is_array($refund) || isset($refund['payment_ref']) || !is_string($refund['payment_intent'] ?? null)) {
            return $data;
        }

        $secret = (string) $request->credentials->get('secret_key');

        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m)) {
            throw new \RuntimeException('The secret key is not available to link a Dashboard refund.');
        }

        if (($m[1] === 'live') !== $livemode) {
            // An event of the other mode is quarantined by the kernel as a mismatch anyway.
            if ($request->connection->environment() !== ($livemode ? 'live' : 'test')) {
                return $data;
            }

            throw new \RuntimeException('The secret key is of the other mode than the connection, so a Dashboard refund cannot be linked.');
        }

        try {
            $intent = $this->client($secret)->paymentIntents->retrieve($refund['payment_intent']);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return $data;
            }

            throw new \RuntimeException('The PaymentIntent of a refund could not be read.');
        } catch (\Throwable) {
            throw new \RuntimeException('The PaymentIntent of a refund could not be read.');
        }

        $ref = $intent->metadata['afina_payment_id'] ?? null;

        if (is_string($ref) && $ref !== '') {
            $data['refunds'][0]['payment_ref'] = $ref;

            return $data;
        }

        return $this->withInvoiceRef($data, $secret, $refund['payment_intent']);
    }

    /**
     * A subscription invoice's PaymentIntent carries no aFina metadata; its invoice does (through the subscription).
     * The invoice payments of the PaymentIntent are listed with their invoices, 100 per page up to
     * REFUND_LOOKUP_PAGES: exactly one invoice of ours links the refund by the PaymentIntent, which the kernel holds
     * as the invoice payment's remote id. A complete list without one leaves it foreign. A list that cannot be read
     * to the end (more pages, a malformed page) or names several invoices of ours is flagged for quarantine, a key
     * without access to invoices too; a transport failure throws (503).
     */
    private function withInvoiceRef(array $data, string $secret, string $intent): array
    {
        $params = ['payment' => ['type' => 'payment_intent', 'payment_intent' => $intent], 'expand' => ['data.invoice'], 'limit' => 100];
        $ours = [];
        $complete = false;

        for ($page = 0; $page < self::REFUND_LOOKUP_PAGES; $page++) {
            try {
                $list = $this->client($secret)->invoicePayments->all($params)->toArray();
            } catch (PermissionException) {
                // A restricted key without read access to invoices cannot tell; retrying would not change that.
                $data['refunds'][0]['link'] = 'forbidden';

                return $data;
            } catch (\Throwable) {
                throw new \RuntimeException('The invoice of a refunded PaymentIntent could not be read.');
            }

            $rows = $list['data'] ?? null;
            $last = is_array($rows) && $rows !== [] ? (end($rows)['id'] ?? null) : null;

            if (!is_array($rows) || !is_bool($list['has_more'] ?? null) || ($list['has_more'] && !is_string($last))) {
                break;
            }

            foreach ($rows as $payment) {
                $invoice = is_array($payment['invoice'] ?? null) ? StripeBillingEvents::minimalInvoice($payment['invoice']) : null;

                if (StripeBillingEvents::ours($invoice) && $invoice['subscription'] !== null) {
                    $ours[$invoice['id']] = true;
                }
            }

            if ($list['has_more'] === false) {
                $complete = true;
                break;
            }

            $params['starting_after'] = $last;
        }

        if ($complete && $ours === []) {
            return $data;
        }

        if (!$complete || count($ours) !== 1) {
            $data['refunds'][0]['link'] = 'unreadable';

            return $data;
        }

        $data['refunds'][0]['invoice'] = array_key_first($ours);

        return $data;
    }

    /**
     * Money facts come from Checkout Session events, linked by the session id the kernel stored
     * as the remote payment id, and from payment_intent.succeeded, linked by the afina_payment_id
     * the session copied onto its PaymentIntent, so a lost session event does not lose the capture.
     * The fact identity is the PaymentIntent id on both paths, so they never yield two facts.
     * Other payment_intent.* (except payment_failed below) and charge.* events (except charge.refunded) yield no fact.
     *
     * Refunds (refund.created, refund.updated, refund.failed; charge.refunded only when its payload
     * lists the refunds) are keyed by the refund id, so the refund() answer, a lookup and every event
     * of one refund give one refund: a succeeded refund is REFUND, a failed or canceled one
     * REFUND_FAILED, a pending one nothing yet. refundRef is metadata afina_refund (null for a
     * Dashboard refund) and captureRef the PaymentIntent, which is the capture's fact id.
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

        if (StripeBillingEvents::isSubscriptionEvent($notification->eventType) || StripeBillingEvents::isInvoiceEvent($notification->eventType)) {
            try {
                return StripeBillingEvents::normalize($notification->eventType, $d);
            } catch (FinanceException) {
                // Authentic but not mappable: it waits for an operator rather than being retried unchanged.
                throw new QuarantineException('invalid_event');
            }
        }

        // A subscription Checkout reports nothing of a payment: its subscription and invoice events do.
        if (($d['mode'] ?? 'payment') !== 'payment') {
            return ProviderFacts::none();
        }

        if ($notification->eventType === self::INTENT_SUCCEEDED) {
            return $this->intentCapture($d);
        }

        if ($notification->eventType === self::INTENT_FAILED) {
            return $this->intentFailure($d);
        }

        if (in_array($notification->eventType, self::REFUND_EVENTS, true) || $notification->eventType === self::CHARGE_REFUNDED) {
            return $this->refundFacts($d);
        }

        if (!in_array($notification->eventType, self::SESSION_EVENTS, true) || !is_string($d['session'] ?? null)) {
            return ProviderFacts::none();
        }

        return self::sessionFacts($notification->eventType, $d);
    }

    /** The fact of a Checkout Session event, or of the same state read by checkoutState(). */
    private static function sessionFacts(string $type, array $d): ProviderFacts
    {
        if ($type === self::ASYNC_FAILED || $type === self::EXPIRED) {
            $kind = $type === self::EXPIRED ? FactKind::EXPIRED : FactKind::FAILURE;

            return new ProviderFacts(new ProviderFact($kind, $kind->value . ':' . $d['session'], $d['session'],
                is_string($d['payment_ref'] ?? null) ? $d['payment_ref'] : null, null,
                gmdate('Y-m-d\TH:i:s.000\Z', (int) ($d['created'] ?? 0)), self::methodOf($d), array_filter([
                    'checkout_session' => $d['session'],
                    'payment_intent' => $d['payment_intent'] ?? null,
                    'payment_status' => $d['payment_status'] ?? null,
                ], static fn ($v) => $v !== null), (string) ($d['reason'] ?? '')));
        }

        $paid = $type === 'checkout.session.async_payment_succeeded'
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
            return $type === self::COMPLETED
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

    /** Only a refund linked to one of our payments is a fact: other integrations may share the account. */
    private function refundFacts(array $d): ProviderFacts
    {
        $facts = [];
        $at = self::at((int) ($d['created'] ?? 0));

        foreach (is_array($d['refunds'] ?? null) ? $d['refunds'] : [] as $r) {
            $facts[] = is_array($r) ? $this->refundFact($r, $at, $d['payment_ref'] ?? null) : null;
        }

        return new ProviderFacts(...array_values(array_filter($facts)));
    }

    /**
     * One refund (minimalRefund()) as its fact, the same from a webhook and from refundsOf(); null when it is none.
     *
     * @param string|null $paymentRef the payment when the refund's metadata names none
     * @param bool $listed from refundsOf(): a refund held in manual mode is left out instead of quarantined, as there is
     *        no receipt, and a pending refund of aFina is reported too, as the contract asks for every refund
     */
    private function refundFact(array $r, string $at, ?string $paymentRef, bool $listed = false): ?ProviderFact
    {
        $intent = $r['payment_intent'] ?? null;
        $ref = $r['payment_ref'] ?? $paymentRef;
        $status = $r['status'] ?? '';
        // A refund of a subscription invoice links by its PaymentIntent, the invoice payment's remote id.
        $invoice = is_string($r['invoice'] ?? null) ? $r['invoice'] : null;

        if (($r['link'] ?? null) === 'unreadable') {
            throw new QuarantineException('invalid_event');
        }

        if (($r['link'] ?? null) === 'forbidden') {
            throw new QuarantineException('invoice_read_forbidden');
        }

        if (!is_string($r['refund'] ?? null) || !is_string($intent) || $intent === '' || (!is_string($ref) && $invoice === null)) {
            return null;
        }

        $refundRef = $r['refund_ref'] ?? null;

        // Made outside aFina. In manual mode the site refund that adopts it is the only way it is recorded, so a
        // succeeded one is held, on a replay too; a pending one gives no fact, and a failure records no money.
        // The mode is this process's setting when the receipt is processed, not when it arrived.
        if ($refundRef === null && $status === 'succeeded' && $this->dashboardRefunds === self::DASHBOARD_MANUAL) {
            return $listed ? null : throw new QuarantineException('dashboard_refund_held');
        }

        $evidence = array_filter([
            'refund' => $r['refund'],
            'refund_status' => $status,
            'payment_intent' => $intent,
            'charge' => $r['charge'] ?? null,
            'invoice' => $invoice,
        ], static fn ($v) => $v !== null && $v !== '');

        $money = static fn () => (is_int($r['amount'] ?? null) && is_string($r['currency'] ?? null) ? StripeAmount::fromStripe($r['amount'], $r['currency']) : null)
            ?? throw new FinanceException('The Stripe refund amount is not representable.');

        if ($status === 'succeeded') {
            return new ProviderFact(FactKind::REFUND, $r['refund'], $intent, is_string($ref) ? $ref : null,
                $money(), $at, '', $evidence, (string) ($r['refund_reason'] ?? ''), $refundRef, $intent);
        }

        if ($status === 'failed' || $status === 'canceled') {
            return new ProviderFact(FactKind::REFUND_FAILED, $r['refund'], $intent, is_string($ref) ? $ref : null, null, $at, '', $evidence,
                self::refundFailure($status, $r['reason'] ?? null), $refundRef, $intent);
        }

        // A Dashboard refund still on its way (SEPA takes days): aFina reserves its amount until its outcome arrives.
        $reported = $refundRef === null ? $this->dashboardRefunds === self::DASHBOARD_WEBHOOK : $listed;

        return $reported && ($status === 'pending' || $status === 'requires_action')
            ? new ProviderFact(FactKind::REFUND_PENDING, $r['refund'], $intent, is_string($ref) ? $ref : null,
                $money(), $at, '', $evidence, '', $refundRef, $intent)
            : null;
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

    /** aFina lists them next to the webhook address of the connection. */
    public function webhookEvents(ConnectionInterface $connection): array
    {
        return [...self::SESSION_EVENTS, self::INTENT_SUCCEEDED, self::INTENT_FAILED, ...self::REFUND_EVENTS, self::CHARGE_REFUNDED,
            ...StripeBillingEvents::SUBSCRIPTION_EVENTS, StripeBillingEvents::INVOICE_PAID, ...array_keys(StripeBillingEvents::INVOICE_FAILURES)];
    }

    /** @return array<string, scalar|null> */
    private static function minimalData(string $type, array $object, int $created): array
    {
        if (StripeBillingEvents::isSubscriptionEvent($type)) {
            return ['subscription' => StripeBillingEvents::minimalSubscription($object), 'created' => $created];
        }

        if (StripeBillingEvents::isInvoiceEvent($type)) {
            return ['invoice' => StripeBillingEvents::minimalInvoice($object), 'created' => $created];
        }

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

        if (in_array($type, self::REFUND_EVENTS, true)) {
            $refund = self::minimalRefund($object);

            return $refund === null ? [] : ['refunds' => [$refund], 'created' => $created];
        }

        if ($type === self::CHARGE_REFUNDED) {
            // Stripe includes the charge's refunds list only on request; refund.* events carry each refund otherwise.
            $list = $object['refunds']['data'] ?? null;
            $refunds = is_array($list) ? array_values(array_filter(array_map(
                static fn ($r) => is_array($r) ? self::minimalRefund($r) : null,
                $list,
            ))) : [];
            // PaymentIntent metadata is copied onto its Charge when the charge is created.
            $ref = $object['metadata']['afina_payment_id'] ?? null;

            return ['refunds' => $refunds, 'payment_ref' => is_string($ref) && $ref !== '' ? $ref : null, 'created' => $created];
        }

        if (!in_array($type, self::SESSION_EVENTS, true) || !is_string($object['id'] ?? null)) {
            return [];
        }

        $ref = $object['metadata']['afina_payment_id'] ?? $object['client_reference_id'] ?? null;

        return array_filter([
            'session' => $object['id'],
            'mode' => is_string($object['mode'] ?? null) ? $object['mode'] : null,
            'payment_intent' => is_string($object['payment_intent'] ?? null) ? $object['payment_intent'] : null,
            'payment_ref' => is_string($ref) ? $ref : null,
            'payment_status' => is_string($object['payment_status'] ?? null) ? $object['payment_status'] : null,
            'amount' => is_int($object['amount_total'] ?? null) ? $object['amount_total'] : null,
            'currency' => is_string($object['currency'] ?? null) ? $object['currency'] : null,
            'method' => self::singleMethod($object),
            'created' => $created,
        ], static fn ($v) => $v !== null);
    }

    /**
     * The fields of a Refund normalize() needs. Not destination_details, next_action or
     * instructions_email: they can carry the payer's references and email.
     *
     * @return array<string, scalar>|null
     */
    private static function minimalRefund(array $r): ?array
    {
        $id = $r['id'] ?? null;

        if (!is_string($id) || $id === '' || strlen($id) > 191 || ($r['object'] ?? 'refund') !== 'refund') {
            return null;
        }

        $refundRef = $r['metadata'][self::META_REFUND] ?? null;
        $paymentRef = $r['metadata'][self::META_PAYMENT] ?? null;
        $string = static fn (string $key) => is_string($r[$key] ?? null) && $r[$key] !== '' ? $r[$key] : null;

        return array_filter([
            'refund' => $id,
            'status' => $string('status'),
            'payment_intent' => $string('payment_intent'),
            'charge' => $string('charge'),
            'amount' => is_int($r['amount'] ?? null) ? $r['amount'] : null,
            'currency' => $string('currency'),
            'refund_ref' => is_string($refundRef) && preg_match(self::UUID, $refundRef) ? $refundRef : null,
            'payment_ref' => is_string($paymentRef) && $paymentRef !== '' ? $paymentRef : null,
            'reason' => self::code($r['failure_reason'] ?? null),
            'refund_reason' => self::code($r['reason'] ?? null),
        ], static fn ($v) => $v !== null);
    }

    private function client(string $secret): StripeClient
    {
        return self::clientFor($secret, $this->http);
    }

    /** @internal a client with the pinned API version; $http is the test seam */
    public static function clientFor(string $secret, ?ClientInterface $http = null): StripeClient
    {
        if ($http !== null) {
            ApiRequestor::setHttpClient($http);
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

    private function failure(\Throwable $e, string $secret): PaymentResult
    {
        [$status, $code] = $this->classify($e, $secret);

        return new PaymentResult($status, errorCode: $code);
    }

    /**
     * Maps an error to an outcome and a safe code; ambiguity is UNKNOWN, and no message carrying
     * a secret leaves here.
     *
     * @return array{OutcomeStatus, string}
     */
    private function classify(\Throwable $e, string $secret): array
    {
        // A 409 (the same idempotency key still executing) and other unexpected statuses prove nothing either.
        if ($e instanceof ApiConnectionException || $e instanceof RateLimitException || $e instanceof IdempotencyException
            || $e instanceof UnknownApiErrorException) {
            return [OutcomeStatus::UNKNOWN, $e instanceof ApiConnectionException ? 'connection_error' : 'stripe_retryable'];
        }

        if ($e instanceof ApiErrorException) {
            if (($e->getHttpStatus() ?? 500) >= 500) {
                return [OutcomeStatus::UNKNOWN, 'stripe_server_error'];
            }

            $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $e->getStripeCode())) ?: 'stripe_rejected';

            return [OutcomeStatus::REJECTED, substr($code, 0, 64)];
        }

        // Not chained: a previous exception's trace could carry the key.
        throw new \RuntimeException(SecretMask::redact(SecretMask::scrub($e->getMessage(), [$secret])));
    }
}
