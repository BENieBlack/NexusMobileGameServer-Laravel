<?php

namespace App\Domain\Gacha\Services;

use App\Domain\Gacha\Contracts\GachaLoginInterface;
use App\Models\Master\MstGacha;
use App\Models\Shard\TrxGacha;
use App\Repositories\Master\MstGachaRepository;
use App\Repositories\Shard\TrxGachaRepository;
use Nexus\Core\Utilities\ClockUtility;
use NexusGacha\Services\GachaProgressService;

/**
 * GachaLoginService
 *
 * login でのガチャの扱い（日次リセットの永続化と、応答の trx_gacha_list・daily_reset_at）
 *
 * 日次の判定は draw と同じ GachaProgressService::needsDailyReset、
 * 開催中の判定は draw の検証と同じ GachaValidationService::isAvailable を使う。
 */
class GachaLoginService implements GachaLoginInterface
{
    public function __construct(
        private readonly TrxGachaRepository $trxGachaRepository,
        private readonly MstGachaRepository $mstGachaRepository,
        private readonly GachaProgressService $progressService,
        private readonly GachaValidationService $validationService,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function resetDailyDrawCounts(): void
    {
        $gameDayStart = ClockUtility::calcGameDayStart()->format('Y-m-d H:i:s');

        /** @var TrxGacha $trxGacha */
        foreach ($this->trxGachaRepository->queryOrMemory() as $trxGacha) {
            if (! $this->progressService->needsDailyReset($trxGacha->getDailyResetAt())) {
                continue;
            }

            $trxGacha->setDailyDrawCount(0);
            $trxGacha->setDailyResetAt($gameDayStart);
            $this->trxGachaRepository->setModel($trxGacha);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function findTrxGachaList(): array
    {
        $rowsByGachaId = [];
        /** @var TrxGacha $trxGacha */
        foreach ($this->trxGachaRepository->queryOrMemory() as $trxGacha) {
            $rowsByGachaId[$trxGacha->getMstGachaId()] = $trxGacha;
        }

        $list = [];
        /** @var MstGacha $mstGacha */
        foreach ($this->mstGachaRepository->queryOrMemory() as $mstGacha) {
            if (! $this->validationService->isAvailable($mstGacha)) {
                continue;
            }

            $mstGachaId = (string) $mstGacha->getKey();
            $row = $rowsByGachaId[$mstGachaId] ?? null;

            $list[] = [
                'mst_gacha_id' => $mstGachaId,
                'current_step' => $row?->getCurrentStep() ?? 1,
                'daily_draw_count' => $row?->getDailyDrawCount() ?? 0,
                'total_draw_count' => $row?->getTotalDrawCount() ?? 0,
                'is_delete' => $row !== null && $row->getIsDelete(),
            ];
        }

        usort($list, fn (array $a, array $b) => strcmp($a['mst_gacha_id'], $b['mst_gacha_id']));

        return $list;
    }

    /**
     * {@inheritDoc}
     *
     * 行が複数あるときは、いちばん新しい値を返す（draw は now、login は区切りを書くので値が揃わないことがある）
     */
    public function findDailyResetAt(): string
    {
        $latest = null;
        /** @var TrxGacha $trxGacha */
        foreach ($this->trxGachaRepository->queryOrMemory() as $trxGacha) {
            $resetAt = $trxGacha->getDailyResetAt();
            if ($resetAt !== null && ($latest === null || $resetAt > $latest)) {
                $latest = $resetAt;
            }
        }

        return $latest !== null
            ? ClockUtility::parse($latest)->toIso8601String()
            : ClockUtility::calcGameDayStart()->toIso8601String();
    }
}
