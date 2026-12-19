<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\PlacementView;
use PDO;
use PDOStatement;
use RuntimeException;

require dirname(__DIR__).'/vendor/autoload.php';

final class ReadCounts
{
    public int $queries = 0;
    public int $rows = 0;
    public array $statements = [];
}

/** Count the actual result rows sent by PostgreSQL, including batched lookups. */
final class MeasuredStatement extends PDOStatement
{
    protected function __construct(private readonly ReadCounts $counts)
    {
    }

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        ++$this->counts->queries;
        $this->counts->rows += $this->rowCount();
        $this->counts->statements[$this->queryString] ??= $params;

        return $ok;
    }
}

final readonly class CatalogBenchmark
{
    private const int PASSES = 101;
    private const int NOW = 2000000000;
    private const int INTERVAL = 1000;

    public function __construct(private PDO $pdo)
    {
    }

    public function run(int $size): array
    {
        $public = AccessContext::spectator();
        $mixed = $this->seed($size, true);
        $results = [
            'mixed' => $this->measure($mixed, $public, new ItemFilter(), range(1, 20)),
            'seats' => $this->measure($mixed, $public, new ItemFilter(freeSeats: 1), range(1, 58, 3)),
            'cards' => $this->measure($mixed, $public, new ItemFilter(engine: 'cards'), range(1, 58, 3)),
            'slot' => $this->measure($mixed, $public, new ItemFilter(engine: 'slot'), range(2, 59, 3)),
            'roulette' => $this->measure($mixed, $public, new ItemFilter(engine: 'roulette'), range(3, 60, 3)),
        ];
        $private = $this->seed($size, false);
        $guest = AccessContext::verified('1002', 'device-two', true);
        $stale = AccessContext::verified('1004', 'device-four', true);
        $owner = AccessContext::verified('1001', 'device-one', true);
        $filter = new ItemFilter(engine: 'cards', profile: 'holdem');
        $sparse = range(self::INTERVAL, min($size, self::INTERVAL * 20), self::INTERVAL);
        $results['guest_1'] = $this->measure($private, $guest, $filter, [self::INTERVAL], 1);
        $results['guest_20'] = $this->measure($private, $guest, $filter, $sparse);
        $results['stale_20'] = $this->measure($private, $stale, $filter, $sparse);
        $results['owner_20'] = $this->measure($private, $owner, $filter, range(1, 20));

        return $results;
    }

    private function seed(int $size, bool $mixed): Application
    {
        (new Isolation($this->pdo))->reset();
        $app = new Application($this->pdo, new Clock(self::NOW));
        $example = new Scenario($app);
        $example->seed(0);
        $example->add('cards');
        if ($mixed) {
            $example->add('slot', 'slot', 'classic', []);
            $example->add('roulette', 'roulette', 'european', []);
        }
        $example->open();
        $app->unit->run(function () use ($size, $mixed): void {
            if ($mixed) {
                $this->publicRooms($size);
            } else {
                $this->privateRooms($size);
            }
            $this->placements();
        });
        $this->pdo->exec('ANALYZE');

        return $app;
    }

    private function publicRooms(int $size): void
    {
        $this->pdo->exec("CREATE TEMP TABLE ids ON COMMIT DROP AS SELECT
            'r'||lpad(((n + 2) / 3)::text, 6, '0') AS room, 'i'||lpad(n::text, 6, '0') AS item,
            (ARRAY['cards','slot','roulette'])[1 + (n - 1) % 3] AS engine FROM generate_series(1, $size) AS n");
        $this->pdo->exec("INSERT INTO catalog_records(kind, id, revision, document)
            SELECT 'room', room, revision, (document::jsonb || jsonb_build_object('id', room))::text
            FROM catalog_records CROSS JOIN ids WHERE kind = 'room' AND id = 'mixed' AND engine = 'cards'");
    }

    private function privateRooms(int $size): void
    {
        $interval = self::INTERVAL;
        $now = self::NOW;
        $this->pdo->exec("CREATE TEMP TABLE ids ON COMMIT DROP AS
            SELECT n, 'r'||lpad(n::text, 6, '0') AS room, 'i'||lpad(n::text, 6, '0') AS item, 'cards' AS engine
            FROM generate_series(1, $size) AS n");
        $this->pdo->exec("INSERT INTO catalog_records(kind, id, revision, document)
            SELECT 'room', room, revision, (jsonb_set(document::jsonb, '{policy,visibility}', '\"private\"') ||
                jsonb_build_object('id', room, 'invitations', jsonb_build_array(
                    jsonb_build_object('id','guest','recipient', CASE WHEN n % $interval = 0 THEN '1002' ELSE '1003' END,
                        'expiresAt',$now + 1000,'revoked',false),
                    jsonb_build_object('id','stale','recipient','1004',
                        'expiresAt', CASE WHEN n % 2 = 1 THEN $now ELSE $now + 1000 END,
                        'revoked', n % 2 = 0 AND n % $interval <> 0))))::text
            FROM catalog_records CROSS JOIN ids WHERE kind = 'room' AND id = 'mixed'");
    }

    /** Replicate public card listings only. Reading a private checkpoint here would fail. */
    private function placements(): void
    {
        $this->pdo->exec("INSERT INTO catalog_records(kind, id, revision, room_id, engine_id, instance_id, document)
            SELECT 'item', item, revision, room, engine, 'table-'||item,
                (document::jsonb || jsonb_build_object('id', item, 'room', room, 'instance', 'table-'||item))::text
            FROM catalog_records JOIN ids ON id = engine WHERE kind = 'item'");
        $this->pdo->exec("INSERT INTO game_tables(id, revision, status, listing, document)
            SELECT 'table-'||item, revision, status, listing || jsonb_build_object('id', 'table-'||item), 'unused'
            FROM game_tables CROSS JOIN ids WHERE id = 'table-cards' AND engine = 'cards'");
        $this->pdo->exec("INSERT INTO demo_engines(id, engine_id, revision, document)
            SELECT 'table-'||item, engine, revision, document FROM demo_engines JOIN ids ON engine_id = engine");
        $this->pdo->exec("DELETE FROM catalog_records WHERE id IN ('mixed','cards','slot','roulette')");
        $this->pdo->exec("DELETE FROM game_tables WHERE id = 'table-cards'");
        $this->pdo->exec("DELETE FROM demo_engines WHERE id IN ('table-slot','table-roulette')");
    }

    private function measure(Application $app, AccessContext $actor, ItemFilter $filter, array $positions, int $limit = 20): array
    {
        $expected = array_map(static fn (int $n): string => sprintf('i%06d', $n), $positions);
        $samples = [];
        $hash = null;
        for ($pass = 0; $pass <= self::PASSES; ++$pass) {
            $counts = new ReadCounts();
            $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MeasuredStatement::class, [$counts]]);
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $start = hrtime(true);
            $page = $app->lobby->views->search($actor, $filter, limit: $limit);
            $ms = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage() - $base;
            $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            $current = hash('sha256', json_encode($page, JSON_THROW_ON_ERROR));
            $hash ??= $current;
            if ($current !== $hash || array_map(static fn (PlacementView $v): string => $v->id->value, $page) !== $expected) {
                throw new RuntimeException('Unexpected visible page.');
            }
            unset($page);
            if ($pass > 0) {
                $samples[] = ['ms' => $ms, 'peak_bytes' => $peak, 'queries' => $counts->queries, 'rows' => $counts->rows];
            }
        }
        $times = array_column($samples, 'ms');
        sort($times);

        return ['ids' => $expected, 'hash' => $hash, 'samples' => $samples, 'median_ms' => $times[intdiv(self::PASSES, 2)],
            'p95_ms' => $times[(int) ceil(self::PASSES * 0.95) - 1], 'plans' => $this->plans($counts)];
    }

    private function plans(ReadCounts $counts): array
    {
        $plans = [];
        foreach ($counts->statements as $sql => $params) {
            $plan = $this->pdo->prepare('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql);
            $plan->execute($params);
            $plans[] = json_decode($plan->fetchColumn(), true, 64, JSON_THROW_ON_ERROR)[0];
        }

        return $plans;
    }
}

$benchmark = new CatalogBenchmark((new Connection())->open());
foreach ([1000, 100000] as $size) {
    echo json_encode(['size' => $size, 'pages' => $benchmark->run($size)], JSON_THROW_ON_ERROR).PHP_EOL;
}
