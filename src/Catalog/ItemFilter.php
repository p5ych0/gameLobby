<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use InvalidArgumentException;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Unit;

final readonly class ItemFilter
{
    public function __construct(public ?RoomId $room = null, public ?string $engine = null, public ?string $profile = null,
        public ?bool $available = null, public ?int $freeSeats = null, public ?int $entryAmount = null, public ?Unit $entryUnit = null)
    {
        foreach ([$engine, $profile] as $id) {
            if ($id !== null && (!mb_check_encoding($id, 'UTF-8') || str_contains($id, "\0"))) {
                throw new InvalidArgumentException('Catalogue filters require valid UTF-8 identifiers without null bytes.');
            }
        }
        if (($entryAmount === null) !== ($entryUnit === null) || ($freeSeats !== null && $freeSeats < 0)) {
            throw new InvalidArgumentException('An entry amount requires its unit; free seats cannot be negative.');
        }
    }

    public function accepts(PlacementView $view): bool
    {
        return ($this->room === null || $this->room->value === $view->roomId->value)
            && ($this->engine === null || $this->engine === $view->spec->engineId)
            && ($this->profile === null || $this->profile === $view->spec->profileId)
            && ($this->available === null || $this->available === $view->accepting)
            && ($this->freeSeats === null || ($view->engine->freeSeats !== null && $view->engine->freeSeats >= $this->freeSeats))
            && ($this->entryAmount === null || ($view->engine->entry?->unit === $this->entryUnit && $view->engine->entry->accepts($this->entryAmount)));
    }
}
