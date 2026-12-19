<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use DomainException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\PlayerProfile;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Support\ScalarData;

final readonly class HostAccess
{
    private Sql $sql;

    public function __construct(private PgPlayerStore $players)
    {
        $this->sql = new Sql($players->transaction());
    }

    public function current(PlayerContext $verified): AccessContext
    {
        return $this->currentWithProfile($verified)[0];
    }

    /** @return array{AccessContext, PlayerProfile} Authority and display information from one profile read. */
    public function currentWithProfile(PlayerContext $verified): array
    {
        HouseAccount::requirePersonal($verified->player->value);
        $profile = (new ProfileRepository($this->players))->get($verified->player);
        if ($profile->status !== ProfileStatus::Active) {
            return [AccessContext::verified($verified->player->value, $verified->controllerId, false), $profile];
        }
        $row = $this->sql->one('SELECT claims FROM host_claims WHERE player_id = ?', [$verified->player->value]);
        $claims = $row === null ? [] : json_decode($row['claims'], true, 64, JSON_THROW_ON_ERROR);

        return [AccessContext::verified($verified->player->value, $verified->controllerId, true, $claims), $profile];
    }

    /** Pin the authority used by this command through commit without taking profile locks ahead of account locks. */
    public function requireCurrent(AccessContext $actor): void
    {
        $this->players->transaction()->requireWrite();
        $id = $actor->requirePlayer();
        $profile = $this->sql->one("SELECT document::json->>'status' AS status FROM player_records
            WHERE kind = 'profile' AND id = ? FOR SHARE", [$id]);
        $row = $this->sql->one('SELECT claims FROM host_claims WHERE player_id = ? FOR SHARE', [$id]);
        $claims = $row === null ? [] : json_decode($row['claims'], true, 64, JSON_THROW_ON_ERROR);
        if (!$actor->profileActive || ($profile['status'] ?? null) !== ProfileStatus::Active->value || $actor->claims !== $claims) {
            throw new DomainException('Command authority changed during execution.');
        }
    }

    /** Trusted administrative host API; never expose these arguments as a player's command. */
    public function assign(PlayerId $player, array $claims): void
    {
        $this->players->transaction()->run(function () use ($player, $claims): void {
            $this->players->lock(RecordKind::Profile, [$player->value]);
            $profile = (new ProfileRepository($this->players))->get($player);
            if ($claims !== []) {
                $profile->requireActive();
            }
            $this->sql->execute('INSERT INTO host_claims (player_id, claims) VALUES (?, ?)
                ON CONFLICT (player_id) DO UPDATE SET claims = EXCLUDED.claims',
                [$player->value, json_encode(ScalarData::copy($claims), JSON_THROW_ON_ERROR)]);
        });
    }
}
