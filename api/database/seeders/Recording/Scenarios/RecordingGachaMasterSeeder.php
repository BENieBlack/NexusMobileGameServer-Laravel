<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * RecordingGachaMasterSeeder
 *
 * 目的: ガチャの撮影（ガチャ client_design.md 7-3 の前提。7-1 の 2 の (a)〜(e)）に要るマスター（ガチャの mst 8 表）の**内容の正本**。
 * 設計: docs/design/master-distribution/db.md 11.2。録画用の版は運営ツールの build（シート由来）で作るのが原則だが、
 * **ガチャの mst 8 表だけは、この内容を載せた録画用の版を作ってよい**（人の決定。2026-12-27）。他の表は build のまま。
 *
 * ## 入るもの（接頭辞 `rec_gacha_`。48 行。`rows()`）
 * - mst_gacha 3 行: `rec_gacha_normal`（(a) 通常。daily_limit 0）、`rec_gacha_daily`（(b) 日次の上限 10）、`rec_gacha_step`（(c) ステップ式。has_step_up）。
 *   期間は 2026-01-01 〜 2099-12-31（今日の日付で開催中になる）。
 * - mst_gacha__l10n 6 行（ja・en）
 * - mst_gacha_cost 6 行: 各ガチャの 1 回と 10 回（normal は paid_diamond、他は diamond）
 * - mst_gacha_rarity_rate 9 行: (e) 各ガチャのレアリティ 3・4・5（合計 10000）
 * - mst_gacha_prize 18 行: 各ガチャのレアリティ 3 つ × 2 件（アイテム。`make seed` の gold・free_diamond・stamina_50）
 * - mst_gacha_step 2 行: ステップ 1（draw_count 1）・ステップ 2（draw_count 10。ループの開始）
 * - mst_gacha_step_bonus 1 行: (d) ステップ 2 の確定枠（selection_type = choice）
 * - mst_gacha_step_bonus_content 3 行: (d) choice の候補 3 件
 *
 * ## このシーダーは何も書かない（版の DB は作成後に書き換えない。db.md 4・6.5）
 * 版の hash は内容から決まり、版の DB・配信ファイルは作成後に書き換えない設計なので、版の DB へは直接書かない。
 * 内容は `rows()` / `exportJson()`（`php artisan recording:export-gacha-master`）で運営ツールへ渡し、運営ツールの
 * `master:rebuild-recording` が、現在の録画用の版にこの 48 行を入れた**新しい版**（版の DB・配信ファイル・sys の登録）を作る
 * （`make recording-gacha-delivery`）。古い録画用の版は残る（掃除は別）。
 *
 * このシーダーがすること: 録画用の最新の版の mst DB に、この 48 行が入っているかを読んで報告する（入っていなければ出し直しの手順を示す）。
 * 成果物が無い・版の DB が無いときも、何も書かずに理由を表示して中止する（例外にしない）。
 * 既定のシナリオ（make seed-recording）に入る。RecordingResetSeeder は版の DB を触らない（版の DB は消さない方針）。
 *
 * 前提: make seed 済み（mst_item の gold・free_diamond・stamina_50）。
 */
class RecordingGachaMasterSeeder extends RecordingScenarioSeeder
{
    /** 録画用のガチャの id の接頭辞 */
    public const ID_PREFIX = 'rec_gacha_';

    public const GACHA_NORMAL = 'rec_gacha_normal';

    public const GACHA_DAILY = 'rec_gacha_daily';

    public const GACHA_STEP = 'rec_gacha_step';

    /** 録画用の行の deploy_key（録画用の版の T と同じ） */
    private const DEPLOY_KEY = RecordingDeploySeeder::DEPLOY_KEY;

    /** 開催期間（今日の日付で開催中になる広さ） */
    public const START_AT = '2026-01-01 00:00:00';

    public const END_AT = '2099-12-31 23:59:59';

    /**
     * 書く表（子から親の順。削除はこの順、挿入は逆順）
     *
     * @var list<string>
     */
    public const TABLES = [
        'mst_gacha_step_bonus_content',
        'mst_gacha_step_bonus',
        'mst_gacha_step',
        'mst_gacha_prize',
        'mst_gacha_rarity_rate',
        'mst_gacha_cost',
        'mst_gacha__l10n',
        'mst_gacha',
    ];

    protected function apply(): void
    {
        $artifact = RecordingDeploySeeder::findLatestArtifact();
        if ($artifact === null) {
            $this->report('録画用の成果物が無いため、ガチャのマスターは確認できません。シートを使える環境で MASTER_DEPLOY_FIXED_KEY='.self::DEPLOY_KEY.' の build を行ってください。');

            return;
        }

        $database = RecordingDeploySeeder::mstDatabaseName($artifact['hash']);
        $connection = $this->versionConnection($database);
        if ($connection === null) {
            $this->report('録画用の版の mst DB（'.$database.'）が実在しないため、ガチャのマスターは確認できません。build を行ってください。');

            return;
        }

        try {
            $expected = array_map('count', self::rows());
            $actual = [];
            foreach (self::TABLES as $table) {
                $actual[$table] = $connection->getSchemaBuilder()->hasTable($table)
                    ? $connection->table($table)->where(self::parentColumn($table), 'like', str_replace('_', '\\_', self::ID_PREFIX).'%')->count()
                    : 0;
            }
        } finally {
            DB::purge('master_recording_gacha');
        }

        if ($actual === $expected) {
            $this->report('録画用の版の mst DB（'.$database.'）にガチャのマスター '.array_sum($actual).' 行が入っています。');

            return;
        }
        $this->report('録画用の版の mst DB（'.$database.'）にガチャのマスターが揃っていません（'.array_sum($actual).'/'.array_sum($expected).' 行）。'
            .'版の DB は書き換えません。運営ツールで新しい版を作ってください: make recording-gacha-delivery');
    }

    /** 8 表のうち、接頭辞で絞る列（親の id の列。tool の MasterRecordingGachaRebuilder::TABLES と同じ） */
    public static function parentColumn(string $table): string
    {
        return match ($table) {
            'mst_gacha' => 'id',
            'mst_gacha_step_bonus_content' => 'mst_gacha_step_bonus_id',
            'mst_gacha_step_bonus' => 'mst_gacha_step_id',
            default => 'mst_gacha_id',
        };
    }

    /**
     * 運営ツールの `master:rebuild-recording` に渡す JSON（表名 => 行の配列）
     */
    public static function exportJson(string $variant = 'default'): string
    {
        return json_encode(self::variantRows($variant), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * 撮影の版の種類ごとの行（ケース L・N 用）。
     * - default: rows() のまま（通常の内容）
     * - expired: 通常ガチャ（rec_gacha_normal）の期間を過去にする（ケース L。期間外は一覧から消える）
     * - none: 有効なガチャを 0 件にする（ケース N。一覧は空）
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function variantRows(string $variant): array
    {
        if (! in_array($variant, ['default', 'expired', 'none'], true)) {
            throw new \InvalidArgumentException("未知の版の種類: {$variant}（default・expired・none のどれか）");
        }

        $rows = self::rows();

        foreach ($rows['mst_gacha'] as $index => $row) {
            // expired は通常ガチャ（rec_gacha_normal）だけを期間外にする（日替わり・ステップは期間内のまま残す）
            if ($variant === 'expired' && $row['id'] === self::GACHA_NORMAL) {
                $rows['mst_gacha'][$index]['start_at'] = '2026-11-01 00:00:00';
                $rows['mst_gacha'][$index]['end_at'] = '2026-12-01 00:00:00';
            }
            if ($variant === 'none') {
                $rows['mst_gacha'][$index]['is_active'] = false;
            }
        }

        return $rows;
    }

    /**
     * 版の DB に繋がる接続（master 接続の設定の database 違い。読み取りだけに使う）。繋がらなければ null
     */
    private function versionConnection(string $database): ?Connection
    {
        config(['database.connections.master_recording_gacha' => array_merge((array) config('database.connections.master'), ['database' => $database])]);
        DB::purge('master_recording_gacha');

        try {
            $connection = DB::connection('master_recording_gacha');
            $connection->getPdo();

            return $connection;
        } catch (\Throwable) {
            DB::purge('master_recording_gacha');

            return null;
        }
    }

    /**
     * 入れる行（表名 => 行の一覧）
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function rows(): array
    {
        $base = ['deploy_key' => self::DEPLOY_KEY];
        $period = ['start_at' => self::START_AT, 'end_at' => self::END_AT, 'is_active' => true];

        $gachas = [
            self::GACHA_NORMAL => ['sort' => 30, 'daily_limit' => 0, 'step' => false, 'cost_type' => 'paid_diamond', 'single' => 300, 'ten' => 3000, 'ja' => '【REC】通常ガチャ', 'en' => '[REC] Normal Gacha'],
            self::GACHA_DAILY => ['sort' => 20, 'daily_limit' => 10, 'step' => false, 'cost_type' => 'diamond', 'single' => 150, 'ten' => 1500, 'ja' => '【REC】日替わりガチャ（1日10回まで）', 'en' => '[REC] Daily Limited Gacha'],
            self::GACHA_STEP => ['sort' => 10, 'daily_limit' => 0, 'step' => true, 'cost_type' => 'diamond', 'single' => 100, 'ten' => 1000, 'ja' => '【REC】ステップアップガチャ', 'en' => '[REC] Step-Up Gacha'],
        ];
        // 排出率（10000 分率）。レアリティ 5 が最高。合計 10000
        $rates = [5 => 300, 4 => 1700, 3 => 8000];
        // 景品（アイテム。make seed の mst_item）。レアリティごとに 2 件
        $prizes = [
            5 => [['free_diamond', 300, 1, true], ['stamina_50', 5, 1, false]],
            4 => [['gold', 10000, 2, false], ['stamina_50', 2, 2, false]],
            3 => [['gold', 1000, 3, false], ['gold', 500, 3, false]],
        ];

        $rows = array_fill_keys(self::TABLES, []);
        foreach ($gachas as $id => $g) {
            $short = substr($id, strlen(self::ID_PREFIX));
            $rows['mst_gacha'][] = $base + ['id' => $id, 'sort_desc' => $g['sort'], 'daily_limit' => $g['daily_limit'], 'has_step_up' => $g['step']] + $period;
            foreach (['ja', 'en'] as $language) {
                $rows['mst_gacha__l10n'][] = $base + ['mst_gacha_id' => $id, 'language' => $language, 'title' => $g[$language], 'description' => $language === 'ja' ? '動画撮影用のガチャ' : 'Gacha for recording'];
            }
            foreach ([1 => $g['single'], 10 => $g['ten']] as $drawCount => $amount) {
                $rows['mst_gacha_cost'][] = $base + [
                    'id' => 'rec_gacha_cost_'.$short.'_'.$drawCount, 'mst_gacha_id' => $id, 'draw_count' => $drawCount,
                    'cost_type' => $g['cost_type'], 'cost_mst_id' => null, 'cost_amount' => $amount, 'is_active' => true,
                ];
            }
            foreach ($rates as $rarity => $rate) {
                $rows['mst_gacha_rarity_rate'][] = $base + ['id' => 'rec_gacha_rate_'.$short.'_'.$rarity, 'mst_gacha_id' => $id, 'rarity' => $rarity, 'rate' => $rate];
            }
            foreach ($prizes as $rarity => $list) {
                foreach ($list as $index => [$itemId, $quantity, $weight, $pickup]) {
                    $rows['mst_gacha_prize'][] = $base + [
                        'id' => 'rec_gacha_prize_'.$short.'_'.$rarity.'_'.($index + 1), 'mst_gacha_id' => $id, 'rarity' => $rarity,
                        'content_type' => 'item', 'content_mst_id' => $itemId, 'content_option' => null,
                        'content_quantity' => $quantity, 'amount' => 1, 'weight' => $weight, 'is_pickup' => $pickup, 'is_active' => true,
                    ];
                }
            }
        }

        // (c) ステップ式: ステップ 1 は 1 回、ステップ 2 は 10 回（draw_count が違う）
        $rows['mst_gacha_step'][] = $base + ['id' => 'rec_gacha_step_1', 'mst_gacha_id' => self::GACHA_STEP, 'step_number' => 1, 'draw_count' => 1, 'is_loop_start' => false, 'is_active' => true];
        $rows['mst_gacha_step'][] = $base + ['id' => 'rec_gacha_step_2', 'mst_gacha_id' => self::GACHA_STEP, 'step_number' => 2, 'draw_count' => 10, 'is_loop_start' => true, 'is_active' => true];

        // (d) 確定枠: ステップ 2 の 10 回目にレアリティ 5 を 1 つ、利用者が候補から選ぶ
        $rows['mst_gacha_step_bonus'][] = $base + [
            'id' => 'rec_gacha_bonus_step_2', 'mst_gacha_step_id' => 'rec_gacha_step_2', 'position' => 10, 'bonus_count' => 1,
            'selection_type' => 'choice', 'bonus_rarity' => 5, 'bonus_content_type' => 'item', 'is_pickup_only' => false, 'is_active' => true,
        ];
        foreach ([['free_diamond', 300], ['stamina_50', 5], ['gold', 10000]] as $index => [$itemId, $quantity]) {
            $rows['mst_gacha_step_bonus_content'][] = $base + [
                'id' => 'rec_gacha_bonus_content_'.($index + 1), 'mst_gacha_step_bonus_id' => 'rec_gacha_bonus_step_2',
                'content_type' => 'item', 'content_mst_id' => $itemId, 'content_option' => null,
                'content_quantity' => $quantity, 'amount' => 1, 'weight' => 1, 'sort_order' => $index + 1, 'is_active' => true,
            ];
        }

        return $rows;
    }
}
