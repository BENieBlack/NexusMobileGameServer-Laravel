<?php

namespace App\Models\Master;

use Nexus\Core\Models\Master\_BaseMst as PersistenceBaseMst;

/**
 * _BaseMst
 *
 * Masterデータベースのモデル基底クラス
 * マスターデータ（読み取り専用）
 */
abstract class _BaseMst extends PersistenceBaseMst implements _BaseMstInterface
{
    // App-specific customizations can go here
}
