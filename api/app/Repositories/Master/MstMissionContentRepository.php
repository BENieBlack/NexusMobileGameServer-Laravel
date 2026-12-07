<?php

namespace App\Repositories\Master;

use App\Models\Master\MstMissionContent;

/**
 * MstMissionContentRepository
 *
 * @extends _BaseMstRepository<MstMissionContent>
 */
class MstMissionContentRepository extends _BaseMstRepository
{
    protected string $modelClass = MstMissionContent::class;
}
