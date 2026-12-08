<?php

namespace Tests\Feature\Persistence;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\TransactionConnections;
use App\Models\Shard\TrxItem;
use App\Persistence\ApiSession;
use App\Repositories\Shard\TrxItemRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * PITR ログ（log_change_trx）は、業務データと同じ接続（プレイヤー自身の shard）に入る
 *
 * 以前は LogsChanges が Repository の既定接続（shard1）を渡していたため、
 * shard2 以降のプレイヤーのログも shard1 に、shard_connection = 'shard1' で入っていた。
 * 設計: docs/design/write-transaction-shard-narrowing.md 5 節（P1）
 */
class PitrLogOwnShardTest extends TestCase
{
    use RefreshMultipleDatabases;

    /**
     * プレイヤーの trx を 1 行書く（UseCase のトランザクション内で flush される）
     */
    private function writeTrxAs(int $sysPlayerId, int $nodeNo): void
    {
        $this->useSessionPlayer($sysPlayerId, $nodeNo);

        $useCase = new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;
        };
        $repository = app(TrxItemRepository::class);
        $useCase->executeWithTransaction(function () use ($repository, $sysPlayerId): void {
            $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'pitr_own_shard_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = false;
            $repository->setModel($item);
        });
    }

    private function logCount(string $connection, int $sysPlayerId): int
    {
        return DB::connection($connection)->table('log_change_trx')
            ->where('sys_player_id', $sysPlayerId)
            ->where('table_name', 'trx_item')
            ->count();
    }

    #[Test]
    public function test_shard2_player_log_goes_to_shard2_not_shard1(): void
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        // 同じ ID の既存ログが残っていても影響されないよう、書く前の件数との差で見る
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);
        $this->writeTrxAs($sysPlayerId, 2);

        $this->assertSame(1, DB::connection('shard2')->table('trx_item')->where('sys_player_id', $sysPlayerId)->count());
        $this->assertSame($before2 + 1, $this->logCount('shard2', $sysPlayerId));
        $this->assertSame($before1, $this->logCount('shard1', $sysPlayerId));

        $log = DB::connection('shard2')->table('log_change_trx')
            ->where('sys_player_id', $sysPlayerId)
            ->where('table_name', 'trx_item')
            ->orderByDesc('id')
            ->first();
        $this->assertSame('shard2', $log->shard_connection);
        $this->assertSame('INSERT', $log->operation);
    }

    #[Test]
    public function test_shard1_player_log_stays_on_shard1(): void
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);
        $this->writeTrxAs($sysPlayerId, 1);

        $this->assertSame($before1 + 1, $this->logCount('shard1', $sysPlayerId));
        $this->assertSame($before2, $this->logCount('shard2', $sysPlayerId));

        $log = DB::connection('shard1')->table('log_change_trx')
            ->where('sys_player_id', $sysPlayerId)
            ->where('table_name', 'trx_item')
            ->orderByDesc('id')
            ->first();
        $this->assertSame('shard1', $log->shard_connection);
    }

    #[Test]
    public function test_without_player_in_session_log_is_written_to_shard1(): void
    {
        // 認証前・コンソール相当（プレイヤー不明）は従来どおり既定の shard1 に入る
        $sysPlayerId = $this->nonExistentSysPlayerId();
        ApiSession::clearForTest();
        $this->assertFalse(ApiSession::hasSysPlayerId());
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);

        $repository = app(TrxItemRepository::class);
        $this->flushInUseCase(function () use ($repository, $sysPlayerId): void {
            $repository->setModel($this->newItem($sysPlayerId));
        });

        $this->assertSame($before1 + 1, $this->logCount('shard1', $sysPlayerId));
        $this->assertSame($before2, $this->logCount('shard2', $sysPlayerId));
        $this->assertSame('shard1', $this->latestLog('shard1', $sysPlayerId)->shard_connection);
    }

    #[Test]
    public function test_update_log_of_shard2_player_goes_to_shard2(): void
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $this->useSessionPlayer($sysPlayerId, 2);
        $item = $this->createItemOn('shard2', $sysPlayerId);
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);

        $repository = app(TrxItemRepository::class);
        $this->flushInUseCase(function () use ($repository, $item): void {
            $item->free_amount = 5;
            $repository->setModel($item);
        });

        $this->assertSame($before2 + 1, $this->logCount('shard2', $sysPlayerId));
        $this->assertSame($before1, $this->logCount('shard1', $sysPlayerId));
        $log = $this->latestLog('shard2', $sysPlayerId);
        $this->assertSame('UPDATE', $log->operation);
        $this->assertSame('shard2', $log->shard_connection);
    }

    #[Test]
    public function test_delete_log_of_shard2_player_goes_to_shard2(): void
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $this->useSessionPlayer($sysPlayerId, 2);
        $item = $this->createItemOn('shard2', $sysPlayerId);
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);

        // hardDeleteModel 経由の queueDeleteLog
        $repository = app(TrxItemRepository::class);
        $this->flushInUseCase(function () use ($repository, $item): void {
            $repository->hardDeleteModel($item);
        });

        $this->assertSame($before2 + 1, $this->logCount('shard2', $sysPlayerId));
        $this->assertSame($before1, $this->logCount('shard1', $sysPlayerId));
        $log = $this->latestLog('shard2', $sysPlayerId);
        $this->assertSame('DELETE', $log->operation);
        $this->assertSame('shard2', $log->shard_connection);
    }

    #[Test]
    public function test_repository_with_explicit_shard2_connection_logs_to_shard2(): void
    {
        // DeleteExpiredCommand のように、プレイヤー不明（コンソール）で setConnection() した Repository
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $item = $this->createItemOn('shard2', $sysPlayerId);
        ApiSession::clearForTest();
        $before1 = $this->logCount('shard1', $sysPlayerId);
        $before2 = $this->logCount('shard2', $sysPlayerId);

        $repository = app(TrxItemRepository::class);
        $repository->setConnection('shard2');
        $this->flushInUseCase(function () use ($repository, $item): void {
            $item->free_amount = 7;
            $repository->setModel($item);
        });

        $this->assertSame($before2 + 1, $this->logCount('shard2', $sysPlayerId));
        $this->assertSame($before1, $this->logCount('shard1', $sysPlayerId));
        $this->assertSame('shard2', $this->latestLog('shard2', $sysPlayerId)->shard_connection);
    }

    private function newItem(int $sysPlayerId): TrxItem
    {
        $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'pitr_own_shard_item', 'free_amount' => 1, 'paid_amount' => 0]);
        $item->exists = false;

        return $item;
    }

    /**
     * 指定の接続へ trx を直接 1 行入れる（PITR ログを通さない。更新・削除の前提の行）
     */
    private function createItemOn(string $connection, int $sysPlayerId): TrxItem
    {
        $item = $this->newItem($sysPlayerId);
        $item->setConnection($connection);
        $item->save();

        return TrxItem::on($connection)->where('sys_player_id', $sysPlayerId)->firstOrFail();
    }

    private function latestLog(string $connection, int $sysPlayerId): object
    {
        return DB::connection($connection)->table('log_change_trx')
            ->where('sys_player_id', $sysPlayerId)
            ->where('table_name', 'trx_item')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function flushInUseCase(callable $callback): void
    {
        // プレイヤー不明（コンソール相当）で shard へ書くので、transaction_scope=narrow でも BEGIN の対象になるよう宣言する
        // （all では宣言が無くても全 shard を BEGIN する。ここで見たいのは PITR ログの書き込み先）
        $useCase = new #[DoesNotReturnUpdatedResources('テスト'), TransactionConnections('shard1', 'shard2')] class
        {
            use UseCaseTrait;
        };
        $useCase->executeWithTransaction($callback);
    }
}
