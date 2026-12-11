<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_refunds.php';

beforeEach(function () {
    $this->app = stripeRefundBoot();
    $this->http = stripeFinanceHttp();
    // refund() reads the PaymentIntent and its refunds before it sends; these tests are about what follows.
    $this->http->refundReads = 12500;
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A RefundRequest built by hand, for provider-level checks that bypass the kernel. `created` and
 * `dispatched` are the operation's times in seconds before now (null: unknown); by default it was
 * recorded and sent 20 minutes ago, so its window is over.
 */
function stripeRefundRequest(array $over = []): RefundRequest
{
    $connection = stripeFinanceConnectionFor($over['connection_env'] ?? 'test');
    $env = $over['env'] ?? 'test';
    $secret = $over['secret'] ?? STRIPE_FAKE_SECRET_KEY;
    $ago = static fn (?int $seconds) => $seconds === null ? null : Carbon::now()->subSeconds($seconds)->toDateTimeImmutable();

    return new RefundRequest(
        '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e11',
        $connection,
        new ExecutionContext($env, $connection->id(), $over['account'] ?? $connection->accountKey(), STRIPE_FIN_CORRELATION),
        'op-1',
        $over['key'] ?? 'afina.payment.refund:c:abc',
        'cs_test_FakeSession1',
        $over['capture'] ?? 'pi_3FakeRefund813',
        new Money($over['amount'] ?? 4000, 'EUR'),
        $over['reason'] ?? '',
        new ScopedCredentials(static fn () => ['secret_key' => $secret]),
        $ago(array_key_exists('created', $over) ? $over['created'] : 1200),
        $ago(array_key_exists('dispatched', $over) ? $over['dispatched'] : 1200),
    );
}

function stripeRefundEvent(string $eventId, string $type, array $refund, array $top = []): string
{
    return stripeEvent($eventId, $type, $refund, $top);
}

// Manifest

it('declares refunds and partial refunds for card and SEPA Direct Debit', function () {
    $manifest = StripeProvider::manifestDefinition();
    $registry = $this->app->make(ProviderRegistry::class);

    expect(new StripeProvider())->toBeInstanceOf(Refundable::class)
        ->and($manifest->supportsRefund())->toBeTrue()
        ->and($manifest->supportsPartialRefund())->toBeTrue()
        ->and($manifest->paymentMethods)->toBe(['card', 'sepa_debit'])
        ->and($registry->refundProvider('stripe'))->toBeInstanceOf(StripeProvider::class);
});

// refund(): the request

it('posts the refund for the capture PaymentIntent with aFina metadata and a derived idempotency key', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http));

    $outcome = stripeRefund($pay, 4000);
    $post = stripeRefundPosts($this->http)[0];
    $operationKey = DB::table('afina_refunds')->where('uuid', $outcome->refundId)->value('idempotency_key');

    expect($post['params'])->toBe([
        'payment_intent' => $pi,
        'amount' => 4000,
        'metadata' => ['afina_refund' => $outcome->refundId, 'afina_payment' => $pay],
    ])
        ->and($this->http->header(count($this->http->requests) - 1, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey($operationKey))
        ->and(json_encode($post))->not->toContain('damaged in transit');
});

it('sends reason requested_by_customer only when the manager gave exactly that code', function (string $reason, ?string $sent) {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http));

    stripeRefund($pay, 4000, 'refund/813/r', $reason);

    expect(stripeRefundPosts($this->http)[0]['params']['reason'] ?? null)->toBe($sent);
})->with([
    'the code' => [' Requested_By_Customer ', 'requested_by_customer'],
    'free text' => ['customer asked', null],
    'another Stripe code' => ['fraudulent', null],
    'empty' => ['', null],
]);

it('names the refunded order lines in the refund metadata without changing the amount', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http));
    $refund = static fn (string $key, array $lines) => \Illuminate\Container\Container::getInstance()->make(PaymentRefunder::class)->refund(
        new RefundInstruction($pay, new Money(4000, 'EUR'), $key, 'manager:7', '', lines: $lines));

    $refund('refund/813/lines', [new PaymentLine('line-1', 2500, '1'), new PaymentLine('line-2', 1000)]);
    $many = array_map(static fn (int $i) => new PaymentLine('line-' . str_repeat('x', 30) . $i, 100), range(1, 20));
    $refund('refund/813/many', $many);
    stripeRefund($pay, 4000, 'refund/813/none');
    $posts = array_map(static fn ($p) => $p['params'], stripeRefundPosts($this->http));

    expect($posts[0]['amount'])->toBe(4000)
        ->and($posts[0]['metadata']['afina_lines'])->toBe('[{"line_key":"line-1","quantity":"1","amount_minor":2500},{"line_key":"line-2","amount_minor":1000}]')
        ->and($posts[1]['metadata'])->not->toHaveKey('afina_lines')
        ->and($posts[1]['metadata']['afina_lines_count'])->toBe('20')
        ->and($posts[2]['metadata'])->not->toHaveKeys(['afina_lines', 'afina_lines_count']);
});

// refund(): the answer, through the kernel

it('confirms a succeeded refund once: one journal row and one PaymentRefunded', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeOk1']));

    $outcome = stripeRefund($pay, 4000);
    $journal = stripeRefundJournal();

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeOk1')
        ->and($journal)->toHaveCount(1)
        ->and($journal[0]->provider_fact_id)->toBe('re_3FakeOk1')
        ->and((int) $journal[0]->amount_minor)->toBe(4000)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and((int) stripeFinancePayment($pay)->refunded_minor)->toBe(4000);
});

it('keeps pending and requires_action refunds reserved as pending', function (string $status) {
    [$pay] = stripeRefundCaptured('814', 12500, 'sepa_debit');
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakePend1', 'status' => $status]));

    $outcome = stripeRefund($pay, 12500, 'refund/814/1');

    expect($outcome->status)->toBe(RefundStatus::PENDING)
        ->and($outcome->providerRefundId)->toBe('re_3FakePend1')
        ->and(stripeRefundJournal())->toBe([])
        ->and(stripeRefundedEvents())->toBe([]);
})->with(['pending', 'requires_action']);

it('fails a failed or canceled refund with Stripe\'s code only, releasing the reservation', function (string $status, ?string $reason, string $code) {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeFail1', 'status' => $status, 'failure_reason' => $reason,
        'failure_balance_transaction' => 'txn_3FakeFail1']));

    $outcome = stripeRefund($pay, 12500);

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe($code)
        ->and(stripeRefundJournal())->toBe([]);

    // Released: the whole capture can go back under a new key.
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeOk2']));
    expect(stripeRefund($pay, 12500, 'refund/813/2')->status)->toBe(RefundStatus::CONFIRMED);
})->with([
    'failed, declined' => ['failed', 'declined', 'declined'],
    'failed, no reason' => ['failed', null, 'refund_failed'],
    'canceled, merchant request' => ['canceled', 'merchant_request', 'merchant_request'],
    'canceled, no reason' => ['canceled', null, 'refund_canceled'],
]);

it('fails a refund Stripe refuses with a 4xx, keeping only its code', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->reply(stripeError('invalid_request_error', 'Charge ch_3FakeCharge1 has already been refunded. Card 4242.', 'charge_already_refunded'), 400);

    $outcome = stripeRefund($pay, 4000);
    $stored = json_encode(DB::table('afina_refunds')->get()) . json_encode(DB::table('afina_operations')->get());

    // Refunded meanwhile: the refunds are listed again, and with nothing to adopt the code is final.
    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe('already_refunded')
        ->and(stripeRequestLines($this->http))->toBe(['POST /v1/checkout/sessions', 'GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakeRefund813', 'POST /v1/refunds', 'GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakeRefund813'])
        ->and($stored)->not->toContain('4242')
        ->and($stored)->not->toContain('already been refunded');
});

it('keeps the outcome unknown after a timeout or a Stripe 5xx', function (string $failure) {
    [$pay] = stripeRefundCaptured();
    $failure === 'timeout'
        ? $this->http->timeout()
        : $this->http->reply(stripeError('api_error', 'Something went wrong on Stripe\'s end.'), 500);

    $outcome = stripeRefund($pay, 4000);

    expect($outcome->status)->toBe(RefundStatus::UNKNOWN)
        ->and(stripeRefundRow($outcome->refundId)->status)->toBe(RefundStatus::UNKNOWN)
        ->and(stripeRefundJournal())->toBe([]);
})->with(['timeout', '5xx']);

it('answers unknown, never rejected, for ambiguous Stripe errors at the provider level', function (array|string $failure, int $status = 200) {
    $failure === 'timeout' ? $this->http->timeout() : $this->http->reply($failure, $status);

    expect((new StripeProvider($this->http))->refund(stripeRefundRequest())->status)->toBe(OutcomeStatus::UNKNOWN);
})->with([
    'timeout' => ['timeout'],
    '500' => [stripeError('api_error', 'boom'), 500],
    '503' => [stripeError('api_error', 'unavailable'), 503],
    'rate limited' => [stripeError('invalid_request_error', 'Too many requests', 'rate_limit'), 429],
    'idempotency conflict' => [stripeError('idempotency_error', 'Keys for idempotent requests can only be used with the same parameters'), 400],
    'same key still executing' => [stripeError('invalid_request_error', 'There is currently another in-progress request using this Idempotent Key.', 'idempotency_key_in_use'), 409],
    'no refund id' => [['object' => 'refund', 'status' => 'succeeded']],
    'unknown status' => [stripeRefundObject(['status' => 'something_new'])],
]);

// Same key

it('sends the same Idempotency-Key when refund() repeats, and Stripe\'s replay maps the same way', function () {
    $provider = new StripeProvider($this->http);
    $this->http->reply(stripeRefundObject(['id' => 're_3FakeSame1']))->reply(stripeRefundObject(['id' => 're_3FakeSame1']));

    $first = $provider->refund(stripeRefundRequest());
    $second = $provider->refund(stripeRefundRequest());

    $posts = array_keys(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'));

    expect($first->providerRefundId)->toBe('re_3FakeSame1')
        ->and($second->toArray())->toBe($first->toArray())
        ->and($posts)->toHaveCount(2)
        ->and($this->http->header($posts[0], 'Idempotency-Key'))->toBe($this->http->header($posts[1], 'Idempotency-Key'))
        ->and($this->http->header($posts[0], 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey('afina.payment.refund:c:abc'));
});

it('returns the same refund for a repeated instruction without calling Stripe again', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeOnce1']));

    $first = stripeRefund($pay, 4000);
    $requests = count($this->http->requests);
    $again = stripeRefund($pay, 4000);

    expect($again->refundId)->toBe($first->refundId)
        ->and($again->status)->toBe(RefundStatus::CONFIRMED)
        ->and(count($this->http->requests))->toBe($requests)
        ->and(stripeRefundJournal())->toHaveCount(1);
});

// Unknown resolved through findRefund()

it('resolves an unknown refund by findRefund() when Stripe has it, without a second POST', function (string $status, string $expected) {
    [$pay, $pi] = stripeRefundCaptured();
    $this->http->timeout();
    $lost = stripeRefund($pay, 4000);
    $metadata = stripeRefundPosts($this->http)[0]['params']['metadata'];

    // Another refund of the same PaymentIntent (from the Dashboard) is skipped.
    $this->http->reply(stripeRefundList([
        stripeRefundObject(['id' => 're_3FakeOther1', 'payment_intent' => $pi]),
        stripeRefundObject(['id' => 're_3FakeFound1', 'payment_intent' => $pi, 'metadata' => $metadata, 'status' => $status]),
    ]));
    $retry = stripeRefund($pay, 4000);
    $lookup = end($this->http->requests);

    expect($lost->status)->toBe(RefundStatus::UNKNOWN)
        ->and($retry->refundId)->toBe($lost->refundId)
        ->and($retry->status)->toBe($expected)
        ->and($retry->providerRefundId)->toBe('re_3FakeFound1')
        ->and(stripeRefundPosts($this->http))->toHaveCount(1)
        ->and($lookup['method'])->toBe('get')
        ->and($lookup['params'])->toBe(['payment_intent' => $pi, 'limit' => 100])
        ->and(stripeRefundJournal())->toHaveCount($expected === RefundStatus::CONFIRMED ? 1 : 0);
})->with([
    'succeeded' => ['succeeded', RefundStatus::CONFIRMED],
    'pending' => ['pending', RefundStatus::PENDING],
]);

it('fails an unknown refund as not received once its window is over and every page lacks it', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->timeout();
    $lost = stripeRefund($pay, 12500);

    Carbon::setTestNow(Carbon::now()->addMinutes(20));
    $this->http->reply(stripeRefundList([], false));
    $retry = stripeRefund($pay, 12500);

    expect($retry->refundId)->toBe($lost->refundId)
        ->and($retry->status)->toBe(RefundStatus::FAILED)
        ->and($retry->errorCode)->toBe(PaymentRefunder::NOT_RECEIVED)
        ->and(stripeRefundPosts($this->http))->toHaveCount(1);

    // The reservation is released for a new request.
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeNew1']));
    expect(stripeRefund($pay, 12500, 'refund/813/2')->status)->toBe(RefundStatus::CONFIRMED);
});

it('keeps an unknown refund reserved while its POST may still run at Stripe', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->timeout();
    $lost = stripeRefund($pay, 12500);

    Carbon::setTestNow(Carbon::now()->addSeconds(30));
    $this->http->reply(stripeRefundList([], false));
    $retry = stripeRefund($pay, 12500);

    expect($retry->refundId)->toBe($lost->refundId)
        ->and($retry->status)->toBe(RefundStatus::UNKNOWN)
        ->and(stripeRefundPosts($this->http))->toHaveCount(1);

    // Still reserved: a new request cannot return the same money a second time.
    expect(fn () => stripeRefund($pay, 12500, 'refund/813/2'))
        ->toThrow(RefundRefusedException::class, RefundRefusedException::EXCEEDS_REFUNDABLE);
    expect(stripeRefundPosts($this->http))->toHaveCount(1);
});

it('answers null from findRefund() only for a complete empty list once the refund\'s window is over', function (?int $created, ?int $dispatched, bool $absent) {
    $this->http->reply(stripeRefundList([], false));

    $found = (new StripeProvider($this->http))->findRefund(stripeRefundRequest(['created' => $created, 'dispatched' => $dispatched]));

    expect($found === null)->toBe($absent)
        ->and($this->http->requests[0]['params'])->toBe(['payment_intent' => 'pi_3FakeRefund813', 'limit' => 100]);

    if (!$absent) {
        expect($found->status)->toBe(OutcomeStatus::UNKNOWN);
    }
})->with([
    'sent 30 s ago: the POST may still run at Stripe' => [30, 30, false],
    'at the window end' => [360, 360, false],
    'just after it' => [361, 361, true],
    'sent 20 min ago' => [1200, 1200, true],
    'recorded 20 min ago, sent again 30 s ago' => [1200, 30, false],
    'recorded 20 min ago, dispatch time unknown' => [1200, null, true],
    'recorded 30 s ago, dispatch time unknown' => [30, null, false],
    'only the dispatch time, 20 min ago' => [null, 1200, true],
    'both times unknown' => [null, null, false],
]);

it('returns a refund findRefund() finds even while its window is open', function () {
    $request = stripeRefundRequest(['created' => 30, 'dispatched' => 30]);
    $this->http->reply(stripeRefundList([stripeRefundObject(['id' => 're_3FakeYoung1', 'metadata' => ['afina_refund' => $request->refundId, 'afina_payment' => $request->paymentId]])]));

    $found = (new StripeProvider($this->http))->findRefund($request);

    expect($found->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($found->providerRefundId)->toBe('re_3FakeYoung1');
});

it('counts the refund window from the configured lease', function () {
    $this->http->reply(stripeRefundList([], false));

    $found = (new StripeProvider($this->http, 900))->findRefund(stripeRefundRequest(['created' => 900, 'dispatched' => 900]));

    expect($found?->status)->toBe(OutcomeStatus::UNKNOWN);
});

it('pages through the refunds list before deciding', function () {
    $provider = new StripeProvider($this->http);
    $request = stripeRefundRequest();
    $this->http
        ->reply(stripeRefundList([stripeRefundObject(['id' => 're_3FakeP1'])], true))
        ->reply(stripeRefundList([stripeRefundObject(['id' => 're_3FakeP2', 'metadata' => ['afina_refund' => $request->refundId, 'afina_payment' => $request->paymentId]])]));

    $found = $provider->findRefund($request);

    expect($found->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($found->providerRefundId)->toBe('re_3FakeP2')
        ->and($this->http->requests[1]['params'])->toBe(['payment_intent' => 'pi_3FakeRefund813', 'limit' => 100, 'starting_after' => 're_3FakeP1']);
});

it('answers findRefund() unknown, never null, when the lookup cannot prove absence', function (Closure $arrange, array $over = []) {
    $this->http->refundReads = null;
    $arrange($this->http);

    $found = (new StripeProvider($this->http))->findRefund(stripeRefundRequest($over));

    expect($found)->not->toBeNull()
        ->and($found->status)->toBe(OutcomeStatus::UNKNOWN);
})->with([
    'timeout' => [fn (FakeStripeHttp $h) => $h->timeout()],
    'Stripe 5xx' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('api_error', 'boom'), 500)],
    'Stripe 4xx' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('invalid_request_error', 'No such payment_intent', 'resource_missing'), 404)],
    'page cap reached' => [function (FakeStripeHttp $h) {
        for ($i = 0; $i < 10; $i++) {
            $h->reply(stripeRefundList([stripeRefundObject(['id' => 're_3FakeMany' . $i])], true));
        }
    }],
    'has_more without a cursor' => [fn (FakeStripeHttp $h) => $h->reply(stripeRefundList([], true))],
    'malformed page' => [fn (FakeStripeHttp $h) => $h->reply(['object' => 'list', 'data' => [stripeRefundObject()]])],
    'live key for a test refund' => [fn () => null, ['secret' => 'sk_live_fake_0123456789abcdef']],
]);

// Webhooks

it('records a refund whose webhook arrives before Stripe\'s answer exactly once', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(function () {
        $refund = stripeRefundFor($this->http, ['id' => 're_3FakeEarly1']);
        expect(stripeDeliver(stripeRefundEvent('evt_fake_re_early', 'refund.created', $refund))->outcome)->toBe('accepted');
        expect(stripeRefundJournal())->toHaveCount(1);

        return $refund;
    });

    $outcome = stripeRefund($pay, 4000);

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeEarly1')
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and(DB::table('afina_refunds')->count())->toBe(1);
});

it('confirms a pending SEPA refund on its succeeded refund.updated, tolerating duplicates', function () {
    [$pay] = stripeRefundCaptured('814', 12500, 'sepa_debit');
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSepa1', 'status' => 'pending']));
    $outcome = stripeRefund($pay, 12500, 'refund/814/1');
    $refund = stripeRefundFor($this->http, ['id' => 're_3FakeSepa1', 'status' => 'succeeded']);

    stripeDeliver(stripeRefundEvent('evt_fake_re_sepa_c', 'refund.created', ['status' => 'pending'] + $refund));
    $pendingAfterCreated = stripeRefundRow($outcome->refundId)->status;
    stripeDeliver(stripeRefundEvent('evt_fake_re_sepa_u', 'refund.updated', $refund));
    stripeDeliver(stripeRefundEvent('evt_fake_re_sepa_u', 'refund.updated', $refund));
    stripeDeliver(stripeRefundEvent('evt_fake_re_sepa_u2', 'refund.updated', $refund));

    expect($pendingAfterCreated)->toBe(RefundStatus::PENDING)
        ->and(stripeRefundRow($outcome->refundId)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('releases a pending refund on refund.failed with Stripe\'s failure code', function () {
    [$pay] = stripeRefundCaptured('814', 12500, 'sepa_debit');
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSepa2', 'status' => 'pending']));
    $outcome = stripeRefund($pay, 12500, 'refund/814/1');

    stripeDeliver(stripeRefundEvent('evt_fake_re_fail', 'refund.failed', stripeRefundFor($this->http, ['id' => 're_3FakeSepa2', 'status' => 'failed', 'failure_reason' => 'expired_or_canceled_card'])));
    $row = stripeRefundRow($outcome->refundId);

    expect($row->status)->toBe(RefundStatus::FAILED)
        ->and($row->error_code)->toBe('expired_or_canceled_card')
        ->and(stripeRefundJournal())->toBe([]);
});

it('releases a pending refund canceled through refund.updated', function () {
    [$pay] = stripeRefundCaptured('814', 12500, 'sepa_debit');
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSepa3', 'status' => 'requires_action']));
    $outcome = stripeRefund($pay, 12500, 'refund/814/1');

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_cancel', 'refund.updated', stripeRefundFor($this->http, ['id' => 're_3FakeSepa3', 'status' => 'canceled', 'failure_reason' => 'merchant_request'])));
    $row = stripeRefundRow($outcome->refundId);

    expect($response->outcome)->toBe('accepted')
        ->and($row->status)->toBe(RefundStatus::FAILED)
        ->and($row->error_code)->toBe('merchant_request')
        ->and(stripeRefundJournal())->toBe([]);
});

it('quarantines a refund that fails after it succeeded, for reconciliation', function () {
    [$pay] = stripeRefundCaptured();
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeBack1']));
    $outcome = stripeRefund($pay, 4000);

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_back', 'refund.failed', stripeRefundFor($this->http, ['id' => 're_3FakeBack1', 'status' => 'failed', 'failure_reason' => 'lost_or_stolen_card'])));
    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_fake_re_back')->first();

    expect($response->status)->toBe(200)
        ->and($receipt->status)->toBe('quarantined')
        ->and($receipt->last_error_code)->toBe('refund_reversed')
        ->and(stripeRefundRow($outcome->refundId)->status)->toBe(RefundStatus::CONFIRMED)
        ->and((int) stripeFinancePayment($pay)->refunded_minor)->toBe(4000);
});

it('records a Dashboard refund as a fact without an operation, linked through its PaymentIntent', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $refund = stripeRefundObject(['id' => 're_3FakeDash1', 'payment_intent' => $pi, 'amount' => 2500, 'reason' => 'requested_by_customer']);
    $this->http->reply(['id' => $pi, 'object' => 'payment_intent', 'livemode' => false, 'status' => 'succeeded', 'metadata' => ['afina_payment_id' => $pay]]);

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_dash', 'refund.created', $refund));
    $this->http->reply(['id' => $pi, 'object' => 'payment_intent', 'livemode' => false, 'status' => 'succeeded', 'metadata' => ['afina_payment_id' => $pay]]);
    $update = stripeDeliver(stripeRefundEvent('evt_fake_re_dash_u', 'refund.updated', $refund));
    $row = DB::table('afina_refunds')->first();
    $journal = stripeRefundJournal();

    expect($response->outcome)->toBe('accepted')
        ->and($update->outcome)->toBe('accepted')
        ->and($this->http->pending())->toBe(0)
        ->and($this->http->requests[count($this->http->requests) - 1]['url'])->toContain('/v1/payment_intents/' . $pi)
        ->and($journal)->toHaveCount(1)
        ->and($journal[0]->provider_fact_id)->toBe('re_3FakeDash1')
        ->and($journal[0]->parent_fact_id)->toBe(DB::table('afina_transactions')->where('type', 'capture')->value('fact_id'))
        ->and($row->status)->toBe(RefundStatus::CONFIRMED)
        ->and($row->operation_id)->toBeNull()
        ->and($row->idempotency_key)->toBeNull()
        ->and($row->reason)->toBe('requested_by_customer')
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('ignores a refund of a PaymentIntent that is not ours', function (array|null $intent, int $status = 200) {
    stripeRefundCaptured();
    $this->http->refundReads = null;
    $intent === null ? null : $this->http->reply($intent, $status);

    // A PaymentIntent without our payment id may still pay an invoice of ours: none here.
    if ($status === 200) {
        $this->http->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false, 'data' => []]);
    }

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_foreign', 'refund.created', stripeRefundObject(['id' => 're_3FakeForeign', 'payment_intent' => 'pi_3FakeForeign'])));

    expect($response->outcome)->toBe('accepted')
        ->and(DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_fake_re_foreign')->value('status'))->toBe('done')
        ->and(stripeRefundJournal())->toBe([]);
})->with([
    'no aFina metadata' => [['id' => 'pi_3FakeForeign', 'object' => 'payment_intent', 'livemode' => false, 'metadata' => ['order' => 'x']]],
    'missing PaymentIntent' => [stripeError('invalid_request_error', 'No such payment_intent', 'resource_missing'), 404],
]);

it('asks Stripe to retry a Dashboard refund event when its PaymentIntent cannot be read', function () {
    [, $pi] = stripeRefundCaptured();
    $this->http->reply(stripeError('api_error', 'boom'), 500);

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_retry', 'refund.created', stripeRefundObject(['payment_intent' => $pi])));

    expect($response->status)->toBe(503)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(1); // only the capture's
});

it('takes refunds from charge.refunded only when the payload lists them', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $charge = [
        'id' => 'ch_3FakeCharge1', 'object' => 'charge', 'amount' => 12500, 'amount_refunded' => 3000, 'currency' => 'eur',
        'payment_intent' => $pi, 'refunded' => false, 'metadata' => ['afina_payment_id' => $pay],
        'billing_details' => ['email' => STRIPE_FIN_PII_EMAIL, 'name' => STRIPE_FIN_PII_NAME],
    ];

    stripeDeliver(stripeEvent('evt_fake_ch_ref1', 'charge.refunded', $charge));
    $without = count(stripeRefundJournal());

    $listed = $charge + ['refunds' => ['object' => 'list', 'has_more' => false, 'data' => [
        stripeRefundObject(['id' => 're_3FakeCh1', 'payment_intent' => $pi, 'amount' => 3000]),
    ]]];
    stripeDeliver(stripeEvent('evt_fake_ch_ref2', 'charge.refunded', $listed));
    // The same refund by its own event changes nothing more.
    $this->http->reply(['id' => $pi, 'object' => 'payment_intent', 'metadata' => ['afina_payment_id' => $pay]]);
    stripeDeliver(stripeRefundEvent('evt_fake_re_ch1', 'refund.created', stripeRefundObject(['id' => 're_3FakeCh1', 'payment_intent' => $pi, 'amount' => 3000])));

    expect($without)->toBe(0)
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and((int) stripeRefundJournal()[0]->amount_minor)->toBe(3000)
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('keeps only identifiers, amounts and codes of a refund event', function () {
    $refund = stripeRefundObject([
        'status' => 'requires_action', 'failure_reason' => 'declined', 'instructions_email' => STRIPE_FIN_PII_EMAIL,
        'next_action' => ['type' => 'display_details', 'display_details' => ['email_sent' => ['email_sent_to' => STRIPE_FIN_PII_EMAIL]]],
        'metadata' => ['afina_refund' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'afina_payment' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e11', 'note' => STRIPE_FIN_PII_NAME],
    ]);
    $body = stripeRefundEvent('evt_fake_re_min', 'refund.updated', $refund);
    $notification = (new StripeProvider($this->http))->verify(new WebhookRequest(
        stripeFinanceConnectionFor('test'), $body, ['stripe-signature' => stripeSignature($body, STRIPE_FAKE_WEBHOOK_SECRET)],
        new DateTimeImmutable(), new ScopedCredentials(static fn () => ['webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET, 'secret_key' => STRIPE_FAKE_SECRET_KEY]),
    ));
    $data = json_encode($notification->data);

    expect($notification)->toBeInstanceOf(VerifiedNotification::class)
        ->and($notification->data['refunds'][0])->toBe([
            'refund' => 're_3FakeRefund1', 'status' => 'requires_action', 'payment_intent' => 'pi_3FakeRefund813', 'charge' => 'ch_3FakeCharge1',
            'amount' => 4000, 'currency' => 'eur', 'refund_ref' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
            'payment_ref' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e11', 'reason' => 'declined',
        ])
        ->and($data)->not->toContain('example.invalid')
        ->and($data)->not->toContain(STRIPE_FIN_PII_NAME)
        ->and($data)->not->toContain('123456789012')
        ->and($this->http->requests)->toBe([])
        ->and((new StripeProvider())->normalize($notification)->isEmpty())->toBeTrue();
});

// Test/live and account

it('refuses a refund before sending when the key mode differs from the payment\'s environment', function () {
    [$pay] = stripeRefundCaptured();
    // The test connection now holds a live key by mistake.
    $connection = stripeFinanceConnectionFor('test');
    $this->app->make(ConnectionRepository::class)->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['secret_key' => 'sk_live_fake_0123456789abcdef']);
    $before = count($this->http->requests);

    $outcome = stripeRefund($pay, 4000);

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe('environment_mismatch')
        ->and(count($this->http->requests))->toBe($before);
});

it('refuses a refund at the provider level on a livemode, account or capture mismatch, without any request', function (array $over, string $code) {
    $result = (new StripeProvider($this->http))->refund(stripeRefundRequest($over));

    expect($result->status)->toBe(OutcomeStatus::REJECTED)
        ->and($result->errorCode)->toBe($code)
        ->and($this->http->requests)->toBe([]);
})->with([
    'live key, test payment' => [['secret' => 'sk_live_fake_0123456789abcdef'], 'environment_mismatch'],
    'test key, live payment' => [['env' => 'live', 'connection_env' => 'live'], 'environment_mismatch'],
    'live context on the test connection' => [['env' => 'live', 'secret' => 'sk_live_fake_0123456789abcdef'], 'environment_mismatch'],
    'another account' => [['account' => 'acct_fake_other'], 'account_mismatch'],
    'not a PaymentIntent' => [['capture' => 'ch_3FakeCharge1'], 'capture_not_refundable'],
    'no secret' => [['secret' => ''], 'missing_credentials'],
]);

it('asks Stripe to retry a Dashboard refund event while the connection holds a key of the other mode', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $connection = stripeFinanceConnectionFor('test');
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['secret_key' => 'sk_live_fake_0123456789abcdef', 'webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET . '_test']);
    $before = count($this->http->requests);
    $body = stripeRefundEvent('evt_fake_re_wrongkey', 'refund.created', stripeRefundObject(['id' => 're_3FakeDashKey', 'payment_intent' => $pi, 'amount' => 2500]));

    $refused = stripeDeliver($body);
    $receipts = DB::table('afina_finance_webhook_receipts')->count();
    $requests = count($this->http->requests);

    // Once the key is fixed, Stripe's retry links and records the refund.
    $repo->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['secret_key' => STRIPE_FAKE_SECRET_KEY, 'webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET . '_test']);
    $this->http->reply(['id' => $pi, 'object' => 'payment_intent', 'livemode' => false, 'status' => 'succeeded', 'metadata' => ['afina_payment_id' => $pay]]);
    $retried = stripeDeliver($body);

    expect($refused->status)->toBe(503)
        ->and($receipts)->toBe(1) // only the capture's
        ->and($requests)->toBe($before)
        ->and($retried->outcome)->toBe('accepted')
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundJournal()[0]->provider_fact_id)->toBe('re_3FakeDashKey');
});

it('quarantines a live Dashboard refund event delivered to the test connection without reading its PaymentIntent', function () {
    [, $pi] = stripeRefundCaptured();
    $before = count($this->http->requests);

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_live_dash', 'refund.created', stripeRefundObject(['payment_intent' => $pi]), ['livemode' => true]));

    expect($response->outcome)->toBe('quarantined')
        ->and(count($this->http->requests))->toBe($before)
        ->and(stripeRefundJournal())->toBe([]);
});

it('quarantines a live refund event delivered to the test connection', function () {
    [$pay, $pi] = stripeRefundCaptured();
    $refund = stripeRefundObject(['payment_intent' => $pi, 'metadata' => ['afina_refund' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'afina_payment' => $pay]]);

    $response = stripeDeliver(stripeRefundEvent('evt_fake_re_live', 'refund.created', $refund, ['livemode' => true]));

    expect($response->outcome)->toBe('quarantined')
        ->and(stripeRefundJournal())->toBe([]);
});
