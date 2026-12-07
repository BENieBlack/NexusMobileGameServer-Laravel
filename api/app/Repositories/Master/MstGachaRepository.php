<?php

namespace App\Repositories\Master;

use App\Models\Master\MstGacha;

/**
 * MstGachaRepository
 *
 * @extends _BaseMstRepository<MstGacha>
 */
class MstGachaRepository extends _BaseMstRepository
{
    protected string $modelClass = MstGacha::class;
}
