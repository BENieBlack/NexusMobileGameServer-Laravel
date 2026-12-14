<?php

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DB・Redis の待ちの上限（応答しなくなる障害で worker が塞がらないようにする設定）が、全接続に入っていることの確認
 *
 * 接続を 1 つ足したとき、タイムアウトを入れ忘れるとここで落ちる。
 * 設計: .claude/architecture.md「タイムアウト」
 */
class TimeoutConfigTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>>
     */
    private function mysqlConnections(): array
    {
        // Laravel 本体が補う既定の接続（mysql など。アプリは使わない）は除き、config/database.php に書いた接続だけを見る
        $defined = array_keys((array) (require config_path('database.php'))['connections']);

        return array_filter(
            (array) config('database.connections'),
            fn (array $connection, string $name): bool => in_array($name, $defined, true)
                && in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true),
            ARRAY_FILTER_USE_BOTH
        );
    }

    #[Test]
    public function すべての_my_sql接続に接続のタイムアウトがある(): void
    {
        $connections = $this->mysqlConnections();

        // 既知の接続が漏れていない（master・system・adm と、シャードの全部）
        $shardCount = (int) config('database.pitr.shard_count', env('DB_SHARD_COUNT', 2));
        foreach (['master', 'system', 'adm', 'mariadb'] as $name) {
            $this->assertArrayHasKey($name, $connections);
        }
        for ($i = 1; $i <= $shardCount; $i++) {
            $this->assertArrayHasKey("shard{$i}", $connections);
        }

        foreach ($connections as $name => $connection) {
            $timeout = $connection['options'][PDO::ATTR_TIMEOUT] ?? null;

            $this->assertIsInt($timeout, "{$name} に PDO::ATTR_TIMEOUT がない");
            $this->assertGreaterThan(0, $timeout, "{$name} のタイムアウトが 0 以下（無制限になる）");
            $this->assertLessThanOrEqual(30, $timeout, "{$name} のタイムアウトが長すぎる");
        }
    }

    #[Test]
    public function 接続のタイムアウトは環境変数で変えられ_既定は5秒(): void
    {
        $this->assertSame(5, (int) (config('database.connections.master.options')[PDO::ATTR_TIMEOUT]));
    }

    #[Test]
    #[DataProvider('redisConnections')]
    public function redisの接続に接続と応答のタイムアウトがある(string $name): void
    {
        $connection = config("database.redis.{$name}");

        $this->assertIsFloat($connection['timeout']);
        $this->assertGreaterThan(0.0, $connection['timeout']);
        $this->assertIsFloat($connection['read_timeout']);
        $this->assertGreaterThan(0.0, $connection['read_timeout']);
        // 応答を待つ上限は、接続の上限以上（接続できたあとに、より長く待つ余地がある）
        $this->assertGreaterThanOrEqual($connection['timeout'], $connection['read_timeout']);
    }

    /** @return array<string, array{string}> */
    public static function redisConnections(): array
    {
        return ['default' => ['default'], 'cache' => ['cache']];
    }

    #[Test]
    public function キューはブロッキング操作を使わない(): void
    {
        // Redis の read_timeout は、ブロッキングの読み（BLPOP など）の待ち秒数より長くないと切れる。
        // ブロッキングを足すときは、.claude/architecture.md「タイムアウト」の注意に従うこと
        $this->assertNull(config('queue.connections.redis.block_for'));
    }
}
