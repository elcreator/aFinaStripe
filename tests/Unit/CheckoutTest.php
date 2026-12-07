<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaStripe\StripeAmount;
use Elcreator\aFinaStripe\StripeProvider;

const STRIPE_PAYMENT_ID = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02';
const STRIPE_OP_KEY = 'afina.payment.create:conn:abc123';

afterEach(function () {
    Carbon::setTestNow();
});

function stripeRequest(array $over = []): PaymentRequest
{
    $connection = new class () implements ConnectionInterface {
        public function id(): string { return '0192a4f0-0000-7000-8000-000000000001'; }
        public function provider(): string { return 'stripe'; }
        public function type(): string { return 'payment'; }
        public function environment(): string { return 'test'; }
        public function accountKey(): string { return 'acct_fake'; }
        public function status(): string { return 'active'; }
        public function capabilities(): array { return ['create', 'webhooks']; }
    };
    $v = $over + [
        'money' => new Money(1999, 'EUR'),
        'key' => STRIPE_OP_KEY,
        'secret' => STRIPE_FAKE_SECRET_KEY,
        'env' => 'test',
        'method' => 'card',
        'metadata' => ['success_url' => 'https://shop.example/ok', 'cancel_url' => 'https://shop.example/cancel'],
    ];

    return new PaymentRequest(
        STRIPE_PAYMENT_ID, $connection,
        new ExecutionContext($v['env'], $connection->id(), 'acct_fake', STRIPE_PAYMENT_ID),
        'op-1', $v['key'], $v['money'], 'shop', 'order', 'ORD-1001', 'final', $v['method'],
        new ScopedCredentials(static fn () => $v['secret'] === null ? [] : ['secret_key' => $v['secret']]),
        $v['metadata'],
    );
}

it('creates a hosted Checkout Session and returns the redirect', function () {
    $http = (new FakeStripeHttp())->reply(stripeSession());
    $result = (new StripeProvider($http))->create(stripeRequest());

    $params = $http->requests[0]['params'];

    expect($result->status)->toBe(OutcomeStatus::PENDING)
        ->and($result->remotePaymentId)->toBe('cs_test_a1B2c3')
        ->and($result->redirectUrl)->toBe('https://checkout.stripe.com/c/pay/cs_test_a1B2c3')
        ->and($http->requests[0]['method'])->toBe('post')
        ->and($http->requests[0]['url'])->toEndWith('/v1/checkout/sessions')
        ->and($http->header(0, 'Stripe-Version'))->toBe(\Elcreator\aFinaStripe\StripeApi::API_VERSION)
        ->and($params['mode'])->toBe('payment')
        ->and($params['line_items'][0]['price_data']['unit_amount'])->toBe(1999)
        ->and($params['line_items'][0]['price_data']['currency'])->toBe('eur')
        ->and($params['success_url'])->toBe('https://shop.example/ok');
});

it('limits Checkout to the method code with the parameter the pinned API version accepts', function (string $method, array $types) {
    $http = (new FakeStripeHttp())->reply(stripeSession());
    $result = (new StripeProvider($http))->create(stripeRequest(['method' => $method]));

    expect($result->status)->toBe(OutcomeStatus::PENDING)
        ->and($http->requests[0]['params'])->not->toHaveKey('payment_method_types')
        ->and($http->requests[0]['params']['allowed_payment_method_types'])->toBe($types);
})->with([
    'card' => ['card', ['card']],
    'sepa debit' => ['sepa_debit', ['sepa_debit']],
    'unspecified is card' => ['', ['card']],
]);

it('offers card and SEPA Direct Debit, SEPA in euro only', function () {
    expect(StripeProvider::manifestDefinition()->paymentMethods)->toBe(['card', 'sepa_debit'])
        ->and(StripeProvider::METHODS['sepa_debit'])->toBe(['EUR'])
        ->and(StripeProvider::METHODS['card'])->toBe([]);
});

it('sends test keys to AFINA_STRIPE_API_BASE and never live keys', function (string $env, string $secret, string $host) {
    putenv('AFINA_STRIPE_API_BASE=http://stripe-mock:12111/');

    try {
        $http = (new FakeStripeHttp())->reply(stripeSession());
        (new StripeProvider($http))->create(stripeRequest(['env' => $env, 'secret' => $secret]));
    } finally {
        putenv('AFINA_STRIPE_API_BASE');
    }

    expect($http->requests[0]['url'])->toStartWith($host);
})->with([
    'test key' => ['test', 'sk_test_fake_123', 'http://stripe-mock:12111/v1/'],
    'live key' => ['live', 'sk_live_fake_123', 'https://api.stripe.com/v1/'],
]);

it('keeps metadata to opaque references only', function () {
    $http = (new FakeStripeHttp())->reply(stripeSession());
    (new StripeProvider($http))->create(stripeRequest(['metadata' => [
        'success_url' => 'https://shop.example/ok', 'cancel_url' => 'https://shop.example/c',
        'customer_email' => 'ana@example.com', 'name' => 'Ana Novak',
    ]]));

    $params = $http->requests[0]['params'];
    $dump = json_encode($params);

    expect(array_keys($params['metadata']))->toBe(['afina_payment_id', 'afina_operation'])
        ->and($params['metadata']['afina_payment_id'])->toBe(STRIPE_PAYMENT_ID)
        ->and($params['payment_intent_data']['metadata'])->toBe($params['metadata'])
        ->and($dump)->not->toContain('ana@example.com')->not->toContain('Ana Novak')->not->toContain(STRIPE_OP_KEY);
});

it('derives the Stripe idempotency key from the operation key, identical on retry', function () {
    $http = (new FakeStripeHttp())->reply(stripeSession())->reply(stripeSession())->reply(stripeSession());
    $provider = new StripeProvider($http);
    $provider->create(stripeRequest());
    $provider->create(stripeRequest());
    $provider->create(stripeRequest(['key' => 'afina.payment.create:conn:other']));

    expect($http->header(0, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey(STRIPE_OP_KEY))
        ->and($http->header(1, 'Idempotency-Key'))->toBe($http->header(0, 'Idempotency-Key'))
        ->and($http->header(0, 'Idempotency-Key'))->toMatch('/^afina_[0-9a-f]{64}$/')
        ->and($http->header(2, 'Idempotency-Key'))->not->toBe($http->header(0, 'Idempotency-Key'));
});

it('converts minor units per currency', function (string $currency, int $minor, ?int $expected) {
    expect(StripeAmount::toStripe(new Money($minor, $currency)))->toBe($expected);
})->with([
    'eur' => ['EUR', 1999, 1999],
    'jpy zero-decimal' => ['JPY', 1500, 1500],
    'isk is two-decimal at Stripe' => ['ISK', 25, 2500],
    'kwd three-decimal ok' => ['KWD', 1230, 1230],
    'kwd not representable' => ['KWD', 1231, null],
    'zero' => ['EUR', 0, null],
]);

it('sends a zero-decimal amount unscaled', function () {
    $http = (new FakeStripeHttp())->reply(stripeSession());
    (new StripeProvider($http))->create(stripeRequest(['money' => new Money(1500, 'JPY')]));

    expect($http->requests[0]['params']['line_items'][0]['price_data'])->toMatchArray(['currency' => 'jpy', 'unit_amount' => 1500]);
});

it('rejects without calling Stripe when the request cannot be sent', function (array $over, string $code) {
    $http = new FakeStripeHttp();
    $result = (new StripeProvider($http))->create(stripeRequest($over));

    expect($result->status)->toBe(OutcomeStatus::REJECTED)->and($result->errorCode)->toBe($code)->and($http->requests)->toBe([]);
})->with([
    'no secret' => [['secret' => null], 'missing_credentials'],
    'live context, test key' => [['env' => 'live'], 'environment_mismatch'],
    'no return urls' => [['metadata' => []], 'invalid_return_url'],
    'live needs https' => [['env' => 'live', 'secret' => 'sk_live_fake_0123456789', 'metadata' => ['success_url' => 'http://a.test/', 'cancel_url' => 'http://a.test/']], 'invalid_return_url'],
    'unrepresentable amount' => [['money' => new Money(1231, 'KWD')], 'amount_not_representable'],
    'sepa debit outside euro' => [['method' => 'sepa_debit', 'money' => new Money(1999, 'USD')], 'currency_not_supported'],
    'unknown method' => [['method' => 'paypal'], 'method_not_supported'],
]);

it('maps Stripe errors to outcomes: 4xx rejected, 5xx and timeouts unknown', function () {
    $http = (new FakeStripeHttp())
        ->reply(stripeError('invalid_request_error', 'Invalid integer: 1.5', 'parameter_invalid_integer'), 400)
        ->reply(stripeError('api_error', 'Something went wrong'), 500)
        ->timeout()
        ->reply(stripeError('rate_limit_error', 'Too many requests'), 429);
    $provider = new StripeProvider($http);

    $results = array_map(fn () => $provider->create(stripeRequest()), range(1, 4));

    expect($results[0]->status)->toBe(OutcomeStatus::REJECTED)->and($results[0]->errorCode)->toBe('parameter_invalid_integer')
        ->and($results[1]->status)->toBe(OutcomeStatus::UNKNOWN)
        ->and($results[2]->status)->toBe(OutcomeStatus::UNKNOWN)->and($results[2]->errorCode)->toBe('connection_error')
        ->and($results[3]->status)->toBe(OutcomeStatus::UNKNOWN);
});

it('never leaks the secret key through results or exceptions', function () {
    $leak = 'Invalid API Key provided: ' . STRIPE_FAKE_SECRET_KEY;
    $http = (new FakeStripeHttp())
        ->reply(stripeError('authentication_error', $leak), 401)
        ->timeout($leak);
    $provider = new StripeProvider($http);

    $rejected = $provider->create(stripeRequest());
    $unknown = $provider->create(stripeRequest());

    expect(json_encode([$rejected->toArray(), $unknown->toArray()]))->not->toContain(STRIPE_FAKE_SECRET_KEY);
});

it('scrubs the secret from a thrown non-Stripe failure', function () {
    $request = stripeRequest(['secret' => STRIPE_FAKE_SECRET_KEY]);
    $secret = STRIPE_FAKE_SECRET_KEY;
    $http = new class ($secret) extends FakeStripeHttp {
        public function __construct(private string $secret)
        {
        }

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            throw new \RuntimeException('local failure with ' . $this->secret);
        }
    };

    try {
        (new StripeProvider($http))->create($request);
        $caught = null;
    } catch (\Throwable $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(\RuntimeException::class)
        ->and($caught->getMessage())->not->toContain(STRIPE_FAKE_SECRET_KEY)->toContain(SecretMask::MASK)
        ->and($caught->getPrevious())->toBeNull();
});

it('queries a session and a PaymentIntent read-only', function () {
    $http = (new FakeStripeHttp())
        ->reply(stripeSession(['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_3Fake', 'url' => null]))
        ->reply(stripeSession(['status' => 'expired', 'url' => null]))
        ->reply(['id' => 'pi_3Fake', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'livemode' => false]);
    $provider = new StripeProvider($http);
    $credentials = new ScopedCredentials(static fn () => ['secret_key' => STRIPE_FAKE_SECRET_KEY]);

    $paid = $provider->query($credentials, 'cs_test_a1B2c3');
    $expired = $provider->query($credentials, 'cs_test_a1B2c3');
    $intent = $provider->query($credentials, 'pi_3Fake');

    expect($paid->status)->toBe(OutcomeStatus::CONFIRMED)->and($paid->evidence['payment_intent'])->toBe('pi_3Fake')
        ->and($expired->status)->toBe(OutcomeStatus::REJECTED)->and($expired->errorCode)->toBe('session_expired')
        ->and($intent->status)->toBe(OutcomeStatus::PENDING)
        ->and(array_unique(array_column($http->requests, 'method')))->toBe(['get'])
        ->and($provider->query($credentials, 'ch_x')->errorCode)->toBe('unsupported_remote_id');
});

function stripeOperation(PaymentRequest $request): OperationRequest
{
    return new OperationRequest(
        idempotencyKey: $request->idempotencyKey,
        class: OperationClass::FINANCIAL_WRITE,
        body: ['payment_id' => $request->paymentId, 'amount_minor' => 1999],
        scope: 'finance.payment.create',
        connectionId: $request->connection->id(),
        environment: 'test',
        accountKey: 'acct_fake',
        target: 'payment:' . $request->paymentId,
        recovery: RecoveryStrategy::QUERY,
    );
}

/** The effect PaymentInitiator wraps around create(). */
function stripeEffect(StripeProvider $provider, PaymentRequest $request): Closure
{
    return function (OperationContext $op) use ($provider, $request) {
        $result = $provider->create($request);

        return match ($result->status) {
            OutcomeStatus::REJECTED => throw new OperationRejectedException($result->errorCode ?? 'rejected'),
            OutcomeStatus::UNKNOWN => throw new \RuntimeException('Provider outcome unknown.'),
            default => $result->toArray(),
        };
    };
}

it('turns a timeout into UNKNOWN, then recovery adopts the existing session without a second create', function () {
    stripeBoot();
    $request = stripeRequest();
    $created = stripeSession(['metadata' => [
        'afina_payment_id' => STRIPE_PAYMENT_ID,
        'afina_operation' => substr(hash('sha256', STRIPE_OP_KEY), 0, 32),
    ]]);
    $http = (new FakeStripeHttp())
        ->timeout()
        ->reply(['object' => 'list', 'has_more' => false, 'data' => [
            stripeSession(['id' => 'cs_test_other', 'metadata' => ['afina_payment_id' => 'someone-else']]),
            $created,
        ]]);
    $provider = new StripeProvider($http);
    $runner = new DatabaseOperationRunner(60);

    $first = $runner->run(stripeOperation($request), stripeEffect($provider, $request), $provider->recovery($request));
    // run() recovers an unknown operation on the next call, from the remote's answer.
    $second = $runner->run(stripeOperation($request), stripeEffect($provider, $request), $provider->recovery($request));

    $posts = array_filter($http->requests, fn ($r) => $r['method'] === 'post');

    expect($first->state)->toBe(OperationState::UNKNOWN)
        ->and($second->state)->toBe(OperationState::SUCCEEDED)
        ->and($second->recovered)->toBeTrue()
        ->and($second->result['remote_payment_id'])->toBe('cs_test_a1B2c3')
        ->and($second->result['redirect_url'])->toContain('checkout.stripe.com')
        ->and($posts)->toHaveCount(1)
        ->and($http->requests[1]['method'])->toBe('get')
        ->and($http->requests[1]['url'])->toEndWith('/v1/checkout/sessions');
});

it('recovers as absent when no session matches, so the kernel may retry with the same Stripe key', function () {
    $request = stripeRequest();
    $http = (new FakeStripeHttp())->reply(['object' => 'list', 'has_more' => false, 'data' => [stripeSession()]]);
    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, stripeOperationTime(3600));

    expect($outcome->kind)->toBe(Recovery::ABSENT);
});

it('recovery follows pagination and stays inconclusive on errors without leaking the key', function () {
    $request = stripeRequest();
    $page = fn (bool $more) => ['object' => 'list', 'has_more' => $more, 'data' => [stripeSession(['id' => 'cs_test_p' . (int) $more])]];
    $http = (new FakeStripeHttp())->reply($page(true))->reply($page(false));
    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, stripeOperationTime(3600));

    expect($outcome->kind)->toBe(Recovery::ABSENT)
        ->and($http->requests[1]['params']['starting_after'])->toBe('cs_test_p1')
        ->and($http->requests[1]['params']['created'])->toBe($http->requests[0]['params']['created']);

    $failing = (new FakeStripeHttp())->timeout('timed out ' . STRIPE_FAKE_SECRET_KEY);
    $outcome = (new StripeProvider($failing))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, stripeOperationTime(3600));

    expect($outcome->kind)->toBe(Recovery::INCONCLUSIVE)->and($outcome->reason)->not->toContain(STRIPE_FAKE_SECRET_KEY);
});

it('a rejected create fails the operation and a retry replays it without calling Stripe again', function () {
    stripeBoot();
    $request = stripeRequest();
    $http = (new FakeStripeHttp())->reply(stripeError('invalid_request_error', 'bad', 'amount_too_small'), 400);
    $provider = new StripeProvider($http);
    $runner = new DatabaseOperationRunner(60);

    $first = $runner->run(stripeOperation($request), stripeEffect($provider, $request), $provider->recovery($request));
    $again = $runner->run(stripeOperation($request), stripeEffect($provider, $request), $provider->recovery($request));

    expect($first->state)->toBe(OperationState::FAILED)->and($again->state)->toBe(OperationState::FAILED)
        ->and($http->requests)->toHaveCount(1);
});

// Recovery window: counted from the operation's record time, not from now

/** OperationContext::$createdAt of an operation recorded $ago seconds before the frozen now. */
function stripeOperationTime(int $ago): DateTimeImmutable
{
    Carbon::setTestNow(Carbon::now());

    return Carbon::now()->subSeconds($ago)->toDateTimeImmutable();
}

function stripeSessionsPage(array $sessions, bool $more = false): array
{
    return ['object' => 'list', 'has_more' => $more, 'data' => $sessions];
}

function stripeOwnSession(): array
{
    return stripeSession(['id' => 'cs_test_Own1', 'metadata' => [
        'afina_payment_id' => STRIPE_PAYMENT_ID,
        'afina_operation' => substr(hash('sha256', STRIPE_OP_KEY), 0, 32),
    ]]);
}

it('finds the session of an operation recorded 30 hours ago, searching from the operation time', function () {
    $request = stripeRequest();
    $createdAt = stripeOperationTime(30 * 3600);
    $at = $createdAt->getTimestamp();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([stripeSession(), stripeOwnSession()]));

    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, $createdAt);

    expect($outcome->kind)->toBe(Recovery::FOUND)
        ->and($outcome->result['remote_payment_id'])->toBe('cs_test_Own1')
        ->and($http->requests)->toHaveCount(1)
        // Lease 300 s plus 60 s of clock margin on both sides.
        ->and($http->requests[0]['params']['created'])->toBe(['gte' => $at - 60, 'lte' => $at + 360]);
});

it('ends the window after the configured lease, never before the HTTP timeout', function (int $lease, int $end) {
    $request = stripeRequest();
    $createdAt = stripeOperationTime(3600);
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]));

    $outcome = (new StripeProvider($http, $lease))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, $createdAt);

    expect($outcome->kind)->toBe(Recovery::ABSENT)
        ->and($http->requests[0]['params']['created']['lte'])->toBe($createdAt->getTimestamp() + $end);
})->with([
    'lease 900 s' => [900, 960],
    'lease 10 s' => [10, 140],
]);

it('is inconclusive, never absent, without the operation time, but still finds a matching session', function () {
    $request = stripeRequest();
    stripeOperationTime(0);
    $now = Carbon::now()->getTimestamp();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([stripeSession()]))->reply(stripeSessionsPage([stripeOwnSession()]));
    $provider = new StripeProvider($http);

    $miss = $provider->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY);
    $hit = $provider->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY);

    expect($miss->kind)->toBe(Recovery::INCONCLUSIVE)
        ->and($hit->kind)->toBe(Recovery::FOUND)
        ->and($http->requests[0]['params']['created'])->toBe(['gte' => $now - 86400]);
});

it('is inconclusive while the create may still reach Stripe, absent once its window is over', function (int $ago, string $kind) {
    $request = stripeRequest();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]));

    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, stripeOperationTime($ago));

    expect($outcome->kind)->toBe($kind);
})->with([
    '30 s ago' => [30, Recovery::INCONCLUSIVE],
    'at the window end' => [360, Recovery::INCONCLUSIVE],
    'just after it' => [361, Recovery::ABSENT],
    '30 h ago' => [30 * 3600, Recovery::ABSENT],
]);

it('stays inconclusive when the window holds more sessions than the page cap', function () {
    $request = stripeRequest();
    $http = new FakeStripeHttp();

    for ($i = 0; $i < 5; $i++) {
        $http->reply(stripeSessionsPage([stripeSession(['id' => 'cs_test_many' . $i])], true));
    }

    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, stripeOperationTime(3600));

    expect($outcome->kind)->toBe(Recovery::INCONCLUSIVE)
        ->and($http->requests)->toHaveCount(5);
});

it('takes the time and attempt from the operation context; after a second attempt it scans up to now', function () {
    $request = stripeRequest();
    $createdAt = stripeOperationTime(30 * 3600);
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]))->reply(stripeSessionsPage([]))->reply(stripeSessionsPage([stripeOwnSession()]));
    $recover = (new StripeProvider($http))->recovery($request);

    $first = $recover(new OperationContext('op-1', STRIPE_OP_KEY, 1, stripeOperation($request), $createdAt));
    $later = $recover(new OperationContext('op-1', STRIPE_OP_KEY, 2, stripeOperation($request), $createdAt));
    $found = $recover(new OperationContext('op-1', STRIPE_OP_KEY, 2, stripeOperation($request), $createdAt));

    // Without the last dispatch time the second attempt may have been sent a moment ago.
    expect($first->kind)->toBe(Recovery::ABSENT)
        ->and($http->requests[0]['params']['created'])->toBe(['gte' => $createdAt->getTimestamp() - 60, 'lte' => $createdAt->getTimestamp() + 360])
        ->and($later->kind)->toBe(Recovery::INCONCLUSIVE)
        ->and($http->requests[1]['params']['created'])->toBe(['gte' => $createdAt->getTimestamp() - 60])
        ->and($found->kind)->toBe(Recovery::FOUND);
});

it('recovers with an operation context of a runner older than the operation times', function () {
    $request = stripeRequest();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]));
    // Leaves createdAt and lastDispatchedAt unset, as on a context class that does not declare them.
    $op = (new ReflectionClass(OperationContext::class))->newInstanceWithoutConstructor();
    (function (OperationRequest $operation) {
        $this->operationId = 'op-1';
        $this->idempotencyKey = STRIPE_OP_KEY;
        $this->attempt = 1;
        $this->request = $operation;
    })->call($op, stripeOperation($request));

    $outcome = (new StripeProvider($http))->recovery($request)($op);

    expect($outcome->kind)->toBe(Recovery::INCONCLUSIVE)
        ->and($http->requests[0]['params']['created'])->toBe(['gte' => Carbon::now()->getTimestamp() - 86400]);
});

it('ends the window and the in-flight guard at the latest dispatch, keeping the record time as the start', function (int $attempt, int $sentAgo, string $kind) {
    $request = stripeRequest();
    $createdAt = stripeOperationTime(30 * 3600);
    $sentAt = Carbon::now()->subSeconds($sentAgo)->toDateTimeImmutable();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]));

    $outcome = (new StripeProvider($http))->recoverCreate($request->credentials, STRIPE_PAYMENT_ID, STRIPE_OP_KEY, $createdAt, $attempt, $sentAt);

    expect($outcome->kind)->toBe($kind)
        ->and($http->requests[0]['params']['created'])->toBe(['gte' => $createdAt->getTimestamp() - 60, 'lte' => $sentAt->getTimestamp() + 360]);
})->with([
    'second attempt sent an hour ago' => [2, 3600, Recovery::ABSENT],
    'second attempt sent 30 s ago' => [2, 30, Recovery::INCONCLUSIVE],
    'first attempt sent late, 30 s ago' => [1, 30, Recovery::INCONCLUSIVE],
]);

it('takes the last dispatch time from the operation context', function () {
    $request = stripeRequest();
    $createdAt = stripeOperationTime(30 * 3600);
    $sentAt = Carbon::now()->subHours(2)->toDateTimeImmutable();
    $http = (new FakeStripeHttp())->reply(stripeSessionsPage([]));

    $outcome = (new StripeProvider($http))->recovery($request)(new OperationContext('op-1', STRIPE_OP_KEY, 3, stripeOperation($request), $createdAt, $sentAt));

    expect($outcome->kind)->toBe(Recovery::ABSENT)
        ->and($http->requests[0]['params']['created']['lte'])->toBe($sentAt->getTimestamp() + 360);
});
