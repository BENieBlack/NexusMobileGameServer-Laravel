<?php

namespace App\Domain\Gacha\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Gacha\Responses\DrawResponse;
use App\Domain\Gacha\Services\GachaCostService;
use App\Domain\Gacha\Services\GachaDrawErrorService;
use App\Domain\Gacha\Services\GachaValidationService;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstGachaCost;
use App\Repositories\Master\MstGachaStepRepository;
use App\Repositories\Shard\LogGachaDrawRepository;
use App\Repositories\Shard\TrxGachaRepository;
use App\Repositories\System\SysPlayerRepository;
use App\Traits\RequiresAuthenticationTrait;
use Illuminate\Support\Str;
use Nexus\Core\Utilities\ClockUtility;
use NexusGacha\Exceptions\GachaDrawException;
use NexusGacha\Services\GachaDrawService;
use NexusGacha\Services\GachaPrizeService;
use NexusGacha\Services\GachaProgressService;
use NexusGacha\ValueObjects\GachaPrize;

/**
 * DrawUseCase
 *
 * ガチャを実行するユースケース
 */
class DrawUseCase extends _BaseUseCase
{
    use RequiresAuthenticationTrait;

    public function __construct(
        private readonly GachaValidationService $validationService,
        private readonly GachaProgressService $progressService,
        private readonly GachaCostService $costService,
        private readonly GachaDrawService $drawService,
        private readonly GachaPrizeService $prizeService,
        private readonly MstGachaStepRepository $stepRepository,
        private readonly LogGachaDrawRepository $logGachaDrawRepository,
        private readonly TrxGachaRepository $trxGachaRepository,
        private readonly SysPlayerRepository $sysPlayerRepository,
        private readonly GachaDrawErrorService $drawErrorService,
    ) {}

    /**
     * ガチャ実行
     *
     * @param  string|null  $uniqueRequestId  履歴をリクエスト単位で追うためのID（X-Unique-Request-Identifier）。無ければ振る
     *
     * @throws \Exception
     */
    public function handle(
        int $sysPlayerId,
        string $mstGachaId,
        int $drawCount,
        ?string $selectedCandidateId = null,
        ?string $uniqueRequestId = null,
    ): DrawResponse {
        $uniqueRequestId ??= (string) Str::uuid();

        // 1. バリデーション
        $mstGacha = $this->validationService->validateGachaMaster($mstGachaId);
        $this->validationService->validateGachaPeriod($mstGacha);
        $cost = $this->validationService->validateGachaCost($mstGachaId, $drawCount);
        $this->validateDayNotChanged($sysPlayerId);

        return $this->executeWithTransaction(function () use (
            $sysPlayerId,
            $mstGachaId,
            $drawCount,
            $selectedCandidateId,
            $mstGacha,
            $cost,
            $uniqueRequestId
        ) {
            // 2. 進行状況取得とリセットチェック
            $progress = $this->progressService->findOrInsertProgress($sysPlayerId, $mstGachaId);
            $progress = $this->progressService->checkAndResetDaily($progress);

            // 3. 日次制限チェック
            $this->validationService->validateDailyLimit($mstGacha, $progress->getDailyDrawCount(), $drawCount);

            // 4. コスト消費
            $this->costService->consumeCost($sysPlayerId, $cost);

            // 5. ガチャ抽選
            $currentStep = $progress->getCurrentStep();
            try {
                $prizeDtos = $this->drawService->draw(
                    $mstGachaId,
                    $drawCount,
                    $mstGacha->getHasStepUp(),
                    $currentStep,
                    $selectedCandidateId
                );
            } catch (GachaDrawException $e) {
                throw $this->drawErrorService->convert($e);
            }

            // 6. 景品付与
            $this->prizeService->grantPrizes($sysPlayerId, $prizeDtos);

            // 履歴と結果は配列で扱うため、ここで変換する
            $prizes = array_map(fn (GachaPrize $prize) => $prize->toArray(), $prizeDtos);

            // 7. 次のステップを計算
            $nextStep = $this->calculateNextStep($mstGachaId, $currentStep, $mstGacha->getHasStepUp());

            // 8. 進行状況更新（日次・累計の加算はここだけ。以降は更新後の値をそのまま使う）
            $this->progressService->updateProgress($progress, $drawCount, $nextStep);

            // 9. 履歴保存
            $this->persistHistory($sysPlayerId, $mstGachaId, $drawCount, $cost, $prizes, $uniqueRequestId);

            // 10. 結果生成
            $nextStepInfo = null;
            if ($nextStep && $mstGacha->getHasStepUp()) {
                $nextStepMaster = $this->stepRepository->selectByGachaIdAndStepNumber($mstGachaId, $nextStep);
                if ($nextStepMaster) {
                    $nextStepInfo = [
                        'step_number' => $nextStep,
                        'draw_count' => $nextStepMaster->getDrawCount(),
                    ];
                }
            }

            $trxGacha = $this->trxGachaRepository->selectByPlayerAndGacha($sysPlayerId, $mstGachaId);

            return new DrawResponse(
                prizes: $prizes,
                currentStep: $nextStep ?? $currentStep,
                // 加算は updateProgress の 1 か所だけ。応答は加算後の値をそのまま返す（設計 C7）
                dailyDrawCount: $progress->getDailyDrawCount(),
                totalDrawCount: $progress->getTotalDrawCount(),
                hasNextStep: $nextStepInfo !== null,
                nextStepInfo: $nextStepInfo,
                trxGacha: $trxGacha?->toResponseArray() ?? throw new \LogicException('draw の直後に trx_gacha の行が無い'),
            );
        });
    }

    /**
     * 日跨ぎの判定（BEGIN の前。書き込みはしない）
     *
     * sys_player.last_login_at が今日の区切り（calcGameDayStart()）より前なら DAY_CHANGED を投げる。
     * last_login_at が無い（null）ときは判定しない。
     *
     * @throws GameException
     */
    private function validateDayNotChanged(int $sysPlayerId): void
    {
        $lastLoginAt = $this->sysPlayerRepository->selectById($sysPlayerId)?->getLastLoginAt();
        if ($lastLoginAt === null) {
            return;
        }

        $gameDayStart = ClockUtility::calcGameDayStart()->format('Y-m-d H:i:s');
        if ($lastLoginAt < $gameDayStart) {
            throw new GameException(
                GameErrorCode::DAY_CHANGED,
                'The day has changed since the last login. Please log in again.'
            );
        }
    }

    /**
     * 次のステップを計算
     */
    private function calculateNextStep(string $mstGachaId, int $currentStep, bool $hasStepUp): ?int
    {
        if (! $hasStepUp) {
            return null;
        }

        // 次のステップが存在するかチェック
        $nextStepNumber = $currentStep + 1;
        $nextStep = $this->stepRepository->selectByGachaIdAndStepNumber($mstGachaId, $nextStepNumber);

        if ($nextStep) {
            return $nextStepNumber;
        }

        // 次のステップがない場合、ループするステップを探す
        $steps = $this->stepRepository->selectListByGachaId($mstGachaId);
        $loopStep = $steps->firstWhere('is_loop_start', true);

        if ($loopStep) {
            return $loopStep->getStepNumber();
        }

        // ループもない場合は現在のステップを維持
        return $currentStep;
    }

    /**
     * ガチャ履歴を保存
     *
     * @param  MstGachaCost  $mstGachaCost
     * @param  array<int, array<string, mixed>>  $prizes
     */
    private function persistHistory(int $sysPlayerId, string $mstGachaId, int $drawCount, MstGachaCost $mstGachaCost, array $prizes, string $uniqueRequestId): void
    {
        // log_action_gacha_draw への書き込みは Log の Repository に任せる（Trx 接頭辞の Repository から log へ書かない）
        $this->logGachaDrawRepository->insertDrawLog(
            uniqueRequestId: $uniqueRequestId,
            sysPlayerId: $sysPlayerId,
            mstGachaId: $mstGachaId,
            drawCount: $drawCount,
            costType: $mstGachaCost->getCostType(),
            costMstId: $mstGachaCost->getCostMstId(),
            costAmount: $mstGachaCost->getCostAmount(),
            prizes: $prizes,
        );
    }
}
