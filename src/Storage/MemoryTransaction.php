<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use Closure;
use DomainException;
use Throwable;

/** Single-process adapter for standalone play and tests, not a distributed lock. */
final class MemoryTransaction implements Transaction
{
    private array $participants = [];
    private int $depth = 0;
    private ?string $owner = null;

    public function enlist(MemoryParticipant $participant): void
    {
        if ($this->active()) {
            throw new DomainException('Transaction participants cannot change during an operation.');
        }
        $this->participants[spl_object_id($participant)] = $participant;
    }

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function requireOwner(): void
    {
        if ($this->active() && (new ExecutionOwner())->current() !== $this->owner) {
            throw new DomainException('Another coroutine owns this in-memory transaction.');
        }
    }

    public function run(Closure $operation): mixed
    {
        $this->requireOwner();
        $checkpoints = array_map(static fn (MemoryParticipant $participant): array => $participant->capture(), $this->participants);
        $this->owner = (new ExecutionOwner())->current();
        ++$this->depth;
        try {
            return $operation();
        } catch (Throwable $error) {
            foreach (array_reverse($this->participants, true) as $id => $participant) {
                $participant->rollback($checkpoints[$id]);
            }
            throw $error;
        } finally {
            --$this->depth;
            if ($this->depth === 0) {
                $this->owner = null;
            }
        }
    }
}
