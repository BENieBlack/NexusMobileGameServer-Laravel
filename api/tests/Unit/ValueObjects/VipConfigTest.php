<?php

namespace Tests\Unit\ValueObjects;

use NexusVip\ValueObjects\VipConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class VipConfigTest extends TestCase
{
    #[Test]
    public function 引数なしでは全機能が有効になる(): void
    {
        $config = new VipConfig;

        $this->assertTrue($config->isPointLogEnabled());
        $this->assertTrue($config->isLevelUpEventEnabled());
        $this->assertTrue($config->isStaminaBonusEnabled());
        $this->assertTrue($config->isShopDiscountEnabled());
        $this->assertTrue($config->isGachaDiscountEnabled());
        $this->assertTrue($config->isDailyDiamondEnabled());
    }

    #[Test]
    public function 各フラグは対応するゲッターにだけ反映される(): void
    {
        $config = new VipConfig(
            enablePointLog: false,
            enableLevelUpEvent: true,
            staminaBonusEnabled: false,
            shopDiscountEnabled: true,
            gachaDiscountEnabled: false,
            dailyDiamondEnabled: true,
        );

        $this->assertFalse($config->isPointLogEnabled());
        $this->assertTrue($config->isLevelUpEventEnabled());
        $this->assertFalse($config->isStaminaBonusEnabled());
        $this->assertTrue($config->isShopDiscountEnabled());
        $this->assertFalse($config->isGachaDiscountEnabled());
        $this->assertTrue($config->isDailyDiamondEnabled());
    }

    #[Test]
    public function 全フラグが同じなら等しい(): void
    {
        $this->assertTrue((new VipConfig)->equals(new VipConfig));
        $this->assertTrue((new VipConfig(false, false, false, false, false, false))
            ->equals(new VipConfig(false, false, false, false, false, false)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function flagNames(): array
    {
        return [
            'enablePointLog' => ['enablePointLog'],
            'enableLevelUpEvent' => ['enableLevelUpEvent'],
            'staminaBonusEnabled' => ['staminaBonusEnabled'],
            'shopDiscountEnabled' => ['shopDiscountEnabled'],
            'gachaDiscountEnabled' => ['gachaDiscountEnabled'],
            'dailyDiamondEnabled' => ['dailyDiamondEnabled'],
        ];
    }

    #[Test]
    #[DataProvider('flagNames')]
    public function どれか1つでもフラグが違えば等しくない(string $flag): void
    {
        $different = new VipConfig(...[$flag => false]);

        $this->assertFalse((new VipConfig)->equals($different));
        $this->assertFalse($different->equals(new VipConfig));
    }
}
