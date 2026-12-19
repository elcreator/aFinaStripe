<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\RefundScanRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PendingPayment;
use Elcreator\aFina\Finance\Payments\RefundReconciliation;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_billing.php';

/*
 * Refunds whose webhooks were lost, found by the kernel's scan (`afina:finance:recover`) through refundsOf().
 */

beforeEach(function () {
    $this->app = stripeBillingBoot();
    $this->http = stripeFinanceHttp();
    [$this->pay, $this->intent] = stripeRefundCaptured();
    $this->http->requests = [];
    $this->log = new class extends \Psr\Log\AbstractLogger {
        /** @var list<array> */
        public array $contexts = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->contexts[] = $context;
        }
    };
});

afterEach(function () {
    // Whatever Stripe answers, looking refunds up writes nothing there; a test that sends a site refund clears it first.
    expect(array_filter($this->http->requests, static fn ($r) => $r['method'] !== 'get'))->toBe([]);
    Carbon::setTestNow();
});

/** Moves the clock past the next scan of every payment and runs it; returns the refunds recorded or changed. */
function stripeLostScan(?\Psr\Log\LoggerInterface $log = null): int
{
    Carbon::setTestNow(Carbon::now()->addDays(4));
    $app = \Illuminate\Container\Container::getInstance();

    return (new RefundReconciliation($app->make(ConnectionRepository::class), $app->make(ProviderRegistry::class),
        $app->make(PaymentJournal::class), logger: $log))->scan();
}

/** A refund made in the Dashboard of the payment of order 813: no aFina metadata. */
function stripeLostRefund(array $over = []): array
{
    return stripeRefundObject($over + ['id' => 're_3FakeLost1']);
}

function stripeLostManual(): void
{
    $provider = \Illuminate\Container\Container::getInstance()->make(StripeProvider::class);
    (new ReflectionProperty(StripeProvider::class, 'dashboardRefunds'))->setValue($provider, StripeProvider::DASHBOARD_MANUAL);
}

/** The webhook of a Dashboard refund, with the PaymentIntent read that links it. */
function stripeLostDeliver(string $payment, array $refund, string $type = 'refund.created'): void
{
    stripeFinanceHttp()->reply(['id' => $refund['payment_intent'], 'object' => 'payment_intent', 'livemode' => false,
        'metadata' => ['afina_payment_id' => $payment]]);
    stripeDeliver(stripeEvent('evt_' . $type . $refund['status'], $type, $refund));
}

/** refundsOf() asked directly, as the kernel would, with any part replaced. */
function stripeLostAsk(string $payment, string $intent, array $over = []): array
{
    $connection = $over['connection'] ?? stripeFinanceConnectionFor('test');
    $context = $over['context'] ?? new ExecutionContext('test', $connection->id(), $connection->accountKey(), STRIPE_FIN_CORRELATION, 'system');

    return \Illuminate\Container\Container::getInstance()->make(StripeProvider::class)->refundsOf(new RefundScanRequest($connection, $context,
        new ScopedCredentials(static fn () => ['secret_key' => $over['key'] ?? STRIPE_FAKE_SECRET_KEY]),
        PendingPayment::fromRow(stripeFinancePayment($payment)), $over['captures'] ?? [$intent]))->facts;
}

it('records a Dashboard refund whose webhook was lost, once', function () {
    $this->http->reply(stripeRefundList([stripeLostRefund()]));

    expect(stripeLostScan())->toBe(1)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds'])
        ->and($this->http->requests[0]['params'])->toBe(['payment_intent' => $this->intent, 'limit' => 100])
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(4000)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and(json_decode(stripeRefundedEvents()[0]->payload, true))->toMatchArray(['payment_id' => $this->pay, 'amount_minor' => 4000, 'provider_ref' => 're_3FakeLost1']);

    $this->http->reply(stripeRefundList([stripeLostRefund()]));

    expect(stripeLostScan())->toBe(0)
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('records a refund once when the scan and its webhook both report it', function (bool $webhookFirst) {
    $refund = stripeLostRefund();
    $webhookFirst && stripeLostDeliver($this->pay, $refund);
    $this->http->reply(stripeRefundList([$refund]));

    expect(stripeLostScan())->toBe($webhookFirst ? 0 : 1)->and($this->http->pending())->toBe(0);

    $webhookFirst || stripeLostDeliver($this->pay, $refund);

    expect(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and(stripeQuarantineReasons())->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(4000);
})->with(['scan first' => [false], 'webhook first' => [true]]);

it('gives the fact its webhook gives, but for the time, which is the refund\'s own', function (string $status) {
    $refund = stripeLostRefund(['status' => $status, 'failure_reason' => $status === 'failed' ? 'declined' : null,
        'created' => Carbon::parse('2026-12-06 08:00:00')->getTimestamp()]);
    $this->http->reply(stripeRefundList([$refund]));
    $listed = stripeLostAsk($this->pay, $this->intent)[0]->toArray();

    $minimal = (new ReflectionMethod(StripeProvider::class, 'minimalData'))->invoke(null, 'refund.updated', $refund, Carbon::now()->getTimestamp());
    $minimal['refunds'][0]['payment_ref'] = $this->pay; // as verify() links it
    $sent = (new ReflectionMethod(StripeProvider::class, 'refundFacts'))->invoke($this->app->make(StripeProvider::class), $minimal)->facts[0]->toArray();

    expect($listed['occurred_at'])->toBe('2026-12-06T08:00:00.000Z')
        ->and(['occurred_at' => null] + $listed)->toBe(['occurred_at' => null] + $sent);
})->with(['succeeded', 'pending', 'requires_action', 'failed', 'canceled']);

it('never takes a refund aFina sent for one made outside', function () {
    $this->http->refundReads = 12500;
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));
    $site = stripeRefund($this->pay, 5000);
    $metadata = ['afina_refund' => $site->refundId, 'afina_payment' => $this->pay];
    $this->http->refundReads = null;
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeLostRefund(), stripeRefundObject(['id' => 're_3FakeSite', 'amount' => 5000, 'metadata' => $metadata])]));

    expect($site->status)->toBe(RefundStatus::CONFIRMED)
        ->and(stripeLostScan())->toBe(1)
        ->and(DB::table('afina_refunds')->count())->toBe(2)
        ->and(stripeRefundedEvents())->toHaveCount(2)
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(9000);
});

it('settles a refund of aFina whose answer and webhooks were lost under its own row', function (string $status, string $expected, int $refunded) {
    $this->http->refundReads = 12500;
    $this->http->timeout();
    $site = stripeRefund($this->pay, 5000);
    $this->http->refundReads = null;
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeRefundObject(['id' => 're_3FakeSite', 'amount' => 5000, 'status' => $status,
        'metadata' => ['afina_refund' => $site->refundId, 'afina_payment' => $this->pay]])]));

    expect($site->status)->toBe(RefundStatus::UNKNOWN)
        ->and(stripeLostScan())->toBe(1)
        ->and(stripeRefundRow($site->refundId)->status)->toBe($expected)
        ->and(stripeRefundRow($site->refundId)->provider_refund_id)->toBe('re_3FakeSite')
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe($refunded);
})->with([
    'succeeded' => ['succeeded', RefundStatus::CONFIRMED, 5000],
    'pending' => ['pending', RefundStatus::PENDING, 0],
    'failed' => ['failed', RefundStatus::FAILED, 0],
]);

it('only reserves a pending Dashboard refund, then records or releases it as Stripe reports', function (string $pending, string $final, string $expected, int $refunded) {
    $this->http->reply(stripeRefundList([stripeLostRefund(['status' => $pending])]));

    expect(stripeLostScan())->toBe(1)
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::PENDING)
        ->and(stripeRefundedEvents())->toBe([])
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(0);

    $this->http->reply(stripeRefundList([stripeLostRefund(['status' => $final])]));

    expect(stripeLostScan())->toBe(1)
        ->and(DB::table('afina_refunds')->pluck('status')->all())->toBe([$expected])
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe($refunded);
})->with([
    'succeeded' => ['pending', 'succeeded', RefundStatus::CONFIRMED, 4000],
    'failed' => ['requires_action', 'failed', RefundStatus::FAILED, 0],
    'canceled' => ['pending', 'canceled', RefundStatus::FAILED, 0],
]);

it('records no money from a Dashboard refund that failed or has a status it does not know', function (string $status) {
    $this->http->reply(stripeRefundList([stripeLostRefund(['status' => $status])]));
    stripeLostScan();

    expect(stripeRequestLines($this->http))->toBe(['GET /v1/refunds'])
        ->and(stripeRefundJournal())->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(0);
})->with(['failed', 'canceled', 'something_new']);

it('leaves a Dashboard refund to the site refund that adopts it in manual mode, without hiding a refund of aFina', function (string $status) {
    $this->http->refundReads = 12500;
    $this->http->timeout();
    $site = stripeRefund($this->pay, 5000);
    $this->http->refundReads = null;
    $this->http->requests = [];
    stripeLostManual();
    $this->http->reply(stripeRefundList([stripeLostRefund(['status' => $status]), stripeRefundObject(['id' => 're_3FakeSite', 'amount' => 5000,
        'metadata' => ['afina_refund' => $site->refundId, 'afina_payment' => $this->pay]])]));

    expect(stripeLostScan($this->log))->toBe(1)
        ->and(DB::table('afina_refunds')->pluck('provider_refund_id')->all())->toBe(['re_3FakeSite'])
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(5000)
        ->and($this->log->contexts)->toBe([]);
})->with(['succeeded', 'pending']);

it('records a lost Dashboard refund of a subscription period on that period\'s order', function () {
    stripeBillingDeliver('evt_inv_p1', 'invoice.paid', stripeInvoice('in_1FakePeriod1', 'pi_3FakePeriod1'), 60);
    $this->app->make(\Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices::class)
        ->allocate(stripeFinanceConnectionFor('test')->id(), 'in_1FakePeriod1', 'scommerce', 'order', '901');
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([]))
        ->reply(stripeRefundList([stripeLostRefund(['amount' => 1490, 'payment_intent' => 'pi_3FakePeriod1'])]));

    expect(stripeLostScan())->toBe(1)
        ->and($this->http->requests[1]['params']['payment_intent'])->toBe('pi_3FakePeriod1')
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod1')->refunded_minor)->toBe(1490)
        ->and(json_decode(stripeRefundedEvents()[0]->payload, true)['allocations'][0])->toMatchArray(['order_local_id' => '901'])
        ->and(json_decode(stripeRefundedEvents()[0]->payload, true)['invoice_ref'])->toBe('in_1FakePeriod1')
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(0);
});

it('reads every page of the refunds', function () {
    $this->http->reply(stripeRefundList([stripeLostRefund(['id' => 're_3FakeLost2', 'amount' => 1000])], true))
        ->reply(stripeRefundList([stripeLostRefund()]));

    expect(stripeLostScan())->toBe(2)
        ->and($this->http->requests[1]['params']['starting_after'])->toBe('re_3FakeLost2')
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(5000);
});

it('reports nothing from a list that cannot be read in full', function (Closure $arrange, int $requests) {
    $arrange($this->http);

    expect(stripeLostAsk($this->pay, $this->intent))->toBe([])
        ->and($this->http->requests)->toHaveCount($requests);
})->with([
    'more pages than the bound' => [function (FakeStripeHttp $h) {
        for ($i = 0; $i < 10; $i++) {
            $h->reply(stripeRefundList([stripeLostRefund(['id' => 're_3FakeLost' . $i, 'amount' => 1])], true));
        }
    }, 10],
    'a cut-short second page' => [fn (FakeStripeHttp $h) => $h->reply(stripeRefundList([stripeLostRefund()], true))->reply(stripeRefundList([], true)), 2],
    'a PaymentIntent this account does not have' => [fn (FakeStripeHttp $h) => $h->reply(
        stripeError('invalid_request_error', "No such payment_intent: 'pi_3FakeRefund813'", 'resource_missing'), 404), 1],
]);

it('throws without the key when Stripe does not answer, and the scan asks again later', function (Closure $arrange, string $code) {
    $arrange($this->http);

    try {
        stripeLostAsk($this->pay, $this->intent);
        $error = null;
    } catch (RuntimeException $e) {
        $error = $e;
    }

    expect($error?->getMessage())->toBe('Stripe did not list the refunds of a payment: ' . $code)
        ->and($error->getPrevious())->toBeNull();

    $arrange($this->http);
    expect(stripeLostScan($this->log))->toBe(0)->and($this->log->contexts)->toHaveCount(1);

    $this->http->reply(stripeRefundList([stripeLostRefund()]));
    expect(stripeLostScan())->toBe(1);
})->with([
    'a timeout' => [fn (FakeStripeHttp $h) => $h->timeout(), 'connection_error'],
    'a rate limit' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('invalid_request_error', 'Too many requests', 'rate_limit'), 429), 'stripe_retryable'],
    'a Stripe 5xx' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('api_error', 'boom'), 503), 'stripe_retryable'],
    'a key that may not read refunds' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('invalid_request_error', 'Not allowed: ' . STRIPE_FAKE_SECRET_KEY), 403), 'stripe_rejected'],
]);

it('asks Stripe nothing with a key or an account that is not the payment\'s', function (Closure $over) {
    expect(stripeLostAsk($this->pay, $this->intent, $over()))->toBe([])->and($this->http->requests)->toBe([]);
})->with([
    'a live key' => [fn () => ['key' => str_replace('test', 'live', STRIPE_FAKE_SECRET_KEY)]],
    'no key' => [fn () => ['key' => '']],
    'a live connection' => [fn () => ['connection' => stripeFinanceConnectionFor('live')]],
    'another account' => [fn () => ['context' => new ExecutionContext('test', stripeFinanceConnectionFor('test')->id(), 'acct_fake_2', STRIPE_FIN_CORRELATION, 'system')]],
    'no PaymentIntent captured' => [fn () => ['captures' => ['ch_3FakeCharge1']]],
]);

it('holds back a refund it cannot record and still records the others', function (array $odd, ?string $reason) {
    $this->http->reply(stripeRefundList([stripeLostRefund($odd + ['id' => 're_3FakeOdd']), stripeLostRefund()]));

    expect(stripeLostScan($this->log))->toBe(1)
        ->and(array_column($this->log->contexts, 'reason'))->toBe($reason === null ? [] : [$reason])
        ->and(array_column(stripeRefundJournal(), 'provider_fact_id'))->toBe(['re_3FakeLost1'])
        ->and((int) stripeFinancePayment($this->pay)->refunded_minor)->toBe(4000);
})->with([
    'another currency' => [['currency' => 'usd'], 'currency_mismatch'],
    'more than was captured' => [['amount' => 12600], 'over_refund'],
    'an amount aFina cannot represent' => [['currency' => 'not-a-currency'], null],
    'another payment in its metadata' => [['metadata' => ['afina_payment' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99']], null],
    'another PaymentIntent' => [['payment_intent' => 'pi_3FakeOther'], null],
]);
