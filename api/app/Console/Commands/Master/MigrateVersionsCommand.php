<?php

namespace App\Console\Commands\Master;

use App\Models\System\SysDeployMaster;
use App\Repositories\System\SysDeployMasterRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nexus\Core\MasterDeploy\MasterDeployLock;
use Nexus\Core\MasterDeploy\MstSchemaFingerprint;
use RuntimeException;
use Throwable;

/**
 * 保持している全版の mst DB に、mst のマイグレーションを流してスキーマ版を更新する（凍結後のリリース手順。`make migrate` の後）
 *
 * 設計: docs/design/master-distribution/db.md 4.8・6.6、api.md 10 節（api 側のコマンド）・11.1（A11）
 *
 * - 対象は `sys_deploy_master` の `mst_dropped_at IS NULL` の全版。基底 DB（版でない）は対象外（`make migrate` の担当）。
 * - 版ごとに `mst` 接続の database を差し替えて `migrate` を流し、`schema_fingerprint` を更新する。作業後は元の database に戻す。
 * - 1 つの版で失敗しても止めず最後まで流し、失敗した版を一覧で出して終了コード 1 にする。失敗した版は指紋を更新しない
 *   （古い指紋のままなので、tool の巻き戻し・復元は `schema_mismatch` で拒否される）。
 * - tool の build・import などと同時に動かさないため、tool と同じ名前のロックを取る（待たず、取れなければ失敗）。
 *   `--dry-run` は一覧を出すだけなのでロックを取らない（api.md 11.1 で dry_run を除く）。
 * - `sys_deploy_master` の更新は Repository の `setModel()` を `executeWithTransaction()` の中で行う。
 * - 版の行の `mst_database` が基底 DB の名前・空・null のときは、流さず失敗にする（基底 DB へ流さない）。
 *
 * 版の `migrations` 表（仮置き。db.md 4.8）: tool が版の DB を作るとき基底 DB の `migrations` 表（定義と行）を複製するので、
 * 表がある版はそれを信じて普通に `migrate` を流す（空の表は失敗。全マイグレーションが再実行されるため）。
 * 表が無い版（複製が入る前に作られた旧版）だけ、一度きりの初期化をする。版の指紋が基底 DB と同じなら基底の全行を写し、
 * 違うなら基底の最新の batch を除いた行を写す（最新の batch が今回のリリースの追加分、という前提）。
 * 基底の記録が空、または指紋が違うのに基底の batch が 1 つしか無い（前提が成り立たない）ときは、推測で写さず失敗にする。
 * 準備は非原子なので、写しの途中で失敗したら作りかけの `migrations` 表を DROP してから失敗にする。
 */
class MigrateVersionsCommand extends Command
{
    use UseCaseTrait;

    /** @var string */
    protected $signature = 'mst:migrate-versions
                            {--dry-run : 対象の版と現在の指紋の一覧だけを出す（マイグレーションも指紋の更新もロックもしない）}
                            {--path=* : （テスト用）流すマイグレーションのパス。既定は全パッケージの mst マイグレーション}
                            {--realpath : （テスト用）--path が絶対パスであることを示す}';

    /** @var string */
    protected $description = '保持している全版の mst DB にマイグレーションを流し、schema_fingerprint を更新する（凍結後。make migrate の後）';

    public function __construct(
        private readonly SysDeployMasterRepository $sysDeployMasterRepository,
        private readonly MasterDeployLock $lock,
        private readonly MstSchemaFingerprint $fingerprint,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $baseDatabase = (string) config('database.connections.master.database');

        if ($this->option('dry-run')) {
            return $this->dryRun(array_values($this->sysDeployMasterRepository->selectKeptList()->all()));
        }

        if (! $this->lock->acquire()) {
            $this->error('他のマスターデプロイ操作が実行中のため流しません（ロック '.$this->lock->name().'）。終わってからやり直してください');

            return self::FAILURE;
        }

        try {
            return $this->migrateAll(array_values($this->sysDeployMasterRepository->selectKeptList()->all()), $baseDatabase);
        } finally {
            $this->useDatabase($baseDatabase);
            $this->lock->release();
        }
    }

    /**
     * @param  list<SysDeployMaster>  $masterList
     */
    private function dryRun(array $masterList): int
    {
        $this->warn('[DRY RUN モード] マイグレーションも指紋の更新もしません');
        $this->table(
            ['deploy_key', 'mst_database', 'schema_fingerprint'],
            array_map(fn (SysDeployMaster $master): array => [$master->getDeployKey(), $master->getMstDatabase(), $master->getSchemaFingerprint()], $masterList),
        );
        $this->info('対象の版: '.count($masterList));

        return self::SUCCESS;
    }

    /**
     * @param  list<SysDeployMaster>  $masterList
     */
    private function migrateAll(array $masterList, string $baseDatabase): int
    {
        $baseFingerprint = $this->fingerprint->fingerprint($baseDatabase);
        // 基底に migrations 表が無くても全版が異常終了しないよう、読めなければ空（旧版の初期化だけが版ごとに失敗する）
        try {
            $baseMigrationList = array_values(DB::connection('master')->table('migrations')->orderBy('id')->get(['migration', 'batch'])
                ->map(fn (object $row): array => ['migration' => (string) $row->migration, 'batch' => (int) $row->batch])
                ->all());
        } catch (Throwable) {
            $baseMigrationList = [];
        }

        $failedList = [];
        foreach ($masterList as $master) {
            $database = (string) $master->getMstDatabase();
            $this->info("版 {$master->getDeployKey()}（{$database}）に流します");

            try {
                if ($database === '' || $database === $baseDatabase) {
                    throw new RuntimeException('この版の mst_database が空、または基底 DB の名前です（基底 DB へは流しません）');
                }
                $this->useDatabase($database);
                $this->prepareMigrationsTable($database, $baseFingerprint, $baseMigrationList);
                $this->runMigrate();
                $newFingerprint = $this->fingerprint->fingerprint($database);
                $this->updateFingerprint($master, $newFingerprint);
                $this->info("  完了（schema_fingerprint = {$newFingerprint}）");
            } catch (Throwable $e) {
                $message = $this->safeMessage($e);
                $failedList[] = [$master->getDeployKey(), $database, $message];
                $this->error("  失敗: {$message}（この版の schema_fingerprint は更新しません）");
            }
        }

        if ($failedList !== []) {
            $this->newLine();
            $this->error('失敗した版: '.count($failedList).' / '.count($masterList));
            $this->table(['deploy_key', 'mst_database', 'エラー'], $failedList);

            return self::FAILURE;
        }

        $this->info('全 '.count($masterList).' 版に流しました');

        return self::SUCCESS;
    }

    /**
     * master 接続の database を差し替える（接続は繋ぎ直す）
     */
    private function useDatabase(string $database): void
    {
        config(['database.connections.master.database' => $database]);
        DB::purge('master');
    }

    /**
     * 版の DB の `migrations` 表を確かめる。無ければ一度きりの初期化をする（クラスのコメントの仮置き）
     *
     * @param  list<array{migration: string, batch: int}>  $baseMigrationList
     */
    private function prepareMigrationsTable(string $database, string $baseFingerprint, array $baseMigrationList): void
    {
        $schema = Schema::connection('master');

        if ($schema->hasTable('migrations')) {
            if (! DB::connection('master')->table('migrations')->exists()) {
                throw new RuntimeException('migrations 表が空です（流すと全マイグレーションが再実行されるため中止）');
            }

            return;
        }

        if ($baseMigrationList === []) {
            throw new RuntimeException('migrations 表が無く、基底 DB の記録も空のため初期化できません');
        }

        $copy = $baseMigrationList;
        if ($this->fingerprint->fingerprint($database) !== $baseFingerprint) {
            $latestBatch = max(array_column($baseMigrationList, 'batch'));
            $copy = array_values(array_filter($baseMigrationList, fn (array $row): bool => $row['batch'] < $latestBatch));
            if ($copy === []) {
                throw new RuntimeException('migrations 表が無く、指紋が基底 DB と違うのに基底 DB の batch が 1 つだけで、流す範囲を決められません');
            }
        }

        try {
            $schema->create('migrations', function ($table): void {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });
            DB::connection('master')->table('migrations')->insert($copy);
        } catch (Throwable $e) {
            // 作りかけの表を残さない（残ると次回は「表がある版」として信じてしまう）
            try {
                $schema->dropIfExists('migrations');
            } catch (Throwable) {
                // 元の例外を隠さない
            }

            throw $e;
        }
    }

    /**
     * 利用者に出してよい例外の文言（QueryException の message は SQL とバインド値を含むので、中の DB の文言だけを使う）
     */
    private function safeMessage(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return mb_substr($e->getPrevious()?->getMessage() ?? 'DB がクエリを拒否しました', 0, 500);
        }

        return mb_substr($e->getMessage(), 0, 500);
    }

    private function runMigrate(): void
    {
        $options = ['--database' => 'master', '--path' => $this->migrationPathList(), '--force' => true];
        if ($this->option('realpath')) {
            $options['--realpath'] = true;
        }

        $exitCode = Artisan::call('migrate', $options, $this->getOutput());
        if ($exitCode !== 0) {
            throw new RuntimeException("migrate が終了コード {$exitCode} で終わりました");
        }
    }

    /**
     * 流すマイグレーションのパス（base_path() からの相対。`make migrate` の mst と同じ全パッケージ分）
     *
     * @return list<string>
     */
    private function migrationPathList(): array
    {
        /** @var list<string> $given */
        $given = (array) $this->option('path');
        if ($given !== []) {
            return $given;
        }

        $absoluteList = array_merge(
            glob(base_path('database/migrations/master'), GLOB_ONLYDIR) ?: [],
            glob(base_path('../packages/*/database/migrations/master'), GLOB_ONLYDIR) ?: [],
        );

        return array_map(
            fn (string $path): string => str_starts_with($path, base_path().'/') ? substr($path, strlen(base_path()) + 1) : $path,
            $absoluteList,
        );
    }

    /**
     * schema_fingerprint を更新する（Repository の setModel() を executeWithTransaction() の中で）
     */
    private function updateFingerprint(SysDeployMaster $master, string $fingerprint): void
    {
        $this->executeWithTransaction(function () use ($master, $fingerprint): void {
            $master->setSchemaFingerprint($fingerprint);
            $this->sysDeployMasterRepository->setModel($master);
        });
    }
}
