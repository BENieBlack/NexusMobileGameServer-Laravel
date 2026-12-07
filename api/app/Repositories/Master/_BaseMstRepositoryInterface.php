<?php

namespace App\Repositories\Master;

use Nexus\Core\Repositories\Master\_BaseMstRepositoryInterface as PersistenceBaseMstRepositoryInterface;

/**
 * _BaseMstRepositoryInterface
 *
 * マスターデータRepository用のインターフェース
 * マスターデータは読み取り専用でRedisキャッシュを使用
 *
 * @template T of \Nexus\Core\Models\Master\_BaseMst
 *
 * @extends PersistenceBaseMstRepositoryInterface<T>
 */
interface _BaseMstRepositoryInterface extends PersistenceBaseMstRepositoryInterface {}
