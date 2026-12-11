<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFinaStripe\StripeProvider;

require_once __DIR__ . '/../Support/stripe_billing.php';

beforeEach(function () {
    $this->app = stripeBillingBoot();
    $this->http = stripeFinanceHttp();
    $this->connection = stripeFinanceConnectionFor('test');
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A subscription Checkout Session this site opened, in $status. */
function stripeSubSession(string $status = 'open', array $over = []): array
{
    return stripeSession($over + ['id' => 'cs_test_Sub1', 'mode' => 'subscription', 'status' => $status,
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_Sub1', 'metadata' => [STRIPE_LOCAL_KEY => STRIPE_LOCAL]]);
}

it('reports when Stripe closes the subscription Checkout on its own', function () {
    $expires = Carbon::now()->getTimestamp() + 86400;
    $this->http->reply(stripeSubSession('open', ['expires_at' => $expires]));

    $checkout = stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://site.example/ok', 'https://site.example/plans', 'exp:1');

    expect($checkout->status)->toBe(OutcomeStatus::PENDING)
        ->and($checkout->expiresAt?->getTimestamp())->toBe($expires)
        ->and(stripeRecurring()->canExpireCheckout(stripeBillingContext()))->toBeTrue();
});

it('leaves the expiry empty when Stripe does not name one', function () {
    $this->http->reply(stripeSubSession());

    $checkout = stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://site.example/ok', 'https://site.example/plans', 'exp:2');

    expect($checkout->status)->toBe(OutcomeStatus::PENDING)->and($checkout->expiresAt)->toBeNull();
});

it('expires an open subscription Checkout under the kernel key, once', function () {
    $this->http->reply(stripeSubSession())->reply(stripeSubSession('expired'));

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:42');
    $again = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:42');
    $key = 'afina.subscription.expire_checkout:' . $this->connection->id() . ':' . hash('sha256', Jcs::encode(['cs_test_Sub1', 'reopen:42']));

    expect([$result->status, $result->checkoutRef])->toBe([OutcomeStatus::CONFIRMED, 'cs_test_Sub1'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/checkout/sessions/cs_test_Sub1', 'POST /v1/checkout/sessions/cs_test_Sub1/expire'])
        ->and($this->http->header(1, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey($key))
        ->and($again->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($this->http->requests)->toHaveCount(2);
});

it('answers a session that is no longer open from its status, without writing', function (string $status, OutcomeStatus $outcome, ?string $code) {
    $this->http->reply(stripeSubSession($status));

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:' . $status);

    expect([$result->status, $result->errorCode])->toBe([$outcome, $code])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/checkout/sessions/cs_test_Sub1']);
})->with([
    'already expired' => ['expired', OutcomeStatus::CONFIRMED, null],
    'finished by the customer' => ['complete', OutcomeStatus::REJECTED, 'checkout_completed'],
]);

it('reads again when the session was finished between the read and the expire', function () {
    $this->http->reply(stripeSubSession())
        ->reply(stripeError('invalid_request_error', 'Only Checkout Sessions with a status in ["open"] can be expired.'), 400)
        ->reply(stripeSubSession('complete'));

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:race');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'checkout_completed'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/checkout/sessions/cs_test_Sub1', 'POST /v1/checkout/sessions/cs_test_Sub1/expire',
            'GET /v1/checkout/sessions/cs_test_Sub1']);
});

it('refuses an unknown session, a payment session and a reference that is not Stripe\'s', function () {
    $this->http->reply(stripeError('invalid_request_error', 'No such checkout.session', 'resource_missing'), 404)
        ->reply(stripeSession(['id' => 'cs_test_Pay1', 'mode' => 'payment']));

    $missing = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Gone', 'reopen:gone');
    $payment = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Pay1', 'reopen:pay');
    $foreign = stripeRecurring()->expireCheckout(stripeBillingContext(), 'sub_FakeNotASession', 'reopen:foreign');

    expect([$missing->status, $missing->errorCode])->toBe([OutcomeStatus::REJECTED, 'resource_missing'])
        ->and([$payment->status, $payment->errorCode])->toBe([OutcomeStatus::REJECTED, 'unsupported_checkout'])
        ->and([$foreign->status, $foreign->errorCode])->toBe([OutcomeStatus::REJECTED, 'invalid_checkout'])
        ->and($this->http->requests)->toHaveCount(2);
});

it('refuses when the session cannot be read, before sending the expire', function () {
    $this->http->timeout();

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:unread');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'connection_error'])->and($this->http->requests)->toHaveCount(1);
});

it('is unknown when the expire is not answered', function () {
    $this->http->reply(stripeSubSession())->timeout();

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:lost');

    expect($result->status)->toBe(OutcomeStatus::UNKNOWN)->and($this->http->pending())->toBe(0);
});

it('refuses a session of the other environment without writing', function () {
    $this->http->reply(stripeSubSession('open', ['livemode' => true]));

    $result = stripeRecurring()->expireCheckout(stripeBillingContext(), 'cs_test_Sub1', 'reopen:env');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'unsupported_checkout'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/checkout/sessions/cs_test_Sub1']);
});
