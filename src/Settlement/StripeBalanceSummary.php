<?php

namespace Elcreator\aFinaStripe\Settlement;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Settlement\SettlementBalance;

/**
 * Reads Stripe's report `balance.summary.1`: a CSV with a row per category and currency, amounts in major units. It
 * counts available, pending and reserved funds together.
 */
final class StripeBalanceSummary
{
    private const SIDES = ['starting_balance' => 'opening', 'ending_balance' => 'closing'];

    /** @return list<SettlementBalance>|null null when the file is not this report or a balance in it cannot be read */
    public static function parse(string $csv): ?array
    {
        $lines = preg_split('/\r\n|\n|\r/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv)));
        $header = array_map(static fn (?string $name) => trim((string) $name), str_getcsv((string) array_shift($lines), ',', '"', ''));
        $told = [];

        if (array_diff(['category', 'currency', 'net_amount'], $header) !== []) {
            return null;
        }

        foreach ($lines as $line) {
            $cells = str_getcsv($line, ',', '"', '');

            if (count($cells) !== count($header)) {
                return null;
            }

            $row = array_combine($header, $cells);
            $side = self::SIDES[$row['category']] ?? null;

            if ($side === null) {
                continue;
            }

            $currency = strtoupper((string) $row['currency']);

            try {
                $money = Money::fromDecimalString((string) $row['net_amount'], $currency);
            } catch (MoneyException) {
                return null;
            }

            if (isset($told[$currency][$side])) {
                return null;
            }

            $told[$currency][$side] = $money;
        }

        $unknown = new Unavailable(Unavailable::NOT_REPORTED);

        return array_values(array_map(static fn (string $currency, array $sides) => new SettlementBalance($sides['opening'] ?? $unknown, $sides['closing'] ?? $unknown, $currency),
            array_keys($told), $told));
    }
}
