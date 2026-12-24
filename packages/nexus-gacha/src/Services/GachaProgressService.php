<?php

namespace NexusGacha\Services;

use Nexus\Core\Utilities\ClockUtility;
use NexusGacha\DataTransferObjects\GachaProgress;
use NexusGacha\Repositories\GachaProgressRepositoryInterface;

/**
 * GachaProgressService
 *
 * ガチャの進行状況（リセット、ステップ管理）を行うサービス
 */
class GachaProgressService
{
    public function __construct(
        private readonly GachaProgressRepositoryInterface $progressRepository,
    ) {}

    /**
     * ガチャ進行状況を取得または作成
     *
     * @param  int  $sysPlayerId
     * @param  string  $mstGachaId
     * @return GachaProgress
     */
    public function findOrInsertProgress(int $sysPlayerId, string $mstGachaId): GachaProgress
    {
        $progress = $this->progressRepository->selectByPlayerAndGacha($sysPlayerId, $mstGachaId);

        if (! $progress) {
            $now = ClockUtility::nowToString();
            $progress = new GachaProgress(
                sysPlayerId: $sysPlayerId,
                mstGachaId: $mstGachaId,
                currentStep: 1,
                dailyDrawCount: 0,
                dailyResetAt: $now,
                totalDrawCount: 0,
                totalResetAt: $now
            );
            $progress = $this->progressRepository->insert($progress);
        }

        return $progress;
    }

    /**
     * 日次リセットが必要か（draw と login で共通の判定）
     *
     * daily_reset_at が null、またはいまのゲーム内日付の開始（DAY_START_TIME。既定は UTC 0 時。
     * ログインボーナスと同じ区切り）より前なら真。
     *
     * @param  string|null  $dailyResetAt  Y-m-d H:i:s 形式
     */
    public function needsDailyReset(?string $dailyResetAt): bool
    {
        $gameDayStart = ClockUtility::calcGameDayStart()->format('Y-m-d H:i:s');

        return $dailyResetAt === null || $dailyResetAt < $gameDayStart;
    }

    /**
     * 日次リセットが必要かチェックし、必要ならリセット
     *
     * @param  GachaProgress  $gachaProgress
     * @return GachaProgress
     */
    public function checkAndResetDaily(GachaProgress $gachaProgress): GachaProgress
    {
        if ($this->needsDailyReset($gachaProgress->getDailyResetAt())) {
            $gachaProgress->setDailyDrawCount(0);
            $gachaProgress->setDailyResetAt(ClockUtility::nowToString());
        }

        return $gachaProgress;
    }

    /**
     * ガチャ実行後に進行状況を更新
     *
     * 日次・累計の回数は、どちらも引いた回数（$drawCount。10連は 10）だけ加算する。
     * 加算はここだけで行い、呼び出し側は更新後の値をそのまま使う（二重に足さない）。
     *
     * @param  GachaProgress  $gachaProgress
     * @param  int  $drawCount
     * @param  int|null  $nextStep
     * @return void
     */
    public function updateProgress(GachaProgress $gachaProgress, int $drawCount, ?int $nextStep = null): void
    {
        // 日次も累計も、引いた回数（10 連は 10）で足す（設計 C7・Q2）
        $gachaProgress->setDailyDrawCount($gachaProgress->getDailyDrawCount() + $drawCount);
        $gachaProgress->setTotalDrawCount($gachaProgress->getTotalDrawCount() + $drawCount);

        if ($nextStep !== null) {
            $gachaProgress->setCurrentStep($nextStep);
        }

        $this->progressRepository->persist($gachaProgress);
    }
}
