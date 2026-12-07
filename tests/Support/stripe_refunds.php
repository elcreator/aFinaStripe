<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundOutcome;
use Elcreator\aFina\Operations\OperationRunner;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/stripe_finance.php';

/** Kernel refunds around the Stripe provider; the manager's permission is granted (no CMS session here). */
function stripeRefundBoot(): Container
{
    $app = stripeFinanceBoot();
    $app->singleton(PaymentRefunder::class, static fn ($app) => new PaymentRefunder(
        $app->make(ConnectionRepository::class),
        $app->make(ProviderRegistry::class),
        $app->make(OperationRunner::class),
        $app->make(PaymentJournal::class),
        static fn (string $permission): bool => true,
    ));

    return $app;
}

/** A payment captured by a verified checkout.session.completed; returns [payment uuid, PaymentIntent id]. */
function stripeRefundCaptured(string $order = '813', int $amount = 12500, string $method = 'card'): array
{
    [$pay, $cs] = stripeFinancePay($order, $amount, $method);
    $intent = 'pi_3FakeRefund' . $order;
    stripeDeliver(stripeSessionEvent('evt_fake_cap_' . $order, 'checkout.session.completed', $cs, $pay, [
        'payment_intent' => $intent, 'amount_total' => $amount, 'allowed_payment_method_types' => [$method],
    ]));

    return [$pay, $intent];
}

function stripeRefund(string $payment, int $amount, string $key = 'refund/813/1/nonce-a', string $reason = 'damaged in transit'): RefundOutcome
{
    return Container::getInstance()->make(PaymentRefunder::class)->refund(
        new RefundInstruction($payment, new Money($amount, 'EUR'), $key, 'manager:7', $reason),
    );
}

/**
 * A synthetic Refund object shaped after Stripe's documented Refund object (not recorded from
 * Stripe), with the card reference Stripe adds in destination_details.
 */
function stripeRefundObject(array $over = []): array
{
    return $over + [
        'id' => 're_3FakeRefund1', 'object' => 'refund', 'amount' => 4000, 'balance_transaction' => 'txn_3FakeRefund1',
        'charge' => 'ch_3FakeCharge1', 'created' => Carbon::now()->getTimestamp() - 30, 'currency' => 'eur',
        'destination_details' => ['card' => ['reference' => '123456789012', 'reference_status' => 'available', 'reference_type' => 'acquirer_reference_number', 'type' => 'refund'], 'type' => 'card'],
        'metadata' => [], 'payment_intent' => 'pi_3FakeRefund813', 'reason' => null, 'receipt_number' => null,
        'source_transfer_reversal' => null, 'status' => 'succeeded', 'transfer_reversal' => null,
    ];
}

/** The Refund Stripe made for the last POST /v1/refunds, echoing its metadata. */
function stripeRefundFor(FakeStripeHttp $http, array $over = []): array
{
    $params = end($http->requests)['params'];

    return stripeRefundObject($over + [
        'amount' => $params['amount'], 'payment_intent' => $params['payment_intent'], 'metadata' => $params['metadata'],
    ]);
}

/** A list page as GET /v1/refunds returns it. */
function stripeRefundList(array $refunds, bool $hasMore = false): array
{
    return ['object' => 'list', 'url' => '/v1/refunds', 'has_more' => $hasMore, 'data' => $refunds];
}

function stripeRefundRow(string $uuid): object
{
    return DB::table('afina_refunds')->where('uuid', $uuid)->first();
}

function stripeRefundedEvents(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentRefunded')->get()->all();
}

function stripeRefundJournal(): array
{
    return DB::table('afina_transactions')->where('type', 'refund')->get()->all();
}

/** @return list<array> the POST /v1/refunds requests sent */
function stripeRefundPosts(FakeStripeHttp $http): array
{
    return array_values(array_filter($http->requests, static fn ($r) => $r['method'] === 'post' && str_ends_with($r['url'], '/v1/refunds')));
}
