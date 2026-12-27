<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterArtifactStore;
use App\Services\MasterRecordingGachaRebuilder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * MasterRecordingGachaRebuilder（録画用の版を、ガチャの 8 表を含めて新しい版として出し直す。db.md 11.2）のテスト
 *
 * 基底 DB に、ガチャの 8 表の最小の表定義（id・親の id・deploy_key・値の列）を足し、実物の build（固定キー 7777777777）で元の版を作る。
 * 8 表の本物の列は api のマイグレーションが決める（ここでは入れ替えの仕組みだけを見る）。
 */
class MasterRecordingGachaRebuilderTest extends MasterVersionedTestCase
{
    private const KEY = 7777777777;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = DB::connection('build_test_admin');
        $base = $this->baseDatabaseName();
        $ts = 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';
        foreach (array_keys(MasterRecordingGachaRebuilder::TABLES) as $table) {
            $parent = MasterRecordingGachaRebuilder::TABLES[$table];
            $idColumn = $table === 'mst_gacha__l10n' ? '' : 'id VARCHAR(255) NOT NULL PRIMARY KEY, ';
            $parentColumn = $parent === 'id' ? '' : "{$parent} VARCHAR(255) NOT NULL, ";
            $key = $table === 'mst_gacha__l10n' ? ', PRIMARY KEY (mst_gacha_id, language)' : '';
            $language = $table === 'mst_gacha__l10n' ? 'language VARCHAR(10) NOT NULL, ' : '';
            $admin->statement("CREATE TABLE `{$base}`.`{$table}` ({$idColumn}{$parentColumn}{$language}note VARCHAR(255) NULL, deploy_key BIGINT NOT NULL DEFAULT 2026010101, {$ts}{$key})");
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function gachaRows(string $note = 'a'): array
    {
        $base = ['deploy_key' => self::KEY, 'note' => $note];

        return [
            'mst_gacha' => [$base + ['id' => 'rec_gacha_normal'], $base + ['id' => 'rec_gacha_step']],
            'mst_gacha__l10n' => [$base + ['mst_gacha_id' => 'rec_gacha_normal', 'language' => 'ja']],
            'mst_gacha_cost' => [$base + ['id' => 'rec_gacha_cost_1', 'mst_gacha_id' => 'rec_gacha_normal']],
            'mst_gacha_step' => [$base + ['id' => 'rec_gacha_step_1', 'mst_gacha_id' => 'rec_gacha_step']],
            'mst_gacha_step_bonus' => [$base + ['id' => 'rec_gacha_bonus_1', 'mst_gacha_step_id' => 'rec_gacha_step_1']],
            'mst_gacha_step_bonus_content' => [$base + ['id' => 'rec_gacha_bc_1', 'mst_gacha_step_bonus_id' => 'rec_gacha_bonus_1']],
        ];
    }

    private function rebuilder(): MasterRecordingGachaRebuilder
    {
        return new MasterRecordingGachaRebuilder(lock: $this->lock, invalidator: $this->invalidator);
    }

    /** @return array<string, mixed> 元の録画用の版（build。ガチャの行なし）の deploy */
    private function buildRecordingVersion(): array
    {
        // ガチャの 8 表に、入れ替えの対象外（接頭辞なし）の行を 1 つ持たせておく
        return $this->buildVersion(self::KEY, 'a', fixed: true, extraTables: [
            'mst_gacha' => [$this->entry('mst_gacha', 'real_gacha', '2026010101', ['note' => 'keep'])],
        ]);
    }

    private function rowCount(string $database, string $table): int
    {
        return (int) DB::connection('build_test_admin')->selectOne('SELECT COUNT(*) AS c FROM `'.$database.'`.`'.$table.'`')->c;
    }

    #[Test]
    public function 新しい版を作り_ガチャの8表が入り_ガチャ以外は元のまま_古い版は書き換えない(): void
    {
        $old = $this->buildRecordingVersion();
        $oldItems = DB::connection('build_test_admin')->select('SELECT * FROM `'.$old['mst_database'].'`.mst_item ORDER BY id');

        $result = $this->rebuilder()->run($this->gachaRows());

        $this->assertSame('success', $result['status']);
        $new = $result['deploy'];
        $this->assertTrue($new['is_new']);
        $this->assertNotSame($old['hash'], $new['hash']);
        $this->assertSame(self::KEY.'_'.substr($new['hash'], 0, 16), $new['artifact_dir']);
        $this->assertEquals(['mst_gacha' => 2, 'mst_gacha__l10n' => 1, 'mst_gacha_cost' => 1, 'mst_gacha_prize' => 0, 'mst_gacha_rarity_rate' => 0, 'mst_gacha_step' => 1, 'mst_gacha_step_bonus' => 1, 'mst_gacha_step_bonus_content' => 1], $result['gacha_rows']);

        // 新しい版の DB: ガチャの行が入り、ガチャ以外は元の版と同じ
        $this->assertSame(3, $this->rowCount($new['mst_database'], 'mst_gacha'));
        $this->assertSame(1, $this->rowCount($new['mst_database'], 'mst_gacha_step_bonus_content'));
        $this->assertEquals($oldItems, DB::connection('build_test_admin')->select('SELECT * FROM `'.$new['mst_database'].'`.mst_item ORDER BY id'));

        // 古い版は残り、書き換わらない
        $this->assertTrue($this->databaseExists($old['mst_database']));
        $this->assertSame(1, $this->rowCount($old['mst_database'], 'mst_gacha'));

        // 配信ファイル: mst_gacha のグループ（__l10n を含む）が出る。作業用 DB は残らない
        $manifest = Storage::disk(MasterArtifactStore::DISK)->json($new['artifact_dir'].'/manifest.json');
        $groups = array_column($manifest['group_list'], 'group');
        $this->assertContains('mst_gacha', $groups);
        $this->assertContains('mst_gacha_step', $groups);
        $this->assertSame(array_values(array_unique($groups)), $groups);
        $this->assertSame([], array_values(array_filter($this->databaseList(), fn (string $n): bool => str_contains($n, '-master-work-'))));

        // sys: 録画用の版が 2 つ。最新の切り替え行は新しい版を指し、start_at は現在
        $sys = DB::connection('system');
        $this->assertSame(2, $sys->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
        $latest = $sys->table('sys_deploy')->where('deploy_key', self::KEY)->orderByDesc('id')->first();
        $this->assertSame($new['sys_deploy_master_id'], (int) $latest->sys_deploy_master_id);
        $this->assertSame('2026-11-23 12:00:00', $latest->start_at);
        $this->assertSame(count($manifest['group_list']), $sys->table('sys_deploy_master_table')->where('sys_deploy_master_id', $new['sys_deploy_master_id'])->count());
    }

    #[Test]
    public function 同じ内容で流し直すと版を増やさず_内容が変わると別の版になる_rec_gacha_以外の行は残る(): void
    {
        $this->buildRecordingVersion();
        $first = $this->rebuilder()->run($this->gachaRows())['deploy'];
        $again = $this->rebuilder()->run($this->gachaRows())['deploy'];

        $this->assertFalse($again['is_new']);
        $this->assertSame($first['hash'], $again['hash']);
        $this->assertSame(2, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());

        // 接頭辞の無い real_gacha（元の版の行）は入れ替えの対象外なので、次の版にも残る
        $changed = $this->rebuilder()->run($this->gachaRows('b'))['deploy'];
        $this->assertTrue($changed['is_new']);
        $this->assertNotSame($first['hash'], $changed['hash']);
        $this->assertSame(3, $this->rowCount($changed['mst_database'], 'mst_gacha'));
        $this->assertSame('b', DB::connection('build_test_admin')->selectOne('SELECT note FROM `'.$changed['mst_database'].'`.mst_gacha WHERE id = ?', ['rec_gacha_normal'])->note);
        $this->assertSame('keep', DB::connection('build_test_admin')->selectOne('SELECT note FROM `'.$changed['mst_database'].'`.mst_gacha WHERE id = ?', ['real_gacha'])->note);
    }

    #[Test]
    public function dry_runは何も作らない(): void
    {
        $old = $this->buildRecordingVersion();
        $databases = $this->databaseList();
        $result = $this->rebuilder()->run($this->gachaRows(), ['dry_run' => true]);

        $this->assertTrue($result['dry_run']);
        $this->assertSame($old['hash'], $result['source']['hash']);
        $this->assertSame($databases, $this->databaseList());
        $this->assertSame(1, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
    }

    #[Test]
    public function 投入に失敗したら_版の_dbも_sysの行も残さない(): void
    {
        $this->buildRecordingVersion();
        $databases = $this->databaseList();
        $rows = $this->gachaRows();
        $rows['mst_gacha'][0]['no_such_column'] = 'x';

        try {
            $this->rebuilder()->run($rows);
            $this->fail('例外になるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::LOAD_FAILED, $e->errorCode);
        }

        $this->assertSame($databases, $this->databaseList());
        $this->assertSame(1, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
        $this->assertSame(1, DB::connection('system')->table('sys_deploy')->where('deploy_key', self::KEY)->count());
    }

    #[Test]
    public function 環境の前提を満たさないときは拒否する(): void
    {
        $this->buildRecordingVersion();

        // role が build でない
        Config::set('master_deploy.role', 'import');
        $this->assertErrorCode(MasterDeployRunException::ROLE_FORBIDDEN, fn () => $this->rebuilder()->run($this->gachaRows()));
        Config::set('master_deploy.role', 'build');

        // 本番（固定キーを使えない環境）
        Config::set('app.env', 'production');
        $this->assertErrorCode('fixed_key_forbidden', fn () => $this->rebuilder()->run($this->gachaRows()));
        Config::set('app.env', 'testing');

        // 録画用でないキー
        Config::set('master_deploy.fixed_key', 9999999999);
        $this->assertErrorCode(MasterDeployRunException::DEPLOY_KEY_MISMATCH, fn () => $this->rebuilder()->run($this->gachaRows()));
        Config::set('master_deploy.fixed_key', null);
        Config::set('master_deploy.explicit_key', 2026112201);
        $this->assertErrorCode(MasterDeployRunException::DEPLOY_KEY_MISMATCH, fn () => $this->rebuilder()->run($this->gachaRows()));

        $this->assertSame(1, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
    }

    #[Test]
    public function 元の版が無い_予約済みの版がある_ときは登録しない(): void
    {
        Config::set('master_deploy.fixed_key', self::KEY);
        Config::set('master_deploy.explicit_key', null);
        $this->assertErrorCode(MasterDeployRunException::ARTIFACT_NOT_FOUND, fn () => $this->rebuilder()->run($this->gachaRows()));

        $old = $this->buildRecordingVersion();
        DB::connection('system')->table('sys_deploy')->insert([
            'deploy_key' => 2026112301, 'start_at' => '2026-12-01 00:00:00', 'sys_deploy_master_id' => $old['sys_deploy_master_id'],
            'sys_deploy_asset_id' => 1, 'is_active' => true,
        ]);
        $this->assertErrorCode(MasterDeployRunException::ROLLBACK_BLOCKED_BY_SCHEDULED, fn () => $this->rebuilder()->run($this->gachaRows()));
        $this->assertSame(1, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
    }

    #[Test]
    public function 入力の行が不正なら何も始めない(): void
    {
        $this->buildRecordingVersion();
        $databases = $this->databaseList();

        $cases = [];
        $rows = $this->gachaRows();
        $rows['mst_item'] = [['id' => 'rec_gacha_x', 'deploy_key' => self::KEY]];
        $cases['対象外の表'] = $rows;
        $rows = $this->gachaRows();
        $rows['mst_gacha'][0]['id'] = 'real_gacha';
        $cases['接頭辞なし'] = $rows;
        $rows = $this->gachaRows();
        $rows['mst_gacha_cost'][0]['mst_gacha_id'] = 'other';
        $cases['親の id が接頭辞なし'] = $rows;
        $rows = $this->gachaRows();
        $rows['mst_gacha'][0]['deploy_key'] = 2026010101;
        $cases['deploy_key が違う'] = $rows;
        $rows = $this->gachaRows();
        $rows['mst_gacha'][0]['id`; DROP'] = 'x';
        $cases['列名が不正'] = $rows;
        $cases['mst_gacha が空'] = ['mst_gacha_cost' => []];

        foreach ($cases as $label => $input) {
            $this->assertErrorCode(MasterDeployRunException::RECORDING_ROWS_INVALID, fn () => $this->rebuilder()->run($input), $label);
        }
        $this->assertSame($databases, $this->databaseList());
    }

    #[Test]
    public function コマンドは_json_を読んで出し直し_不正な入力は終了コード2(): void
    {
        $this->buildRecordingVersion();
        $this->app->bind(MasterRecordingGachaRebuilder::class, fn () => $this->rebuilder());

        $path = sys_get_temp_dir().'/rec-gacha-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, json_encode($this->gachaRows()));
        try {
            $this->artisan('master:rebuild-recording', ['--rows-file' => $path])
                ->expectsOutputToContain('録画用の新しい版を登録しました')
                ->assertExitCode(0);

            file_put_contents($path, '{bad');
            $this->artisan('master:rebuild-recording', ['--rows-file' => $path])->assertExitCode(2);
            $this->artisan('master:rebuild-recording')->assertExitCode(2);
        } finally {
            @unlink($path);
        }
    }

    // ---- --source=base（基底の master DB から作る。シート不要。人の決定 2026-12-27・db.md 11.2・仮置き） ----

    /** 録画用の固定キーの環境にし、基底 DB に開発シード相当の行を入れる */
    private function seedBase(): void
    {
        Config::set('master_deploy.fixed_key', self::KEY);
        Config::set('master_deploy.explicit_key', null);
        $admin = DB::connection('build_test_admin');
        $base = $this->baseDatabaseName();
        $admin->statement("INSERT INTO `{$base}`.mst_item (id, name, price, rarity) VALUES ('base_item_1', 'base one', 100, 'R'), ('base_item_2', 'base two', NULL, NULL)");
        $admin->statement("INSERT INTO `{$base}`.mst_item__l10n (mst_item_id, language, name) VALUES ('base_item_1', 'ja', '基底1')");
        $admin->statement("INSERT INTO `{$base}`.mst_gacha (id, note) VALUES ('real_gacha', 'keep'), ('rec_gacha_old', 'stale')");
    }

    #[Test]
    public function 基底から作ると_mst全表が写り_ガチャ8表のrec_gacha_行が入る_シートの元の版は要らない(): void
    {
        $this->seedBase();
        $base = $this->baseDatabaseName();

        $result = $this->rebuilder()->run($this->gachaRows(), ['source' => 'base']);

        $this->assertSame('success', $result['status']);
        $this->assertSame('base', $result['source']['kind']);
        $deploy = $result['deploy'];
        $this->assertTrue($deploy['is_new']);
        $this->assertSame(self::KEY.'_'.substr($deploy['hash'], 0, 16), $deploy['artifact_dir']);

        // 基底の mst_ 全表の行が写っている（ガチャ以外は完全一致）
        $admin = DB::connection('build_test_admin');
        foreach (['mst_item', 'mst_item__l10n', 'mst_empty', 'mst_vip_login_bonus'] as $table) {
            $this->assertEquals(
                $admin->select("SELECT * FROM `{$base}`.`{$table}`"),
                $admin->select('SELECT * FROM `'.$deploy['mst_database']."`.`{$table}`"),
                $table,
            );
        }
        $this->assertSame(2, $this->rowCount($deploy['mst_database'], 'mst_item'));

        // ガチャ: 基底にあった rec_gacha_old は入れ替わり、real_gacha は残る。8 表の rec_gacha_ の行が入る
        $ids = array_map(static fn (object $r): string => (string) $r->id, $admin->select('SELECT id FROM `'.$deploy['mst_database'].'`.mst_gacha ORDER BY id'));
        $this->assertSame(['real_gacha', 'rec_gacha_normal', 'rec_gacha_step'], $ids);
        $this->assertNotContains('rec_gacha_old', $ids);
        $this->assertContains('real_gacha', $ids);
        $this->assertSame(1, $this->rowCount($deploy['mst_database'], 'mst_gacha_step_bonus_content'));
        $this->assertSame(1, $this->rowCount($deploy['mst_database'], 'mst_gacha__l10n'));

        // 基底そのものは変わらない（rec_gacha_old が残る）
        $this->assertSame(2, $this->rowCount($base, 'mst_gacha'));

        // 配信ファイル・sys
        $manifest = Storage::disk(MasterArtifactStore::DISK)->json($deploy['artifact_dir'].'/manifest.json');
        $this->assertContains('mst_gacha', array_column($manifest['group_list'], 'group'));
        $this->assertSame([], array_values(array_filter($this->databaseList(), fn (string $n): bool => str_contains($n, '-master-work-'))));
        $latest = DB::connection('system')->table('sys_deploy')->where('deploy_key', self::KEY)->first();
        $this->assertSame($deploy['sys_deploy_master_id'], (int) $latest->sys_deploy_master_id);
        $this->assertSame('2026-11-23 12:00:00', $latest->start_at);
    }

    #[Test]
    public function 基底から作る_既存の録画用の版は書き換えず_同じ内容では版が増えない(): void
    {
        $old = $this->buildRecordingVersion();
        $this->seedBase();
        $oldRows = DB::connection('build_test_admin')->select('SELECT * FROM `'.$old['mst_database'].'`.mst_gacha ORDER BY id');

        $first = $this->rebuilder()->run($this->gachaRows(), ['source' => 'base'])['deploy'];
        $again = $this->rebuilder()->run($this->gachaRows(), ['source' => 'base'])['deploy'];

        $this->assertNotSame($old['hash'], $first['hash']);
        $this->assertFalse($again['is_new']);
        $this->assertSame($first['hash'], $again['hash']);
        $this->assertSame(2, DB::connection('system')->table('sys_deploy_master')->where('deploy_key', self::KEY)->count());
        // 古い録画用の版は残り、書き換わらない
        $this->assertTrue($this->databaseExists($old['mst_database']));
        $this->assertEquals($oldRows, DB::connection('build_test_admin')->select('SELECT * FROM `'.$old['mst_database'].'`.mst_gacha ORDER BY id'));
    }

    #[Test]
    public function 基底から作る_失敗したら_版のdbもsysの行も残さない(): void
    {
        $this->seedBase();
        $databases = $this->databaseList();
        $rows = $this->gachaRows();
        $rows['mst_gacha'][0]['no_such_column'] = 'x';

        try {
            $this->rebuilder()->run($rows, ['source' => 'base']);
            $this->fail('例外になるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::LOAD_FAILED, $e->errorCode);
        }

        $this->assertSame($databases, $this->databaseList());
        $this->assertSame(0, DB::connection('system')->table('sys_deploy_master')->count());
        $this->assertSame(0, DB::connection('system')->table('sys_deploy')->count());
    }

    #[Test]
    public function 基底から作る_環境の前提は同じガードで拒否し_基底が使えないときは何もせず理由を返す(): void
    {
        $this->seedBase();
        $this->assertErrorCode('fixed_key_forbidden', function () {
            Config::set('app.env', 'production');
            try {
                $this->rebuilder()->run($this->gachaRows(), ['source' => 'base']);
            } finally {
                Config::set('app.env', 'testing');
            }
        });
        Config::set('master_deploy.role', 'import');
        $this->assertErrorCode(MasterDeployRunException::ROLE_FORBIDDEN, fn () => $this->rebuilder()->run($this->gachaRows(), ['source' => 'base']));
        Config::set('master_deploy.role', 'build');

        // mst 表（ガチャの 8 表）が揃わない基底: 例外にせず skipped
        DB::connection('build_test_admin')->statement('DROP TABLE `'.$this->baseDatabaseName().'`.mst_gacha_cost');
        $skipped = $this->rebuilder()->run($this->gachaRows(), ['source' => 'base']);
        $this->assertSame('skipped', $skipped['status']);
        $this->assertStringContainsString('ガチャの表がありません', $skipped['message']);

        // 基底 DB が無い
        $this->dropDatabase($this->baseDatabaseName());
        $skipped = $this->rebuilder()->run($this->gachaRows(), ['source' => 'base']);
        $this->assertSame('skipped', $skipped['status']);
        $this->assertStringContainsString('がありません', $skipped['message']);
        $this->assertSame(0, DB::connection('system')->table('sys_deploy_master')->count());
    }

    #[Test]
    public function コマンドの_source_base_は基底から作り_基底が使えないときは終了コード4(): void
    {
        $this->seedBase();
        $this->app->bind(MasterRecordingGachaRebuilder::class, fn () => $this->rebuilder());
        $path = sys_get_temp_dir().'/rec-gacha-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, json_encode($this->gachaRows()));
        try {
            $this->artisan('master:rebuild-recording', ['--rows-file' => $path, '--source' => 'base'])
                ->expectsOutputToContain('録画用の新しい版を登録しました')
                ->assertExitCode(0);
            $this->artisan('master:rebuild-recording', ['--rows-file' => $path, '--source' => 'bogus'])->assertExitCode(2);

            $this->dropDatabase($this->baseDatabaseName());
            $this->artisan('master:rebuild-recording', ['--rows-file' => $path, '--source' => 'base'])
                ->expectsOutputToContain('[中止]')
                ->assertExitCode(4);
        } finally {
            @unlink($path);
        }
    }

    private function assertErrorCode(string $code, \Closure $operation, string $label = ''): void
    {
        try {
            $operation();
        } catch (MasterDeployRunException $e) {
            $this->assertSame($code, $e->errorCode, $label);

            return;
        }
        $this->fail("{$code} の例外になるはず {$label}");
    }
}
