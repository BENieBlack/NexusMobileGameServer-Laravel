<?php

namespace App\Domain\Auth\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Auth\Responses\TransferByCodeResponse;
use App\Domain\Auth\Services\AccountTransferService;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Repositories\System\SysPlayerTransferCodeRepository;
use Nexus\Core\Utilities\ClockUtility;

/**
 * TransferByCodeUseCase
 *
 * 新端末で引き継ぎコードとパスワードを入力し、アカウントを引き継ぐ。
 * 使った引き継ぎコードは削除する
 */
class TransferByCodeUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly SysPlayerTransferCodeRepository $sysPlayerTransferCodeRepository,
        private readonly AccountTransferService $accountTransferService,
    ) {}

    /**
     * @param  array<string, mixed>  $deviceInfo
     *
     * @throws GameException コードが無い・パスワードが違う・期限切れ・ロック中の場合
     */
    public function handle(string $transferCode, string $password, string $deviceId, array $deviceInfo): TransferByCodeResponse
    {
        $transferCode = strtoupper($transferCode);

        // パスワードの照合は約 350 ms かかる。全接続の BEGIN を開いたまま待たないよう、トランザクションの前に済ませる。
        // 照合した相手のハッシュ（$checkedHash）を覚えておき、トランザクションの中で読み直した行と同じときだけ結果を使う
        [$checkedHash, $passwordMatches] = $this->verifyBeforeTransaction($transferCode, $password);

        $result = $this->executeWithTransaction(function () use ($transferCode, $deviceId, $deviceInfo, $checkedHash, $passwordMatches) {
            // 同じコードの同時使用を防ぐため、行を FOR UPDATE で読み直す（トランザクション前の読みはロックしない）
            $sysPlayerTransferCode = $this->sysPlayerTransferCodeRepository->selectByTransferCodeForUpdate($transferCode);

            if ($sysPlayerTransferCode === null) {
                throw new GameException(GameErrorCode::TRANSFER_CODE_INVALID, 'Transfer code or password is invalid');
            }

            if (ClockUtility::isFuture($sysPlayerTransferCode->getLockedUntil())) {
                throw new GameException(
                    GameErrorCode::TRANSFER_CODE_LOCKED,
                    "Transfer code is locked until {$sysPlayerTransferCode->getLockedUntil()}"
                );
            }

            if (ClockUtility::isPast($sysPlayerTransferCode->getExpiresAt())) {
                throw new GameException(GameErrorCode::TRANSFER_CODE_EXPIRED, 'Transfer code has expired');
            }

            // 照合した後に、コードが発行し直された・ロックや期限の状態が変わったときは、照合の結果を使わず無効にする
            if ($checkedHash === null || $sysPlayerTransferCode->getPasswordHash() !== $checkedHash) {
                return null;
            }

            if (! $passwordMatches) {
                // 間違えた回数は残したいので、例外で巻き戻さずにコミットしてから知らせる
                $this->sysPlayerTransferCodeRepository->recordFailure(
                    $sysPlayerTransferCode,
                    (int) config('account_transfer.transfer_code.max_failed_attempts'),
                    ClockUtility::now()
                        ->addMinutes((int) config('account_transfer.transfer_code.lock_minutes'))
                        ->format('Y-m-d H:i:s'),
                );

                return null;
            }

            $this->sysPlayerTransferCodeRepository->deleteTransferCode($sysPlayerTransferCode);

            $accountTransferResult = $this->accountTransferService->transfer(
                $sysPlayerTransferCode->getSysPlayerId(),
                $deviceId,
                $deviceInfo,
            );

            // レスポンスにトークンIDを含めるため、採番を確定させる
            $this->flushQueue();

            return $accountTransferResult;
        });

        if ($result === null) {
            throw new GameException(GameErrorCode::TRANSFER_CODE_INVALID, 'Transfer code or password is invalid');
        }

        return TransferByCodeResponse::from($result);
    }

    /**
     * トランザクションの前に、コードの有無・ロック・期限を見て、照合できるときだけパスワードを照合する
     *
     * @return array{0: string|null, 1: bool} 照合した相手のハッシュ（照合しなかったときは null）、一致したか
     */
    private function verifyBeforeTransaction(string $transferCode, string $password): array
    {
        $sysPlayerTransferCode = $this->sysPlayerTransferCodeRepository->selectByTransferCode($transferCode);

        if ($sysPlayerTransferCode === null
            || ClockUtility::isFuture($sysPlayerTransferCode->getLockedUntil())
            || ClockUtility::isPast($sysPlayerTransferCode->getExpiresAt())) {
            // ここでは照合しない。トランザクションの中で読み直して、同じ判定（無い・ロック中・期限切れ）を返す
            return [null, false];
        }

        $hash = $sysPlayerTransferCode->getPasswordHash();

        return [$hash, $this->verifyPassword($password, $hash)];
    }

    /**
     * パスワードを照合する（重い処理。トランザクションの外で呼ぶ）
     */
    protected function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }
}
