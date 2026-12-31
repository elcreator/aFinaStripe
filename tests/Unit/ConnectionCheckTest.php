<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\ProviderRegistry;

require_once __DIR__ . '/../Support/stripe_finance.php';

/**
 * "Check connection" through the real kernel: its outcome becomes the connection's status, and only an active
 * connection takes payments. The other suites store connections as active and never pass here.
 */
beforeEach(function () {
    $app = stripeFinanceBoot();
    $app->singleton(ConnectionTester::class);
    $app->singleton(ConnectionSources::class, static function ($app) {
        $sources = new ConnectionSources();
        $sources->add(new FinanceConnectionSource($app->make(ProviderRegistry::class), static fn () => $app->make(ConnectionTester::class)));

        return $sources;
    });

    $this->http = stripeFinanceHttp();
    $this->manager = $app->make(ConnectionManager::class);
    $this->sessions = ['object' => 'list', 'url' => '/v1/checkout/sessions', 'has_more' => false, 'data' => []];
    $this->account = fn (string $id) => ['id' => $id, 'object' => 'account'];
    $this->create = fn (string $key = STRIPE_FAKE_SECRET_KEY, array $more = []) => $this->manager->create('stripe', '', 'test', '',
        ['account_id' => 'acct_new_2', 'environment' => 'test'], ['secret_key' => $key] + $more);
    /** What a restricted key with the permission gets for an object that does not exist. */
    $this->noObject = stripeError('invalid_request_error', 'No such object', 'resource_missing');
    $this->allowed = function (int $times): void {
        for ($i = 0; $i < $times; $i++) {
            $this->http->reply($this->noObject, 404);
        }
    };
    $this->withSecret = ['webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET];
    /** An active connection made in the manager. */
    $this->working = function (): Connection {
        $this->http->reply($this->sessions)->reply(($this->account)('acct_new_2'));

        return ($this->create)(more: $this->withSecret)->connection;
    };
});

afterEach(fn () => \Carbon\Carbon::setTestNow());

it('activates a connection made as in the quick start: the key first, the signing secret after the webhook exists', function () {
    $this->http->reply($this->sessions)->reply(($this->account)('acct_new_2'));
    $created = ($this->create)();

    expect($created->connection->status())->toBe('pending_auth')
        ->and($created->missing)->toBe(['webhook_secret'])
        ->and($created->check->message)->toContain('The key works.');

    $this->http->reply($this->sessions)->reply(($this->account)('acct_new_2'));
    $saved = $this->manager->setCredentials($created->connection->id(), $this->withSecret);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->check->message)->toBe('The key works and belongs to this account.')
        ->and(array_unique(array_column($this->http->requests, 'method')))->toBe(['get'])
        ->and($this->http->pending())->toBe(0);
});

it('leaves a working connection active and taking payments when it is checked', function () {
    $connection = stripeFinanceConnectionFor('test');
    $this->http->reply($this->sessions)->reply(($this->account)(STRIPE_FIN_ACCOUNT));

    expect($this->manager->test($connection->id())->connection->status())->toBe('active');

    [$payment] = stripeFinancePay();
    expect($payment)->toBeString()->not->toBe('');
});

it('activates with a restricted key that may not read the account, and says what was not checked', function () {
    $this->http->reply($this->sessions);
    ($this->allowed)(7);
    $this->http->reply(stripeError('invalid_request_error', 'The provided key does not have the required permissions.'), 403);
    $saved = ($this->create)(str_replace('sk_', 'rk_', STRIPE_FAKE_SECRET_KEY), $this->withSecret);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->check->checks['account_checked'])->toBeFalse()
        ->and($saved->check->message)->toContain('compare the account ID')
        ->and(array_map(static fn ($r) => $r['method'] . ' ' . parse_url($r['url'], PHP_URL_PATH), array_slice($this->http->requests, 1, 7)))->toBe([
            'post /v1/checkout/sessions/cs_test_afina_connection_check/expire',
            'post /v1/refunds/re_afina_connection_check',
            'get /v1/payment_intents/pi_afina_connection_check',
            'post /v1/subscriptions/sub_afina_connection_check',
            'post /v1/subscription_schedules/sub_sched_afina_connection_check',
            'get /v1/prices/price_afina_connection_check',
            'get /v1/invoice_payments/inpay_afina_connection_check',
        ])
        ->and($saved->check->message)->not->toContain('subscriptions');
});

it('activates a restricted key for payments only, and names what subscriptions lack', function () {
    $this->http->reply($this->sessions);
    ($this->allowed)(3);
    $denied = stripeError('invalid_request_error', 'No permission');
    $this->http->reply($denied, 403)->reply($denied, 403)->reply($this->noObject, 404)->reply($denied, 403)->reply(($this->account)('acct_new_2'));
    $saved = ($this->create)(str_replace('sk_', 'rk_', STRIPE_FAKE_SECRET_KEY), $this->withSecret);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->check->message)->toContain('not for subscriptions: it may not write Subscriptions, write Subscription Schedules, read Invoices.')
        ->and($saved->check->checks['subscriptions'])->toBeFalse()
        ->and($saved->check->checks)->not->toHaveKey('prices')
        ->and($this->http->pending())->toBe(0);
});

it('refuses a restricted key that lacks a permission payments or refunds need', function (int $allowed, string $check, string $message) {
    $this->http->reply($this->sessions);
    ($this->allowed)($allowed);
    $this->http->reply(stripeError('invalid_request_error', 'No permission'), 403);
    $saved = ($this->create)(str_replace('sk_', 'rk_', STRIPE_FAKE_SECRET_KEY), $this->withSecret);

    expect($saved->connection->status())->toBe('error')
        ->and($saved->check->checks[$check])->toBeFalse()
        ->and($saved->check->message)->toContain($message)
        ->and($this->http->pending())->toBe(0);
})->with([
    'write Checkout Sessions' => [0, 'checkout_sessions', 'may not write Checkout Sessions'],
    'write Refunds' => [1, 'refunds', 'may not write Refunds'],
    'read PaymentIntents' => [2, 'payment_intents', 'may not read PaymentIntents'],
]);

it('refuses what cannot take payments', function (\Closure $replies, string $message) {
    $replies($this->http, $this->sessions);
    $saved = ($this->create)(more: $this->withSecret);

    expect($saved->connection->status())->toBe('error')->and($saved->check->message)->toContain($message);
})->with([
    'a key Stripe does not know' => [fn ($http) => $http->reply(stripeError('invalid_request_error', 'Invalid API Key provided'), 401), 'Stripe refused the secret key'],
    'a key without access to Checkout Sessions' => [fn ($http) => $http->reply(stripeError('invalid_request_error', 'No permission'), 403), 'may not read Checkout Sessions'],
    'a key of another account' => [fn ($http, $list) => $http->reply($list)->reply(['id' => 'acct_other', 'object' => 'account']), 'different account'],
]);

it('refuses a key of the other mode without asking Stripe', function () {
    $saved = ($this->create)(str_replace('test', 'live', STRIPE_FAKE_SECRET_KEY), $this->withSecret);

    expect($saved->connection->status())->toBe('error')
        ->and($saved->check->message)->toContain('not a test key')
        ->and($this->http->requests)->toBe([]);
});

it('keeps a working connection active when Stripe does not answer, and never activates a new one then', function (\Closure $fail) {
    $connection = ($this->working)();
    $fail($this->http);
    $checked = $this->manager->test($connection->id());

    expect($checked->connection->status())->toBe('active')
        ->and($checked->check->checks['reachable'])->toBeFalse()
        ->and($checked->check->message)->toContain('did not answer');

    $fail($this->http);
    $new = $this->manager->create('stripe', '', 'test', '', ['account_id' => 'acct_new_3', 'environment' => 'test'],
        ['secret_key' => STRIPE_FAKE_SECRET_KEY] + $this->withSecret);
    expect($new->connection->status())->toBe('error');
})->with([
    'a timeout' => [fn ($http) => $http->timeout()],
    'a rate limit' => [fn ($http) => $http->reply(stripeError('invalid_request_error', 'Too many requests', 'rate_limit'), 429)],
    'a server error' => [fn ($http) => $http->reply(stripeError('api_error', 'Down'), 500)],
]);

it('does not keep a connection active with new keys Stripe did not answer about', function () {
    $connection = ($this->working)();
    $this->http->timeout();
    $saved = $this->manager->setCredentials($connection->id(), ['secret_key' => STRIPE_FAKE_SECRET_KEY . 'new']);

    expect($saved->connection->status())->toBe('error')
        ->and($saved->check->message)->toContain('not verified yet');

    $this->http->reply($this->sessions)->reply(($this->account)('acct_new_2'));
    expect($this->manager->test($connection->id())->connection->status())->toBe('active');
});

it('does not activate keys entered while the old ones were being checked', function () {
    $connection = ($this->working)();
    $repo = \Illuminate\Container\Container::getInstance()->make(ConnectionRepository::class);
    $this->http->reply($this->sessions)->replyUsing(function () use ($repo, $connection) {
        $repo->replaceCredentials($connection->id(), $repo->get($connection->id())->credentialsRevision(), ['secret_key' => STRIPE_FAKE_SECRET_KEY . 'new']);

        return ($this->account)('acct_new_2');
    });
    // Newer kernels check again with the new keys, which Stripe refuses; older ones record the provider's own answer.
    $this->http->reply(stripeError('invalid_request_error', 'Invalid API Key provided'), 401);
    $checked = $this->manager->test($connection->id());

    expect($checked->connection->status())->toBe('error')
        ->and($checked->check->message)->toMatch('/changed during the check|Stripe refused the secret key/');
});

it('stays active through several checks without an answer', function () {
    $connection = ($this->working)();
    $this->http->timeout()->timeout();
    $this->manager->test($connection->id());

    expect($this->manager->test($connection->id())->connection->status())->toBe('active');
});

it('recovers a connection an earlier version left in error', function () {
    $connection = ($this->working)();
    $repo = \Illuminate\Container\Container::getInstance()->make(ConnectionRepository::class);
    $repo->recordCheck($connection->id(), ['status' => 'error', 'message' => 'Not implemented yet.'], 'error');
    $this->http->reply($this->sessions)->reply(($this->account)('acct_new_2'));

    expect($repo->get($connection->id())->status())->toBe('error')
        ->and($this->manager->test($connection->id())->connection->status())->toBe('active');
});
