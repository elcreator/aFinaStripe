<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Finance\Data\CheckoutExpiryRequest;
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
use Stripe\Exception\InvalidRequestException;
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

            $expires = $session->expires_at ?? null;

            return new SubscriptionCheckout(OutcomeStatus::PENDING, $id, (string) $session->url, evidence: [
                'checkout_session' => $id,
                'livemode' => (bool) ($session->livemode ?? false),
            ], expiresAt: is_int($expires) && $expires > 0 ? new \DateTimeImmutable('@' . $expires) : null);
        } catch (\Throwable $e) {
            [$status, $code] = ($this->classify)($e, $secret);

            return new SubscriptionCheckout($status, errorCode: $code);
        }
    }

    /**
     * Closes an open subscription Checkout Session of ours (`POST /v1/checkout/sessions/{id}/expire`). The session is
     * read first, so one already expired is confirmed and one the customer finished is refused (`checkout_completed`)
     * without a write; one finished or expired between the read and the write is read again. Nothing is charged.
     */
    public function expireCheckout(CheckoutExpiryRequest $request): SubscriptionCheckout
    {
        $secret = (string) $request->credentials->get('secret_key');
        $ref = $request->checkoutRef;
        $sent = false;
        $live = $request->connection->environment() === 'live';

        try {
            $rejection = self::rejection($request->connection, $request->context, $secret)
                ?? (preg_match('/^cs_(test|live)_[A-Za-z0-9_]{1,180}$/D', $ref) ? null : 'invalid_checkout');

            if ($rejection !== null) {
                return new SubscriptionCheckout(OutcomeStatus::REJECTED, $ref, errorCode: $rejection);
            }

            $client = ($this->client)($secret);
            $answer = self::expiry($client->checkout->sessions->retrieve($ref)->toArray(), $ref, $live);

            if ($answer !== null) {
                return $answer;
            }

            $sent = true;

            try {
                $session = $client->checkout->sessions->expire($ref, [], ['idempotency_key' => StripeProvider::stripeIdempotencyKey($request->idempotencyKey)]);
            } catch (InvalidRequestException $e) {
                if ($e->getHttpStatus() !== 400) {
                    throw $e;
                }

                // No longer open: Stripe changed nothing, so its status now is the answer.
                return self::expiry($client->checkout->sessions->retrieve($ref)->toArray(), $ref, $live)
                    ?? new SubscriptionCheckout(OutcomeStatus::UNKNOWN, $ref, errorCode: 'incomplete_response');
            }

            return self::expiry($session->toArray(), $ref, $live) ?? new SubscriptionCheckout(OutcomeStatus::UNKNOWN, $ref, errorCode: 'incomplete_response');
        } catch (\Throwable $e) {
            [$status, $code] = ($this->classify)($e, $secret);

            // Before the expire is sent nothing changed, so a failed read refuses, as the other calls do.
            return new SubscriptionCheckout($sent ? $status : OutcomeStatus::REJECTED, $ref, errorCode: $code);
        }
    }

    /** The answer a Checkout Session's status gives an expiry; null while it is open. */
    private static function expiry(array $session, string $ref, bool $live): ?SubscriptionCheckout
    {
        if (($session['id'] ?? null) !== $ref) {
            return new SubscriptionCheckout(OutcomeStatus::UNKNOWN, $ref, errorCode: 'incomplete_response');
        }

        // Only a subscription checkout this site opened, in this connection's environment: a payment's session is closed by its own flow.
        if (($session['mode'] ?? null) !== 'subscription' || ($session['livemode'] ?? null) !== $live || !is_string($session['metadata'][StripeBillingEvents::META_LOCAL] ?? null)) {
            return new SubscriptionCheckout(OutcomeStatus::REJECTED, $ref, errorCode: 'unsupported_checkout');
        }

        return match ($session['status'] ?? null) {
            'open' => null,
            'expired' => new SubscriptionCheckout(OutcomeStatus::CONFIRMED, $ref, evidence: ['checkout_session' => $ref, 'livemode' => (bool) ($session['livemode'] ?? false)]),
            'complete' => new SubscriptionCheckout(OutcomeStatus::REJECTED, $ref, errorCode: 'checkout_completed'),
            default => new SubscriptionCheckout(OutcomeStatus::UNKNOWN, $ref, errorCode: 'incomplete_response'),
        };
    }

    /**
     * Also answers ChangesPriceWhenPaid: with `pending_if_incomplete` Stripe moves the price only once the prorated
     * invoice is paid, and the state names that invoice as its pending update meanwhile.
     */
    public function changePriceNow(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->mutate($request, true, function (StripeClient $client, array $sub, array $raw) use ($request): void {
            if (in_array($sub['status'], self::ENDED, true)) {
                throw new BillingRejection('subscription_canceled');
            }

            $item = self::item($sub);

            if ($item['price'] !== $request->priceRef) {
                self::usablePrice($client, $request->priceRef, $item);
            }

            $this->releaseSchedule($client, $request, $raw);

            if ($item['price'] === $request->priceRef) {
                return;
            }

            // Charged now, the renewal date kept; until the top-up is paid Stripe keeps the old price (pending_update).
            $this->write($client, $request, 'update', fn (array $p, array $o) => $client->subscriptions->update($request->subscriptionRef, $p, $o), [
                'items' => [['id' => $item['id'], 'price' => $request->priceRef, 'quantity' => $item['quantity']]],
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

            $item = self::item($sub);

            if ($item['price'] === $request->priceRef) {
                $this->releaseSchedule($client, $request, $raw);

                return;
            }

            $price = self::usablePrice($client, $request->priceRef, $item);
            $end = $item['end'] ?? $sub['period_end'] ?? throw new FinanceException('The subscription has no period end.');

            // A trial running past the period end would need a trial in the new phase too: never guessed.
            if (is_int($raw['trial_end'] ?? null) && $raw['trial_end'] > $end) {
                throw new BillingRejection('trial_spans_change');
            }

            $schedule = self::liveSchedule($raw);
            $created = false;

            if ($schedule === null) {
                // Stripe builds the current phase from the subscription: its discounts, tax rates, trial and settings.
                $schedule = $this->write($client, $request, 'schedule', fn (array $p, array $o) => $client->subscriptionSchedules->create($p, $o),
                    ['from_subscription' => $request->subscriptionRef])->toArray();
                $created = true;
            }

            if (self::scheduled($schedule, $item['price'], $request->priceRef, $end)) {
                return;
            }

            try {
                $phases = self::phases($schedule, $item, $request->priceRef, $price, $end);
            } catch (BillingRejection $e) {
                // Undo a schedule made for this change only: releasing it leaves the subscription as it was.
                if ($created) {
                    $this->write($client, $request, 'undo', fn (array $p, array $o) => $client->subscriptionSchedules->release((string) $schedule['id'], $p, $o),
                        ['preserve_cancel_date' => true], (string) $schedule['id']);
                    $this->applied = false;
                }

                throw $e;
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

        try {
            StripeBillingEvents::item($sub);
        } catch (FinanceException) {
            throw new BillingRejection('unsupported_subscription_shape');
        }

        $schedule = is_array($raw['schedule'] ?? null) ? StripeBillingEvents::minimalSchedule($raw['schedule']) : null;

        if ($sub['schedule'] !== null && $schedule === null) {
            throw new FinanceException('The subscription schedule was not expanded.');
        }

        $observed = self::observedAt($object);

        return [$observed === null ? null : StripeBillingEvents::state($sub, $schedule, $observed), $sub, $raw];
    }

    /** Phase fields this provider carries forward; anything else set on the current phase is refused. */
    private const PHASE_FIELDS = ['add_invoice_items', 'application_fee_percent', 'automatic_tax', 'billing_cycle_anchor', 'billing_thresholds',
        'collection_method', 'currency', 'default_payment_method', 'default_tax_rates', 'description', 'discounts', 'end_date', 'invoice_settings',
        'items', 'metadata', 'on_behalf_of', 'proration_behavior', 'start_date', 'transfer_data', 'trial', 'trial_end'];

    private const PHASE_ITEM_FIELDS = ['billing_thresholds', 'discounts', 'metadata', 'plan', 'price', 'quantity', 'tax_rates'];

    /**
     * The two phases of a downgrade: the current phase as Stripe holds it until $end, then the same settings with the
     * new price for one interval. Discounts, tax rates, collection, payment method, automatic tax, invoice settings,
     * Connect fields and metadata are carried into both; a trial stays in the current phase only.
     *
     * @throws BillingRejection for a setting that cannot be carried safely
     */
    private static function phases(array $schedule, array $item, string $priceRef, array $price, int $end): array
    {
        $start = $schedule['current_phase']['start_date'] ?? null;
        $current = null;

        foreach ($schedule['phases'] ?? [] as $phase) {
            if (is_array($phase) && is_int($start) && ($phase['start_date'] ?? null) === $start) {
                $current = $phase;
            }
        }

        if ($current === null || array_diff(array_keys(array_filter($current, static fn ($v) => $v !== null && $v !== [])), self::PHASE_FIELDS) !== []) {
            throw new BillingRejection('unsupported_schedule');
        }

        // One-off items are added when a phase starts: carried, they would be billed again.
        if (($current['add_invoice_items'] ?? []) !== []) {
            throw new BillingRejection('unsupported_schedule');
        }

        $items = array_values(array_filter($current['items'] ?? [], 'is_array'));

        if (count($items) !== 1 || self::ref($items[0]['price'] ?? null) !== $item['price'] || ($items[0]['quantity'] ?? null) !== $item['quantity']
            || array_diff(array_keys(array_filter($items[0], static fn ($v) => $v !== null && $v !== [])), self::PHASE_ITEM_FIELDS) !== []) {
            throw new BillingRejection('unsupported_subscription_shape');
        }

        $trialEnd = $current['trial_end'] ?? null;

        if (is_int($trialEnd) && $trialEnd > $end) {
            throw new BillingRejection('trial_spans_change');
        }

        [$settings, $fresh] = self::phaseSettings($current);
        [$itemSettings, $itemFresh] = self::itemSettings($items[0]);

        // A bare coupon or promotion code would be applied afresh when the new phase starts.
        if ($fresh || $itemFresh) {
            throw new BillingRejection('discount_not_carried');
        }

        $first = $settings + [
            'items' => [['price' => $item['price'], 'quantity' => $item['quantity']] + $itemSettings],
            'start_date' => $start,
            'end_date' => $end,
        ];

        if (is_int($trialEnd)) {
            $first['trial_end'] = $trialEnd;
        } elseif (($current['trial'] ?? false) === true) {
            $first['trial'] = true;
        }

        return [$first, $settings + [
            'items' => [['price' => $priceRef, 'quantity' => $item['quantity']] + $itemSettings],
            'duration' => ['interval' => $price['recurring']['interval'], 'interval_count' => (int) ($price['recurring']['interval_count'] ?? 1)],
        ]];
    }

    /** @return array{0: array<string, mixed>, 1: bool} the phase-level parameters, and whether a discount is a bare coupon or code */
    private static function phaseSettings(array $phase): array
    {
        [$discounts, $fresh] = self::discounts($phase['discounts'] ?? null);
        $tax = $phase['automatic_tax'] ?? null;
        $invoice = $phase['invoice_settings'] ?? null;
        $transfer = $phase['transfer_data'] ?? null;
        $thresholds = $phase['billing_thresholds'] ?? null;

        return [self::compact([
            'application_fee_percent' => $phase['application_fee_percent'] ?? null,
            'automatic_tax' => is_array($tax) ? self::compact(['enabled' => (bool) ($tax['enabled'] ?? false), 'liability' => self::liability($tax['liability'] ?? null)]) : null,
            'billing_cycle_anchor' => $phase['billing_cycle_anchor'] ?? null,
            'billing_thresholds' => is_array($thresholds) ? self::compact(['amount_gte' => $thresholds['amount_gte'] ?? null,
                'reset_billing_cycle_anchor' => $thresholds['reset_billing_cycle_anchor'] ?? null]) : null,
            'collection_method' => $phase['collection_method'] ?? null,
            'currency' => $phase['currency'] ?? null,
            'default_payment_method' => self::ref($phase['default_payment_method'] ?? null),
            'default_tax_rates' => self::refs($phase['default_tax_rates'] ?? null),
            'description' => $phase['description'] ?? null,
            'discounts' => $discounts,
            'invoice_settings' => is_array($invoice) ? self::compact([
                'account_tax_ids' => self::refs($invoice['account_tax_ids'] ?? null),
                'custom_fields' => is_array($invoice['custom_fields'] ?? null) && $invoice['custom_fields'] !== []
                    ? array_map(static fn ($f) => ['name' => (string) ($f['name'] ?? ''), 'value' => (string) ($f['value'] ?? '')], $invoice['custom_fields']) : null,
                'days_until_due' => $invoice['days_until_due'] ?? null,
                'description' => $invoice['description'] ?? null,
                'footer' => $invoice['footer'] ?? null,
                'issuer' => self::liability($invoice['issuer'] ?? null),
            ]) : null,
            'metadata' => is_array($phase['metadata'] ?? null) && $phase['metadata'] !== [] ? $phase['metadata'] : null,
            'on_behalf_of' => self::ref($phase['on_behalf_of'] ?? null),
            'transfer_data' => is_array($transfer) ? self::compact(['destination' => self::ref($transfer['destination'] ?? null),
                'amount_percent' => $transfer['amount_percent'] ?? null]) : null,
        ]), $fresh];
    }

    /** @return array{0: array<string, mixed>, 1: bool} the item-level parameters besides price and quantity */
    private static function itemSettings(array $item): array
    {
        [$discounts, $fresh] = self::discounts($item['discounts'] ?? null);
        $thresholds = $item['billing_thresholds'] ?? null;

        return [self::compact([
            'billing_thresholds' => is_array($thresholds) && is_int($thresholds['usage_gte'] ?? null) ? ['usage_gte' => $thresholds['usage_gte']] : null,
            'discounts' => $discounts,
            'metadata' => is_array($item['metadata'] ?? null) && $item['metadata'] !== [] ? $item['metadata'] : null,
            'tax_rates' => self::refs($item['tax_rates'] ?? null),
        ]), $fresh];
    }

    /**
     * Discounts as phase parameters. A discount already applied (`discount`) is the same discount in both phases;
     * a bare coupon or promotion code is reported, since a new phase would apply it again.
     *
     * @return array{0: ?list<array<string, string>>, 1: bool}
     */
    private static function discounts(mixed $list): array
    {
        if (!is_array($list) || $list === []) {
            return [null, false];
        }

        $out = [];
        $fresh = false;

        foreach ($list as $d) {
            $discount = self::ref($d['discount'] ?? null);

            if ($discount !== null) {
                $out[] = ['discount' => $discount];
                continue;
            }

            $coupon = self::ref($d['coupon'] ?? null);
            $code = self::ref($d['promotion_code'] ?? null);

            if ($coupon === null && $code === null) {
                throw new BillingRejection('unsupported_schedule');
            }

            $out[] = $code !== null ? ['promotion_code' => $code] : ['coupon' => $coupon];
            $fresh = true;
        }

        return [$out, $fresh];
    }

    private static function liability(mixed $value): ?array
    {
        return is_array($value) && is_string($value['type'] ?? null) ? self::compact(['type' => $value['type'], 'account' => self::ref($value['account'] ?? null)]) : null;
    }

    /** @return list<string>|null ids of references sent as ids or expanded objects; null when none */
    private static function refs(mixed $list): ?array
    {
        if (!is_array($list) || $list === []) {
            return null;
        }

        $ids = array_map(static fn ($v) => self::ref($v), array_values($list));

        return in_array(null, $ids, true) ? throw new BillingRejection('unsupported_schedule') : $ids;
    }

    private static function ref(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function compact(array $params): array
    {
        return array_filter($params, static fn ($v) => $v !== null && $v !== []);
    }

    /** The single item of a subscription with its quantity; anything else is not changed here. */
    private static function item(array $sub): array
    {
        try {
            $item = StripeBillingEvents::item($sub);
        } catch (FinanceException) {
            throw new BillingRejection('unsupported_subscription_shape');
        }

        if (!is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || !is_string($item['id'] ?? null)) {
            throw new BillingRejection('unsupported_subscription_shape');
        }

        return $item;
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
    public static function observedAt(StripeObject $object): ?string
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
