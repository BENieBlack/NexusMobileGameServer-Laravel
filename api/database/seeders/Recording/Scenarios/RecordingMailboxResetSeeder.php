<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;

/**
 * RecordingMailboxResetSeeder
 *
 * 目的: 録画用のメールだけを消す（種別ごとのリセット）。全部まとめて消すときは RecordingResetSeeder。
 * 消す対象: 接頭辞 `rec_mail_` の mst（mst_message・mst_message__l10n・mst_mailbox・mst_mailbox_content）と全シャードの trx_mailbox。
 * 受け取りで付与されたもの（trx_wallet など）は戻らない
 * 削除の中身は RecordingScenarioSeeder の protected メソッドで、RecordingResetSeeder と共有する。
 *
 * 環境変数は不要（マーカーで全シャードから消す）。使い方:
 *   make seed-recording-one SEEDER=RecordingMailboxResetSeeder
 *
 * 冪等性: 何度流しても同じ結果（対象が無ければ何もしない）。
 * 副作用: 他の種別（規約・メンテナンス・デプロイなど）と、マーカーの無い行は消さない。
 * メンテナンス・デプロイは触らないのでキャッシュも消さない。daily_login も戻さない。
 */
class RecordingMailboxResetSeeder extends RecordingScenarioSeeder
{
    protected function apply(): void
    {
        $this->deleteRecordingMailboxes();

        $this->report('録画用のメールを削除しました。');
    }
}
