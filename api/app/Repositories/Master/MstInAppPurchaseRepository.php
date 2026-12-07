<?php

namespace App\Repositories\Master;

use App\Models\Master\MstInAppPurchase;
use Nexus\Core\Support\CustomCollection;

/**
 * MstInAppPurchaseRepository
 *
 * アプリ内課金商品マスターのRepository
 *
 * @extends _BaseMstRepository<MstInAppPurchase>
 */
class MstInAppPurchaseRepository extends _BaseMstRepository
{
    protected string $modelClass = MstInAppPurchase::class;

    /**
     * 有効な商品を全て取得
     *
     * @return CustomCollection<int, MstInAppPurchase>
     */
    public function selectAllActive(): CustomCollection
    {
        return $this->queryOrMemory()
            ->where('is_active', true)
            ->sortByDesc('sort_desc')
            ->values();
    }

    /**
     * タイプで絞り込んで有効な商品を取得
     *
     * @param  string  $type  商品タイプ (Diamond, Pack, Pass)
     * @return CustomCollection<int, MstInAppPurchase>
     */
    public function selectAllActiveByType(string $type): CustomCollection
    {
        return $this->queryOrMemory()
            ->where('type', $type)
            ->where('is_active', true)
            ->sortByDesc('sort_desc')
            ->values();
    }

    /**
     * IDで商品を取得（リレーション付き）
     */
    public function selectByIdWithRelations(string $mstInAppPurchaseId): ?MstInAppPurchase
    {
        $product = $this->selectById($mstInAppPurchaseId);

        if ($product === null) {
            return null;
        }

        // リレーションをロード（contents, effects）
        $product->load(['contents', 'effects']);

        return $product;
    }

    /**
     * IDとアクティブ状態で商品を取得
     */
    public function selectActiveById(string $mstInAppPurchaseId): ?MstInAppPurchase
    {
        return $this->queryOrMemory()
            ->where('is_active', true)
            // 厳密比較（firstWhere の緩い比較だと '1e3' と '1000' が同じ id になる）
            ->first(fn (MstInAppPurchase $product): bool => $product->getId() === $mstInAppPurchaseId);
    }
}
