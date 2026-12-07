<?php

namespace App\Repositories\Master;

use App\Models\Master\MstEventContent;

/**
 * MstEventContentRepository
 *
 * @extends _BaseMstRepository<MstEventContent>
 */
class MstEventContentRepository extends _BaseMstRepository
{
    protected string $modelClass = MstEventContent::class;
}
