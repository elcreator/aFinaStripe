<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_payment_state.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
    $this->http = stripeFinanceHttp();
    $this->provider = $this->app->make(StripeProvider::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Queues what Stripe answers to the lookup of a payment in the state $kind. */
function statusReplies(string $kind, string $session, string $payment, string $method): void
{
    $http = stripeFinanceHttp();
    $over = ['allowed_payment_method_types' => [$method]];

    match ($kind) {
        'capture' => $http->reply(stripeStateSession($session, $payment, 'complete', $over))->reply(stripeStateIntent('succeeded', $method)),
        'pending' => $http->reply(stripeStateSession($session, $payment, 'complete', $over + ['payment_status' => 'unpaid']))->reply(stripeStateIntent('processing', $method)),
        'failure' => $http->reply(stripeStateSession($session, $payment, 'complete', $over + ['payment_status' => 'unpaid']))->reply(stripeStateIntent('requires_payment_method', $method)),
        'expired' => $http->reply(stripeStateSession($session, $payment, 'expired', $over)),
    };
}

dataset('states', [
    'card capture' => ['capture', 'card', FactKind::CAPTURE],
    'SEPA processing' => ['pending', 'sepa_debit', FactKind::PENDING],
    'expired' => ['expired', 'card', FactKind::EXPIRED],
    'SEPA failure' => ['failure', 'sepa_debit', FactKind::FAILURE],
]);

it('gives the fact the webhook of the same state gives', function (string $kind, string $method, FactKind $expected) {
    [$pay, $cs] = stripeFinancePay('1001', 12500, $method);
    statusReplies($kind, $cs, $pay, $method);

    $facts = $this->provider->paymentStatus(stripeStateRequest($pay))->facts;
    $type = ['capture' => 'checkout.session.completed', 'pending' => 'checkout.session.completed', 'expired' => 'checkout.session.expired',
        'failure' => 'checkout.session.async_payment_failed'][$kind];
    $webhook = $this->provider->normalize(new VerifiedNotification('evt_fake_1', $type, 'test', '', VerifiedNotification::hashBody('x'), [
        'session' => $cs, 'mode' => 'payment', 'payment_ref' => $pay, 'payment_status' => $kind === 'capture' ? 'paid' : 'unpaid', 'amount' => 12500, 'currency' => 'eur',
        'method' => $method, 'created' => 1] + ($kind === 'expired' ? [] : ['payment_intent' => STRIPE_STATE_INTENT])))->facts;
    $same = static fn ($f) => array_diff_key($f->toArray(), ['occurred_at' => 0, 'reason' => 0]);

    expect($facts)->toHaveCount(1)
        ->and($facts[0]->kind)->toBe($expected)
        ->and($same($facts[0]))->toBe($same($webhook[0]))
        ->and($facts[0]->reason)->toBe($kind === 'failure' ? 'insufficient_funds' : '')
        ->and(json_encode($facts[0]->toArray()))->not->toContain(STRIPE_FIN_PII_NAME);
})->with('states');

it('records a state once, whichever of its webhook and lookup comes first', function (string $kind, string $method) {
    [$first, $cs1] = stripeFinancePay('1011', 12500, $method);
    expect(stripeStateNotify($kind, $cs1, $first, $method))->toBe('accepted');
    statusReplies($kind, $cs1, $first, $method);
    stripeStatePoll();
    // A final state is not asked about; the pending one changes nothing the second time.
    expect($this->http->pending())->toBe($kind === 'pending' ? 0 : ($kind === 'expired' ? 1 : 2));

    $this->http = new FakeStripeHttp();
    (new ReflectionProperty(StripeProvider::class, 'http'))->setValue($this->provider, $this->http);
    [$second, $cs2] = stripeFinancePay('1012', 12500, $method);

    if ($kind === 'capture') {
        DB::table('afina_transactions')->update(['provider_fact_id' => 'pi_3FakeOther']); // the fixture's one intent id
    }

    DB::table('afina_payments')->where('uuid', $first)->update(['poll_next_at' => '2027-12-31 00:00:00']);
    statusReplies($kind, $cs2, $second, $method);
    expect(stripeStatePoll())->toBe(1)
        ->and(stripeStateNotify($kind, $cs2, $second, $method))->toBe('accepted');

    foreach ([$first, $second] as $pay) {
        $row = stripeFinancePayment($pay);
        expect($row->status)->toBe(['capture' => PaymentStatus::CAPTURED, 'pending' => PaymentStatus::PENDING][$kind] ?? PaymentStatus::FAILED)
            ->and(DB::table('afina_transactions')->where('payment_id', $row->id)->count())->toBe($kind === 'capture' ? 1 : 0)
            ->and(array_filter(stripeStateFailures(), static fn ($e) => $e['payment_id'] === $pay))->toHaveCount(in_array($kind, ['expired', 'failure'], true) ? 1 : 0);
    }

    expect(stripeCaptures())->toHaveCount($kind === 'capture' ? 2 : 0);
})->with('states');

it('takes the time of a card capture from its charge and of an expiry from expires_at once it is past', function () {
    [$pay, $cs] = stripeFinancePay();
    $request = stripeStateRequest($pay);
    $past = Carbon::parse('2026-12-05 08:00:00')->getTimestamp();
    $this->http->reply(stripeStateSession($cs, $pay, 'complete'))->reply(stripeStateIntent())
        ->reply(stripeStateSession($cs, $pay, 'expired', ['expires_at' => $past]))
        ->reply(stripeStateSession($cs, $pay, 'expired'));

    expect($this->provider->paymentStatus($request)->facts[0]->occurredAt)->toBe('2026-12-06T09:30:00.000Z')
        ->and($this->provider->paymentStatus($request)->facts[0]->occurredAt)->toBe('2026-12-05T08:00:00.000Z')
        ->and($this->provider->paymentStatus($request)->facts[0]->occurredAt)->toBe('2026-12-06T10:00:00.000Z')
        ->and($this->http->requests[2]['params'])->toBe(['expand' => ['latest_charge']]);
});

it('leaves a paid SEPA debit to its webhook, since Stripe does not say when it succeeded', function (string $paymentStatus) {
    [$pay, $cs] = stripeFinancePay('1020', 12500, 'sepa_debit');
    $this->http->reply(stripeStateSession($cs, $pay, 'complete', ['allowed_payment_method_types' => ['sepa_debit'], 'payment_status' => $paymentStatus]))
        ->reply(stripeStateIntent('succeeded', 'sepa_debit'));

    expect($this->provider->paymentStatus(stripeStateRequest($pay))->facts)->toBe([]);
})->with(['paid', 'unpaid when the session was read']);

it('proves nothing from an answer that is not final or not this payment', function (array $session, ?array $intent) {
    [$pay, $cs] = stripeFinancePay();
    $status = $session['status'] ?? 'complete';
    $this->http->reply(stripeStateSession($cs, $pay, $status, $session));
    $intent === null ?: $this->http->reply(stripeStateIntent(...$intent));

    expect($this->provider->paymentStatus(stripeStateRequest($pay))->facts)->toBe([])
        ->and($this->http->pending())->toBe(0)
        ->and(stripeStateRequests())->toBe($intent === null ? ['GET session'] : ['GET session', 'GET intent']);
})->with([
    'open session' => [['status' => 'open'], null],
    'declined card in an open session' => [['status' => 'open', 'payment_intent' => STRIPE_STATE_INTENT], null],
    'subscription checkout' => [['mode' => 'subscription', 'subscription' => 'sub_1'], null],
    'metadata of another payment' => [['metadata' => ['afina_payment_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4eff']], null],
    'session of nobody' => [['metadata' => [], 'client_reference_id' => null], null],
    'another session' => [['id' => 'cs_test_Another'], null],
    'live session' => [['livemode' => true], null],
    'nothing to pay' => [['payment_status' => 'no_payment_required', 'payment_intent' => null], null],
    'unknown session status' => [['status' => 'paused'], null],
    'live intent' => [[], ['succeeded', 'card', ['livemode' => true]]],
    'intent not succeeded' => [[], ['requires_capture']],
    'charge missing' => [[], ['succeeded', 'card', ['latest_charge' => null]]],
    'charge without a time' => [[], ['succeeded', 'card', [], ['created' => null]]],
    'amount missing' => [['amount_total' => null], ['succeeded']],
    'card refused after completion' => [['payment_status' => 'unpaid'], ['requires_payment_method']],
]);

it('asks Stripe nothing for a payment this key cannot reach', function (array $row, string $environment, ?string $account, string $secret) {
    [$pay] = stripeFinancePay();
    $connection = stripeFinanceConnectionFor('test');
    $context = new ExecutionContext($environment, $connection->id(), $account ?? $connection->accountKey(), STRIPE_FIN_CORRELATION);

    expect($this->provider->paymentStatus(stripeStateRequest($pay, $row, $context, $secret))->facts)->toBe([])
        ->and(stripeStateRequests())->toBe([]);
})->with([
    'invoice payment' => [['remote_payment_id' => 'pi_3Invoice'], 'test', null, STRIPE_FAKE_SECRET_KEY],
    'no remote id' => [['remote_payment_id' => null], 'test', null, STRIPE_FAKE_SECRET_KEY],
    'path in the remote id' => [['remote_payment_id' => 'cs_test_a/../b'], 'test', null, STRIPE_FAKE_SECRET_KEY],
    'key of the other mode' => [[], 'test', null, 'sk_' . 'live_fake_0123456789abcdef'],
    'live payment' => [[], 'live', null, STRIPE_FAKE_SECRET_KEY],
    'other account' => [[], 'test', 'acct_other', STRIPE_FAKE_SECRET_KEY],
    'other connection' => [['connection_id' => '0192a4f0-0000-7000-8000-0000000000bb'], 'test', null, STRIPE_FAKE_SECRET_KEY],
    'no key' => [[], 'test', null, ''],
]);

it('takes a 404 for no proof', function () {
    [$pay] = stripeFinancePay();
    $this->http->reply(stripeError('invalid_request_error', 'No such checkout.session', 'resource_missing'), 404);

    expect($this->provider->paymentStatus(stripeStateRequest($pay))->facts)->toBe([]);
});

it('throws a code without the key when Stripe cannot be asked', function (?int $status, string $code) {
    [$pay] = stripeFinancePay();
    $status === null ? $this->http->timeout('timeout with ' . STRIPE_FAKE_SECRET_KEY)
        : $this->http->reply(stripeError('api_error', 'Refused: ' . STRIPE_FAKE_SECRET_KEY), $status);

    try {
        $this->provider->paymentStatus(stripeStateRequest($pay));
        $this->fail('The lookup did not throw.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Stripe did not report the status of a payment: ' . $code)->and($e->getPrevious())->toBeNull();
    }
})->with([[null, 'connection_error'], [429, 'stripe_retryable'], [500, 'stripe_retryable'], [403, 'permission_missing'], [401, 'key_refused']]);

it('asks about a processing debit ever more rarely and changes it once', function () {
    [$pay, $cs] = stripeFinancePay('1030', 12500, 'sepa_debit');
    statusReplies('pending', $cs, $pay, 'sepa_debit');
    statusReplies('pending', $cs, $pay, 'sepa_debit');
    statusReplies('pending', $cs, $pay, 'sepa_debit');

    expect([stripeStatePoll(), stripeStatePoll(), stripeStatePoll()])->toBe([1, 0, 0])
        ->and(stripeFinancePayment($pay)->pending_stage)->toBe(PaymentStatus::PROCESSING)
        ->and((int) stripeFinancePayment($pay)->poll_attempts)->toBe(2);
});

it('settles an old payment whose session expired long ago by the scheduled lookup', function () {
    [$pay, $cs] = stripeFinancePay();
    Carbon::setTestNow('2027-02-01 10:00:00');
    $this->http->reply(stripeStateSession($cs, $pay, 'expired', ['expires_at' => Carbon::parse('2026-12-07 10:00:00')->getTimestamp()]));

    expect(stripeStatePoll())->toBe(1)
        ->and(stripeFinancePayment($pay))->toMatchArray(['status' => PaymentStatus::FAILED, 'failure_fact_id' => 'expired:' . $cs, 'failed_at' => '2026-12-07 10:00:00.000'])
        ->and(stripeStatePoll())->toBe(0)
        ->and(stripeStateFailures())->toHaveCount(1);
});

it('replaces an expired session when the customer pays again, and keeps an open one', function () {
    [$pay, $cs] = stripeFinancePay('1040');
    Carbon::setTestNow(Carbon::now()->addMinutes(20));
    $this->http->reply(stripeStateSession($cs, $pay, 'open'));
    $kept = stripeFinanceOpen('1040');
    Carbon::setTestNow(Carbon::now()->addDay());
    $this->http->reply(stripeStateSession($cs, $pay, 'expired'))->reply(stripeSession(['id' => 'cs_test_Next']));
    $next = stripeFinanceOpen('1040');

    expect($kept->paymentId)->toBe($pay)
        ->and($next->paymentId)->not->toBe($pay)
        ->and($next->result?->remotePaymentId)->toBe('cs_test_Next')
        ->and(stripeFinancePayment($pay)->status)->toBe(PaymentStatus::FAILED);
});
