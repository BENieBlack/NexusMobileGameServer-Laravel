<?php

namespace Tests\Unit\Domain\Gacha;

use App\Domain\Gacha\Services\GachaDrawErrorService;
use App\Exceptions\GameErrorCode;
use NexusGacha\Exceptions\GachaDrawException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GachaDrawErrorService のテスト（GachaDrawException → GameException）
 */
class GachaDrawErrorServiceTest extends TestCase
{
    /**
     * @return array<string, array{int, int}>
     */
    public static function codeProvider(): array
    {
        return [
            '候補の未指定は 19008' => [GachaDrawException::CODE_MISSING_CANDIDATE_ID, GameErrorCode::GACHA_CANDIDATE_REQUIRED],
            '候補が無効は 19007' => [GachaDrawException::CODE_INVALID_CANDIDATE, GameErrorCode::GACHA_CANDIDATE_NOT_FOUND],
            '候補コンテンツが無いは 19010' => [GachaDrawException::CODE_NO_CANDIDATES, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
            '景品が無いは 19010' => [GachaDrawException::CODE_NO_PRIZES, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
            '確率が無いは 19010' => [GachaDrawException::CODE_NO_RARITY_RATES, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
            '未対応の種類は 19010' => [GachaDrawException::CODE_UNSUPPORTED_TYPE, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
            '候補が空は 19010' => [GachaDrawException::CODE_EMPTY_ITEMS, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
            '確定枠のレアリティ未設定は 19010' => [GachaDrawException::CODE_MISSING_BONUS_RARITY, GameErrorCode::GACHA_NO_PRIZES_AVAILABLE],
        ];
    }

    #[Test]
    #[DataProvider('codeProvider')]
    public function コードに応じた業務エラーへ変換する(int $drawCode, int $expected): void
    {
        $result = (new GachaDrawErrorService)->convert(new GachaDrawException('msg', $drawCode));

        $this->assertSame($expected, $result->getErrorCode());
        $this->assertSame('msg', $result->getMessage());
    }

    #[Test]
    public function 定数の値は設計どおり(): void
    {
        $this->assertSame(19007, GameErrorCode::GACHA_CANDIDATE_NOT_FOUND);
        $this->assertSame(19008, GameErrorCode::GACHA_CANDIDATE_REQUIRED);
        $this->assertSame(1700, GameErrorCode::DAY_CHANGED);
    }
}
