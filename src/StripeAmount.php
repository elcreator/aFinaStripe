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
}
