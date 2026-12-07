<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingInformationAddSeeder
 *
 * 目的: ログイン後に公開されたお知らせは、一覧を開き直すまで反映されない、ことの確認用に、
 * 「今」公開される 1 行を足す（クライアントのケース G）。RecordingInformationSeeder の 18 行には含まれない。
 *
 * 手順: RecordingInformationSeeder → クライアントで login → このシーダーを流す → クライアントで一覧を開き直す。
 * 一覧を開き直す（POST /information/list）と、この行が先頭（display_order 200）に出る。
 *
 * 冪等性: title（`[REC] ログイン後に公開するお知らせ`）をキーに updateOrInsert。何度流しても 1 行で、id は変わらない。
 * start_at は流すたびに「現在」へ取り直す（公開済みのまま）。
 * 副作用: この 1 行だけ。RecordingInformationSeeder の行・他の行は触らない。`seed-recording-reset` で消える。
 */
class RecordingInformationAddSeeder extends RecordingScenarioSeeder
{
    public const TITLE = self::INFORMATION_TITLE_PREFIX.' ログイン後に公開するお知らせ';

    protected function apply(): void
    {
        $now = ClockUtility::nowToString();

        DB::connection('system')->table('sys_information')->updateOrInsert(
            ['title' => self::TITLE],
            [
                'category' => 'important',
                'url' => RecordingInformationSeeder::BODY_STANDARD,
                'display_order' => 200,
                'start_at' => $now,
                'end_at' => null,
                'updated_at' => $now,
            ],
        );

        $this->report('ログイン後に公開するお知らせを 1 行足しました（今から公開）。');
    }
}
