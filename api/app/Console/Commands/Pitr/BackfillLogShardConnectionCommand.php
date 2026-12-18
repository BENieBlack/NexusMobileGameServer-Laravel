<?php

namespace App\Console\Commands\Pitr;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use NexusTidb\Support\TidbMode;

/**
 * BackfillLogShardConnectionCommand
 *
 * log_change_trx の shard_connection 列と実際の保存先を、sys_sharding_node_player の
 * 現在の割り当てに合わせて補正する（設計: docs/design/write-transaction-shard-narrowing.md 5.4節・7.1節）。
 *
 * 絞り込み設計の P1（#132）より前は、LogsChanges が常に既定接続（shard1）を
 * PITR ログの書き込み先として渡していたため、shard2 以降のプレイヤーの行も
 * 物理的に shard1 の log_change_trx に、shard_connection='shard1' で入っている。
 * さらに古い実装では接続名が trx1 だった名残（shard{N} への改名前）の行も混在する（開発DBで205行）。
 *
 * このコマンドは、走査対象の各 shard DB の log_change_trx を少しずつ読み、行の sys_player_id から
 * sys_sharding_node_player → sys_sharding_node を引いて「本来の shard」を求め、
 * - 本来の shard が今その行を読んでいる接続と同じ … shard_connection 列だけを UPDATE で補正する
 * - 違う … 本来の shard の log_change_trx へ INSERT し、元の行を DELETE する（行の移動）
 * - sys_player_id が無い・sys_sharding_node_player に対応が無い（認証前・コンソール実行由来など） …
 *   本来の shard を決められないため、移動・補正せずスキップする（安全側）
 * で補正する。
 *
 * 本番はまだリリースされていないため、ロールバック機構や段階的な移行は持たない。
 * ただし、再実行しても結果が変わらないように（冪等に）作る
 * （補正済み・移動済みの行は次回の走査で「既に正しい」として扱われ、何もしない）。
 *
 * log_change_trx は本来 追記専用（database.md 8節）だが、このコマンドは過去データの
 * 一度限りの補正という例外的な位置づけで UPDATE・DELETE・INSERT を行う。
 */
class BackfillLogShardConnectionCommand extends Command
{
    /**
     * 1度に読み出す行数の既定値
     */
    private const DEFAULT_CHUNK_SIZE = 500;

    /**
     * コマンドのシグネチャ
     *
     * @var string
     */
    protected $signature = 'pitr:backfill-log-shard-connection
                            {--dry-run : 実行結果をシミュレートのみ（実際には書き換えない）}
                            {--player-id= : 特定プレイヤーの行のみ処理}
                            {--chunk= : 1度に読み出す行数（既定: 500）}';

    /**
     * コマンドの説明
     *
     * @var string
     */
    protected $description = 'log_change_trx の shard_connection を sys_sharding_node_player の割り当てに合わせて補正し、必要なら行を正しい shard の DB へ移す';

    /**
     * コマンド実行
     */
    public function handle(): int
    {
        if (TidbMode::isEnabled()) {
            // TiDB モードはアプリケーション側のシャード割り当てを行わず常に shard1 を使うため、
            // このコマンドが直す「shard_connection の食い違い」自体が起きない
            $this->info('DB_IS_TIDB=true のため、アプリケーション側シャーディングを無効化しています（補正は不要です）');

            return self::SUCCESS;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $playerIdOption = $this->option('player-id');
        $playerId = $playerIdOption === null ? null : (int) $playerIdOption;
        $chunkSize = $this->resolveChunkSize();

        if ($chunkSize === null) {
            return self::FAILURE;
        }

        if ($isDryRun) {
            $this->warn('[DRY RUN モード] 実際には書き換えません');
        }

        if ($playerId !== null) {
            $this->info("対象プレイヤー: {$playerId}");
        }

        $connections = $this->shardConnections();
        $this->info('走査する shard: '.implode(', ', $connections));
        $this->newLine();

        $unchangedTotal = 0;
        $updatedOnlyTotal = 0;
        $movedTotal = 0;
        $unknownTotal = 0;
        /** @var array<string, int> $movedByPair */
        $movedByPair = [];

        foreach ($connections as $connection) {
            $result = $this->processConnection($connection, $connections, $playerId, $isDryRun, $chunkSize);

            $unchangedTotal += $result['unchanged'];
            $updatedOnlyTotal += $result['updated_only'];
            $movedTotal += $result['moved'];
            $unknownTotal += $result['unknown'];

            foreach ($result['moved_by_pair'] as $pair => $count) {
                $movedByPair[$pair] = ($movedByPair[$pair] ?? 0) + $count;
            }

            $this->line(
                "{$connection}: 補正 {$result['updated_only']} 件、移動 {$result['moved']} 件、".
                "スキップ {$result['unknown']} 件（対象外 {$result['unchanged']} 件）"
            );
        }

        $this->newLine();
        $this->info('=== 処理結果 ===');
        $this->info("shard_connection のみ補正: {$updatedOnlyTotal} 件");
        $this->info("行を移動: {$movedTotal} 件");

        if ($movedByPair !== []) {
            ksort($movedByPair);

            foreach ($movedByPair as $pair => $count) {
                $this->line("  {$pair}: {$count} 件");
            }
        }

        if ($unknownTotal > 0) {
            $this->info("sys_player_id が無い・割り当てが見つからないためスキップ: {$unknownTotal} 件");
        }

        $this->info("既に正しい: {$unchangedTotal} 件");

        if ($isDryRun) {
            $this->warn('[DRY RUN モード] 実際には書き換えていません');
        }

        $this->newLine();
        $this->info('完了');

        return self::SUCCESS;
    }

    /**
     * 1 つの shard DB の log_change_trx を走査する
     *
     * @param  list<string>  $allConnections  本来の shard として認める接続名（active_shard_connections）。
     *                                        ここに無い接続へは移さない（DB_SHARD_COUNT とのズレなどを安全側で弾く）
     * @return array{unchanged: int, updated_only: int, moved: int, unknown: int, moved_by_pair: array<string, int>}
     */
    private function processConnection(
        string $connection,
        array $allConnections,
        ?int $playerId,
        bool $isDryRun,
        int $chunkSize
    ): array {
        $unchanged = 0;
        $updatedOnly = 0;
        $moved = 0;
        $unknown = 0;
        /** @var array<string, int> $movedByPair */
        $movedByPair = [];

        // id は UUID だが、辞書順で安定した全順序を持つので keyset pagination に使える。
        // 行を移動（DELETE）しても、すでに読み終えた区間の lastId は変わらないので取りこぼさない
        $lastId = '';

        while (true) {
            $query = DB::connection($connection)->table('log_change_trx')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($chunkSize);

            if ($playerId !== null) {
                $query->where('sys_player_id', $playerId);
            }

            $rows = $query->get();

            if ($rows->isEmpty()) {
                break;
            }

            $lastId = (string) $rows->last()->id;

            $sysPlayerIds = array_values($rows->pluck('sys_player_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all());

            $correctShardByPlayer = $this->resolveCorrectShards($sysPlayerIds);

            foreach ($rows as $row) {
                $sysPlayerId = (int) $row->sys_player_id;
                $correctShard = $sysPlayerId > 0 ? ($correctShardByPlayer[$sysPlayerId] ?? null) : null;

                // sys_player_id が無い（0以下）・sys_sharding_node_player に対応が無い行は、
                // 本来の shard を決められないため、移動・補正せずスキップする（安全側）
                if ($correctShard === null || ! in_array($correctShard, $allConnections, true)) {
                    $unknown++;

                    continue;
                }

                if ($correctShard === $connection) {
                    if ($row->shard_connection === $correctShard) {
                        $unchanged++;

                        continue;
                    }

                    $updatedOnly++;

                    if (! $isDryRun) {
                        DB::connection($connection)->table('log_change_trx')
                            ->where('id', $row->id)
                            ->update(['shard_connection' => $correctShard]);
                    }

                    continue;
                }

                $moved++;
                $pairKey = "{$connection} -> {$correctShard}";
                $movedByPair[$pairKey] = ($movedByPair[$pairKey] ?? 0) + 1;

                if (! $isDryRun) {
                    $this->moveRow($connection, $correctShard, $row);
                }
            }
        }

        return [
            'unchanged' => $unchanged,
            'updated_only' => $updatedOnly,
            'moved' => $moved,
            'unknown' => $unknown,
            'moved_by_pair' => $movedByPair,
        ];
    }

    /**
     * 行を正しい shard の log_change_trx へ移す（INSERT の後に元の行を DELETE）
     *
     * from と to は別々の物理 DB（接続）なので、1つのトランザクションにまとめられない。
     * INSERT の後・DELETE の前で処理が中断しても、再実行時は insertOrIgnore が主キー（UUID）の
     * 重複を無視するので行が増えず、残っている元の行の DELETE だけがやり直される（冪等）。
     */
    private function moveRow(string $fromConnection, string $toConnection, \stdClass $row): void
    {
        $data = (array) $row;
        $data['shard_connection'] = $toConnection;

        DB::connection($toConnection)->table('log_change_trx')->insertOrIgnore($data);
        DB::connection($fromConnection)->table('log_change_trx')->where('id', $row->id)->delete();
    }

    /**
     * sys_player_id ごとの本来の shard 接続名を返す（sys_sharding_node_player → sys_sharding_node）
     *
     * @param  list<int>  $sysPlayerIds
     * @return array<int, string>
     */
    private function resolveCorrectShards(array $sysPlayerIds): array
    {
        if ($sysPlayerIds === []) {
            return [];
        }

        $rows = DB::connection('system')->table('sys_sharding_node_player as p')
            ->join('sys_sharding_node as n', 'n.id', '=', 'p.sys_sharding_node_id')
            ->whereIn('p.sys_player_id', $sysPlayerIds)
            ->get(['p.sys_player_id', 'n.node_no']);

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->sys_player_id] = 'shard'.(int) $row->node_no;
        }

        return $map;
    }

    /**
     * 1度に読み出す行数
     *
     * @return int|null 指定が不正な場合は null
     */
    private function resolveChunkSize(): ?int
    {
        $chunk = $this->option('chunk');

        if ($chunk === null) {
            return self::DEFAULT_CHUNK_SIZE;
        }

        if (! is_numeric($chunk) || (int) $chunk < 1) {
            $this->error("--chunk は1以上の整数で指定してください: {$chunk}");

            return null;
        }

        return (int) $chunk;
    }

    /**
     * 走査するシャード DB 接続名（移動先として認める接続名でもある）
     *
     * @return list<string>
     */
    private function shardConnections(): array
    {
        /** @var list<string> $connections */
        $connections = config('database.pitr.active_shard_connections', ['shard1']);

        return $connections;
    }
}
