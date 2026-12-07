<?php

namespace App\Repositories\Master;

use App\Models\Master\MstEvent;

/**
 * MstEventRepository
 *
 * @extends _BaseMstRepository<MstEvent>
 */
class MstEventRepository extends _BaseMstRepository
{
    protected string $modelClass = MstEvent::class;
}
