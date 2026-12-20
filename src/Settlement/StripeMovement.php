<?php

namespace Elcreator\aFinaStripe\Settlement;

use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFinaStripe\StripeAmount;

/**
 * One Stripe balance transaction as a settlement entry. Both lists of balance transactions, a period's and a
 * payout's, go through it, so that the same transaction always gives the same entry.
 *
 * The transaction's description is never read: it may name a customer.
 */
final class StripeMovement
{
    /** Types that say more than their reporting category does. 0: a hold when negative, a release when positive. */
    private const TYPES = [
        'reserve_hold' => SettlementEntry::RESERVE_HOLD, 'reserve_release' => SettlementEntry::RESERVE_RELEASE,
        'payment_network_reserve_hold' => SettlementEntry::RESERVE_HOLD, 'payment_network_reserve_release' => SettlementEntry::RESERVE_RELEASE,
        'payout_minimum_balance_hold' => SettlementEntry::RESERVE_HOLD, 'payout_minimum_balance_release' => SettlementEntry::RESERVE_RELEASE,
        'reserved_funds' => 0, 'reserve_transaction' => 0,
        'stripe_fee' => SettlementEntry::FEE, 'stripe_fx_fee' => SettlementEntry::FEE, 'tax_fee' => SettlementEntry::FEE,
        'currency_conversion' => SettlementEntry::CONVERSION,
        'topup' => SettlementEntry::TOPUP, 'topup_reversal' => SettlementEntry::TOPUP,
    ];

    private const CATEGORIES = [
        'charge' => SettlementEntry::CHARGE,
        'refund' => SettlementEntry::REFUND, 'refund_failure' => SettlementEntry::REFUND_REVERSAL,
        'dispute' => SettlementEntry::DISPUTE, 'dispute_reversal' => SettlementEntry::DISPUTE_REVERSAL,
        'payout' => SettlementEntry::PAYOUT, 'payout_reversal' => SettlementEntry::PAYOUT_REVERSAL,
        'fee' => SettlementEntry::FEE,
        // No customer got money back: a debit that bounced, or the part of an authorization never captured.
        'charge_failure' => SettlementEntry::ADJUSTMENT, 'partial_capture_reversal' => SettlementEntry::ADJUSTMENT,
        'other_adjustment' => SettlementEntry::ADJUSTMENT,
    ];

    /** Kinds with one sign only; the kernel refuses the other one. */
    private const POSITIVE = [SettlementEntry::CHARGE, SettlementEntry::REFUND_REVERSAL, SettlementEntry::DISPUTE_REVERSAL];
    private const NEGATIVE = [SettlementEntry::REFUND, SettlementEntry::DISPUTE];

    /** Stripe's balance report counts reserved funds in, so one kernel balance holds both. The others are balances of their own. */
    private const MAIN = ['payments', 'risk_reserved'];

    private const REFERENCES = ['ch' => 'charge', 'py' => 'charge', 're' => 'refund', 'pyr' => 'refund', 'dp' => 'dispute', 'du' => 'dispute', 'po' => 'payout',
        'tu' => 'topup', 'tr' => 'transfer'];

    /** @param array<array-key, mixed> $row a balance transaction */
    public static function kind(array $row): string
    {
        $type = self::text($row, 'type');
        $category = self::text($row, 'reporting_category');
        $amount = is_int($row['amount'] ?? null) ? $row['amount'] : 0;
        $kind = self::TYPES[$type] ?? self::CATEGORIES[$category] ?? SettlementEntry::OTHER;

        return match (true) {
            $kind === 0 => $amount < 0 ? SettlementEntry::RESERVE_HOLD : SettlementEntry::RESERVE_RELEASE,
            in_array($kind, self::POSITIVE, true) && $amount < 0, in_array($kind, self::NEGATIVE, true) && $amount > 0 => SettlementEntry::OTHER,
            default => $kind,
        };
    }

    /**
     * @param array<array-key, mixed> $row a balance transaction
     * @param array<string, mixed> $with named arguments of SettlementEntry only the caller knows, such as payout or reverses
     * @return SettlementEntry|null null when its id, amount or time cannot be read
     */
    public static function entry(array $row, array $with = []): ?SettlementEntry
    {
        $currency = strtoupper(self::text($row, 'currency'));
        $amount = self::money($row['amount'] ?? null, $currency);
        $postedAt = self::time($row['created'] ?? null);

        if ($amount === null || $postedAt === null || self::text($row, 'id') === '') {
            return null;
        }

        $type = self::text($row, 'type');
        $category = self::text($row, 'reporting_category');
        $balance = self::text($row, 'balance_type');
        $source = self::source($row);
        $kind = self::kind($row);
        $known = [
            'sourceId' => self::text($row, 'id'),
            'kind' => $kind,
            'amount' => $amount,
            'postedAt' => $postedAt,
            'fees' => self::fees($row, $currency),
            'net' => self::money($row['net'] ?? null, $currency),
            'balance' => $balance === '' || in_array($balance, self::MAIN, true) ? SettlementEntry::MAIN : $balance,
            'availableOn' => self::time($row['available_on'] ?? null)?->format('Y-m-d'),
            // Two sides of one conversion are joined by the object that made them; a side alone stays open for review.
            'transfer' => $kind === SettlementEntry::CONVERSION ? $source : null,
            'references' => $source === null ? [] : [self::REFERENCES[strstr($source, '_', true)] ?? 'source' => $source],
            'providerType' => substr($type === $category || $category === '' ? $type : trim("{$type}/{$category}", '/'), 0, 64) ?: null,
        ];

        try {
            return new SettlementEntry(...$with + $known);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $row */
    public static function source(array $row): ?string
    {
        $source = $row['source'] ?? null;

        return is_string($source) && preg_match('/^[A-Za-z0-9_]{1,191}$/D', $source) === 1 ? $source : null;
    }

    public static function time(mixed $timestamp): ?\DateTimeImmutable
    {
        return is_int($timestamp) && $timestamp > 0 ? (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC')) : null;
    }

    /**
     * The details have to make the fee: otherwise which fees these were is unknown, while the net stays known.
     *
     * @param array<array-key, mixed> $row
     * @return list<PaymentFee>|Unavailable
     */
    private static function fees(array $row, string $currency): array|Unavailable
    {
        $total = $row['fee'] ?? null;
        $details = $row['fee_details'] ?? [];
        $unknown = new Unavailable(Unavailable::NOT_REPORTED);

        if (!is_int($total) || !is_array($details)) {
            return $unknown;
        }

        $fees = [];

        foreach ($details as $detail) {
            $amount = is_array($detail) && is_int($detail['amount'] ?? null) ? $detail['amount'] : null;
            $money = $amount === null ? null : self::money(abs($amount), $currency);

            if ($money === null || strtoupper(self::text($detail, 'currency')) !== $currency) {
                return $unknown;
            }

            $total -= $amount;

            if ($amount === 0) {
                continue;
            }

            $type = self::text($detail, 'type');

            try {
                $fees[] = new PaymentFee($money, match ($type) {
                    'stripe_fee' => PaymentFee::PROCESSING,
                    'application_fee' => PaymentFee::PLATFORM,
                    default => $type,
                }, $amount < 0 ? PaymentFee::RETURNED : PaymentFee::CHARGED);
            } catch (InvalidEventException) {
                return $unknown;
            }
        }

        return $total === 0 ? $fees : $unknown;
    }

    private static function money(mixed $amount, string $currency): ?Money
    {
        try {
            return is_int($amount) ? StripeAmount::signed($amount, $currency) : null;
        } catch (MoneyException) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $row */
    private static function text(array $row, string $key): string
    {
        return is_string($row[$key] ?? null) ? $row[$key] : '';
    }
}
