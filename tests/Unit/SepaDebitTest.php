<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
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

it('records a failed SEPA debit as a verified receipt without a capture or event', function () {
    [$pay, $cs] = stripeFinancePay('905', 12500, 'sepa_debit');
    stripeDeliver(sepaSessionEvent('evt_fake_sepa_f1', 'checkout.session.completed', $cs, $pay, ['payment_status' => 'unpaid']));
    $failed = stripeDeliver(sepaSessionEvent('evt_fake_sepa_f2', 'checkout.session.async_payment_failed', $cs, $pay, ['payment_status' => 'unpaid']));

    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_fake_sepa_f2')->first();
    $plain = json_decode($this->app->make(Crypt::class)->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id)), true);

    expect($failed->outcome)->toBe('accepted')
        ->and($receipt->status)->toBe('done')
        ->and($receipt->event_type)->toBe('checkout.session.async_payment_failed')
        ->and($plain['data'])->toMatchArray(['session' => $cs, 'payment_intent' => 'pi_3FakeIntent1', 'payment_ref' => $pay, 'payment_status' => 'unpaid', 'method' => 'sepa_debit'])
        ->and(json_encode($plain))->not->toContain('ana.novak')->not->toContain('Ana Novak')
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(DB::table('afina_events')->count())->toBe(0)
        // Finance has no failure fact kind yet, and its status ranks never move pending back to failed.
        ->and(stripeFinancePayment($pay)->status)->toBe(PaymentStatus::PENDING);
});

it('refuses SEPA Direct Debit outside euro before calling Stripe', function () {
    $initiated = stripeFinanceOpen('906', 12500, 'sepa_debit', 'USD');

    expect($initiated->status)->toBe(PaymentStatus::FAILED)
        ->and($initiated->operation->error)->toEndWith('currency_not_supported')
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

it('normalizes SEPA facts with their method code and the failure to no fact', function () {
    $data = ['session' => 'cs_test_S1', 'payment_intent' => 'pi_3S1', 'payment_ref' => 'ref-1', 'amount' => 5000, 'currency' => 'eur', 'method' => 'sepa_debit', 'created' => 1796551140];
    $notification = static fn (string $type, array $over = []) => new VerifiedNotification('evt_fake_' . md5($type), $type, 'test', '', VerifiedNotification::hashBody($type), $over + $data);
    $provider = new StripeProvider();

    $pending = $provider->normalize($notification('checkout.session.completed', ['payment_status' => 'unpaid']))->facts;
    $capture = $provider->normalize($notification('checkout.session.async_payment_succeeded', ['payment_status' => 'paid']))->facts;
    $failed = $provider->normalize($notification('checkout.session.async_payment_failed', ['payment_status' => 'unpaid']))->facts;
    $unknown = $provider->normalize($notification('checkout.session.async_payment_succeeded', ['payment_status' => 'paid', 'method' => 'ideal']))->facts;

    expect($pending[0]->kind)->toBe(FactKind::PENDING)->and($pending[0]->methodCode)->toBe('sepa_debit')
        ->and($capture[0]->kind)->toBe(FactKind::CAPTURE)->and($capture[0]->methodCode)->toBe('sepa_debit')
        ->and($capture[0]->money->amount_minor)->toBe(5000)
        ->and($failed)->toBe([])
        // An unknown method is left empty so Finance keeps the payment's own method code.
        ->and($unknown[0]->methodCode)->toBe('');
});

it('round-trips sepa_debit through the sCommerce method identifier', function () {
    $publicId = '0192a4f0-0000-7000-8000-0000000000aa';
    $identifier = CheckoutPayments::identifier($publicId, 'sepa_debit');

    expect(CheckoutPayments::parse($identifier))->toBe([$publicId, 'sepa_debit']);
});
