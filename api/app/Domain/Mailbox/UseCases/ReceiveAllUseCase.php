<?php

namespace App\Domain\Mailbox\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Mailbox\Constants\Category;
use App\Domain\Mailbox\Responses\ReceiveAllResponse;
use App\Domain\Mailbox\Services\MailboxDeliveryService;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Shard\TrxMailbox;
use App\Repositories\Shard\TrxMailboxRepository;
use Nexus\Core\Support\CustomCollection;

/**
 * ReceiveAllUseCase
 *
 * 複数メールの添付物一括受取処理
 */
class ReceiveAllUseCase extends _BaseUseCase
{
    public function __construct(
        private TrxMailboxRepository $trxMailboxRepository,
        private MailboxDeliveryService $mailboxDeliveryService,
    ) {}

    /**
     * 複数メールの添付物を一括で受け取る
     *
     * @param  array<int>|null  $trxMailboxIds  受取対象のメールID配列（nullの場合は全て）
     * @param  string|null  $category  カテゴリフィルタ
     *
     * @throws GameException
     */
    public function handle(
        int $sysPlayerId,
        ?array $trxMailboxIds = null,
        ?string $category = null
    ): ReceiveAllResponse {
        return $this->executeWithTransaction(function () use ($sysPlayerId, $trxMailboxIds, $category) {
            // カテゴリEnum変換
            $categoryEnum = $category !== null ? Category::fromString($category) : null;

            $skippedCount = 0;

            // 受取対象メール一覧を取得
            if ($trxMailboxIds !== null && count($trxMailboxIds) > 0) {
                $trxMailboxCollection = $this->selectByIdsForUpdate($sysPlayerId, $trxMailboxIds);
            } else {
                // 全ての未受取メールを取得（期限内の行だけなので行ロックはしない）
                $trxMailboxCollection = $this->trxMailboxRepository->selectByPlayerId(
                    $sysPlayerId,
                    $categoryEnum,
                    null,
                    false,
                    false
                )->filter(fn ($m) => ! $m->getIsReceived() && ! $m->isExpired());

                // 受け取れない種別の添付を含むメールは対象から外す（MB-U1。外した件数は skipped_count）
                $receivable = $trxMailboxCollection->filter(fn ($m) => $this->isReceivable($m));
                $skippedCount = $trxMailboxCollection->count() - $receivable->count();
                $trxMailboxCollection = $receivable;
            }

            if ($trxMailboxCollection->isEmpty()) {
                throw new GameException(GameErrorCode::MAILBOX_NOT_FOUND, 'No mailbox to receive');
            }

            // 全ての添付物を集約
            $allResources = [];
            $receivedMailboxIds = [];
            $totalMailCount = 0;

            foreach ($trxMailboxCollection as $trxMailbox) {
                // 既に受取済み・期限切れならスキップ
                if ($trxMailbox->getIsReceived() || $trxMailbox->isExpired()) {
                    $skippedCount++;

                    continue;
                }

                // ID 指定なしは対象の取得時に外し済みで、ここの判定は ID 指定向け（再判定になるが結果は同じ）。
                // 受け取れない種別を含むメールは受け取り済みにせず飛ばす
                if (! $this->isReceivable($trxMailbox)) {
                    $skippedCount++;

                    continue;
                }

                // マスターデータから添付物を取得
                $mstMailbox = $trxMailbox->mstMailbox;
                $contentCollection = $mstMailbox->contentCollection ?? new CustomCollection;

                // Resource配列に変換して集約（付与量 0 の添付は除く）
                foreach ($this->mailboxDeliveryService->toResources($contentCollection) as $resource) {
                    $allResources[] = $resource;
                }

                // 受け取るたびにその場で受取済みにする（同じ ID が残っても 2 回目は飛ばされる）。
                // 付与が失敗すれば例外でトランザクション全体がロールバックされる
                $this->trxMailboxRepository->markAsReceived($trxMailbox);
                $receivedMailboxIds[] = $trxMailbox->getId();
                $totalMailCount++;
            }

            // 配送処理。失敗が 1 件でもあれば INTERNAL_ERROR（全体ロールバック）
            $deliverySummary = null;
            if (count($allResources) > 0) {
                $deliverySummary = $this->mailboxDeliveryService->deliver(
                    $sysPlayerId,
                    $allResources,
                    'Failed to deliver mailbox contents'
                );
            }

            return new ReceiveAllResponse(
                receivedMailboxIds: $receivedMailboxIds,
                totalCount: $totalMailCount,
                skippedCount: $skippedCount,
                deliveryContents: $allResources,
                deliverySummary: $deliverySummary
            );
        });
    }

    /**
     * メールの添付がすべて受け取れるか（ハンドラが無い種別・未知の種別を含まないか）
     */
    private function isReceivable(TrxMailbox $trxMailbox): bool
    {
        $contentCollection = $trxMailbox->mstMailbox->contentCollection ?? new CustomCollection;

        return $this->mailboxDeliveryService->canReceive($contentCollection);
    }

    /**
     * 指定 ID のメールを FOR UPDATE で読む
     *
     * ID を重複排除（出現順を保つ）し、行ロックは ID の昇順で取る。
     * 返す順は重複排除後のリクエストでの出現順。
     * 存在しない・他人・論理削除済みは黙って対象から外す。
     *
     * @param  array<int>  $trxMailboxIds
     * @return CustomCollection<int, TrxMailbox>
     */
    private function selectByIdsForUpdate(int $sysPlayerId, array $trxMailboxIds): CustomCollection
    {
        $orderedIds = array_values(array_unique($trxMailboxIds));

        $lockOrder = $orderedIds;
        sort($lockOrder);

        $locked = [];
        foreach ($lockOrder as $id) {
            $locked[$id] = $this->trxMailboxRepository->selectByIdForUpdate($id, $sysPlayerId);
        }

        $result = [];
        foreach ($orderedIds as $id) {
            $trxMailbox = $locked[$id];
            if ($trxMailbox !== null && $trxMailbox->getSysPlayerId() === $sysPlayerId && ! $trxMailbox->getIsDelete()) {
                $result[] = $trxMailbox;
            }
        }

        return new CustomCollection($result);
    }
}
