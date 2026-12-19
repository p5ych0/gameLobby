<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameIntegration\Storage\PgHistory;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\LedgerProjection;
use P5ych0\GamePlayer\History\BalanceHistory;
use P5ych0\GamePlayer\History\HistoryPager;
use P5ych0\GamePlayer\History\HistoryProjection;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use RuntimeException;

require dirname(__DIR__).'/vendor/autoload.php';

/** Synthetic read workload. Keep the before and after queries on exactly the same journal. */
final readonly class HistoryBenchmark
{
    private PlayerContext $owner;
    private HistoryQuery $query;

    public function __construct(private PgPlayerStore $store)
    {
        $this->owner = new PlayerContext(new PlayerId('owner'), 'benchmark');
        $this->query = new HistoryQuery(limit: 20);
    }

    public function run(int $size): array
    {
        $this->prepare($size);
        $before = $after = [];
        $history = new BalanceHistory($this->store);
        for ($iteration = 0; $iteration <= 3; ++$iteration) {
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $start = hrtime(true);
            [$count, $expected] = $this->scanPage();
            $scanned = hrtime(true);
            $scanPeak = memory_get_peak_usage() - $memory;
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $middle = hrtime(true);
            $actual = $history->page($this->owner, $this->owner->player, $this->query);
            $end = hrtime(true);
            $pagePeak = memory_get_peak_usage() - $memory;
            if ($count !== $size || $expected->toArray() !== $actual->toArray() || count($actual->items) !== 20 || $actual->next === null) {
                throw new RuntimeException('The scan and indexed pages or continuation cursors disagree.');
            }
            if ($iteration > 0) {
                $before[] = ($scanned - $start) / 1e6;
                $after[] = ($end - $middle) / 1e6;
            }
        }
        sort($before, SORT_NUMERIC);
        sort($after, SORT_NUMERIC);
        $plan = $this->plan();

        return ['journal_rows' => $size, 'page' => count($actual->items), 'before_rows' => $count, 'after_rows' => $plan['Actual Rows'],
            'scan_peak_bytes' => $scanPeak, 'page_peak_bytes' => $pagePeak,
            'page_hash' => hash('sha256', json_encode($actual->toArray(), JSON_THROW_ON_ERROR)),
            'before_median_ms' => $before[1], 'after_median_ms' => $after[1], 'plan' => $plan];
    }

    private function prepare(int $size): void
    {
        $pdo = $this->store->transaction()->connection();
        (new Isolation($pdo))->reset();
        $this->store->transaction()->run(function () use ($size): void {
            $this->seed($size);
        });
        $pdo->exec('ANALYZE player_records');
        $pdo->exec('ANALYZE player_history');
    }

    private function seed(int $size): void
    {
        $ledger = new LedgerProjection();
        $accounts = [];
        $asset = new AssetId('CHIP');
        $other = new PlayerId('other');
        for ($i = 1; $i <= $size; ++$i) {
            $player = $i % 10 === 0 ? $this->owner->player : $other;
            $entry = new JournalEntry(new OperationId('posting-'.$i), $asset, 'top-up', 2000000000 + intdiv($i, 500),
                [new LedgerLine(null, Bucket::Control, -2), new LedgerLine($player, Bucket::Available, 2)]);
            $next = $ledger->apply($accounts, $entry);
            $this->store->insert(RecordKind::Journal, $entry->id->value, ['sequence' => $i, 'entry' => $entry->toArray(),
                'fingerprint' => $entry->fingerprint(), 'changes' => $ledger->changes($accounts, $next, $entry)]);
            $accounts = $next;
        }
    }

    /** Original selection strategy, including JSON decoding of other players' entries. */
    private function scanPage(): array
    {
        $records = $this->store->scan(RecordKind::Journal);
        $owner = $this->owner->player->value;
        $projection = new HistoryProjection();
        $rows = [];
        foreach ($records as $journal) {
            if (isset($journal['changes'][$owner])) {
                $rows[] = $projection->rows(RecordKind::Journal, $journal)[$owner];
            }
        }

        return [count($records), (new HistoryPager())->page($rows, $this->query, RecordKind::Journal)];
    }

    private function plan(): array
    {
        $unit = $this->store->transaction();
        [$select, $bindings] = (new PgHistory($unit))->selection(RecordKind::Journal, $this->owner->player, $this->query);
        $raw = (new Sql($unit))->execute('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$select, $bindings)->fetchColumn();

        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR)[0]['Plan'];
    }
}

$benchmark = new HistoryBenchmark(new PgPlayerStore(new PgUnit((new Connection())->open())));
foreach ([1000, 100000] as $size) {
    echo json_encode($benchmark->run($size), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
}
