<?php

namespace Tests\Unit\ValueObjects;

use NexusAuth\ValueObjects\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AuthTokenTest extends TestCase
{
    #[Test]
    public function 値をそのまま取り出せる(): void
    {
        $token = new Token('access-abc', 'refresh-xyz', 3600);

        $this->assertSame('access-abc', $token->getAccessToken());
        $this->assertSame('refresh-xyz', $token->getRefreshToken());
        $this->assertSame(3600, $token->getExpiresIn());
    }

    /**
     * @return array<string, array{string, string, int, string}>
     */
    public static function invalidValues(): array
    {
        return [
            'アクセストークンが空' => ['', 'r', 10, 'アクセストークンは必須です'],
            'リフレッシュトークンが空' => ['a', '', 10, 'リフレッシュトークンは必須です'],
            '有効期限が0' => ['a', 'r', 0, '有効期限は1秒以上である必要があります: 0'],
            '有効期限が負' => ['a', 'r', -5, '有効期限は1秒以上である必要があります: -5'],
        ];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function 不正な値は例外になる(string $access, string $refresh, int $expiresIn, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Token($access, $refresh, $expiresIn);
    }

    #[Test]
    public function 有効期限は1秒から許される(): void
    {
        $this->assertSame(1, (new Token('a', 'r', 1))->getExpiresIn());
    }

    #[Test]
    public function 全ての値が同じなら等しい(): void
    {
        $this->assertTrue((new Token('a', 'r', 10))->equals(new Token('a', 'r', 10)));
    }

    #[Test]
    public function どれか1つでも違えば等しくない(): void
    {
        $base = new Token('a', 'r', 10);

        $this->assertFalse($base->equals(new Token('b', 'r', 10)));
        $this->assertFalse($base->equals(new Token('a', 's', 10)));
        $this->assertFalse($base->equals(new Token('a', 'r', 11)));
    }

    #[Test]
    public function oauth2形式の配列とjsonに変換できる(): void
    {
        $token = new Token('a', 'r', 10);
        $expected = ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 10];

        $this->assertSame($expected, $token->toArray());
        $this->assertSame($expected, $token->jsonSerialize());
        $this->assertSame('{"access_token":"a","refresh_token":"r","expires_in":10}', json_encode($token));
    }
}
