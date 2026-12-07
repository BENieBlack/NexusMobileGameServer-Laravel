<?php

namespace App\Repositories\System;

use App\Models\System\SysDeployMaster;
use Nexus\Core\Support\CustomCollection;

/**
 * SysDeployMasterRepository
 *
 * 版ごとの mst DB の登録（sys_deploy_master）の Repository
 *
 * @extends _BaseSysRepository<SysDeployMaster>
 */
class SysDeployMasterRepository extends _BaseSysRepository
{
    protected string $modelClass = SysDeployMaster::class;

    /**
     * 版の DB がまだある（`mst_dropped_at IS NULL`）全版を、deploy_key 昇順・id 昇順で返す
     *
     * 版は掃除（`master:cleanup`）で減るので件数は限られる。キャッシュは使わず、常に DB を読む。
     *
     * @return CustomCollection<array-key, SysDeployMaster>
     */
    public function selectKeptList(): CustomCollection
    {
        $records = $this->selectWithoutCache()
            ->whereNull('mst_dropped_at')
            ->orderBy('deploy_key')
            ->orderBy('id')
            ->get();

        return new CustomCollection($records->all());
    }
}
