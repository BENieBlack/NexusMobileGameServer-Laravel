<?php

namespace Nexus\Core\Tests\Unit\Pitr;

use Nexus\Core\Pitr\Logger\ShardMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ShardMapperTest
 *
 * 動的シャーディング対応のテスト
 * DB_SHARD_COUNT環境変数をモック（デフォルト: 2）
 */
class ShardMapperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DB_SHARD_COUNTのデフォルト値を2に設定（テスト環境）
        if (! getenv('DB_SHARD_COUNT')) {
            putenv('DB_SHARD_COUNT=2');
        }
    }

    #[Test]
    public function get_log_connection_returns_shard1_for_shard1(): void
    {
        $result = ShardMapper::resolveLogConnection('shard1');

        $this->assertEquals('shard1', $result);
    }

    #[Test]
    public function get_log_connection_returns_shard2_for_shard2(): void
    {
        $result = ShardMapper::resolveLogConnection('shard2');

        $this->assertEquals('shard2', $result);
    }

    #[Test]
    public function get_log_connection_supports_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $this->assertEquals('shard3', ShardMapper::resolveLogConnection('shard3'));
        $this->assertEquals('shard4', ShardMapper::resolveLogConnection('shard4'));

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function get_log_connection_throws_exception_for_invalid_connection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown trx connection: invalid');

        ShardMapper::resolveLogConnection('invalid');
    }

    #[Test]
    public function get_log_connection_throws_exception_for_out_of_range_shard(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown trx connection: shard99');

        ShardMapper::resolveLogConnection('shard99');
    }

    #[Test]
    public function get_trx_connection_returns_shard1_for_shard1(): void
    {
        $result = ShardMapper::resolveTrxConnection('shard1');

        $this->assertEquals('shard1', $result);
    }

    #[Test]
    public function get_trx_connection_returns_shard2_for_shard2(): void
    {
        $result = ShardMapper::resolveTrxConnection('shard2');

        $this->assertEquals('shard2', $result);
    }

    #[Test]
    public function get_trx_connection_supports_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $this->assertEquals('shard3', ShardMapper::resolveTrxConnection('shard3'));
        $this->assertEquals('shard4', ShardMapper::resolveTrxConnection('shard4'));

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function get_trx_connection_throws_exception_for_invalid_connection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown log connection: invalid');

        ShardMapper::resolveTrxConnection('invalid');
    }

    #[Test]
    public function get_all_log_connections_returns_all_log_connections(): void
    {
        $result = ShardMapper::allLogConnections();

        $this->assertEquals(['shard1', 'shard2'], $result);
    }

    #[Test]
    public function get_all_log_connections_returns_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $result = ShardMapper::allLogConnections();

        $this->assertEquals(['shard1', 'shard2', 'shard3', 'shard4'], $result);

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function get_all_trx_connections_returns_all_trx_connections(): void
    {
        $result = ShardMapper::allTrxConnections();

        $this->assertEquals(['shard1', 'shard2'], $result);
    }

    #[Test]
    public function get_all_trx_connections_returns_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $result = ShardMapper::allTrxConnections();

        $this->assertEquals(['shard1', 'shard2', 'shard3', 'shard4'], $result);

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function is_valid_trx_connection_returns_true_for_valid_connections(): void
    {
        $this->assertTrue(ShardMapper::isValidTrxConnection('shard1'));
        $this->assertTrue(ShardMapper::isValidTrxConnection('shard2'));
    }

    #[Test]
    public function is_valid_trx_connection_validates_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $this->assertTrue(ShardMapper::isValidTrxConnection('shard3'));
        $this->assertTrue(ShardMapper::isValidTrxConnection('shard4'));
        $this->assertFalse(ShardMapper::isValidTrxConnection('shard5'));

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function is_valid_trx_connection_returns_false_for_invalid_connection(): void
    {
        $this->assertFalse(ShardMapper::isValidTrxConnection('invalid'));
        $this->assertFalse(ShardMapper::isValidTrxConnection('log1'));
        $this->assertFalse(ShardMapper::isValidTrxConnection('shard99'));
    }

    #[Test]
    public function is_valid_log_connection_returns_true_for_valid_connections(): void
    {
        $this->assertTrue(ShardMapper::isValidLogConnection('shard1'));
        $this->assertTrue(ShardMapper::isValidLogConnection('shard2'));
    }

    #[Test]
    public function is_valid_log_connection_validates_dynamic_shards(): void
    {
        // DB_SHARD_COUNT=4の場合
        putenv('DB_SHARD_COUNT=4');

        $this->assertTrue(ShardMapper::isValidLogConnection('shard3'));
        $this->assertTrue(ShardMapper::isValidLogConnection('shard4'));
        $this->assertFalse(ShardMapper::isValidLogConnection('log5'));

        // 元に戻す
        putenv('DB_SHARD_COUNT=2');
    }

    #[Test]
    public function is_valid_log_connection_returns_false_for_invalid_connection(): void
    {
        $this->assertFalse(ShardMapper::isValidLogConnection('invalid'));
        $this->assertFalse(ShardMapper::isValidLogConnection('log1'));
        $this->assertFalse(ShardMapper::isValidLogConnection('shard99'));
    }
}
