<?php

namespace App\Console\Commands;

use App\Services\MasterRecordingGachaRebuilder;
use JsonException;

/**
 * 録画用の版（deploy_key = 7777777777）の配信ファイルを、ガチャの 8 表を含めて出し直す（build の環境・ローカルだけ）
 *
 * 現在の録画用の版の DB を基に、渡されたガチャの行を入れた新しい版の DB・成果物を作り、sys に登録する（版の DB は書き換えない）。
 * ガチャの行は api の `php artisan recording:export-gacha-master`（JSON）の出力を `--rows-file=-`（標準入力）か `--rows-file=パス` で渡す。
 * `--source=base` は、シートを使わず基底の master DB（make seed の内容）から録画用の版を作る（基底が使えないときは何もせず `[中止]` と理由を出して終了コード 4）。
 * 設計: docs/design/master-distribution/db.md 11.2（人の決定。2026-12-27）
 */
class MasterRebuildRecordingCommand extends MasterCommand
{
    /** 基底の master DB が使えず、何もせず止めたときの終了コード（環境・状態の前提による拒否と同じ） */
    private const EXIT_PRECONDITION = 4;

    private bool $skipped = false;

    protected $signature = 'master:rebuild-recording {--rows-file= : ガチャの 8 表の行の JSON（表名 => 行の配列）。"-" は標準入力} {--source=recording : 作る版の元。recording は現在の録画用の版の DB、base は基底の master DB（make seed の内容。シート不要）} {--dry-run : 検査だけを行う（DB・ストレージ・sys を変えない）}';

    protected $description = '録画用の版（7777777777）を、ガチャの 8 表を含めて新しい版として出し直す（build の環境・ローカルだけ）';

    public function handle(MasterRecordingGachaRebuilder $rebuilder): int
    {
        $path = (string) $this->option('rows-file');
        if ($path === '') {
            $this->line('[失敗] --rows-file が必要です（api の recording:export-gacha-master の出力。"-" は標準入力）。');

            return self::EXIT_INPUT;
        }
        $json = $path === '-' ? (string) file_get_contents('php://stdin') : (is_file($path) ? (string) file_get_contents($path) : false);
        if ($json === false) {
            $this->line("[失敗] 行の JSON を読めません: {$path}");

            return self::EXIT_INPUT;
        }
        try {
            $rows = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $rows = null;
        }
        if (! is_array($rows)) {
            $this->line('[失敗] 行の JSON が不正です（表名 => 行の配列のオブジェクトにしてください）。');

            return self::EXIT_INPUT;
        }

        $source = (string) $this->option('source');
        if (! in_array($source, [MasterRecordingGachaRebuilder::SOURCE_RECORDING, MasterRecordingGachaRebuilder::SOURCE_BASE], true)) {
            $this->line('[失敗] --source は recording か base にしてください。');

            return self::EXIT_INPUT;
        }

        $this->skipped = false;
        $exit = $this->runOperation(function () use ($rebuilder, $rows, $source): array {
            $result = $rebuilder->run($rows, ['dry_run' => (bool) $this->option('dry-run'), 'source' => $source]);
            $this->skipped = $result['status'] === 'skipped';

            return $result;
        });

        return $this->skipped ? self::EXIT_PRECONDITION : $exit;
    }

    protected function renderSuccess(array $result): void
    {
        if (($result['status'] ?? null) === 'skipped') {
            $this->line('[中止] '.(string) ($result['message'] ?? ''));

            return;
        }
        parent::renderSuccess($result);
    }
}
