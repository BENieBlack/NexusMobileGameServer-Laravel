<?php

namespace Tests\Feature\Information;

use App\Domain\Information\Constants\InformationCategory;
use Illuminate\Support\Facades\DB;

/**
 * お知らせのテストで、sys_information の行を差し込む共通の部品
 */
trait InformationTestHelpers
{
    /** テストの現在時刻（UTC）。基本シードの版の start_at より後にする（それより前だと「いまの版」が無く 299 になる） */
    private const NOW = '2026-12-05 12:00:00';

    /**
     * 行を 1 件入れて id を返す
     */
    private function insertInformation(
        string $title,
        InformationCategory|string $category = InformationCategory::IMPORTANT,
        int $displayOrder = 0,
        string $startAt = '2026-01-01 00:00:00',
        ?string $endAt = null,
        string $url = '/information/rec-sample-information-1.html',
    ): int {
        return (int) DB::connection('system')->table('sys_information')->insertGetId([
            'title' => $title,
            'category' => $category instanceof InformationCategory ? $category->value : $category,
            'url' => $url,
            'display_order' => $displayOrder,
            'start_at' => $startAt,
            'end_at' => $endAt,
        ]);
    }

    /** テーブルを空にする（テスト用 DB に他の行が残っていても、期待が崩れないように） */
    private function clearInformation(): void
    {
        DB::connection('system')->table('sys_information')->delete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $list  information_list
     * @return list<string>
     */
    private function titles(array $list): array
    {
        return array_map(fn (array $row) => $row['title'], $list);
    }
}
