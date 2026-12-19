<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Access;

use DomainException;
use P5ych0\GameLobby\Support\ScalarData;

/** Construct only after the host has authenticated identity and loaded current claims. */
final readonly class AccessContext
{
    public array $claims;

    private function __construct(public ?string $playerId, public ?string $controllerId,
        public bool $profileActive, array $claims)
    {
        $this->claims = ScalarData::copy($claims);
    }

    public static function verified(string $playerId, string $controllerId, bool $profileActive, array $claims = []): self
    {
        if ($playerId === '' || $controllerId === '') {
            throw new DomainException('Authenticated identifiers cannot be empty.');
        }

        return new self($playerId, $controllerId, $profileActive, $claims);
    }

    public static function spectator(): self
    {
        return new self(null, null, false, []);
    }

    public function requirePlayer(): string
    {
        return $this->playerId ?? throw new DomainException('Authentication is required.');
    }

    public function manages(string $owner, string $roomId): bool
    {
        return $this->playerId === $owner || in_array($roomId, $this->managedRooms(), true);
    }

    /** Only explicit string IDs can authorize a room. */
    public function managedRooms(): array
    {
        $ids = $this->claims['managedRooms'] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }
}
