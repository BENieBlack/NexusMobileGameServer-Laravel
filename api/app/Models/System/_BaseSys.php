<?php

namespace App\Models\System;

use Nexus\Core\Models\System\_BaseSys as PersistenceBaseSys;

/**
 * _BaseSys
 *
 * Systemデータベースのモデル基底クラス
 * システム共通データ（全シャード共通）
 */
abstract class _BaseSys extends PersistenceBaseSys implements _BaseSysInterface
{
    // App-specific customizations can go here
}
