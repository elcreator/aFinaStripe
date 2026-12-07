<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_finance.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Synthetic checkout.session.expired of an abandoned card Checkout (documented shape, not recorded from Stripe). */
function stripeExpired(string $eventId, string $session, string $paymentUuid): string
{
    return stripeSessionEvent($eventId, 'checkout.session.expired', $session, $paymentUuid, ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null]);
}

/** Synthetic payment_intent.payment_failed (documented shape); $method is the PaymentIntent's only method type. */
function stripeIntentFailed(string $eventId, ?string $paymentUuid, string $method): string
{
    return stripeEvent($eventId, 'payment_intent.payment_failed', [
        'id' => 'pi_3FakeIntent9', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'livemode' => false,
        'amount' => 12500, 'currency' => 'eur', 'payment_method_types' => [$method],
        'last_payment_error' => ['code' => 'Card Declined!', 'decline_code' => 'generic_decline', 'message' => 'Declined for ' . STRIPE_FIN_PII_NAME,
            'payment_method' => ['billing_details' => ['email' => STRIPE_FIN_PII_EMAIL]]],
        'metadata' => $paymentUuid === null ? [] : ['afina_payment_id' => $paymentUuid, 'afina_operation' => 'f' . str_repeat('0', 31)],
    ]);
}

function stripeFailures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentFailed')->get()->map(static fn ($e) => json_decode($e->payload, true))->all();
}

it('fails a pending payment on checkout.session.expired with one PaymentFailed, whatever repeats it', function () {
    [$pay, $cs] = stripeFinancePay();
    $expired = stripeExpired('evt_fake_x1', $cs, $pay);

    $outcomes = [
        stripeDeliver($expired)->outcome,
        stripeDeliver($expired)->outcome,
        stripeDeliver(stripeExpired('evt_fake_x2', $cs, $pay))->outcome,
        stripeDeliver(stripeSessionEvent('evt_fake_x3', 'checkout.session.async_payment_failed', $cs, $pay, ['payment_status' => 'unpaid']))->outcome,
    ];
    $row = stripeFinancePayment($pay);

    expect($outcomes)->toBe(['accepted', 'duplicate', 'accepted', 'accepted'])
        ->and([$row->status, $row->failure_code, $row->failure_fact_id, $row->failed_at])
        ->toBe([PaymentStatus::FAILED, 'expired', 'expired:' . $cs, '2026-12-06 09:59:00.000'])
        ->and(stripeFailures())->toEqual([[
            'payment_id' => $pay, 'status' => 'failed', 'outcome' => 'expired', 'reason' => 'expired', 'provider' => 'stripe',
            'provider_ref' => 'expired:' . $cs, 'amount_minor' => 12500, 'currency' => 'EUR', 'failed_at' => '2026-12-06T09:59:00.000Z',
            'ledger_kind' => 'final', 'method_code' => 'card', 'environment' => 'test',
            'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813']], 'fees' => [],
        ]])
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('changes nothing when a captured or an unknown payment expires', function () {
    [$paid, $cs] = stripeFinancePay('820');
    stripeDeliver(stripeSessionEvent('evt_fake_c1', 'checkout.session.completed', $cs, $paid));
    stripeFinanceHttp()->timeout();
    $unknown = stripeFinanceOpen('821');

    $outcomes = [
        stripeDeliver(stripeExpired('evt_fake_c2', $cs, $paid))->outcome,
        stripeDeliver(stripeExpired('evt_fake_c3', 'cs_test_Unknown1', $unknown->paymentId))->outcome,
    ];

    expect($outcomes)->toBe(['accepted', 'accepted'])
        ->and(stripeFinancePayment($paid)->status)->toBe(PaymentStatus::CAPTURED)
        ->and(stripeFinancePayment($unknown->paymentId)->status)->toBe(PaymentStatus::UNKNOWN)
        ->and(stripeFinancePayment($unknown->paymentId)->failure_code)->toBeNull()
        ->and(stripeFailures())->toBe([]);
});

it('opens a new Checkout Session under a new attempt key once the first one expired', function () {
    [$first, $cs] = stripeFinancePay('830');
    stripeDeliver(stripeExpired('evt_fake_a1', $cs, $first));
    [$second, $cs2] = stripeFinancePay('830');
    $http = stripeFinanceHttp();
    $key = stripeFinancePayment($first)->create_operation_key;

    expect($second)->not->toBe($first)
        ->and($cs2)->not->toBe($cs)
        ->and(stripeFinancePayment($second))->toMatchArray(['status' => PaymentStatus::PENDING, 'remote_payment_id' => $cs2, 'create_operation_key' => $key . ':attempt-2'])
        ->and($http->requests)->toHaveCount(2)
        ->and($http->header(1, 'Idempotency-Key'))->toBe(\Elcreator\aFinaStripe\StripeProvider::stripeIdempotencyKey($key . ':attempt-2'))
        ->and($http->header(1, 'Idempotency-Key'))->not->toBe($http->header(0, 'Idempotency-Key'))
        ->and($http->requests[1]['params']['metadata']['afina_payment_id'])->toBe($second);
});

it('never locks an order with abandoned Checkouts: six expired sessions, then a seventh opens', function () {
    foreach (range(1, 6) as $n) {
        [$pay, $cs] = stripeFinancePay('850');
        stripeDeliver(stripeExpired('evt_fake_l' . $n, $cs, $pay));
    }

    [$open] = stripeFinancePay('850');

    expect(stripeFinancePayment($open)->status)->toBe(PaymentStatus::PENDING)
        ->and(DB::table('afina_payments')->where('failure_outcome', 'expired')->count())->toBe(6)
        ->and(stripeFailures())->toHaveCount(6);
});

it('takes a failed PaymentIntent only for a delayed method and only when it carries an aFina payment id', function () {
    [$card] = stripeFinancePay('840');
    [$sepa] = stripeFinancePay('841', 12500, 'sepa_debit');

    stripeDeliver(stripeIntentFailed('evt_fake_p1', $card, 'card'));
    stripeDeliver(stripeIntentFailed('evt_fake_p2', null, 'sepa_debit'));
    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_fake_p1')->first();
    $plain = $this->app->make(Crypt::class)->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id));

    expect(stripeFinancePayment($card)->status)->toBe(PaymentStatus::PENDING)
        ->and(stripeFinancePayment($sepa)->status)->toBe(PaymentStatus::PENDING)
        ->and(stripeFailures())->toBe([])
        // Only the code survives verification; an invalid code falls back to the next one.
        ->and(json_decode($plain, true)['data']['reason'])->toBe('generic_decline')
        ->and($plain)->not->toContain('ana.novak')->not->toContain('Ana Novak')->not->toContain('Declined for');

    stripeDeliver(stripeIntentFailed('evt_fake_p3', $sepa, 'sepa_debit'));

    expect(stripeFinancePayment($sepa))->toMatchArray(['status' => PaymentStatus::FAILED, 'failure_code' => 'generic_decline', 'failure_fact_id' => 'failure:pi_3FakeIntent9'])
        ->and(array_column(stripeFailures(), 'outcome'))->toBe(['failure']);
});
