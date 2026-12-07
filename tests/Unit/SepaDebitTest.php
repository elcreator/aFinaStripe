<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_finance.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Synthetic SEPA Direct Debit Checkout Session event (documented shape, not recorded from Stripe). */
function sepaSessionEvent(string $eventId, string $type, string $session, string $paymentUuid, array $over = []): string
{
    return stripeSessionEvent($eventId, $type, $session, $paymentUuid, $over + ['allowed_payment_method_types' => ['sepa_debit'], 'payment_method_types' => ['sepa_debit']]);
}

/** Synthetic payment_intent.succeeded of a SEPA Direct Debit PaymentIntent (documented shape). */
function sepaIntentSucceeded(string $eventId, string $paymentUuid): string
{
    return stripeEvent($eventId, 'payment_intent.succeeded', [
        'id' => 'pi_3FakeIntent1', 'object' => 'payment_intent', 'status' => 'succeeded', 'livemode' => false,
        'amount' => 12500, 'amount_received' => 12500, 'currency' => 'eur', 'payment_method_types' => ['sepa_debit'],
        'metadata' => ['afina_payment_id' => $paymentUuid, 'afina_operation' => 'f' . str_repeat('0', 31)],
    ]);
}

function sepaSettled(): array
{
    return DB::table('afina_finance_webhook_receipts')->pluck('status')->unique()->values()->all();
}

it('opens a SEPA Direct Debit Checkout Session through the kernel', function () {
    [$pay, $cs] = stripeFinancePay('901', 12500, 'sepa_debit');
    $row = stripeFinancePayment($pay);

    expect(stripeFinanceHttp()->requests[0]['params']['allowed_payment_method_types'])->toBe(['sepa_debit'])
        ->and($row->method_code)->toBe('sepa_debit')
        ->and($row->status)->toBe(PaymentStatus::PENDING)
        ->and($row->remote_payment_id)->toBe($cs);
});

it('keeps a completed but unpaid SEPA session processing, without a capture', function () {
    [$pay, $cs] = stripeFinancePay('902', 12500, 'sepa_debit');

    $response = stripeDeliver(sepaSessionEvent('evt_fake_sepa_c1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));

    expect($response->outcome)->toBe('accepted')
        ->and(sepaSettled())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(stripeCaptures())->toBe([])
        ->and(stripeFinancePayment($pay)->status)->toBe(PaymentStatus::PENDING);
});

it('captures once on async_payment_succeeded, with the sepa_debit method code', function () {
    [$pay, $cs] = stripeFinancePay('903', 12500, 'sepa_debit');
    stripeDeliver(sepaSessionEvent('evt_fake_sepa_s1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));
    stripeDeliver(sepaSessionEvent('evt_fake_sepa_s2', 'checkout.session.async_payment_succeeded', $cs, $pay));

    $row = stripeFinancePayment($pay);
    $event = json_decode(stripeCaptures()[0]->payload, true);

    expect(stripeCaptures())->toHaveCount(1)
        ->and($row->status)->toBe(PaymentStatus::CAPTURED)->and((int) $row->captured_minor)->toBe(12500)
        ->and(json_decode(DB::table('afina_transactions')->value('metadata'), true))->toBe(['method_code' => 'sepa_debit'])
        ->and(json_encode($event))->toContain('"method_code":"sepa_debit"')
        ->and(DB::table('afina_transactions')->value('provider_fact_id'))->toBe('pi_3FakeIntent1');
});

it('adds no capture for a repeated success or the PaymentIntent event of the same SEPA payment', function () {
    [$pay, $cs] = stripeFinancePay('904', 12500, 'sepa_debit');
    $success = sepaSessionEvent('evt_fake_sepa_r1', 'checkout.session.async_payment_succeeded', $cs, $pay);

    $outcomes = [
        stripeDeliver($success)->outcome,
        stripeDeliver($success)->outcome,
        stripeDeliver(sepaSessionEvent('evt_fake_sepa_r2', 'checkout.session.async_payment_succeeded', $cs, $pay))->outcome,
        stripeDeliver(sepaIntentSucceeded('evt_fake_sepa_r3', $pay))->outcome,
    ];

    expect($outcomes)->toBe(['accepted', 'duplicate', 'accepted', 'accepted'])
        ->and(sepaSettled())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(stripeCaptures())->toHaveCount(1)
        ->and((int) stripeFinancePayment($pay)->captured_minor)->toBe(12500);
});

/** Synthetic payment_intent.payment_failed of a bounced SEPA debit (documented shape, not recorded from Stripe). */
function sepaIntentFailed(string $eventId, string $paymentUuid): string
{
    return stripeEvent($eventId, 'payment_intent.payment_failed', [
        'id' => 'pi_3FakeIntent1', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'livemode' => false,
        'amount' => 12500, 'amount_received' => 0, 'currency' => 'eur', 'payment_method_types' => ['sepa_debit'],
        'last_payment_error' => ['type' => 'card_error', 'code' => 'insufficient_funds', 'message' => 'The debit of Ana Novak bounced.',
            'payment_method' => ['type' => 'sepa_debit', 'billing_details' => ['email' => STRIPE_FIN_PII_EMAIL, 'name' => STRIPE_FIN_PII_NAME]]],
        'metadata' => ['afina_payment_id' => $paymentUuid, 'afina_operation' => 'f' . str_repeat('0', 31)],
    ]);
}

it('fails a bounced SEPA debit once, whichever of its two failure events comes first', function (bool $sessionFirst) {
    [$pay, $cs] = stripeFinancePay('905', 12500, 'sepa_debit');
    stripeDeliver(sepaSessionEvent('evt_fake_sepa_f1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));
    $session = sepaSessionEvent('evt_fake_sepa_f2', 'checkout.session.async_payment_failed', $cs, $pay, ['payment_status' => 'unpaid']);
    $intent = sepaIntentFailed('evt_fake_sepa_f3', $pay);
    $outcomes = array_map(static fn (string $body) => stripeDeliver($body)->outcome, $sessionFirst ? [$session, $intent] : [$intent, $session]);

    $row = stripeFinancePayment($pay);
    $failures = DB::table('afina_events')->where('event_type', 'PaymentFailed')->get();
    $event = json_decode($failures[0]->payload, true);
    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_fake_sepa_f3')->first();
    $plain = json_decode($this->app->make(Crypt::class)->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id)), true);

    expect($outcomes)->toBe(['accepted', 'accepted'])
        ->and(sepaSettled())->toBe(['done'])
        ->and($row->status)->toBe(PaymentStatus::FAILED)
        ->and($row->failure_fact_id)->toBe($sessionFirst ? 'failure:' . $cs : 'failure:pi_3FakeIntent1')
        ->and($row->failure_code)->toBe($sessionFirst ? 'payment_failed' : 'insufficient_funds')
        ->and($failures)->toHaveCount(1)
        ->and($event)->toMatchArray(['payment_id' => $pay, 'status' => 'failed', 'outcome' => 'failure', 'provider' => 'stripe',
            'method_code' => 'sepa_debit', 'amount_minor' => 12500, 'currency' => 'EUR'])
        ->and($plain['data'])->toBe(['payment_intent' => 'pi_3FakeIntent1', 'payment_ref' => $pay, 'method' => 'sepa_debit',
            'reason' => 'insufficient_funds', 'created' => Carbon::now()->getTimestamp() - 60])
        ->and(json_encode([$plain, DB::table('afina_events')->get()->all()]))->not->toContain('ana.novak')->not->toContain('Ana Novak')
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(stripeCaptures())->toBe([]);
})->with([
    'session event first' => [true],
    'PaymentIntent event first' => [false],
]);

it('refuses SEPA Direct Debit outside euro before storing a payment or calling Stripe', function () {
    $manifest = StripeProvider::manifestDefinition();

    expect(fn () => stripeFinanceOpen('906', 12500, 'sepa_debit', 'USD'))->toThrow(FinanceException::class, 'does not support USD')
        ->and($manifest->methodCurrencies)->toBe(StripeProvider::METHODS)
        ->and($manifest->supportsCurrency('sepa_debit', 'EUR'))->toBeTrue()
        ->and($manifest->supportsCurrency('sepa_debit', 'CZK'))->toBeFalse()
        ->and($manifest->supportsCurrency('card', 'CZK'))->toBeTrue()
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(stripeFinanceHttp()->requests)->toBe([]);
});

it('returns the same payment and redirect when the payer presses pay again while the debit is processing', function () {
    [$pay, $cs] = stripeFinancePay('907', 12500, 'sepa_debit');
    stripeDeliver(sepaSessionEvent('evt_fake_sepa_p1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));

    $again = stripeFinanceOpen('907', 12500, 'sepa_debit');

    expect($again->paymentId)->toBe($pay)
        ->and($again->result?->remotePaymentId)->toBe($cs)
        ->and($again->result?->redirectUrl)->toBe('https://checkout.stripe.com/c/pay/' . $cs)
        ->and($again->status)->toBe(PaymentStatus::PENDING)
        ->and(array_filter(stripeFinanceHttp()->requests, fn ($r) => $r['method'] === 'post'))->toHaveCount(1)
        ->and(stripeCaptures())->toBe([]);
});

it('normalizes SEPA facts with their method code and the failures to failure facts', function () {
    $data = ['session' => 'cs_test_S1', 'payment_intent' => 'pi_3S1', 'payment_ref' => 'ref-1', 'amount' => 5000, 'currency' => 'eur', 'method' => 'sepa_debit', 'created' => 1796551140];
    $notification = static fn (string $type, array $over = []) => new VerifiedNotification('evt_fake_' . md5($type), $type, 'test', '', VerifiedNotification::hashBody($type), $over + $data);
    $provider = new StripeProvider();

    $pending = $provider->normalize($notification('checkout.session.completed', ['payment_status' => 'unpaid']))->facts;
    $capture = $provider->normalize($notification('checkout.session.async_payment_succeeded', ['payment_status' => 'paid']))->facts;
    $failed = $provider->normalize($notification('checkout.session.async_payment_failed', ['payment_status' => 'unpaid']))->facts;
    $bounced = $provider->normalize($notification('payment_intent.payment_failed', ['reason' => 'insufficient_funds']))->facts;
    $unknown = $provider->normalize($notification('checkout.session.async_payment_succeeded', ['payment_status' => 'paid', 'method' => 'ideal']))->facts;

    expect($pending[0]->kind)->toBe(FactKind::PENDING)->and($pending[0]->methodCode)->toBe('sepa_debit')
        ->and($capture[0]->kind)->toBe(FactKind::CAPTURE)->and($capture[0]->methodCode)->toBe('sepa_debit')
        ->and($capture[0]->money->amount_minor)->toBe(5000)
        ->and([$failed[0]->kind, $failed[0]->providerFactId, $failed[0]->remotePaymentId, $failed[0]->paymentRef, $failed[0]->money, $failed[0]->reason, $failed[0]->methodCode])
        ->toBe([FactKind::FAILURE, 'failure:cs_test_S1', 'cs_test_S1', 'ref-1', null, '', 'sepa_debit'])
        ->and([$bounced[0]->kind, $bounced[0]->providerFactId, $bounced[0]->remotePaymentId, $bounced[0]->reason, $bounced[0]->occurredAt])
        ->toBe([FactKind::FAILURE, 'failure:pi_3S1', 'pi_3S1', 'insufficient_funds', '2026-12-06T09:59:00.000Z'])
        // An unknown method is left empty so Finance keeps the payment's own method code.
        ->and($unknown[0]->methodCode)->toBe('');
});

it('round-trips sepa_debit through the sCommerce method identifier', function () {
    $publicId = '0192a4f0-0000-7000-8000-0000000000aa';
    $identifier = CheckoutPayments::identifier($publicId, 'sepa_debit');

    expect(CheckoutPayments::parse($identifier))->toBe([$publicId, 'sepa_debit']);
});
