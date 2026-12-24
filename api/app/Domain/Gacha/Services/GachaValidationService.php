<?php

namespace App\Domain\Gacha\Services;

use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstGacha;
use App\Models\Master\MstGachaCost;
use App\Repositories\Master\MstGachaCostRepository;
use App\Repositories\Master\MstGachaRepository;
use Nexus\Core\Utilities\ClockUtility;
use NexusEvent\Constants\EventContentType;
use NexusEvent\Services\EventPeriodResolver;

/**
 * GachaValidationService
 *
 * ガチャのバリデーションを行うサービス
 */
class GachaValidationService
{
    private const PERIOD_BEFORE = 'before';

    private const PERIOD_OPEN = 'open';

    private const PERIOD_ENDED = 'ended';

    public function __construct(
        private readonly MstGachaRepository $mstGachaRepository,
        private readonly MstGachaCostRepository $mstGachaCostRepository,
        private readonly EventPeriodResolver $eventPeriodResolver,
    ) {}

    /**
     * ガチャマスターデータの存在と有効性を確認
     *
     * @throws GameException
     */
    public function validateGachaMaster(string $mstGachaId): MstGacha
    {
        $mstGacha = $this->mstGachaRepository->selectById($mstGachaId);

        if (! $mstGacha) {
            throw new GameException(
                GameErrorCode::GACHA_NOT_FOUND,
                "Gacha not found: {$mstGachaId}"
            );
        }

        if (! $mstGacha->getIsActive()) {
            throw new GameException(
                GameErrorCode::GACHA_INACTIVE,
                "Gacha is inactive: {$mstGachaId}"
            );
        }

        return $mstGacha;
    }

    /**
     * ガチャの開催期間を確認
     *
     * @throws GameException
     */
    public function validateGachaPeriod(MstGacha $mstGacha): void
    {
        $state = $this->resolvePeriodState($mstGacha);

        if ($state === self::PERIOD_BEFORE) {
            throw new GameException(
                GameErrorCode::GACHA_NOT_AVAILABLE,
                'Gacha has not started yet'
            );
        }

        if ($state === self::PERIOD_ENDED) {
            throw new GameException(
                GameErrorCode::GACHA_NOT_AVAILABLE,
                'Gacha has ended'
            );
        }
    }

    /**
     * 開催中か（is_active が真、かつ期間内）。draw の検証（validateGachaMaster・validateGachaPeriod）と同じ判定
     *
     * login の trx_gacha_list の対象の列挙に使う。
     */
    public function isAvailable(MstGacha $mstGacha): bool
    {
        return $mstGacha->getIsActive()
            && $this->resolvePeriodState($mstGacha) === self::PERIOD_OPEN;
    }

    /**
     * 期間の状態（開始前・開催中・終了）
     *
     * イベントに入っているガチャは、自身の期間ではなくイベントの期間（プレイ期間）で判定する。
     */
    private function resolvePeriodState(MstGacha $mstGacha): string
    {
        $eventPeriod = $this->eventPeriodResolver->resolve(EventContentType::GACHA, (string) $mstGacha->getKey());

        // 開始判定: まだ開始していない（NOW < start_at）
        $startAt = $eventPeriod?->getStartAt() ?? $mstGacha->getStartAt();
        if ($startAt && ! ClockUtility::greaterThanOrEqual($startAt)) {
            return self::PERIOD_BEFORE;
        }

        // 終了判定: すでに終了している（NOW > end_at）
        $endAt = $eventPeriod?->getEndAt() ?? $mstGacha->getEndAt();
        if ($endAt && ! ClockUtility::lessThanOrEqual($endAt)) {
            return self::PERIOD_ENDED;
        }

        return self::PERIOD_OPEN;
    }

    /**
     * 日次実行制限を確認（引いた回数で数える。10 連は 10。設計 2.4 節・Q2）
     *
     * 今日の回数に今回引く回数を足して、上限を超えるなら拒否する（残り 1 回で 10 連は拒否）。
     *
     * 回数は引いた回数で数える（10連は 10 回）。残り枠より多く引こうとすると弾く
     * （残り 1 回で 10 連は拒否、残り 10 回で 10 連は通る）。
     *
     * @throws GameException
     */
    public function validateDailyLimit(MstGacha $mstGacha, int $currentDailyCount, int $drawCount): void
    {
        $dailyLimit = $mstGacha->getDailyLimit();

        if ($dailyLimit > 0 && $currentDailyCount + $drawCount > $dailyLimit) {
            throw new GameException(
                GameErrorCode::GACHA_DAILY_LIMIT_EXCEEDED,
                "Daily gacha limit exceeded. Limit: {$dailyLimit}"
            );
        }
    }

    /**
     * ガチャコストの存在を確認
     *
     * @throws GameException
     */
    public function validateGachaCost(string $mstGachaId, int $drawCount): MstGachaCost
    {
        $cost = $this->mstGachaCostRepository->selectByGachaIdAndDrawCount($mstGachaId, $drawCount);

        if (! $cost) {
            throw new GameException(
                GameErrorCode::GACHA_COST_NOT_FOUND,
                "Gacha cost not found for draw_count: {$drawCount}"
            );
        }

        return $cost;
    }
}
