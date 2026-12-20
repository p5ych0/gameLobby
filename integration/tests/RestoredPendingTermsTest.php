<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredPendingTermsTest extends IntegrationTestCase
{
    use RestoreChecks;

    private function changeBuyIn(): string
    {
        $this->table();
        $match = $this->finish();
        $actor = $this->app->players->access->current($this->scenario->first);
        $lobby = $this->app->lobby;
        $room = $lobby->views->room(new RoomId('mixed'), $actor);
        $id = new ItemId('holdem-one');
        $item = $lobby->views->item($id, $actor);
        $terms = new ItemSpec('cards', 'holdem', ['buyInChips' => 700, 'hands' => 1]);
        $lobby->items->configure($id, $room->revision, $item->revision, $terms, $actor);

        return $match;
    }

    public function testValidChangeTakesEffectOnlyAfterSettlingAtTheOldBuyIn(): void
    {
        $match = $this->changeBuyIn();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $store = $this->app->cards->runtime->store;
        $this->acceptRestore($audit->verify(...));
        self::assertSame(600, $store->find('table-holdem-one')->config()->funding->buyIn);
        self::assertTrue($this->app->settlements->run($match)['complete']);
        self::assertSame(700, $store->find('table-holdem-one')->config()->funding->buyIn);
        $this->acceptRestore($audit->verify(...));
    }

    public static function conflicts(): array
    {
        return [['{pending,spec,profile}', 'blackjack'], ['{pending,owner}', '1002']];
    }

    #[DataProvider('conflicts')]
    public function testPendingTermsCannotChangeTheIdentityOfTheGame(string $path, string $value): void
    {
        $this->changeBuyIn();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $statement = $this->app->unit->connection()->prepare("UPDATE catalog_records
            SET document = jsonb_set(document::jsonb, ?::text[], to_jsonb(?::text), false)::text WHERE kind = 'item'");
        $statement->execute([$path, $value]);
        self::assertSame(1, $statement->rowCount());
        $this->rejectRestore($audit->verify(...), 'Invalid restored card table placement.');
    }
}
