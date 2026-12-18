<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use Closure;
use DomainException;
use P5ych0\CardGames\Table\MemoryTableStore;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableRules;
use P5ych0\GameLobby\Storage\MemoryStore as LobbyStore;
use P5ych0\GameLobby\Storage\RecordKind as LobbyRecord;
use P5ych0\GamePlayer\Storage\MemoryStore as PlayerStore;
use P5ych0\GamePlayer\Storage\RecordKind as PlayerRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;

use function Swoole\Coroutine\run;

final class MemoryCoroutineTest extends TestCase
{
    public function testForeignCoroutinesCannotReadWriteOrJoinAnyCoreMemoryTransaction(): void
    {
        $cards = new MemoryTableStore(new TableCodec(new TableRules(require dirname(__DIR__) . '/vendor/p5ych0/cardgames/config/tables.php')));
        $lobby = new LobbyStore();
        $players = new PlayerStore();
        $cases = [
            [$cards->transaction(), [$cards->ids(...), $cards->capture(...), static fn (): mixed => $cards->rollback([])]],
            [$lobby->transaction(), [static fn (): array => $lobby->scan(LobbyRecord::Room), $lobby->capture(...),
                static fn (): mixed => $lobby->insert(LobbyRecord::Room, 'foreign', [])]],
            [$players, [static fn (): array => $players->scan(PlayerRecord::Profile),
                static fn (): mixed => $players->insert(PlayerRecord::Profile, 'foreign', []), $players->nextSequence(...)]],
        ];
        foreach ($cases as [$unit, $operations]) {
            run(function () use ($unit, $operations): void {
                try {
                    $unit->run(function () use ($unit, $operations): void {
                        self::assertSame(42, $unit->run(static fn (): int => 42));
                        Coroutine::create(function () use ($unit, $operations): void {
                            foreach ([...$operations, static fn (): mixed => $unit->run(static fn (): int => 0)] as $operation) {
                                $this->rejectForeign($operation);
                            }
                        });
                        throw new RuntimeException('Rollback the owning coroutine.');
                    });
                } catch (RuntimeException) {
                    self::assertFalse($unit->active());
                }
                self::assertSame(43, $unit->run(static fn (): int => 43));
            });
        }
        self::assertSame([], $lobby->scan(LobbyRecord::Room));
        self::assertSame([], $players->scan(PlayerRecord::Profile));
        self::assertSame(1, $players->run($players->nextSequence(...)));
    }

    private function rejectForeign(Closure $operation): void
    {
        try {
            $operation();
            self::fail('A foreign coroutine accessed an owned memory transaction.');
        } catch (DomainException) {
            self::assertTrue(true);
        }
    }
}
