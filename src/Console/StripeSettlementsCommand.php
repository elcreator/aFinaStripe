<?php

namespace Elcreator\aFinaStripe\Console;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementException;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementRecord;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementStatement;
use Elcreator\aFinaStripe\aFinaStripeServiceProvider;
use Elcreator\aFinaStripe\Settlement\StripeSettlementSource;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

/**
 * Reads Stripe settlements, one UTC day after the other. A day that is done is skipped, so a run that was stopped goes
 * on where it ended. It only reads: no payment, refund or payout is made or recorded.
 */
class StripeSettlementsCommand extends Command
{
    public const NAME = 'afina:stripe:settlements';

    /** Server time. Stripe has a day by noon UTC of the next one; a day not there yet is read by the next run. */
    public const DAILY_AT = '13:00';

    /** Days back without --from: more than a run a day needs, for days it was missed. */
    private const WINDOW = 7;

    /** A day is read again until this many days after its end, and after that while a payout of it is still being reconciled. */
    private const RECHECK = 3;

    protected $signature = self::NAME . ' {connection? : Id of a Stripe connection; every active live one without it}
        {--from= : First UTC day, such as 2027-01-01; seven days back without it}
        {--to= : Last UTC day; the last one Stripe has without it}
        {--again : Read days again that are done, each from its start}';

    protected $description = 'Read what moved the Stripe balance, day by day, for aFina\'s settlement reconciliation.';

    public function handle(Container $app): int
    {
        if (!aFinaStripeServiceProvider::settlements($app)) {
            $this->error('Stripe settlements are off. Give the Stripe key the permissions ' . implode(', ', StripeSettlementSource::PERMISSIONS)
                . ', then set cms.settings.aFinaStripe.settlements.enabled, or AFINASTRIPE_SETTLEMENTS=true.');

            return self::FAILURE;
        }

        $from = $this->day('from');
        $to = $this->day('to');

        if ($from === false || $to === false) {
            $this->error('--from and --to are days such as 2027-01-01.');

            return self::FAILURE;
        }

        $wanted = $this->argument('connection');
        $connections = array_values(array_filter($app->make(ConnectionRepository::class)->list(StripeProvider::ID), static fn (Connection $c) => $wanted === null
            ? $c->environment() === 'live' && $c->status() === 'active' : in_array($wanted, [$c->id(), $c->publicId()], true)));

        if ($wanted !== null && $connections === []) {
            $this->error("No Stripe connection has the id {$wanted}.");

            return self::FAILURE;
        }

        $ok = true;

        foreach ($connections as $connection) {
            // One connection's trouble must not keep the others from being read.
            $ok = $this->read($app, $connection, $from, $to) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function read(Container $app, Connection $connection, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): bool
    {
        $source = $app->make(StripeSettlementSource::class);
        $scope = new SettlementScope(StripeProvider::ID, $connection->environment(), $connection->id(), $connection->accountKey());

        $refused = null;

        try {
            try {
                $reported = $source->reported($scope);
            } catch (SettlementException $e) {
                // The first day is read nevertheless, so that aFina's review names the permission too.
                $refused = $e->getCode() === StripeSettlementSource::REFUSED && StripeSettlementSource::resumable() ? $e : throw $e;
                $reported = null;
            }

            $end = ($reported['to'] ?? Carbon::now('UTC')->toDateTimeImmutable())->setTime(0, 0);
            $end = $to === null ? $end : min($end, $to->modify('+1 day'));
            $day = $from ?? $end->modify('-' . self::WINDOW . ' days');
            $start = $reported['from'] ?? $day;
            // A day that began before Stripe has data has no opening balance.
            $day = max($day, $start == $start->setTime(0, 0) ? $start : $start->setTime(0, 0)->modify('+1 day'));
            $queries = $app->make(SettlementQueries::class);

            for (; $day < $end; $day = $day->modify('+1 day')) {
                $request = new SettlementRequest($scope, $day, $day->modify('+1 day'));
                $statement = $queries->statement($request);

                if (!$this->option('again') && $statement !== null && self::done($queries, $request, $statement, $day)) {
                    continue;
                }

                $statement = $app->make(SettlementImporter::class)->import($scope, $request->from, $request->to,
                    ...(StripeSettlementSource::resumable() ? ['resume' => !$this->option('again')] : []));
                $this->tell($connection, $day, $statement);

                if ($statement->problem !== null && ($statement->reason ?? null) === 'permission_missing') {
                    // It is missing for every other day as well.
                    throw new SettlementException($source->problems()[0] ?? (string) $statement->note);
                }

                // Unreadable movements are the same tomorrow: they are in the reviews, and later days are read nevertheless.
                foreach ($source->problems() as $problem) {
                    $this->warn("  {$problem}");
                }
            }

            unset($request);

            return $refused === null ? true : throw $refused;
        } catch (SettlementException $e) {
            // What was read stays, and the next run goes on where this day stopped.
            $this->error("[{$this->getName()}] {$connection->id()}" . (isset($request) ? " {$day->format('Y-m-d')}" : '') . ": {$e->getMessage()}");

            return false;
        }
    }

    private static function done(SettlementQueries $queries, SettlementRequest $request, SettlementStatement $statement, \DateTimeImmutable $day): bool
    {
        if (!$statement->complete || $statement->problem !== null || $statement->asOf < Timestamp::format($day->modify('+' . (1 + self::RECHECK) . ' days'))) {
            return false;
        }

        // A payout Stripe still reconciles has no members yet, however late: the day is read until Stripe is through with it.
        for ($page = 1; $records = $queries->movements($request, $page); $page++) {
            foreach ($records as $record) {
                if ($record->entry->kind === SettlementEntry::PAYOUT && $record->entry->itemized === null && $record->origin !== SettlementRecord::WITHDRAWN) {
                    return false;
                }
            }
        }

        return true;
    }

    private function tell(Connection $connection, \DateTimeImmutable $day, SettlementStatement $statement): void
    {
        $lines = [];

        foreach ($statement->lines as $line) {
            $lines[] = trim(($line->balance === 'main' ? '' : $line->balance) . " {$line->currency} {$line->state}")
                . ($line->difference === null || $line->difference->amount_minor === 0 ? '' : " {$line->difference->toDecimalString()}");
        }

        $this->line("{$connection->id()} {$day->format('Y-m-d')}: " . ($statement->complete ? '' : 'partial; ') . ($lines === [] ? 'no balance' : implode(', ', $lines)));
    }

    /** @return \DateTimeImmutable|null|false null without the option, false when it is no day */
    private function day(string $option): \DateTimeImmutable|null|false
    {
        $value = $this->option($option);

        if ($value === null) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value, new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $value ? $day : false;
    }
}
