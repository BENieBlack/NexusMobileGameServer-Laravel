<?php

namespace App\Domain\InAppPurchase\Services;

use App\Domain\InAppPurchase\Constants\InAppPurchaseConst;
use App\Domain\Item\Contracts\ItemInventoryInterface;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstInAppPurchase;
use App\Repositories\Shard\TrxEquipmentRepository;
use App\Repositories\Shard\TrxInAppPurchaseRepository;
use App\Repositories\Shard\TrxUnitRepository;

/**
 * InAppPurchasePackService
 *
 * Pack商品購入時のトランザクション処理を担当するサービス
 * Pack商品はダイヤモンド、アイテム、ユニットを含むことができる
 */
class InAppPurchasePackService
{
    public function __construct(
        private readonly ItemInventoryInterface $itemInventory,
        private readonly TrxUnitRepository $trxUnitRepository,
        private readonly TrxEquipmentRepository $trxEquipmentRepository,
        private readonly InAppPurchaseValidationService $validationService,
        private readonly InAppPurchaseHistoryService $purchaseHistoryService,
        private readonly TrxInAppPurchaseRepository $trxInAppPurchaseRepository,
    ) {}

    /**
     * Pack購入処理
     *
     * @param  int  $sysPlayerId  プレイヤーID
     * @param  MstInAppPurchase  $mstInAppPurchase  商品マスター
     * @param  string  $platform  プラットフォーム（Apple, Google）
     * @param  string  $billingPlatform  決済プラットフォーム（AppStore, GooglePlay等）
     * @param  string  $transactionId  プラットフォーム固有のトランザクションID
     * @return array{contents: array<int, array<string, mixed>>}
     */
    public function purchasePack(
        int $sysPlayerId,
        MstInAppPurchase $mstInAppPurchase,
        string $platform,
        string $billingPlatform,
        string $transactionId
    ): array {
        // 1. 購入履歴を取得
        $trxInAppPurchase = $this->trxInAppPurchaseRepository->selectByBillingPlatformAndMstInAppPurchaseId(
            $billingPlatform,
            $mstInAppPurchase->getId()
        );

        // 2. 購入制限チェック
        $this->validationService->validatePurchaseLimit($mstInAppPurchase, $trxInAppPurchase, $billingPlatform);

        // 3. Pack商品のコンテンツを取得
        $contentCollection = $mstInAppPurchase->contents;
        $grantedContentArray = [];

        // 未知の種類は黙って無視せず、何も付与する前に止める
        foreach ($contentCollection as $content) {
            if (! InAppPurchaseConst::isValidContentType($content->getContentType())) {
                throw new GameException(
                    GameErrorCode::INVALID_RESOURCE_TYPE,
                    "Unsupported pack content type: {$content->getContentType()}"
                );
            }
        }

        // 4. 各コンテンツを付与
        foreach ($contentCollection as $content) {
            switch ($content->getContentType()) {
                case InAppPurchaseConst::CONTENT_TYPE_ITEM:
                    // アイテムを付与（無償ダイヤも item + free_diamond として同じ経路で trx_item に加算される）
                    $this->itemInventory->addItem($sysPlayerId, $content->getContentMstId(), $content->getTotalQuantity());
                    $grantedContentArray[] = [
                        'type' => 'item',
                        'mst_item_id' => $content->getContentMstId(),
                        'amount' => $content->getTotalQuantity(),
                    ];
                    break;

                case InAppPurchaseConst::CONTENT_TYPE_UNIT:
                    // ユニットを付与
                    // trx_unit.id はフラッシュまで採番されないので応答には載せない。
                    // アイテムと同じく、何がいくつ付いたかはマスターIDと個数で表す
                    $option = $content->getContentOption() ?? [];
                    $this->grantUnit($sysPlayerId, $content->getContentMstId(), $content->getTotalQuantity(), $option['grade'] ?? null, $option['level'] ?? null);
                    $grantedContentArray[] = [
                        'type' => 'unit',
                        'mst_unit_id' => $content->getContentMstId(),
                        'amount' => $content->getTotalQuantity(),
                    ];
                    break;

                case InAppPurchaseConst::CONTENT_TYPE_EQUIPMENT:
                    // 装備を付与（ユニットと同じく、重複は変換せずに個数ぶん作る）
                    $option = $content->getContentOption() ?? [];
                    $this->grantEquipment($sysPlayerId, $content->getContentMstId(), $content->getTotalQuantity(), $option['level'] ?? null, $option['grade'] ?? null);
                    $grantedContentArray[] = [
                        'type' => 'equipment',
                        'mst_equipment_id' => $content->getContentMstId(),
                        'amount' => $content->getTotalQuantity(),
                    ];
                    break;
            }
        }

        // 5. 購入履歴を更新
        $this->purchaseHistoryService->updateOrCreatePurchaseHistory(
            $sysPlayerId,
            $billingPlatform,
            $mstInAppPurchase,
            $trxInAppPurchase,
            $transactionId
        );

        return [
            'contents' => $grantedContentArray,
        ];
    }

    /**
     * ユニットを付与
     *
     * 組み立てはRepositoryに任せる。ここで new TrxUnit() を書くと、
     * grade の初期値や level_exp の列名を取りこぼす。
     *
     * @param  int  $sysPlayerId  プレイヤーID
     * @param  string  $mstUnitId  ユニットマスターID
     * @param  int  $count  付与数
     */
    private function grantUnit(int $sysPlayerId, string $mstUnitId, int $count = 1, ?int $grade = null, ?int $level = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->trxUnitRepository->insertUnitForPlayer($sysPlayerId, $mstUnitId, $grade, $level);
        }
    }

    /**
     * 装備を付与
     *
     * @param  int  $sysPlayerId  プレイヤーID
     * @param  string  $mstEquipmentId  装備マスターID
     * @param  int  $count  付与数
     */
    private function grantEquipment(int $sysPlayerId, string $mstEquipmentId, int $count = 1, ?int $level = null, ?int $grade = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->trxEquipmentRepository->insertEquipmentForPlayer($sysPlayerId, $mstEquipmentId, $level, $grade);
        }
    }
}
