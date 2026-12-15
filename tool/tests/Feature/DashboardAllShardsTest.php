<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Services\AccessCacheService;
use App\Services\RetentionCacheService;
use App\Support\LogShardConnections;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ダッシュボードの売上・継続率が、全シャード（shard1〜shardN）を合算することのテスト
 *
 * プレイヤーのログは 1 つのシャードにだけ入る。1 つのシャードだけを読むと、
 * 2 シャード以上の構成で売上・新規ユーザー・継続率が過小になる。
 *
 * ログのテーブルは api 側のマイグレーションが持つが、CI の tool ジョブは api をインストールしないため、
 * このテストが必要な列だけで作り、終わったら消す（tool のテスト用シャード DB は tool 専用）。
 */
class DashboardAllShardsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (LogShardConnections::names() as $connection) {
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_in_app_purchase');
            DB::connection($connection)->statement(
                'CREATE TABLE log_action_in_app_purchase ('
                .'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
                .'status VARCHAR(32) NOT NULL, '
                .'currency_code VARCHAR(8) NOT NULL, '
                .'pay_amount DECIMAL(12,2) NOT NULL, '
                .'system_at DATETIME NOT NULL'
                .')'
            );
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_api_access');
            DB::connection($connection)->statement(
                'CREATE TABLE log_action_api_access ('
                .'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
                .'sys_player_id BIGINT UNSIGNED NOT NULL, '
                .'system_at DATETIME NOT NULL'
                .')'
            );
        }
    }

    protected function tearDown(): void
    {
        foreach (LogShardConnections::names() as $connection) {
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_in_app_purchase');
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_api_access');
        }

        parent::tearDown();
    }

    private function purchase(string $connection, string $currency, string $amount, Carbon $at, string $status = 'Purchased'): void
    {
        DB::connection($connection)->table('log_action_in_app_purchase')->insert([
            'status' => $status,
            'currency_code' => $currency,
            'pay_amount' => $amount,
            'system_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }

    private function access(string $connection, int $playerId, Carbon $at): void
    {
        DB::connection($connection)->table('log_action_api_access')->insert([
            'sys_player_id' => $playerId,
            'system_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * ダッシュボードの売上（revenueStats）を、画面と同じ経路（Inertia のレスポンス）で取る
     *
     * アクセス統計・継続率のサービスは、tool の DB を読むのでスタブにする（このテストは売上だけを見る）。
     *
     * @return array{labels: list<string>, datasets: list<array{currency: string, data: list<float|int>}>}
     */
    private function revenueStats(string $period): array
    {
        $this->mock(AccessCacheService::class, function ($mock): void {
            $mock->shouldReceive('getAccessStats')->andReturn(['labels' => [], 'data' => [], 'is_calculating' => false]);
        });
        $this->mock(RetentionCacheService::class, function ($mock): void {
            $mock->shouldReceive('getRetentionStatsWithStatus')->andReturn(['rows' => [], 'is_calculating' => false]);
        });

        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        // 売上の集計を確かめるテスト。ページの許可は対象外なので、常に可のスーパー管理者で入る（判定は PageAccessTest）
        $this->actingAs(AdmAccount::create([
            'name' => 'admin',
            'email' => config('auth.super_admin_email'),
            'password' => Hash::make('password'),
        ]));

        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) Inertia::getVersion(),
        ])->get(route('dashboard', ['revenuePeriod' => $period]));

        $response->assertOk();

        /** @var array{labels: list<string>, datasets: list<array{currency: string, data: list<float|int>}>} */
        return $response->json('props.revenueStats');
    }

    /**
     * @param  array{labels: list<string>, datasets: list<array{currency: string, data: list<float|int>}>}  $stats
     * @return array<string, float>
     */
    private function totalsByCurrency(array $stats): array
    {
        $totals = [];
        foreach ($stats['datasets'] as $dataset) {
            $totals[$dataset['currency']] = (float) array_sum($dataset['data']);
        }

        return $totals;
    }

    #[Test]
    public function 売上は全シャードの購入を同じ時間枠で合算する(): void
    {
        $at = Carbon::now()->subSeconds(5);
        $this->purchase('shard1', 'JPY', '100.00', $at);
        $this->purchase('shard2', 'JPY', '50.00', $at);
        // 購入完了でないものは数えない
        $this->purchase('shard2', 'JPY', '999.00', $at, 'Refunded');

        $stats = $this->revenueStats('1month');

        $this->assertSame(['JPY' => 150.0], $this->totalsByCurrency($stats));
        // 同じ日の枠に入るので、値のある枠は 1 つ
        $this->assertCount(1, array_filter($stats['datasets'][0]['data']));
    }

    #[Test]
    public function 売上の通貨は全シャードの和集合になる(): void
    {
        $at = Carbon::now()->subSeconds(5);
        $this->purchase('shard1', 'JPY', '100.00', $at);
        $this->purchase('shard2', 'USD', '7.00', $at);

        $totals = $this->totalsByCurrency($this->revenueStats('1month'));

        $this->assertSame(['JPY' => 100.0, 'USD' => 7.0], $totals);
    }

    #[Test]
    public function 通年の開始日は全シャードで最も古い購入になる(): void
    {
        $this->purchase('shard1', 'JPY', '10.00', Carbon::now()->subSeconds(5));
        // 古い購入は shard2 にだけある（shard1 だけを見ると、通年の範囲から漏れる）
        $this->purchase('shard2', 'JPY', '70.00', Carbon::now()->subDays(60));

        $totals = $this->totalsByCurrency($this->revenueStats('all'));

        $this->assertSame(['JPY' => 80.0], $totals);
    }

    #[Test]
    public function 継続率の新規ユーザーと訪問日は全シャードから求める(): void
    {
        $cohort = Carbon::today()->subDays(10);
        $nextDay = $cohort->copy()->addDay();

        // shard1: 新規 1 人（翌日も来た）
        $this->access('shard1', 101, $cohort->copy()->setTime(10, 0));
        $this->access('shard1', 101, $nextDay->copy()->setTime(9, 0));
        // shard2: 新規 2 人（1 人だけ翌日も来た）
        $this->access('shard2', 201, $cohort->copy()->setTime(11, 0));
        $this->access('shard2', 201, $nextDay->copy()->setTime(12, 0));
        $this->access('shard2', 202, $cohort->copy()->setTime(13, 0));
        // shard2: コホート日より前に初回アクセスがあるプレイヤーは新規に数えない
        $this->access('shard2', 203, $cohort->copy()->subDay()->setTime(8, 0));
        $this->access('shard2', 203, $cohort->copy()->setTime(14, 0));

        $result = app(RetentionCacheService::class)->aggregateFromLogs($cohort->format('Y-m-d'));

        $this->assertSame(3, $result['new_users']);
        // 翌日も来たのは 3 人中 2 人
        $this->assertSame(66.67, $result['retention']['d1']);
        // 2 日後（コホート日 +2）には誰も来ていない
        $this->assertSame(0.0, $result['retention']['d2']);
    }

    #[Test]
    public function 継続率は新規ユーザーがいなければ_0人で全日数が空になる(): void
    {
        $result = app(RetentionCacheService::class)->aggregateFromLogs(Carbon::today()->subDays(10)->format('Y-m-d'));

        $this->assertSame(0, $result['new_users']);
        $this->assertSame(array_fill_keys(array_map(fn (int $d): string => "d{$d}", RetentionCacheService::RETENTION_DAYS), null), $result['retention']);
    }
}
