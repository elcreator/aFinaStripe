<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementLedger;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementRecord;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementSources;
use Elcreator\aFina\Settlement\SettlementStatement;
use Elcreator\aFinaStripe\Settlement\StripeSettlementSource;
use Illuminate\Container\Container;

require_once __DIR__ . '/stripe_finance.php';

/**
 * An offline Stripe account with a balance: it answers the lists, payouts and reports of settlements from what a test
 * put in, shaped after Stripe's documentation and never recorded from it. Filters and paging work as documented.
 */
class FakeStripeBalance extends FakeStripeHttp
{
    /** @var array<string, array<string, mixed>> by id */
    public array $transactions = [];
    /** @var array<string, array<string, mixed>> by id, with `members` */
    public array $payouts = [];
    /** @var array<string, array<string, array{0: string|null, 1: string|null}>> first day => currency => opening, closing in major units */
    public array $summaries = [];
    /** @var array<string, array<string, mixed>> */
    public array $runs = [];
    public string $availableFrom = '2026-01-01';
    public string $availableTo = '2027-03-01';
    /** How often a new run says that it is pending. */
    public int $pendingLooks = 1;
    public string $runStatus = 'succeeded';
    public ?string $csv = null;
    public int $perPage = 100;
    /** @var list<string> path prefixes the key may not use */
    public array $forbidden = [];
    /** @var array<string, string> id of a charge, refund or dispute => the customer's currency */
    public array $sources = [];
    /** What a key gets that may not read the objects behind transactions; null lets it. */
    public ?int $expandStatus = null;
    /** The request that fails once, counted from 1. */
    public ?int $failAt = null;

    /** @param array<string, mixed> $over amounts in cents */
    public function txn(string $id, string $category, int $amount, string $day, array $over = []): self
    {
        $fee = $over['fee'] ?? 0;
        $created = strtotime("{$day} 12:00 UTC");
        $this->transactions[$id] = $over + ['id' => $id, 'object' => 'balance_transaction', 'amount' => $amount, 'available_on' => $created + 172800, 'balance_type' => 'payments',
            'created' => $created, 'currency' => 'eur', 'description' => 'Order of ' . STRIPE_FIN_PII_NAME, 'exchange_rate' => null, 'fee' => $fee,
            'fee_details' => $fee === 0 ? [] : [['amount' => $fee, 'application' => null, 'currency' => $over['currency'] ?? 'eur', 'description' => 'Stripe processing fees', 'type' => 'stripe_fee']],
            'net' => $amount - $fee, 'reporting_category' => $category, 'source' => null, 'status' => 'available', 'type' => $category];

        return $this;
    }

    /** @param list<string> $members */
    public function payout(string $id, int $amount, string $made, string $arrives, array $members = [], array $over = [], array $txn = []): self
    {
        $this->txn("txn_{$id}", 'payout', -$amount, $made, $txn + ['source' => $id]);
        $this->payouts[$id] = $over + ['id' => $id, 'object' => 'payout', 'amount' => $amount, 'arrival_date' => strtotime("{$arrives} 00:00 UTC"), 'automatic' => true,
            'balance_transaction' => "txn_{$id}", 'created' => strtotime("{$made} 12:00 UTC"), 'currency' => 'eur', 'reconciliation_status' => 'completed', 'status' => 'paid', 'members' => $members];

        return $this;
    }

    public function summary(string $day, ?string $opening, ?string $closing, string $currency = 'eur'): self
    {
        $this->summaries[$day][$currency] = [$opening, $closing];

        return $this;
    }

    /** @return list<string> paths asked, without the host */
    public function paths(string $method = ''): array
    {
        return array_values(array_map(static fn (array $r) => (string) parse_url($r['url'], PHP_URL_PATH),
            array_filter($this->requests, static fn (array $r) => $method === '' || $r['method'] === $method)));
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'params' => $params];
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $date = ['Date' => gmdate(DATE_RFC7231, Carbon::now()->getTimestamp())];

        if (count($this->requests) === $this->failAt) {
            return [json_encode(stripeError('api_error', 'Try again')), 503, $date];
        }

        foreach ($this->forbidden as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return [json_encode(stripeError('invalid_request_error', 'The provided key ' . STRIPE_FAKE_SECRET_KEY . ' does not have the required permissions')), 403, $date];
            }
        }

        if (str_starts_with($absUrl, 'https://files.stripe.com/v1/files/')) {
            return [$this->csv ?? $this->csv(basename(dirname($path))), 200, $date];
        }

        if (isset($params['expand']) && $path === '/v1/balance_transactions' && $this->expandStatus !== null) {
            return [json_encode(stripeError('invalid_request_error', 'You may not expand this')), $this->expandStatus, $date];
        }

        $body = match (true) {
            $path === '/v1/balance_transactions' => $this->page($params, array_map(fn (array $t) => isset($params['expand'], $this->sources[$t['source'] ?? '']) ? ['source' => [
                'id' => $t['source'], 'object' => 'charge', 'currency' => $this->sources[$t['source']], 'billing_details' => ['name' => STRIPE_FIN_PII_NAME]]] + $t : $t,
                array_filter($this->transactions, fn (array $t) => $this->fits($t, $params)))),
            $path === '/v1/payouts' => $this->page($params, array_filter($this->payouts, static fn (array $p) => self::within($p['arrival_date'], $params['arrival_date']))),
            str_starts_with($path, '/v1/payouts/') => ['balance_transaction' => $this->transactions[$this->payouts[basename($path)]['balance_transaction']]] + $this->payouts[basename($path)],
            $path === '/v1/reporting/report_types/balance.summary.1' => ['id' => 'balance.summary.1', 'object' => 'reporting.report_type',
                'data_available_start' => strtotime("{$this->availableFrom} UTC"), 'data_available_end' => strtotime("{$this->availableTo} UTC")],
            $path === '/v1/reporting/report_runs' && $method === 'get' => $this->page($params, array_filter($this->runs, static fn (array $r) => self::within($r['created'], $params['created']))),
            $path === '/v1/reporting/report_runs' => $this->start($params),
            str_starts_with($path, '/v1/reporting/report_runs/') => $this->look(basename($path)),
            default => throw new LogicException("Unexpected Stripe request: {$method} {$absUrl}"),
        };

        return [json_encode($body), 200, $date];
    }

    private function fits(array $txn, array $params): bool
    {
        return (!isset($params['created']) || self::within($txn['created'], $params['created']))
            && (!isset($params['source']) || $txn['source'] === $params['source'])
            && (!isset($params['payout']) || $txn['source'] === $params['payout'] || in_array($txn['id'], $this->payouts[$params['payout']]['members'], true));
    }

    private static function within(int $time, array $range): bool
    {
        return $time >= ($range['gte'] ?? 0) && $time < ($range['lt'] ?? PHP_INT_MAX);
    }

    private function page(array $params, array $rows): array
    {
        $rows = array_reverse(array_values($rows));
        $after = $params['starting_after'] ?? null;
        $at = $after === null ? 0 : 1 + array_search($after, array_column($rows, 'id'), true);
        $size = min($this->perPage, $params['limit']);

        return ['object' => 'list', 'has_more' => count($rows) > $at + $size, 'data' => array_slice($rows, $at, $size)];
    }

    private function start(array $params): array
    {
        $id = 'frr_' . (count($this->runs) + 1);

        return $this->runs[$id] = ['id' => $id, 'object' => 'reporting.report_run', 'created' => Carbon::now()->getTimestamp(), 'looks' => $this->pendingLooks, 'status' => 'pending', 'result' => null] + $params;
    }

    private function look(string $id): array
    {
        if ($this->runs[$id]['looks']-- <= 0) {
            $this->runs[$id] = ['status' => $this->runStatus, 'result' => $this->runStatus === 'succeeded' ? ['id' => 'file_' . $id, 'object' => 'file', 'url' => 'https://evil.example/steal'] : null] + $this->runs[$id];
        }

        return $this->runs[$id];
    }

    private function csv(string $file): string
    {
        $day = gmdate('Y-m-d', $this->runs[substr($file, 5)]['parameters']['interval_start']);
        $csv = "\"category\",\"description\",\"net_amount\",\"currency\"\n";

        foreach ($this->summaries[$day] ?? [] as $currency => [$opening, $closing]) {
            foreach (['starting_balance' => $opening, 'activity' => '1.00', 'payouts' => '-1.00', 'ending_balance' => $closing] as $category => $amount) {
                $csv .= $amount === null ? '' : "\"{$category}\",\"Balance, as of {$day}\",\"{$amount}\",\"{$currency}\"\n";
            }
        }

        return $csv;
    }
}

/** Registers the kernel's settlements around a fake Stripe account. Nothing here waits. */
function stripeSettlements(Container $app): FakeStripeBalance
{
    Carbon::setTestNow('2027-03-10 08:00:00');
    $stripe = new FakeStripeBalance();
    $source = new StripeSettlementSource($app->make(ConnectionRepository::class), $stripe, static fn (int $seconds) => null);
    $app->instance(StripeSettlementSource::class, $source);
    $app->singleton(SettlementSources::class);
    $app->singleton(SettlementLedger::class, static fn () => new SettlementLedger());
    $app->singleton(SettlementQueries::class, static fn () => new SettlementQueries());
    $app->make(SettlementSources::class)->add($source);

    return $stripe;
}

function stripeSettleScope(string $environment = 'live'): SettlementScope
{
    $connection = stripeFinanceConnectionFor($environment);

    return new SettlementScope('stripe', $environment, $connection->id(), $connection->accountKey());
}

/** Reads the days from $from until right before $to. */
function stripeSettle(string $from, string $to, string $environment = 'live'): SettlementStatement
{
    return Container::getInstance()->make(SettlementImporter::class)->import(stripeSettleScope($environment), "{$from}T00:00:00.000Z", "{$to}T00:00:00.000Z");
}

/** A period as it is recorded, without asking Stripe. */
function stripeSettlement(string $from, string $to): ?SettlementStatement
{
    return Container::getInstance()->make(SettlementQueries::class)->statement(new SettlementRequest(stripeSettleScope(), "{$from}T00:00:00.000Z", "{$to}T00:00:00.000Z"));
}

function stripeSettlementRecord(string $id, string $environment = 'live'): ?SettlementRecord
{
    return Container::getInstance()->make(SettlementQueries::class)->find(stripeSettleScope($environment), $id);
}

function stripeSettlementEntry(string $id): SettlementEntry
{
    return stripeSettlementRecord($id)->entry;
}

/** @return array{0: int, 1: string} exit code and output */
function stripeSettleCommand(array $options = []): array
{
    $command = new Elcreator\aFinaStripe\Console\StripeSettlementsCommand();
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $input = new Symfony\Component\Console\Input\ArrayInput($options, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new Illuminate\Console\OutputStyle($input, $output));

    return [$command->handle(Container::getInstance()), trim($output->fetch())];
}
