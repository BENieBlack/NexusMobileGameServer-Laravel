<?php

namespace Tests\Feature\Recording;

use Database\Seeders\Recording\Scenarios\RecordingDiamondSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecordingDiamondSeeder（動画撮影のプレイヤーに有償ダイヤを入れる）のテスト。
 */
class RecordingDiamondTest extends RecordingTestCase
{
    private const PLAYER = 990001;

    private const OTHER_PLAYER_NO_ROW = 990002;

    private const SHARD = 'shard1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $now = now()->toDateTimeString();
        $db = DB::connection(self::SHARD);
        foreach (['Apple' => 150, 'Google' => 0] as $platform => $paid) {
            $db->table('trx_diamond')->insert([
                'sys_player_id' => self::PLAYER, 'platform' => $platform, 'paid_amount' => $paid,
                'is_delete' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $db->table('trx_item')->insert([
            'sys_player_id' => self::PLAYER, 'mst_item_id' => 'free_diamond', 'free_amount' => 777, 'paid_amount' => 0,
            'is_delete' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $db = DB::connection(self::SHARD);
        foreach (['trx_diamond', 'trx_diamond_balance', 'trx_item'] as $table) {
            $db->table($table)->whereIn('sys_player_id', [self::PLAYER, self::OTHER_PLAYER_NO_ROW])->delete();
        }
    }

    /** @return array<string, int> platform => paid_amount */
    private function paid(): array
    {
        return DB::connection(self::SHARD)->table('trx_diamond')->where('sys_player_id', self::PLAYER)
            ->pluck('paid_amount', 'platform')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<string, int> platform => balance の合計 */
    private function balance(): array
    {
        return DB::connection(self::SHARD)->table('trx_diamond_balance')->where('sys_player_id', self::PLAYER)
            ->selectRaw('platform, SUM(current_amount) as total')->groupBy('platform')
            ->pluck('total', 'platform')->map(fn ($v) => (int) $v)->all();
    }

    #[Test]
    public function 有償ダイヤが5000になり残高の合計もそろう(): void
    {
        $this->runSeeder(RecordingDiamondSeeder::class);

        $this->assertSame(['Apple' => 5000, 'Google' => 5000], $this->paid());
        $this->assertSame(['Apple' => 5000, 'Google' => 5000], $this->balance());
    }

    #[Test]
    public function 他の残高の行があるときは合計が5000になる(): void
    {
        $now = now()->toDateTimeString();
        DB::connection(self::SHARD)->table('trx_diamond_balance')->insert([
            'sys_player_id' => self::PLAYER, 'platform' => 'Apple', 'billing_platform' => 'AppStore',
            'current_amount' => 1200, 'purchase_amount' => 1200, 'unit_price' => 1,
            'is_delete' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->runSeeder(RecordingDiamondSeeder::class);

        $this->assertSame(5000, $this->paid()['Apple']);
        $this->assertSame(5000, $this->balance()['Apple']);
        $this->assertSame(1200, (int) DB::connection(self::SHARD)->table('trx_diamond_balance')
            ->where('sys_player_id', self::PLAYER)->where('billing_platform', 'AppStore')->value('current_amount'));
    }

    #[Test]
    public function 二回流しても同じ値で行は増えない(): void
    {
        $this->runSeeder(RecordingDiamondSeeder::class);
        $count = DB::connection(self::SHARD)->table('trx_diamond_balance')->where('sys_player_id', self::PLAYER)->count();
        $this->runSeeder(RecordingDiamondSeeder::class);

        $this->assertSame(['Apple' => 5000, 'Google' => 5000], $this->paid());
        $this->assertSame(['Apple' => 5000, 'Google' => 5000], $this->balance());
        $this->assertSame($count, DB::connection(self::SHARD)->table('trx_diamond_balance')->where('sys_player_id', self::PLAYER)->count());
    }

    #[Test]
    public function 無償ダイヤと行の無いプレイヤーは変わらない(): void
    {
        $this->runSeeder(RecordingDiamondSeeder::class);

        $this->assertSame(777, (int) DB::connection(self::SHARD)->table('trx_item')
            ->where('sys_player_id', self::PLAYER)->where('mst_item_id', 'free_diamond')->value('free_amount'));
        $this->assertSame(0, DB::connection(self::SHARD)->table('trx_diamond')->where('sys_player_id', self::OTHER_PLAYER_NO_ROW)->count());
        $this->assertSame(0, DB::connection(self::SHARD)->table('trx_diamond_balance')->where('sys_player_id', self::OTHER_PLAYER_NO_ROW)->count());
    }

    #[Test]
    public function 他の残高が5000を超える行があると何も書かずに例外で止まる(): void
    {
        $now = now()->toDateTimeString();
        DB::connection(self::SHARD)->table('trx_diamond_balance')->insert([
            'sys_player_id' => self::PLAYER, 'platform' => 'Google', 'billing_platform' => 'PlayStore',
            'current_amount' => 6000, 'purchase_amount' => 6000, 'unit_price' => 1,
            'is_delete' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            $this->app->make(RecordingDiamondSeeder::class)->run();
            $this->fail('例外にならなかった');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1 件', $e->getMessage());
        }

        $this->assertSame(['Apple' => 150, 'Google' => 0], $this->paid());
        $this->assertSame(['Google' => 6000], $this->balance());
        $this->assertSame(0, DB::connection(self::SHARD)->table('trx_diamond_balance')
            ->where('sys_player_id', self::PLAYER)->where('billing_platform', RecordingDiamondSeeder::BILLING_PLATFORM)->count());
    }

    #[Test]
    public function 本番では例外で止まり値は変わらない(): void
    {
        $this->app->instance('env', 'production');

        try {
            $this->app->make(RecordingDiamondSeeder::class)->run();
            $this->fail('本番相当の環境で動いた');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }

        $this->assertSame(['Apple' => 150, 'Google' => 0], $this->paid());
    }
}
