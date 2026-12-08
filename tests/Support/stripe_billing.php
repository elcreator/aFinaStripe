<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/stripe_refunds.php';

/**
 * Stripe Billing around the real kernel subscriptions services. Objects are synthetic, shaped after Stripe's
 * documented Subscription, SubscriptionSchedule, Invoice, InvoicePayment and Price objects of the pinned API
 * version (not recorded from Stripe); prices are the stand's examples, never part of the package.
 */
const STRIPE_SUB = 'sub_1FakeGold';
const STRIPE_PRICE_GOLD = 'price_1FakeGoldMonthly';
const STRIPE_PRICE_SILVER = 'price_1FakeSilverMonthly';
const STRIPE_PRODUCT_GOLD = 'prod_FakeGold';
const STRIPE_PRODUCT_SILVER = 'prod_FakeSilver';
const STRIPE_LOCAL = 'member-42';
const STRIPE_LOCAL_KEY = 'afina_local_ref';

function stripeBillingBoot(): Container
{
    $app = stripeRefundBoot();
    $app->singleton(SubscriptionInvoices::class);
    $app->singleton(SubscriptionStates::class);
    $app->singleton(RecurringPayments::class);

    return $app;
}

/** Start and end of the current period: started five days before the test clock, ends 25 days after it. */
function stripePeriod(): array
{
    $now = Carbon::now()->getTimestamp();

    return [$now - 5 * 86400, $now + 25 * 86400];
}

function stripeIso(int $timestamp): string
{
    return gmdate('Y-m-d\TH:i:s.000\Z', $timestamp);
}

/** A Subscription with one item; $item overrides the item, $over the subscription. */
function stripeSub(array $over = [], array $item = []): array
{
    [$start, $end] = stripePeriod();
    $price = $item['price'] ?? STRIPE_PRICE_GOLD;
    unset($item['price']);

    return $over + [
        'id' => STRIPE_SUB, 'object' => 'subscription', 'livemode' => false, 'status' => 'active', 'customer' => 'cus_FakeMember42',
        'currency' => 'eur', 'cancel_at_period_end' => false, 'cancel_at' => null, 'canceled_at' => null, 'ended_at' => null,
        'collection_method' => 'charge_automatically', 'created' => $start, 'start_date' => $start, 'pending_update' => null,
        'schedule' => null, 'latest_invoice' => 'in_1FakeFirst', 'trial_end' => null, 'trial_start' => null,
        'metadata' => [STRIPE_LOCAL_KEY => STRIPE_LOCAL],
        'items' => ['object' => 'list', 'has_more' => false, 'data' => [$item + [
            'id' => 'si_FakeItem1', 'object' => 'subscription_item', 'quantity' => 1,
            'current_period_start' => $start, 'current_period_end' => $end, 'subscription' => STRIPE_SUB,
            'price' => stripePrice(is_string($price) ? $price : STRIPE_PRICE_GOLD),
        ]]],
    ];
}

function stripePrice(string $id, array $over = []): array
{
    $silver = $id === STRIPE_PRICE_SILVER;

    return $over + [
        'id' => $id, 'object' => 'price', 'active' => true, 'currency' => 'eur', 'type' => 'recurring', 'livemode' => false,
        'product' => $silver ? STRIPE_PRODUCT_SILVER : STRIPE_PRODUCT_GOLD, 'unit_amount' => $silver ? 690 : 1490,
        'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'], 'tax_behavior' => 'inclusive',
    ];
}

/** A schedule that bills gold until the period end and silver from then on. */
function stripeSchedule(array $over = []): array
{
    [$start, $end] = stripePeriod();

    return $over + [
        'id' => 'sub_sched_FakeDown', 'object' => 'subscription_schedule', 'status' => 'active', 'subscription' => STRIPE_SUB,
        'customer' => 'cus_FakeMember42', 'end_behavior' => 'release', 'livemode' => false,
        'current_phase' => ['start_date' => $start, 'end_date' => $end],
        'phases' => [
            ['start_date' => $start, 'end_date' => $end, 'items' => [['price' => STRIPE_PRICE_GOLD, 'quantity' => 1]]],
            ['start_date' => $end, 'end_date' => $end + 30 * 86400, 'items' => [['price' => STRIPE_PRICE_SILVER, 'quantity' => 1]]],
        ],
    ];
}

/**
 * A paid renewal Invoice of the gold price, with the customer's details Stripe puts on an invoice; payments
 * listed (as when included) unless $payments is false.
 */
function stripeInvoice(string $id = 'in_1FakeRenewal', string $intent = 'pi_3FakeRenewal', array $over = [], bool|array $payments = true): array
{
    [$start, $end] = stripePeriod();
    $amount = $over['amount_paid'] ?? 1490;
    $invoice = $over + [
        'id' => $id, 'object' => 'invoice', 'livemode' => false, 'status' => 'paid', 'billing_reason' => 'subscription_cycle',
        'currency' => 'eur', 'amount_due' => $amount, 'amount_paid' => $amount, 'amount_remaining' => 0, 'attempt_count' => 1,
        'attempted' => true, 'next_payment_attempt' => null, 'customer' => 'cus_FakeMember42',
        'customer_email' => STRIPE_FIN_PII_EMAIL, 'customer_name' => STRIPE_FIN_PII_NAME, 'customer_address' => ['line1' => '1 Fake Street'],
        'period_start' => $start - 30 * 86400, 'period_end' => $start,
        'status_transitions' => ['finalized_at' => $start, 'paid_at' => $start + 60, 'marked_uncollectible_at' => null, 'voided_at' => null],
        'parent' => ['type' => 'subscription_details', 'quote_details' => null, 'subscription_details' => [
            'subscription' => STRIPE_SUB, 'metadata' => [STRIPE_LOCAL_KEY => STRIPE_LOCAL],
        ]],
        'lines' => ['object' => 'list', 'has_more' => false, 'data' => [stripeLine(STRIPE_PRICE_GOLD, $amount, $start, $end)]],
    ];

    if ($payments !== false) {
        $invoice['payments'] = ['object' => 'list', 'has_more' => false,
            'data' => is_array($payments) ? $payments : [stripeInvoicePayment($id, $intent, $amount)]];
    }

    return $invoice;
}

function stripeLine(string $price, int $amount, int $start, int $end, bool $proration = false): array
{
    return [
        'id' => 'il_' . substr(md5($price . $amount . $start), 0, 12), 'object' => 'line_item', 'amount' => $amount, 'currency' => 'eur',
        'period' => ['start' => $start, 'end' => $end],
        'pricing' => ['type' => 'price_details', 'price_details' => ['price' => $price, 'product' => $price === STRIPE_PRICE_SILVER ? STRIPE_PRODUCT_SILVER : STRIPE_PRODUCT_GOLD]],
        'parent' => ['type' => 'subscription_item_details', 'subscription_item_details' => [
            'subscription' => STRIPE_SUB, 'subscription_item' => 'si_FakeItem1', 'proration' => $proration, 'invoice_item' => null,
        ]],
    ];
}

function stripeInvoicePayment(string $invoice, string $intent, int $amount, string $status = 'paid'): array
{
    return [
        'id' => 'inpay_' . substr(md5($invoice . $intent), 0, 12), 'object' => 'invoice_payment', 'invoice' => $invoice, 'livemode' => false,
        'amount_paid' => $status === 'paid' ? $amount : null, 'amount_requested' => $amount, 'currency' => 'eur', 'is_default' => true,
        'payment' => ['type' => 'payment_intent', 'payment_intent' => $intent], 'status' => $status,
        'status_transitions' => ['paid_at' => $status === 'paid' ? Carbon::now()->getTimestamp() - 120 : null, 'canceled_at' => null],
    ];
}

/** Delivers a signed event of the test connection created $ago seconds before the test clock. */
function stripeBillingDeliver(string $eventId, string $type, array $object, int $ago = 60): \Elcreator\aFina\Finance\Webhooks\WebhookResponse
{
    return stripeDeliver(stripeEvent($eventId, $type, $object, ['created' => Carbon::now()->getTimestamp() - $ago]));
}

/**
 * Delivers a subscription event after queueing the re-read verify() makes of a subscription of ours: $fresh, by
 * default the event's own object, answered at the test clock.
 */
function stripeSubDeliver(string $eventId, string $type, array $object, int $ago = 60, ?array $fresh = null): \Elcreator\aFina\Finance\Webhooks\WebhookResponse
{
    stripeFinanceHttp()->reply($fresh ?? $object);

    return stripeBillingDeliver($eventId, $type, $object, $ago);
}

function stripeRecurring(): RecurringPayments
{
    return Container::getInstance()->make(RecurringPayments::class);
}

function stripeBillingContext(string $environment = 'test'): ExecutionContext
{
    $connection = stripeFinanceConnectionFor($environment);

    return new ExecutionContext($environment, $connection->id(), $connection->accountKey(), STRIPE_FIN_CORRELATION, 'evo-web-user:42');
}

/** @return list<IntegrationEvent> events of the type, in stream order */
function stripeBillingEvents(string $type): array
{
    return DB::table('afina_events')->where('event_type', $type)->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

function stripeReceiptStatuses(): array
{
    return DB::table('afina_finance_webhook_receipts')->orderBy('id')->pluck('status')->all();
}

function stripeQuarantineReasons(): array
{
    return DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->orderBy('id')->pluck('last_error_code')->all();
}

function stripeInvoicePaymentRow(string $invoice): ?object
{
    return DB::table('afina_payments')->where('create_operation_key', SubscriptionInvoices::key(stripeFinanceConnectionFor('test')->id(), $invoice))->first();
}

/** The requests sent, as "METHOD path" without the query string. */
function stripeRequestLines(FakeStripeHttp $http): array
{
    return array_map(static fn ($r) => strtoupper($r['method']) . ' ' . parse_url($r['url'], PHP_URL_PATH), $http->requests);
}
