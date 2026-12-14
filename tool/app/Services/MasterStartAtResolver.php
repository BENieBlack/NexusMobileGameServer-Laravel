<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Carbon\Carbon;
use Throwable;

/**
 * 明示された start_at の検査（DB を作る前。状態を持たない）
 *
 * 設計: docs/design/master-distribution/db.md 3.6（I6）
 *
 * - 現在時刻は `now()`（UTC）。設定は `master_deploy.start_at_past_grace`・`reject_past_start_at`・`schedule_ttl`
 * - `MasterDeployOperation` が `startAtResolver` として持ち、build・import が使う
 */
class MasterStartAtResolver
{
    /**
     * 明示された start_at の検査（DB を作る前）。null は「すぐ」（登録の直前の現在時刻）
     *
     * @return array{start_at: string|null, warning_list: list<array{code: string, message: string}>}
     *
     * @throws MasterDeployRunException start_at_past
     */
    public function resolve(?string $input): array
    {
        if ($input === null) {
            return ['start_at' => null, 'warning_list' => []];
        }
        try {
            $startAt = Carbon::createFromFormat('Y-m-d H:i:s', $input, 'UTC');
        } catch (Throwable) {
            $startAt = null;
        }
        if ($startAt === null || $startAt->format('Y-m-d H:i:s') !== $input) {
            throw new MasterDeployRunException(MasterDeployRunException::START_AT_PAST, "start_at の形式が不正です（Y-m-d H:i:s の UTC）: {$input}", 422);
        }
        $now = now()->utc();
        $grace = (int) config('master_deploy.start_at_past_grace');
        $pastSeconds = $now->getTimestamp() - $startAt->getTimestamp();
        if ($pastSeconds > 0) {
            if ($pastSeconds > $grace && (bool) config('master_deploy.reject_past_start_at')) {
                throw new MasterDeployRunException(MasterDeployRunException::START_AT_PAST, "start_at が過去です（許容幅 {$grace} 秒を超えています）: {$input}", 422);
            }
            if ($pastSeconds <= $grace) {
                $startAt = $now->copy();
            }
        }
        $warningList = [];
        if ($startAt->getTimestamp() < $now->getTimestamp() + 2 * (int) config('master_deploy.schedule_ttl')) {
            $warningList[] = ['code' => 'start_at_too_soon', 'message' => 'start_at が近いため、他のサーバーへの反映が遅れる可能性があります（API の切り替え予定のキャッシュ TTL）'];
        }

        return ['start_at' => $startAt->format('Y-m-d H:i:s'), 'warning_list' => $warningList];
    }
}
