<?php

namespace App\Repositories\Master;

use App\Models\Master\MstGachaCost;

/**
 * MstGachaCostRepository
 *
 * @extends _BaseMstRepository<MstGachaCost>
 */
class MstGachaCostRepository extends _BaseMstRepository
{
    protected string $modelClass = MstGachaCost::class;

    /**
     * ガチャIDと実行回数でコスト情報を取得
     */
    public function selectByGachaIdAndDrawCount(string $mstGachaId, int $drawCount): ?MstGachaCost
    {
        $models = $this->queryOrMemory();

        return $models
            ->where('mst_gacha_id', $mstGachaId)
            ->where('is_active', true)
            ->firstWhere('draw_count', $drawCount);
    }
}
