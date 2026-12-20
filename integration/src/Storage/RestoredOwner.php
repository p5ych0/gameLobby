<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use JsonException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GamePlayer\Profile\PlayerProfile;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use TypeError;
use ValueError;

/** The settlement worker synchronizes the catalogue as the owner, even when only guests play. */
final class RestoredOwner
{
    public static function verify(string $id, ?string $document, ?string $claims, bool $retired): void
    {
        $data = json_decode($document ?? '', true, 64);
        if (($data['id'] ?? null) !== $id || !isset($data['display_name'], $data['status'])) {
            throw new DomainException('Missing or inconsistent card table owner.');
        }
        try {
            HouseAccount::requirePersonal($id);
            $profile = PlayerProfile::fromArray($data);
        } catch (InvalidArgumentException|TypeError|ValueError $error) {
            throw new DomainException('Unreadable card table owner.', previous: $error);
        }
        if (!$retired && $profile->status === ProfileStatus::Closed) {
            throw new DomainException('Closed profile owns a live card table or room.');
        }
        // HostAccess ignores claims for inactive profiles. Settlement needs identity, not admission.
        if ($profile->status === ProfileStatus::Active && $claims !== null) {
            try {
                AccessContext::verified($id, 'settlement-worker', true, json_decode($claims, true, 64, JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException|JsonException|TypeError $error) {
                throw new DomainException('Unreadable card table owner claims.', previous: $error);
            }
        }
    }
}
