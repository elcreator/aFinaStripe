<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFinaStripe\aFinaStripeServiceProvider;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_billing.php';

/*
 * Refunds made in the Stripe Dashboard of a subscription period: recorded from the webhook (webhook mode) or held
 * and adopted by the site refund (manual mode), and never sent a second time by the site.
 */

beforeEach(function () {
    $this->app = stripeBillingBoot();
    $this->http = stripeFinanceHttp();
    $this->connection = stripeFinanceConnectionFor('test');

    // Two paid periods, allocated to their orders 901 and 902.
    stripeBillingDeliver('evt_inv_p1', 'invoice.paid', stripeInvoice('in_1FakePeriod1', 'pi_3FakePeriod1'), 600);
    stripeBillingDeliver('evt_inv_p2', 'invoice.paid', stripeInvoice('in_1FakePeriod2', 'pi_3FakePeriod2'), 60);
    $invoices = $this->app->make(SubscriptionInvoices::class);
    $invoices->allocate($this->connection->id(), 'in_1FakePeriod1', 'scommerce', 'order', '901');
    $invoices->allocate($this->connection->id(), 'in_1FakePeriod2', 'scommerce', 'order', '902');
    $this->second = stripeInvoicePaymentRow('in_1FakePeriod2');
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Switches the registered provider, which the kernel registry keeps once resolved, as the setting would at boot. */
function stripeDashboardMode(string $mode): void
{
    $provider = \Illuminate\Container\Container::getInstance()->make(StripeProvider::class);
    (new ReflectionProperty(StripeProvider::class, 'dashboardRefunds'))->setValue($provider, (new StripeProvider(null, 300, $mode))->dashboardRefunds());
}

/** A refund made in the Dashboard: no aFina metadata. */
function stripeDashboardRefund(array $over = []): array
{
    return stripeRefundObject($over + ['id' => 're_3FakeDash2', 'payment_intent' => 'pi_3FakePeriod2', 'amount' => 1490, 'charge' => 'ch_3FakePeriod2']);
}

/** The reads verify() makes to link a Dashboard refund: its PaymentIntent (no aFina metadata), then the invoice it paid. */
function stripeDashboardLinkReads(string $intent = 'pi_3FakePeriod2', string $invoice = 'in_1FakePeriod2', bool $ours = true): void
{
    $object = stripeInvoice($invoice, $intent);

    if (!$ours) {
        $object['parent']['subscription_details']['metadata'] = [];
    }

    stripeFinanceHttp()->reply(['id' => $intent, 'object' => 'payment_intent', 'livemode' => false, 'status' => 'succeeded', 'metadata' => []])
        ->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false,
            'data' => [['invoice' => $object] + stripeInvoicePayment($invoice, $intent, 1490)]]);
}

/** The PaymentIntent of the second period as refund() reads it. */
function stripePeriodIntent(int $received = 1490): array
{
    return ['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'currency' => 'eur', 'amount_received' => $received];
}

function stripeRefundedPayloads(): array
{
    return array_map(static fn ($e) => json_decode($e->payload, true), stripeRefundedEvents());
}

it('records a Dashboard refund of one period on that period\'s order only (webhook mode, the default)', function () {
    stripeDashboardLinkReads();

    $response = stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()));
    $refunded = stripeRefundedPayloads();

    expect($response->outcome)->toBe('accepted')
        ->and(stripeReceiptStatuses())->toBe(['done', 'done', 'done'])
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/payment_intents/pi_3FakePeriod2', 'GET /v1/invoice_payments'])
        ->and($this->http->requests[1]['params'])->toBe([
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_3FakePeriod2'], 'expand' => ['data.invoice'], 'limit' => 100,
        ])
        ->and($refunded)->toHaveCount(1)
        ->and($refunded[0])->toMatchArray(['payment_id' => $this->second->uuid, 'amount_minor' => 1490])
        ->and($refunded[0]['allocations'][0])->toMatchArray(['order_local_id' => '902'])
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(1490)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod1')->refunded_minor)->toBe(0)
        ->and(DB::table('afina_refunds')->value('provider_refund_id'))->toBe('re_3FakeDash2');
});

it('pages the invoice payments to the end before deciding, linking an invoice of ours on a later page', function () {
    $foreign = stripeInvoice('in_1FakeOther', 'pi_3FakePeriod2');
    $foreign['parent']['subscription_details']['metadata'] = [];
    $this->http->reply(['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'metadata' => []])
        ->reply(['object' => 'list', 'has_more' => true, 'data' => [['id' => 'inpay_FakeOther', 'invoice' => $foreign]
            + stripeInvoicePayment('in_1FakeOther', 'pi_3FakePeriod2', 1490)]])
        ->reply(['object' => 'list', 'has_more' => false, 'data' => [['invoice' => stripeInvoice('in_1FakePeriod2', 'pi_3FakePeriod2')]
            + stripeInvoicePayment('in_1FakePeriod2', 'pi_3FakePeriod2', 1490)]]);

    stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()));

    expect(stripeRequestLines($this->http))->toBe(['GET /v1/payment_intents/pi_3FakePeriod2', 'GET /v1/invoice_payments', 'GET /v1/invoice_payments'])
        ->and($this->http->requests[2]['params']['starting_after'])->toBe('inpay_FakeOther')
        ->and(stripeRefundedPayloads())->toHaveCount(1)
        ->and(stripeRefundedPayloads()[0]['allocations'][0])->toMatchArray(['order_local_id' => '902']);
});

it('ignores a Dashboard refund of a PaymentIntent that pays no invoice of ours', function (bool $listed) {
    $listed
        ? stripeDashboardLinkReads('pi_3FakeForeign', 'in_1FakeForeign', false)
        : $this->http->reply(['id' => 'pi_3FakeForeign', 'object' => 'payment_intent', 'livemode' => false, 'metadata' => []])
            ->reply(['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false, 'data' => []]);

    stripeDeliver(stripeEvent('evt_re_foreign', 'refund.created', stripeDashboardRefund(['id' => 're_3FakeForeign', 'payment_intent' => 'pi_3FakeForeign'])));

    expect(stripeReceiptStatuses())->toBe(['done', 'done', 'done'])
        ->and(stripeRefundJournal())->toBe([])
        ->and(stripeRefundedEvents())->toBe([]);
})->with(['an invoice of another integration' => [true], 'no invoice' => [false]]);

it('asks Stripe to retry a Dashboard refund while the invoice of its PaymentIntent cannot be read', function () {
    $this->http->reply(['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'metadata' => []])->timeout();

    expect(stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()))->status)->toBe(503)
        ->and(stripeRefundJournal())->toBe([]);
});

it('quarantines a Dashboard refund it cannot link for sure', function (Closure $arrange, string $code) {
    $this->http->reply(['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'metadata' => []]);
    $arrange($this->http);

    stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()));

    expect(stripeQuarantineReasons())->toBe([$code])->and(stripeRefundJournal())->toBe([]);
})->with([
    'two invoices of ours' => [fn (FakeStripeHttp $h) => $h->reply(['object' => 'list', 'has_more' => false, 'data' => [
        ['invoice' => stripeInvoice('in_1FakePeriod1', 'pi_3FakePeriod2')] + stripeInvoicePayment('in_1FakePeriod1', 'pi_3FakePeriod2', 1490),
        ['invoice' => stripeInvoice('in_1FakePeriod2', 'pi_3FakePeriod2')] + stripeInvoicePayment('in_1FakePeriod2', 'pi_3FakePeriod2', 1490),
    ]]), 'invalid_event'],
    'more pages than the bound' => [function (FakeStripeHttp $h) {
        for ($i = 0; $i < 10; $i++) {
            $h->reply(['object' => 'list', 'has_more' => true, 'data' => [['id' => 'inpay_FakeOther' . $i,
                'invoice' => stripeInvoice('in_1FakeOther' . $i, 'pi_3FakePeriod2', ['parent' => null])] + stripeInvoicePayment('in_1FakeOther' . $i, 'pi_3FakePeriod2', 1490)]]);
        }
    }, 'invalid_event'],
    'a malformed page' => [fn (FakeStripeHttp $h) => $h->reply(['object' => 'list', 'has_more' => true, 'data' => []]), 'invalid_event'],
    'a key without read access to invoices' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('invalid_request_error',
        'The provided key does not have the required permissions for this endpoint.'), 403), 'invoice_read_forbidden'],
]);

it('holds a Dashboard refund in manual mode, and the site refund of that period adopts it without a second refund', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardLinkReads();
    stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()));

    expect(stripeQuarantineReasons())->toBe(['dashboard_refund_held'])->and(stripeRefundedEvents())->toBe([]);

    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeDashboardRefund()]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeDashboardRefund(['metadata' => end($this->http->requests)['params']['metadata']]));
    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');
    $adopt = $this->http->requests[2];
    $operationKey = DB::table('afina_refunds')->where('uuid', $outcome->refundId)->value('idempotency_key');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2', 'POST /v1/refunds/re_3FakeDash2'])
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and($adopt['params'])->toBe(['metadata' => ['afina_refund' => $outcome->refundId, 'afina_payment' => $this->second->uuid]])
        ->and($this->http->header(2, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey($operationKey . '|adopt|re_3FakeDash2'))
        ->and(stripeRefundedPayloads())->toHaveCount(1)
        ->and(stripeRefundedPayloads()[0]['allocations'][0])->toMatchArray(['order_local_id' => '902'])
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod1')->refunded_minor)->toBe(0);

    // Stripe's event for the metadata now links to the adopted refund: nothing more is recorded.
    stripeDeliver(stripeEvent('evt_re_dash_u', 'refund.updated', stripeDashboardRefund(['metadata' => $adopt['params']['metadata']])));

    expect(stripeRefundedEvents())->toHaveCount(1)->and(stripeRefundJournal())->toHaveCount(1);
});

it('refuses a site refund that Stripe can no longer cover after a Dashboard refund, without sending it', function (string $mode, int $dashboard, string $code) {
    stripeDashboardMode($mode);
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => $dashboard])]))->reply(stripePeriodIntent());

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe($code)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2'])
        ->and(stripeRefundedEvents())->toBe([]);
})->with([
    'a partial Dashboard refund, webhook mode' => [StripeProvider::DASHBOARD_WEBHOOK, 500, 'refund_exceeds_remaining'],
    'a partial Dashboard refund, manual mode' => [StripeProvider::DASHBOARD_MANUAL, 500, 'refund_exceeds_remaining'],
]);

it('adopts in webhook mode a full Dashboard refund whose webhook has not arrived yet, which the webhook then confirms', function () {
    $this->http->reply(stripeRefundList([stripeDashboardRefund()]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeDashboardRefund(['metadata' => end($this->http->requests)['params']['metadata']]));

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');
    stripeDashboardLinkReads();
    stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund()));

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and(stripeRefundJournal())->toHaveCount(1);
});

it('refuses in manual mode a refund that may or may not be a Dashboard refund of the same amount, and sends it in webhook mode', function (string $mode, ?string $code) {
    stripeDashboardMode($mode);
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');

    expect($outcome->errorCode)->toBe($code)
        ->and(stripeRefundPosts($this->http))->toHaveCount($code === null ? 1 : 0);
})->with([
    'manual: Stripe could cover both, so which one is meant is not proven' => [StripeProvider::DASHBOARD_MANUAL, 'dashboard_refund_unconfirmed'],
    'webhook: an unmarked refund is recorded by its webhook' => [StripeProvider::DASHBOARD_WEBHOOK, null],
]);

it('sends what Stripe still covers, counting pending refunds and not failed ones', function () {
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['id' => 're_3FakeFailed', 'amount' => 1490, 'status' => 'failed']),
        stripeDashboardRefund(['id' => 're_3FakePend', 'amount' => 490, 'status' => 'pending'])]))
        ->reply(['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'currency' => 'eur', 'amount_received' => 1490])
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));

    $outcome = stripeRefund($this->second->uuid, 1000, 'refund/period/902/part');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and(stripeRefundPosts($this->http)[0]['params']['amount'])->toBe(1000);
});

it('refuses without sending when the refunds cannot be read in full', function (Closure $arrange, string $code) {
    $arrange($this->http);

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe($code)
        ->and(stripeRefundPosts($this->http))->toBe([]);
})->with([
    'a timeout' => [fn (FakeStripeHttp $h) => $h->timeout(), 'connection_error'],
    'a Stripe 5xx' => [fn (FakeStripeHttp $h) => $h->reply(stripeError('api_error', 'boom'), 500), 'stripe_retryable'],
    'a cut-short page' => [fn (FakeStripeHttp $h) => $h->reply(stripeRefundList([], true)), 'refund_lookup_incomplete'],
    'an unknown refund status' => [fn (FakeStripeHttp $h) => $h->reply(stripeRefundList([stripeDashboardRefund(['status' => 'something_new'])])), 'refund_status_unknown'],
    'a refund in another currency' => [fn (FakeStripeHttp $h) => $h->reply(stripeRefundList([stripeDashboardRefund(['amount' => 1, 'currency' => 'usd'])])), 'currency_mismatch'],
]);

it('adopts a Dashboard refund that Stripe reports as already refunded on the POST', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([]))
        ->reply(['id' => 'pi_3FakePeriod2', 'object' => 'payment_intent', 'livemode' => false, 'currency' => 'eur', 'amount_received' => 1490])
        ->reply(stripeError('invalid_request_error', 'Charge has already been refunded.', 'charge_already_refunded'), 400)
        ->reply(stripeRefundList([stripeDashboardRefund()]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeDashboardRefund(['metadata' => end($this->http->requests)['params']['metadata']]));

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2', 'POST /v1/refunds',
            'GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2', 'POST /v1/refunds/re_3FakeDash2']);
});

it('answers unknown when the adoption write may have landed, and the retry finds it without a second refund', function () {
    $this->http->reply(stripeRefundList([stripeDashboardRefund()]))->reply(stripePeriodIntent())->timeout();
    $lost = stripeRefund($this->second->uuid, 1490, 'refund/period/902');
    $metadata = end($this->http->requests)['params']['metadata'];

    $this->http->reply(stripeRefundList([stripeDashboardRefund(['metadata' => $metadata])]));
    $retry = stripeRefund($this->second->uuid, 1490, 'refund/period/902');

    expect($lost->status)->toBe(RefundStatus::UNKNOWN)
        ->and($retry->refundId)->toBe($lost->refundId)
        ->and($retry->status)->toBe(RefundStatus::CONFIRMED)
        ->and($retry->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('reads the Dashboard refund mode from the package settings, webhook by default and manual for anything unknown', function () {
    expect(aFinaStripeServiceProvider::defaults()['refunds']['dashboard'])->toBe(StripeProvider::DASHBOARD_WEBHOOK)
        ->and((new StripeProvider())->dashboardRefunds())->toBe(StripeProvider::DASHBOARD_WEBHOOK)
        ->and((new StripeProvider(null, 300, 'manual'))->dashboardRefunds())->toBe(StripeProvider::DASHBOARD_MANUAL)
        ->and((new StripeProvider(null, 300, 'Webhook '))->dashboardRefunds())->toBe(StripeProvider::DASHBOARD_MANUAL);
});
