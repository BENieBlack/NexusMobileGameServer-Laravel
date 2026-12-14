<?php

namespace App\Domain\Mailbox\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Mailbox\Responses\OpenResponse;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Repositories\Shard\TrxMailboxRepository;

/**
 * OpenUseCase
 *
 * メール既読処理
 */
class OpenUseCase extends _BaseUseCase
{
    public function __construct(
        private TrxMailboxRepository $trxMailboxRepository,
    ) {}

    /**
     * メールを既読にする
     *
     * @throws GameException
     */
    public function handle(int $sysPlayerId, int $trxMailboxId): OpenResponse
    {
        $this->executeWithTransaction(function () use ($sysPlayerId, $trxMailboxId) {
            // メールボックス取得
            // バッチ（player.lock の外）との競合を避けるため FOR UPDATE で読む
            $trxMailbox = $this->trxMailboxRepository->selectByIdForUpdate($trxMailboxId, $sysPlayerId);

            // 論理削除済みは存在しない扱い（C2）
            if ($trxMailbox === null || $trxMailbox->getSysPlayerId() !== $sysPlayerId || $trxMailbox->getIsDelete()) {
                throw new GameException(GameErrorCode::MAILBOX_NOT_FOUND, 'Mailbox not found');
            }

            // 既に開封済みの場合は何もしない（冪等性）
            if ($trxMailbox->getIsOpened()) {
                return;
            }

            // 既読にする
            $this->trxMailboxRepository->markAsOpened($trxMailbox);
        });

        return new OpenResponse(trxMailboxId: $trxMailboxId, isOpened: true);
    }
}
