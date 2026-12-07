<?php

namespace App\Repositories\Master;

use App\Models\Master\MstUnit;

/**
 * MstUnitRepository
 *
 * @extends _BaseMstRepository<MstUnit>
 */
class MstUnitRepository extends _BaseMstRepository
{
    protected string $modelClass = MstUnit::class;
}
