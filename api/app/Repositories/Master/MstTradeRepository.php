<?php

namespace App\Repositories\Master;

use App\Models\Master\MstTrade;

/**
 * MstTradeRepository
 *
 * @extends _BaseMstRepository<MstTrade>
 */
class MstTradeRepository extends _BaseMstRepository
{
    protected string $modelClass = MstTrade::class;
}
