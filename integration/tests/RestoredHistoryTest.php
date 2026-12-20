<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\RestoredHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredSequenceAudit;
use P5ych0\GameIntegration\Tests\Support\AuditBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameScore;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredHistoryTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string MISMATCH = 'Player history differs from its source records.';
    private const string CHANGES = 'Journal changes differ from the original posting.';
    private const string BAD_DOCUMENT = 'Missing or malformed restored history document.';
    private const string BAD_GAME = 'Invalid restored game history record.';

    public static function journalMutations(): array
    {
        return [
            'owner' => ["player_id = '1002'"],
            'another existing posting' => ["id = 'a'"],
            'timestamp' => ['occurred_at = occurred_at + 1'],
            'filter type' => ["event_type = 'unrelated'"],
            'asset filter' => ["asset_id = 'CASH'"],
            'engine filter' => ["engine_id = 'other'"],
            'unexpected profile' => ["profile = 'holdem'"],
            'match filter' => ["match_id = 'other'"],
            'correction link' => ["document = jsonb_set(document::jsonb, '{correction_of}', '\"a\"')::text"],
            'amount type' => ["document = jsonb_set(document::jsonb, '{amount,units}', '\"2\"')::text"],
            'amount asset' => ["document = jsonb_set(document::jsonb, '{amount,asset_id}', '\"CASH\"')::text"],
            'extra private field' => ["document = jsonb_set(document::jsonb, '{internal}', 'true')::text"],
            'different field names' => ["document = replace(document, 'correction_of', 'extra')"],
            'malformed document' => ["document = '{'", self::BAD_DOCUMENT],
            'ambiguous JSON' => ["document = '{\"sequence\":2,' || substring(document from 2)", self::BAD_DOCUMENT],
            'excessive nesting' => ["document = '{\"deep\":' || repeat('[', 70) || repeat(']', 70) || '}'",
                'Invalid restored history document.'],
        ];
    }

    #[DataProvider('journalMutations')]
    public function testEveryStatementFieldAndIndexColumnIsChecked(string $set, string $error = self::MISMATCH): void
    {
        $this->postings(['a', 'b']);
        $db = $this->app->unit->connection();
        self::assertSame(2, $db->exec('UPDATE player_history SET document = document::jsonb::text'));
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $db->exec("UPDATE player_history SET $set WHERE id = 'b'"));
        $this->rejectRestore($audit->verify(...), $error);
    }

    private function postings(array $ids): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $book = new MoneyBook($this->app->players->store);
        foreach ($ids as $id) {
            $book->post(new JournalEntry(new OperationId((string) $id), new AssetId('CHIP'), 'deposit', 500,
                [new LedgerLine(null, Bucket::Control, -2), new LedgerLine($this->scenario->first->player, Bucket::Available, 2)]));
        }
    }

    public function testIndexedObjectCannotReplaceAListOfJournalLines(): void
    {
        $this->postings(['a']);
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->app->unit->connection()->exec("UPDATE player_records SET document =
            jsonb_set(document::jsonb, '{entry,lines}', jsonb_build_object(
                '0', document::jsonb #> '{entry,lines,0}', '1', document::jsonb #> '{entry,lines,1}'))::text WHERE kind = 'journal'");
        $this->rejectRestore($audit->verify(...), 'Malformed journal record.');
    }

    public function testJournalAndStatementUseTheSameReadOnlySnapshot(): void
    {
        $this->postings(['a']);
        $db = $this->app->unit->connection();
        $concurrent = (new Connection())->open();
        $barrier = static function () use ($concurrent): void {
            self::assertSame(1, $concurrent->exec("DELETE FROM player_history WHERE id = 'a'"));
        };
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditBarrierStatement::class, [$barrier]]);
        $audit = new RestoredHistoryAudit($this->app->unit);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        $this->rejectRestore($audit->verify(...), self::MISMATCH);
    }

    public function testInvalidLinesAndOverflowFailBeforeUsingRecordedChanges(): void
    {
        $this->postings(['a', 'b']);
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET document =
            jsonb_set(document::jsonb, '{entry,lines,0,delta}', '-9223372036854775807')::text
            WHERE kind = 'journal' AND id = 'b'"));
        $this->rejectRestore($audit->verify(...), 'Invalid restored journal entry.');
        self::assertSame(1, $db->exec("UPDATE player_records SET document =
            jsonb_set(document::jsonb, '{entry,lines,1,delta}', '9223372036854775807')::text
            WHERE kind = 'journal' AND id = 'b'"));
        $this->rejectRestore($audit->verify(...), 'Journal exceeds account capacity during reconciliation.');
    }

    public static function forgedChanges(): array
    {
        return [
            'opening balance ignored' => ['balance,available', '2'],
            'wrong deltas' => ['deltas,reserved_play', '2'],
            'wrong units' => ['amount,units', '3'],
            'wrong asset' => ['balance,asset_id', '"CASH"'],
        ];
    }

    #[DataProvider('forgedChanges')]
    public function testMatchingForgeriesInChangesAndStatementAreRejected(string $field, string $value): void
    {
        $this->postings(['a', 'b']);
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET document =
            jsonb_set(document::jsonb, '{changes,1001,$field}', '$value')::text WHERE kind = 'journal' AND id = 'b'"));
        self::assertSame(1, $db->exec("UPDATE player_history SET document =
            jsonb_set(document::jsonb, '{{$field}}', '$value')::text WHERE id = 'b'"));
        $this->rejectRestore($audit->verify(...), self::CHANGES);
    }

    public function testControlOnlyPostingHasNoStatementAndRejectsAnExtraOwner(): void
    {
        $book = new MoneyBook($this->app->players->store);
        $book->post(new JournalEntry(new OperationId('system'), new AssetId('CHIP'), 'internal', 500,
            [new LedgerLine(null, Bucket::Control, -2), new LedgerLine(null, Bucket::Control, 2)]));
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(0, $db->query('SELECT count(*) FROM player_history')->fetchColumn());
        self::assertSame(1, $db->exec("INSERT INTO player_history
            (kind, id, player_id, occurred_at, sequence_no, event_type, document)
            VALUES ('journal', 'system', '1001', 500, 1, 'internal', '{}')"));
        $this->rejectRestore($audit->verify(...), self::MISMATCH);
    }

    public function testHistoryOutsideTheTwoSupportedKindsIsRejected(): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("INSERT INTO player_history
            (kind, id, player_id, occurred_at, sequence_no, event_type, document)
            VALUES ('profile', '1001', '1001', 500, 1, 'started', '{}')"));
        $this->rejectRestore($audit->verify(...), self::MISMATCH);
    }

    public function testReplayCrossesBatchBoundaryAndDoesNotQueryPerOwnerOrEntry(): void
    {
        $this->postings(range(1, 257));
        $db = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $audit = new RestoredHistoryAudit($this->app->unit);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertLessThan(20, $counter->queries);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $db->exec("DELETE FROM player_history WHERE id = '257'"));
        $this->rejectRestore($audit->verify(...), self::MISMATCH);
    }

    public function testNestedVerificationDoesNotTakeOverTheWriteTransaction(): void
    {
        $unit = $this->app->unit;
        $audit = new RestoredHistoryAudit($unit);
        $unit->run(function () use ($unit, $audit): void {
            $this->reject($audit->verify(...), DomainException::class);
            self::assertTrue($unit->writing());
            self::assertTrue($unit->connection()->inTransaction());
        });
        $this->acceptRestore($audit->verify(...));
    }

    public function testFreeFormFiltersNumericOwnerAndDescendingTimesSurviveReplay(): void
    {
        $player = new PlayerId('0');
        $this->scenario->player(new PlayerContext($player, 'device'), 'Ada', 0);
        $book = new MoneyBook($this->app->players->store);
        $id = new OperationId('0');
        $book->post(new JournalEntry($id, new AssetId('CHIP'), "test\0type", 500,
            [new LedgerLine(null, Bucket::Control, -3), new LedgerLine($player, Bucket::Available, 2),
                new LedgerLine($player, Bucket::Available, 1)],
            ['engine_id' => "test\0engine", 'match_id' => str_repeat('x', 4096), "key\0" => ['other']]));
        $book->compensate($id, new OperationId('reversal'), 100);
        $book->post(new JournalEntry(new OperationId('probe'), new AssetId('CHIP'), 'probe', 100,
            [new LedgerLine(null, Bucket::Control, -2), new LedgerLine($player, Bucket::Available, 2)],
            ['engine_id' => false, 'match_id' => ['not-a-filter']]));
        $this->acceptRestore((new RestoredSequenceAudit($this->app->unit))->verify(...));
        $this->acceptRestore((new LedgerAudit($this->app->players->store))->verify(...));
        $this->acceptRestore((new RestoredHistoryAudit($this->app->unit))->verify(...));
    }

    public static function gameMutations(): array
    {
        return [
            'lost game' => ["DELETE FROM player_history WHERE kind = 'game'"],
            'stale visibility' => ["UPDATE player_history SET event_type = 'started' WHERE kind = 'game'"],
            'wrong game profile' => ["UPDATE player_history SET profile = 'other' WHERE kind = 'game'"],
            'wrong owner' => ["UPDATE player_history SET player_id = 'other' WHERE kind = 'game'"],
            'wrong result' => ["UPDATE player_history SET document =
                jsonb_set(document::jsonb, '{net_units}', '0')::text WHERE kind = 'game'"],
            'missing player payout' => ["DELETE FROM player_history WHERE event_type = 'settlement'"],
            'changed game source owner' => ["UPDATE player_records SET player_id = 'other' WHERE kind = 'game'",
                'Invalid restored game key or metadata.'],
            'impossible time' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{finish,finished_at}', '1')::text WHERE kind = 'game'",
                'Game result timeline or financial mode differs from its start.'],
            'invalid status' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{finish,status}', '\"started\"')::text WHERE kind = 'game'", self::BAD_GAME],
            'invalid posting list' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{finish,ledger_entries}', '[{}]')::text WHERE kind = 'game'", self::BAD_GAME],
            'omitted fields' => ["UPDATE player_records SET document =
                (document::jsonb #- '{start,lobby_id}')::text WHERE kind = 'game'", self::BAD_GAME],
        ];
    }

    #[DataProvider('gameMutations')]
    public function testEachOwnerOfASettledGameKeepsItsOwnProjection(string $sql, string $error = self::MISMATCH): void
    {
        $this->table();
        $match = $this->finish();
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->app->settlements->run($match);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($sql . " AND player_id = '1001'"));
        $this->rejectRestore($audit->verify(...), $error);
    }

    public static function scoreMutations(): array
    {
        return [
            'score precision' => ['player_history', 'scores,0,denominator', '2', self::MISMATCH],
            'posting list shape' => ['player_history', 'ledger_entries', '{}', self::BAD_DOCUMENT],
            'source list shape' => ['player_records', 'finish,ledger_entries', '{}', self::BAD_DOCUMENT],
        ];
    }

    #[DataProvider('scoreMutations')]
    public function testScoreOnlyMatchRetainsExactScores(string $table, string $field, string $value, string $error): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $games = $this->app->players->games;
        $start = new GameStart(new EngineReference('engine', 'one'), 'match', 'score',
            $this->scenario->first->player, new ParticipationId('entry'), 100);
        $games->start($start);
        $audit = new RestoredHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $games->finish($start, new GameFinish(100, 'draw', scores: [new GameScore('match', 'points', 1, 3)]));
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("UPDATE $table SET document =
            jsonb_set(document::jsonb, '{{$field}}', '$value')::text WHERE kind = 'game'"));
        $this->rejectRestore($audit->verify(...), $error);
    }
}
