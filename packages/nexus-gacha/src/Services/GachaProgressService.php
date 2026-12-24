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
     * 日次リセットが必要かチェックし、必要ならリセット
     *
     * @param  GachaProgress  $gachaProgress
     * @return GachaProgress
     */
    public function checkAndResetDaily(GachaProgress $gachaProgress): GachaProgress
    {
        $dailyResetAt = $gachaProgress->getDailyResetAt();
        // ゲーム内日付の開始時刻（DAY_START_TIME。既定は UTC 0 時）。ログインボーナスと同じ区切りで判定する
        $gameDayStart = ClockUtility::calcGameDayStart()->format('Y-m-d H:i:s');

        // daily_reset_at がいまのゲーム内日付の開始より前ならリセット
        if ($dailyResetAt === null || $dailyResetAt < $gameDayStart) {
            $gachaProgress->setDailyDrawCount(0);
            $gachaProgress->setDailyResetAt(ClockUtility::nowToString());
        }

        return $gachaProgress;
    }

    /**
     * ガチャ実行後に進行状況を更新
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
