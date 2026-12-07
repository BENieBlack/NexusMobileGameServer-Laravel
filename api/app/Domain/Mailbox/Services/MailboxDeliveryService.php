<?php

namespace App\Domain\Mailbox\Services;

use App\Domain\Mailbox\Constants\ContentType;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstMailboxContent;
use Nexus\Core\Resource\DataTransferObjects\Resource;
use Nexus\Core\ResourceDelivery\DataTransferObjects\ResourceDeliveryContent;
use Nexus\Core\ResourceDelivery\DataTransferObjects\ResourceDeliveryPolicy;
use Nexus\Core\ResourceDelivery\DataTransferObjects\ResourceDeliverySummary;
use Nexus\Core\ResourceDelivery\Services\ResourceDeliveryService;

/**
 * MailboxDeliveryService
 *
 * メールの添付を付与するときの共通処理（receive / receive_all で共用）
 *
 * - 添付を配送用のリソースへ変換する（付与量 0 の添付は対象から除く）
 * - 付与し、ハンドラの例外・取りこぼしを 1 件でも検知したら INTERNAL_ERROR にする（C3）
 * - 受け取れないメール（ハンドラが無い種別・未知の種別を含む）を判定する（一括受け取りの対象から外す。D10）
 */
class MailboxDeliveryService
{
    public function __construct(
        private ResourceDeliveryService $resourceDeliveryService,
    ) {}

    /**
     * 添付がすべて受け取れるかを返す（仮置き（人の確認待ち）の判定。設計 api.md 6.4）
     *
     * 受け取れない = 次のどちらかを含む。
     * - 未知の種別（ContentType にない。toResources が MASTER_DATA_NOT_FOUND を投げる種別）
     * - 配送のハンドラが無い種別（custom など。配送の仕組みに登録されたハンドラから取る）
     * 付与量 0 の添付は付与の対象外なので、ハンドラの有無は見ない（未知の種別だけは量に関わらず対象外）。
     *
     * @param  iterable<MstMailboxContent>  $contentCollection
     */
    public function canReceive(iterable $contentCollection): bool
    {
        $supportedTypes = $this->resourceDeliveryService->supportedTypes();

        foreach ($contentCollection as $content) {
            $contentType = ContentType::fromString($content->getContentType());

            if ($contentType === null) {
                return false;
            }

            if ($content->getTotalQuantity() <= 0) {
                continue;
            }

            if (! in_array($contentType->toResourceType()->value, $supportedTypes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 添付を配送用のリソースへ変換する
     *
     * 種別はパスカルケースで入っているため、小文字化ではなく
     * ContentType 経由で写す（PaidDiamond → paid_diamond）。
     * 付与量は content_quantity × amount。付与量 0 の添付は付与の対象に含めない。
     *
     * @param  iterable<MstMailboxContent>  $contentCollection
     * @return array<int, resource>
     *
     * @throws GameException
     */
    public function toResources(iterable $contentCollection): array
    {
        $resources = [];

        foreach ($contentCollection as $content) {
            $contentType = ContentType::fromString($content->getContentType());

            if ($contentType === null) {
                throw new GameException(
                    GameErrorCode::MASTER_DATA_NOT_FOUND,
                    "Unknown mailbox content type: {$content->getContentType()}"
                );
            }

            // 数量 0 は配送の入口で黙って捨てられるため、ここで除く
            if ($content->getTotalQuantity() <= 0) {
                continue;
            }

            $resources[] = new Resource(
                type: $contentType->toResourceType(),
                id: $content->getContentMstId(),
                amount: $content->getTotalQuantity(),
            );
        }

        return $resources;
    }

    /**
     * リソースを付与する。失敗が 1 件でもあれば INTERNAL_ERROR を投げる
     *
     * 照合は件数ではなく unique_id で行う。控えた unique_id が集計に載っていなければ
     * （ハンドラが無い種別など）失敗とし、連鎖で増えた内容は照合の対象にしない。
     * ハンドラの例外はポリシーのフラグで呼び出し元へ投げ直される。
     *
     * @param  array<int, resource>  $resources
     *
     * @throws GameException
     */
    public function deliver(int $sysPlayerId, array $resources, string $errorMessage): ResourceDeliverySummary
    {
        $contents = array_map(
            fn (Resource $resource) => ResourceDeliveryContent::fromResource($resource),
            $resources
        );
        $expectedUniqueIds = array_map(fn (ResourceDeliveryContent $content) => $content->getUniqueId(), $contents);

        $this->resourceDeliveryService->addContents($contents);

        try {
            $summary = $this->resourceDeliveryService->deliver(
                $sysPlayerId,
                ResourceDeliveryPolicy::createRethrowHandlerExceptionPolicy(),
            );
        } catch (GameException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // ハンドラの例外は握りつぶさず、業務エラーの INTERNAL_ERROR にする（ロールバックされる）
            throw new GameException(GameErrorCode::INTERNAL_ERROR, $errorMessage);
        }

        $deliveredUniqueIds = $summary->getContents()
            ->map(fn (ResourceDeliveryContent $content) => $content->getUniqueId())
            ->values()
            ->all();

        if (count(array_diff($expectedUniqueIds, $deliveredUniqueIds)) > 0) {
            throw new GameException(GameErrorCode::INTERNAL_ERROR, $errorMessage);
        }

        return $summary;
    }
}
