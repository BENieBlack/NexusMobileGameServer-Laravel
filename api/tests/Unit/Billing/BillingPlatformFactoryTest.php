<?php

namespace Tests\Unit\Billing;

use NexusBilling\Constants\BillingConst;
use NexusBilling\Services\AppStoreBillingService;
use NexusBilling\Services\BillingPlatformFactory;
use NexusBilling\Services\GooglePlayBillingService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BillingPlatformFactory のテスト（ストアへは通信しない。サービスはモック）
 */
#[AllowMockObjectsWithoutExpectations]
class BillingPlatformFactoryTest extends TestCase
{
    private AppStoreBillingService $appStore;

    private GooglePlayBillingService $googlePlay;

    private BillingPlatformFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appStore = $this->createMock(AppStoreBillingService::class);
        $this->googlePlay = $this->createMock(GooglePlayBillingService::class);
        $this->factory = new BillingPlatformFactory($this->appStore, $this->googlePlay);
    }

    #[Test]
    public function プラットフォーム名に対応するサービスを返す(): void
    {
        $this->assertSame($this->appStore, $this->factory->create(BillingConst::PLATFORM_APP_STORE));
        $this->assertSame($this->googlePlay, $this->factory->create(BillingConst::PLATFORM_GOOGLE_PLAY));
    }

    #[Test]
    public function 未対応のプラットフォームは例外になる(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported billing platform: pay_pal');

        $this->factory->create(BillingConst::PLATFORM_PAYPAL);
    }

    #[Test]
    public function 定数としてあるだけのstripeも未対応として扱う(): void
    {
        $this->assertFalse($this->factory->isSupported(BillingConst::PLATFORM_STRIPE));
    }

    #[Test]
    public function 対応判定はapp_storeとgoogle_playだけがtrueで_大文字小文字は区別する(): void
    {
        $this->assertTrue($this->factory->isSupported(BillingConst::PLATFORM_APP_STORE));
        $this->assertTrue($this->factory->isSupported(BillingConst::PLATFORM_GOOGLE_PLAY));
        $this->assertFalse($this->factory->isSupported(BillingConst::PLATFORM_PAYPAL));
        $this->assertFalse($this->factory->isSupported('APP_STORE'));
        $this->assertFalse($this->factory->isSupported(''));
    }
}
