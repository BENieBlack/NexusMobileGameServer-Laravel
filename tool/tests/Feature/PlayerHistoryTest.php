<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlayerHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        $this->ensureSysPlayerTable();
        DB::connection('system')->table('sys_player')->updateOrInsert(
            ['my_id' => 'PLAYER01'],
            ['uuid' => 'player-uuid', 'name' => 'テストプレイヤー'],
        );
        DB::connection('shard1')->statement('CREATE TABLE IF NOT EXISTS log_change_trx_player (id BIGINT PRIMARY KEY, sys_player_id BIGINT, operation_type VARCHAR(20), created_at DATETIME NULL)');
        // 画面の描画を確かめるテスト。ページの許可は対象外なので、常に可のスーパー管理者で入る（判定は PageAccessTest）
        $this->actingAs(AdmAccount::updateOrCreate(
            ['email' => config('auth.super_admin_email')],
            ['name' => 'admin', 'password' => Hash::make('password')],
        ));
    }

    #[Test]
    public function プレイヤー履歴画面でログタブを切り替えられる(): void
    {
        $player = DB::connection('system')->table('sys_player')->where('my_id', 'PLAYER01')->first();

        $this->get(route('player.log', ['player_id' => $player->id]))
            ->assertOk()
            ->assertSee('プレイヤー履歴')
            ->assertSee('log_change_trx_player');

        $this->get(route('player.log', ['player_id' => $player->id, 'tab' => 'change_player']))
            ->assertOk()
            ->assertSee('log_change_trx_player');
    }
}
