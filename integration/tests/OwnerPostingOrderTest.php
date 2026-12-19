<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RaceChild;
use P5ych0\GamePlayer\Funds\AssetDefinition;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\OperationId;

final class OwnerPostingOrderTest extends IntegrationTestCase
{
    public function testWithdrawalCannotPublishAheadOfAnUncommittedPostingInAnotherAsset(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $owner = $s->first;
        $bonus = new AssetId('BONUS');
        $assets = new Assets([new AssetDefinition($bonus, 1)]);
        $book = new MoneyBook($this->app->players->store, $assets);
        $entry = new JournalEntry(new OperationId('bonus'), $bonus, 'credit', $this->app->clock->now() + 1, [
            new LedgerLine(null, Bucket::Control, -50),
            new LedgerLine($owner->player, Bucket::Available, 50),
        ]);
        $child = new RaceChild(['kind' => 'withdraw', 'chips' => 10, 'id' => 'withdraw']);
        try {
            $backend = $child->read()['connection'];
            $this->app->unit->run(function () use ($book, $entry, $child, $backend): void {
                $book->post($entry);
                $child->release();
                $this->requireBlockedByCurrentWriter($backend);
            });
            self::assertTrue($child->read()['ok']);
        } finally {
            $child->close();
        }

        $history = $this->app->players->balances;
        $page = $history->page($owner, $owner->player, new HistoryQuery(limit: 2));
        self::assertSame(['CHIP', 'BONUS'], array_column($page->items, 'asset_id'));
        self::assertNotNull($page->next);
        $last = $history->page($owner, $owner->player, new HistoryQuery(after: $page->next));
        self::assertSame(['withdrawal-hold'], array_column($last->items, 'type'));
        self::assertSame($s->balance($owner)->toArray(), $last->items[0]['balance']);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function requireBlockedByCurrentWriter(int $backend): void
    {
        $query = $this->app->unit->connection()->prepare('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))');
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            $query->execute([$backend]);
            if ($query->fetchColumn() === true) {
                return;
            }
        } while (hrtime(true) < $deadline);

        self::fail('The second backend did not wait for publication of this owner’s first movement.');
    }
}
