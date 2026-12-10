<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_billing.php';

beforeEach(function () {
    $this->app = stripeBillingBoot();
    $this->http = stripeFinanceHttp();
    $this->connection = stripeFinanceConnectionFor('test');
});

afterEach(function () {
    Carbon::setTestNow();
});

function stripeStoredState(): ?\Elcreator\aFina\Finance\Data\SubscriptionState
{
    return \Illuminate\Container\Container::getInstance()->make(SubscriptionStates::class)->find(stripeFinanceConnectionFor('test')->id(), STRIPE_SUB);
}

it('reports a subscription event as the state Stripe holds when it is read again, a trial shown as active', function () {
    [$start, $end] = stripePeriod();

    $response = stripeSubDeliver('evt_sub_created', 'customer.subscription.created', stripeSub(['status' => 'trialing', 'trial_end' => $end]), 90);
    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);

    expect($response->outcome)->toBe('accepted')
        ->and(stripeReceiptStatuses())->toBe(['done'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB])
        ->and($this->http->requests[0]['params'])->toBe(['expand' => ['schedule']])
        ->and($changed)->toHaveCount(1)
        ->and($changed[0]->payload)->not->toHaveKey('previous_status')
        ->and($changed[0]->payload)->toMatchArray([
            'subscription_id' => STRIPE_SUB, 'provider' => 'stripe', 'environment' => 'test', 'status' => 'active',
            'plan_ref' => STRIPE_PRODUCT_GOLD, 'price_ref' => STRIPE_PRICE_GOLD, 'current_period_start' => stripeIso($start),
            'current_period_end' => stripeIso($end), 'cancel_at_period_end' => false, 'local_ref' => STRIPE_LOCAL, 'revision' => 1,
            // Stripe's clock at the read (the response Date), not the event time.
            'observed_at' => stripeIso(Carbon::now()->getTimestamp()),
            'trial' => true, 'trial_ends_at' => stripeIso($end),
        ])
        ->and(stripeStoredState()->customerRef)->toBe('cus_FakeMember42')
        ->and(DB::table('afina_subscriptions')->value('status'))->toBe('trialing');
});

it('reports the end of a trial as an ordinary change to active, keeping when the trial ended', function () {
    [, $end] = stripePeriod();
    $trialEnd = Carbon::now()->getTimestamp() - 3600;

    stripeSubDeliver('evt_sub_trial', 'customer.subscription.created', stripeSub(['status' => 'trialing', 'trial_end' => $end]), 120);
    stripeSubDeliver('evt_sub_paid', 'customer.subscription.updated', stripeSub(['status' => 'active', 'trial_end' => $trialEnd]), 30);
    $changed = array_map(static fn ($e) => $e->payload, stripeBillingEvents(SubscriptionContract::CHANGED));

    expect($changed)->toHaveCount(2)
        ->and([$changed[0]['status'], $changed[0]['trial']])->toBe(['active', true])
        ->and($changed[1])->toMatchArray(['status' => 'active', 'trial' => false, 'trial_ends_at' => stripeIso($trialEnd)])
        ->and(stripeStoredState()->trial())->toBeFalse()
        ->and(stripeStoredState()->trialEndsAt)->toBe(stripeIso($trialEnd));
});

it('reports what Stripe holds now for an event that arrives late', function () {
    stripeSubDeliver('evt_sub_late', 'customer.subscription.updated', stripeSub(['status' => 'past_due']), 30);
    stripeSubDeliver('evt_sub_early', 'customer.subscription.updated', stripeSub(), 300, stripeSub(['status' => 'past_due']));

    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);

    expect(array_map(static fn ($e) => [$e->payload['status'], $e->payload['revision']], $changed))->toBe([['past_due', 1]])
        ->and(stripeStoredState()->status)->toBe('past_due')
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(2);
});

it('keeps a change answered in the same second when the event from before it arrives late', function () {
    $this->http->reply(stripeSub([], ['price' => STRIPE_PRICE_SILVER]))
        ->reply(stripePrice(STRIPE_PRICE_GOLD))
        ->reply(stripeSub([], ['price' => STRIPE_PRICE_GOLD]))
        ->reply(stripeSub([], ['price' => STRIPE_PRICE_GOLD]));
    $result = stripeRecurring()->changePriceNow(stripeBillingContext(), STRIPE_SUB, STRIPE_PRICE_GOLD, 'upgrade:tie');

    // The silver snapshot was taken in the same second; Stripe already holds gold when the event is verified.
    stripeSubDeliver('evt_sub_stale', 'customer.subscription.updated', stripeSub([], ['price' => STRIPE_PRICE_SILVER]), 0, stripeSub([], ['price' => STRIPE_PRICE_GOLD]));

    expect($result->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($result->state->observedAt)->toBe(stripeIso(Carbon::now()->getTimestamp()))
        ->and(stripeStoredState()->priceRef)->toBe(STRIPE_PRICE_GOLD)
        ->and(array_map(static fn ($e) => $e->payload['price_ref'], stripeBillingEvents(SubscriptionContract::CHANGED)))->toBe([STRIPE_PRICE_GOLD]);
});

it('reports a pending update from an event, the invoice expanded or not', function () {
    $update = ['expires_at' => Carbon::now()->getTimestamp() + 82800, 'subscription_items' => [
        ['id' => 'si_FakeItem1', 'object' => 'subscription_item', 'quantity' => 1, 'price' => STRIPE_PRICE_GOLD],
    ]];
    stripeSubDeliver('evt_sub_pu', 'customer.subscription.updated', stripeSub(['pending_update' => $update,
        'latest_invoice' => ['id' => 'in_1FakeTopUp', 'object' => 'invoice']], ['price' => STRIPE_PRICE_SILVER]));
    $changed = stripeBillingEvents(SubscriptionContract::CHANGED);

    expect($changed)->toHaveCount(1)
        ->and($changed[0]->payload['price_ref'])->toBe(STRIPE_PRICE_SILVER)
        ->and($changed[0]->payload['pending_update'] ?? null)->toMatchArray(['invoice_id' => 'in_1FakeTopUp', 'price_ref' => STRIPE_PRICE_GOLD])
        ->and(stripeStoredState()->pendingUpdate?->invoiceRef)->toBe('in_1FakeTopUp');
});

it('maps every Stripe status onto the kernel five', function (string $stripe, string $kernel) {
    stripeSubDeliver('evt_sub_' . $stripe, 'customer.subscription.updated', stripeSub(['status' => $stripe]));

    expect(DB::table('afina_subscriptions')->value('status'))->toBe($kernel);
})->with([
    ['active', 'active'], ['trialing', 'trialing'], ['past_due', 'past_due'], ['unpaid', 'past_due'], ['paused', 'past_due'],
    ['incomplete', 'incomplete'], ['incomplete_expired', 'canceled'], ['canceled', 'canceled'],
]);

it('ends a deleted subscription at its end time, not at the request time', function () {
    $ended = Carbon::now()->getTimestamp() - 100;
    stripeSubDeliver('evt_sub_del', 'customer.subscription.deleted', stripeSub(['status' => 'canceled', 'cancel_at_period_end' => true,
        'canceled_at' => $ended - 86400, 'ended_at' => $ended]));

    expect(stripeStoredState()->toArray())->toMatchArray(['status' => 'canceled', 'canceled_at' => stripeIso($ended), 'cancel_at_period_end' => false]);
});

it('reads the schedule with the subscription so a pending downgrade is reported, and none once it applied', function () {
    [$start, $end] = stripePeriod();

    stripeSubDeliver('evt_sub_sched', 'customer.subscription.updated', stripeSub(['schedule' => 'sub_sched_FakeDown']), 120,
        stripeSub(['schedule' => stripeSchedule()]));
    $pending = stripeStoredState()->pendingChange?->toArray();

    // At the period end Stripe moves the subscription onto the silver phase; the schedule still lists both phases.
    Carbon::setTestNow(Carbon::createFromTimestamp($end + 600));
    $flipped = ['price' => STRIPE_PRICE_SILVER, 'current_period_start' => $end, 'current_period_end' => $end + 31 * 86400];
    stripeSubDeliver('evt_sub_flip', 'customer.subscription.updated', stripeSub(['schedule' => 'sub_sched_FakeDown'], $flipped), 300,
        stripeSub(['schedule' => stripeSchedule()], $flipped));

    expect(stripeRequestLines($this->http))->toBe(['GET /v1/subscriptions/' . STRIPE_SUB, 'GET /v1/subscriptions/' . STRIPE_SUB])
        ->and($pending)->toBe(['price_ref' => STRIPE_PRICE_SILVER, 'effective_at' => stripeIso($end)])
        ->and(stripeStoredState()->priceRef)->toBe(STRIPE_PRICE_SILVER)
        ->and(stripeStoredState()->pendingChange)->toBeNull()
        ->and(stripeBillingEvents(SubscriptionContract::CHANGED))->toHaveCount(2);
});

it('asks Stripe to retry a subscription event while the subscription cannot be read or has no clock', function (Closure $arrange) {
    $arrange($this->http);

    $response = stripeBillingDeliver('evt_sub_noread', 'customer.subscription.updated', stripeSub(['schedule' => 'sub_sched_FakeDown']));

    expect($response->status)->toBe(503)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0)
        ->and(stripeStoredState())->toBeNull();
})->with([
    'a Stripe 5xx' => [fn (FakeStripeHttp $http) => $http->reply(stripeError('api_error', 'boom'), 500)],
    'a timeout' => [fn (FakeStripeHttp $http) => $http->timeout()],
    'no Date header' => [fn (FakeStripeHttp $http) => $http->reply(stripeSub(['schedule' => stripeSchedule()]), headers: ['Date' => null])],
]);

it('ignores subscriptions and invoices of other integrations without reading anything', function () {
    stripeBillingDeliver('evt_other_sub', 'customer.subscription.updated', stripeSub(['metadata' => [], 'schedule' => 'sub_sched_Other']));
    $invoice = stripeInvoice('in_1Other', 'pi_3Other', payments: false);
    $invoice['parent']['subscription_details']['metadata'] = [];
    stripeBillingDeliver('evt_other_inv', 'invoice.paid', $invoice);

    expect(stripeReceiptStatuses())->toBe(['done', 'done'])
        ->and($this->http->requests)->toBe([])
        ->and(DB::table('afina_subscriptions')->count())->toBe(0)
        ->and(DB::table('afina_payments')->count())->toBe(0);
});

it('quarantines a subscription of ours it cannot map, rather than guessing', function (array $sub) {
    stripeSubDeliver('evt_sub_bad', 'customer.subscription.updated', $sub);

    expect(stripeQuarantineReasons())->toBe(['invalid_event'])->and(stripeStoredState())->toBeNull();
})->with([
    'an unknown status' => [stripeSub(['status' => 'frozen'])],
    'two items' => [(static function () {
        $sub = stripeSub();
        $sub['items']['data'][] = $sub['items']['data'][0];

        return $sub;
    })()],
    'no period' => [stripeSub([], ['current_period_start' => null, 'current_period_end' => null])],
    'no cancel flag' => [stripeSub(['cancel_at_period_end' => null])],
]);

it('quarantines an event whose subscription Stripe no longer returns as ours', function (array $reply, int $status) {
    $this->http->reply($reply, $status);

    stripeBillingDeliver('evt_sub_gone', 'customer.subscription.updated', stripeSub());

    expect(stripeQuarantineReasons())->toBe(['invalid_event'])->and(stripeStoredState())->toBeNull();
})->with([
    'not found' => [stripeError('invalid_request_error', 'No such subscription', 'resource_missing'), 404],
    'without our metadata' => [stripeSub(['metadata' => []]), 200],
    'another subscription' => [stripeSub(['id' => 'sub_1FakeOther']), 200],
    'of the other mode' => [stripeSub(['livemode' => true]), 200],
    'a schedule not expanded' => [stripeSub(['schedule' => 'sub_sched_FakeDown']), 200],
]);

it('reads the period from the subscription itself on an endpoint of an earlier API version', function () {
    [$start, $end] = stripePeriod();
    $sub = stripeSub(['current_period_start' => $start, 'current_period_end' => $end], ['current_period_start' => null, 'current_period_end' => null]);

    stripeSubDeliver('evt_sub_legacy', 'customer.subscription.updated', $sub);

    expect(stripeStoredState()->currentPeriodEnd)->toBe(stripeIso($end));
});

it('opens one payment per paid invoice, announces it and holds PaymentCaptured until the period\'s order', function () {
    [$start, $end] = stripePeriod();
    stripeBillingDeliver('evt_inv_paid', 'invoice.paid', stripeInvoice());
    stripeBillingDeliver('evt_inv_paid_again', 'invoice.paid', stripeInvoice(), 30);
    $payment = stripeInvoicePaymentRow('in_1FakeRenewal');
    $paid = stripeBillingEvents(SubscriptionContract::INVOICE_PAID);

    expect(stripeReceiptStatuses())->toBe(['done', 'done'])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and($payment->remote_payment_id)->toBe('pi_3FakeRenewal')
        ->and([(int) $payment->captured_minor, $payment->currency])->toBe([1490, 'EUR'])
        ->and(DB::table('afina_transactions')->pluck('provider_fact_id')->all())->toBe(['pi_3FakeRenewal'])
        ->and($paid)->toHaveCount(1)
        ->and($paid[0]->payload)->toMatchArray([
            'invoice_id' => 'in_1FakeRenewal', 'subscription_id' => STRIPE_SUB, 'payment_id' => $payment->uuid, 'amount_minor' => 1490,
            'currency' => 'EUR', 'paid_at' => stripeIso($start + 60), 'billing_reason' => 'cycle', 'period_start' => stripeIso($start),
            'period_end' => stripeIso($end), 'plan_ref' => STRIPE_PRODUCT_GOLD, 'price_ref' => STRIPE_PRICE_GOLD, 'local_ref' => STRIPE_LOCAL,
        ])
        ->and(stripeCaptures())->toBe([]);

    $this->app->make(SubscriptionInvoices::class)->allocate($this->connection->id(), 'in_1FakeRenewal', 'scommerce', 'order', '901');
    $captured = stripeCaptures();

    expect($captured)->toHaveCount(1)
        ->and(json_decode($captured[0]->payload, true)['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '901', 'amount_minor' => 1490]);
});

it('lists the paid payments of an invoice whose event does not include them', function () {
    $this->http->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false,
        'data' => [stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeListed', 1490)]]);

    stripeBillingDeliver('evt_inv_nopay', 'invoice.paid', stripeInvoice(payments: false));

    expect(stripeRequestLines($this->http))->toBe(['GET /v1/invoice_payments'])
        ->and($this->http->requests[0]['params'])->toBe(['invoice' => 'in_1FakeRenewal', 'status' => 'paid', 'limit' => 100])
        ->and(stripeInvoicePaymentRow('in_1FakeRenewal')->remote_payment_id)->toBe('pi_3FakeListed');
});

it('lists every page of the payments when the event cuts the list short', function () {
    $invoice = stripeInvoice(payments: [stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeOld', 1490, 'canceled')]);
    $invoice['payments']['has_more'] = true;
    $failed = stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeOld', 1490, 'canceled');
    $this->http->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => true, 'data' => [['id' => 'inpay_FakeA'] + $failed]])
        ->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false,
            'data' => [stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakePaged', 1490)]]);

    stripeBillingDeliver('evt_inv_more', 'invoice.paid', $invoice);

    expect(stripeRequestLines($this->http))->toBe(['GET /v1/invoice_payments', 'GET /v1/invoice_payments'])
        ->and($this->http->requests[1]['params'])->toBe(['invoice' => 'in_1FakeRenewal', 'status' => 'paid', 'limit' => 100, 'starting_after' => 'inpay_FakeA'])
        ->and(stripeInvoicePaymentRow('in_1FakeRenewal')->remote_payment_id)->toBe('pi_3FakePaged');
});

it('quarantines a paid invoice whose payments cannot be listed in full', function (Closure $arrange) {
    $invoice = stripeInvoice();
    $invoice['payments']['has_more'] = true;
    $arrange($this->http);

    stripeBillingDeliver('evt_inv_endless', 'invoice.paid', $invoice);

    expect(stripeQuarantineReasons())->toBe(['invalid_event'])->and(DB::table('afina_payments')->count())->toBe(0);
})->with([
    'more pages than the bound' => [function (FakeStripeHttp $http) {
        for ($i = 0; $i < 10; $i++) {
            $http->reply(['object' => 'list', 'has_more' => true, 'data' => [['id' => 'inpay_FakePage' . $i] + stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeRenewal', 1490)]]);
        }
    }],
    'a malformed page' => [fn (FakeStripeHttp $http) => $http->reply(['object' => 'list', 'has_more' => true, 'data' => []])],
]);

it('asks Stripe to retry a paid invoice while its payments cannot be read', function () {
    $this->http->timeout();

    expect(stripeBillingDeliver('evt_inv_noread', 'invoice.paid', stripeInvoice(payments: false))->status)->toBe(503)
        ->and(DB::table('afina_payments')->count())->toBe(0);
});

it('takes the PaymentIntent of an invoice on an endpoint of an earlier API version', function () {
    $invoice = stripeInvoice(payments: false, over: ['payment_intent' => 'pi_3FakeLegacy', 'subscription' => STRIPE_SUB,
        'subscription_details' => ['metadata' => [STRIPE_LOCAL_KEY => STRIPE_LOCAL]]]);
    unset($invoice['parent']);

    stripeBillingDeliver('evt_inv_legacy', 'invoice.paid', $invoice);

    expect($this->http->requests)->toBe([])
        ->and(stripeInvoicePaymentRow('in_1FakeRenewal')->remote_payment_id)->toBe('pi_3FakeLegacy');
});

it('announces an upgrade top-up with the new price over the rest of the period', function () {
    [$start, $end] = stripePeriod();
    $now = Carbon::now()->getTimestamp();
    $invoice = stripeInvoice('in_1FakeTopUp', 'pi_3FakeTopUp', ['billing_reason' => 'subscription_update', 'amount_paid' => 667]);
    $invoice['lines']['data'] = [
        stripeLine(STRIPE_PRICE_GOLD, 1236, $now, $end, true),
        stripeLine(STRIPE_PRICE_SILVER, -569, $now, $end, true),
    ];

    stripeBillingDeliver('evt_inv_topup', 'invoice.paid', $invoice);

    expect(stripeBillingEvents(SubscriptionContract::INVOICE_PAID)[0]->payload)->toMatchArray([
        'billing_reason' => 'update', 'amount_minor' => 667, 'price_ref' => STRIPE_PRICE_GOLD, 'plan_ref' => STRIPE_PRODUCT_GOLD,
        'period_start' => stripeIso($now), 'period_end' => stripeIso($end),
    ]);
});

it('recognises prorations sent as invoice items of the subscription', function () {
    [$start, $end] = stripePeriod();
    $now = Carbon::now()->getTimestamp();
    $asInvoiceItem = static function (array $line): array {
        $line['parent'] = ['type' => 'invoice_item_details', 'invoice_item_details' => [
            'invoice_item' => 'ii_FakeProration', 'proration' => true, 'proration_details' => null, 'subscription' => STRIPE_SUB,
        ]];

        return $line;
    };
    $invoice = stripeInvoice('in_1FakeTopUp2', 'pi_3FakeTopUp2', ['billing_reason' => 'subscription_update', 'amount_paid' => 667]);
    $invoice['lines']['data'] = [$asInvoiceItem(stripeLine(STRIPE_PRICE_GOLD, 1236, $now, $end, true)), $asInvoiceItem(stripeLine(STRIPE_PRICE_SILVER, -569, $now, $end, true))];

    stripeBillingDeliver('evt_inv_topup2', 'invoice.paid', $invoice);

    expect(stripeBillingEvents(SubscriptionContract::INVOICE_PAID)[0]->payload)->toMatchArray([
        'price_ref' => STRIPE_PRICE_GOLD, 'period_start' => stripeIso($now), 'period_end' => stripeIso($end),
    ]);
});

it('leaves price and period out when the charged lines bill several prices', function () {
    [$start, $end] = stripePeriod();
    $invoice = stripeInvoice('in_1FakeMixed', 'pi_3FakeMixed', ['amount_paid' => 2180]);
    $invoice['lines']['data'] = [stripeLine(STRIPE_PRICE_GOLD, 1490, $start, $end), stripeLine(STRIPE_PRICE_SILVER, 690, $start, $end)];

    stripeBillingDeliver('evt_inv_mixed', 'invoice.paid', $invoice);
    $payload = stripeBillingEvents(SubscriptionContract::INVOICE_PAID)[0]->payload;

    expect($payload['amount_minor'])->toBe(2180)
        ->and($payload['price_ref'] ?? null)->toBeNull()
        ->and($payload['period_start'] ?? null)->toBeNull();
});

it('records no payment for a zero invoice of a trial', function () {
    stripeBillingDeliver('evt_inv_zero', 'invoice.paid', stripeInvoice('in_1FakeTrial', 'pi_unused', ['amount_paid' => 0, 'billing_reason' => 'subscription_create'], []));

    expect(stripeReceiptStatuses())->toBe(['done'])
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(stripeBillingEvents(SubscriptionContract::INVOICE_PAID))->toBe([]);
});

it('quarantines a paid invoice whose payment does not add up', function (array $invoice) {
    stripeBillingDeliver('evt_inv_bad', 'invoice.paid', $invoice);

    expect(stripeQuarantineReasons())->toBe(['invalid_event'])->and(DB::table('afina_payments')->count())->toBe(0);
})->with([
    'a payment of another amount' => [stripeInvoice(payments: [stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeRenewal', 1000)])],
    'a payment in another currency' => [stripeInvoice(payments: [['currency' => 'usd'] + stripeInvoicePayment('in_1FakeRenewal', 'pi_3FakeRenewal', 1490)])],
    'two paid payments' => [stripeInvoice(payments: [stripeInvoicePayment('in_1FakeRenewal', 'pi_3A', 1490), stripeInvoicePayment('in_1FakeRenewal', 'pi_3B', 1490)])],
    'paid outside Stripe' => [stripeInvoice(payments: [['payment' => ['type' => 'payment_record', 'payment_record' => 'prec_1']] + stripeInvoicePayment('in_1FakeRenewal', 'pi_x', 1490)])],
    'not paid' => [stripeInvoice(over: ['status' => 'open'])],
    'no subscription' => [(static function () {
        $invoice = stripeInvoice();
        $invoice['parent']['subscription_details']['subscription'] = null;

        return $invoice;
    })()],
]);

it('announces each failed attempt once, whichever event reports it, and none after the invoice is paid', function () {
    $next = Carbon::now()->getTimestamp() + 3 * 86400;
    $failed = static fn (int $attempt, array $over = []) => stripeInvoice('in_1FakeFail', 'pi_3FakeFail', $over + ['status' => 'open', 'amount_paid' => 0,
        'amount_due' => 1490, 'attempt_count' => $attempt, 'next_payment_attempt' => $next, 'status_transitions' => ['paid_at' => null]], []);

    stripeBillingDeliver('evt_fail_2', 'invoice.payment_failed', $failed(2), 30);
    stripeBillingDeliver('evt_fail_1', 'invoice.payment_failed', $failed(1), 300);
    stripeBillingDeliver('evt_fail_1b', 'invoice.payment_action_required', $failed(1), 290);
    stripeBillingDeliver('evt_paid', 'invoice.paid', stripeInvoice('in_1FakeFail', 'pi_3FakeFail'), 20);
    stripeBillingDeliver('evt_fail_3', 'invoice.payment_failed', $failed(3), 10);

    $events = stripeBillingEvents(SubscriptionContract::INVOICE_FAILED);

    expect(array_map(static fn ($e) => [$e->payload['attempt'], $e->payload['reason']], $events))->toBe([[2, 'payment_failed'], [1, 'payment_failed']])
        ->and($events[0]->payload)->toMatchArray(['amount_minor' => 1490, 'currency' => 'EUR', 'next_attempt_at' => stripeIso($next), 'billing_reason' => 'cycle',
            'failed_at' => stripeIso(Carbon::now()->getTimestamp() - 30)])
        ->and(stripeBillingEvents(SubscriptionContract::INVOICE_PAID))->toHaveCount(1)
        ->and(stripeReceiptStatuses())->toBe(['done', 'done', 'done', 'done', 'done']);
});

it('records authentication_required for an attempt that needs the customer', function () {
    stripeBillingDeliver('evt_sca', 'invoice.payment_action_required', stripeInvoice('in_1FakeSca', 'pi_3FakeSca', ['status' => 'open', 'amount_paid' => 0,
        'amount_due' => 1490, 'attempt_count' => 1], []));

    expect(stripeBillingEvents(SubscriptionContract::INVOICE_FAILED)[0]->payload['reason'])->toBe('authentication_required');
});

it('quarantines a failure without an attempt count', function () {
    stripeBillingDeliver('evt_fail_0', 'invoice.payment_failed', stripeInvoice('in_1FakeFail0', 'pi_x', ['status' => 'open', 'amount_paid' => 0, 'attempt_count' => 0], []));

    expect(stripeQuarantineReasons())->toBe(['invalid_event']);
});

it('accepts a finalized invoice and subscription Checkout events without facts', function () {
    stripeBillingDeliver('evt_fin', 'invoice.finalized', stripeInvoice(over: ['status' => 'open', 'amount_paid' => 0]));

    foreach (['checkout.session.completed' => 'unpaid', 'checkout.session.expired' => 'unpaid', 'checkout.session.async_payment_failed' => 'unpaid'] as $type => $status) {
        stripeBillingDeliver('evt_' . $type, $type, stripeSession(['id' => 'cs_test_Sub1', 'mode' => 'subscription', 'status' => 'complete',
            'payment_status' => $status, 'subscription' => STRIPE_SUB, 'invoice' => 'in_1FakeFirst', 'metadata' => [STRIPE_LOCAL_KEY => STRIPE_LOCAL]]));
    }

    expect(stripeReceiptStatuses())->toBe(['done', 'done', 'done', 'done'])
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(DB::table('afina_events')->count())->toBe(0);
});

it('keeps the customer\'s details out of receipts, facts and events of invoices and subscriptions', function () {
    stripeBillingDeliver('evt_inv_pii', 'invoice.paid', stripeInvoice());
    stripeBillingDeliver('evt_sub_pii', 'customer.subscription.updated', stripeSub(['description' => STRIPE_FIN_PII_NAME]));
    $crypt = $this->app->make(Crypt::class);
    $plain = DB::table('afina_finance_webhook_receipts')->get()
        ->map(static fn ($r) => $crypt->decrypt($r->payload, WebhookReceiver::context($r->connection_id, $r->provider_event_id)))->all();
    $dump = json_encode([$plain, DB::table('afina_transactions')->get()->all(), DB::table('afina_events')->get()->all(),
        DB::table('afina_payments')->get()->all(), DB::table('afina_subscriptions')->get()->all()]);

    expect($plain[0])->toContain('pi_3FakeRenewal')
        ->and($dump)->not->toContain('ana.novak')->not->toContain('Ana Novak')->not->toContain('Fake Street');
});

it('refunds one paid period through aFina, leaving the other period untouched', function () {
    stripeBillingDeliver('evt_inv_p1', 'invoice.paid', stripeInvoice('in_1FakePeriod1', 'pi_3FakePeriod1'), 600);
    stripeBillingDeliver('evt_inv_p2', 'invoice.paid', stripeInvoice('in_1FakePeriod2', 'pi_3FakePeriod2'), 60);
    $invoices = $this->app->make(SubscriptionInvoices::class);
    $invoices->allocate($this->connection->id(), 'in_1FakePeriod1', 'scommerce', 'order', '901');
    $invoices->allocate($this->connection->id(), 'in_1FakePeriod2', 'scommerce', 'order', '902');
    $second = stripeInvoicePaymentRow('in_1FakePeriod2');
    $this->http->refundReads = 1490;
    $this->http->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakePeriod2', 'status' => 'pending']));

    $outcome = stripeRefund($second->uuid, 1490, 'refund/period/902');
    $post = stripeRefundPosts($this->http)[0]['params'];
    stripeDeliver(stripeEvent('evt_re_p2', 'refund.updated', stripeRefundObject(['id' => 're_3FakePeriod2', 'amount' => 1490,
        'payment_intent' => 'pi_3FakePeriod2', 'metadata' => $post['metadata']])));
    $refunded = stripeRefundedEvents();

    expect($post)->toMatchArray(['payment_intent' => 'pi_3FakePeriod2', 'amount' => 1490])
        ->and($post['metadata']['afina_payment'])->toBe($second->uuid)
        ->and($outcome->refundId)->not->toBeEmpty()
        ->and($refunded)->toHaveCount(1)
        ->and(json_decode($refunded[0]->payload, true))->toMatchArray(['payment_id' => $second->uuid, 'amount_minor' => 1490, 'invoice_ref' => 'in_1FakePeriod2'])
        ->and((int) stripeFinancePayment($second->uuid)->refunded_minor)->toBe(1490)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod1')->refunded_minor)->toBe(0)
        ->and(stripeInvoicePaymentRow('in_1FakePeriod1')->order_local_id)->toBe('901')
        // A refund never touches the subscription: ending it is the caller's separate cancel().
        ->and(array_filter(stripeRequestLines($this->http), static fn ($l) => str_contains($l, '/v1/subscriptions')))->toBe([]);
});

it('normalizes invoice facts with the PaymentIntent as payment and fact, and failures keyed by invoice and attempt', function () {
    $provider = new StripeProvider();
    $paid = new VerifiedNotification('evt_n1', 'invoice.paid', 'test', '', VerifiedNotification::hashBody('x'),
        ['invoice' => \Elcreator\aFinaStripe\StripeBillingEvents::minimalInvoice(stripeInvoice('in_n1', 'pi_n1')), 'created' => 1796551140]);
    $failed = new VerifiedNotification('evt_n2', 'invoice.payment_failed', 'test', '', VerifiedNotification::hashBody('y'),
        ['invoice' => \Elcreator\aFinaStripe\StripeBillingEvents::minimalInvoice(stripeInvoice('in_n2', 'pi_n2', ['status' => 'open', 'attempt_count' => 2], [])), 'created' => 1796551140]);

    $capture = $provider->normalize($paid)->facts[0];
    $failure = $provider->normalize($failed)->facts[0];

    expect([$capture->kind, $capture->providerFactId, $capture->remotePaymentId, $capture->paymentRef, $capture->invoice->invoiceRef])
        ->toBe([FactKind::CAPTURE, 'pi_n1', 'pi_n1', null, 'in_n1'])
        ->and([$failure->kind, $failure->providerFactId, $failure->remotePaymentId, $failure->invoice->attempt, $failure->reason])
        ->toBe([FactKind::FAILURE, 'failure:in_n2:2', 'in_n2', 2, 'payment_failed'])
        ->and(fn () => $provider->normalize(new VerifiedNotification('evt_n3', 'invoice.paid', 'test', '', VerifiedNotification::hashBody('z'),
            ['invoice' => ['local_ref' => 'x', 'id' => 'in_n3'], 'created' => 1796551140])))->toThrow(QuarantineException::class);
});
