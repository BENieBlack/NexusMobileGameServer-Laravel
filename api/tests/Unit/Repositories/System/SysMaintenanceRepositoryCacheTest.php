<?php

namespace Tests\Unit\Repositories\System;

use App\Repositories\System\SysMaintenanceRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * メンテナンスが無い（null）のは通常の結果で、キャッシュには残らない。
 * ロック（スタンピード対策）の対象にせず、従来の remember のまま使うことを固定する。
 */
class SysMaintenanceRepositoryCacheTest extends TestCase
{
    #[Test]
    public function メンテナンスが無いときnullはキャッシュに残らず毎回dbを読みロックを使わない(): void
    {
        Cache::store('array')->flush();

        $repository = new class extends SysMaintenanceRepository
        {
            protected string $cacheDriver = 'array';
        };

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertNull($repository->selectCurrentMaintenance());
        $first = $queries;
        $this->assertGreaterThan(0, $first);

        $this->assertNull($repository->selectCurrentMaintenance());
        $this->assertSame($first * 2, $queries, 'null は保存されないので 2 回目も DB を読む');

        $this->assertTrue(Cache::store('array')->lock('lock:'.$this->cacheKeyOf($repository), 10)->get(), 'ロックを使っていないはず');
    }

    private function cacheKeyOf(SysMaintenanceRepository $repository): string
    {
        return (fn () => $this->buildCacheKey('current_maintenance'))->call($repository);
    }
}
