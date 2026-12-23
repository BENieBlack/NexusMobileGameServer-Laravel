<?php

namespace NexusTidb\Tests\Unit\Support;

use NexusTidb\Support\TidbMode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TidbMode（TiDB を使うかどうかの判定）のテスト
 *
 * 設定 nexus-tidb.is_tidb を読む。テストでは fakeForTest で一時的に上書きできる。
 */
class TidbModeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TidbMode::resetForTest();
    }

    protected function tearDown(): void
    {
        TidbMode::resetForTest();

        parent::tearDown();
    }

    #[Test]
    public function is_off_when_the_config_is_false(): void
    {
        config(['nexus-tidb.is_tidb' => false]);

        $this->assertFalse(TidbMode::isEnabled());
    }

    #[Test]
    public function is_on_when_the_config_is_true(): void
    {
        config(['nexus-tidb.is_tidb' => true]);

        $this->assertTrue(TidbMode::isEnabled());
    }

    #[Test]
    public function a_fake_value_overrides_the_config_and_reset_brings_it_back(): void
    {
        config(['nexus-tidb.is_tidb' => false]);

        TidbMode::fakeForTest(true);
        $this->assertTrue(TidbMode::isEnabled());

        TidbMode::fakeForTest(false);
        config(['nexus-tidb.is_tidb' => true]);
        $this->assertFalse(TidbMode::isEnabled());

        TidbMode::resetForTest();
        $this->assertTrue(TidbMode::isEnabled());
    }
}
