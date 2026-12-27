<?php

namespace Tests\Feature\Recording;

use Database\Seeders\Recording\RecordingSeeder;
use Database\Seeders\Recording\Scenarios\RecordingDeploySeeder;
use Database\Seeders\Recording\Scenarios\RecordingGachaMasterSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecordingGachaMasterSeeder（録画用のガチャの 8 表の内容の正本）のテスト。
 * 版の DB は書き換えない（作成後に書き換えない設計。db.md 4・6.5）。配信ファイルの出し直しは運営ツール（tool の
 * MasterRecordingGachaRebuilder。tool/tests）が受け持ち、ここでは内容・出力・書かないこと・環境ガードを見る。
 */
class RecordingGachaMasterTest extends RecordingTestCase
{
    /** @return array{hash: string, dir: string, database: string} */
    private function versionWithTables(): array
    {
        $version = $this->prepareRecordingVersion();
        $base = config('database.connections.master.database');
        foreach (RecordingGachaMasterSeeder::TABLES as $table) {
            $this->ddlConnection()->statement('CREATE TABLE `'.$version['database'].'`.`'.$table.'` LIKE `'.$base.'`.`'.$table.'`');
        }

        return $version;
    }

    private function versionTable(string $database, string $table): Builder
    {
        config(['database.connections.master_check' => array_merge((array) config('database.connections.master'), ['database' => $database])]);
        DB::purge('master_check');

        return DB::connection('master_check')->table($table);
    }

    private function runGacha(): void
    {
        $this->artisan('db:seed', ['--class' => RecordingGachaMasterSeeder::class, '--force' => true])->assertExitCode(0);
    }

    #[Test]
    public function 内容は8表48行で_期間_日次上限_ステップ_choice_排出率が撮影の前提どおりである(): void
    {
        $rows = RecordingGachaMasterSeeder::rows();
        $expected = ['mst_gacha' => 3, 'mst_gacha__l10n' => 6, 'mst_gacha_cost' => 6, 'mst_gacha_rarity_rate' => 9, 'mst_gacha_prize' => 18,
            'mst_gacha_step' => 2, 'mst_gacha_step_bonus' => 1, 'mst_gacha_step_bonus_content' => 3];
        foreach ($expected as $table => $count) {
            $this->assertCount($count, $rows[$table], $table);
        }
        $this->assertEqualsCanonicalizing(array_keys($expected), RecordingGachaMasterSeeder::TABLES);

        $gachas = collect($rows['mst_gacha'])->keyBy('id');
        foreach ($gachas as $id => $gacha) {
            $this->assertStringStartsWith('rec_gacha_', $id);
            $this->assertSame('2026-01-01 00:00:00', $gacha['start_at']);
            $this->assertSame('2099-12-31 23:59:59', $gacha['end_at']);
            $this->assertSame(7777777777, $gacha['deploy_key']);
        }
        $this->assertSame(0, $gachas['rec_gacha_normal']['daily_limit']);
        $this->assertSame(10, $gachas['rec_gacha_daily']['daily_limit']);
        $this->assertTrue($gachas['rec_gacha_step']['has_step_up']);

        $draws = collect($rows['mst_gacha_cost'])->where('mst_gacha_id', 'rec_gacha_normal')->pluck('draw_count')->all();
        $this->assertEqualsCanonicalizing([1, 10], $draws);
        $this->assertSame([1 => 1, 2 => 10], collect($rows['mst_gacha_step'])->pluck('draw_count', 'step_number')->all());
        $this->assertSame('choice', $rows['mst_gacha_step_bonus'][0]['selection_type']);
        $this->assertGreaterThanOrEqual(2, count($rows['mst_gacha_step_bonus_content']));
        foreach (['rec_gacha_normal', 'rec_gacha_daily', 'rec_gacha_step'] as $id) {
            $this->assertSame(10000, collect($rows['mst_gacha_rarity_rate'])->where('mst_gacha_id', $id)->sum('rate'));
        }

        // 接頭辞で絞る列（parentColumn）が、全行で接頭辞の id を持つ
        foreach ($rows as $table => $list) {
            foreach ($list as $row) {
                $this->assertStringStartsWith('rec_gacha_', $row[RecordingGachaMasterSeeder::parentColumn($table)], $table);
            }
        }
    }

    #[Test]
    public function 内容は実際の_mst_8表に入る(): void
    {
        // 列名・型が api のマイグレーションの表と合うこと（運営ツールの出し直しが同じ行を入れるため。テストのトランザクションで巻き戻る）
        $rows = RecordingGachaMasterSeeder::rows();
        foreach (array_reverse(RecordingGachaMasterSeeder::TABLES) as $table) {
            DB::connection('master')->table($table)->insert($rows[$table]);
            $this->assertSame(count($rows[$table]), DB::connection('master')->table($table)->where(RecordingGachaMasterSeeder::parentColumn($table), 'like', 'rec\\_gacha\\_%')->count(), $table);
        }
    }

    #[Test]
    public function json_の出力は_rows_と同じ内容である(): void
    {
        $this->assertSame(RecordingGachaMasterSeeder::rows(), json_decode(RecordingGachaMasterSeeder::exportJson(), true));

        $this->artisan('recording:export-gacha-master')->assertExitCode(0);
    }

    #[Test]
    public function export_コマンドは_local_testing_以外では何も出さず失敗する(): void
    {
        $this->app['env'] = 'production';
        try {
            $this->artisan('recording:export-gacha-master')->assertExitCode(1);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    #[Test]
    public function シーダーは版の_dbを書き換えない(): void
    {
        $version = $this->versionWithTables();
        $this->runGacha();
        $this->runGacha();

        foreach (RecordingGachaMasterSeeder::TABLES as $table) {
            $this->assertSame(0, $this->versionTable($version['database'], $table)->count(), $table);
        }
    }

    #[Test]
    public function 成果物_版の_db_8表のどれかが無いときも何も書かずに中止する(): void
    {
        // 成果物なし
        $this->runGacha();

        // 版の DB はあるが表が無い
        $version = $this->prepareRecordingVersion();
        $this->runGacha();
        $tables = $this->ddlConnection()->select('SHOW TABLES FROM `'.$version['database'].'`');
        $this->assertSame([], $tables);

        // 成果物だけで版の DB が無い
        $this->prepareRecordingVersion(builtAt: '2026-12-01 00:00:00', withDatabase: false);
        $this->runGacha();
    }

    #[Test]
    public function 本番では例外で止まり_既定の一覧のデプロイより後に入る(): void
    {
        $this->app['env'] = 'production';
        try {
            $this->expectException(\RuntimeException::class);
            (new RecordingGachaMasterSeeder)->run();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    #[Test]
    public function 既定のシナリオに入り_デプロイより後に流れる(): void
    {
        $list = RecordingSeeder::defaultScenarios();
        $this->assertContains(RecordingGachaMasterSeeder::class, $list);
        $this->assertGreaterThan(array_search(RecordingDeploySeeder::class, $list, true), array_search(RecordingGachaMasterSeeder::class, $list, true));
    }
}
