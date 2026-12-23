<?php

namespace Elcreator\aFinaStripe\Settlement;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Fx\ExchangeRate;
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
use Stripe\Exception\InvalidRequestException;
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
 * A page that lacks something says why, and aFina asks it again with the same cursor when the reading is resumed. So
 * every step has to be one that can be asked again days later.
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

    /** A run that gave no report is replaced by a new one this long after it was asked for, so by a later reading only. */
    private const REPLACE_SECONDS = 900;

    /** Code of the SettlementException that tells that the key lacks a permission. */
    public const REFUSED = 403;

    /** @var list<string> why the last reading is partial, for the operator; ids only */
    private array $problems = [];

    /** @var array{0: string, 1: string}|null reason and note of the page being read, once something of it is missing */
    private ?array $missing = null;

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

    /** Whether this aFina takes the reason of an incomplete page, resumes readings and keeps a rate alone (0.1.85). */
    public static function resumable(): bool
    {
        return defined(SettlementPage::class . '::REASONS');
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** Why the last page asked for is incomplete, one of SettlementPage::REASONS; also where aFina's tables cannot keep it yet. */
    public function reason(): ?string
    {
        return $this->missing[0] ?? null;
    }

    /** @throws SettlementException Stripe cannot be asked, or refused; the message names what to do and never the key */
    public function movements(SettlementRequest $request): SettlementPage
    {
        $cursor = $request->cursor + ['step' => 'movements', 'after' => null, 'payouts' => [], 'cut' => false];

        $this->missing = null;

        // A resumable reading ends with its first incomplete page, and a resumed one does not begin with [].
        if ($request->cursor === [] || self::resumable()) {
            $this->problems = [];
        }

        $secret = $this->secret($request->scope);
        $client = StripeProvider::clientFor($secret, $this->http);

        if ($cursor['cut'] && self::resumable()) {
            // Stored before pages said themselves that they are incomplete: which one lacks something is not known any more.
            return $this->page([], Carbon::now(), ['step' => 'movements', 'after' => null, 'payouts' => [], 'cut' => false, 'restarted' => true]);
        }

        try {
            return match ($cursor['step']) {
                'movements' => $this->created($client, $request, $cursor),
                'arrivals' => $this->arrivals($client, $request, $cursor),
                'payouts' => $this->payout($client, $request, $cursor),
                'balances' => $this->report($client, $request, $cursor),
                'report' => $this->balances($client, $secret, $request, $cursor),
                default => throw new SettlementException('The settlement cursor names no step.'),
            };
        } catch (PermissionMissing $e) {
            if (!self::resumable()) {
                throw self::refused($e);
            }

            $this->missing = null;

            return $this->unfinished($cursor, SettlementPage::PERMISSION_MISSING, $e->note(), self::refused($e)->getMessage());
        }
    }

    /**
     * Which time Stripe's balance report covers now; null for a test connection, since Stripe reports on live data only.
     *
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}|null
     * @throws SettlementException with the code REFUSED when the key lacks the permission
     */
    public function reported(SettlementScope $scope): ?array
    {
        $client = StripeProvider::clientFor($this->secret($scope), $this->http);

        try {
            return $scope->environment === 'live' ? $this->available($client) : null;
        } catch (PermissionMissing $e) {
            throw self::refused($e);
        }
    }

    /** @param array<string, mixed> $cursor */
    private function created(StripeClient $client, SettlementRequest $request, array $cursor): SettlementPage
    {
        $list = static fn (array $page) => $client->balanceTransactions->all($page + ['created' => self::interval($request)]);
        [$rows, $after, $asOf] = $this->list('balance_read', $cursor['after'], $list);
        $rates = $this->rates($rows, $cursor['after'], $list);
        $entries = [];

        foreach ($rows as $row) {
            if (StripeMovement::kind($row) === SettlementEntry::PAYOUT && StripeMovement::source($row) !== null) {
                // Whether it is an automatic one, and so when it was posted, only the payout says.
                $cursor['payouts'][] = StripeMovement::source($row);

                continue;
            }

            $entries[] = $this->read($row, $cursor, fn (): array => ['reverses' => $this->reversed($client, $row)] + self::rateOf($row, $rates));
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
            $this->unreadable("Stripe's payout {$id} could not be read.");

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
            $list = static fn (array $page) => $client->balanceTransactions->all($page + ['payout' => $id]);
            [$rows, $after, $asOf] = $this->list('balance_read', $cursor['after'], $list);
            $rates = $this->rates($rows, $cursor['after'], $list);

            foreach ($rows as $member) {
                // The payout is in its own list; a movement that took this very payout back was not carried by it.
                if (StripeMovement::source($member) !== $id && StripeMovement::kind($member) !== SettlementEntry::PAYOUT) {
                    $entries[] = $this->read($member, $cursor, static fn (): array => ['payout' => $id] + self::rateOf($member, $rates));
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
            // The note has no dates: each new note asks the operator again.
            [$reason, $note] = $available['from']->getTimestamp() > $interval['gte'] ? ['other', "Stripe's balance report begins after this period does."]
                : ['report_not_ready', "Stripe's balance report does not cover this period yet."];

            return $this->unfinished($cursor, $reason, $note, "Stripe's balance report covers {$available['from']->format('Y-m-d H:i')} to {$available['to']->format('Y-m-d H:i')} UTC only.");
        }

        $parameters = ['interval_start' => $interval['gte'], 'interval_end' => $interval['lt']];
        $runs = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->all(['limit' => self::PER_PAGE, 'created' => ['gte' => Carbon::now()->getTimestamp() - self::REUSE_SECONDS]]));

        foreach ($runs->toArray()['data'] ?? [] as $run) {
            // Loosely, since the order of the parameters is Stripe's; a run with more of them, such as a currency, is another report.
            if (($run['report_type'] ?? null) === self::REPORT && ($run['id'] ?? null) !== ($cursor['instead'] ?? null) && array_filter($run['parameters'] ?? [], static fn ($v) => $v !== null) == $parameters
                && in_array($run['status'] ?? null, ['pending', 'succeeded'], true)) {
                return $this->page([], self::asOf($runs), ['step' => 'report', 'run' => (string) $run['id'], 'poll' => 0, 'asked' => Carbon::now()->getTimestamp()] + $cursor);
            }
        }

        $run = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->create(['report_type' => self::REPORT, 'parameters' => $parameters]));

        return $this->page([], self::asOf($run), ['step' => 'report', 'run' => (string) $run->id, 'poll' => 0, 'asked' => Carbon::now()->getTimestamp()] + $cursor);
    }

    /** @param array<string, mixed> $cursor */
    private function balances(StripeClient $client, string $secret, SettlementRequest $request, array $cursor): SettlementPage
    {
        $run = $this->ask(self::PERMISSIONS[2], static fn () => $client->reporting->reportRuns->retrieve((string) $cursor['run']));
        $data = $run->toArray();
        $age = Carbon::now()->getTimestamp() - ($cursor['asked'] ?? 0);
        $another = ['step' => 'balances', 'instead' => $cursor['run']] + $cursor;

        if ($age >= self::REUSE_SECONDS) {
            return $this->page([], self::asOf($run), $another);
        }

        if (($data['status'] ?? null) === 'pending') {
            if ($cursor['poll'] >= self::POLLS) {
                return $this->unfinished($cursor, 'report_not_ready', "Stripe's balance report is not ready yet.", "Stripe's balance report {$cursor['run']} is not ready yet. Read the period again later.");
            }

            ($this->sleep)(self::POLL_SECONDS);

            return $this->page([], self::asOf($run), ['poll' => $cursor['poll'] + 1] + $cursor);
        }

        $file = $data['result']['id'] ?? null;

        // The address is built here, so that the key goes to Stripe only.
        if (($data['status'] ?? null) !== 'succeeded' || !is_string($file) || preg_match('/^[A-Za-z0-9_]+$/D', $file) !== 1) {
            return $age >= self::REPLACE_SECONDS ? $this->page([], self::asOf($run), $another)
                : $this->unfinished($cursor, 'report_not_ready', 'Stripe could not prepare its balance report.', "Stripe could not prepare its balance report {$cursor['run']}. Read the period again later.");
        }

        $balances = StripeBalanceSummary::parse($this->download(self::FILES . $file . '/contents', $secret));

        if ($balances === null) {
            return $age >= self::REPLACE_SECONDS ? $this->page([], self::asOf($run), $another)
                : $this->unfinished($cursor, 'other', "Stripe's balance report could not be read.", "Stripe's balance report {$cursor['run']} could not be read.");
        }

        return $this->page([], self::asOf($run), $cursor, true, $balances);
    }

    /**
     * The rates of a page. A transaction does not name the customer's currency, only the charge, refund or dispute behind
     * it does, so a page with a rate is asked once more with these. A key that may not read them leaves the rates unknown.
     *
     * @param list<array<array-key, mixed>> $rows
     * @param \Closure(array<string, mixed>): StripeObject $list
     * @return array<string, ExchangeRate> by the id of the transaction
     */
    private function rates(array $rows, ?string $after, \Closure $list): array
    {
        $rated = array_filter($rows, static fn (array $row) => ($row['exchange_rate'] ?? null) !== null && is_string($row['id'] ?? null));

        if ($rated === [] || !self::resumable()) {
            return [];
        }

        try {
            [$expanded] = $this->list('charge_read', $after, static function (array $page) use ($list): StripeObject {
                try {
                    return $list($page + ['expand' => ['data.source']]);
                } catch (InvalidRequestException) {
                    // The same request without the objects was answered.
                    throw new PermissionMissing('charge_read');
                }
            });
        } catch (PermissionMissing) {
            return [];
        }

        $currencies = $rates = [];

        foreach ($expanded as $row) {
            $source = $row['source'] ?? null;

            // Nothing else of the object is looked at: a charge names the customer.
            if (is_string($row['id'] ?? null) && is_array($source) && in_array($source['object'] ?? null, ['charge', 'refund', 'dispute'], true) && is_string($source['currency'] ?? null)) {
                $currencies[$row['id']] = $source['currency'];
            }
        }

        foreach ($rated as $row) {
            $rate = isset($currencies[$row['id']]) ? StripeMovement::rate($row, $currencies[$row['id']]) : null;
            $rates += $rate === null ? [] : [$row['id'] => $rate];
        }

        return $rates;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param array<string, ExchangeRate> $rates
     * @return array{rate?: ExchangeRate}
     */
    private static function rateOf(array $row, array $rates): array
    {
        $rate = is_string($row['id'] ?? null) ? $rates[$row['id']] ?? null : null;

        return $rate === null ? [] : ['rate' => $rate];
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
            $this->unreadable("Stripe's balance transaction {$id} could not be read.");
        }

        return $entry;
    }

    private function unreadable(string $problem): void
    {
        $this->problems[] = $problem;
        $this->missing ??= ['unreadable_movement', $problem];
    }

    /**
     * An aFina without reasons ends a reading at the first incomplete page and begins the next one at the start. There
     * rows that cannot be read do not stop the reading: the last page says that something is missing.
     *
     * @param list<SettlementEntry|null> $entries
     * @param array<string, mixed> $next
     * @param list<\Elcreator\aFina\Settlement\SettlementBalance> $balances
     */
    private function page(array $entries, \DateTimeInterface|string $asOf, array $next, bool $last = false, array $balances = []): SettlementPage
    {
        $entries = array_values(array_filter($entries));

        if ($this->missing !== null && self::resumable()) {
            return new SettlementPage($entries, $asOf, $balances, null, false, ...$this->missing);
        }

        return new SettlementPage($entries, $asOf, $balances, $last ? null : $next, !$last || !$next['cut']);
    }

    /**
     * @param array<string, mixed> $cursor
     * @param string $reason one of SettlementPage::REASONS
     * @param string $note for aFina's review: the same text for the same cause, so without ids of runs
     * @param string $problem for the command
     */
    private function unfinished(array $cursor, string $reason, string $note, string $problem): SettlementPage
    {
        $this->problems[] = $problem;
        $this->missing = [$reason, $note];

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
            throw new PermissionMissing($permission);
        } catch (AuthenticationException) {
            throw new SettlementException('Stripe refused the secret key of this connection.');
        } catch (ApiErrorException $e) {
            throw new SettlementException('Stripe did not answer a settlement request (' . ($e->getHttpStatus() ?? 'no connection') . ').');
        } catch (SettlementException|PermissionMissing $e) {
            throw $e;
        } catch (\Throwable) {
            throw new SettlementException('Stripe answered a settlement request with something that cannot be read.');
        }
    }

    private static function refused(PermissionMissing $e): SettlementException
    {
        return new SettlementException($e->getMessage() . ' Settlements need ' . implode(', ', self::PERMISSIONS)
            . ': add them to the restricted key in the Stripe Dashboard, or turn settlements off. Payments and refunds work without them.', self::REFUSED);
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
            $status === 403 => throw new PermissionMissing('file_read'),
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
