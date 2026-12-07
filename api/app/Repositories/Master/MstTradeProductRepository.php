<?php

namespace App\Repositories\Master;

use App\Models\Master\MstTradeProduct;

/**
 * MstTradeProductRepository
 *
 * @extends _BaseMstRepository<MstTradeProduct>
 */
class MstTradeProductRepository extends _BaseMstRepository
{
    protected string $modelClass = MstTradeProduct::class;
}
