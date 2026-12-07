<?php

namespace App\Repositories\Master;

use App\Models\Master\MstTagContent;

/**
 * MstTagContentRepository
 *
 * @extends _BaseMstRepository<MstTagContent>
 */
class MstTagContentRepository extends _BaseMstRepository
{
    protected string $modelClass = MstTagContent::class;
}
