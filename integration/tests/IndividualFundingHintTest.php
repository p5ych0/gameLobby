<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class IndividualFundingHintTest extends IntegrationTestCase
{
    public static function retainedAmounts(): array
    {
        return [
            'invalid old amount requires leave and rejoin' => [500, 200, false, false],
            'valid chosen amount has a deficit' => [400, 200, true, false],
            'valid chosen amount has exact funds' => [400, 400, false, true],
        ];
    }

    #[DataProvider('retainedAmounts')]
    public function testHintOnlyDescribesAValidRetainedContribution(int $minimum, int $available, bool $hint, bool $ready): void
    {
        $s = $this->scenario;
        $s->seed(400);
        $s->add(fields: $this->fields(400));
        $s->open();
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2, 'buy_in' => 400]);
        $this->configure($minimum);
        if ($available < 400) {
            $request = $s->withdraw($s->second, 400 - $available, 'spend-released-funds');
            $this->app->players->worker->dispatch($request->id);
        }
        $actor = $this->app->players->access->current($s->second);
        $view = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor)->engine;
        self::assertSame($available * 2, $s->balance($s->second)->available->units);
        self::assertSame($ready, in_array('ready', $view->data['actions'], true));
        self::assertContains('leave', $view->data['actions']);
        self::assertSame($hint, isset($view->data['funding_requirement']));
        if ($hint) {
            self::assertSame('ready', $view->data['funding_requirement']['action']);
            self::assertSame(800, $view->data['funding_requirement']['required']);
            self::assertSame(400, $view->data['funding_requirement']['deficit']);
        }
    }

    public function testReadyHintRequiresAConnectedControllerBeforeTheDeadline(): void
    {
        $s = $this->scenario;
        $s->seed(400);
        $s->add(fields: $this->fields(400));
        $s->open();
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2, 'buy_in' => 400]);
        $this->configure(400);
        $s->withdraw($s->second, 200, 'reduce-available');
        $id = new ItemId('holdem-one');
        $actor = $this->app->players->access->current($s->second);
        $views = $this->app->lobby->views;
        $initial = $views->item($id, $actor)->engine;
        self::assertSame('ready', $initial->data['funding_requirement']['action']);

        $replacement = new PlayerContext($s->second->player, 'other-device');
        $other = $views->item($id, $this->app->players->access->current($replacement))->engine;
        self::assertSame(['reconnect'], $other->data['actions']);
        self::assertArrayNotHasKey('funding_requirement', $other->data);

        $later = new Application($this->app->unit->connection(), new Clock($this->app->clock->now() + 600));
        $expired = $later->lobby->views->item($id, $actor)->engine;
        self::assertContains('leave', $expired->data['actions']);
        self::assertArrayNotHasKey('funding_requirement', $expired->data);

        $s->act('holdem-one', $s->second, 'disconnect');
        $offline = $views->item($id, $actor)->engine;
        self::assertContains('reconnect', $offline->data['actions']);
        self::assertArrayNotHasKey('funding_requirement', $offline->data);
    }

    private function configure(int $minimum): void
    {
        $s = $this->scenario;
        $actor = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $item = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor);
        $fields = $this->fields($minimum);
        $fields['buyInChips']['max'] = 900;
        $spec = new ItemSpec('cards', 'holdem', $fields);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('change-individual-minimum'),
            'holdem-one', CommandKind::ConfigureItem, roomRevision: $room->revision,
            itemRevision: $item->revision, arguments: ['spec' => $spec->toArray()]));
    }

    private function fields(int $minimum): array
    {
        return ['buyInChips' => ['min' => $minimum, 'max' => 1000], 'stackPolicy' => 'individual_buy_in', 'hands' => 1];
    }
}
