<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Finance\Webhooks\WebhookResponse;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Real Finance kernel wiring (receiver, processor, journal, outbox) around the Stripe provider and a fake HTTP client. */

const STRIPE_FIN_ACCOUNT = 'acct_fake_1';
const STRIPE_FIN_CORRELATION = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02';
const STRIPE_FIN_PII_EMAIL = 'ana.novak@example.invalid';
const STRIPE_FIN_PII_NAME = 'Ana Novak';

function stripeFinanceBoot(): Container
{
    $app = stripeBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');

    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $app->singleton(ConnectionRepository::class);
    $app->singleton(SubscriptionRegistry::class);
    $app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $app->singleton(OperationRunner::class, static fn () => new DatabaseOperationRunner(60));
    $app->singleton(ProviderRegistry::class);
    // As FinanceServiceProvider wires it: a retried checkout asks the provider about its pending payment.
    $app->singleton(PaymentInitiator::class, static fn ($app) => new PaymentInitiator($app->make(ConnectionRepository::class), $app->make(ProviderRegistry::class),
        $app->make(OperationRunner::class), $app->make(EventPublisher::class), pending: $app->make(PendingPayments::class)));
    $app->instance(StripeProvider::class, new StripeProvider(new FakeStripeHttp()));
    $app->make(ProviderRegistry::class)->registerProvider(StripeProvider::manifestDefinition(), StripeProvider::class);

    stripeFinanceConnection('test');
    stripeFinanceConnection('live');

    return $app;
}

function stripeFinanceConnection(string $environment, array $secrets = []): Connection
{
    $repo = Container::getInstance()->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('stripe', 'payment', $environment, STRIPE_FIN_ACCOUNT, 'active'));

    return $repo->replaceCredentials($connection->id(), 0, $secrets ?: [
        'secret_key' => str_replace('test', $environment, STRIPE_FAKE_SECRET_KEY),
        'webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET . '_' . $environment,
    ]);
}

function stripeFinanceConnectionFor(string $environment): Connection
{
    $list = Container::getInstance()->make(ConnectionRepository::class)->list('stripe');

    return array_values(array_filter($list, static fn (Connection $c) => $c->environment() === $environment))[0];
}

/** Opens a payment through the real initiator; returns [payment uuid, Checkout Session id]. */
function stripeFinancePay(string $order = '813', int $amount = 12500, string $method = 'card'): array
{
    static $n = 0;
    $session = 'cs_test_FakeSession' . ++$n;
    stripeFinanceHttp()->reply(stripeSession(['id' => $session, 'url' => 'https://checkout.stripe.com/c/pay/' . $session]));

    return [stripeFinanceOpen($order, $amount, $method)->paymentId, $session];
}

/** One initiate() call; the intent depends only on order and method, so a repeat is the same payment. */
function stripeFinanceOpen(string $order, int $amount = 12500, string $method = 'card', string $currency = 'EUR'): InitiatedPayment
{
    $connection = stripeFinanceConnectionFor('test');
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), STRIPE_FIN_CORRELATION, 'evo-web-user:42');

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money($amount, $currency), 'scommerce', 'order', $order, 'checkout:' . $order . ':' . $method, 'final', $method,
        ['success_url' => 'https://shop.example/ok', 'cancel_url' => 'https://shop.example/cancel'],
    ));
}

function stripeFinanceHttp(): FakeStripeHttp
{
    return (new ReflectionProperty(StripeProvider::class, 'http'))->getValue(Container::getInstance()->make(StripeProvider::class));
}

function stripeFinancePayment(string $uuid): object
{
    return DB::table('afina_payments')->where('uuid', $uuid)->first();
}

/**
 * A synthetic Checkout Session event shaped after Stripe's documented Event and Checkout Session
 * objects (not recorded from Stripe), with customer personal data present as Stripe sends it.
 */
function stripeSessionEvent(string $eventId, string $type, string $session, string $paymentUuid, array $over = [], array $top = []): string
{
    $object = $over + [
        'id' => $session, 'object' => 'checkout.session', 'livemode' => false, 'mode' => 'payment',
        'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_3FakeIntent1',
        'amount_total' => 12500, 'currency' => 'eur', 'client_reference_id' => $paymentUuid,
        'metadata' => ['afina_payment_id' => $paymentUuid, 'afina_operation' => 'f' . str_repeat('0', 31)],
        'customer_email' => STRIPE_FIN_PII_EMAIL,
        'customer_details' => ['email' => STRIPE_FIN_PII_EMAIL, 'name' => STRIPE_FIN_PII_NAME, 'address' => ['line1' => '1 Fake Street']],
    ];

    return stripeEvent($eventId, $type, $object, $top);
}

/** A synthetic event envelope shaped after Stripe's documented Event object. */
function stripeEvent(string $eventId, string $type, array $object, array $top = []): string
{
    return json_encode($top + [
        'id' => $eventId, 'object' => 'event', 'api_version' => '2025-01-27.acacia', 'type' => $type,
        'livemode' => false, 'created' => Carbon::now()->getTimestamp() - 60,
        'data' => ['object' => $object],
    ], JSON_UNESCAPED_SLASHES);
}

function stripeSignature(string $body, string $secret, ?int $timestamp = null): string
{
    $timestamp ??= time(); // stripe-php checks the tolerance against the real clock

    return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
}

/** Posts a body to the Finance webhook of a connection, signed with that connection's secret unless overridden. */
function stripeDeliver(string $body, string $environment = 'test', ?array $headers = null): WebhookResponse
{
    $connection = stripeFinanceConnectionFor($environment);
    $headers ??= ['Stripe-Signature' => stripeSignature($body, STRIPE_FAKE_WEBHOOK_SECRET . '_' . $environment)];

    return Container::getInstance()->make(WebhookReceiver::class)->receive($connection->publicId(), $body, $headers);
}

function stripeCaptures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentCaptured')->get()->all();
}
