<?php

namespace App\Repositories\System;

use Nexus\Core\Repositories\System\_BaseSysRepositoryInterface as PersistenceBaseSysRepositoryInterface;

/**
 * _BaseSysRepositoryInterface
 *
 * SystemデータRepository用のインターフェース
 * メモリキャッシュを基本とし、一部のRepositoryでRedisキャッシュも使用
 *
 * @template T of \Nexus\Core\Models\System\_BaseSys
 *
 * @extends PersistenceBaseSysRepositoryInterface<T>
 */
interface _BaseSysRepositoryInterface extends PersistenceBaseSysRepositoryInterface {}
