<?php

namespace App\Repositories\Master;

use App\Models\Master\MstTradeProductContent;

/**
 * MstTradeProductContentRepository
 *
 * @extends _BaseMstRepository<MstTradeProductContent>
 */
class MstTradeProductContentRepository extends _BaseMstRepository
{
    protected string $modelClass = MstTradeProductContent::class;
}
