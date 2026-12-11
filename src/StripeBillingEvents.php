<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\PendingChange;
use Elcreator\aFina\Finance\Data\PendingUpdate;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\SubscriptionInvoice;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\FinanceException;

/**
 * Stripe Billing objects as aFina sees them: the minimal verified data kept from subscription, schedule and
 * invoice objects (no customer details), and their normalization into SubscriptionStates and invoice facts.
 *
 * Shapes follow the pinned API version (basil and later: the period on the subscription item, the invoice's
 * subscription under `parent.subscription_details`, its PaymentIntent under `payments`, line prices under
 * `pricing.price_details`), with the earlier top-level fields read as a fallback for endpoints on an older version.
 * Only objects carrying metadata `afina_local_ref` (set at checkout) are ours; others are ignored.
 */
final class StripeBillingEvents
{
    /** Metadata key of the subscriber reference the site passed at checkout. */
    public const META_LOCAL = 'afina_local_ref';

    /** Events whose object is one Subscription; each reports its state at the event time. */
    public const SUBSCRIPTION_EVENTS = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.trial_will_end',
        'customer.subscription.paused',
        'customer.subscription.resumed',
        'customer.subscription.pending_update_applied',
        'customer.subscription.pending_update_expired',
    ];

    public const INVOICE_PAID = 'invoice.paid';

    /** Failed invoice attempts and the reason each records. */
    public const INVOICE_FAILURES = [
        'invoice.payment_failed' => 'payment_failed',
        'invoice.payment_action_required' => 'authentication_required',
    ];

    /** Accepted without a fact: no money moved, and the kernel has no use for a finalized invoice. */
    public const INVOICE_FINALIZED = 'invoice.finalized';

    /** Stripe subscription statuses onto the kernel's five; aFina shows `trialing` as active while `subscriptions.trialing_as_active` is on. */
    private const STATUSES = [
        'trialing' => 'trialing',
        'active' => 'active',
        'past_due' => 'past_due',
        'unpaid' => 'past_due',
        // Collection stopped after a trial without a payment method: no access is paid, but the customer can still pay.
        'paused' => 'past_due',
        'incomplete' => 'incomplete',
        'incomplete_expired' => 'canceled',
        'canceled' => 'canceled',
    ];

    private const BILLING_REASONS = [
        'subscription_create' => 'create',
        'subscription_cycle' => 'cycle',
        'subscription_update' => 'update',
    ];

    /** Schedule statuses that still apply their future phases. */
    private const LIVE_SCHEDULES = ['active', 'not_started'];

    public static function isSubscriptionEvent(string $type): bool
    {
        return in_array($type, self::SUBSCRIPTION_EVENTS, true);
    }

    public static function isInvoiceEvent(string $type): bool
    {
        return $type === self::INVOICE_PAID || $type === self::INVOICE_FINALIZED || isset(self::INVOICE_FAILURES[$type]);
    }

    /** @return array<string, mixed>|null the fields of a Subscription that a state needs; null when it is none */
    public static function minimalSubscription(array $o): ?array
    {
        if (($o['object'] ?? 'subscription') !== 'subscription' || !is_string($o['id'] ?? null) || $o['id'] === '') {
            return null;
        }

        $items = $o['items']['data'] ?? null;

        return [
            'id' => $o['id'],
            'status' => self::str($o['status'] ?? null),
            'customer' => self::id($o['customer'] ?? null),
            'local_ref' => self::str($o['metadata'][self::META_LOCAL] ?? null),
            'items' => is_array($items) ? array_values(array_map(static fn ($item) => is_array($item) ? [
                'id' => self::str($item['id'] ?? null),
                'price' => self::id($item['price'] ?? null),
                'product' => self::id($item['price']['product'] ?? null),
                'currency' => self::str($item['price']['currency'] ?? null),
                'quantity' => self::int($item['quantity'] ?? null),
                'start' => self::int($item['current_period_start'] ?? null),
                'end' => self::int($item['current_period_end'] ?? null),
            ] : [], $items)) : null,
            'items_complete' => is_array($items) && ($o['items']['has_more'] ?? false) === false,
            // Before API 2025-03-31 the period was on the subscription itself.
            'period_start' => self::int($o['current_period_start'] ?? null),
            'period_end' => self::int($o['current_period_end'] ?? null),
            'cancel_at_period_end' => is_bool($o['cancel_at_period_end'] ?? null) ? $o['cancel_at_period_end'] : null,
            'cancel_at' => self::int($o['cancel_at'] ?? null),
            'canceled_at' => self::int($o['canceled_at'] ?? null),
            'ended_at' => self::int($o['ended_at'] ?? null),
            'schedule' => self::id($o['schedule'] ?? null),
            'pending_update' => ($o['pending_update'] ?? null) !== null,
            // Stripe applies a pending update once latest_invoice is paid; the update names no invoice itself.
            'pending_price' => self::pendingPrice($o['pending_update'] ?? null),
            'latest_invoice' => self::id($o['latest_invoice'] ?? null),
            'trial_end' => self::int($o['trial_end'] ?? null),
        ];
    }

    /** The one price a pending update moves to; null when it names none or several. */
    private static function pendingPrice(mixed $update): ?string
    {
        $items = is_array($update) && is_array($update['subscription_items'] ?? null) ? array_filter($update['subscription_items'], 'is_array') : [];
        $prices = array_values(array_unique(array_map(static fn ($i) => self::id($i['price'] ?? null), $items)));

        return count($prices) === 1 ? $prices[0] : null;
    }

    /** @return array<string, mixed>|null the phases of a Subscription Schedule; null when it is none */
    public static function minimalSchedule(array $s): ?array
    {
        if (($s['object'] ?? 'subscription_schedule') !== 'subscription_schedule' || !is_string($s['id'] ?? null)) {
            return null;
        }

        $phases = is_array($s['phases'] ?? null) ? $s['phases'] : [];

        return [
            'id' => $s['id'],
            'status' => self::str($s['status'] ?? null),
            'subscription' => self::id($s['subscription'] ?? null),
            'current_start' => self::int($s['current_phase']['start_date'] ?? null),
            'phases' => array_values(array_map(static fn ($p) => [
                'start' => self::int($p['start_date'] ?? null),
                'end' => self::int($p['end_date'] ?? null),
                'items' => array_values(array_map(static fn ($i) => [
                    'price' => self::id($i['price'] ?? null),
                    'quantity' => self::int($i['quantity'] ?? null),
                ], is_array($p['items'] ?? null) ? array_filter($p['items'], 'is_array') : [])),
            ], array_filter($phases, 'is_array'))),
        ];
    }

    /** @return array<string, mixed>|null the fields of an Invoice its facts need; null when it is none */
    public static function minimalInvoice(array $o): ?array
    {
        if (($o['object'] ?? 'invoice') !== 'invoice' || !is_string($o['id'] ?? null) || $o['id'] === '') {
            return null;
        }

        $details = is_array($o['parent']['subscription_details'] ?? null) ? $o['parent']['subscription_details'] : null;
        $lines = $o['lines']['data'] ?? null;
        $payments = $o['payments']['data'] ?? null;

        return [
            'id' => $o['id'],
            'status' => self::str($o['status'] ?? null),
            'billing_reason' => self::str($o['billing_reason'] ?? null),
            'currency' => self::str($o['currency'] ?? null),
            'amount_paid' => self::int($o['amount_paid'] ?? null),
            'amount_due' => self::int($o['amount_due'] ?? null),
            'attempt_count' => self::int($o['attempt_count'] ?? null),
            'next_payment_attempt' => self::int($o['next_payment_attempt'] ?? null),
            'paid_at' => self::int($o['status_transitions']['paid_at'] ?? null),
            'subscription' => $details !== null ? self::id($details['subscription'] ?? null) : self::id($o['subscription'] ?? null),
            'local_ref' => self::str(($details ?? $o['subscription_details'] ?? [])['metadata'][self::META_LOCAL] ?? null),
            'lines' => is_array($lines) ? array_values(array_map(static fn ($l) => self::minimalLine($l), array_filter($lines, 'is_array'))) : [],
            'lines_complete' => is_array($lines) && ($o['lines']['has_more'] ?? false) === false,
            // Null when the payload does not list them (Stripe includes them only on request); verify() reads them then,
            // as it does when the list is cut short.
            'payments' => is_array($payments) ? self::minimalPayments($payments) : null,
            'payments_complete' => is_array($payments) && ($o['payments']['has_more'] ?? null) === false,
            'legacy_intent' => self::id($o['payment_intent'] ?? null),
        ];
    }

    /** @return list<array<string, mixed>> the InvoicePayment fields that link an invoice to its PaymentIntent */
    public static function minimalPayments(array $payments): array
    {
        return array_values(array_map(static fn ($p) => [
            'type' => self::str($p['payment']['type'] ?? null),
            'intent' => self::id($p['payment']['payment_intent'] ?? null),
            'status' => self::str($p['status'] ?? null),
            'amount_paid' => self::int($p['amount_paid'] ?? null),
            'currency' => self::str($p['currency'] ?? null),
        ], array_filter($payments, 'is_array')));
    }

    /** Whether the minimal object is one this site created through checkout. */
    public static function ours(?array $minimal): bool
    {
        return is_array($minimal) && is_string($minimal['local_ref'] ?? null);
    }

    /**
     * @param array<string, mixed> $data verify()'s data of a subscription or invoice event
     * @throws FinanceException when an object of ours cannot be read safely
     */
    public static function normalize(string $type, array $data): ProviderFacts
    {
        $created = $data['created'] ?? null;

        if (self::isSubscriptionEvent($type)) {
            $sub = $data['subscription'] ?? null;

            if (!self::ours($sub)) {
                return ProviderFacts::none();
            }

            if (($data['fresh'] ?? null) === 'unreadable') {
                throw new FinanceException('Stripe no longer returns this subscription as one of ours.');
            }

            // verify() re-read the subscription: its state is timed by Stripe's clock at that read, not by the event.
            if (is_string($data['observed_at'] ?? null)) {
                return new ProviderFacts(self::state($sub, $data['schedule'] ?? null, $data['observed_at']));
            }

            self::positive($created, 'event time');

            return new ProviderFacts(self::state($sub, $data['schedule'] ?? null, self::at($created)));
        }

        $invoice = $data['invoice'] ?? null;

        if (!self::isInvoiceEvent($type) || !self::ours($invoice) || $type === self::INVOICE_FINALIZED) {
            return ProviderFacts::none();
        }

        self::positive($created, 'event time');

        return $type === self::INVOICE_PAID ? self::paid($invoice, $created) : self::failed($invoice, $created, self::INVOICE_FAILURES[$type]);
    }

    /**
     * The kernel state of a minimal subscription, with the price change its schedule applies later, if any.
     *
     * @throws FinanceException for a status, item or schedule this provider does not map
     */
    public static function state(array $sub, ?array $schedule, string $observedAt): SubscriptionState
    {
        $status = self::STATUSES[$sub['status'] ?? ''] ?? throw new FinanceException('Unknown Stripe subscription status.');
        $item = self::item($sub);
        $start = $item['start'] ?? $sub['period_start'] ?? null;
        $end = $item['end'] ?? $sub['period_end'] ?? null;
        self::positive($start, 'period start');
        self::positive($end, 'period end');

        if (!is_bool($sub['cancel_at_period_end'] ?? null)) {
            throw new FinanceException('The subscription does not say whether it cancels at the period end.');
        }

        // A cancel_at within the period ends it by then; one after the period end is reported once that period starts.
        $cancelAt = $sub['cancel_at'] ?? null;
        $cancelAtEnd = $status !== 'canceled' && ($sub['cancel_at_period_end'] || ($cancelAt !== null && $cancelAt <= $end));
        $endedAt = $status === 'canceled' ? ($sub['ended_at'] ?? $sub['canceled_at'] ?? null) : null;
        $trialEnd = $sub['trial_end'] ?? null;

        return new SubscriptionState(
            $sub['id'],
            $status,
            $observedAt,
            (string) ($item['product'] ?? ''),
            $item['price'],
            self::at($start),
            self::at($end),
            $cancelAtEnd,
            $endedAt === null ? null : self::at($endedAt),
            $status === 'canceled' ? null : self::pending($sub, $item, $start, $schedule),
            $sub['customer'] ?? null,
            $sub['local_ref'] ?? null,
            trialEndsAt: is_int($trialEnd) && $trialEnd > 0 ? self::at($trialEnd) : null,
            pendingUpdate: $status === 'canceled' ? null : self::pendingUpdate($sub),
        );
    }

    /**
     * The price change that waits for its update invoice; null without one, and null when its single price or the
     * invoice cannot be read (e.g. a receipt stored before these fields were kept): the price stays the old one either way.
     */
    private static function pendingUpdate(array $sub): ?PendingUpdate
    {
        $price = $sub['pending_price'] ?? null;
        $invoice = $sub['latest_invoice'] ?? null;

        if (($sub['pending_update'] ?? false) !== true || !is_string($price) || !is_string($invoice)) {
            return null;
        }

        return new PendingUpdate($price, $invoice);
    }

    /** The single item of a subscription; this provider changes only single-price subscriptions. */
    public static function item(array $sub): array
    {
        $items = $sub['items'] ?? null;

        if (($sub['items_complete'] ?? false) !== true || !is_array($items) || count($items) !== 1
            || !is_string($items[0]['price'] ?? null) || $items[0]['price'] === '') {
            throw new FinanceException('Only a subscription with exactly one priced item is supported.');
        }

        return $items[0];
    }

    /**
     * The earliest phase starting after the current period start whose price differs from the current one: that
     * phase begins later, so its price is a pending change. Once it applies, the period starts with it.
     */
    private static function pending(array $sub, array $item, int $start, ?array $schedule): ?PendingChange
    {
        if ($schedule === null || ($sub['schedule'] ?? null) === null || !in_array($schedule['status'] ?? null, self::LIVE_SCHEDULES, true)) {
            return null;
        }

        if (($schedule['subscription'] ?? null) !== $sub['id'] || ($schedule['id'] ?? null) !== $sub['schedule']) {
            throw new FinanceException('The schedule belongs to another subscription.');
        }

        $phases = $schedule['phases'] ?? [];
        usort($phases, static fn ($a, $b) => ($a['start'] ?? 0) <=> ($b['start'] ?? 0));

        foreach ($phases as $phase) {
            self::positive($phase['start'] ?? null, 'phase start');

            if ($phase['start'] <= $start) {
                continue;
            }

            $prices = array_values(array_unique(array_map(static fn ($i) => $i['price'] ?? null, $phase['items'] ?? [])));

            if (count($prices) !== 1 || !is_string($prices[0]) || $prices[0] === '') {
                throw new FinanceException('A schedule phase must bill exactly one price.');
            }

            if ($prices[0] !== $item['price']) {
                return new PendingChange($prices[0], self::at($phase['start']));
            }
        }

        return null;
    }

    private static function paid(array $invoice, int $created): ProviderFacts
    {
        if (($invoice['status'] ?? null) !== 'paid' || !is_int($invoice['amount_paid'] ?? null) || $invoice['amount_paid'] < 0) {
            throw new FinanceException('A paid invoice must say it is paid and how much.');
        }

        // A zero invoice (a trial, a full discount) moves no money: nothing to capture or refund.
        if ($invoice['amount_paid'] === 0) {
            return ProviderFacts::none();
        }

        $money = is_string($invoice['currency'] ?? null) ? StripeAmount::fromStripe($invoice['amount_paid'], $invoice['currency']) : null;
        $money ?? throw new FinanceException('The invoice amount is not representable.');
        $intent = self::paidIntent($invoice);
        $occurred = $invoice['paid_at'] ?? $created;
        self::positive($occurred, 'payment time');

        return new ProviderFacts(new ProviderFact(
            FactKind::CAPTURE,
            // The PaymentIntent, as every capture of this provider: refunds go to it, and one PaymentIntent is one payment.
            $intent,
            $intent,
            null,
            $money,
            self::at($occurred),
            '',
            self::evidence($invoice, ['payment_intent' => $intent]),
            invoice: self::invoice($invoice),
        ));
    }

    /** The one paid PaymentIntent of an invoice, checked against the amount and currency the invoice reports. */
    private static function paidIntent(array $invoice): string
    {
        $legacy = $invoice['legacy_intent'] ?? null;
        $payments = $invoice['payments'] ?? null;

        if (($invoice['payments_unreadable'] ?? false) === true) {
            throw new FinanceException('The payments of the invoice could not be listed in full.');
        }

        if ($payments === null) {
            return is_string($legacy) && str_starts_with($legacy, 'pi_') ? $legacy : throw new FinanceException('The invoice names no PaymentIntent.');
        }

        $paid = array_values(array_filter($payments, static fn ($p) => ($p['status'] ?? null) === 'paid'));

        if (count($paid) !== 1 || ($paid[0]['type'] ?? null) !== 'payment_intent' || !is_string($paid[0]['intent'] ?? null)
            || !str_starts_with($paid[0]['intent'], 'pi_')) {
            throw new FinanceException('A paid invoice must be paid by exactly one PaymentIntent.');
        }

        $p = $paid[0];

        if ($p['amount_paid'] !== $invoice['amount_paid'] || strtolower((string) $p['currency']) !== strtolower((string) $invoice['currency'])
            || ($legacy !== null && $legacy !== $p['intent'])) {
            throw new FinanceException('The invoice payment does not match the invoice.');
        }

        return $p['intent'];
    }

    private static function failed(array $invoice, int $created, string $reason): ProviderFacts
    {
        $attempt = $invoice['attempt_count'] ?? null;

        // A failure is an attempt, which Stripe counts from 1.
        if (!is_int($attempt) || $attempt < 1) {
            throw new FinanceException('A failed invoice must count its attempts.');
        }

        $due = $invoice['amount_due'] ?? null;
        $money = is_int($due) && $due > 0 && is_string($invoice['currency'] ?? null) ? StripeAmount::fromStripe($due, $invoice['currency']) : null;

        return new ProviderFacts(new ProviderFact(
            FactKind::FAILURE,
            'failure:' . $invoice['id'] . ':' . $attempt,
            // No payment is touched by a failed attempt; the invoice keys it.
            $invoice['id'],
            null,
            $money,
            self::at($created),
            '',
            self::evidence($invoice, ['attempt' => $attempt]),
            $reason,
            invoice: self::invoice($invoice, $attempt),
        ));
    }

    private static function invoice(array $invoice, int $attempt = 1): SubscriptionInvoice
    {
        if (!is_string($invoice['subscription'] ?? null) || $invoice['subscription'] === '') {
            throw new FinanceException('The invoice names no subscription.');
        }

        [$start, $end, $price, $product] = self::period($invoice);
        $next = $invoice['next_payment_attempt'] ?? null;

        return new SubscriptionInvoice(
            $invoice['id'],
            $invoice['subscription'],
            self::BILLING_REASONS[$invoice['billing_reason'] ?? ''] ?? 'other',
            $start === null ? null : self::at($start),
            $end === null ? null : self::at($end),
            $product,
            $price,
            $invoice['local_ref'],
            $attempt,
            is_int($next) && $next > 0 ? self::at($next) : null,
        );
    }

    /**
     * Price and service period of an invoice from its subscription lines that charge (amount above zero): a renewal
     * has one, a proration top-up charges the new price for the rest of the period. When those lines bill more than
     * one price, or the list is cut short, price and period stay empty rather than guessed.
     *
     * @return array{0: ?int, 1: ?int, 2: string, 3: string}
     */
    private static function period(array $invoice): array
    {
        $charged = array_values(array_filter($invoice['lines'] ?? [], static fn ($l) => ($l['subscription'] ?? false) === true && ($l['amount'] ?? 0) > 0));
        $prices = array_values(array_unique(array_map(static fn ($l) => $l['price'] ?? null, $charged)));

        if (($invoice['lines_complete'] ?? false) !== true || count($prices) !== 1 || !is_string($prices[0])) {
            return [null, null, '', ''];
        }

        $starts = array_filter(array_column($charged, 'start'), 'is_int');
        $ends = array_filter(array_column($charged, 'end'), 'is_int');
        $complete = count($starts) === count($charged) && count($ends) === count($charged);

        return [$complete ? min($starts) : null, $complete ? max($ends) : null, $prices[0], (string) ($charged[0]['product'] ?? '')];
    }

    /** @return array<string, mixed> */
    private static function minimalLine(array $l): array
    {
        $item = $l['parent']['subscription_item_details'] ?? null;
        // A proration may arrive as an invoice item of the subscription rather than as its item.
        $invoiceItem = $l['parent']['invoice_item_details'] ?? null;
        $pricing = $l['pricing']['price_details'] ?? null;

        return [
            'subscription' => is_array($item) || (is_array($invoiceItem) && is_string($invoiceItem['subscription'] ?? null))
                || ($l['type'] ?? null) === 'subscription' || (($l['proration'] ?? false) === true && is_string($l['subscription'] ?? null)),
            'price' => is_array($pricing) ? self::id($pricing['price'] ?? null) : self::id($l['price'] ?? null),
            'product' => is_array($pricing) ? self::str($pricing['product'] ?? null) : self::id($l['price']['product'] ?? null),
            'amount' => self::int($l['amount'] ?? null),
            'start' => self::int($l['period']['start'] ?? null),
            'end' => self::int($l['period']['end'] ?? null),
        ];
    }

    /** @return array<string, scalar> */
    private static function evidence(array $invoice, array $extra): array
    {
        return array_filter([
            'invoice' => $invoice['id'],
            'subscription' => $invoice['subscription'] ?? null,
            'billing_reason' => $invoice['billing_reason'] ?? null,
        ] + $extra, static fn ($v) => $v !== null && $v !== '');
    }

    /** @phpstan-assert int $value */
    private static function positive(mixed $value, string $what): void
    {
        if (!is_int($value) || $value <= 0) {
            throw new FinanceException("The Stripe {$what} is missing.");
        }
    }

    public static function at(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $timestamp);
    }

    /** The id of a Stripe reference, whether sent as an id or as an expanded object. */
    private static function id(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
