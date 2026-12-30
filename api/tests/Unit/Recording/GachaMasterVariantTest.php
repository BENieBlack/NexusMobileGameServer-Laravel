<?php

namespace Tests\Unit\Recording;

use Database\Seeders\Recording\Scenarios\RecordingGachaMasterSeeder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 撮影の版の種類（ケース L・N）の行が、想定どおりに変わることを確かめる（DB は使わない）
 */
class GachaMasterVariantTest extends TestCase
{
    #[Test]
    public function default版は通常の期間と有効フラグのまま(): void
    {
        foreach (RecordingGachaMasterSeeder::variantRows('default')['mst_gacha'] as $row) {
            $this->assertTrue($row['is_active']);
            $this->assertSame(RecordingGachaMasterSeeder::END_AT, $row['end_at']);
        }
    }

    #[Test]
    public function expired版は通常ガチャだけ期間を過去にし_他は期間内のまま(): void
    {
        $rows = RecordingGachaMasterSeeder::variantRows('expired')['mst_gacha'];
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertTrue($row['is_active']);
            if ($row['id'] === RecordingGachaMasterSeeder::GACHA_NORMAL) {
                $this->assertSame('2026-12-01 00:00:00', $row['end_at']);
            } else {
                $this->assertSame(RecordingGachaMasterSeeder::END_AT, $row['end_at']);
            }
        }
    }

    #[Test]
    public function none版は有効なガチャを0件にする(): void
    {
        $rows = RecordingGachaMasterSeeder::variantRows('none')['mst_gacha'];
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertFalse($row['is_active']);
        }
    }

    #[Test]
    public function 未知の版の種類は例外(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RecordingGachaMasterSeeder::variantRows('unknown');
    }
}
