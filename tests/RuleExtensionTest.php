<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class RuleExtensionTest extends LobbyTestCase
{
    public function testCustomMembershipRuleControlsNewParticipationNotAnExistingGame(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $outsider = AccessContext::verified('42', 'phone', true);
        $s->act('slot', 'spin', $outsider, ['stake' => 1]);
        $data = $room->policy->toArray();
        $data['required']['club'] = 'chess';
        $s->app->rooms->configure($room->id, $room->revision, $s->owner, RoomPolicy::fromArray($data));
        $s->act('slot', 'collect', $outsider);
        $this->reject(fn (): mixed => $s->act('slot', 'spin', $outsider, ['stake' => 1]), 'club_membership_required');
        self::assertCount(0, $s->app->commands->actions(new ItemId('slot'), $outsider)->actions);
        $member = AccessContext::verified('42', 'phone', true, ['clubs' => ['chess']]);
        self::assertTrue($s->act('slot', 'spin', $member, ['stake' => 1])->engine->busy);
    }

    public function testCurrentClaimsAreRecheckedAtStartAndActionsWithoutTrustingArguments(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->open();
        $guest = AccessContext::verified('42', 'phone', true);
        $s->act('table', 'join', $s->owner);
        $s->act('table', 'join', $guest);
        $blocked = AccessContext::verified('42', 'phone', false);
        $this->reject(fn (): mixed => $s->act('table', 'start', $blocked, ['profileActive' => true]), 'inactive_profile');
        self::assertFalse($s->app->views->item(new ItemId('table'), $s->owner)->engine->busy);
        self::assertSame(1, $s->act('table', 'leave', $blocked)->engine->data['participants']);
    }
}
