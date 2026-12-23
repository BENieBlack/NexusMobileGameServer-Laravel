<?php

namespace NexusLogin\Tests\Unit\Services;

use NexusLogin\Services\LoginBonusResourceConverter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ValueError;

class LoginBonusResourceConverterTest extends TestCase
{
    #[Test]
    public function 行の値をそのまま_login_bonus_content_に写す(): void
    {
        $content = LoginBonusResourceConverter::toContent([
            'content_type' => 'wallet',
            'content_mst_id' => 'gold',
            'content_option' => ['note' => 'x'],
            'content_quantity' => 3,
            'amount' => 100,
            'is_paid' => true,
        ]);

        $this->assertSame('wallet', $content->getContentType());
        $this->assertSame('gold', $content->getContentMstId());
        $this->assertSame(['note' => 'x'], $content->getContentOption());
        $this->assertSame(3, $content->getContentQuantity());
        $this->assertSame(100, $content->getAmount());
        $this->assertTrue($content->getIsPaid());
        $this->assertSame(300, $content->getTotalQuantity());
    }

    #[Test]
    public function 省略された項目は既定値になる(): void
    {
        $content = LoginBonusResourceConverter::toContent([
            'content_type' => 'wallet',
            'content_mst_id' => 'gold',
            'content_quantity' => 1,
            'amount' => 50,
        ]);

        $this->assertNull($content->getContentOption());
        $this->assertFalse($content->getIsPaid());
    }

    #[Test]
    public function walletは_content_mst_idを種類として_resourceにする(): void
    {
        $resource = LoginBonusResourceConverter::toResource(
            LoginBonusResourceConverter::toContent([
                'content_type' => 'wallet',
                'content_mst_id' => 'gold',
                'content_quantity' => 2,
                'amount' => 50,
            ])
        );

        $this->assertSame('gold', $resource->getTypeValue());
        $this->assertSame('gold', $resource->getId());
        $this->assertSame(100, $resource->getAmount());
        $this->assertNull($resource->getMetadata());
    }

    #[Test]
    public function 有償なら_is_paid_をメタデータに入れる(): void
    {
        $resource = LoginBonusResourceConverter::toResource(
            LoginBonusResourceConverter::toContent([
                'content_type' => 'wallet',
                'content_mst_id' => 'gold',
                'content_quantity' => 1,
                'amount' => 10,
                'is_paid' => true,
            ])
        );

        $this->assertSame(['is_paid' => true], $resource->getMetadata());
    }

    #[Test]
    public function content_optionは有償のメタデータと合わせて残す(): void
    {
        $resource = LoginBonusResourceConverter::toResource(
            LoginBonusResourceConverter::toContent([
                'content_type' => 'wallet',
                'content_mst_id' => 'gold',
                'content_option' => ['campaign' => 'winter'],
                'content_quantity' => 1,
                'amount' => 10,
                'is_paid' => true,
            ])
        );

        $this->assertSame(['is_paid' => true, 'campaign' => 'winter'], $resource->getMetadata());
    }

    #[Test]
    public function walletでなければ_content_typeをそのまま種類にする(): void
    {
        $resource = LoginBonusResourceConverter::toResource(
            LoginBonusResourceConverter::toContent([
                'content_type' => 'stamina',
                'content_mst_id' => 'stamina_50',
                'content_quantity' => 2,
                'amount' => 1,
            ])
        );

        $this->assertSame('stamina', $resource->getTypeValue());
        $this->assertSame('stamina_50', $resource->getId());
        $this->assertSame(2, $resource->getAmount());
    }

    #[Test]
    public function 未知の種類は_value_error_になる(): void
    {
        $content = LoginBonusResourceConverter::toContent([
            'content_type' => 'wallet',
            'content_mst_id' => 'no_such_currency',
            'content_quantity' => 1,
            'amount' => 1,
        ]);

        $this->expectException(ValueError::class);

        LoginBonusResourceConverter::toResource($content);
    }

    #[Test]
    public function to_contentsは行の順番と件数をそのまま保つ(): void
    {
        $contents = LoginBonusResourceConverter::toContents([
            ['content_type' => 'wallet', 'content_mst_id' => 'gold', 'content_quantity' => 1, 'amount' => 10],
            ['content_type' => 'wallet', 'content_mst_id' => 'coin', 'content_quantity' => 2, 'amount' => 5],
        ]);

        $this->assertCount(2, $contents);
        $this->assertSame(['gold', 'coin'], array_map(fn ($c) => $c->getContentMstId(), $contents->all()));
    }
}
