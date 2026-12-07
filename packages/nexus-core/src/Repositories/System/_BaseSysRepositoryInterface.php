<?php

namespace Nexus\Core\Repositories\System;

use Nexus\Core\Models\System\_BaseSys;
use Nexus\Core\Repositories\_BaseRepositoryInterface;

/**
 * _BaseSysRepositoryInterface
 *
 * SystemデータRepository用のインターフェース
 * メモリキャッシュを基本とし、一部のRepositoryでRedisキャッシュも使用
 *
 * @template T of _BaseSys
 */
interface _BaseSysRepositoryInterface extends _BaseRepositoryInterface
{
    /**
     * IDでモデルを取得
     *
     * @return T|null
     */
    public function selectById(int $sysRecordId);
}
