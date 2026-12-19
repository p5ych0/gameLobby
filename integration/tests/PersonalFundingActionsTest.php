<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use PHPUnit\Framework\Attributes\DataProvider;

final class PersonalFundingActionsTest extends IntegrationTestCase
{
    public static function contributions(): array
    {
        return [
            'fixed deficit' => [500, ['buyInChips' => 600, 'hands' => 1], false],
            'fixed exact' => [600, ['buyInChips' => 600, 'hands' => 1], true],
            'individual deficit' => [500, ['buyInChips' => ['min' => 600, 'max' => 1000],
                'stackPolicy' => 'individual_buy_in', 'hands' => 1], false],
            'individual exact' => [600, ['buyInChips' => ['min' => 600, 'max' => 1000],
                'stackPolicy' => 'individual_buy_in', 'hands' => 1], true],
        ];
    }

    #[DataProvider('contributions')]
    public function testJoinActionsReflectPersonalFundsWithoutHidingPublicAvailability(int $chips, array $fields, bool $canJoin): void
    {
        $s = $this->scenario;
        $s->seed($chips);
        $s->add(fields: $fields);
        $s->open();
        $actor = $this->app->players->access->current($s->second);
        $id = new ItemId('holdem-one');
        $view = $this->app->lobby->views->item($id, $actor)->engine;
        self::assertCount(1, $this->app->lobby->views->search($actor, new ItemFilter(engine: 'cards', available: true)));
        self::assertSame($canJoin, in_array('join', $view->data['actions'], true));
        self::assertSame($canJoin, isset($this->app->lobby->commands->actions($id, $actor)->actions['join']));
        if (!$canJoin) {
            self::assertSame(200, $view->data['funding_requirement']['deficit']);
            self::assertSame('accounting_units', $view->data['funding_requirement']['unit']);
            self::assertSame(2, $view->data['funding_requirement']['units_per_chip']);
            $digest = new DatabaseDigest($this->app->unit->connection());
            $before = $digest->all();
            $this->reject(fn (): array => $s->act($id->value, $s->second, 'join', ['seat' => 2, 'buy_in' => 600]), DomainException::class);
            self::assertSame($before, $digest->all());
        }
    }

    public function testExistingHoldDoesNotRequireASecondAvailableContributionForReady(): void
    {
        $this->table(600);
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        self::assertSame(0, $s->balance($s->second)->available->units);
        $actor = $this->app->players->access->current($s->second);
        self::assertArrayHasKey('ready', $this->app->lobby->commands->actions(new ItemId('holdem-one'), $actor)->actions);
        $s->act('holdem-one', $s->second, 'ready');
        self::assertSame(1200, $s->balance($s->second)->reservedForPlay->units);
    }
    public function testReadyAfterRaisedFixedContributionReportsOnlyThePersonalDeficit(): void
    {
        $this->table(700);
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        $owner = $this->app->players->access->current($s->first);
        $id = new ItemId('holdem-one');
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $item = $this->app->lobby->views->item($id, $owner);
        $spec = new ItemSpec('cards', 'holdem', ['buyInChips' => 800, 'hands' => 1]);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('raise-fixed'),
            $id->value, CommandKind::ConfigureItem, roomRevision: $room->revision, itemRevision: $item->revision,
            arguments: ['spec' => $spec->toArray()]));
        $guest = $this->app->players->access->current($s->second);
        $view = $this->app->lobby->views->item($id, $guest)->engine;
        self::assertNotContains('ready', $view->data['actions']);
        self::assertSame('ready', $view->data['funding_requirement']['action']);
        self::assertSame(200, $view->data['funding_requirement']['deficit']);
        self::assertSame(1400, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
    }

    public function testCreditBetweenReadingAndJoiningRestoresEligibilityWithoutDoubleHold(): void
    {
        $this->table(500);
        $s = $this->scenario;
        $guest = $this->app->players->access->current($s->second);
        $id = new ItemId('holdem-one');
        self::assertArrayNotHasKey('join', $this->app->lobby->commands->actions($id, $guest)->actions);
        $players = $this->app->players;
        $credit = new TransferRequest(new OperationId('eligibility-credit'), $s->second->player,
            new Amount(new AssetId('CHIP'), 200), $players->provider->id());
        $players->funds->topUp($credit, $players->provider);
        $players->worker->dispatch($credit->id);
        $command = $s->envelope($id->value, $s->second, 'join', ['seat' => 2]);
        $original = $this->app->commands->execute($s->second, $command);
        self::assertSame($original, $this->app->commands->execute($s->second, $command));
        self::assertSame(0, $s->balance($s->second)->available->units);
        self::assertSame(1200, $s->balance($s->second)->reservedForPlay->units);
        self::assertArrayNotHasKey('funding_requirement', $original['engine']['data']);
    }

}
