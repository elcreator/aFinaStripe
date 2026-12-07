<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_finance.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
    $this->http = (new ReflectionProperty(StripeProvider::class, 'http'))->getValue($this->app->make(StripeProvider::class));
});

afterEach(function () {
    Carbon::setTestNow();
});

function stripeFinanceInitiate(): InitiatedPayment
{
    $connection = stripeFinanceConnectionFor('test');
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), STRIPE_FIN_CORRELATION, 'evo-web-user:42');

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(12500, 'EUR'), 'scommerce', 'order', '813', 'checkout:813:1', 'final', 'card',
        ['success_url' => 'https://shop.example/ok', 'cancel_url' => 'https://shop.example/cancel'],
    ));
}

/** The session Stripe opened for the first, timed-out create of a payment. */
function stripeOpenedSession(string $paymentUuid, array $over = []): array
{
    $key = stripeFinancePayment($paymentUuid)->create_operation_key;

    return stripeSession($over + ['id' => 'cs_test_Recovered1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_Recovered1', 'metadata' => [
        'afina_payment_id' => $paymentUuid,
        'afina_operation' => substr(hash('sha256', $key), 0, 32),
    ]]);
}

it('implements the optional create recovery contract', function () {
    expect(new StripeProvider())->toBeInstanceOf(RecoversCreate::class);
});

it('recovers a timed-out create through the kernel initiator without a second session', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();

    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => [stripeOpenedSession($lost->paymentId)]]);
    $retry = stripeFinanceInitiate();
    $again = stripeFinanceInitiate();
    $posts = array_values(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'));

    expect($lost->status)->toBe('unknown')
        ->and($retry->status)->toBe('pending')
        ->and($retry->operation->recovered)->toBeTrue()
        ->and($retry->result->redirectUrl)->toBe('https://checkout.stripe.com/c/pay/cs_test_Recovered1')
        ->and($again->paymentId)->toBe($lost->paymentId)
        ->and(stripeFinancePayment($lost->paymentId)->remote_payment_id)->toBe('cs_test_Recovered1')
        ->and($posts)->toHaveCount(1)
        ->and($this->http->requests)->toHaveCount(2)
        ->and(DB::table('afina_operations')->value('recovery_strategy'))->toBe('query');

    // The customer pays; only the PaymentIntent event arrives, and it still captures once.
    $body = stripeEvent('evt_fake_rc1', 'payment_intent.succeeded', [
        'id' => 'pi_3FakeIntent1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 12500,
        'amount_received' => 12500, 'currency' => 'eur', 'metadata' => ['afina_payment_id' => $lost->paymentId],
    ]);

    expect(stripeDeliver($body)->outcome)->toBe('accepted')
        ->and(stripeFinancePayment($lost->paymentId)->status)->toBe('captured')
        ->and(stripeCaptures())->toHaveCount(1);
});

it('fails the payment when the recovered session has already expired', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();

    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => [stripeOpenedSession($lost->paymentId, ['status' => 'expired', 'url' => null])]]);
    $retry = stripeFinanceInitiate();

    expect($retry->status)->toBe('failed')
        ->and(DB::table('afina_operations')->value('state'))->toBe('failed')
        ->and(DB::table('afina_operations')->value('last_error'))->toBe('session_expired');
});

it('recovers a session opened 30 hours earlier, searching from the operation time, without a second create', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();
    $at = Carbon::now()->getTimestamp();

    Carbon::setTestNow(Carbon::now()->addHours(30));
    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => [stripeOpenedSession($lost->paymentId)]]);
    $retry = stripeFinanceInitiate();
    $posts = array_values(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'));

    expect($retry->status)->toBe('pending')
        ->and($retry->operation->recovered)->toBeTrue()
        ->and(stripeFinancePayment($lost->paymentId)->remote_payment_id)->toBe('cs_test_Recovered1')
        ->and($posts)->toHaveCount(1)
        ->and($this->http->requests[1]['params']['created'])->toBe(['gte' => $at - 60, 'lte' => $at + 360]);
});

it('keeps a create that may still be in flight unknown instead of opening another session', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();

    Carbon::setTestNow(Carbon::now()->addSeconds(30));
    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => []]);
    $retry = stripeFinanceInitiate();
    $posts = array_values(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'));

    expect($retry->paymentId)->toBe($lost->paymentId)
        ->and($retry->status)->toBe('unknown')
        ->and($posts)->toHaveCount(1)
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown');
});

it('sends a create proven absent 30 hours later again, under the same Stripe idempotency key', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();

    Carbon::setTestNow(Carbon::now()->addHours(30));
    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => []])
        ->reply(stripeSession(['id' => 'cs_test_Second1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_Second1']));
    $retry = stripeFinanceInitiate();

    expect($retry->paymentId)->toBe($lost->paymentId)
        ->and($retry->status)->toBe('pending')
        ->and($this->http->requests)->toHaveCount(3)
        ->and($this->http->requests[2]['method'])->toBe('post')
        ->and($this->http->header(2, 'Idempotency-Key'))->toBe($this->http->header(0, 'Idempotency-Key'));
});

it('searches up to the window of the latest attempt after a create was sent again', function () {
    $this->http->timeout();
    $lost = stripeFinanceInitiate();
    $first = Carbon::now()->getTimestamp();

    // 30 hours later nothing is found, so the create goes out again and times out too.
    Carbon::setTestNow(Carbon::now()->addHours(30));
    $second = Carbon::now()->getTimestamp();
    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => []])->timeout();
    expect(stripeFinanceInitiate()->status)->toBe('unknown');

    Carbon::setTestNow(Carbon::now()->addHour());
    $this->http->reply(['object' => 'list', 'has_more' => false, 'data' => [stripeOpenedSession($lost->paymentId)]]);
    $retry = stripeFinanceInitiate();

    expect($retry->status)->toBe('pending')
        ->and($retry->operation->recovered)->toBeTrue()
        ->and($this->http->requests[3]['params']['created'])->toBe(['gte' => $first - 60, 'lte' => $second + 360]);
});
