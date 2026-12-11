<?php

namespace Tests\Unit\Billing;

use Illuminate\Support\Facades\Log;
use NexusBilling\Constants\BillingConst;
use NexusBilling\Contracts\BillingPlatformInterface;
use NexusBilling\DataTransferObjects\Receipt;
use NexusBilling\DataTransferObjects\Verification;
use NexusBilling\Exceptions\DuplicatePurchaseException;
use NexusBilling\Exceptions\InvalidReceiptException;
use NexusBilling\Facades\BillingFacade;
use NexusBilling\Services\BillingPlatformFactory;
use NexusBilling\Services\IdempotencyService;
use NexusBilling\ValueObjects\Subscription;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

/**
 * BillingFacade のテスト
 *
 * ストアへの通信はしない（プラットフォームはモック、冪等性はメモリ上のモック）。
 */
#[AllowMockObjectsWithoutExpectations]
class BillingFacadeTest extends TestCase
{
    private BillingPlatformInterface&MockObject $platform;

    private BillingPlatformFactory&MockObject $factory;

    private IdempotencyService&MockObject $idempotency;

    private BillingFacade $facade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platform = $this->createMock(BillingPlatformInterface::class);
        $this->factory = $this->createMock(BillingPlatformFactory::class);
        $this->factory->method('create')->willReturn($this->platform);
        $this->idempotency = $this->createMock(IdempotencyService::class);
        $this->facade = new BillingFacade($this->factory, $this->idempotency);
    }

    private function receipt(): Receipt
    {
        return new Receipt(playerId: 42, billingPlatform: BillingConst::PLATFORM_APP_STORE, receipt: 'dummy-receipt');
    }

    private function verification(): Verification
    {
        return new Verification(true, 'tx-1', 'product_a', '2026-03-15 12:00:00', 1, 'tx-1', []);
    }

    #[Test]
    public function 購入処理は検証して結果を冪等性キーに登録して返す(): void
    {
        $result = $this->verification();
        $this->idempotency->expects($this->once())->method('isDuplicate')->with('req-1')->willReturn(false);
        $this->factory = $this->createMock(BillingPlatformFactory::class);
        $this->factory->expects($this->once())->method('create')
            ->with(BillingConst::PLATFORM_APP_STORE)->willReturn($this->platform);
        $this->platform->expects($this->once())->method('verifyReceipt')->willReturn($result);
        $this->idempotency->expects($this->once())->method('register')->with('req-1', $result);
        $facade = new BillingFacade($this->factory, $this->idempotency);
        Log::spy();

        $returned = $facade->processPurchase(BillingConst::PLATFORM_APP_STORE, $this->receipt(), 'req-1');

        $this->assertSame($result, $returned);
        Log::shouldHaveReceived('info')->once();
    }

    #[Test]
    public function 重複したリクエスト_i_dは検証せずに例外にする(): void
    {
        $this->idempotency->method('isDuplicate')->willReturn(true);
        $this->platform->expects($this->never())->method('verifyReceipt');
        $this->idempotency->expects($this->never())->method('register');
        Log::spy();

        try {
            $this->facade->processPurchase(BillingConst::PLATFORM_APP_STORE, $this->receipt(), 'req-dup');
            $this->fail('DuplicatePurchaseException が投げられなかった');
        } catch (DuplicatePurchaseException $e) {
            $this->assertStringContainsString('req-dup', $e->getMessage());
        }
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function 検証が失敗したら冪等性キーを登録せず同じ例外を投げ直す(): void
    {
        $this->idempotency->method('isDuplicate')->willReturn(false);
        $this->platform->method('verifyReceipt')->willThrowException(new InvalidReceiptException('bad receipt'));
        $this->idempotency->expects($this->never())->method('register');
        Log::spy();

        try {
            $this->facade->processPurchase(BillingConst::PLATFORM_APP_STORE, $this->receipt(), 'req-bad');
            $this->fail('InvalidReceiptException が投げられなかった');
        } catch (InvalidReceiptException $e) {
            $this->assertSame('bad receipt', $e->getMessage());
        }
        Log::shouldHaveReceived('error')->once();
    }

    #[Test]
    public function 未対応プラットフォームはfactoryの例外がそのまま出て冪等性は登録されない(): void
    {
        $factory = $this->createMock(BillingPlatformFactory::class);
        $factory->method('create')->willThrowException(new \InvalidArgumentException('Unsupported billing platform: x'));
        $this->idempotency->method('isDuplicate')->willReturn(false);
        $this->idempotency->expects($this->never())->method('register');

        $this->expectException(\InvalidArgumentException::class);

        (new BillingFacade($factory, $this->idempotency))
            ->processPurchase('x', $this->receipt(), 'req-x');
    }

    #[Test]
    public function verify_receiptは冪等性を見ずに検証だけする(): void
    {
        $result = $this->verification();
        $this->idempotency->expects($this->never())->method('isDuplicate');
        $this->idempotency->expects($this->never())->method('register');
        $this->platform->method('verifyReceipt')->willReturn($result);

        $this->assertSame($result, $this->facade->verifyReceipt(BillingConst::PLATFORM_APP_STORE, $this->receipt()));
    }

    #[Test]
    public function サブスクリプション確認は購入トークンをそのまま渡す(): void
    {
        $subscription = new Subscription(true, '2026-04-15 12:00:00', true);
        $this->platform->expects($this->once())->method('fetchSubscriptionStatus')
            ->with('sub_monthly', 'token-xyz')->willReturn($subscription);

        $this->assertSame(
            $subscription,
            $this->facade->checkSubscription(BillingConst::PLATFORM_GOOGLE_PLAY, 'sub_monthly', 'token-xyz')
        );
    }

    #[Test]
    public function サブスクリプション確認の購入トークンは省略するとnullになる(): void
    {
        $subscription = new Subscription(false, '2026-01-01 00:00:00', false);
        $this->platform->expects($this->once())->method('fetchSubscriptionStatus')
            ->with('sub_monthly', null)->willReturn($subscription);

        $this->assertSame($subscription, $this->facade->checkSubscription(BillingConst::PLATFORM_APP_STORE, 'sub_monthly'));
    }

    #[Test]
    public function 返金確認はプラットフォームの結果を返す(): void
    {
        $this->platform->method('isRefunded')->willReturnMap([
            ['tx-refunded', true],
            ['tx-ok', false],
        ]);

        $this->assertTrue($this->facade->isRefunded(BillingConst::PLATFORM_APP_STORE, 'tx-refunded'));
        $this->assertFalse($this->facade->isRefunded(BillingConst::PLATFORM_APP_STORE, 'tx-ok'));
    }

    #[Test]
    public function 対応プラットフォームの判定はfactoryに委ねる(): void
    {
        $factory = $this->createMock(BillingPlatformFactory::class);
        $factory->method('isSupported')->willReturnMap([['app_store', true], ['stripe', false]]);
        $facade = new BillingFacade($factory, $this->idempotency);

        $this->assertTrue($facade->isSupportedPlatform('app_store'));
        $this->assertFalse($facade->isSupportedPlatform('stripe'));
    }
}
