<?php

namespace App\Repositories\Master;

use App\Models\Master\MstEquipment;

/**
 * MstEquipmentRepository
 *
 * @extends _BaseMstRepository<MstEquipment>
 */
class MstEquipmentRepository extends _BaseMstRepository
{
    protected string $modelClass = MstEquipment::class;
}
