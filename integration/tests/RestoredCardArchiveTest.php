<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Storage\RestoredCardHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredCardArchiveTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string DIFFERENT = 'Card game scores differ from the archived plan.';

    public static function invalidPlans(): array
    {
        return [
            ['{scores,0,components}', 'null'],
            ['{scores,0,components,chips,denominator}', '0'],
            ['{match,table_id}', '"other-table"'],
            ['{entries,0,participation_id}', '"another-seat"'],
        ];
    }

    #[DataProvider('invalidPlans')]
    public function testDirectCardCheckRejectsDamagedPlansEvenWithoutTheEarlierSettlementStage(string $path, string $value): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $unit = $this->app->unit;
        $this->acceptRestore((new RestoredDatabaseAudit($unit))->verify(...));
        $update = $unit->connection()->prepare('UPDATE settlement_jobs SET plan = jsonb_set(plan::jsonb, ?, ?)::text WHERE complete');
        $update->execute([$path, $value]);
        self::assertSame(1, $update->rowCount());
        $this->rejectRestore((new RestoredDatabaseAudit($unit))->verify(...), 'Settlement job differs from the table plan.');
        $this->rejectRestore((new RestoredCardHistoryAudit($unit))->verify(...), self::DIFFERENT);
    }

    public function testArchiveAndItsPlayersCanStraddleTwoCursorBatchesWithoutPerPlayerLookups(): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        self::assertTrue(strcmp('!pre', $match) < 0 && strcmp($match, '~post') < 0);
        $engine = new EngineReference('cards', 'independent');
        for ($i = 0; $i < 255; ++$i) {
            $id = $i < 254 ? '!pre-' . $i : '~post';
            $this->app->players->games->start(new GameStart($engine, $id, 'practice', $this->scenario->first->player,
                new ParticipationId('seat-' . $i), 100));
        }
        $this->acceptRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...));
        $db = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $audit = new RestoredCardHistoryAudit($this->app->unit);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(4, $counter->queries);
    }
}
