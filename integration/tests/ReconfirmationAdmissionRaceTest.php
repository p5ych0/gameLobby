<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class ReconfirmationAdmissionRaceTest extends RaceTestCase
{
    public function testJoinAndNonSeatedOwnerBlockSerializeWithoutExtraHolds(): void
    {
        $this->table();
        $s = $this->scenario;
        $join = $this->command($s->envelope('holdem-one', $s->second, 'join', ['seat' => 2]), $s->second);
        $results = (new RaceRunner())->run(['kind' => 'status', 'status' => 'blocked'], $join);
        $this->successes($results, $results[1]['ok'] ? 2 : 1);
        self::assertTrue($results[0]['ok']);
        self::assertSame(ProfileStatus::Blocked, $this->app->players->profiles->get($s->first->player)->status);
        self::assertSame($results[1]['ok'] ? 1200 : 0, $s->balance($s->second)->reservedForPlay->units);
        if ($results[1]['ok']) {
            $s->act('holdem-one', $s->second, 'leave');
        }
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'join', ['seat' => 2], 'after-block'), DomainException::class);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testReadyRacingMaintenanceAtTheInclusiveConfirmationDeadlineCannotRenew(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        $this->changeTerms();
        $ready = $this->command($s->envelope('holdem-one', $s->second, 'ready'), $s->second, 2000000600);
        $results = (new RaceRunner())->run($ready, ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => 2000000600]);
        $this->successes($results, 1);
        self::assertFalse($results[0]['ok']);
        self::assertTrue($results[1]['ok']);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame(3000, $s->balance($s->second)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function changeTerms(): void
    {
        $s = $this->scenario;
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $item = $this->app->lobby->views->item(new ItemId('holdem-one'), $owner);
        $spec = new ItemSpec('cards', 'holdem', ['buyInChips' => 800, 'hands' => 1]);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('new-terms'), 'holdem-one',
            CommandKind::ConfigureItem, roomRevision: $room->revision, itemRevision: $item->revision,
            arguments: ['spec' => $spec->toArray()]));
    }
}
