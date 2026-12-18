<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Access;

/** Identity-bound invitation: authentication is required, no bearer token grants access. */
final readonly class RoomInvitation
{
    public function __construct(public string $id, public string $recipientId, public int $expiresAt, public bool $revoked = false)
    {
    }

    public function allows(AccessContext $actor, int $now): bool
    {
        return !$this->revoked && $this->expiresAt > $now && $this->recipientId === $actor->playerId;
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'recipient' => $this->recipientId, 'expiresAt' => $this->expiresAt, 'revoked' => $this->revoked];
    }

    public static function fromArray(array $data): self
    {
        return new self($data['id'], $data['recipient'], $data['expiresAt'], $data['revoked']);
    }
}
