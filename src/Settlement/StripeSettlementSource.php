<?php

namespace Elcreator\aFinaStripe\Settlement;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementException;
use Elcreator\aFina\Settlement\SettlementPage;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementSource;
use Elcreator\aFinaStripe\StripeBilling;
use Elcreator\aFinaStripe\StripeProvider;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\PermissionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Tells aFina what moved the Stripe balance of a connection, in steps the cursor names; each call makes a few requests:
 *
 * 1. `movements`: the balance transactions created in the period, 100 at a time.
 * 2. `arrivals`: the automatic payouts that arrive in it. Stripe's balance report takes an automatic payout off the
 *    balance on its arrival date, a manual one when it is made; so its posting time here is the same.
 * 3. `payouts`: each payout with the movements it carried, which Stripe tells for automatic payouts only.
 * 4. `balances` and `report`: opening and closing balances from Stripe's balance summary report. They are never
 *    calculated here.
 *
 * It moves no money. The only POST asks Stripe to prepare the report.
 */
final class StripeSettlementSource implements SettlementSource
{
    /** What the key needs on top of what payments need, as Stripe names the permissions. */
    public const PERMISSIONS = ['balance_read', 'payout_read', 'report_runs_and_report_types_read'];

    private const REPORT = 'balance.summary.1';
    private const FILES = 'https://files.stripe.com/v1/files/';
    private const PER_PAGE = 100;

    /** Most runs take a few minutes: 40 looks, 15 seconds apart. */
    private const POLLS = 40;
    private const POLL_SECONDS = 15;

    /** A run of the same period this young is used again, such as one an interrupted reading asked for. */
    private const REUSE_SECONDS = 43200;

    /** @var list<string> why the last reading is partial, for the operator; ids only */
    private array $problems = [];

    private \Closure $sleep;

    /**
     * @param ClientInterface|null $http test seam; null uses the SDK's cURL client
     * @param \Closure(int): void|null $sleep waits the given seconds
     */
    public function __construct(private ConnectionRepository $connections, private ?ClientInterface $http = null, ?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function provider(): string
    {
        return StripeProvider::ID;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @throws SettlementException Stripe cannot be asked, or refused; the message names what to do and never the key */
    public function movements(SettlementRequest $request): SettlementPage
    {
        $cursor = $request->cursor + ['step' => 'movements', 'after' => null, 'payouts' => [], 'cut' => false];

        if ($request->cursor === []) {
            $this->problems = [];
        }

        $secret = $this->secret($request->scope);
        $client = StripeProvider::clientFor($secret, $this->http);

        return match ($cursor['step']) {
            'movements' => $this->created($client, $request, $cursor),
            'arrivals' => $this->arrivals($client, $request, $cursor),
            'payouts' => $this->payout($client, $request, $cursor),
            'balances' => $this->report($client, $request, $cursor),
            'report' => $this->balances($client, $secret, $request, $cursor),
            default => throw new SettlementException('The settlement cursor names no step.'),
        };
    }

    /**
     * Which time Stripe's balance report covers now; null for a test connection, since Stripe reports on live data only.
     *
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}|null
     */
    public function reported(SettlementScope $scope): ?array
    {
        $client = StripeProvider::clientFor($this->secret($scope), $this->http);

        return $scope->environment === 'live' ? $this->available($client) : null;
    }

    /** @param array<string, mixed> $cursor */
    private function created(StripeClient $client, SettlementRequest $request, array $cursor): SettlementPage
    {
        [$rows, $after, $asOf] = $this->list('balance_read', $cursor['after'], fn (array $page) => $client->balanceTransactions->all($page + ['created' => self::interval($request)]));
        $entries = [];

        foreach ($rows as $row) {
            if (StripeMovement::kind($row) === SettlementEntry::PAYOUT && StripeMovement::source($row) !== null) {
                // Whether it is an automatic one, and so when it was posted, only the payout says.
                $cursor['payouts'][] = StripeMovement::source($row);

                continue;
            }

            $entries[] = $this->read($row, $cursor, fn (): array => ['reverses' => $this->reversed($client, $row)]);
        }

        return $this->page($entries, $asOf, $after === null ? ['step' => 'arrivals', 'after' => null] + $cursor : ['after' => $after] + $cursor);
    }

    /** @param array<string, mixed> $cursor */
    private function arrivals(StripeClient $client, SettlementRequest $request, array $cursor): SettlementPage
    {
        [$rows, $after, $asOf] = $this->list('payout_read', $cursor['after'], fn (array $page) => $client->payouts->all($page + ['arrival_date' => self::interval($request)]));

        foreach ($rows as $row) {
            if (!is_string($row['id'] ?? null) || $row['id'] === '') {
                throw new SettlementException('Stripe answered with a list that cannot be read.');
            }

            if (($row['automatic'] ?? null) !== false) {
                $cursor['payouts'][] = $row['id'];
            }
        }

        $cursor['payouts'] = array_values(array_unique($cursor['payouts']));

        return $this->page([], $asOf, $after === null ? self::afterPayouts($cursor) : ['after' => $after] + $cursor);
    }

    /**
     * One page of the movements of the first payout that waits. The payout itself comes with the last one, so that it
     * never claims movements a stopped reading did not get.
     *
     * @param array<string, mixed> $cursor
     */
    private function payout(StripeClient $client, SettlementRequest $request, array $cursor): SettlementPage
    {
        $id = (string) $cursor['payouts'][0];
        $payout = $this->ask('payout_read', fn () => $client->payouts->retrieve($id, ['expand' => ['balance_transaction']]));
        $asOf = self::asOf($payout);
        $payout = $payout->toArray();
        $row = is_array($payout['balance_transaction'] ?? null) ? $payout['balance_transaction'] : [];
        $created = StripeMovement::time($row['created'] ?? null);
        $automatic = $payout['automatic'] ?? null;
        $postedAt = $automatic === true ? StripeMovement::time($payout['arrival_date'] ?? null) : $created;
        $done = self::afterPayouts(['payouts' => array_slice($cursor['payouts'], 1)] + $cursor);

        if (!is_bool($automatic) || $postedAt === null || StripeMovement::kind($row) !== SettlementEntry::PAYOUT) {
            $this->problems[] = "Stripe's payout {$id} could not be read.";

            return $this->page([], $asOf, ['cut' => true] + $done);
        }

        $posted = Timestamp::format($postedAt);

        if ($posted < $request->from || $posted >= $request->to) {
            // Still on its way, or of a period before: it is read with the period it leaves the balance in.
            return $this->page([], $asOf, $done);
        }

        $entries = [];
        $itemized = match ($payout['reconciliation_status'] ?? null) {
            'completed' => true,
            'not_applicable' => false,
            default => null,
        };

        if ($itemized === true) {
            [$rows, $after, $asOf] = $this->list('balance_read', $cursor['after'], static fn (array $page) => $client->balanceTransactions->all($page + ['payout' => $id]));

            foreach ($rows as $member) {
                // The payout is in its own list; a movement that took this very payout back was not carried by it.
                if (StripeMovement::source($member) !== $id && StripeMovement::kind($member) !== SettlementEntry::PAYOUT) {
                    $entries[] = $this->read($member, $cursor, static fn (): array => ['payout' => $id]);
                }
            }

            if ($after !== null) {
                return $this->page($entries, $asOf, ['after' => $after] + $cursor);
            }
        }

        $entries[] = $this->read($row, $cursor, static fn (): array => ['payout' => $id, 'postedAt' => $postedAt, 'date' => $created?->format('Y-m-d'), 'itemized' => $itemized,
            'references' => ['payout' => $id]]);

        return $this->page($entries, $asOf, ['cut' => $cursor['cut']] + $done);
    }

    /**
     * Finds or asks for the balance report of the period.
     *
     * @param array<string, mixed> $cursor
     */
    private function report(StripeClient $client, SettlementRequest $request, array $cursor): SettlementPage
    {
        if ($request->scope->environment !== 'live') {
            return $this->page([], Carbon::now(), $cursor, true);
        }

        $available = $this->available($client);
        $interval = self::interval($request);

        if ($available['to']->getTimestamp() < $interval['lt'] || $available['from']->getTimestamp() > $interval['gte']) {
            return $this->unfinished($cursor, "Stripe's balance report covers {$available['from']->format('Y-m-d H:i')} to {$available['to']->format('Y-m-d H:i')} UTC only.");
        }

        $parameters = ['interval_start' => $interval['gte'], 'interval_end' => $interval['lt']];
        $runs = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->all(['limit' => self::PER_PAGE, 'created' => ['gte' => Carbon::now()->getTimestamp() - self::REUSE_SECONDS]]));

        foreach ($runs->toArray()['data'] ?? [] as $run) {
            // Loosely, since the order of the parameters is Stripe's; a run with more of them, such as a currency, is another report.
            if (($run['report_type'] ?? null) === self::REPORT && array_filter($run['parameters'] ?? [], static fn ($v) => $v !== null) == $parameters
                && in_array($run['status'] ?? null, ['pending', 'succeeded'], true)) {
                return $this->page([], self::asOf($runs), ['step' => 'report', 'run' => (string) $run['id'], 'poll' => 0] + $cursor);
            }
        }

        $run = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->create(['report_type' => self::REPORT, 'parameters' => $parameters]));

        return $this->page([], self::asOf($run), ['step' => 'report', 'run' => (string) $run->id, 'poll' => 0] + $cursor);
    }

    /** @param array<string, mixed> $cursor */
    private function balances(StripeClient $client, string $secret, SettlementRequest $request, array $cursor): SettlementPage
    {
        $run = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->retrieve((string) $cursor['run']));
        $data = $run->toArray();

        if (($data['status'] ?? null) === 'pending') {
            if ($cursor['poll'] >= self::POLLS) {
                return $this->unfinished($cursor, "Stripe's balance report {$cursor['run']} is not ready yet. Read the period again later.");
            }

            ($this->sleep)(self::POLL_SECONDS);

            return $this->page([], self::asOf($run), ['poll' => $cursor['poll'] + 1] + $cursor);
        }

        $file = $data['result']['id'] ?? null;

        // The address is built here, so that the key goes to Stripe only.
        if (($data['status'] ?? null) !== 'succeeded' || !is_string($file) || preg_match('/^[A-Za-z0-9_]+$/D', $file) !== 1) {
            return $this->unfinished($cursor, "Stripe could not prepare its balance report {$cursor['run']}. Read the period again later.");
        }

        $balances = StripeBalanceSummary::parse($this->download(self::FILES . $file . '/contents', $secret));

        if ($balances === null) {
            return $this->unfinished($cursor, "Stripe's balance report {$cursor['run']} could not be read.");
        }

        return $this->page([], self::asOf($run), $cursor, true, $balances);
    }

    /** The movement this one takes back, when Stripe names exactly one for the same object. */
    private function reversed(StripeClient $client, array $row): ?string
    {
        $of = match (StripeMovement::kind($row)) {
            SettlementEntry::REFUND_REVERSAL => SettlementEntry::REFUND,
            SettlementEntry::DISPUTE_REVERSAL => SettlementEntry::DISPUTE,
            SettlementEntry::PAYOUT_REVERSAL => SettlementEntry::PAYOUT,
            default => null,
        };
        $source = StripeMovement::source($row);

        if ($of === null || $source === null) {
            return null;
        }

        [$rows, $after] = $this->list('balance_read', null, static fn (array $page) => $client->balanceTransactions->all($page + ['source' => $source]));
        $found = array_values(array_filter($rows, static fn (array $other) => StripeMovement::kind($other) === $of && is_string($other['id'] ?? null)));

        return $after === null && count($found) === 1 ? $found[0]['id'] : null;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param array<string, mixed> $cursor marked as cut when the row cannot be read
     * @param \Closure(): array<string, mixed> $with
     */
    private function read(array $row, array &$cursor, \Closure $with): ?SettlementEntry
    {
        $entry = StripeMovement::entry($row, $with());

        if ($entry === null) {
            $cursor['cut'] = true;
            $id = is_string($row['id'] ?? null) ? substr($row['id'], 0, 64) : 'without an id';
            $this->problems[] = "Stripe's balance transaction {$id} could not be read.";
        }

        return $entry;
    }

    /**
     * Rows that cannot be read do not stop the reading: the last page says that something is missing.
     *
     * @param list<SettlementEntry|null> $entries
     * @param array<string, mixed> $next
     * @param list<\Elcreator\aFina\Settlement\SettlementBalance> $balances
     */
    private function page(array $entries, \DateTimeInterface|string $asOf, array $next, bool $last = false, array $balances = []): SettlementPage
    {
        return new SettlementPage(array_values(array_filter($entries)), $asOf, $balances, $last ? null : $next, !$last || !$next['cut']);
    }

    /** @param array<string, mixed> $cursor */
    private function unfinished(array $cursor, string $problem): SettlementPage
    {
        $this->problems[] = $problem;

        return $this->page([], Carbon::now(), ['cut' => true] + $cursor, true);
    }

    /**
     * @param array<string, mixed> $cursor
     * @return array<string, mixed>
     */
    private static function afterPayouts(array $cursor): array
    {
        return ['step' => $cursor['payouts'] === [] ? 'balances' : 'payouts', 'after' => null] + $cursor;
    }

    /** @return array{gte: int, lt: int} */
    private static function interval(SettlementRequest $request): array
    {
        $from = Timestamp::parse($request->from);
        $to = Timestamp::parse($request->to);

        if (!str_ends_with($request->from, '.000Z') || !str_ends_with($request->to, '.000Z')) {
            throw new SettlementException('Stripe counts in whole seconds: begin and end the period with one.');
        }

        return ['gte' => $from->getTimestamp(), 'lt' => $to->getTimestamp()];
    }

    /** @return array{from: \DateTimeImmutable, to: \DateTimeImmutable} */
    private function available(StripeClient $client): array
    {
        $type = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportTypes->retrieve(self::REPORT))->toArray();
        $from = StripeMovement::time($type['data_available_start'] ?? null);
        $to = StripeMovement::time($type['data_available_end'] ?? null);

        return $from === null || $to === null ? throw new SettlementException('Stripe did not say which time its balance report covers.') : ['from' => $from, 'to' => $to];
    }

    /**
     * @param \Closure(array<string, mixed>): StripeObject $call
     * @return array{0: list<array<array-key, mixed>>, 1: string|null, 2: string} rows, the id to go on after, Stripe's time
     */
    private function list(string $permission, ?string $after, \Closure $call): array
    {
        $list = $this->ask($permission, static fn () => $call(['limit' => self::PER_PAGE] + ($after === null ? [] : ['starting_after' => $after])));
        $data = $list->toArray();
        $rows = $data['data'] ?? null;
        $more = $data['has_more'] ?? null;
        $last = is_array($rows) && $rows !== [] ? (end($rows)['id'] ?? null) : null;

        if (!is_array($rows) || !is_bool($more) || ($more && !is_string($last))) {
            throw new SettlementException('Stripe answered with a list that cannot be read.');
        }

        return [array_values($rows), $more ? $last : null, self::asOf($list)];
    }

    /** Stripe's clock when it answered. */
    private static function asOf(StripeObject $answer): string
    {
        $at = StripeBilling::observedAt($answer);

        return Timestamp::format($at === null ? Carbon::now() : new \DateTimeImmutable($at));
    }

    /**
     * @template T of StripeObject
     * @param \Closure(): T $call
     * @return T
     */
    private function ask(string $permission, \Closure $call): StripeObject
    {
        // Not chained: a previous exception's trace could carry the key, and Stripe's text may name it.
        try {
            return $call();
        } catch (PermissionException) {
            throw self::refused($permission);
        } catch (AuthenticationException) {
            throw new SettlementException('Stripe refused the secret key of this connection.');
        } catch (ApiErrorException $e) {
            throw new SettlementException('Stripe did not answer a settlement request (' . ($e->getHttpStatus() ?? 'no connection') . ').');
        } catch (SettlementException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new SettlementException('Stripe answered a settlement request with something that cannot be read.');
        }
    }

    private static function refused(string $permission): SettlementException
    {
        return new SettlementException("The Stripe key of this connection lacks the permission {$permission}. Settlements need " . implode(', ', self::PERMISSIONS)
            . ': add them to the restricted key in the Stripe Dashboard, or turn settlements off. Payments and refunds work without them.');
    }

    /** The report is a CSV file, which the SDK's JSON calls cannot read. */
    private function download(string $url, string $secret): string
    {
        try {
            [$body, $status] = ($this->http ?? \Stripe\HttpClient\CurlClient::instance())->request('get', $url, ['Authorization: Bearer ' . $secret], [], false, 'v1', 0);
        } catch (\Throwable) {
            throw new SettlementException('Stripe did not answer a settlement request (no connection).');
        }

        return match (true) {
            // The permissions reference names none for the contents of a file.
            $status === 403 => throw self::refused('file_read'),
            $status !== 200 || !is_string($body) => throw new SettlementException("Stripe did not answer a settlement request ({$status})."),
            default => $body,
        };
    }

    /** The key of exactly this account and mode. */
    private function secret(SettlementScope $scope): string
    {
        try {
            $connection = $this->connections->get($scope->connectionId);
        } catch (\Throwable) {
            throw new SettlementException('This settlement scope names no Stripe connection.');
        }

        if ($connection->provider() !== StripeProvider::ID || $connection->environment() !== $scope->environment || $connection->accountKey() !== $scope->account) {
            throw new SettlementException('The settlement scope is not the one of its Stripe connection.');
        }

        try {
            $secret = (string) ($this->connections->credentials($connection->id())['secret_key'] ?? '');
        } catch (\Throwable) {
            $secret = '';
        }

        if (preg_match('/^[sr]k_(test|live)_/', $secret, $m) !== 1 || $m[1] !== $scope->environment) {
            throw new SettlementException('This connection has no Stripe key of its own mode.');
        }

        return $secret;
    }
}
