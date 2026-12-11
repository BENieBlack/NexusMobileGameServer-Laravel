<?php

namespace Tests\Unit\Domain\Trade\Services;

use App\Domain\InAppPurchase\Contracts\DiamondBalanceInterface;
use App\Domain\Item\Contracts\ItemInventoryInterface;
use App\Domain\Trade\Constants\TradeCostType;
use App\Domain\Trade\Services\TradeCostPayerAdapter;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Shard\TrxItem;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

/**
 * 交換所のコスト支払いのテスト
 *
 * 種別ごとの振り分け、足りないときに消費せず業務エラーにすること、
 * cost_mst_id が必要な種別での未指定を拒否することを固定する。
 */
#[AllowMockObjectsWithoutExpectations]
class TradeCostPayerAdapterTest extends TestCase
{
    private const SYS_PLAYER_ID = 100;

    private DiamondBalanceInterface&MockObject $diamondBalance;

    private ItemInventoryInterface&MockObject $itemInventory;

    private TradeCostPayerAdapter $payer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->diamondBalance = $this->createMock(DiamondBalanceInterface::class);
        $this->itemInventory = $this->createMock(ItemInventoryInterface::class);
        $this->payer = new TradeCostPayerAdapter($this->diamondBalance, $this->itemInventory);
    }

    #[Test]
    public function ダイヤは無償込みの残高で判定して消費する(): void
    {
        $this->diamondBalance->expects($this->once())
            ->method('findDiamondAmount')->with(self::SYS_PLAYER_ID, false)->willReturn(50);
        $this->diamondBalance->expects($this->once())
            ->method('consumeDiamond')->with(self::SYS_PLAYER_ID, 50, false);
        $this->itemInventory->expects($this->never())->method('consumeItem');

        $this->payer->pay(self::SYS_PLAYER_ID, TradeCostType::DIAMOND, null, 50);
    }

    #[Test]
    public function 有償ダイヤは有償だけの残高で判定して消費する(): void
    {
        $this->diamondBalance->expects($this->once())
            ->method('findDiamondAmount')->with(self::SYS_PLAYER_ID, true)->willReturn(10);
        $this->diamondBalance->expects($this->once())
            ->method('consumeDiamond')->with(self::SYS_PLAYER_ID, 7, true);

        $this->payer->pay(self::SYS_PLAYER_ID, TradeCostType::PAID_DIAMOND, null, 7);
    }

    #[Test]
    public function ダイヤが足りないときは消費せずに業務エラーにする(): void
    {
        $this->diamondBalance->method('findDiamondAmount')->willReturn(49);
        $this->diamondBalance->expects($this->never())->method('consumeDiamond');

        $exception = $this->catchGameException(
            fn () => $this->payer->pay(self::SYS_PLAYER_ID, TradeCostType::DIAMOND, null, 50)
        );

        $this->assertSame(GameErrorCode::DIAMOND_NOT_ENOUGH, $exception->getErrorCode());
        $this->assertStringContainsString('required=50, owned=49', $exception->getMessage());
    }

    #[Test]
    public function 有償ダイヤが足りないときも消費せずに業務エラーにする(): void
    {
        $this->diamondBalance->expects($this->once())->method('findDiamondAmount')->with(self::SYS_PLAYER_ID, true)->willReturn(0);
        $this->diamondBalance->expects($this->never())->method('consumeDiamond');

        $exception = $this->catchGameException(
            fn () => $this->payer->pay(self::SYS_PLAYER_ID, TradeCostType::PAID_DIAMOND, null, 1)
        );

        $this->assertSame(GameErrorCode::DIAMOND_NOT_ENOUGH, $exception->getErrorCode());
    }

    #[Test]
    public function ちょうど足りるときは消費できる(): void
    {
        $this->diamondBalance->method('findDiamondAmount')->willReturn(5);
        $this->diamondBalance->expects($this->once())->method('consumeDiamond')->with(self::SYS_PLAYER_ID, 5, false);

        $this->payer->pay(self::SYS_PLAYER_ID, TradeCostType::DIAMOND, null, 5);
    }

    #[Test]
    #[DataProvider('itemTypes')]
    public function アイテムと通貨はアイテム在庫の公開apiで消費する(string $costType): void
    {
        $this->itemInventory->expects($this->once())
            ->method('findItemAmount')->with(self::SYS_PLAYER_ID, 'item_gold')->willReturn(300);
        $this->itemInventory->expects($this->once())
            ->method('consumeItem')->with(self::SYS_PLAYER_ID, 'item_gold', 120)
            ->willReturn(new TrxItem);
        $this->diamondBalance->expects($this->never())->method('consumeDiamond');

        $this->payer->pay(self::SYS_PLAYER_ID, $costType, 'item_gold', 120);
    }

    #[Test]
    #[DataProvider('itemTypes')]
    public function アイテムが足りないときは消費せずに業務エラーにする(string $costType): void
    {
        $this->itemInventory->method('findItemAmount')->willReturn(3);
        $this->itemInventory->expects($this->never())->method('consumeItem');

        $exception = $this->catchGameException(
            fn () => $this->payer->pay(self::SYS_PLAYER_ID, $costType, 'item_gold', 4)
        );

        $this->assertSame(GameErrorCode::ITEM_NOT_ENOUGH, $exception->getErrorCode());
        $this->assertStringContainsString('mst_item_id=item_gold, required=4, owned=3', $exception->getMessage());
    }

    #[Test]
    #[DataProvider('itemTypes')]
    public function アイテム種別でコストのidが無いときは不正なコストにする(string $costType): void
    {
        $this->itemInventory->expects($this->never())->method('findItemAmount');
        $this->itemInventory->expects($this->never())->method('consumeItem');

        foreach ([null, ''] as $costMstId) {
            $exception = $this->catchGameException(
                fn () => $this->payer->pay(self::SYS_PLAYER_ID, $costType, $costMstId, 1)
            );

            $this->assertSame(GameErrorCode::TRADE_COST_INVALID, $exception->getErrorCode());
            $this->assertStringContainsString("cost_mst_id is required for {$costType}", $exception->getMessage());
        }
    }

    #[Test]
    public function 未知のコスト種別は不正なコストにする(): void
    {
        $this->diamondBalance->expects($this->never())->method('consumeDiamond');
        $this->itemInventory->expects($this->never())->method('consumeItem');

        $exception = $this->catchGameException(
            fn () => $this->payer->pay(self::SYS_PLAYER_ID, 'gem', 'item_gold', 1)
        );

        $this->assertSame(GameErrorCode::TRADE_COST_INVALID, $exception->getErrorCode());
        $this->assertStringContainsString('Unknown cost type: gem', $exception->getMessage());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function itemTypes(): array
    {
        return [
            'item' => [TradeCostType::ITEM],
            'wallet' => [TradeCostType::WALLET],
        ];
    }

    private function catchGameException(callable $callback): GameException
    {
        try {
            $callback();
        } catch (GameException $e) {
            return $e;
        }

        $this->fail('GameException が投げられなかった');
    }
}
