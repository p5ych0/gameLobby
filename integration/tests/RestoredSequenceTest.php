<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\RestoredSequenceAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferLog;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredSequenceTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string INVALID_NUMBER = 'Invalid or repeated history number or log key.';
    private const string EXHAUSTED = 'Restored history sequence is exhausted.';
    private const string INVALID_PARAMETERS = 'Invalid history sequence parameters.';
    private const string REUSED = 'Restored history sequence is behind issued numbers.';

    public static function parameters(): array
    {
        return [
            'cycle' => ['CYCLE', self::INVALID_PARAMETERS],
            'session cache reorders postings' => ['CACHE 2', self::INVALID_PARAMETERS],
            'descending' => ['INCREMENT BY -1', self::INVALID_PARAMETERS],
            'zero allowed' => ['MINVALUE 0', self::INVALID_PARAMETERS],
            'last value called' => ['MAXVALUE 3', self::EXHAUSTED],
            'non-unit step beyond range' => ['MAXVALUE 10 INCREMENT BY 8', self::EXHAUSTED],
            'int overflow' => ['INCREMENT BY 9223372036854775807', self::EXHAUSTED],
        ];
    }

    #[DataProvider('parameters')]
    public function testGeneratorConfiguration(string $parameters, string $reason): void
    {
        $db = $this->app->unit->connection();
        $verify = (new RestoredSequenceAudit($this->app->unit))->verify(...);
        $db->exec("SELECT setval('history_sequence', 3, true)");
        $this->acceptRestore($verify);
        try {
            $db->exec('ALTER SEQUENCE history_sequence '.$parameters);
            $this->rejectRestore($verify, $reason);
        } finally {
            $db->exec('ALTER SEQUENCE history_sequence INCREMENT BY 1 NO CYCLE CACHE 1 MINVALUE 1 NO MAXVALUE RESTART WITH 1');
        }
        $this->acceptRestore($verify);
    }

    public function testEmptyDatabaseRollbackFastForwardAndLastUncalledValue(): void
    {
        $db = $this->app->unit->connection();
        $verify = (new RestoredSequenceAudit($this->app->unit))->verify(...);
        $this->acceptRestore($verify);
        $db->beginTransaction();
        $db->exec("SELECT nextval('history_sequence')");
        $db->rollBack();
        $this->scenario->player($this->scenario->first, 'Ada', 5);
        $this->acceptRestore($verify);
        $db->exec("SELECT setval('history_sequence', 200, true)");
        $this->acceptRestore($verify);
        $db->exec("SELECT setval('history_sequence', 9223372036854775807, false)");
        $this->acceptRestore($verify);
        self::assertSame(PHP_INT_MAX, $db->query("SELECT nextval('history_sequence')")->fetchColumn());
        $this->rejectRestore($verify, self::EXHAUSTED);
    }

    public static function consumers(): array
    {
        return [['operation_log'], ['reconciliation'], ['game'], ['journal']];
    }

    #[DataProvider('consumers')]
    public function testEverySourceCanBeTheHighest(string $kind): void
    {
        $s = $this->scenario;
        $db = $this->app->unit->connection();
        $this->table();
        if ($kind === 'game') {
            $s->start();
        } elseif ($kind === 'journal') {
            $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        } else {
            $log = new TransferLog($this->app->players->store, $this->app->clock);
            $this->app->unit->run(fn (): mixed => $log->append(new OperationId('test'), 'example', [], $kind === 'reconciliation'));
        }
        $verify = (new RestoredSequenceAudit($this->app->unit))->verify(...);
        $this->acceptRestore($verify);
        $max = $db->query("SELECT last_value FROM history_sequence")->fetchColumn();
        $actual = $db->query("SELECT kind FROM player_records WHERE (document::json->>'sequence')::bigint = ".$max)->fetchColumn();
        self::assertSame($kind, $actual);
        $db->exec("SELECT setval('history_sequence', ".($max - 1).", true)");
        $this->rejectRestore($verify, self::REUSED);
        try {
            $db->exec('ALTER SEQUENCE history_sequence INCREMENT BY 2');
            $this->acceptRestore($verify);
        } finally {
            $db->exec('ALTER SEQUENCE history_sequence INCREMENT BY 1');
        }
    }

    public static function corruption(): array
    {
        return [
            'log key' => ["id = 'wrong'"],
            'wrong type' => ["document = '{\"sequence\":\"1\"}'"],
            'float' => ["document = '{\"sequence\":1.0}'"],
            'too large' => ["document = '{\"sequence\":9223372036854775808}', id = '9223372036854775808'"],
            'invalid JSON' => ["document = '{'"],
            'repeated key' => ["document = '{\"sequence\":2,\"sequence\":1}'"],
            'same sequence as another consumer' => ["document = '{\"sequence\":1}', id = '1'"],
        ];
    }

    #[DataProvider('corruption')]
    public function testCorruptLogCannotHideIssuedNumber(string $change): void
    {
        $log = new TransferLog($this->app->players->store, $this->app->clock);
        $this->app->unit->run(function () use ($log): void {
            $log->append(new OperationId('test'), 'first');
            $log->append(new OperationId('test'), 'second', [], true);
        });
        $verify = (new RestoredSequenceAudit($this->app->unit))->verify(...);
        $this->acceptRestore($verify);
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET $change WHERE kind='reconciliation'"));
        $this->rejectRestore($verify, self::INVALID_NUMBER);
    }

    public function testSnapshotLeavesOuterTransactionAlone(): void
    {
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        try {
            $this->reject(fn (): mixed => (new RestoredSequenceAudit($this->app->unit))->verify(), DomainException::class);
            self::assertTrue($db->inTransaction());
        } finally {
            $db->rollBack();
        }
    }
}
