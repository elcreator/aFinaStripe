<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PendingPayment;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/stripe_finance.php';

/** Checkout Sessions and PaymentIntents as a status lookup reads them: synthetic, of the documented shape. */

const STRIPE_STATE_INTENT = 'pi_3FakeIntent1';

function stripeStateSession(string $session, string $payment, string $status, array $over = []): array
{
    return $over + [
        'id' => $session, 'object' => 'checkout.session', 'livemode' => false, 'mode' => 'payment',
        'status' => $status, 'payment_status' => $status === 'complete' ? 'paid' : 'unpaid',
        'payment_intent' => $status === 'complete' ? STRIPE_STATE_INTENT : null,
        'amount_total' => 12500, 'currency' => 'eur', 'allowed_payment_method_types' => ['card'],
        'client_reference_id' => $payment, 'metadata' => ['afina_payment_id' => $payment],
        'expires_at' => Carbon::now()->getTimestamp() + 80000, 'customer_details' => ['email' => STRIPE_FIN_PII_EMAIL],
        'url' => $status === 'open' ? 'https://checkout.stripe.com/c/pay/' . $session : null,
    ];
}

/** The PaymentIntent of a completed session with its latest charge expanded; $status `succeeded`, `processing` or `requires_payment_method`. */
function stripeStateIntent(string $status = 'succeeded', string $method = 'card', array $over = [], array $charge = []): array
{
    return $over + [
        'id' => STRIPE_STATE_INTENT, 'object' => 'payment_intent', 'livemode' => false, 'status' => $status,
        'amount' => 12500, 'amount_received' => $status === 'succeeded' ? 12500 : 0, 'currency' => 'eur', 'payment_method_types' => [$method],
        'last_payment_error' => $status === 'requires_payment_method' ? ['code' => 'insufficient_funds', 'message' => 'Refused for ' . STRIPE_FIN_PII_NAME] : null,
        'latest_charge' => $charge + [
            'id' => 'ch_3FakeCharge1', 'object' => 'charge', 'created' => Carbon::parse('2026-12-06 09:30:00')->getTimestamp(),
            'status' => ['succeeded' => 'succeeded', 'processing' => 'pending'][$status] ?? 'failed', 'payment_method_details' => ['type' => $method],
        ],
    ];
}

function stripeStateRequest(string $payment, array $row = [], ?ExecutionContext $context = null, ?string $secret = STRIPE_FAKE_SECRET_KEY): PaymentStatusRequest
{
    $stored = stripeFinancePayment($payment);
    $connection = Container::getInstance()->make(ConnectionRepository::class)->get($stored->connection_id);

    return new PaymentStatusRequest($connection, $context ?? new ExecutionContext('test', $connection->id(), $connection->accountKey(), STRIPE_FIN_CORRELATION),
        new ScopedCredentials(static fn () => ['secret_key' => $secret]), PendingPayment::fromRow((object) ($row + (array) $stored)));
}

/** The scheduled lookup (`afina:finance:recover`) of every due payment, an hour later. */
function stripeStatePoll(): int
{
    Carbon::setTestNow(Carbon::now()->addHour());

    return Container::getInstance()->make(PendingPayments::class)->poll();
}

/** An operator's cancel through the kernel. */
function stripeStateCancel(string $payment): string
{
    return Container::getInstance()->make(PaymentCancels::class)->cancel($payment, 'evo-manager:1', 'The customer pays another way.');
}

function stripeStateOperation(string $payment): object
{
    return DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', 'payment:' . $payment)->first();
}

/** @return list<string> requests after the create, e.g. `POST expire` */
function stripeStateRequests(): array
{
    $lines = array_map(static fn ($r) => strtoupper($r['method']) . ' ' . match (true) {
        str_ends_with($r['url'], '/expire') => 'expire',
        str_contains($r['url'], '/payment_intents/') => 'intent',
        $r['method'] === 'post' => 'create',
        default => 'session',
    }, stripeFinanceHttp()->requests);

    return array_values(array_filter($lines, static fn ($l) => $l !== 'POST create'));
}

/** @return list<array> payloads of the published PaymentFailed events */
function stripeStateFailures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentFailed')->get()->map(static fn ($e) => json_decode($e->payload, true))->all();
}

/** Synthetic session webhooks by the state they report. */
function stripeStateNotify(string $kind, string $session, string $payment, string $method = 'card'): string
{
    [$type, $over] = [
        'capture' => ['checkout.session.completed', []],
        'pending' => ['checkout.session.completed', ['payment_status' => 'unpaid']],
        'expired' => ['checkout.session.expired', ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null]],
        'failure' => ['checkout.session.async_payment_failed', ['payment_status' => 'unpaid']],
    ][$kind];

    return stripeDeliver(stripeSessionEvent('evt_fake_' . md5($kind . $session), $type, $session, $payment, $over + ['allowed_payment_method_types' => [$method]]))->outcome;
}
