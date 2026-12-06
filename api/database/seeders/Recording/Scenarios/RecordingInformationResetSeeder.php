<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;

/**
 * RecordingInformationResetSeeder
 *
 * 目的: 録画用のお知らせだけを消す（種別ごとのリセット）。全部まとめて消すときは RecordingResetSeeder。
 * 消す対象: sys_information のうち title が `[REC]` または `[SAMPLE]` で始まる行
 * 削除の中身は RecordingScenarioSeeder の protected メソッドで、RecordingResetSeeder と共有する。
 *
 * 環境変数は不要（マーカーで全シャードから消す）。使い方:
 *   make seed-recording-one SEEDER=RecordingInformationResetSeeder
 *
 * 冪等性: 何度流しても同じ結果（対象が無ければ何もしない）。
 * 副作用: 他の種別（規約・メンテナンス・デプロイなど）と、マーカーの無い行は消さない。
 * メンテナンス・デプロイは触らないのでキャッシュも消さない。daily_login も戻さない。
 */
class RecordingInformationResetSeeder extends RecordingScenarioSeeder
{
    protected function apply(): void
    {
        $this->deleteRecordingInformation();

        $this->report('録画用のお知らせを削除しました。');
    }
}
