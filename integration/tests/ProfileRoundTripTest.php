<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProfileRoundTripTest extends IntegrationTestCase
{
    public static function profiles(): iterable
    {
        yield ['durak', 2, 'shuffle', ['type' => 'uniform']];
        yield ['durak-transfer', 2, 'shuffle', ['type' => 'uniform']];
        yield ['preferans-sochi', 3, 'shuffle', ['type' => 'uniform']];
        yield ['preferans-leningrad', 3, 'shuffle', ['type' => 'uniform']];
        yield ['ochko', 2, 'shuffle', ['type' => 'uniform']];
        yield ['blackjack', 1, 'sit-out', []];
        yield ['holdem', 2, 'call', []];
        yield ['trainer', 3, 'deal', []];
    }

    #[DataProvider('profiles')]
    public function testFirstActionSurvivesASeparateApplication(string $profile, int $count, string $action, array $arguments): void
    {
        $s = $this->scenario;
        $s->seed();
        $policy = $this->app->lobby->policies->parse(['id' => 'profiles', 'visibility' => 'public',
            'minItems' => 1, 'maxItems' => 1, 'engines' => ['cards' => ['minItems' => 1, 'maxItems' => 1,
                'profiles' => [$profile => ['players' => [$count]]]]]]);
        $owner = $this->app->players->access->current($s->first);
        $this->app->lobby->rooms->create(new RoomId('profiles'), new LobbyId('demo-lobby'), 'Profiles', $policy, $owner);
        $fields = $profile === 'blackjack' ? ['mode' => 'practice'] : [];
        $s->add('round-trip', 'cards', $profile, $fields, 'profiles');
        $s->open('profiles');
        $players = $this->seat($count);
        $start = $s->act('round-trip', $s->first, 'start')['engine']['data'];
        self::assertSame(0, $start['session_revision']);
        self::assertSame($profile === 'durak-transfer', array_key_exists('transfer-first', $start['config']['options']));
        $actor = $this->actingPlayer($players, $action);
        $result = $s->act('round-trip', $actor, 'act', ['action' => $action, 'arguments' => $arguments]);
        self::assertSame(1, $result['engine']['data']['session_revision']);
        $restored = new Application($this->app->unit->connection(), $this->app->clock);
        $view = $restored->lobby->views->item(new ItemId('round-trip'), $restored->players->access->current($actor));
        self::assertSame($result['engine'], $view->engine->toArray());
    }

    private function seat(int $count): array
    {
        $s = $this->scenario;
        $actors = array_slice([$s->first, $s->second], 0, $count);
        if ($count === 3) {
            $third = new PlayerContext(new PlayerId('1003'), 'device-three');
            $s->player($third, 'Third', 1500);
            $actors[] = $third;
        }
        foreach ($actors as $index => $actor) {
            $s->act('round-trip', $actor, 'join', ['seat' => $index + 1]);
        }
        foreach ($actors as $actor) {
            $s->act('round-trip', $actor, 'ready');
        }

        return $actors;
    }

    private function actingPlayer(array $players, string $action): PlayerContext
    {
        foreach ($players as $player) {
            $view = $this->app->lobby->views->item(new ItemId('round-trip'), $this->app->players->access->current($player));
            if (in_array($action, array_column($view->engine->data['game']['actions'], 'id'), true)) {
                return $player;
            }
        }
        self::fail('The expected first action was not offered to any participant.');
    }
}
