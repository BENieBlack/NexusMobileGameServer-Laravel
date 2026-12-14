<?php

namespace Tests\Feature;

use App\Services\MasterRunRecord;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MasterRunRecord（実行記録 `tol_master_deploy_run` の作成・更新・summary の符号化・時刻。db.md 4.7・5 節）のテスト。
 * tool 接続は SQLite のメモリに差し替え、表は最小の列で作る
 */
class MasterRunRecordTest extends TestCase
{
    private MasterRunRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('database.connections.tool', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('tool');
        Schema::connection('tool')->create('tol_master_deploy_run', function ($t) {
            $t->id();
            $t->string('kind');
            $t->string('mode')->nullable();
            $t->bigInteger('deploy_key')->nullable();
            $t->string('status');
            $t->string('phase');
            $t->unsignedBigInteger('adm_account_id')->nullable();
            $t->string('app_env', 32);
            $t->text('summary')->nullable();
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        Carbon::setTestNow('2026-11-23 12:00:00');
        $this->record = new MasterRunRecord;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('tool');
        parent::tearDown();
    }

    private function table(): Builder
    {
        return DB::connection('tool')->table('tol_master_deploy_run');
    }

    #[Test]
    public function 現在時刻はutcの秒までの文字列(): void
    {
        $this->assertSame('2026-11-23 12:00:00', $this->record->nowString());
        Carbon::setTestNow(Carbon::parse('2026-11-23 21:00:00.789', 'Asia/Tokyo'));
        $this->assertSame('2026-11-23 12:00:00', $this->record->nowString());
    }

    #[Test]
    public function summaryにこのrunが作ったdb名の一覧を足してjsonにする(): void
    {
        $json = $this->record->encodeSummary(['note' => '日本語/x'], ['db-a']);

        $this->assertSame('{"note":"日本語\/x","created_database_list":["db-a"]}', $json);
        $this->assertSame('{"created_database_list":[]}', $this->record->encodeSummary([], []));
    }

    #[Test]
    public function 符号化できない_summaryはnullになる(): void
    {
        $this->assertNull($this->record->encodeSummary(['x' => NAN], []));
    }

    #[Test]
    public function 不正な_utf8は置き換えて符号化する(): void
    {
        $json = $this->record->encodeSummary(['x' => "a\xB1b"], []);

        $this->assertSame("a\u{FFFD}b", json_decode((string) $json, true)['x']);
    }

    #[Test]
    public function 復号は配列ならそのまま返す(): void
    {
        $this->assertSame(['a' => 1], $this->record->decodeSummary(['a' => 1]));
    }

    #[Test]
    public function 復号は_json文字列を配列に戻す(): void
    {
        $this->assertSame(['a' => 1, 'b' => ['c']], $this->record->decodeSummary('{"a":1,"b":["c"]}'));
    }

    #[Test]
    public function 復号は不正な_jsonとnullと配列でない_jsonで空配列を返す(): void
    {
        $this->assertSame([], $this->record->decodeSummary('{broken'));
        $this->assertSame([], $this->record->decodeSummary(null));
        $this->assertSame([], $this->record->decodeSummary('123'));
        $this->assertSame([], $this->record->decodeSummary('"text"'));
    }

    #[Test]
    public function 作ると_runningで_lock_phaseの行ができ追加列も入る(): void
    {
        Config::set('app.env', 'testing');

        $id = $this->record->create('build', 7, 2026112201, ['mode' => 'develop']);

        $row = $this->table()->where('id', $id)->first();
        $this->assertSame('build', $row->kind);
        $this->assertSame('develop', $row->mode);
        $this->assertSame(2026112201, (int) $row->deploy_key);
        $this->assertSame('running', $row->status);
        $this->assertSame('lock', $row->phase);
        $this->assertSame(7, (int) $row->adm_account_id);
        $this->assertSame('testing', $row->app_env);
        $this->assertSame('2026-11-23 12:00:00', $row->started_at);
        $this->assertSame('2026-11-23 12:00:00', $row->created_at);
        $this->assertSame('2026-11-23 12:00:00', $row->updated_at);
    }

    #[Test]
    public function 作るとき残っているrunningはabortedに直し他の状態は触らない(): void
    {
        $base = ['kind' => 'build', 'phase' => 'done', 'app_env' => 'testing', 'started_at' => '2026-11-23 10:00:00'];
        $this->table()->insert([...$base, 'status' => 'running']);
        $this->table()->insert([...$base, 'status' => 'succeeded']);

        $id = $this->record->create('import', null, null);

        $this->assertSame(['aborted', 'succeeded', 'running'], $this->table()->orderBy('id')->pluck('status')->all());
        $this->assertSame(3, $id);
        $aborted = $this->table()->where('id', 1)->first();
        $this->assertSame('2026-11-23 12:00:00', $aborted->finished_at);
        $this->assertSame('2026-11-23 12:00:00', $aborted->updated_at);
        $this->assertNull($this->table()->where('id', 2)->value('finished_at'));
    }

    #[Test]
    public function 長いapp_envは32文字に切る(): void
    {
        Config::set('app.env', str_repeat('あ', 40));

        $id = $this->record->create('build', null, null);

        $this->assertSame(str_repeat('あ', 32), $this->table()->where('id', $id)->value('app_env'));
    }

    #[Test]
    public function 更新はchangesとupdated_atを書く(): void
    {
        $id = $this->record->create('build', null, null);
        Carbon::setTestNow('2026-11-23 12:00:05');

        $this->record->update($id, ['phase' => 'store'], true);

        $row = $this->table()->where('id', $id)->first();
        $this->assertSame('store', $row->phase);
        $this->assertSame('2026-11-23 12:00:05', $row->updated_at);
    }

    #[Test]
    public function runidがnullなら何もしない(): void
    {
        $id = $this->record->create('build', null, null);

        $this->record->update(null, ['phase' => 'store'], true);

        $this->assertSame('lock', $this->table()->where('id', $id)->value('phase'));
    }

    #[Test]
    public function 更新に失敗したとき_strictなら例外_strictでなければ握ってログに残す(): void
    {
        $id = $this->record->create('build', null, null);
        Log::spy();

        try {
            $this->record->update($id, ['no_such_column' => 1], true);
            $this->fail('例外が投げられるはず');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(QueryException::class, $e);
        }

        $this->record->update($id, ['no_such_column' => 1], false);
        Log::shouldHaveReceived('error')->once();
        $this->assertSame('running', $this->table()->where('id', $id)->value('status'));
    }
}
