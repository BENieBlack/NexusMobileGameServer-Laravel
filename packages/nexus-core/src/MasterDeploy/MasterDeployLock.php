<?php

namespace Nexus\Core\MasterDeploy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * マスターデプロイの排他（MySQL の名前付きロック。system 接続）。api 側の `mst:migrate-versions` が使う
 *
 * 設計: docs/design/master-distribution/api.md 10 節（api 側のコマンド）・11.1、db.md 4.8
 *
 * 運営ツールの `tool/app/Services/MasterDeployLock.php` と**同じ名前**のロックを取る（tool の build・import などと
 * `mst:migrate-versions` を同時に動かさないため）。tool は packages を使わないので 2 か所に持ち、互いのコメントで参照する。
 * ロック名の組み立て（`nexus_master_deploy:{sys の DB 名}`、64 文字を超えたら md5 で縮める）を変えるときは両方を直す
 * （一致は tool の `MasterDeployLockNameParityTest` が確かめる）。
 * 待たない（タイムアウト 0）。ロックは接続（セッション）に紐づくので、プロセスが落ちれば自動で外れる。
 */
class MasterDeployLock
{
    /** MySQL のロック名の上限（64 文字）。超えるときはハッシュで縮める */
    private const NAME_MAX_LENGTH = 64;

    public function name(): string
    {
        $name = 'nexus_master_deploy:'.DB::connection('system')->getDatabaseName();
        if (strlen($name) > self::NAME_MAX_LENGTH) {
            $name = 'nexus_master_deploy:'.md5($name);
        }

        return $name;
    }

    /**
     * 取れたら true、他が持っていれば false（待たない）
     */
    public function acquire(): bool
    {
        $row = DB::connection('system')->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$this->name()]);
        if ($row === null || $row->acquired === null) {
            throw new RuntimeException('GET_LOCK がエラーを返しました');
        }

        return (int) $row->acquired === 1;
    }

    public function release(): void
    {
        $row = DB::connection('system')->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->name()]);
        // 1 以外（0: 他の接続が持っている、NULL: 存在しない）は異常なので残す
        if ($row === null || (int) $row->released !== 1) {
            Log::warning('マスターデプロイのロックを解放できませんでした', ['released' => $row?->released, 'name' => $this->name()]);
        }
    }
}
