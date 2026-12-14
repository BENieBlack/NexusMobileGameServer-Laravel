<?php

namespace App\Domain\Mailbox\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Mailbox\Responses\ReceiveResponse;
use App\Domain\Mailbox\Services\MailboxDeliveryService;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Repositories\Shard\TrxMailboxRepository;
use Nexus\Core\Support\CustomCollection;

/**
 * ReceiveUseCase
 *
 * 添付配布物受取処理
 */
class ReceiveUseCase extends _BaseUseCase
{
    public function __construct(
        private TrxMailboxRepository $trxMailboxRepository,
        private MailboxDeliveryService $mailboxDeliveryService,
    ) {}

    /**
     * 添付配布物を受け取る
     *
     * @throws GameException
     */
    public function handle(int $sysPlayerId, int $trxMailboxId): ReceiveResponse
    {
        return $this->executeWithTransaction(function () use ($sysPlayerId, $trxMailboxId) {
            // メールボックス取得（バッチ・同時実行との競合を避けるため FOR UPDATE で読む）
            $trxMailbox = $this->trxMailboxRepository->selectByIdForUpdate($trxMailboxId, $sysPlayerId);

            // 存在しない・他人・論理削除済みは区別せず NOT_FOUND（C2）
            if ($trxMailbox === null || $trxMailbox->getSysPlayerId() !== $sysPlayerId || $trxMailbox->getIsDelete()) {
                throw new GameException(GameErrorCode::MAILBOX_NOT_FOUND, 'Mailbox not found');
            }

            // 既に受取済みの場合
            if ($trxMailbox->getIsReceived()) {
                throw new GameException(GameErrorCode::MAILBOX_ALREADY_RECEIVED, 'Mailbox already received');
            }

            // 期限切れ（C1。判定は一覧・一括・バッチと同じ isExpired()）
            if ($trxMailbox->isExpired()) {
                throw new GameException(GameErrorCode::MAILBOX_EXPIRED, 'Mailbox expired');
            }

            // マスターデータから添付物を取得
            $mstMailbox = $trxMailbox->mstMailbox;
            $contentCollection = $mstMailbox->contentCollection ?? new CustomCollection;

            // Resource配列に変換（付与量 0 の添付は除く）
            $resources = $this->mailboxDeliveryService->toResources($contentCollection);

            // 配送処理。失敗が 1 件でもあれば INTERNAL_ERROR（全体ロールバック）
            if (count($resources) > 0) {
                $this->mailboxDeliveryService->deliver(
                    $sysPlayerId,
                    $resources,
                    'Failed to deliver mailbox content(s)'
                );
            }

            // 受取済みにする
            $this->trxMailboxRepository->markAsReceived($trxMailbox);

            return new ReceiveResponse($trxMailbox->getId(), true, $resources);
        });
    }
}
