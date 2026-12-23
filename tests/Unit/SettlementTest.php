<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementException;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementReconciler;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementSource;
use Elcreator\aFina\Settlement\SettlementSources;
use Elcreator\aFinaStripe\aFinaStripeServiceProvider;
use Elcreator\aFinaStripe\Settlement\StripeBalanceSummary;
use Elcreator\aFinaStripe\Settlement\StripeMovement;
use Elcreator\aFinaStripe\Settlement\StripeSettlementSource;
use Elcreator\aFinaStripe\StripeAmount;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/stripe_settlements.php';

beforeEach(function () {
    if (!interface_exists(SettlementSource::class)) {
        $this->markTestSkipped('This aFina has no settlements.');
    }

    $this->app = stripeFinanceBoot();
    $this->app['config']->set('cms.settings.aFinaStripe.settlements.enabled', true);
    $this->stripe = stripeSettlements($this->app);
});

afterEach(fn () => Carbon::setTestNow());

it('reconciles 120.00 less a fee of 3.78 to 116.22', function () {
    $this->stripe->txn('txn_1', 'charge', 12000, '2027-01-05', ['fee' => 378, 'source' => 'ch_1'])->summary('2027-01-05', '0.00', '116.22');

    $line = stripeSettle('2027-01-05', '2027-01-06')->line('EUR');
    $entry = stripeSettlementEntry('txn_1');

    expect($line->state)->toBe('balanced')
        ->and($line->movements->toDecimalString())->toBe('116.22')
        ->and($line->fees->toDecimalString())->toBe('3.78')
        ->and($line->findings)->toBe([])
        ->and($entry->kind)->toBe(SettlementEntry::CHARGE)
        ->and($entry->postedAt)->toBe('2027-01-05T12:00:00.000Z')
        ->and($entry->availableOn)->toBe('2027-01-07')
        ->and($entry->references)->toBe(['charge' => 'ch_1'])
        ->and($entry->payout)->toBeInstanceOf(Unavailable::class);
});

it('counts the fee of a refund, kept or given back', function () {
    $this->stripe->txn('txn_1', 'refund', -12000, '2027-01-05', ['fee' => -378, 'source' => 're_1'])->txn('txn_2', 'refund', -1000, '2027-01-05', ['fee' => 25, 'source' => 're_2'])
        ->summary('2027-01-05', '200.00', '73.53');

    $line = stripeSettle('2027-01-05', '2027-01-06')->line('EUR');

    expect($line->state)->toBe('balanced')
        ->and($line->fees->toDecimalString())->toBe('-3.53')
        ->and($line->totals['refund']->toDecimalString())->toBe('-130.00')
        ->and(stripeSettlementEntry('txn_1')->fees[0]->direction)->toBe('returned')
        ->and(stripeSettlementEntry('txn_1')->movement()->toDecimalString())->toBe('-116.22')
        ->and(stripeSettlementEntry('txn_2')->fees[0]->direction)->toBe('charged');
});

it('shows a cent nobody explains', function () {
    $this->stripe->txn('txn_1', 'charge', 12000, '2027-01-05', ['fee' => 378])->summary('2027-01-05', '0.00', '116.21');

    $line = stripeSettle('2027-01-05', '2027-01-06')->line('EUR');

    expect($line->state)->toBe('difference')
        ->and($line->difference->toDecimalString())->toBe('-0.01');
});

it('posts an automatic payout on its arrival date, with what it carried', function () {
    $this->stripe->perPage = 2;
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05', ['fee' => 300])->txn('txn_2', 'charge', 5000, '2027-01-05', ['fee' => 150])->txn('txn_3', 'refund', -2000, '2027-01-06', ['source' => 're_1'])
        ->payout('po_1', 12550, '2027-01-06', '2027-01-08', ['txn_1', 'txn_2', 'txn_3'])
        ->summary('2027-01-06', '145.50', '125.50')->summary('2027-01-08', '125.50', '0.00');

    $made = stripeSettle('2027-01-06', '2027-01-07');

    expect($made->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettlementRecord('txn_po_1'))->toBeNull();

    $arrived = stripeSettle('2027-01-08', '2027-01-09');
    $payout = stripeSettlementEntry('txn_po_1');

    expect($arrived->line('EUR')->state)->toBe('balanced')
        ->and($arrived->line('EUR')->findings)->toBe([])
        ->and($payout->postedAt)->toBe('2027-01-08T00:00:00.000Z')
        ->and($payout->date)->toBe('2027-01-06')
        ->and($payout->itemized)->toBeTrue()
        ->and(array_map(fn (string $id) => stripeSettlementEntry($id)->payout, ['txn_1', 'txn_2', 'txn_3']))->toBe(['po_1', 'po_1', 'po_1']);

    // The period's own list does not name the payout, which is no news about it.
    stripeSettle('2027-01-06', '2027-01-07');
    expect(stripeSettlementEntry('txn_3')->payout)->toBe('po_1')
        ->and(stripeSettlementRecord('txn_3')->origin)->toBe('reported');
});

it('tells a payout that is not what it carried', function () {
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05')->payout('po_1', 9000, '2027-01-06', '2027-01-08', ['txn_1'])->summary('2027-01-08', '100.00', '10.00');

    $line = stripeSettle('2027-01-08', '2027-01-09')->line('EUR');

    expect($line->state)->toBe('balanced')
        ->and(array_keys($line->findings))->toBe([SettlementReconciler::PAYOUT_VARIANCE]);
});

it('posts a manual payout when it was made and claims nothing about what it carried', function () {
    $this->stripe->payout('po_1', 5000, '2027-01-06', '2027-01-08', [], ['automatic' => false, 'reconciliation_status' => 'not_applicable'], ['fee' => 50])
        ->summary('2027-01-06', '100.00', '49.50')->summary('2027-01-08', '49.50', '49.50');

    $made = stripeSettle('2027-01-06', '2027-01-07')->line('EUR');
    $arrived = stripeSettle('2027-01-08', '2027-01-09')->line('EUR');

    expect($made->state)->toBe('balanced')
        ->and($made->findings)->toBe([])
        ->and($arrived->state)->toBe('balanced')
        ->and(stripeSettlementEntry('txn_po_1')->itemized)->toBeFalse()
        ->and(stripeSettlementEntry('txn_po_1')->postedAt)->toBe('2027-01-06T12:00:00.000Z');
});

it('waits for the members of a payout Stripe is still reconciling', function () {
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05')->payout('po_1', 10000, '2027-01-06', '2027-01-08', [], ['reconciliation_status' => 'in_progress'])->summary('2027-01-08', '100.00', '0.00');

    expect(stripeSettle('2027-01-08', '2027-01-09')->line('EUR')->findings)->toBe([])
        ->and(stripeSettlementEntry('txn_po_1')->itemized)->toBeNull();

    $this->stripe->payouts['po_1'] = ['reconciliation_status' => 'completed', 'members' => ['txn_1']] + $this->stripe->payouts['po_1'];
    Carbon::setTestNow('2027-03-11 08:00:00');
    stripeSettle('2027-01-08', '2027-01-09');

    expect(stripeSettlementEntry('txn_po_1')->itemized)->toBeTrue()
        ->and(stripeSettlementEntry('txn_1')->payout)->toBe('po_1');
});

it('joins a failed payout, a won dispute and a failed refund with what they take back', function () {
    $this->stripe->txn('txn_d', 'dispute', -5000, '2027-01-05', ['fee' => 1500, 'source' => 'du_1', 'type' => 'adjustment'])
        ->txn('txn_r', 'refund', -700, '2027-01-05', ['source' => 're_1'])
        ->payout('po_1', 1000, '2027-01-05', '2027-01-05', [], ['reconciliation_status' => 'in_progress'])
        ->txn('txn_d2', 'dispute_reversal', 5000, '2027-01-20', ['fee' => -1500, 'source' => 'du_1', 'type' => 'adjustment'])
        ->txn('txn_r2', 'refund_failure', 700, '2027-01-20', ['source' => 're_1'])
        ->txn('txn_p2', 'payout_reversal', 1000, '2027-01-20', ['source' => 'po_1', 'type' => 'payout_failure'])
        ->summary('2027-01-05', '100.00', '18.00')->summary('2027-01-20', '18.00', '100.00');

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettle('2027-01-20', '2027-01-21')->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettlementEntry('txn_d2')->reverses)->toBe('txn_d')
        ->and(stripeSettlementEntry('txn_d2')->feeTotal()->toDecimalString())->toBe('-15.00')
        ->and(stripeSettlementEntry('txn_d2')->providerType)->toBe('adjustment/dispute_reversal')
        ->and(stripeSettlementEntry('txn_r2')->reverses)->toBe('txn_r')
        ->and(stripeSettlementEntry('txn_r2')->kind)->toBe(SettlementEntry::REFUND_REVERSAL)
        ->and(stripeSettlementEntry('txn_p2')->reverses)->toBe('txn_po_1')
        ->and(stripeSettlementEntry('txn_p2')->kind)->toBe(SettlementEntry::PAYOUT_REVERSAL);
});

it('keeps a reserve inside the balance Stripe reports', function () {
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05')
        ->txn('txn_2', 'risk_reserved_funds', -1000, '2027-01-05', ['type' => 'reserved_funds'])
        ->txn('txn_3', 'risk_reserved_funds', 1000, '2027-01-05', ['type' => 'reserve_hold', 'balance_type' => 'risk_reserved'])
        ->txn('txn_4', 'risk_reserved_funds', 1000, '2027-01-20', ['type' => 'reserved_funds'])
        ->txn('txn_5', 'risk_reserved_funds', -1000, '2027-01-20', ['type' => 'reserve_release', 'balance_type' => 'risk_reserved'])
        ->summary('2027-01-05', '0.00', '100.00')->summary('2027-01-20', '100.00', '100.00');

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced')
        ->and(stripeSettle('2027-01-20', '2027-01-21')->line('EUR')->state)->toBe('balanced')
        ->and(array_map(fn (string $id) => stripeSettlementEntry($id)->kind, ['txn_2', 'txn_3', 'txn_4', 'txn_5']))
        ->toBe([SettlementEntry::RESERVE_HOLD, SettlementEntry::RESERVE_HOLD, SettlementEntry::RESERVE_RELEASE, SettlementEntry::RESERVE_RELEASE]);
});

it('reconciles a conversion per currency and joins its two sides', function () {
    $this->stripe->txn('txn_1', 'currency_conversion', -10000, '2027-01-05', ['currency' => 'usd', 'source' => 'fx_1'])->txn('txn_2', 'currency_conversion', 9000, '2027-01-05', ['source' => 'fx_1'])
        ->txn('txn_3', 'fee', -90, '2027-01-05', ['type' => 'stripe_fx_fee'])
        ->txn('txn_4', 'charge', 9100, '2027-01-05', ['exchange_rate' => 0.91, 'fee' => 200])
        ->summary('2027-01-05', '0.00', '178.10')->summary('2027-01-05', '100.00', '0.00', 'usd');

    $day = stripeSettle('2027-01-05', '2027-01-06');

    expect($day->line('EUR')->state)->toBe('balanced')
        ->and($day->line('USD')->state)->toBe('balanced')
        ->and($day->line('EUR')->findings + $day->line('USD')->findings)->toBe([])
        ->and($day->line('EUR')->fees->toDecimalString())->toBe('2.90')
        ->and(stripeSettlementEntry('txn_1')->transfer)->toBe('fx_1')
        // Stripe gives a multiplier and no amount the customer paid: neither is made up.
        ->and(stripeSettlementEntry('txn_4')->original)->toBeNull()
        ->and(stripeSettlementEntry('txn_4')->rate)->toBeNull();
});

it('counts a movement once, however often it is read', function () {
    $this->stripe->perPage = 1;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_2', 'charge', 2000, '2027-01-05')->summary('2027-01-05', '0.00', '30.00')->summary('2027-01-04', '0.00', '30.00');

    stripeSettle('2027-01-05', '2027-01-06');
    Carbon::setTestNow('2027-03-11 08:00:00');
    $again = stripeSettle('2027-01-05', '2027-01-06');
    $wider = stripeSettle('2027-01-04', '2027-01-06');

    expect($again->line('EUR')->state)->toBe('balanced')
        ->and($wider->line('EUR')->state)->toBe('balanced')
        ->and(DB::table(SettlementQueries::ENTRIES)->count())->toBe(2)
        ->and(DB::table(SettlementQueries::REVISIONS)->count())->toBe(2);
});

it('keeps what it read when Stripe fails, and completes the period by reading it again', function () {
    $this->stripe->perPage = 1;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_2', 'charge', 2000, '2027-01-05')->summary('2027-01-05', '0.00', '30.00');
    $this->stripe->failAt = 2;

    expect(fn () => stripeSettle('2027-01-05', '2027-01-06'))->toThrow(SettlementException::class, '(503)')
        ->and(stripeSettlementRecord('txn_2'))->not->toBeNull()
        ->and(stripeSettlementRecord('txn_1'))->toBeNull();

    $statement = stripeSettlement('2027-01-05', '2027-01-06');

    expect($statement->complete)->toBeFalse()
        ->and($statement->problem)->toBe('failed')
        ->and(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced');
});

it('claims no itemized payout when it did not get all of its movements', function () {
    $this->stripe->perPage = 1;
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-03')->txn('txn_2', 'charge', 2000, '2027-01-03')->payout('po_1', 3000, '2027-01-04', '2027-01-05', ['txn_1', 'txn_2'])
        ->summary('2027-01-05', '30.00', '0.00');
    // Two lists of the period, then the payout with the first and the second page of its movements; the third page fails.
    $this->stripe->failAt = 8;

    expect(fn () => stripeSettle('2027-01-05', '2027-01-06'))->toThrow(SettlementException::class)
        ->and(stripeSettlementEntry('txn_2')->payout)->toBe('po_1')
        ->and(stripeSettlementRecord('txn_po_1'))->toBeNull();

    $line = stripeSettle('2027-01-05', '2027-01-06')->line('EUR');
    expect($line->state)->toBe('balanced')
        ->and($line->findings)->toBe([]);
});

it('names the permission a key lacks, and neither the key nor the text of Stripe', function (string $path, string $permission) {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');
    $this->stripe->forbidden = [$path];
    $caught = null;

    if (StripeSettlementSource::resumable()) {
        $statement = stripeSettle('2027-01-05', '2027-01-06');
        $problem = $this->app->make(StripeSettlementSource::class)->problems();

        expect($statement->reason)->toBe('permission_missing')
            // aFina masks 32 word characters in a row.
            ->and(str_replace(' (read)', '_read', $statement->note))->toBe("The Stripe key of this connection lacks the permission {$permission}.")
            ->and($problem)->toHaveCount(1)
            ->and($problem[0])->toContain("lacks the permission {$permission}.")->toContain('Payments and refunds work without them.')->not->toContain('fake');

        return;
    }

    try {
        stripeSettle('2027-01-05', '2027-01-06');
    } catch (SettlementException $e) {
        $caught = $e;
    }

    expect($caught?->getMessage())->toContain("lacks the permission {$permission}.")->toContain('Payments and refunds work without them.')->not->toContain('fake')
        ->and($caught->getPrevious())->toBeNull();
})->with([
    ['/v1/balance_transactions', 'balance_read'], ['/v1/payouts', 'payout_read'], ['/v1/reporting', 'report_runs_and_report_types_read'], ['/v1/files', 'file_read'],
]);

it('reads on after a movement it cannot read and calls the period partial, with an aFina that keeps no reason', function () {
    if (StripeSettlementSource::resumable()) {
        $this->markTestSkipped('This aFina reads an incomplete page again: see SettlementResumeTest.');
    }

    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->txn('txn_bad', 'charge', 1000, '2027-01-05', ['amount' => null])->txn('txn_3', 'charge', 2000, '2027-01-05')->summary('2027-01-05', '0.00', '40.00');

    $statement = stripeSettle('2027-01-05', '2027-01-06');

    expect($statement->complete)->toBeFalse()
        ->and($statement->problem)->toBe('cut_short')
        ->and(stripeSettlementRecord('txn_1'))->not->toBeNull()
        ->and(stripeSettlementRecord('txn_3'))->not->toBeNull()
        ->and($this->app->make(StripeSettlementSource::class)->problems())->toBe(["Stripe's balance transaction txn_bad could not be read."]);
});

it('waits for the report, uses a young one again and sends the key to Stripe only', function () {
    $this->stripe->summary('2027-01-05', '1.00', '1.00')->pendingLooks = 3;

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced');
    stripeSettle('2027-01-05', '2027-01-06');

    expect($this->stripe->paths('post'))->toBe(['/v1/reporting/report_runs'])
        ->and(implode(' ', array_column($this->stripe->requests, 'url')))->not->toContain('evil.example');

    Carbon::setTestNow('2027-03-11 08:00:00');
    stripeSettle('2027-01-05', '2027-01-06');
    expect($this->stripe->paths('post'))->toHaveCount(2);
});

it('leaves a period partial while Stripe has no report of it', function (array $state) {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05')->summary('2027-01-05', '0.00', '10.00');

    foreach ($state as $property => $value) {
        $this->stripe->{$property} = $value;
    }

    $statement = stripeSettle('2027-01-05', '2027-01-06');

    expect($statement->complete)->toBeFalse()
        ->and($statement->line('EUR')->state)->toBe('unknown')
        ->and($this->app->make(StripeSettlementSource::class)->problems())->toHaveCount(1);
})->with([
    'not there yet' => [['availableTo' => '2027-01-05']],
    'never ready' => [['pendingLooks' => 1000]],
    'failed' => [['runStatus' => 'failed']],
    'unreadable' => [['csv' => "<html>\nno</html>"]],
]);

it('does not know the balances of a test account and says so', function () {
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05');
    $line = stripeSettle('2027-01-05', '2027-01-06', 'test')->line('EUR');

    expect($line->state)->toBe('unknown')
        ->and(array_keys($line->findings))->toBe([SettlementReconciler::BALANCE_UNKNOWN])
        ->and($line->movements->toDecimalString())->toBe('10.00')
        ->and(implode(' ', $this->stripe->paths()))->not->toContain('reporting')
        ->and(stripeSettlementRecord('txn_1'))->toBeNull()
        ->and(stripeSettlementRecord('txn_1', 'test'))->not->toBeNull();
});

it('refuses a scope that is not the one of its connection', function () {
    $live = stripeSettleScope();
    $source = $this->app->make(StripeSettlementSource::class);
    $ask = fn (SettlementScope $scope) => fn () => $source->movements(new SettlementRequest($scope, '2027-01-05T00:00:00.000Z', '2027-01-06T00:00:00.000Z'));

    expect($ask(new SettlementScope('stripe', 'test', $live->connectionId, $live->account)))->toThrow(SettlementException::class, 'not the one')
        ->and($ask(new SettlementScope('stripe', 'live', $live->connectionId, 'acct_other')))->toThrow(SettlementException::class, 'not the one')
        ->and($ask(new SettlementScope('stripe', 'live', 'nobody', $live->account)))->toThrow(SettlementException::class, 'names no Stripe connection');

    $this->app->make(ConnectionRepository::class)->replaceCredentials($live->connectionId, stripeFinanceConnectionFor('live')->credentialsRevision(), ['secret_key' => STRIPE_FAKE_SECRET_KEY]);

    expect($ask($live))->toThrow(SettlementException::class, 'of its own mode')
        ->and($this->stripe->requests)->toBe([]);
});

it('maps what Stripe names and leaves the rest to the accountant', function (string $type, string $category, int $amount, string $kind) {
    expect(StripeMovement::kind(['type' => $type, 'reporting_category' => $category, 'amount' => $amount]))->toBe($kind);
})->with([
    ['payment', 'charge', 100, 'charge'], ['payment_refund', 'refund', -100, 'refund'], ['adjustment', 'dispute', -100, 'dispute'], ['adjustment', 'refund_failure', 100, 'refund_reversal'],
    ['payment_failure_refund', 'charge_failure', -100, defined(SettlementEntry::class . '::CHARGE_FAILURE') ? 'charge_failure' : 'adjustment'],
    ['payment_failure_refund', 'charge_failure', 100, defined(SettlementEntry::class . '::CHARGE_FAILURE') ? 'other' : 'adjustment'], ['refund', 'partial_capture_reversal', -100, 'adjustment'], ['adjustment', 'other_adjustment', 100, 'adjustment'],
    ['payout_cancel', 'payout_reversal', 100, 'payout_reversal'], ['stripe_fee', 'fee', -100, 'fee'], ['tax_fee', 'tax', -100, 'fee'], ['topup', 'topup', 100, 'topup'],
    ['reserve_transaction', 'connect_reserved_funds', -100, 'reserve_hold'], ['reserve_transaction', 'connect_reserved_funds', 100, 'reserve_release'],
    ['transfer', 'transfer', -100, 'other'], ['something_new', 'something_new', 5, 'other'], ['charge', 'charge', -100, 'other'],
]);

it('takes a fee for known only when its parts make it', function () {
    $row = ['id' => 'txn_1', 'type' => 'charge', 'reporting_category' => 'charge', 'amount' => 1000, 'currency' => 'eur', 'created' => 1798761600, 'net' => 900, 'fee' => 100];
    $part = fn (int $amount, string $type = 'stripe_fee', string $currency = 'eur') => ['amount' => $amount, 'currency' => $currency, 'type' => $type];
    $entry = fn (array $over) => StripeMovement::entry($over + $row);

    $split = $entry(['fee_details' => [$part(70), $part(20, 'application_fee'), $part(10, 'tax')]]);
    expect(array_map(fn ($fee) => $fee->kind, $split->fees))->toBe(['processing', 'platform', 'tax'])
        ->and($split->feeTotal()->amount_minor)->toBe(100)
        ->and($entry(['fee' => 0, 'fee_details' => []])->fees)->toBe([]);

    foreach ([['fee_details' => []], ['fee_details' => [$part(99)]], ['fee_details' => [$part(100, 'stripe_fee', 'usd')]], ['fee' => null, 'fee_details' => []], ['fee_details' => 'x']] as $over) {
        expect($entry($over)->feeTotal())->toBeNull()
            ->and($entry($over)->movement()->amount_minor)->toBe(900);
    }

    expect($entry(['currency' => 'nope']))->toBeNull()
        ->and($entry(['created' => null]))->toBeNull()
        ->and($entry(['balance_type' => 'issuing', 'fee_details' => []])->balance)->toBe('issuing');
});

it('reads signed amounts, also of currencies Stripe counts with two decimals more', function () {
    expect(StripeAmount::signed(-12345, 'eur')->amount_minor)->toBe(-12345)
        ->and(StripeAmount::signed(0, 'eur')->amount_minor)->toBe(0)
        ->and(StripeAmount::signed(-500, 'jpy')->amount_minor)->toBe(-500)
        ->and(StripeAmount::signed(-12300, 'isk')->amount_minor)->toBe(-123)
        ->and(StripeAmount::signed(-12345, 'isk'))->toBeNull()
        ->and(StripeAmount::signed(0, 'nope'))->toBeNull();
});

it('reads the balance summary, and nothing out of a broken one', function () {
    $head = "category,description,net_amount,currency\r\n";
    $one = StripeBalanceSummary::parse($head . "starting_balance,\"Starting, (2027)\",-5.10,eur\r\nending_balance,x,500,jpy\r\n");

    expect($one[0]->opening->amount_minor)->toBe(-510)
        ->and($one[0]->closing)->toBeInstanceOf(Unavailable::class)
        ->and($one[1]->closing->amount_minor)->toBe(500)
        ->and(StripeBalanceSummary::parse($head))->toBe([])
        ->and(StripeBalanceSummary::parse(''))->toBeNull()
        ->and(StripeBalanceSummary::parse("category,currency\nending_balance,eur"))->toBeNull()
        ->and(StripeBalanceSummary::parse($head . 'ending_balance,x,"1,000.00",eur'))->toBeNull()
        ->and(StripeBalanceSummary::parse($head . 'ending_balance,x,1.00'))->toBeNull()
        ->and(StripeBalanceSummary::parse($head . "ending_balance,x,1.00,eur\nending_balance,x,2.00,eur"))->toBeNull();
});

it('records no payment, refund or event, and no text of a customer', function () {
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05', ['source' => 'ch_1'])->payout('po_1', 10000, '2027-01-05', '2027-01-05', ['txn_1'])->summary('2027-01-05', '0.00', '0.00');

    expect(stripeSettle('2027-01-05', '2027-01-06')->line('EUR')->state)->toBe('balanced')
        // The charge came twice in one reading, in the list of the day and in the one of its payout: counted once.
        ->and(stripeSettlementRecord('txn_1')->revision)->toBe(2)
        ->and(DB::table(SettlementQueries::ENTRIES)->count())->toBe(2)
        ->and(DB::table('afina_events')->count())->toBe(0)
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(json_encode(DB::table(SettlementQueries::REVISIONS)->get()))->not->toContain(STRIPE_FIN_PII_NAME);
});

it('reads day by day, skips the days that are done and goes on where it stopped', function () {
    Carbon::setTestNow('2027-01-08 13:00:00');
    $this->stripe->availableTo = '2027-01-08';
    $this->stripe->availableFrom = '2027-01-03 10:00';
    $this->stripe->txn('txn_1', 'charge', 1000, '2027-01-05');

    foreach (['04' => ['0.00', '0.00'], '05' => ['0.00', '10.00'], '06' => ['10.00', '10.00'], '07' => ['10.00', '10.00']] as $day => [$opening, $closing]) {
        $this->stripe->summary("2027-01-{$day}", $opening, $closing);
    }

    $this->stripe->forbidden = ['/v1/payouts'];
    [$code, $out] = stripeSettleCommand();
    expect($code)->toBe(1)->and($out)->toContain('2027-01-04')->toContain('payout_read')->not->toContain('2027-01-05');

    $this->stripe->forbidden = [];
    [$code, $out] = stripeSettleCommand();
    expect($code)->toBe(0)
        ->and(substr_count($out, 'EUR balanced'))->toBe(4)
        ->and($out)->not->toContain('2027-01-03')->not->toContain('2027-01-08');

    // Read again while payouts may still be settled, then no more.
    Carbon::setTestNow('2027-01-09 13:00:00');
    [, $out] = stripeSettleCommand(['--to' => '2027-01-07']);
    expect(substr_count($out, 'EUR balanced'))->toBe(3)->and($out)->not->toContain('2027-01-04');

    Carbon::setTestNow('2027-02-09 13:00:00');
    stripeSettleCommand(['--from' => '2027-01-04', '--to' => '2027-01-07']);
    $asked = count($this->stripe->requests);
    expect(stripeSettleCommand(['--from' => '2027-01-04', '--to' => '2027-01-07']))->toBe([0, ''])
        ->and(count($this->stripe->requests))->toBe($asked + 1)
        ->and(substr_count(stripeSettleCommand(['--from' => '2027-01-05', '--to' => '2027-01-05', '--again' => true])[1], 'EUR balanced'))->toBe(1);
});

it('reads a day again after the recheck window while Stripe still reconciles one of its payouts', function () {
    $this->stripe->availableFrom = '2027-01-03 10:00';
    $this->stripe->txn('txn_1', 'charge', 10000, '2027-01-05')->payout('po_1', 10000, '2027-01-06', '2027-01-06', [], ['reconciliation_status' => 'in_progress'])
        ->summary('2027-01-06', '100.00', '0.00');

    Carbon::setTestNow('2027-02-09 13:00:00');
    stripeSettleCommand(['--from' => '2027-01-06', '--to' => '2027-01-06']);
    expect(stripeSettlementEntry('txn_po_1')->itemized)->toBeNull();

    $asked = count($this->stripe->requests);
    stripeSettleCommand(['--from' => '2027-01-06', '--to' => '2027-01-06']);
    expect(count($this->stripe->requests))->toBeGreaterThan($asked + 1);

    $this->stripe->payouts['po_1'] = ['reconciliation_status' => 'completed', 'members' => ['txn_1']] + $this->stripe->payouts['po_1'];
    stripeSettleCommand(['--from' => '2027-01-06', '--to' => '2027-01-06']);
    expect(stripeSettlementEntry('txn_po_1')->itemized)->toBeTrue();

    $asked = count($this->stripe->requests);
    stripeSettleCommand(['--from' => '2027-01-06', '--to' => '2027-01-06']);
    expect(count($this->stripe->requests))->toBe($asked + 1);
});

it('refuses days that are none and connections it does not have', function () {
    expect(stripeSettleCommand(['--from' => '2027-02-30'])[0])->toBe(1)
        ->and(stripeSettleCommand(['connection' => 'nobody'])[1])->toContain('No Stripe connection')
        ->and($this->stripe->requests)->toBe([]);
});

it('is off by default and says what turning it on takes', function () {
    $this->app['config']->set('cms.settings.aFinaStripe', []);
    $this->app->forgetInstance(SettlementSources::class);
    (new aFinaStripeServiceProvider($this->app))->register();

    [$code, $out] = stripeSettleCommand();

    expect(aFinaStripeServiceProvider::defaults()['settlements']['enabled'])->toBeFalse()
        ->and($this->app->make(SettlementSources::class)->get('stripe'))->toBeNull()
        ->and($code)->toBe(1)
        ->and(preg_replace('/\s+/', ' ', $out))->toContain('balance_read, payout_read, report_runs_and_report_types_read')
        ->and($this->stripe->requests)->toBe([]);
});

it('registers its source once when it is on, and nothing when the package is off', function () {
    $this->app->forgetInstance(SettlementSources::class);
    $provider = new aFinaStripeServiceProvider($this->app);
    $provider->register();
    $provider->register();
    expect($this->app->make(SettlementSources::class)->get('stripe'))->toBeInstanceOf(StripeSettlementSource::class);

    $this->app['config']->set('cms.settings.aFinaStripe.enabled', false);
    expect(aFinaStripeServiceProvider::settlements($this->app))->toBeFalse();
});

it('reads once a day when it is on, and not at all when it is off', function (bool $on, int $events) {
    $this->app['config']->set('cms.settings.aFinaStripe.settlements.enabled', $on);
    $mutex = new class implements EventMutex, SchedulingMutex {
        public function create($event, $time = null): bool
        {
            return true;
        }

        public function exists($event, $time = null): bool
        {
            return false;
        }

        public function forget(Event $event): void
        {
        }
    };
    $this->app->instance(EventMutex::class, $mutex);
    $this->app->instance(SchedulingMutex::class, $mutex);
    $this->app->singleton(Schedule::class, static fn () => new Schedule('UTC'));

    (new aFinaStripeServiceProvider($this->app))->boot();
    $found = $this->app->make(Schedule::class)->events();

    expect($found)->toHaveCount($events);

    if ($on) {
        expect($found[0]->command)->toContain('afina:stripe:settlements')
            ->and($found[0]->expression)->toBe('0 13 * * *');
    }
})->with([[true, 1], [false, 0]]);
