<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * tool の master 接続の既定 database は {APP_NAME}-{APP_ENV}-master（api と同じ。db.md 4.1・P16）。
 * phpunit.xml が DB_MASTER_DATABASE を固定するので、設定ファイルだけを別プロセスで読んで確かめる。
 */
class MstConnectionDefaultTest extends TestCase
{
    public function test_d_b_maste_r_databas_eが未設定なら_ap_p_nam_eと_ap_p_en_vから組む(): void
    {
        $this->assertSame('sample-qa-master', $this->mstDatabase(['APP_NAME' => 'sample', 'APP_ENV' => 'qa']));
    }

    public function test_d_b_maste_r_databas_eが設定されていればそれを使う(): void
    {
        $this->assertSame('explicit-master', $this->mstDatabase(['APP_NAME' => 'sample', 'APP_ENV' => 'qa', 'DB_MASTER_DATABASE' => 'explicit-master']));
    }

    public function test_d_b_maste_r_databas_eが空文字なら既定に落ちる(): void
    {
        $this->assertSame('sample-qa-master', $this->mstDatabase(['APP_NAME' => 'sample', 'APP_ENV' => 'qa', 'DB_MASTER_DATABASE' => '']));
    }

    /**
     * @param  array<string, string>  $env
     */
    private function mstDatabase(array $env): string
    {
        $code = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'new \\Illuminate\\Foundation\\Application('.var_export(base_path(), true).');'
            .'$c = require '.var_export(config_path('database.php'), true).';'
            .'echo $c["connections"]["master"]["database"];';

        // false は親プロセスの環境変数（phpunit.xml の固定値）を子に引き継がないための指定
        $process = new Process([PHP_BINARY, '-r', $code], null, $env + ['DB_MASTER_DATABASE' => false, 'DB_URL' => false]);
        $process->mustRun();

        return $process->getOutput();
    }
}
