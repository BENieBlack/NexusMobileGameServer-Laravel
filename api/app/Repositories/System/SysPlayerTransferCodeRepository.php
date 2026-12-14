<?php

namespace App\Repositories\System;

use App\Models\System\SysPlayerTransferCode;

/**
 * SysPlayerTransferCodeRepository
 *
 * 引き継ぎコードの永続化のみを担当
 * 発行・照合のビジネスロジックは App\Domain\Auth の UseCase に実装
 *
 * @extends _BaseSysRepository<SysPlayerTransferCode>
 */
class SysPlayerTransferCodeRepository extends _BaseSysRepository
{
    protected string $modelClass = SysPlayerTransferCode::class;

    /**
     * ログイン中プレイヤーの引き継ぎコードを取得（まだ発行していなければnull）
     */
    public function selectByPlayerId(int $sysPlayerId): ?SysPlayerTransferCode
    {
        /** @var SysPlayerTransferCode|null */
        return $this->queryOrMemory()
            ->first(fn (SysPlayerTransferCode $code) => $code->getSysPlayerId() === $sysPlayerId);
    }

    /**
     * プレイヤーの引き継ぎコードの行を FOR UPDATE で読む（発行し直しの mutex。まだ発行していなければ null）
     *
     * 行は、発行する本人の API のほかに、新端末の引き継ぎ（認証前。成功すると行を削除し、
     * 間違えると失敗回数を更新する）も書く。本人の API が行ロックなしで読んで全列を書くと、
     * 引き継ぎの削除や失敗回数の更新と競合するため、発行もこの行を先に押さえてから書く。
     * 行が無いときの FOR UPDATE はギャップロックで、「無い」の判定を直列にするものではない
     * （行が無いうちは引き継ぎ側が書く行も無く、本人の発行は player.lock で直列になる）。
     * キャッシュを通さない。トランザクションの中で呼ぶこと。
     */
    public function selectByPlayerIdForUpdate(int $sysPlayerId): ?SysPlayerTransferCode
    {
        /** @var SysPlayerTransferCode|null */
        return $this->selectForUpdate()->where('sys_player_id', $sysPlayerId)->first();
    }

    /**
     * 引き継ぎコードから取得（キャッシュを通さない）
     *
     * 引き継ぎは認証前に行うため、自分スコープを使えない
     */
    public function selectByTransferCode(string $transferCode): ?SysPlayerTransferCode
    {
        /** @var SysPlayerTransferCode|null */
        return $this->selectWithoutCache()->where('transfer_code', $transferCode)->first();
    }

    /**
     * 引き継ぎコードの行を FOR UPDATE で読む（同じコードの同時使用を直列にする mutex）
     *
     * 同じコードで同時に引き継ぎが来ても、この行を先に押さえた 1 件だけが
     * 「失敗回数を数える・コードを削除して引き継ぐ」を進められる。後続はロックを待ち、
     * 先行がコミットした後の行（削除済みなら null・失敗回数やロックの更新後）を読む（current read）。
     * キャッシュを通さない。トランザクションの中で呼ぶこと。
     * 行が無いときの FOR UPDATE はギャップロックになり、同時に取れる。「無い」の判定を直列にするものではない
     * （この UseCase は INSERT しないので、行が無いときは無効を返すだけで害はない）。
     * 返したモデルは recordFailure() / deleteTransferCode()（内部で setModel / 削除）にそのまま渡してよい。
     */
    public function selectByTransferCodeForUpdate(string $transferCode): ?SysPlayerTransferCode
    {
        /** @var SysPlayerTransferCode|null */
        return $this->selectForUpdate()->where('transfer_code', $transferCode)->first();
    }

    /**
     * 引き継ぎコードが既に使われているか
     */
    public function existsTransferCode(string $transferCode): bool
    {
        return $this->selectWithoutCache()->where('transfer_code', $transferCode)->exists();
    }

    /**
     * 引き継ぎコードを発行する（発行済みなら上書きし、失敗回数とロックを解く）
     *
     * 既存の行は FOR UPDATE で読み直してから上書きする。トランザクションの中で呼ぶこと。
     *
     * @param  string  $expiresAt  有効期限（Y-m-d H:i:s形式）
     */
    public function upsertTransferCode(
        int $sysPlayerId,
        string $transferCode,
        string $passwordHash,
        string $expiresAt,
    ): SysPlayerTransferCode {
        $sysPlayerTransferCode = $this->selectByPlayerIdForUpdate($sysPlayerId);

        if ($sysPlayerTransferCode === null) {
            $sysPlayerTransferCode = new SysPlayerTransferCode(['sys_player_id' => $sysPlayerId]);
            $sysPlayerTransferCode->exists = false;
        }

        $sysPlayerTransferCode->setTransferCode($transferCode);
        $sysPlayerTransferCode->setPasswordHash($passwordHash);
        $sysPlayerTransferCode->setFailedCount(0);
        $sysPlayerTransferCode->setLockedUntil(null);
        $sysPlayerTransferCode->setExpiresAt($expiresAt);

        $this->setModel($sysPlayerTransferCode);

        return $sysPlayerTransferCode;
    }

    /**
     * パスワードの間違いを数える。上限に達したらロックし、回数を数え直す
     *
     * @param  string  $lockedUntil  上限に達したときのロック解除日時（Y-m-d H:i:s形式）
     */
    public function recordFailure(
        SysPlayerTransferCode $sysPlayerTransferCode,
        int $maxFailedAttempts,
        string $lockedUntil,
    ): void {
        $failedCount = $sysPlayerTransferCode->getFailedCount() + 1;

        if ($failedCount >= $maxFailedAttempts) {
            $sysPlayerTransferCode->setLockedUntil($lockedUntil);
            $failedCount = 0;
        }

        $sysPlayerTransferCode->setFailedCount($failedCount);

        $this->setModel($sysPlayerTransferCode);
    }

    /**
     * 使い終わった引き継ぎコードを削除する
     */
    public function deleteTransferCode(SysPlayerTransferCode $sysPlayerTransferCode): void
    {
        $this->hardDeleteModel($sysPlayerTransferCode);
    }
}
