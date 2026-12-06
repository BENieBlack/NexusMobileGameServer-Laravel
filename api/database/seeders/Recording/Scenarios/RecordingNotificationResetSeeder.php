<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;

/**
 * RecordingNotificationResetSeeder
 *
 * 目的: 録画用の通知だけを消す（種別ごとのリセット）。全部まとめて消すときは RecordingResetSeeder。
 * 消す対象: trx_notification のうち title が `[REC]` で始まる行（全シャード。RecordingNotificationSeeder・RecordingNotificationManySeeder の分）
 * 削除の中身は RecordingScenarioSeeder の protected メソッドで、RecordingResetSeeder と共有する。
 *
 * 環境変数は不要（マーカーで全シャードから消す）。使い方:
 *   make seed-recording-one SEEDER=RecordingNotificationResetSeeder
 *
 * 冪等性: 何度流しても同じ結果（対象が無ければ何もしない）。
 * 副作用: 他の種別（規約・メンテナンス・デプロイなど）と、マーカーの無い行は消さない。
 * メンテナンス・デプロイは触らないのでキャッシュも消さない。daily_login も戻さない。
 */
class RecordingNotificationResetSeeder extends RecordingScenarioSeeder
{
    protected function apply(): void
    {
        $this->deleteRecordingNotifications();

        $this->report('録画用の通知を削除しました。');
    }
}
