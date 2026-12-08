<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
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

/** Delivers a Dashboard refund of the second period with the reads verify() makes to link it. */
function stripeDashboardDeliver(string $eventId, array $over = [], string $type = 'refund.created'): void
{
    stripeDashboardLinkReads();
    stripeDeliver(stripeEvent($eventId, $type, stripeDashboardRefund($over)));
}

/** Stripe's answer to the adoption write: the refund with the metadata just sent. */
function stripeAdoptedReply(FakeStripeHttp $http, array $over = []): Closure
{
    return static fn () => ['metadata' => end($http->requests)['params']['metadata']] + stripeDashboardRefund($over);
}

/** @return list<string> refunds whose metadata the provider wrote */
function stripeAdoptions(FakeStripeHttp $http): array
{
    return array_values(array_map(static fn ($r) => basename(parse_url($r['url'], PHP_URL_PATH)),
        array_filter($http->requests, static fn ($r) => $r['method'] === 'post' && preg_match('#/v1/refunds/re_#', $r['url']))));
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

it('refuses in webhook mode a site refund of a full Dashboard refund whose webhook has not arrived yet, which the webhook then records', function () {
    $this->http->reply(stripeRefundList([stripeDashboardRefund()]))->reply(stripePeriodIntent());

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');
    $lines = stripeRequestLines($this->http);
    stripeDashboardDeliver('evt_re_dash');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe('already_refunded')
        ->and($lines)->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2'])
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and(stripeAdoptions($this->http))->toBe([])
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(1490);
});

it('adopts in manual mode the held partial Dashboard refund of exactly the requested amount', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))
        ->reply(stripePeriodIntent())
        ->replyUsing(stripeAdoptedReply($this->http, ['amount' => 745]));

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');
    $metadata = $this->http->requests[2]['params']['metadata'];

    expect(stripeQuarantineReasons())->toBe(['dashboard_refund_held'])
        ->and($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2', 'POST /v1/refunds/re_3FakeDash2'])
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and($metadata)->toBe(['afina_refund' => $outcome->refundId, 'afina_payment' => $this->second->uuid])
        ->and(stripeRefundedPayloads())->toHaveCount(1)
        ->and(stripeRefundedPayloads()[0])->toMatchArray(['amount_minor' => 745, 'provider_ref' => 're_3FakeDash2'])
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(745);

    // Its event with the metadata links to the adopted refund: nothing more is recorded.
    stripeDeliver(stripeEvent('evt_re_dash_u', 'refund.updated', stripeDashboardRefund(['amount' => 745, 'metadata' => $metadata])));

    expect(stripeRefundedEvents())->toHaveCount(1)->and(stripeRefundJournal())->toHaveCount(1);
});

it('never adopts a Dashboard refund that aFina already recorded, and sends the site refund as a new one', function (string $mode) {
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    stripeDashboardMode($mode);
    $this->http->requests = [];
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeSite')
        ->and(stripeAdoptions($this->http))->toBe([])
        ->and(stripeRefundPosts($this->http))->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(2)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(1490);
})->with(['manual mode' => [StripeProvider::DASHBOARD_MANUAL], 'webhook mode' => [StripeProvider::DASHBOARD_WEBHOOK]]);

it('answers unknown in manual mode, adopting nothing, when aFina cannot confirm the Dashboard refund is still unrecorded', function (Closure $arrange) {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    $arrange->call($this);
    $sent = count($this->http->requests);

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');

    expect($outcome->status)->toBe(RefundStatus::UNKNOWN)
        ->and(stripeAdoptions($this->http))->toBe([])
        ->and(array_slice(stripeRequestLines($this->http), $sent, 2))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2'])
        ->and(array_filter(array_slice(stripeRequestLines($this->http), $sent), static fn ($l) => str_starts_with($l, 'POST')))->toBe([])
        ->and($this->http->pending())->toBe(0);
})->with([
    'recorded by its webhook while the refund runs' => [function () {
        $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))
            ->replyUsing(function () {
                // As after a switch to webhook mode: the receipt is processed between the listing and the adoption.
                stripeDashboardMode(StripeProvider::DASHBOARD_WEBHOOK);
                stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', stripeDashboardRefund(['amount' => 745])));
                stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
                expect(stripeRefundedEvents())->toHaveCount(1);

                return stripePeriodIntent();
            });
        stripeDashboardLinkReads();
    }],
    'aFina\'s refunds cannot be read' => [function () {
        $provider = \Illuminate\Container\Container::getInstance()->make(StripeProvider::class);
        (new ReflectionProperty(StripeProvider::class, 'refunds'))->setValue($provider, new RefundQueries('afina_missing_connection'));
        $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))->reply(stripePeriodIntent());
    }],
    'another site refund of that amount may be adopting it' => [function () {
        $this->http->reply(stripeRefundList([]))->reply(stripePeriodIntent())->timeout();
        expect(stripeRefund($this->second->uuid, 745, 'refund/period/902/first')->status)->toBe(RefundStatus::UNKNOWN);
        $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))->reply(stripePeriodIntent());
    }],
]);

it('adopts two partial Dashboard refunds in manual mode, each by the site refund of its amount', function (int $first, int $second) {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    $older = stripeDashboardRefund(['id' => 're_3FakeDashA', 'amount' => $first, 'created' => Carbon::now()->getTimestamp() - 300]);
    $newer = stripeDashboardRefund(['id' => 're_3FakeDashB', 'amount' => $second]);
    stripeDashboardDeliver('evt_re_dash_a', $older);
    stripeDashboardDeliver('evt_re_dash_b', $newer);
    [$adopted, $other] = $first === $second ? [$older, $newer] : [$newer, $older];
    $this->http->requests = [];

    // Newest first, as Stripe lists them.
    $this->http->reply(stripeRefundList([$newer, $older]))->reply(stripePeriodIntent())
        ->replyUsing(fn () => ['metadata' => end($this->http->requests)['params']['metadata']] + $adopted);
    $one = stripeRefund($this->second->uuid, $second, 'refund/period/902/one');
    $marked = ['metadata' => ['afina_refund' => $one->refundId, 'afina_payment' => $this->second->uuid]] + $adopted;

    $this->http->reply(stripeRefundList($adopted === $newer ? [$marked, $other] : [$other, $marked]))->reply(stripePeriodIntent())
        ->replyUsing(fn () => ['metadata' => end($this->http->requests)['params']['metadata']] + $other);
    $two = stripeRefund($this->second->uuid, $first, 'refund/period/902/two');

    expect(stripeQuarantineReasons())->toBe(['dashboard_refund_held', 'dashboard_refund_held'])
        ->and([$one->status, $two->status])->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and([$one->providerRefundId, $two->providerRefundId])->toBe([$adopted['id'], $other['id']])
        ->and(stripeAdoptions($this->http))->toBe([$adopted['id'], $other['id']])
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and(stripeRefundedEvents())->toHaveCount(2)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe($first + $second);
})->with([
    'different amounts: the exact match, not the only one' => [500, 300],
    'equal amounts: the oldest first' => [500, 500],
]);

it('sends in manual mode a site refund of another amount than the held Dashboard refund as a new refund', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash', ['amount' => 500]);
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 500])]))
        ->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));

    $outcome = stripeRefund($this->second->uuid, 300, 'refund/period/902/part');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeSite')
        ->and(stripeAdoptions($this->http))->toBe([])
        ->and(stripeRefundPosts($this->http)[0]['params']['amount'])->toBe(300);
});

it('refuses in webhook mode, unreserved, a site refund asked while a Dashboard refund awaits its webhook', function (array $recorded, int $dashboard, int $site) {
    foreach ($recorded as $n => $amount) {
        stripeDashboardDeliver('evt_re_rec' . $n, ['id' => 're_3FakeRec' . $n, 'amount' => $amount]);
    }

    $before = (int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor;
    $listed = [stripeDashboardRefund(['amount' => $dashboard])];

    foreach ($recorded as $n => $amount) {
        $listed[] = stripeDashboardRefund(['id' => 're_3FakeRec' . $n, 'amount' => $amount]);
    }

    $this->http->requests = [];
    $this->http->reply(stripeRefundList($listed))->reply(stripePeriodIntent());

    $outcome = stripeRefund($this->second->uuid, $site, 'refund/period/902/site');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe('dashboard_refund_unrecorded')
        ->and(stripeRefundRow($outcome->refundId)->status)->toBe(RefundStatus::FAILED)
        ->and(stripeRequestLines($this->http))->toBe(['GET /v1/refunds', 'GET /v1/payment_intents/pi_3FakePeriod2'])
        ->and(stripeRefundedEvents())->toHaveCount(count($recorded));

    stripeDashboardDeliver('evt_re_dash', ['amount' => $dashboard]);

    expect(stripeRefundedEvents())->toHaveCount(count($recorded) + 1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe($before + $dashboard);

    // Once the Dashboard refund shows, a refund on top of it is a deliberate new one.
    $this->http->reply(stripeRefundList($listed))->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));
    $again = stripeRefund($this->second->uuid, $site, 'refund/period/902/again');

    expect($again->status)->toBe(RefundStatus::CONFIRMED)
        ->and($again->providerRefundId)->toBe('re_3FakeSite')
        ->and(stripeRefundPosts($this->http))->toHaveCount(1)
        ->and(stripeAdoptions($this->http))->toBe([]);
})->with([
    'the same partial amount' => [[], 745, 745],
    'another amount' => [[], 500, 300],
    'a second partial next to a recorded one' => [[500], 300, 300],
]);

it('records nothing in manual mode from a replayed held receipt, and the site refund adopts the Dashboard refund once', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    $receipt = (int) DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->value('id');
    $quarantine = $this->app->make(ReceiptQuarantine::class);

    expect($quarantine->replay($receipt, 'test'))->toBe(['status' => 'quarantined', 'code' => 'dashboard_refund_held'])
        ->and(stripeRefundJournal())->toBe([]);

    $this->http->reply(stripeRefundList([stripeDashboardRefund(['amount' => 745])]))
        ->reply(stripePeriodIntent())
        ->replyUsing(stripeAdoptedReply($this->http, ['amount' => 745]));
    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');

    // A replay after the adoption still records nothing: the stored event has no aFina metadata.
    expect($quarantine->replay($receipt, 'test'))->toBe(['status' => 'quarantined', 'code' => 'dashboard_refund_held'])
        ->and($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toBe('re_3FakeDash2')
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(745);
});

it('records no money in manual mode from a Dashboard refund that has not succeeded', function (string $status) {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash', ['status' => $status], $status === 'failed' ? 'refund.failed' : 'refund.updated');

    expect(stripeQuarantineReasons())->toBe([])
        ->and(stripeReceiptStatuses())->toBe(['done', 'done', 'done'])
        ->and(stripeRefundJournal())->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(0);
})->with(['pending', 'requires_action', 'failed', 'canceled']);

it('still reports in manual mode the failure of a Dashboard refund recorded before, for an operator', function () {
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash_f', ['amount' => 745, 'status' => 'failed'], 'refund.failed');

    expect(stripeQuarantineReasons())->toBe(['refund_reversed'])
        ->and(stripeRefundedEvents())->toHaveCount(1);
});

it('applies the Dashboard refund mode when a receipt is processed, not when it arrived', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    $receipt = (int) DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->value('id');

    stripeDashboardMode(StripeProvider::DASHBOARD_WEBHOOK);

    expect($this->app->make(ReceiptQuarantine::class)->replay($receipt, 'test'))->toBe(['status' => 'done', 'code' => null])
        ->and(stripeRefundedPayloads())->toHaveCount(1)
        ->and(stripeRefundedPayloads()[0])->toMatchArray(['amount_minor' => 745, 'provider_ref' => 're_3FakeDash2']);
});

it('looks again in webhook mode after Stripe\'s charge_already_refunded and refuses, leaving the Dashboard refund to its webhook', function () {
    $this->http->reply(stripeRefundList([]))
        ->reply(stripePeriodIntent())
        ->reply(stripeError('invalid_request_error', 'Charge has already been refunded.', 'charge_already_refunded'), 400)
        ->reply(stripeRefundList([stripeDashboardRefund()]))
        ->reply(stripePeriodIntent());

    $outcome = stripeRefund($this->second->uuid, 1490, 'refund/period/902');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe('already_refunded')
        ->and(stripeAdoptions($this->http))->toBe([]);
});

it('answers recorded elsewhere for a refund carrying its metadata that aFina recorded under another refund', function () {
    stripeDashboardDeliver('evt_re_dash', ['amount' => 745]);
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    // Adopted for this refund in a race with its webhook: the metadata names it, aFina holds it as the Dashboard refund.
    $this->http->replyUsing(fn () => stripeRefundList([stripeDashboardRefund(['amount' => 745, 'metadata' => [
        'afina_refund' => DB::table('afina_refunds')->orderByDesc('id')->value('uuid'), 'afina_payment' => $this->second->uuid]])]));

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');

    expect($outcome->status)->toBe(RefundStatus::FAILED)
        ->and($outcome->errorCode)->toBe(RefundResult::RECORDED_ELSEWHERE)
        ->and($outcome->providerRefundId)->toBeNull()
        ->and(stripeRefundPosts($this->http))->toBe([])
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(745);
});

it('ends an adoption that loses the kernel claim to a webhook as recorded elsewhere, recording the money once', function () {
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
    $dashboard = stripeDashboardRefund(['amount' => 745]);
    $this->http->reply(stripeRefundList([$dashboard]))
        ->reply(stripePeriodIntent())
        ->replyUsing(function () use ($dashboard) {
            $metadata = end($this->http->requests)['params']['metadata'];
            // After the re-check, before Stripe answers the adoption: a process still in webhook mode records it.
            stripeDashboardMode(StripeProvider::DASHBOARD_WEBHOOK);
            stripeDeliver(stripeEvent('evt_re_dash', 'refund.created', $dashboard));
            stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);

            return ['metadata' => $metadata] + $dashboard;
        });
    stripeDashboardLinkReads();

    $outcome = stripeRefund($this->second->uuid, 745, 'refund/period/902/half');
    $metadata = $this->http->requests[2]['params']['metadata'];

    expect($outcome->status)->toBe(RefundStatus::UNKNOWN)
        ->and($outcome->errorCode)->toBe(RefundResult::RECORDED_ELSEWHERE)
        ->and($outcome->providerRefundId)->toBeNull()
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and(stripeRefundJournal())->toHaveCount(1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(745);

    // Recovery looks it up: the Stripe refund with this refund's metadata is the Dashboard refund's, so it is released.
    $this->http->reply(stripeRefundList([['metadata' => $metadata] + $dashboard]));
    $this->app->make(PaymentRefunder::class)->recover();
    $released = stripeRefundRow($outcome->refundId);

    expect($released->status)->toBe(RefundStatus::FAILED)
        ->and($released->error_code)->toBe(RefundResult::RECORDED_ELSEWHERE)
        ->and($this->http->pending())->toBe(0)
        ->and(stripeRefundPosts($this->http))->toBe([]);

    // Stripe's event for the metadata names this refund for a Stripe refund the Dashboard refund holds: never relinked.
    stripeDeliver(stripeEvent('evt_re_dash_u', 'refund.updated', ['metadata' => $metadata] + $dashboard));

    expect(stripeQuarantineReasons())->toBe(['refund_mismatch'])
        ->and(stripeRefundRow($outcome->refundId)->status)->toBe(RefundStatus::FAILED)
        ->and(stripeRefundedEvents())->toHaveCount(1)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(745);
});

it('reserves a pending Dashboard refund in webhook mode, so a site refund of the rest goes out, and records it once on success', function () {
    $pending = stripeDashboardRefund(['amount' => 745, 'status' => 'pending']);
    stripeDashboardDeliver('evt_re_dash_p', $pending);
    $row = DB::table('afina_refunds')->where('provider_refund_id', 're_3FakeDash2')->first();

    expect($row->status)->toBe(RefundStatus::PENDING)
        ->and((int) $row->amount_minor)->toBe(745)
        ->and(stripeRefundedEvents())->toBe([])
        ->and(stripeRefundJournal())->toBe([]);

    // More than is left next to the reservation is refused by aFina before Stripe is asked.
    expect(fn () => stripeRefund($this->second->uuid, 1490, 'refund/period/902/all'))->toThrow(RefundRefusedException::class);

    $this->http->requests = [];
    $this->http->reply(stripeRefundList([$pending]))->reply(stripePeriodIntent())
        ->replyUsing(fn () => stripeRefundFor($this->http, ['id' => 're_3FakeSite']));
    $site = stripeRefund($this->second->uuid, 745, 'refund/period/902/rest');

    expect($site->status)->toBe(RefundStatus::CONFIRMED)
        ->and(stripeRefundPosts($this->http))->toHaveCount(1);

    stripeDashboardDeliver('evt_re_dash_s', ['amount' => 745], 'refund.updated');

    expect(stripeRefundRow($row->uuid)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(stripeRefundedEvents())->toHaveCount(2)
        ->and((int) stripeInvoicePaymentRow('in_1FakePeriod2')->refunded_minor)->toBe(1490);
});

it('releases a pending Dashboard refund in webhook mode when it fails', function (string $status) {
    stripeDashboardDeliver('evt_re_dash_p', ['amount' => 745, 'status' => $status]);
    stripeDashboardDeliver('evt_re_dash_f', ['amount' => 745, 'status' => 'failed'], 'refund.failed');

    expect(DB::table('afina_refunds')->where('provider_refund_id', 're_3FakeDash2')->value('status'))->toBe(RefundStatus::FAILED)
        ->and(stripeRefundedEvents())->toBe([]);
})->with(['pending', 'requires_action']);

it('sends what Stripe still covers, counting pending refunds and not failed ones, of aFina or not', function () {
    $this->http->reply(stripeRefundList([stripeDashboardRefund(['id' => 're_3FakeFailed', 'amount' => 1490, 'status' => 'failed']),
        stripeDashboardRefund(['id' => 're_3FakePend', 'amount' => 490, 'status' => 'pending',
            'metadata' => ['afina_refund' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'afina_payment' => $this->second->uuid]])]))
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
    stripeDashboardMode(StripeProvider::DASHBOARD_MANUAL);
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
