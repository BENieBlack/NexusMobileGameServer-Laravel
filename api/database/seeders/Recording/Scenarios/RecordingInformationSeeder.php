<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingInformationSeeder
 *
 * 目的: お知らせ（information）の画面・動作の確認用に、お知らせ（sys_information）を 20 行用意する。
 * 設計: docs/design/information/db.md 10 節。一覧に出るのは 16 件（カテゴリごと最大 10 件）。
 *
 * | 種類 | 行 | 一覧 |
 * | --- | --- | --- |
 * | important 公開中 | 2（display_order 100・50。1 件は end_at NULL） | 出る |
 * | important 公開前 | 1（start_at = 2099-01-01） | 出ない |
 * | gacha 公開終了 | 1（end_at = 2020-01-02） | 出ない |
 * | event（上限超過） | 12（display_order 12〜1。タイトルの通し番号 01 が 12、12 が 1） | 01〜10 が出る。11・12 は出ない |
 * | gacha 公開中 | 2（display_order 50 で start_at が違う） | 出る |
 * | maintenance | 1（絶対 URL。解決できないホスト） | 出る |
 * | bug | 1 | 出る |
 *
 * url は api/public/information/ のサンプル HTML（rec-sample-information-1〜3）への相対パス。
 * 行と本文の対応・全体の並びは README.md の「お知らせ」。
 * maintenance の 1 行だけ絶対 URL で、ホストは `.invalid`（予約済みで、名前解決が確実に失敗する）。
 * クライアントの「本文の取得に失敗したら既読にしない」確認（F8）に使う。
 *
 * 冪等性: title（`[REC]` 付きで、シーダー内で一意）をキーに updateOrInsert。何度流しても 20 行で、id も変わらない
 * （端末の既読は id が鍵なので、流し直しで既読の確認が壊れないようにするため。リセットして入れ直すと id は変わる）。
 * 副作用: 他の（`[REC]` の付かない）行は消さない・変えない。ただし運営の公開中の行が既にあると、それも一覧に出る
 * （撮影前に確認すること）。既定の make seed-recording には入れない（login の応答に一覧が載り、ホームの
 * 未読バッジが出るので、他の撮影の画面が変わる）。
 * 日時はすべて UTC。start_at・end_at は遠い過去・未来の固定値で、現在に依存しない。
 */
class RecordingInformationSeeder extends RecordingScenarioSeeder
{
    /** 絶対 URL の行の url。`.invalid` は予約済みの TLD で、開発環境・CI から確実に解決できない */
    public const ABSOLUTE_URL = 'http://rec-sample.invalid/information/maintenance.html';

    public const BODY_STANDARD = '/information/rec-sample-information-1.html';

    public const BODY_LONG = '/information/rec-sample-information-2.html';

    public const BODY_LINKS = '/information/rec-sample-information-3.html';

    protected function apply(): void
    {
        $now = ClockUtility::nowToString();

        foreach (self::rows() as $row) {
            DB::connection('sys')->table('sys_information')->updateOrInsert(
                ['title' => $row['title']],
                $row + ['updated_at' => $now],
            );
        }

        $this->report('お知らせを '.count(self::rows()).' 行用意しました（一覧に出るのは 16 件）。');
    }

    /**
     * 入れる行（挿入の順。id の大小はこの順になり、同点の並びの確認に使う）
     *
     * @return list<array{title: string, category: string, url: string, display_order: int, start_at: string, end_at: ?string}>
     */
    public static function rows(): array
    {
        $prefix = self::INFORMATION_TITLE_PREFIX.' ';
        $past = '2020-01-01 00:00:00';
        $far = '2099-01-01 00:00:00';

        $rows = [
            // important: 公開中 2（1 件は無期限）・公開前 1。1 行目は長い本文
            ['title' => $prefix.'重要なお知らせ 1（長い本文）', 'category' => 'important', 'url' => self::BODY_LONG, 'display_order' => 100, 'start_at' => $past, 'end_at' => null],
            ['title' => $prefix.'重要なお知らせ 2', 'category' => 'important', 'url' => self::BODY_STANDARD, 'display_order' => 50, 'start_at' => $past, 'end_at' => $far],
            ['title' => $prefix.'重要なお知らせ（公開前）', 'category' => 'important', 'url' => self::BODY_STANDARD, 'display_order' => 0, 'start_at' => $far, 'end_at' => null],
            // gacha: 公開終了 1
            ['title' => $prefix.'ガチャのお知らせ（公開終了）', 'category' => 'gacha', 'url' => self::BODY_STANDARD, 'display_order' => 0, 'start_at' => $past, 'end_at' => '2020-01-02 00:00:00'],
        ];

        // event: 12 件。通し番号 01 が display_order 12、12 が 1（上位 10 件 = 01〜10 だけ出る）
        for ($i = 1; $i <= 12; $i++) {
            $rows[] = ['title' => $prefix.sprintf('イベント %02d', $i), 'category' => 'event', 'url' => self::BODY_STANDARD, 'display_order' => 13 - $i, 'start_at' => $past, 'end_at' => null];
        }

        return array_merge($rows, [
            // gacha: 公開中 2。display_order が同じ（50）で start_at が違う（同点の並び）。important 2 とも 50 で重なる
            ['title' => $prefix.'ガチャのお知らせ 1', 'category' => 'gacha', 'url' => self::BODY_LINKS, 'display_order' => 50, 'start_at' => '2025-01-01 00:00:00', 'end_at' => $far],
            ['title' => $prefix.'ガチャのお知らせ 2', 'category' => 'gacha', 'url' => self::BODY_STANDARD, 'display_order' => 50, 'start_at' => '2024-06-01 00:00:00', 'end_at' => $far],
            // maintenance: 絶対 URL（取得に失敗する）。event 03（display_order 10）と重なり、start_at が新しいので先に並ぶ
            ['title' => $prefix.'メンテナンスのお知らせ', 'category' => 'maintenance', 'url' => self::ABSOLUTE_URL, 'display_order' => 10, 'start_at' => '2025-06-01 00:00:00', 'end_at' => null],
            // bug: event 10（display_order 3・start_at 同じ）と同点。id が大きい（後に入る）ので先に並ぶ
            ['title' => $prefix.'不具合のお詫び', 'category' => 'bug', 'url' => self::BODY_LINKS, 'display_order' => 3, 'start_at' => $past, 'end_at' => null],
        ]);
    }
}
