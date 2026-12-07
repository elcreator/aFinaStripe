<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaStripe\StripeAmount;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_finance.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

function stripeSettled(): array
{
    return DB::table('afina_finance_webhook_receipts')->pluck('status')->unique()->values()->all();
}

/** A synthetic, documented-shape payment_intent.succeeded; the session copied afina_payment_id onto the PaymentIntent. */
function stripeIntentSucceeded(string $eventId, ?string $paymentUuid, array $over = []): string
{
    return stripeEvent($eventId, 'payment_intent.succeeded', $over + [
        'id' => 'pi_3FakeIntent1', 'object' => 'payment_intent', 'status' => 'succeeded', 'livemode' => false,
        'amount' => 12500, 'amount_received' => 12500, 'currency' => 'eur',
        'metadata' => $paymentUuid === null ? [] : ['afina_payment_id' => $paymentUuid, 'afina_operation' => 'f' . str_repeat('0', 31)],
        'receipt_email' => STRIPE_FIN_PII_EMAIL,
    ]);
}

it('captures from payment_intent.succeeded when the session event is lost', function () {
    [$pay, $cs] = stripeFinancePay();

    $response = stripeDeliver(stripeIntentSucceeded('evt_fake_i1', $pay));
    $row = stripeFinancePayment($pay);

    expect($response->outcome)->toBe('accepted')
        ->and(stripeSettled())->toBe(['done'])
        ->and($row->status)->toBe('captured')
        ->and($row->remote_payment_id)->toBe($cs)
        ->and(DB::table('afina_transactions')->value('provider_fact_id'))->toBe('pi_3FakeIntent1')
        ->and(stripeCaptures())->toHaveCount(1);
});

it('keeps one capture when payment_intent.succeeded arrives before the session event', function () {
    [$pay, $cs] = stripeFinancePay();

    stripeDeliver(stripeIntentSucceeded('evt_fake_i2', $pay));
    stripeDeliver(stripeSessionEvent('evt_fake_i3', 'checkout.session.completed', $cs, $pay));

    expect(stripeSettled())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(stripeCaptures())->toHaveCount(1)
        ->and((int) stripeFinancePayment($pay)->captured_minor)->toBe(12500);
});

it('ignores a payment_intent.succeeded that carries no aFina payment id', function () {
    [$pay] = stripeFinancePay();

    expect(stripeDeliver(stripeIntentSucceeded('evt_fake_i4', null))->outcome)->toBe('accepted')
        ->and(stripeSettled())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(stripeFinancePayment($pay)->status)->toBe('pending');
});

it('quarantines a payment_intent.succeeded whose payment id is not a payment of this connection', function () {
    stripeFinancePay();
    stripeDeliver(stripeIntentSucceeded('evt_fake_i5', '0192a4f0-0000-7000-8000-00000000dead'));

    expect(stripeSettled())->toBe(['quarantined'])
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('unknown_payment')
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('records one capture for a successful payment and ignores a re-sent event', function () {
    [$pay, $cs] = stripeFinancePay();
    $body = stripeSessionEvent('evt_fake_1', 'checkout.session.completed', $cs, $pay);

    $first = stripeDeliver($body);
    $again = stripeDeliver($body);
    $row = stripeFinancePayment($pay);
    $event = json_decode(stripeCaptures()[0]->payload, true);

    expect([$first->status, $first->outcome, $again->outcome])->toBe([200, 'accepted', 'duplicate'])
        ->and($row->status)->toBe('captured')->and((int) $row->captured_minor)->toBe(12500)
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(DB::table('afina_transactions')->value('provider_fact_id'))->toBe('pi_3FakeIntent1')
        ->and(stripeCaptures())->toHaveCount(1)
        ->and($event['provider_ref'] ?? null)->toBe('pi_3FakeIntent1')
        ->and($event['amount_minor'])->toBe(12500)->and($event['currency'])->toBe('EUR');
});

it('records no money for a declined card or an expired session, and fails the payment only on expiry', function () {
    [$pay, $cs] = stripeFinancePay();

    $declined = stripeDeliver(stripeEvent('evt_fake_d1', 'payment_intent.payment_failed', ['id' => 'pi_3FakeIntent1', 'object' => 'payment_intent',
        'status' => 'requires_payment_method', 'payment_method_types' => ['card'], 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'],
        'metadata' => ['afina_payment_id' => $pay, 'afina_operation' => 'f' . str_repeat('0', 31)]]));

    // A declined card leaves the Checkout Session open for another card.
    expect($declined->status)->toBe(200)
        ->and(stripeFinancePayment($pay)->status)->toBe('pending');

    $expired = stripeDeliver(stripeSessionEvent('evt_fake_d2', 'checkout.session.expired', $cs, $pay, ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null]));

    expect($expired->status)->toBe(200)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(stripeCaptures())->toBe([])
        ->and(stripeFinancePayment($pay)->status)->toBe('failed')
        ->and(DB::table('afina_events')->where('event_type', 'PaymentFailed')->count())->toBe(1)
        ->and(stripeSettled())->toBe(['done']);
});

it('captures once after a 3-D Secure step that only reported requires_action', function () {
    [$pay, $cs] = stripeFinancePay();
    stripeDeliver(stripeEvent('evt_fake_3a', 'payment_intent.requires_action', ['id' => 'pi_3FakeIntent1', 'object' => 'payment_intent', 'status' => 'requires_action']));

    expect(DB::table('afina_transactions')->count())->toBe(0);

    stripeDeliver(stripeSessionEvent('evt_fake_3b', 'checkout.session.completed', $cs, $pay));

    expect(stripeCaptures())->toHaveCount(1)->and(stripeFinancePayment($pay)->status)->toBe('captured');
});

it('waits for a delayed payment method and captures only on async success', function () {
    [$pay, $cs] = stripeFinancePay();
    stripeDeliver(stripeSessionEvent('evt_fake_l1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));

    expect(DB::table('afina_transactions')->count())->toBe(0)->and(stripeCaptures())->toBe([]);

    stripeDeliver(stripeSessionEvent('evt_fake_l2', 'checkout.session.async_payment_succeeded', $cs, $pay));
    stripeDeliver(stripeSessionEvent('evt_fake_l3', 'checkout.session.async_payment_failed', $cs, $pay, ['payment_status' => 'unpaid']));

    expect(stripeCaptures())->toHaveCount(1)->and(stripeFinancePayment($pay)->status)->toBe('captured');
});

it('keeps one capture when events arrive out of order', function () {
    [$pay, $cs] = stripeFinancePay();

    stripeDeliver(stripeSessionEvent('evt_fake_o1', 'checkout.session.async_payment_succeeded', $cs, $pay));
    // The older "completed but unpaid" notification arrives later and must not move status back.
    stripeDeliver(stripeSessionEvent('evt_fake_o2', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));

    expect(stripeCaptures())->toHaveCount(1)
        ->and(stripeFinancePayment($pay)->status)->toBe('captured')
        ->and(stripeSettled())->toBe(['done']);
});

it('dedups one capture delivered under different event ids and event types', function () {
    [$pay, $cs] = stripeFinancePay();
    $types = ['evt_fake_x1' => 'checkout.session.completed', 'evt_fake_x2' => 'checkout.session.completed', 'evt_fake_x3' => 'checkout.session.async_payment_succeeded'];

    foreach ($types as $id => $type) {
        expect(stripeDeliver(stripeSessionEvent($id, $type, $cs, $pay))->outcome)->toBe('accepted');
    }
    // A PaymentIntent event for the same payment adds no second fact.
    stripeDeliver(stripeIntentSucceeded('evt_fake_x4', $pay));

    expect(DB::table('afina_finance_webhook_receipts')->count())->toBe(4)
        ->and(stripeSettled())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(stripeCaptures())->toHaveCount(1)
        ->and((int) stripeFinancePayment($pay)->captured_minor)->toBe(12500);
});

it('never treats a refund as a payment', function () {
    [$pay, $cs] = stripeFinancePay();
    stripeDeliver(stripeEvent('evt_fake_r1', 'charge.refunded', ['id' => 'ch_3FakeCharge1', 'object' => 'charge', 'amount_refunded' => 12500, 'currency' => 'eur', 'metadata' => ['afina_payment_id' => $pay]]));

    expect(DB::table('afina_transactions')->count())->toBe(0)->and(stripeFinancePayment($pay)->status)->toBe('pending');
});

it('rejects forged, stale, missing and tampered signatures without a receipt', function () {
    [$pay, $cs] = stripeFinancePay();
    $body = stripeSessionEvent('evt_fake_s1', 'checkout.session.completed', $cs, $pay);
    $secret = STRIPE_FAKE_WEBHOOK_SECRET . '_test';

    $cases = [
        'forged' => ['Stripe-Signature' => stripeSignature($body, 'whsec_fake_other')],
        'stale' => ['Stripe-Signature' => stripeSignature($body, $secret, time() - 3600)],
        'future' => ['Stripe-Signature' => stripeSignature($body, $secret, time() + 3600)],
        'missing' => [],
        'garbage' => ['Stripe-Signature' => 'v1=abc'],
        'tampered' => ['Stripe-Signature' => stripeSignature($body . ' ', $secret)],
    ];

    foreach ($cases as $name => $headers) {
        expect(stripeDeliver($body, 'test', $headers)->status)->toBe(401, $name);
    }

    expect(DB::table('afina_finance_webhook_receipts')->count())->toBe(0)->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('does not call an unreadable signing secret a forgery, so the kernel answers 503', function () {
    $conn = stripeFinanceConnectionFor('test');
    $body = stripeEvent('evt_fake_k1', 'ping', ['id' => 'x']);
    $request = static fn (callable $creds) => new WebhookRequest(
        $conn, $body, ['stripe-signature' => stripeSignature($body, STRIPE_FAKE_WEBHOOK_SECRET)], Carbon::now()->toDateTimeImmutable(), new ScopedCredentials($creds),
    );

    $empty = fn () => (new StripeProvider())->verify($request(static fn () => []));
    $broken = fn () => (new StripeProvider())->verify($request(static fn () => throw new \RuntimeException('cannot decrypt')));

    expect($empty)->toThrow(\RuntimeException::class)->and($broken)->toThrow(\RuntimeException::class);

    try {
        $empty();
    } catch (\Throwable $e) {
        expect($e)->not->toBeInstanceOf(WebhookVerificationException::class);
    }
});

it('quarantines a validly signed event whose livemode or account does not match the connection', function () {
    [$pay, $cs] = stripeFinancePay();

    // Signed with the test connection's secret but claiming livemode, and a different account.
    $live = stripeDeliver(stripeSessionEvent('evt_fake_m1', 'checkout.session.completed', $cs, $pay, ['livemode' => true], ['livemode' => true]));
    $other = stripeDeliver(stripeSessionEvent('evt_fake_m2', 'checkout.session.completed', $cs, $pay, [], ['account' => 'acct_fake_other']));

    expect([$live->status, $live->outcome, $other->outcome])->toBe([200, 'quarantined', 'quarantined'])
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('last_error_code')->unique()->all())->toBe(['binding_mismatch'])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(stripeFinancePayment($pay)->status)->toBe('pending');
});

it('quarantines an unknown payment reference and an over-capture', function () {
    [$pay, $cs] = stripeFinancePay();

    stripeDeliver(stripeSessionEvent('evt_fake_q1', 'checkout.session.completed', $cs, '0192a4f0-0000-7000-8000-00000000dead'));
    stripeDeliver(stripeSessionEvent('evt_fake_q2', 'checkout.session.completed', $cs, $pay, ['amount_total' => 99999]));

    expect(DB::table('afina_finance_webhook_receipts')->pluck('status')->all())->toBe(['quarantined', 'quarantined'])
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('keeps customer personal data out of receipts, facts and events', function () {
    [$pay, $cs] = stripeFinancePay();
    $body = stripeSessionEvent('evt_fake_p1', 'checkout.session.completed', $cs, $pay);
    stripeDeliver($body);

    $receipt = DB::table('afina_finance_webhook_receipts')->first();
    $plain = $this->app->make(Crypt::class)->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id));
    $dump = json_encode([
        $plain,
        DB::table('afina_finance_webhook_receipts')->get()->all(),
        DB::table('afina_transactions')->get()->all(),
        DB::table('afina_events')->get()->all(),
        DB::table('afina_payments')->get()->all(),
    ]);

    expect($plain)->toContain('pi_3FakeIntent1')
        ->and($dump)->not->toContain('ana.novak')->not->toContain('Ana Novak')->not->toContain('Fake Street')
        ->and(stripeCaptures())->toHaveCount(1);
});

it('normalizes a verified notification into a capture keyed by the PaymentIntent', function () {
    $n = new VerifiedNotification('evt_fake_n1', 'checkout.session.completed', 'test', '', VerifiedNotification::hashBody('x'), [
        'session' => 'cs_test_N1', 'payment_intent' => 'pi_3N1', 'payment_ref' => 'ref-1', 'payment_status' => 'paid',
        'amount' => 5000, 'currency' => 'jpy', 'created' => 1796551140,
    ]);
    $fact = (new StripeProvider())->normalize($n)->facts[0];

    expect($fact->kind)->toBe(FactKind::CAPTURE)->and($fact->providerFactId)->toBe('pi_3N1')
        ->and($fact->remotePaymentId)->toBe('cs_test_N1')->and($fact->paymentRef)->toBe('ref-1')
        ->and($fact->money->amount_minor)->toBe(5000)->and($fact->money->currency)->toBe('JPY')
        ->and($fact->occurredAt)->toBe('2026-12-06T09:59:00.000Z');

    $intent = new VerifiedNotification('evt_fake_n2', 'payment_intent.succeeded', 'test', '', VerifiedNotification::hashBody('y'), [
        'payment_intent' => 'pi_3N1', 'payment_ref' => 'ref-1', 'amount' => 5000, 'currency' => 'jpy', 'created' => 1796551140,
    ]);
    $same = (new StripeProvider())->normalize($intent)->facts[0];

    expect($same->providerFactId)->toBe($fact->providerFactId)
        ->and($same->remotePaymentId)->toBe('pi_3N1')->and($same->paymentRef)->toBe('ref-1')
        ->and($same->money->amount_minor)->toBe(5000);
});

it('reads amounts back from Stripe units, zero-decimal included', function () {
    expect(StripeAmount::fromStripe(1999, 'eur')->amount_minor)->toBe(1999)
        ->and(StripeAmount::fromStripe(500, 'JPY')->amount_minor)->toBe(500)
        ->and(StripeAmount::fromStripe(12300, 'ISK')->amount_minor)->toBe(123)
        ->and(StripeAmount::fromStripe(12350, 'ISK'))->toBeNull()
        ->and(StripeAmount::fromStripe(0, 'EUR'))->toBeNull()
        ->and(StripeAmount::fromStripe(100, 'XXX'))->toBeNull();
});
