<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 実行記録（`tol_master_deploy_run`。tool 接続）の作成・更新と、summary の符号化・時刻の文字列化（状態を持たない）
 *
 * 設計: docs/design/master-distribution/db.md 4.7・5 節
 *
 * - 実行の状態（`runId`・`summary`・`created`）は持たない。`MasterDeployOperation` が持ち、呼び出し時に引数で渡す
 * - 各更新は autocommit。sys の COMMIT の前（`$strict = true`）は書けなければ例外で中止し、後（false）は握ってログに残す
 * - `MasterDeployOperation` が `runRecord` として持ち、各操作が使う（`MasterResolveUnknownService` の書き込みも）。失敗の後始末（`failRun`。DB の DROP を含む）は `MasterDeployOperation` に残す
 */
class MasterRunRecord
{
    public function nowString(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $created  この run が新規に作った DB 名
     */
    public function encodeSummary(array $summary, array $created): ?string
    {
        $summary['created_database_list'] = $created;
        try {
            return json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 実行記録の summary 列（JSON 文字列。配列ならそのまま）を配列に戻す。読めなければ空配列
     *
     * @return array<string, mixed>
     */
    public function decodeSummary(mixed $summary): array
    {
        if (is_array($summary)) {
            return $summary;
        }
        $decoded = is_string($summary) ? json_decode($summary, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $extra  kind ごとの追加列（build の mode など）
     */
    public function create(string $kind, ?int $admAccountId, ?int $deployKey, array $extra = []): int
    {
        $now = $this->nowString();
        // ロックを取れているので、残っている古い running はプロセスが落ちた跡として aborted に直す
        DB::connection('tool')->table('tol_master_deploy_run')->where('status', 'running')
            ->update(['status' => 'aborted', 'finished_at' => $now, 'updated_at' => $now]);

        return (int) DB::connection('tool')->table('tol_master_deploy_run')->insertGetId([
            'kind' => $kind,
            'deploy_key' => $deployKey,
            'status' => 'running',
            'phase' => 'lock',
            'adm_account_id' => $admAccountId,
            'app_env' => mb_substr((string) config('app.env'), 0, 32),
            'started_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            ...$extra,
        ]);
    }

    /**
     * 実行記録を更新する。$runId が null なら何もしない。sys の COMMIT の前（$strict = true）は、書けなければ例外で中止する（db.md 5.2）。後（false）は握ってログに残す
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(?int $runId, array $changes, bool $strict): void
    {
        if ($runId === null) {
            return;
        }
        try {
            DB::connection('tool')->table('tol_master_deploy_run')
                ->where('id', $runId)
                ->update([...$changes, 'updated_at' => $this->nowString()]);
        } catch (Throwable $e) {
            if ($strict) {
                throw $e;
            }
            Log::error('マスターデプロイの実行記録の更新に失敗（処理は続ける）', ['exception' => $e, 'run_id' => $runId, 'changes' => array_keys($changes)]);
        }
    }
}
