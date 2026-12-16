<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 1 回の実行（run）の状態と、失敗時の DROP（呼び出しごとに新しく作る）
 *
 * 設計: docs/design/master-distribution/db.md 4.7
 *
 * - 実行記録の id（dry run や create 前は null。null のときの更新は MasterRunRecord::update が何もしない）
 * - summary（実行記録の summary 列の元）と、この run が新規に作った DB 名（`created`。失敗時の DROP の対象）
 * - keepDatabases: sys の COMMIT の成否が不明のとき、失敗しても版の DB を DROP しない
 * - 作業用 DB（`recordCreated` の `$work`）は sys が指さないので、keepDatabases でも失敗時に捨てる
 * - 作業ディレクトリ（run の終わりに消す）
 */
final class MasterDeployRun
{
    /** @var list<string> この run が新規に作った DB 名 */
    private array $created = [];

    /** @var array<string, mixed> */
    private array $summary = [];

    private bool $keepDatabases = false;

    private ?string $workDatabase = null;

    /** @var list<string> */
    private array $tempDirs = [];

    public function __construct(
        public readonly ?int $id,
        private readonly MasterRunRecord $runRecord,
        private readonly MasterVersionDatabase $databases,
    ) {}

    // ---- 実行記録 ----

    public function phase(string $phase): void
    {
        $this->record(['phase' => $phase]);
    }

    /**
     * 実行記録を更新する（失敗は例外。strict）
     *
     * @param  array<string, mixed>  $changes
     */
    public function record(array $changes): void
    {
        $this->runRecord->update($this->id, $changes, true);
    }

    // ---- summary ----

    public function put(string $key, mixed $value): void
    {
        $this->summary[$key] = $value;
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return $this->summary;
    }

    public function encodeSummary(): ?string
    {
        return $this->runRecord->encodeSummary($this->summary, $this->created);
    }

    /**
     * 失敗の extra のうち summary に写すキーだけ写す
     *
     * @param  array<string, mixed>  $extra
     */
    public function absorbFailureExtra(array $extra): void
    {
        foreach (['error_total', 'error_count_by_code', 'changed_deploy_key_list'] as $key) {
            if (isset($extra[$key])) {
                $this->summary[$key] = $extra[$key];
            }
        }
    }

    // ---- 作った DB ----

    /** 作る直前に DB 名を記録する（summary.created_database_list）。作業用 DB（`$work`）は summary.work_database にも書く */
    public function recordCreated(string $name, bool $work = false): void
    {
        if ($work) {
            $this->workDatabase = $name;
            $this->summary['work_database'] = $name;
        }
        $this->created[] = $name;
        $this->record(['summary' => $this->encodeSummary()]);
    }

    /** 版の DB を作る直前の記録（mst_database を実行記録へ書き、created に入れる） */
    public function beginCreate(string $name): void
    {
        $this->record(['mst_database' => $name]);
        $this->recordCreated($name);
    }

    public function isCreated(string $name): bool
    {
        return in_array($name, $this->created, true);
    }

    /** 一覧から外すだけ（DROP しない） */
    public function forgetCreated(string $name): void
    {
        $this->created = array_values(array_filter($this->created, static fn (string $n): bool => $n !== $name));
    }

    /** DB を捨てて一覧から外す（失敗しても握る。残った名前は孤児掃除の対象） */
    public function dropCreated(string $name): void
    {
        try {
            $this->databases->drop($name);
            $this->forgetCreated($name);
        } catch (Throwable $e) {
            Log::warning('この run が作った DB を DROP できませんでした（孤児掃除の対象）', ['exception' => $e, 'database' => $name]);
        }
    }

    /** 以後の失敗で版の DB を残す（sys の COMMIT の成否が不明） */
    public function keepDatabases(): void
    {
        $this->keepDatabases = true;
    }

    /** 失敗時の DROP。keepDatabases のときは作業用 DB 以外を残す */
    public function dropForFailure(): void
    {
        foreach ($this->created as $name) {
            if ($this->keepDatabases && $name !== $this->workDatabase) {
                continue;
            }
            $this->dropCreated($name);
        }
    }

    /** 無条件に created を全部 DROP する（ロックだけの経路の後始末） */
    public function dropAllCreated(): void
    {
        foreach ($this->created as $name) {
            $this->dropCreated($name);
        }
    }

    // ---- 作業ディレクトリ ----

    public function newTempDir(): string
    {
        $dir = sys_get_temp_dir().'/nexus-master-'.bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    public function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }
        $this->tempDirs = [];
    }
}
