<?php

namespace App\Domain\Gacha\Services;

use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use NexusGacha\Exceptions\GachaDrawException;

/**
 * GachaDrawErrorService
 *
 * パッケージの GachaDrawException を、業務エラー（GameException）に変換する
 */
class GachaDrawErrorService
{
    /**
     * GachaDrawException のコードに対応する GameException を返す
     *
     * - 候補が未指定 → GACHA_CANDIDATE_REQUIRED（19008）
     * - 候補が無効 → GACHA_CANDIDATE_NOT_FOUND（19007）
     * - 上記以外（景品・確率・候補コンテンツのマスターの不整合など）→ GACHA_NO_PRIZES_AVAILABLE（19010）
     */
    public function convert(GachaDrawException $e): GameException
    {
        $errorCode = match ($e->getCode()) {
            GachaDrawException::CODE_MISSING_CANDIDATE_ID => GameErrorCode::GACHA_CANDIDATE_REQUIRED,
            GachaDrawException::CODE_INVALID_CANDIDATE => GameErrorCode::GACHA_CANDIDATE_NOT_FOUND,
            default => GameErrorCode::GACHA_NO_PRIZES_AVAILABLE,
        };

        return new GameException($errorCode, $e->getMessage());
    }
}
