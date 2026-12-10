<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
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

/** The subscription as Stripe answers a read; pass an expanded schedule in $over['schedule']. */
function stripeSubRead(array $over = [], array $item = []): array
{
    return stripeSub($over, $item);
}

it('opens a subscription Checkout for the caller\'s price with only opaque references', function () {
    $this->http->reply(stripeSession(['id' => 'cs_test_Sub1', 'mode' => 'subscription', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_Sub1']));

    $checkout = stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://site.example/ok', 'https://site.example/plans',
        'upgrade:42:silver', metadata: ['plan' => 'silver-monthly']);
    $request = $this->http->requests[0];
    $key = 'afina.subscription.checkout:' . $this->connection->id() . ':' . hash('sha256', Jcs::encode([STRIPE_LOCAL, 'upgrade:42:silver']));

    expect($checkout->status)->toBe(OutcomeStatus::PENDING)
        ->and($checkout->checkoutRef)->toBe('cs_test_Sub1')
        ->and($checkout->redirectUrl)->toBe('https://checkout.stripe.com/c/pay/cs_test_Sub1')
        ->and(stripeRequestLines($this->http))->toBe(['POST /v1/checkout/sessions'])
        ->and($request['params'])->toMatchArray([
            'mode' => 'subscription',
            'allowed_payment_method_types' => ['card'],
            'line_items' => [['price' => STRIPE_PRICE_SILVER, 'quantity' => 1]],
            'success_url' => 'https://site.example/ok',
            'cancel_url' => 'https://site.example/plans',
        ])
        ->and($request['params']['subscription_data']['metadata'])->toMatchArray(['plan' => 'silver-monthly', 'afina_local_ref' => STRIPE_LOCAL])
        ->and($request['params']['metadata']['afina_local_ref'])->toBe(STRIPE_LOCAL)
        ->and($request['params'])->not->toHaveKeys(['customer', 'customer_email', 'client_reference_id'])
        ->and($this->http->header(0, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey($key));

    // The same intent again is the recorded checkout, not a second session.
    $again = stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://site.example/ok', 'https://site.example/plans',
        'upgrade:42:silver', metadata: ['plan' => 'silver-monthly']);

    expect($again->checkoutRef)->toBe('cs_test_Sub1')->and($this->http->requests)->toHaveCount(1);
});

it('passes an existing customer and refuses a checkout it cannot send, before any request', function (array $args, string $code) {
    $checkout = stripeRecurring()->checkout(stripeBillingContext(), ...$args);

    expect($checkout->status)->toBe(OutcomeStatus::REJECTED)
        ->and($checkout->errorCode)->toBe($code)
        ->and($this->http->requests)->toBe([]);
})->with([
    'a plan code instead of a Stripe price' => [[STRIPE_LOCAL, 'silver-monthly', 'https://s.example/ok', 'https://s.example/no', 'k1'], 'invalid_price'],
    'a customer that is not a Stripe id' => [[STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://s.example/ok', 'https://s.example/no', 'k2', 'ana@example.invalid'], 'invalid_customer'],
    'metadata reserved for aFina' => [[STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://s.example/ok', 'https://s.example/no', 'k3', null, 1, ['afina_local_ref' => 'x']], 'invalid_metadata'],
]);

it('refuses a checkout with a key of the other mode than the connection', function () {
    $this->app->make(ConnectionRepository::class)->replaceCredentials($this->connection->id(), $this->connection->credentialsRevision(),
        ['secret_key' => 'sk_live_fake_0123456789abcdef', 'webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET . '_test']);

    $checkout = stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_SILVER, 'https://s.example/ok', 'https://s.example/no', 'k4');

    expect($checkout->errorCode)->toBe('environment_mismatch')->and($this->http->requests)->toBe([]);
});

it('sends an existing customer by its Stripe id', function () {
    $this->http->reply(stripeSession(['id' => 'cs_test_Sub2', 'mode' => 'subscription']));

    stripeRecurring()->checkout(stripeBillingContext(), STRIPE_LOCAL, STRIPE_PRICE_GOLD, 'https://s.example/ok', 'https://s.example/no', 'k5', 'cus_FakeMember42');

    expect($this->http->requests[0]['params']['customer'])->toBe('cus_FakeMember42');
});

it('upgrades now with an invoiced proration and records the state at Stripe\'s clock', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub([], ['price' => STRIPE_PRICE_GOLD]))
        ->reply(stripeSubRead([], ['price' => STRIPE_PRICE_GOLD]), headers: ['Date' => 'Sun, 06 Dec 2026 10:00:07 GMT']);

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:42:gold');
    [$start, $end] = stripePeriod();
    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_GOLD,
            'POST /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/subscriptions/' . STRIPE_SUB])
        ->and($this->http->requests[2]['params'])->toBe([
            'items' => [['id' => 'si_FakeItem1', 'price' => STRIPE_PRICE_GOLD, 'quantity' => 1]],
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'pending_if_incomplete',
        ])
        ->and($result->state->priceRef)->toBe(STRIPE_PRICE_GOLD)
        ->and($result->state->planRef)->toBe(STRIPE_PRODUCT_GOLD)
        ->and($result->state->observedAt)->toBe('2026-12-06T10:00:07.000Z')
        ->and($result->state->currentPeriodEnd)->toBe(stripeIso($end))
        ->and($result->state->localRef)->toBe(STRIPE_LOCAL)
        ->and($changed)->toHaveCount(1)
        ->and($changed[0]->payload)->toMatchArray(['status' => 'active', 'price_ref' => STRIPE_PRICE_GOLD, 'revision' => 1, 'observed_at' => '2026-12-06T10:00:07.000Z']);
});

it('keeps the quantity of the item when it changes the price', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER, 'quantity' => 3]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub([], ['price' => STRIPE_PRICE_GOLD, 'quantity' => 3]))
        ->reply(stripeSubRead([], ['price' => STRIPE_PRICE_GOLD, 'quantity' => 3]));

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:seats');

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($this->http->requests[2]['params']['items'])->toBe([['id' => 'si_FakeItem1', 'price' => STRIPE_PRICE_GOLD, 'quantity' => 3]]);
});

it('drops a scheduled downgrade before an upgrade, and only drops it when the price is the current one', function () {
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))
        ->reply(stripeSchedule(['status' => 'released']))
        ->reply(stripeSubRead());

    $same = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'keep:gold');

    expect($same->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe([
            'GET /v1/subscriptions/' . STRIPE_SUB, 'POST /v1/subscription_schedules/sub_sched_FakeDown/release', 'GET /v1/subscriptions/' . STRIPE_SUB,
        ])
        ->and($this->http->requests[0]['params'])->toBe(['expand' => ['schedule']])
        ->and($same->state->pendingChange)->toBeNull();
});

it('keeps the old price while the top-up waits for payment, answering pending', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub(['pending_update' => ['expires_at' => Carbon::now()->getTimestamp() + 82800]], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripeSubRead(['pending_update' => ['expires_at' => Carbon::now()->getTimestamp() + 82800]], ['price' => STRIPE_PRICE_SILVER]));

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:pending');

    expect($result->status)->toBe(OutcomeStatus::PENDING)
        ->and($this->app->make(SubscriptionStates::class)->find($this->connection->id(), STRIPE_SUB)->priceRef)->toBe(STRIPE_PRICE_SILVER)
        // A pending update without its items names no price: still pending, but no pending update to report.
        ->and($result->state->pendingUpdate)->toBeNull();
});

/** A Stripe pending update to $price, applied once latest_invoice is paid. */
function stripePendingUpdate(string $price): array
{
    return ['pending_update' => ['expires_at' => Carbon::now()->getTimestamp() + 82800, 'subscription_items' => [
        ['id' => 'si_FakeItem1', 'object' => 'subscription_item', 'quantity' => 1, 'price' => stripePrice($price)],
    ]], 'latest_invoice' => 'in_1FakeTopUp'];
}

it('changes the price only once the top-up is paid, naming the unpaid invoice meanwhile', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub(stripePendingUpdate(STRIPE_PRICE_GOLD), ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripeSubRead(stripePendingUpdate(STRIPE_PRICE_GOLD), ['price' => STRIPE_PRICE_SILVER]));

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:paid', whenPaid: true);
    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);

    expect(stripeRecurring()->canChangePriceWhenPaid(stripeBillingContext()))->toBeTrue()
        ->and($result->status)->toBe(OutcomeStatus::PENDING)
        ->and($this->http->requests[2]['params'])->toMatchArray(['proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'])
        ->and($result->state->priceRef)->toBe(STRIPE_PRICE_SILVER)
        ->and([$result->state->pendingUpdate?->priceRef, $result->state->pendingUpdate?->invoiceRef])->toBe([STRIPE_PRICE_GOLD, 'in_1FakeTopUp'])
        ->and($changed)->toHaveCount(1)
        ->and($changed[0]->payload)->toMatchArray(['price_ref' => STRIPE_PRICE_SILVER]);

    $pending = $changed[0]->payload['pending_update'] ?? null;
    expect($pending)->toMatchArray(['invoice_id' => 'in_1FakeTopUp', 'price_ref' => STRIPE_PRICE_GOLD]);
});

it('reports the paid top-up as the new price and an expired one as the old, both without a pending update', function (string $type, string $price) {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub(stripePendingUpdate(STRIPE_PRICE_GOLD), ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripeSubRead(stripePendingUpdate(STRIPE_PRICE_GOLD), ['price' => STRIPE_PRICE_SILVER]));
    stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:' . $type, whenPaid: true);

    Carbon::setTestNow(Carbon::now()->addMinutes(5));
    stripeSubDeliver('evt_' . $type, 'customer.subscription.' . $type, stripeSub(['latest_invoice' => 'in_1FakeTopUp'], ['price' => $price]), 10);
    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);
    $state = $this->app->make(SubscriptionStates::class)->find($this->connection->id(), STRIPE_SUB);

    expect($changed)->toHaveCount(2)
        ->and($changed[1]->payload['price_ref'])->toBe($price)
        ->and($changed[1]->payload)->not->toHaveKey('pending_update')
        ->and($state->priceRef)->toBe($price)
        ->and($state->pendingUpdate)->toBeNull();
})->with([
    'paid' => ['pending_update_applied', STRIPE_PRICE_GOLD],
    'not paid in time' => ['pending_update_expired', STRIPE_PRICE_SILVER],
]);

it('rejects a declined top-up, is unknown after a lost answer, and rejects when even the first read fails', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeError('card_error', 'Your card was declined.', 'card_declined'), 402);
    $declined = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'up:1');

    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))->reply(stripePrice(STRIPE_PRICE_GOLD))->timeout();
    $lost = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'up:2');

    $this->http->timeout();
    $unread = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'up:3');

    expect([$declined->status, $declined->errorCode])->toBe([OutcomeStatus::REJECTED, 'card_declined'])
        ->and($lost->status)->toBe(OutcomeStatus::UNKNOWN)
        ->and([$unread->status, $unread->errorCode])->toBe([OutcomeStatus::REJECTED, 'connection_error'])
        ->and($this->http->pending())->toBe(0);
});

it('answers unknown when Stripe refuses a step after an earlier one took effect', function () {
    $platinum = 'price_1FakePlatinumMonthly';
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))
        ->reply(stripePrice($platinum))
        ->reply(stripeSchedule(['status' => 'released']))
        ->reply(stripeError('invalid_request_error', 'No such price.', 'resource_missing'), 400);

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, $platinum, 'up:partial');

    expect($result->status)->toBe(OutcomeStatus::UNKNOWN)->and($this->http->pending())->toBe(0);
});

it('refuses an upgrade to a price it cannot bill, before dropping a scheduled change', function () {
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))->reply(stripePrice('price_1FakeUsd', ['currency' => 'usd']));

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, 'price_1FakeUsd', 'up:usd');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'currency_mismatch'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/price_1FakeUsd']);
});

it('answers pending when Stripe took the change but cannot be read back', function () {
    $this->http->reply(stripeSubRead([], ['price' => STRIPE_PRICE_SILVER]))->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub([], ['price' => STRIPE_PRICE_GOLD]))->timeout();

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'up:noreadback');

    expect($result->status)->toBe(OutcomeStatus::PENDING)->and($result->state)->toBeNull()->and($this->http->pending())->toBe(0);
});

it('converges on a rerun: a subscription already on the new price gets no second update', function () {
    $this->http->reply(stripeSubRead())->reply(stripeSubRead());

    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'up:rerun');

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/subscriptions/' . STRIPE_SUB]);
});

it('schedules a downgrade at the period end through a Subscription Schedule that Stripe applies', function () {
    [$start, $end] = stripePeriod();
    $created = stripeSchedule(['phases' => [['start_date' => $start, 'end_date' => $end, 'items' => [['price' => STRIPE_PRICE_GOLD, 'quantity' => 1]]]]]);
    $this->http->reply(stripeSubRead())
        ->reply(stripePrice(STRIPE_PRICE_SILVER))
        ->reply($created)
        ->reply(stripeSchedule())
        ->reply(stripeSubRead(['schedule' => stripeSchedule()]));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:42:silver');

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe([
            'GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_SILVER, 'POST /v1/subscription_schedules',
            'POST /v1/subscription_schedules/sub_sched_FakeDown', 'GET /v1/subscriptions/' . STRIPE_SUB,
        ])
        ->and($this->http->requests[2]['params'])->toBe(['from_subscription' => STRIPE_SUB])
        ->and($this->http->requests[3]['params'])->toBe([
            'phases' => [
                ['items' => [['price' => STRIPE_PRICE_GOLD, 'quantity' => 1]], 'start_date' => $start, 'end_date' => $end],
                ['items' => [['price' => STRIPE_PRICE_SILVER, 'quantity' => 1]], 'duration' => ['interval' => 'month', 'interval_count' => 1]],
            ],
            'end_behavior' => 'release',
            'proration_behavior' => 'none',
        ])
        ->and($result->state->priceRef)->toBe(STRIPE_PRICE_GOLD)
        ->and($result->state->pendingChange?->toArray())->toBe(['price_ref' => STRIPE_PRICE_SILVER, 'effective_at' => stripeIso($end)])
        ->and(stripeBillingEvents(SubscriptionContract::CHANGED)[0]->payload['pending_change'])->toEqual(['price_ref' => STRIPE_PRICE_SILVER, 'effective_at' => stripeIso($end)]);
});

it('replaces a scheduled change on the existing schedule, and skips a schedule that already says so', function () {
    [$start, $end] = stripePeriod();
    $yearly = 'price_1FakeSilverYearly';
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))
        ->reply(stripePrice($yearly, ['recurring' => ['interval' => 'year', 'interval_count' => 1]]))
        ->reply(stripeSchedule())
        ->reply(stripeSubRead(['schedule' => stripeSchedule()]));

    stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, $yearly, 'down:yearly');

    expect(stripeRequestLines($this->http)[2])->toBe('POST /v1/subscription_schedules/sub_sched_FakeDown')
        ->and($this->http->requests[2]['params']['phases'][1])->toBe(['items' => [['price' => $yearly, 'quantity' => 1]], 'duration' => ['interval' => 'year', 'interval_count' => 1]]);

    $this->http->requests = [];
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))->reply(stripePrice(STRIPE_PRICE_SILVER))->reply(stripeSubRead(['schedule' => stripeSchedule()]));

    expect(stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:again')->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_SILVER, 'GET /v1/subscriptions/' . STRIPE_SUB]);
});

it('refuses a scheduled change it cannot make, without writing', function (array $sub, ?array $price, string $code) {
    $this->http->reply($sub);

    if ($price !== null) {
        $this->http->reply($price);
    }

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:' . $code);

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, $code])
        ->and(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'))->toBe([]);
})->with([
    'a price in another currency' => [stripeSub(), stripePrice(STRIPE_PRICE_SILVER, ['currency' => 'usd']), 'currency_mismatch'],
    'a one-time price' => [stripeSub(), stripePrice(STRIPE_PRICE_SILVER, ['type' => 'one_time', 'recurring' => null]), 'price_not_recurring'],
    'an archived price' => [stripeSub(), stripePrice(STRIPE_PRICE_SILVER, ['active' => false]), 'price_not_recurring'],
    'a subscription of another integration' => [stripeSub(['metadata' => []]), null, 'subscription_not_managed'],
    'a live subscription on the test connection' => [stripeSub(['livemode' => true]), null, 'environment_mismatch'],
    'a subscription canceling at the period end' => [stripeSub(['cancel_at_period_end' => true]), null, 'subscription_canceling'],
    'an ended subscription' => [stripeSub(['status' => 'canceled']), null, 'subscription_canceled'],
]);

it('refuses a subscription with several items, or an item without a quantity, before any write', function (string $call, array $sub) {
    $this->http->reply($sub);

    $result = stripeRecurring()->{$call}(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, $call . ':shape');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'unsupported_subscription_shape'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB]);
})->with(function () {
    $multi = stripeSub();
    $multi['items']['data'][] = ['id' => 'si_FakeItem2'] + $multi['items']['data'][0];
    $bare = stripeSub();
    unset($bare['items']['data'][0]['quantity']);

    return [
        'two items, changed now' => ['changePriceNow', $multi],
        'two items, scheduled' => ['schedulePriceChange', $multi],
        'no quantity, changed now' => ['changePriceNow', $bare],
    ];
});

/** A current phase as Stripe builds it from a subscription with a discount, tax rates and its own settings. */
function stripeRichPhase(array $over = [], array $item = []): array
{
    [$start, $end] = stripePeriod();

    return $over + [
        'start_date' => $start, 'end_date' => $end, 'currency' => 'eur', 'add_invoice_items' => [], 'application_fee_percent' => null,
        'automatic_tax' => ['enabled' => false, 'disabled_reason' => null, 'liability' => null],
        'billing_cycle_anchor' => null, 'billing_thresholds' => null, 'collection_method' => 'send_invoice',
        'default_payment_method' => 'pm_FakeCard', 'default_tax_rates' => [['id' => 'txr_FakeVat', 'object' => 'tax_rate', 'percentage' => 23.0]],
        'description' => null, 'discounts' => [['coupon' => 'FAKELOYAL', 'discount' => 'di_FakeLoyal', 'promotion_code' => null]],
        'invoice_settings' => ['account_tax_ids' => null, 'days_until_due' => 14, 'issuer' => ['type' => 'self']],
        'metadata' => ['tier' => 'gold'], 'on_behalf_of' => null, 'proration_behavior' => 'create_prorations', 'transfer_data' => null,
        'trial_end' => null,
        'items' => [$item + ['price' => STRIPE_PRICE_GOLD, 'plan' => STRIPE_PRICE_GOLD, 'quantity' => 1, 'discounts' => [], 'metadata' => ['seat' => 'main'],
            'billing_thresholds' => null, 'tax_rates' => [['id' => 'txr_FakeReduced', 'object' => 'tax_rate', 'percentage' => 10.0]]]],
    ];
}

function stripeRichSchedule(array $phase): array
{
    return stripeSchedule(['current_phase' => ['start_date' => $phase['start_date'], 'end_date' => $phase['end_date']], 'phases' => [$phase]]);
}

it('carries the discount, tax rates and settings of the current phase into both phases of a downgrade', function () {
    [$start, $end] = stripePeriod();
    $this->http->reply(stripeSubRead([], ['quantity' => 3]))
        ->reply(stripePrice(STRIPE_PRICE_SILVER))
        ->reply(stripeRichSchedule(stripeRichPhase([], ['quantity' => 3])))
        ->reply(stripeSchedule())
        ->reply(stripeSubRead(['schedule' => stripeSchedule()], ['quantity' => 3]));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:rich');
    $settings = [
        'automatic_tax' => ['enabled' => 'false'],
        'collection_method' => 'send_invoice',
        'currency' => 'eur',
        'default_payment_method' => 'pm_FakeCard',
        'default_tax_rates' => ['txr_FakeVat'],
        'discounts' => [['discount' => 'di_FakeLoyal']],
        'invoice_settings' => ['days_until_due' => 14, 'issuer' => ['type' => 'self']],
        'metadata' => ['tier' => 'gold'],
    ];
    $item = ['metadata' => ['seat' => 'main'], 'tax_rates' => ['txr_FakeReduced']];

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($this->http->requests[3]['params']['phases'])->toEqual([
            $settings + ['items' => [['price' => STRIPE_PRICE_GOLD, 'quantity' => 3] + $item], 'start_date' => $start, 'end_date' => $end],
            $settings + ['items' => [['price' => STRIPE_PRICE_SILVER, 'quantity' => 3] + $item], 'duration' => ['interval' => 'month', 'interval_count' => 1]],
        ]);
});

it('builds the phases from a schedule the subscription already has, carrying its settings', function () {
    [$start, $end] = stripePeriod();
    $phase = stripeRichPhase(['discounts' => [], 'default_tax_rates' => ['txr_FakeVat'], 'collection_method' => null, 'invoice_settings' => null], ['quantity' => 2]);
    $schedule = stripeRichSchedule($phase);
    $schedule['phases'][] = ['start_date' => $end, 'end_date' => $end + 30 * 86400, 'items' => [['price' => 'price_1FakeBronze', 'quantity' => 2]]];
    $this->http->reply(stripeSubRead(['schedule' => $schedule], ['quantity' => 2]))
        ->reply(stripePrice(STRIPE_PRICE_SILVER))
        ->reply(stripeSchedule())
        ->reply(stripeSubRead(['schedule' => stripeSchedule()], ['quantity' => 2]));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:existing-rich');
    $settings = ['automatic_tax' => ['enabled' => 'false'], 'currency' => 'eur', 'default_payment_method' => 'pm_FakeCard',
        'default_tax_rates' => ['txr_FakeVat'], 'metadata' => ['tier' => 'gold']];
    $item = ['metadata' => ['seat' => 'main'], 'tax_rates' => ['txr_FakeReduced']];

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_SILVER,
            'POST /v1/subscription_schedules/sub_sched_FakeDown', 'GET /v1/subscriptions/' . STRIPE_SUB])
        ->and($this->http->requests[2]['params']['phases'])->toEqual([
            $settings + ['items' => [['price' => STRIPE_PRICE_GOLD, 'quantity' => 2] + $item], 'start_date' => $start, 'end_date' => $end],
            $settings + ['items' => [['price' => STRIPE_PRICE_SILVER, 'quantity' => 2] + $item], 'duration' => ['interval' => 'month', 'interval_count' => 1]],
        ]);
});

it('cancels a subscription whose item has no quantity, which only a price change needs', function () {
    $sub = stripeSub();
    unset($sub['items']['data'][0]['quantity']);
    $this->http->reply($sub)->reply(['cancel_at_period_end' => true] + $sub)->reply(['cancel_at_period_end' => true] + $sub);

    $result = stripeRecurring()->cancel(stripeBillingContext(), STRIPE_SUB, true, 'cancel:bare');

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'POST /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/subscriptions/' . STRIPE_SUB]);
});

it('keeps a trial that ends with the period in the current phase only', function () {
    [$start, $end] = stripePeriod();
    $this->http->reply(stripeSubRead(['status' => 'trialing', 'trial_start' => $start, 'trial_end' => $end]))
        ->reply(stripePrice(STRIPE_PRICE_SILVER))
        ->reply(stripeRichSchedule(stripeRichPhase(['trial_end' => $end])))
        ->reply(stripeSchedule())
        ->reply(stripeSubRead(['status' => 'trialing', 'trial_start' => $start, 'trial_end' => $end, 'schedule' => stripeSchedule()]));

    stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:trial');
    [$first, $second] = $this->http->requests[3]['params']['phases'];

    expect($first['trial_end'])->toBe($end)->and($second)->not->toHaveKeys(['trial_end', 'trial']);
});

it('refuses a downgrade with a trial running past the period end, before writing', function () {
    [, $end] = stripePeriod();
    $this->http->reply(stripeSubRead(['status' => 'trialing', 'trial_end' => $end + 86400]))->reply(stripePrice(STRIPE_PRICE_SILVER));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:longtrial');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'trial_spans_change'])
        ->and(array_filter($this->http->requests, static fn ($r) => $r['method'] === 'post'))->toBe([]);
});

it('refuses a phase it cannot carry, releasing a schedule it made for the change', function (array $phase, string $code) {
    $this->http->reply(stripeSubRead())
        ->reply(stripePrice(STRIPE_PRICE_SILVER))
        ->reply(stripeRichSchedule($phase))
        ->reply(stripeSchedule(['status' => 'released']));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:' . $code);

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, $code])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_SILVER,
            'POST /v1/subscription_schedules', 'POST /v1/subscription_schedules/sub_sched_FakeDown/release'])
        ->and($this->http->requests[3]['params'])->toBe(['preserve_cancel_date' => 'true']);
})->with([
    'a bare coupon, applied again by a new phase' => [stripeRichPhase(['discounts' => [['coupon' => 'FAKEONCE', 'discount' => null, 'promotion_code' => null]]]), 'discount_not_carried'],
    'a promotion code on the item' => [stripeRichPhase([], ['discounts' => [['coupon' => null, 'discount' => null, 'promotion_code' => 'promo_Fake']]]), 'discount_not_carried'],
    'a one-off invoice item' => [stripeRichPhase(['add_invoice_items' => [['price' => 'price_1FakeSetup', 'quantity' => 1]]]), 'unsupported_schedule'],
    'a phase field it does not know' => [stripeRichPhase(['pause_collection' => ['behavior' => 'void']]), 'unsupported_schedule'],
    'a trial phase ending after the period' => [stripeRichPhase(['trial_end' => stripePeriod()[1] + 86400]), 'trial_spans_change'],
    'a phase with another quantity' => [stripeRichPhase([], ['quantity' => 2]), 'unsupported_subscription_shape'],
]);

it('refuses to rewrite an existing schedule it cannot carry, leaving it as it is', function () {
    $schedule = stripeRichSchedule(stripeRichPhase(['discounts' => [['coupon' => 'FAKEONCE', 'discount' => null, 'promotion_code' => null]]]));
    $this->http->reply(stripeSubRead(['schedule' => $schedule]))->reply(stripePrice(STRIPE_PRICE_SILVER));

    $result = stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_SILVER, 'down:existing');

    expect([$result->status, $result->errorCode])->toBe([OutcomeStatus::REJECTED, 'discount_not_carried'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/prices/' . STRIPE_PRICE_SILVER]);
});

it('cancels at the period end, dropping a scheduled downgrade', function () {
    [, $end] = stripePeriod();
    $this->http->reply(stripeSubRead(['schedule' => stripeSchedule()]))
        ->reply(stripeSchedule(['status' => 'released']))
        ->reply(stripeSub(['cancel_at_period_end' => true, 'cancel_at' => $end]))
        ->reply(stripeSubRead(['cancel_at_period_end' => true, 'cancel_at' => $end, 'canceled_at' => Carbon::now()->getTimestamp()]));

    $result = stripeRecurring()->cancel(stripeBillingContext(), STRIPE_SUB, true, 'cancel:42');

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http)[1])->toBe('POST /v1/subscription_schedules/sub_sched_FakeDown/release')
        ->and($this->http->requests[2]['params'])->toBe(['cancel_at_period_end' => 'true'])
        ->and($result->state->status)->toBe('active')
        ->and($result->state->cancelAtPeriodEnd)->toBeTrue()
        ->and($result->state->canceledAt)->toBeNull()
        ->and($result->state->pendingChange)->toBeNull();
});

it('cancels now, and answers an ended subscription with its state without writing', function () {
    $now = Carbon::now()->getTimestamp();
    $ended = stripeSub(['status' => 'canceled', 'canceled_at' => $now, 'ended_at' => $now]);
    $this->http->reply(stripeSubRead())->reply($ended)->reply($ended);

    $result = stripeRecurring()->cancel(stripeBillingContext(), STRIPE_SUB, false, 'refund-and-end:42');

    expect(stripeRequestLines($this->http)[1])->toBe('DELETE /v1/subscriptions/' . STRIPE_SUB)
        ->and($result->state->status)->toBe('canceled')
        ->and($result->state->canceledAt)->toBe(stripeIso($now));

    $this->http->requests = [];
    $this->http->reply($ended)->reply($ended);

    expect(stripeRecurring()->cancel(stripeBillingContext(), STRIPE_SUB, false, 'end:again')->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/subscriptions/' . STRIPE_SUB]);
});

it('takes back a cancel at the period end, and refuses to resume an ended subscription', function () {
    [, $end] = stripePeriod();
    $this->http->reply(stripeSubRead(['cancel_at_period_end' => true, 'cancel_at' => $end]))->reply(stripeSub())->reply(stripeSubRead());

    $resumed = stripeRecurring()->resume(stripeBillingContext(), STRIPE_SUB, 'resume:42');

    $this->http->reply(stripeSub(['status' => 'canceled', 'ended_at' => $end]));
    $ended = stripeRecurring()->resume(stripeBillingContext(), STRIPE_SUB, 'resume:late');

    expect($resumed->state->cancelAtPeriodEnd)->toBeFalse()
        ->and($this->http->requests[1]['params'])->toBe(['cancel_at_period_end' => 'false'])
        ->and([$ended->status, $ended->errorCode])->toBe([OutcomeStatus::REJECTED, 'subscription_canceled']);
});

it('reads a subscription and records it, and refuses one without Stripe\'s clock', function () {
    $this->http->reply(stripeSubRead(['status' => 'trialing', 'trial_end' => stripePeriod()[1]]));

    $state = stripeRecurring()->subscription(stripeBillingContext(), STRIPE_SUB);

    expect($state->status)->toBe('active')
        ->and($state->observedAt)->toBe('2026-12-06T10:00:00.000Z')
        ->and($this->app->make(SubscriptionStates::class)->revision($this->connection->id(), STRIPE_SUB))->toBe(1);

    $this->http->reply(stripeSubRead(), headers: ['Date' => null]);

    expect(fn () => stripeRecurring()->subscription(stripeBillingContext(), STRIPE_SUB))->toThrow(ProviderException::class, 'clock');
});

it('answers a change without Stripe\'s clock as pending, so the notification brings the state', function () {
    $this->http->reply(stripeSubRead())->reply(stripeSub(['cancel_at_period_end' => true]))->reply(stripeSubRead(['cancel_at_period_end' => true]), headers: ['Date' => null]);

    $result = stripeRecurring()->cancel(stripeBillingContext(), STRIPE_SUB, true, 'cancel:noclock');

    expect($result->status)->toBe(OutcomeStatus::PENDING)->and($result->state)->toBeNull();
});

it('refuses to change a subscription id or price that is not Stripe\'s, before any request', function () {
    expect(stripeRecurring()->changePriceNow(stripeBillingContext(), 'member-42', STRIPE_PRICE_GOLD, 'x1')->errorCode)->toBe('invalid_subscription')
        ->and(stripeRecurring()->schedulePriceChange(stripeBillingContext(), STRIPE_SUB, 'gold', 'x2')->errorCode)->toBe('invalid_price')
        ->and($this->http->requests)->toBe([]);
});
