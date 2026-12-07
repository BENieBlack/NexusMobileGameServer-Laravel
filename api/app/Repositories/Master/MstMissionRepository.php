<?php

namespace App\Repositories\Master;

use App\Models\Master\MstMission;

/**
 * MstMissionRepository
 *
 * @extends _BaseMstRepository<MstMission>
 */
class MstMissionRepository extends _BaseMstRepository
{
    protected string $modelClass = MstMission::class;
}
