<?php

namespace App\Console\Commands\Recording;

use Database\Seeders\Recording\Scenarios\RecordingGachaMasterSeeder;
use Illuminate\Console\Command;

/**
 * 録画用のガチャの mst 8 表の行（RecordingGachaMasterSeeder::rows()）を JSON で標準出力に出す
 *
 * 運営ツールの `php artisan master:rebuild-recording --rows-file=-` に渡して、録画用の版（7777777777）の配信ファイルを
 * ガチャの 8 表を含めて出し直すための入力（`make recording-gacha-delivery`）。DB には触れない（読み取りも書き込みもしない）。
 * 設計: docs/design/master-distribution/db.md 11.2。local / testing 以外では動かさない（録画用の内容を他の環境へ配らないため）。
 */
class ExportGachaMasterCommand extends Command
{
    protected $signature = 'recording:export-gacha-master {--variant=default : 版の種類（default・expired（ケース L）・none（ケース N））}';

    protected $description = '録画用のガチャの mst 8 表の行を JSON で出力する（運営ツールの master:rebuild-recording の入力）';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('録画用のガチャのマスターは local / testing 以外では出力できません（現在: '.app()->environment().'）');

            return self::FAILURE;
        }

        try {
            $this->output->write(RecordingGachaMasterSeeder::exportJson((string) $this->option('variant')));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
