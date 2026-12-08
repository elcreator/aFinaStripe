<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\SubscriptionCheckout;
use Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest;
use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderException;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Stripe Billing calls behind StripeProvider's RecurringProvider methods.
 *
 * Prices are the caller's (`price_…` ids from its own configuration); no plan is known here. A change that takes
 * several requests reads the subscription first and skips what is done already, so a rerun converges on the same
 * result. Each write carries a Stripe idempotency key made of the kernel key, the step and its parameters: a rerun
 * with the same parameters replays, one with parameters a later read changed is a new request, never an
 * idempotency error. Every state answered is read back last and observed at Stripe's clock (the response `Date`).
 */
final class StripeBilling
{
    /** Subscriptions are opened for card payments, which confirm at once. */
    private const CHECKOUT_METHODS = ['card'];

    /** Stripe metadata limits. */
    private const META_KEYS = 50;
    private const META_KEY_LENGTH = 40;
    private const META_VALUE_LENGTH = 500;

    /** Statuses whose subscription no longer changes. */
    private const ENDED = ['canceled', 'incomplete_expired'];

    /** Whether a write was sent in the current mutate(); before that, a failure had no effect. */
    private bool $sent = false;

    /** Whether a write of the current mutate() was answered: a later rejection leaves that effect in place. */
    private bool $applied = false;

    /**
     * @param \Closure(string): StripeClient $client
     * @param \Closure(\Throwable, string): array{OutcomeStatus, string} $classify
     */
    public function __construct(private \Closure $client, private \Closure $classify)
    {
    }

    public function checkout(SubscriptionCheckoutRequest $request): SubscriptionCheckout
    {
        $secret = (string) $request->credentials->get('secret_key');

        try {
            $rejection = self::rejection($request->connection, $request->context, $secret)
                ?? self::priceRejection($request->priceRef)
                ?? self::checkoutRejection($request);

            if ($rejection !== null) {
                return new SubscriptionCheckout(OutcomeStatus::REJECTED, errorCode: $rejection);
            }

            // Opaque references only: Stripe asks the customer for the e-mail on its own page.
            $metadata = [StripeBillingEvents::META_LOCAL => $request->localRef, 'afina_operation' => substr(hash('sha256', $request->idempotencyKey), 0, 32)];
            $params = [
                'mode' => 'subscription',
                'allowed_payment_method_types' => self::CHECKOUT_METHODS,
                'line_items' => [['price' => $request->priceRef, 'quantity' => $request->quantity]],
                'success_url' => $request->successUrl,
                'cancel_url' => $request->cancelUrl,
                'metadata' => $metadata,
                // Copied onto the subscription, and from it onto every invoice, so their events link back.
                'subscription_data' => ['metadata' => array_map('strval', $request->metadata) + $metadata],
            ];

            if ($request->customerRef !== null) {
                $params['customer'] = $request->customerRef;
            }

            $session = ($this->client)($secret)->checkout->sessions->create($params,
                ['idempotency_key' => StripeProvider::stripeIdempotencyKey($request->idempotencyKey)]);
            $id = (string) ($session->id ?? '');

            if ($id === '' || ($session->mode ?? null) !== 'subscription' || ($session->status ?? null) !== 'open' || empty($session->url)) {
                return new SubscriptionCheckout(OutcomeStatus::UNKNOWN, errorCode: 'incomplete_response');
            }

            return new SubscriptionCheckout(OutcomeStatus::PENDING, $id, (string) $session->url, evidence: [
                'checkout_session' => $id,
                'livemode' => (bool) ($session->livemode ?? false),
            ]);
        } catch (\Throwable $e) {
            [$status, $code] = ($this->classify)($e, $secret);

            return new SubscriptionCheckout($status, errorCode: $code);
        }
    }

    public function changePriceNow(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->mutate($request, true, function (StripeClient $client, array $sub, array $raw) use ($request): void {
            if (in_array($sub['status'], self::ENDED, true)) {
                throw new BillingRejection('subscription_canceled');
            }

            $item = StripeBillingEvents::item($sub);

            if ($item['price'] !== $request->priceRef) {
                self::usablePrice($client, $request->priceRef, $item);
            }

            $this->releaseSchedule($client, $request, $raw);

            if ($item['price'] === $request->priceRef) {
                return;
            }

            // Charged now, the renewal date kept; until the top-up is paid Stripe keeps the old price (pending_update).
            $this->write($client, $request, 'update', fn (array $p, array $o) => $client->subscriptions->update($request->subscriptionRef, $p, $o), [
                'items' => [['id' => $item['id'], 'price' => $request->priceRef]],
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'pending_if_incomplete',
            ]);
        });
    }

    public function schedulePriceChange(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->mutate($request, true, function (StripeClient $client, array $sub, array $raw) use ($request): void {
            if (in_array($sub['status'], self::ENDED, true)) {
                throw new BillingRejection('subscription_canceled');
            }

            if ($sub['cancel_at_period_end'] === true || $sub['cancel_at'] !== null) {
                throw new BillingRejection('subscription_canceling');
            }

            $item = StripeBillingEvents::item($sub);

            if ($item['price'] === $request->priceRef) {
                $this->releaseSchedule($client, $request, $raw);

                return;
            }

            $price = self::usablePrice($client, $request->priceRef, $item);
            $interval = $price['recurring']['interval'];

            $end = $item['end'] ?? $sub['period_end'] ?? throw new FinanceException('The subscription has no period end.');
            $quantity = $item['quantity'] ?? 1;
            $schedule = self::liveSchedule($raw);

            if ($schedule === null) {
                $created = $this->write($client, $request, 'schedule', fn (array $p, array $o) => $client->subscriptionSchedules->create($p, $o),
                    ['from_subscription' => $request->subscriptionRef]);
                $schedule = $created->toArray();
            }

            $phases = [
                ['items' => [['price' => $item['price'], 'quantity' => $quantity]],
                    'start_date' => $schedule['current_phase']['start_date'] ?? $schedule['phases'][0]['start_date'] ?? $item['start'], 'end_date' => $end],
                ['items' => [['price' => $request->priceRef, 'quantity' => $quantity]],
                    'duration' => ['interval' => $interval, 'interval_count' => (int) ($price['recurring']['interval_count'] ?? 1)]],
            ];

            if (self::scheduled($schedule, $item['price'], $request->priceRef, $end)) {
                return;
            }

            // The renewal is billed at the new price by Stripe itself; release then leaves the subscription on it.
            $this->write($client, $request, 'phases', fn (array $p, array $o) => $client->subscriptionSchedules->update((string) $schedule['id'], $p, $o), [
                'phases' => $phases,
                'end_behavior' => 'release',
                'proration_behavior' => 'none',
            ]);
        });
    }

    public function cancel(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->mutate($request, false, function (StripeClient $client, array $sub, array $raw) use ($request): void {
            if (in_array($sub['status'], self::ENDED, true)) {
                return;
            }

            if (!$request->atPeriodEnd) {
                $this->write($client, $request, 'cancel', fn (array $p, array $o) => $client->subscriptions->cancel($request->subscriptionRef, $p, $o),
                    ['invoice_now' => false, 'prorate' => false]);

                return;
            }

            // A price change scheduled for a period that will not come is dropped.
            $this->releaseSchedule($client, $request, $raw);

            if ($sub['cancel_at_period_end'] !== true) {
                $this->write($client, $request, 'cancel_at_period_end', fn (array $p, array $o) => $client->subscriptions->update($request->subscriptionRef, $p, $o),
                    ['cancel_at_period_end' => true]);
            }
        });
    }

    public function resume(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->mutate($request, false, function (StripeClient $client, array $sub) use ($request): void {
            if (in_array($sub['status'], self::ENDED, true)) {
                throw new BillingRejection('subscription_canceled');
            }

            // Stripe takes one of the two; an empty cancel_at clears a cancel date set without the period-end flag.
            $params = $sub['cancel_at_period_end'] === true ? ['cancel_at_period_end' => false] : ($sub['cancel_at'] !== null ? ['cancel_at' => ''] : null);

            if ($params !== null) {
                $this->write($client, $request, 'resume', fn (array $p, array $o) => $client->subscriptions->update($request->subscriptionRef, $p, $o), $params);
            }
        });
    }

    /** @throws ProviderException when Stripe cannot be read or answers with something this provider does not map */
    public function subscription(SubscriptionRequest $request): SubscriptionState
    {
        $secret = (string) $request->credentials->get('secret_key');
        $rejection = self::rejection($request->connection, $request->context, $secret) ?? self::subscriptionRejection($request);

        if ($rejection !== null) {
            throw new ProviderException("Stripe subscription read refused: {$rejection}.");
        }

        try {
            $client = ($this->client)($secret);
            [$state] = $this->read($client, $request);
        } catch (BillingRejection $e) {
            throw new ProviderException("Stripe subscription read refused: {$e->reason}.");
        } catch (FinanceException $e) {
            throw new ProviderException('The Stripe subscription cannot be mapped: ' . $e->getMessage());
        } catch (\Throwable $e) {
            ($this->classify)($e, $secret);

            throw new ProviderException('The Stripe subscription could not be read.');
        }

        return $state ?? throw new ProviderException('Stripe answered without its clock.');
    }

    /**
     * Reads the subscription, applies $change and reads it back. Before anything is written an error proves no
     * effect, so it rejects; after a write it is unknown.
     *
     * @param bool $priced whether the change names a price
     * @param \Closure(StripeClient, array, array): void $change gets the minimal and the raw subscription
     */
    private function mutate(SubscriptionRequest $request, bool $priced, \Closure $change): SubscriptionResult
    {
        $secret = (string) $request->credentials->get('secret_key');
        $rejection = self::rejection($request->connection, $request->context, $secret) ?? self::subscriptionRejection($request)
            ?? ($priced ? self::priceRejection((string) $request->priceRef) : null);

        if ($rejection !== null) {
            return SubscriptionResult::rejected($rejection);
        }

        $this->sent = false;
        $this->applied = false;

        try {
            $client = ($this->client)($secret);
            [, $sub, $raw] = $this->read($client, $request);
            $change($client, $sub, $raw);

            try {
                [$state, $after] = $this->read($client, $request);
            } catch (\Throwable $e) {
                // Stripe took the change but cannot be read back now: its webhook brings the state.
                if ($this->applied) {
                    return SubscriptionResult::pending();
                }

                throw $e;
            }

            if ($state === null) {
                return SubscriptionResult::pending();
            }

            return $after['pending_update'] ? SubscriptionResult::pending($state) : SubscriptionResult::confirmed($state);
        } catch (BillingRejection $e) {
            return SubscriptionResult::rejected($e->reason);
        } catch (FinanceException) {
            return $this->sent ? SubscriptionResult::unknown() : SubscriptionResult::rejected('unsupported_subscription');
        } catch (\Throwable $e) {
            [$status, $code] = ($this->classify)($e, $secret);

            // Rejected only without any effect: nothing sent yet, or Stripe refused before any earlier write took effect.
            $clean = !$this->sent || ($status === OutcomeStatus::REJECTED && !$this->applied);

            return $clean ? SubscriptionResult::rejected($code) : SubscriptionResult::unknown();
        }
    }

    /**
     * The subscription with its schedule, its state at Stripe's clock (null without a Date header) and the minimal form.
     *
     * @return array{0: ?SubscriptionState, 1: array, 2: array}
     * @throws BillingRejection when it is not a subscription this connection may change
     */
    private function read(StripeClient $client, SubscriptionRequest $request): array
    {
        $object = $client->subscriptions->retrieve($request->subscriptionRef, ['expand' => ['schedule']]);
        $raw = $object->toArray();
        $sub = StripeBillingEvents::minimalSubscription($raw) ?? throw new FinanceException('Not a subscription.');

        if ($sub['id'] !== $request->subscriptionRef) {
            throw new FinanceException('Stripe answered with another subscription.');
        }

        if (($raw['livemode'] ?? null) !== ($request->connection->environment() === 'live')) {
            throw new BillingRejection('environment_mismatch');
        }

        // Only subscriptions opened through checkout() are changed here: others may belong to another integration.
        if (!StripeBillingEvents::ours($sub)) {
            throw new BillingRejection('subscription_not_managed');
        }

        $schedule = is_array($raw['schedule'] ?? null) ? StripeBillingEvents::minimalSchedule($raw['schedule']) : null;

        if ($sub['schedule'] !== null && $schedule === null) {
            throw new FinanceException('The subscription schedule was not expanded.');
        }

        $observed = self::observedAt($object);

        return [$observed === null ? null : StripeBillingEvents::state($sub, $schedule, $observed), $sub, $raw];
    }

    /**
     * The price, checked before anything is written: an active recurring price in the currency of the item.
     *
     * @throws BillingRejection otherwise
     */
    private static function usablePrice(StripeClient $client, string $priceRef, array $item): array
    {
        $price = $client->prices->retrieve($priceRef)->toArray();

        if (($price['active'] ?? false) !== true || ($price['type'] ?? null) !== 'recurring' || !is_string($price['recurring']['interval'] ?? null)) {
            throw new BillingRejection('price_not_recurring');
        }

        if (strtolower((string) ($price['currency'] ?? '')) !== strtolower((string) $item['currency'])) {
            throw new BillingRejection('currency_mismatch');
        }

        return $price;
    }

    /** Releases a live schedule, which keeps the subscription as it is and drops its later phases. */
    private function releaseSchedule(StripeClient $client, SubscriptionRequest $request, array $raw): void
    {
        $schedule = self::liveSchedule($raw);

        if ($schedule !== null) {
            $this->write($client, $request, 'release', fn (array $p, array $o) => $client->subscriptionSchedules->release((string) $schedule['id'], $p, $o),
                ['preserve_cancel_date' => true], (string) $schedule['id']);
        }
    }

    /** @param \Closure(array, array): StripeObject $send */
    private function write(StripeClient $client, SubscriptionRequest $request, string $step, \Closure $send, array $params, string $target = ''): StripeObject
    {
        $key = StripeProvider::stripeIdempotencyKey($request->idempotencyKey . '|' . $step . '|' . $target . '|' . hash('sha256', json_encode($params)));
        $this->sent = true;
        $answer = $send($params, ['idempotency_key' => $key]);
        $this->applied = true;

        return $answer;
    }

    /** @return array<string, mixed>|null the expanded schedule while it still applies phases */
    private static function liveSchedule(array $raw): ?array
    {
        $schedule = $raw['schedule'] ?? null;

        return is_array($schedule) && in_array($schedule['status'] ?? null, ['active', 'not_started'], true) && is_string($schedule['id'] ?? null) ? $schedule : null;
    }

    /** Whether the schedule already bills $from until $end and $to from then on, releasing afterwards. */
    private static function scheduled(array $schedule, string $from, string $to, int $end): bool
    {
        $phases = array_values($schedule['phases'] ?? []);
        $price = static fn (array $phase): ?string => count($phase['items'] ?? []) === 1
            ? (is_array($phase['items'][0]['price'] ?? null) ? ($phase['items'][0]['price']['id'] ?? null) : ($phase['items'][0]['price'] ?? null)) : null;

        return count($phases) === 2 && ($schedule['end_behavior'] ?? null) === 'release'
            && $price($phases[0]) === $from && ($phases[0]['end_date'] ?? null) === $end
            && $price($phases[1]) === $to && ($phases[1]['start_date'] ?? null) === $end;
    }

    /** Stripe's clock from the response, in whole seconds as it sends it. */
    private static function observedAt(StripeObject $object): ?string
    {
        $headers = $object->getLastResponse()?->headers ?? [];

        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'date' && is_string($value)) {
                $time = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new \DateTimeZone('UTC'));

                return $time === false ? null : StripeBillingEvents::at($time->getTimestamp());
            }
        }

        return null;
    }

    /** @return string|null a rejection code when nothing may be sent with this key for this connection */
    private static function rejection(ConnectionInterface $connection, ExecutionContext $context, string $secret): ?string
    {
        if ($secret === '') {
            return 'missing_credentials';
        }

        if (!preg_match('/^[sr]k_(test|live)_/', $secret, $m) || $m[1] !== $context->environment || $connection->environment() !== $context->environment) {
            return 'environment_mismatch';
        }

        return $connection->accountKey() !== $context->accountKey || $connection->id() !== $context->connectionId ? 'account_mismatch' : null;
    }

    private static function subscriptionRejection(SubscriptionRequest $request): ?string
    {
        return preg_match('/^sub_[A-Za-z0-9_]{1,124}$/D', $request->subscriptionRef) ? null : 'invalid_subscription';
    }

    private static function priceRejection(string $priceRef): ?string
    {
        return preg_match('/^price_[A-Za-z0-9_]{1,185}$/D', $priceRef) ? null : 'invalid_price';
    }

    private static function checkoutRejection(SubscriptionCheckoutRequest $request): ?string
    {
        $scheme = $request->context->environment === 'live' ? 'https' : 'https?';

        foreach ([$request->successUrl, $request->cancelUrl] as $url) {
            if (!preg_match('~^' . $scheme . '://[^\s]+$~iD', $url)) {
                return 'invalid_return_url';
            }
        }

        if ($request->customerRef !== null && !preg_match('/^cus_[A-Za-z0-9_]{1,186}$/D', $request->customerRef)) {
            return 'invalid_customer';
        }

        if (strlen($request->localRef) > self::META_VALUE_LENGTH || count($request->metadata) > self::META_KEYS - 2) {
            return 'invalid_metadata';
        }

        foreach ($request->metadata as $key => $value) {
            if (!is_string($key) || $key === '' || strlen($key) > self::META_KEY_LENGTH || str_starts_with($key, 'afina_')
                || !is_scalar($value) || strlen((string) $value) > self::META_VALUE_LENGTH) {
                return 'invalid_metadata';
            }
        }

        return null;
    }
}
