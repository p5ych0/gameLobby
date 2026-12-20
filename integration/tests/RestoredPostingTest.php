<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredPostingTest extends IntegrationTestCase
{
    public static function damage(): array
    {
        return [
            'zero' => ['sequence', 0],
            'negative' => ['sequence', -1],
            'fraction' => ['sequence', 1.5],
            'numeric text' => ['sequence', '9'],
            'missing' => ['sequence', 'absent'],
            'null' => ['sequence', null],
            'boolean' => ['sequence', true],
            'duplicate sequence' => ['sequence', 'duplicate'],
            'wrong key' => ['key', 'wrong'],
            'wrong fingerprint' => ['fingerprint', 'wrong'],
        ];
    }

    #[DataProvider('damage')]
    public function testRestoredLedgerIsCheckedWithoutRepair(string $field, mixed $value): void
    {
        $this->scenario->seed();
        $store = $this->app->players->store;
        $entries = $store->scan(RecordKind::Journal);
        self::assertCount(2, $entries);
        uasort($entries, static fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);
        $id = array_key_last($entries);
        $row = $entries[$id];
        $db = $this->app->unit->connection();
        if ($field === 'key') {
            $db->prepare("DELETE FROM player_history WHERE kind='journal' AND id=?")->execute([$id]);
            $db->prepare("UPDATE player_records SET id=? WHERE kind='journal' AND id=?")->execute([$value, $id]);
        } else {
            if ($value === 'absent') {
                unset($row[$field]);
            } else {
                $row[$field] = $value === 'duplicate' ? reset($entries)['sequence'] : $value;
            }
            $db->prepare("UPDATE player_records SET document=? WHERE kind='journal' AND id=?")
                ->execute([json_encode($row, JSON_THROW_ON_ERROR), $id]);
        }
        $before = $store->scan(RecordKind::Journal);
        self::assertNotSame($entries, $before);
        $this->reject(fn (): mixed => (new LedgerAudit($store))->verify(), DomainException::class);
        self::assertFalse($db->inTransaction());
        self::assertSame($before, $store->scan(RecordKind::Journal));
    }

    public function testSequenceGapsFromRollbacksAreLegitimate(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        $unused = $db->query("SELECT nextval('history_sequence')")->fetchColumn();
        $db->rollBack();
        $s->player($s->second, 'Bohdan', 100);
        $store = $this->app->players->store;
        (new LedgerAudit($store))->verify();
        $numbers = array_column($store->scan(RecordKind::Journal), 'sequence');
        self::assertLessThan($unused, min($numbers));
        self::assertGreaterThan($unused, max($numbers));
    }
}
