<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/** Converts kernel minor units to the amount unit Stripe expects for a currency. */
final class StripeAmount
{
    /** ISO 4217 zero-decimal currencies that Stripe still prices with two decimals. */
    private const STRIPE_TWO_DECIMAL = ['ISK', 'UGX'];

    /** @return int|null null when Stripe cannot represent the amount exactly */
    public static function toStripe(Money $money): ?int
    {
        $exponent = CurrencyTable::exponent($money->currency);

        if ($money->amount_minor <= 0 || $exponent === null) {
            return null;
        }

        if ($exponent === 0 && in_array($money->currency, self::STRIPE_TWO_DECIMAL, true)) {
            return $money->amount_minor * 100;
        }

        // Three-decimal currencies must end in a zero digit on Stripe.
        if ($exponent === 3 && $money->amount_minor % 10 !== 0) {
            return null;
        }

        return $money->amount_minor;
    }

    /** Inverse of toStripe() for amounts read from a verified payload; null when not exact. */
    public static function fromStripe(int $amount, string $currency): ?Money
    {
        $currency = strtoupper($currency);
        $exponent = CurrencyTable::exponent($currency);

        if ($exponent === null || $amount <= 0) {
            return null;
        }

        if ($exponent === 0 && in_array($currency, self::STRIPE_TWO_DECIMAL, true)) {
            return $amount % 100 === 0 ? new Money(intdiv($amount, 100), $currency) : null;
        }

        return new Money($amount, $currency);
    }

    /** With how many decimals Stripe counts a currency; null for an unknown one. */
    public static function exponent(string $currency): ?int
    {
        $currency = strtoupper($currency);
        $exponent = CurrencyTable::exponent($currency);

        return $exponent === 0 && in_array($currency, self::STRIPE_TWO_DECIMAL, true) ? 2 : $exponent;
    }

    /** An amount of Stripe's balance, negative when money left it; null when not exact. */
    public static function signed(int $amount, string $currency): ?Money
    {
        $money = $amount === 0 ? null : self::fromStripe(abs($amount), $currency);

        return match (true) {
            $amount === 0 => CurrencyTable::exponent(strtoupper($currency)) === null ? null : new Money(0, strtoupper($currency)),
            $money === null => null,
            default => new Money($amount < 0 ? -$money->amount_minor : $money->amount_minor, $money->currency),
        };
    }
}
