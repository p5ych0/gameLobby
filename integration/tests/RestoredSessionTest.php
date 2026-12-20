<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PDOStatement;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\CardGames\Table\Table;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\RestoredSessionAudit;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredSessionTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string SESSION = 'Current table session or checkpoint is inconsistent.';
    private const string METADATA = 'Restored table metadata differs from its document.';

    public static function damagedLinks(): array
    {
        return [
            'session row references different table' => ["UPDATE game_sessions SET table_id = 'table-spare'"],
            'session row references different match' => ["UPDATE game_sessions SET match_id = 'other'"],
            'wrong indexed match' => ["UPDATE game_tables SET match_id = 'other' WHERE session_id IS NOT NULL"],
            'table in context' => ["UPDATE game_tables SET document = jsonb_set(document::jsonb,
                '{match,context,table_id}', '\"table-spare\"')::text WHERE session_id IS NOT NULL"],
            'missing context' => ["UPDATE game_tables SET document = (document::jsonb #- '{match,context}')::text
                WHERE session_id IS NOT NULL"],
            'invalid JSON' => ["UPDATE game_sessions SET checkpoint = '{'"],
            'empty checkpoint' => ["UPDATE game_sessions SET checkpoint = '{}'"],
            'duplicate key' => ["UPDATE game_sessions SET checkpoint = '{\"revision\":0,' || substring(checkpoint FROM 2)"],
            'checkpoint revision of wrong type' => ["UPDATE game_sessions SET checkpoint =
                jsonb_set(checkpoint::jsonb, '{revision}', to_jsonb(revision::text))::text"],
            'missing state' => ["UPDATE game_sessions SET checkpoint = (checkpoint::jsonb - 'state')::text"],
            'unreadable random stream' => ["UPDATE game_sessions SET checkpoint =
                jsonb_set(checkpoint::jsonb, '{random}', 'null')::text"],
            'broken table' => ["UPDATE game_tables SET document = '{}' WHERE session_id IS NOT NULL"],
        ];
    }

    #[DataProvider('damagedLinks')]
    public function testSessionLinksAndPrivateStructure(string $mutation): void
    {
        $this->table();
        $this->scenario->add('spare');
        $this->scenario->start();
        $this->damage($mutation, self::SESSION);
    }

    public function testIndependentRevisionsSurviveRestartAndDrainingUntilClosed(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->query('SELECT count(*) FROM game_tables t
            JOIN game_sessions s ON s.id = t.session_id WHERE t.revision <> s.revision')->fetchColumn());
        $audit = new RestoredSessionAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $actor = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $this->app->lobby->rooms->close($room->id, $room->revision, $actor);
        $this->acceptRestore($audit->verify(...));
        $app = new Application((new Connection())->open(), $this->app->clock);
        $restart = new Scenario($app);
        $table = $app->cards->runtime->store->find('table-holdem-one');
        self::assertTrue($table->draining());
        $restart->act('holdem-one', $restart->first, 'act', ['action' => 'fold', 'arguments' => []]);
        $this->acceptRestore($audit->verify(...));
        $app->settlements->run($table->match()->context->matchId);
        self::assertSame('closed', $app->cards->runtime->store->find($table->id)->status()->value);
        self::assertSame(1, $db->query('SELECT count(*) FROM game_sessions')->fetchColumn());
        $this->damage('UPDATE game_tables SET session_id = (SELECT id FROM game_sessions)', self::SESSION);
    }

    public function testUnexpectedBankOnAnEmptyTableWouldBlockAnUnrelatedProfile(): void
    {
        $this->table(0);
        $player = $this->scenario->second->player;
        self::assertFalse($this->app->players->store->hasActiveParticipation($player));
        $this->damage("UPDATE game_tables SET bank_id = '1002'", self::METADATA);
        self::assertTrue($this->app->players->store->hasActiveParticipation($player));
        $this->reject(fn (): mixed => $this->app->players->profiles->changeStatus($player, ProfileStatus::Closed), DomainException::class);
    }

    public static function planLocations(): array
    {
        return [['settlement'], ['history']];
    }

    #[DataProvider('planLocations')]
    public function testInvalidScoreComponentsAreRejectedWithoutEmittingWarnings(string $location): void
    {
        $this->table();
        $match = $this->finish();
        if ($location === 'history') {
            $this->app->settlements->run($match);
        }
        $audit = new RestoredSessionAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $sql = new Sql($this->app->unit);
        $original = $sql->one('SELECT document FROM game_tables');
        $data = json_decode($original['document'], true, 64, JSON_THROW_ON_ERROR);
        $invalid = ['player_id' => '1001', 'scope' => 'game', 'components' => null];
        if ($location === 'history') {
            $data['history'][0]['scores'][] = $invalid;
        } else {
            $data['settlement']['scores'][] = $invalid;
        }
        $row = $sql->execute('UPDATE game_tables SET document = ?', [json_encode($data, JSON_THROW_ON_ERROR)]);
        self::assertSame(1, $row->rowCount());
        $this->rejectRestore($audit->verify(...), self::SESSION);
    }

    public function testStalePublicProjectionCannotAdvertiseAnEmptyTableAsFull(): void
    {
        $this->table();
        $this->damage("UPDATE game_tables SET listing = jsonb_set(listing, '{data,occupied}', '6')", self::METADATA);
        $store = $this->app->cards->runtime->store;
        $id = new InstanceId('table-holdem-one');
        self::assertSame(6, $store->listings([$id])[$id->value]->data['occupied']);
        self::assertCount(0, $store->find($id->value)->seats());
    }

    public function testPublicAndPrivateReadsBothRejectWrongRevision(): void
    {
        $this->table();
        $this->damage('UPDATE game_tables SET revision = revision + 1', self::METADATA);
        $store = $this->app->cards->runtime->store;
        $id = new InstanceId('table-holdem-one');
        $this->reject(fn (): Table => $store->find($id->value), DomainException::class);
        $this->reject(fn (): array => $store->listings([$id]), DomainException::class);
    }

    public function testTheSecondBatchUsesNoPerTableReads(): void
    {
        $this->table();
        $store = $this->app->cards->runtime->store;
        $template = $store->find('table-holdem-one');
        $this->app->unit->run(function () use ($template, $store): void {
            for ($index = 1; $index <= 32; ++$index) {
                $store->insert(new Table('template-' . $index, $template->ownerId, $template->config()));
            }
        });
        $this->scenario->start();
        self::assertCount(33, $store->ids());
        $db = $this->app->unit->connection();
        $audit = new RestoredSessionAudit($this->app->unit);
        $counter = new MixedListingCounter();
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(4, $counter->queries);
        $this->damage("UPDATE game_tables SET revision = revision + 1 WHERE id = 'template-32'", self::METADATA);
    }

    public static function bankStates(): array
    {
        return [['running'], ['settling'], ['waiting']];
    }

    #[DataProvider('bankStates')]
    public function testBlackjackBankMustKeepItsOriginalOwnerAcrossSettlement(string $phase): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $s->player($bank, 'House bank', 1000);
        $s->add('bj', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $s->act('bj', $s->first, 'join', ['seat' => 1]);
        $s->act('bj', $s->first, 'ready');
        $started = $s->act('bj', $s->first, 'start')['engine']['data'];
        if ($phase !== 'running') {
            $s->act('bj', $s->first, 'cancel');
        }
        if ($phase === 'waiting') {
            $this->app->settlements->run($started['match_id']);
        }
        self::assertSame($phase, $this->app->cards->runtime->store->find('table-bj')->status()->value);
        $this->damage("UPDATE game_tables SET bank_id = '1002'", self::METADATA);
    }

    private function damage(string $mutation, string $reason): void
    {
        $audit = new RestoredSessionAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($mutation));
        $this->rejectRestore($audit->verify(...), $reason);
    }
}
