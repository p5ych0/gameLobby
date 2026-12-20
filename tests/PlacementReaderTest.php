<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use Closure;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\CatalogStore;
use P5ych0\GameLobby\Storage\PlacementReader;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use PHPUnit\Framework\TestCase;

final class PlacementReaderTest extends TestCase
{
    public function testBothPersonalReadsRespectTheStoreProjectionBoundary(): void
    {
        $s = new LobbyScenario();
        $id = $s->add('public')->id;
        $s->open();
        $repository = new CatalogRepository($s->store);
        $store = $this->createMockForIntersectionOfInterfaces([CatalogStore::class, PlacementReader::class]);
        $store->method('transaction')->willReturn($s->store->transaction());
        $store->expects(self::never())->method('read');
        $store->expects(self::exactly(2))->method('projectItem')->with($id, self::isInstanceOf(Closure::class))
            ->willReturnCallback(static function (ItemId $id, Closure $read) use ($repository): mixed {
                $item = $repository->item($id);

                return $read($item, $repository->room($item->roomId));
            });
        $app = new LobbyApplication($store, $s->registry, $s->rules, $s->clock);
        self::assertSame($s->app->views->item($id, $s->owner)->toArray(), $app->views->item($id, $s->owner)->toArray());
        self::assertArrayHasKey('join', $app->commands->actions($id, $s->owner)->actions);
    }
}
