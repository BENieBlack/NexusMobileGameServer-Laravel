<?php

namespace App\Repositories\Master;

use Nexus\Core\Repositories\Master\_BaseMstRepository as PersistenceBaseMstRepository;

/**
 * _BaseMstRepository
 *
 * マスターデータのRepository基底クラス
 * キャッシュ機能を含む読み取り専用操作を提供
 *
 * パッケージ側のMasterモデル（NexusVip\Models\MstVipLevel など）も扱うため、
 * テンプレートの上限はNexus\Coreのインターフェースに合わせる。
 *
 * @template T of \Nexus\Core\Models\Master\_BaseMst
 *
 * @extends PersistenceBaseMstRepository<T>
 *
 * @implements _BaseMstRepositoryInterface<T>
 */
abstract class _BaseMstRepository extends PersistenceBaseMstRepository implements _BaseMstRepositoryInterface {}
