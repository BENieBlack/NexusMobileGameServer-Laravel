<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingInformationSampleSeeder
 *
 * 目的: お知らせ（information）の見た目の確認用に、カテゴリごとに 1 件ずつ、実際の告知に近いサンプルを入れる（4 行）。
 * 設計: docs/design/information/db.md 10 節。
 *
 * | カテゴリ | タイトル | 本文 |
 * | --- | --- | --- |
 * | important | 難易度調整のお知らせ | ユニットAのパラメータを上方修正 |
 * | event | クリスマスイベント開催のお知らせ | 12/15〜12/25。周回イベント・BOXガチャ・新キャラクター追加 |
 * | bug | 不具合のお知らせ | 一部の画面で表示が更新されない不具合を調査中（文面は仮の例） |
 * | maintenance | メンテナンスのお知らせ | 12/15 09:00〜10:00（日本時間）。新キャラクター追加・パフォーマンス改善 |
 *
 * 本文は api/public/information/sample-information-*.html。冒頭にサンプルである旨を書いてある。
 * title は `[SAMPLE]` 付きで、これをキーに updateOrInsert する（何度流しても 4 行で、id は変わらない）。
 * RecordingResetSeeder が `[SAMPLE]` の行も消す。`[REC]` の行・運営の行には触れない。
 * 日時は UTC の固定値。start_at は 2026-12-06 00:00、end_at は、event が 12/25 23:59（日本時間）、
 * maintenance が 12/15 10:00（日本時間）、important・bug は無期限。
 * 既定の make seed-recording には入れない（login の応答に一覧が載り、ホームの未読バッジが出るため）。
 */
class RecordingInformationSampleSeeder extends RecordingScenarioSeeder
{
    protected function apply(): void
    {
        $now = ClockUtility::nowToString();

        foreach (self::rows() as $row) {
            DB::connection('system')->table('sys_information')->updateOrInsert(
                ['title' => $row['title']],
                $row + ['updated_at' => $now],
            );
        }

        $this->report('お知らせのサンプルを '.count(self::rows()).' 行用意しました。');
    }

    /**
     * @return list<array{title: string, category: string, url: string, display_order: int, start_at: string, end_at: ?string}>
     */
    public static function rows(): array
    {
        $prefix = self::INFORMATION_SAMPLE_TITLE_PREFIX.' ';
        $start = '2026-12-06 00:00:00';

        return [
            ['title' => $prefix.'難易度調整のお知らせ', 'category' => 'important', 'url' => '/information/sample-information-important.html', 'display_order' => 100, 'start_at' => $start, 'end_at' => null],
            ['title' => $prefix.'クリスマスイベント開催のお知らせ', 'category' => 'event', 'url' => '/information/sample-information-event.html', 'display_order' => 100, 'start_at' => $start, 'end_at' => '2026-12-25 14:59:59'],
            ['title' => $prefix.'不具合のお知らせ', 'category' => 'bug', 'url' => '/information/sample-information-bug.html', 'display_order' => 100, 'start_at' => $start, 'end_at' => null],
            ['title' => $prefix.'メンテナンスのお知らせ', 'category' => 'maintenance', 'url' => '/information/sample-information-maintenance.html', 'display_order' => 100, 'start_at' => $start, 'end_at' => '2026-12-15 01:00:00'],
        ];
    }
}
