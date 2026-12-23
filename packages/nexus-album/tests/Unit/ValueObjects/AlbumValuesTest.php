<?php

namespace NexusAlbum\Tests\Unit\ValueObjects;

use NexusAlbum\DataTransferObjects\AlbumEntry;
use NexusAlbum\Enums\AlbumContentType;
use NexusAlbum\ValueObjects\AlbumProgress;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * アルバムの値（種別・収集の進捗・登録の記録）のテスト
 *
 * - 種別は文字列から引ける（未知の値は null）。全種別の値は定義の順に並ぶ
 * - 進捗は割合を小数第4位に丸めて返す。対象が 0 件のときは完了にしない
 * - 登録の記録は、種別と対象IDの両方が一致したときだけ同じ対象とみなす
 */
class AlbumValuesTest extends TestCase
{
    #[Test]
    public function from_string_returns_the_case_for_a_known_value(): void
    {
        $this->assertSame(AlbumContentType::UNIT, AlbumContentType::fromString('unit'));
        $this->assertSame(AlbumContentType::ITEM, AlbumContentType::fromString('item'));
    }

    #[Test]
    public function from_string_returns_null_for_an_unknown_value(): void
    {
        $this->assertNull(AlbumContentType::fromString('gacha'));
        $this->assertNull(AlbumContentType::fromString(''));
    }

    #[Test]
    public function all_values_lists_every_type_in_definition_order(): void
    {
        $this->assertSame(['unit', 'equipment', 'item'], AlbumContentType::allValues());
    }

    #[Test]
    public function progress_to_array_has_the_keys_and_rounds_the_rate_to_four_digits(): void
    {
        $progress = new AlbumProgress(AlbumContentType::UNIT, unlockedCount: 1, totalCount: 3);

        $this->assertSame([
            'content_type' => 'unit',
            'unlocked_count' => 1,
            'total_count' => 3,
            'rate' => 0.3333,
            'is_complete' => false,
        ], $progress->toArray());
    }

    #[Test]
    public function progress_is_complete_when_every_target_is_unlocked(): void
    {
        $progress = new AlbumProgress(AlbumContentType::EQUIPMENT, unlockedCount: 2, totalCount: 2);

        $this->assertTrue($progress->isComplete());
        $this->assertSame(1.0, $progress->calcRate());
    }

    #[Test]
    public function a_type_with_no_targets_is_not_complete_and_has_rate_zero(): void
    {
        $progress = new AlbumProgress(AlbumContentType::ITEM, unlockedCount: 0, totalCount: 0);

        $this->assertFalse($progress->isComplete());
        $this->assertSame(0.0, $progress->calcRate());
        $this->assertFalse($progress->toArray()['is_complete']);
    }

    #[Test]
    public function an_entry_to_array_has_the_stored_fields(): void
    {
        $entry = new AlbumEntry(
            sysPlayerId: 100,
            contentType: AlbumContentType::UNIT,
            contentMstId: 'unit_a',
            unlockedAt: '2026-10-15 12:00:00',
        );

        $this->assertSame('unit', $entry->getContentTypeValue());
        $this->assertSame('2026-10-15 12:00:00', $entry->getUnlockedAt());
        $this->assertSame([
            'content_type' => 'unit',
            'content_mst_id' => 'unit_a',
            'unlocked_at' => '2026-10-15 12:00:00',
        ], $entry->toArray());
    }

    #[Test]
    public function an_entry_is_the_same_target_only_when_both_type_and_id_match(): void
    {
        $entry = new AlbumEntry(100, AlbumContentType::UNIT, 'unit_a', '2026-10-15 12:00:00');

        $this->assertTrue($entry->isSameTarget(AlbumContentType::UNIT, 'unit_a'));
        // 種別が違う
        $this->assertFalse($entry->isSameTarget(AlbumContentType::EQUIPMENT, 'unit_a'));
        // 対象IDが違う
        $this->assertFalse($entry->isSameTarget(AlbumContentType::UNIT, 'unit_b'));
    }
}
