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
    public array $first = [];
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
        if ($this->counts->queries === 1) {
            $this->counts->first = [$this->queryString, $params];
        }

        return $ok;
    }
}

final readonly class CatalogBenchmark
{
    private const int INTERVAL = 1000;
    private const int NOW = 2000000000;

    public function __construct(private PDO $pdo)
    {
    }

    public function run(int $size): array
    {
        (new Isolation($this->pdo))->reset();
        $app = new Application($this->pdo, new Clock(self::NOW));
        $example = new Scenario($app);
        $example->seed(0);
        $example->add('sample');
        $example->open();
        $app->unit->run(function () use ($size): void {
            $this->populate($size);
        });
        $this->pdo->exec('ANALYZE catalog_records');
        $this->pdo->exec('ANALYZE game_tables');
        $viewer = AccessContext::verified('1002', 'device-two', true);
        $owner = AccessContext::verified('1001', 'device-one', true);
        $results = [];
        foreach ([1, 20] as $limit) {
            $results['guest_'.$limit] = $this->measure($app, $viewer, $size, self::INTERVAL, $limit);
        }
        $results['owner_20'] = $this->measure($app, $owner, $size, 1, 20);

        return $results;
    }

    /** Expand the validated public records only. The private table document must never be read. */
    private function populate(int $size): void
    {
        $this->pdo->exec("CREATE TEMP TABLE ids ON COMMIT DROP AS
            SELECT n, 'r'||lpad(n::text, 6, '0') AS room, 'i'||lpad(n::text, 6, '0') AS item
            FROM generate_series(1, $size) AS n");
        $interval = self::INTERVAL;
        $this->pdo->exec("INSERT INTO catalog_records(kind, id, revision, document)
            SELECT 'room', room, revision, (jsonb_set(document::jsonb, '{policy,visibility}', '\"private\"') ||
                jsonb_build_object('id', room, 'invitations', jsonb_build_array(jsonb_build_object(
                'id','guest','recipient', CASE WHEN n % $interval = 0 THEN '1002' ELSE '1003' END,
                'expiresAt',2000001000,'revoked',false))))::text
            FROM catalog_records CROSS JOIN ids WHERE kind = 'room' AND id = 'mixed'");
        $this->pdo->exec("INSERT INTO catalog_records(kind, id, revision, room_id, engine_id, instance_id, document)
            SELECT 'item', item, revision, room, 'cards', 'table-'||item,
                (document::jsonb || jsonb_build_object('id', item, 'room', room, 'instance', 'table-'||item))::text
            FROM catalog_records CROSS JOIN ids WHERE kind = 'item' AND id = 'sample'");
        $this->pdo->exec("INSERT INTO game_tables(id, revision, status, listing, document)
            SELECT 'table-'||item, revision, status, listing || jsonb_build_object('id', 'table-'||item), 'unused'
            FROM game_tables CROSS JOIN ids WHERE id = 'table-sample'");
        $this->pdo->exec("DELETE FROM catalog_records WHERE id IN ('mixed', 'sample')");
        $this->pdo->exec("DELETE FROM game_tables WHERE id = 'table-sample'");
    }

    private function measure(Application $app, AccessContext $actor, int $size, int $stride, int $limit): array
    {
        $expected = [];
        for ($n = $stride; $n <= $size && count($expected) < $limit; $n += $stride) {
            $expected[] = sprintf('i%06d', $n);
        }
        $samples = [];
        $filter = new ItemFilter(engine: 'cards', profile: 'holdem');
        for ($pass = 0; $pass <= 3; ++$pass) {
            $counts = new ReadCounts();
            $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MeasuredStatement::class, [$counts]]);
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $start = hrtime(true);
            $page = $app->lobby->views->search($actor, $filter, limit: $limit);
            $ms = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage() - $base;
            $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            if (array_map(static fn (PlacementView $v): string => $v->id->value, $page) !== $expected) {
                throw new RuntimeException('Unexpected visible page.');
            }
            $hash = hash('sha256', json_encode($page, JSON_THROW_ON_ERROR));
            unset($page);
            if ($pass > 0) {
                $samples[] = ['ms' => $ms, 'peak_bytes' => $peak, 'queries' => $counts->queries, 'rows' => $counts->rows];
            }
        }
        $plan = $this->pdo->prepare('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$counts->first[0]);
        $plan->execute($counts->first[1]);

        return ['ids' => $expected, 'hash' => $hash, 'samples' => $samples,
            'first_query_plan' => json_decode($plan->fetchColumn(), true, 64, JSON_THROW_ON_ERROR)[0]];
    }
}

$benchmark = new CatalogBenchmark((new Connection())->open());
foreach ([1000, 100000] as $size) {
    echo json_encode(['size' => $size, 'pages' => $benchmark->run($size)], JSON_THROW_ON_ERROR).PHP_EOL;
}
