<?php

use Carbon\Carbon;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementLedger;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementReviews;
use Elcreator\aFina\Settlement\SettlementStatement;
use Elcreator\aFinaStripe\Settlement\StripeMovement;
use Elcreator\aFinaStripe\Settlement\StripeSettlementSource;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/stripe_settlements.php';

beforeEach(function () {
    if (!interface_exists(\Elcreator\aFina\Settlement\SettlementSource::class) || !StripeSettlementSource::resumable()) {
        $this->markTestSkipped('This aFina does not resume settlements.');
    }

    $this->app = stripeFinanceBoot();
    $this->app['config']->set('cms.settings.aFinaStripe.settlements.enabled', true);
    $this->stripe = stripeSettlements($this->app);
    $this->resume = fn (string $from = '2027-01-05', string $to = '2027-01-06'): SettlementStatement => $this->app->make(SettlementImporter::class)
        ->import(stripeSettleScope(), "{$from}T00:00:00.000Z", "{$to}T00:00:00.000Z", resume: true);
    $this->review = fn (): array => array_values(array_filter((new SettlementReviews($this->app->make(SettlementLedger::class)))->open(1), static fn ($item) => isset($item->details['reason'])));
    $this->day = ['--from' => '2027-01-05', '--to' => '2027-01-05'];
    $this->lists = fn (): int => count(array_keys($this->stripe->paths('get'), '/v1/balance_transactions', true));
});

afterEach(fn () => Carbon::setTestNow());

it('names a refused report permission in the review and goes on from there once it is given', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    $this->stripe->forbidden = ['/v1/reporting'];

    [$code, $out] = stripeSettleCommand(['--from' => '2027-01-05', '--to' => '2027-01-06']);
    $items = ($this->review)();

    expect($code)->toBe(1)
        ->and(preg_replace('/\s+/', ' ', $out))->toContain('lacks the permission report_runs_and_report_types_read. Settlements need')->not->toContain('2027-01-06')
        ->and($items)->toHaveCount(1)
        ->and($items[0]->details)->toMatchArray(['reason' => 'permission_missing', 'note' => 'The Stripe key of this connection lacks the permission report_runs_and_report_types (read).'])
        ->and(json_encode(DB::table(SettlementQueries::IMPORTS)->get()))->not->toContain(STRIPE_FAKE_SECRET_KEY);

    $this->stripe->forbidden = [];
    $asked = ($this->lists)();
    [$code, $out] = stripeSettleCommand($this->day);

    expect($code)->toBe(0)->and($out)->toContain('EUR balanced')
        ->and(($this->lists)())->toBe($asked)
        ->and(($this->review)())->toBe([]);
});

it('stops at a refused permission also before the migration that keeps reasons', function () {
    $this->stripe->forbidden = ['/v1/payouts'];
    Illuminate\Support\Facades\Schema::table(SettlementQueries::IMPORTS, static fn ($table) => $table->dropColumn('resume_state'));

    [$code, $out] = stripeSettleCommand(['--from' => '2027-01-05', '--to' => '2027-01-06']);

    expect($code)->toBe(1)->and($out)->toContain('payout_read')->not->toContain('2027-01-06');
});

it('reports a refused permission also when every day is done', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    stripeSettleCommand($this->day);
    $this->stripe->forbidden = ['/v1/reporting'];

    [$code, $out] = stripeSettleCommand($this->day);

    expect($code)->toBe(1)->and($out)->toContain('lacks the permission')->not->toContain('2027-01-0');
});

it('goes on from the second page of a day that stopped after its first', function () {
    $this->stripe->perPage = 1;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_2', 'charge', 2000, '2027-01-05')->summary('2027-01-05', '0.00', '30.00');
    // What time the report covers, the first page, and the second one fails.
    $this->stripe->failAt = 3;

    expect(stripeSettleCommand($this->day)[0])->toBe(1)
        ->and(stripeSettlementRecord('txn_2'))->not->toBeNull()
        ->and(stripeSettlementRecord('txn_1'))->toBeNull();

    $from = count($this->stripe->requests);
    [$code, $out] = stripeSettleCommand($this->day);
    $lists = array_values(array_filter(array_slice($this->stripe->requests, $from), static fn (array $r) => str_ends_with($r['url'], '/v1/balance_transactions')));

    expect($code)->toBe(0)->and($out)->toContain('EUR balanced')
        ->and(array_column(array_column($lists, 'params'), 'starting_after'))->toBe(['txn_2'])
        ->and(DB::table(SettlementQueries::ENTRIES)->count())->toBe(2)
        ->and(DB::table(SettlementQueries::REVISIONS)->count())->toBe(2);
});

it('reads a stopped day from its start with --again', function () {
    $this->stripe->perPage = 1;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_2', 'charge', 2000, '2027-01-05')->summary('2027-01-05', '0.00', '30.00');
    $this->stripe->failAt = 3;
    stripeSettleCommand($this->day);
    $asked = ($this->lists)();

    expect(stripeSettleCommand($this->day + ['--again' => true])[1])->toContain('EUR balanced')
        ->and(($this->lists)())->toBe($asked + 2);
});

it('records nothing of a page with a movement it cannot read, names it, and reads that page again', function () {
    $this->stripe->perPage = 2;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_bad', 'charge', 1000, '2027-01-05', ['amount' => null])->txn('txn_3', 'charge', 2000, '2027-01-05')
        ->txn('txn_4', 'charge', 500, '2027-01-05')->summary('2027-01-05', '0.00', '45.00')->summary('2027-01-06', '45.00', '45.00');

    [$code, $out] = stripeSettleCommand(['--from' => '2027-01-05', '--to' => '2027-01-06']);

    // Later days are read nevertheless, and the problem is told once.
    expect($code)->toBe(0)
        ->and(substr_count($out, "Stripe's balance transaction txn_bad could not be read."))->toBe(1)
        ->and($out)->toContain('2027-01-06: EUR')
        ->and(($this->review)()[0]->details)->toMatchArray(['reason' => 'unreadable_movement', 'note' => "Stripe's balance transaction txn_bad could not be read."])
        ->and(stripeSettlementRecord('txn_4'))->not->toBeNull()
        ->and(stripeSettlementRecord('txn_1'))->toBeNull();

    $this->stripe->transactions['txn_bad']['amount'] = 1000;
    [, $out] = stripeSettleCommand($this->day);

    expect($out)->toContain('EUR balanced')->not->toContain('could not be read')
        ->and(($this->review)())->toBe([]);
});

it('calls a payout it cannot read an unreadable movement', function () {
    $this->stripe->payout('po_1', 1000, '2027-01-05', '2027-01-05', [], ['automatic' => null])->summary('2027-01-05', '10.00', '0.00');

    $statement = ($this->resume)();
    expect($statement->reason)->toBe('unreadable_movement')->and($statement->note)->toBe("Stripe's payout po_1 could not be read.");

    $this->stripe->payouts['po_1']['automatic'] = true;
    expect(($this->resume)()->line('EUR')->state)->toBe('balanced');
});

it('tells why Stripe has no report, and balances once it has one', function (array $state, string $reason, string $note, array $repaired, int $later) {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    $set = function (array $state): void {
        foreach ($state as $property => $value) {
            $this->stripe->{$property} = $value;
        }
    };
    $set($state);

    $statement = ($this->resume)();
    expect($statement->complete)->toBeFalse()->and($statement->reason)->toBe($reason)->and($statement->note)->toBe($note);

    $set($repaired);
    array_walk($this->stripe->runs, static function (array &$run): void {
        $run['looks'] = min($run['looks'], 0);
    });
    Carbon::setTestNow(Carbon::now()->addSeconds($later));
    $lists = ($this->lists)();
    $statement = ($this->resume)();

    expect($statement->complete)->toBeTrue()->and($statement->line('EUR')->state)->toBe('balanced')
        ->and(($this->lists)())->toBe($lists);
})->with([
    'not there yet' => [['availableTo' => '2027-01-05'], 'report_not_ready', "Stripe's balance report does not cover this period yet.", ['availableTo' => '2027-03-01'], 60],
    'begins later' => [['availableFrom' => '2027-01-06'], 'other', "Stripe's balance report begins after this period does.", ['availableFrom' => '2026-01-01'], 60],
    'pending, ready soon after' => [['pendingLooks' => 1000], 'report_not_ready', "Stripe's balance report is not ready yet.", [], 60],
    'pending, asked again a day later' => [['pendingLooks' => 1000], 'report_not_ready', "Stripe's balance report is not ready yet.", ['pendingLooks' => 1], 86400],
    'failed' => [['runStatus' => 'failed'], 'report_not_ready', 'Stripe could not prepare its balance report.', ['runStatus' => 'succeeded'], 3600],
    'unreadable' => [['csv' => "<html>\nno</html>"], 'other', "Stripe's balance report could not be read.", ['csv' => null], 3600],
]);

it('asks for one new report when the one of the stopped reading stays without a result', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    $this->stripe->runStatus = 'failed';

    ($this->resume)();
    Carbon::setTestNow(Carbon::now()->addHour());
    $statement = ($this->resume)();

    expect($this->stripe->runs)->toHaveCount(2)->and($statement->reason)->toBe('report_not_ready');
});

it('starts over where a reading was stored before pages named what they lack', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    $this->stripe->forbidden = ['/v1/reporting'];
    ($this->resume)();
    $this->stripe->forbidden = [];
    DB::table(SettlementQueries::IMPORTS)->update(['resume_cursor' => json_encode(['step' => 'balances', 'after' => null, 'payouts' => [], 'cut' => true])]);
    $lists = ($this->lists)();

    expect(($this->resume)()->line('EUR')->state)->toBe('balanced')->and(($this->lists)())->toBe($lists + 1);
});

it('keeps the rate of a charge in another currency without its amount', function () {
    $this->stripe->sources = ['ch_1' => 'usd'];
    $this->stripe->txn('txn_1', 'charge', 920, '2027-01-05', ['source' => 'ch_1', 'exchange_rate' => 0.92])->txn('txn_2', 'charge', 80, '2027-01-05', ['source' => 'ch_2'])
        ->summary('2027-01-05', '0.00', '10.00');

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced');
    $entry = stripeSettlementEntry('txn_1');

    expect($entry->rate->toArray())->toMatchArray(['base' => 'USD', 'quote' => 'EUR', 'rate' => '0.92', 'source' => 'stripe', 'date' => '2027-01-05'])
        ->and($entry->original)->toBeNull()
        ->and($entry->references)->toBe(['charge' => 'ch_1'])
        ->and(stripeSettlementEntry('txn_2')->rate)->toBeNull()
        ->and(json_encode(DB::table(SettlementQueries::REVISIONS)->get()))->not->toContain(STRIPE_FIN_PII_NAME);
});

it('reads on without the rate when the key may not read charges', function (int $status) {
    $this->stripe->sources = ['ch_1' => 'usd'];
    $this->stripe->expandStatus = $status;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05', ['source' => 'ch_1', 'exchange_rate' => 0.92])->summary('2027-01-05', '0.00', '10.00');

    $statement = stripeSettle('2027-01-05', '2027-01-06');

    expect($statement->complete)->toBeTrue()->and($statement->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettlementEntry('txn_1')->rate)->toBeNull();
})->with([403, 400]);

it('quotes a rate in major units with the digits of Stripe', function (string $from, string $to, float|int|null $told, ?string $rate, int $per = 1) {
    $found = StripeMovement::rate(['currency' => $to, 'exchange_rate' => $told, 'created' => 1798761600], $from);

    expect($found?->rate)->toBe($rate)->and($found?->per ?? 1)->toBe($per);
})->with([
    ['eur', 'usd', 1.234, '1.234'], ['eur', 'usd', 1, '1'], ['eur', 'usd', 2.0, '2'], ['eur', 'usd', 0.00001234, '0.00001234'],
    ['jpy', 'usd', 0.64, '0.64', 100], ['usd', 'jpy', 1.5625, '156.25'], ['usd', 'jpy', 1.5, '150'], ['usd', 'jpy', 0.001, '0.1'],
    ['kwd', 'usd', 0.325, '3.25'], ['usd', 'kwd', 3.07, '3.07', 10], ['isk', 'eur', 0.0067, '0.0067'],
    ['eur', 'eur', 1.0, null], ['xxx?', 'eur', 1.0, null], ['usd', 'eur', null, null], ['usd', 'eur', 0.0, null], ['usd', 'eur', -1.0, null],
]);

it('writes the same rate whatever precision PHP serializes floats with', function () {
    $before = ini_set('serialize_precision', '17');

    try {
        expect(StripeMovement::rate(['currency' => 'eur', 'exchange_rate' => 0.92, 'created' => 1798761600], 'usd')->rate)->toBe('0.92');
    } finally {
        ini_set('serialize_precision', $before);
    }
});

it('counts a charge that failed after it was booked as money that left', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05', ['source' => 'py_1'])->txn('txn_2', 'charge_failure', -1000, '2027-01-05', ['source' => 'py_1', 'type' => 'payment_failure_refund'])
        ->txn('txn_3', 'partial_capture_reversal', -100, '2027-01-05')->txn('txn_4', 'other_adjustment', 100, '2027-01-05')->summary('2027-01-05', '0.00', '0.00');

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettlementEntry('txn_2')->kind)->toBe('charge_failure')
        ->and(stripeSettlementEntry('txn_3')->kind)->toBe('adjustment')
        ->and(stripeSettlementEntry('txn_4')->kind)->toBe('adjustment');
});
