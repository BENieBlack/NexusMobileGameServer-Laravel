<?php

namespace App\Services;

use App\Exceptions\MasterDeployKeyException;
use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * sys への登録と schedule キャッシュの破棄（build・import・rollback・activate・cancel・resolve-unknown が使う。状態を持たない）
 *
 * COMMIT の成否が不明の経路に入ったかは、結果の `unknown` と `$onUnknown`（読み直しの前に呼ぶ。読み直しの失敗で例外になっても
 * 呼び出し側が keepDatabases を立てられる）で伝える。keepDatabases などの状態は呼び出し側（MasterDeployOperation）が持つ。
 */
class MasterSysRegistrar
{
    private readonly MasterDeployService $deployService;

    private readonly MasterCacheInvalidator $invalidator;

    public function __construct(?MasterDeployService $deployService = null, ?MasterCacheInvalidator $invalidator = null)
    {
        $this->deployService = $deployService ?? new MasterDeployService;
        $this->invalidator = $invalidator ?? new MasterCacheInvalidator;
    }

    /**
     * 登録する。COMMIT 処理中のエラーは、sys を読み直して登録済みなら成功（警告 register_confirmed_after_error、unknown = true）、行が無ければ register_failed
     * （DB は DROP せず孤児掃除に回す）、sys を読めなければ register_unknown
     *
     * @param  array<string, mixed>  $input  MasterDeployService::registerBuild の入力
     * @param  ?Closure(): void  $onUnknown  COMMIT 不明の経路に入った時点（読み直しの前）に呼ぶ
     * @return array{sys_deploy_master_id: int, sys_deploy_id: int, deploy_key: int, hash: string, mst_database: string, start_at: string, is_new: bool, warning_list: list<array{code: string, message: string}>, unknown: bool}
     *
     * @throws MasterDeployRunException
     */
    public function register(array $input, ?int $runId = null, ?Closure $onUnknown = null): array
    {
        try {
            return [...$this->deployService->registerBuild($input), 'unknown' => false];
        } catch (MasterDeployKeyException $e) {
            if ($e->errorCode !== MasterDeployKeyException::REGISTER_COMMIT_UNKNOWN) {
                throw new MasterDeployRunException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
            }
            if ($onUnknown !== null) {
                $onUnknown();
            }
            $registration = $this->resolveUnknownCommit($e, (string) $input['mst_database'], (string) $input['start_at'], $runId);
            $registration['warning_list'][] = ['code' => 'register_confirmed_after_error', 'message' => 'sys の COMMIT 中にエラーがありましたが、読み直したところ登録されていました'];
            $registration['unknown'] = true;

            return $registration;
        }
    }

    /**
     * @return array{sys_deploy_master_id: int, sys_deploy_id: int, deploy_key: int, hash: string, mst_database: string, start_at: string, is_new: bool, warning_list: list<array{code: string, message: string}>, unknown?: bool}
     *
     * @throws MasterDeployRunException
     */
    private function resolveUnknownCommit(MasterDeployKeyException $cause, string $database, string $startAt, ?int $runId): array
    {
        Log::error('sys の COMMIT 中にエラー（登録されたか確認する）', ['exception' => $cause, 'run_id' => $runId]);
        try {
            $sys = DB::connection('system');
            $master = $sys->table('sys_deploy_master')->where('mst_database', $database)->first();
            $deploy = null;
            if ($master !== null) {
                $deploy = $sys->table('sys_deploy')->where('sys_deploy_master_id', $master->id)->where('start_at', $startAt)->orderByDesc('id')->first();
            }
        } catch (Throwable $e) {
            throw new MasterDeployRunException(
                MasterDeployRunException::REGISTER_UNKNOWN,
                'sys の COMMIT 中にエラーが発生し、sys も読めないため、登録されたか分かりません。DB は削除していません。人が確認してください。',
                500,
                previous: $e,
            );
        }
        if ($master === null || $deploy === null) {
            throw new MasterDeployRunException(
                MasterDeployRunException::REGISTER_FAILED,
                'sys への登録に失敗しました（COMMIT 中のエラー。登録は確認できませんでした）。版の DB は孤児として残り、掃除の対象になります。',
                500,
                previous: $cause,
            );
        }

        return [
            'sys_deploy_master_id' => (int) $master->id,
            'sys_deploy_id' => (int) $deploy->id,
            'deploy_key' => (int) $master->deploy_key,
            'hash' => (string) $master->hash,
            'mst_database' => (string) $master->mst_database,
            'start_at' => $startAt,
            'is_new' => false,
            'warning_list' => [],
        ];
    }

    /**
     * @return array{invalidated: bool}
     */
    public function forgetSchedule(): array
    {
        try {
            return ['invalidated' => $this->invalidator->forgetSchedule()['invalidated']];
        } catch (Throwable $e) {
            Log::error('schedule キャッシュの破棄に失敗', ['exception' => $e]);

            return ['invalidated' => false];
        }
    }

    /**
     * @return array{code: string, message: string}
     */
    public function cacheWarning(): array
    {
        return ['code' => 'schedule_cache_not_invalidated', 'message' => 'API の切り替え予定のキャッシュを破棄できませんでした。同じ操作をもう一度実行する（破棄だけ行われる）か、clear-cache を実行してください'];
    }
}
