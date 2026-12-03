<?php

namespace Tests\Unit\Domain\Version\Support;

use App\Domain\Version\Support\MasterBaseUrl;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MasterBaseUrlTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function validProvider(): array
    {
        return [
            'production の https' => ['https://cdn.example.com', 'production'],
            'ポート付き' => ['https://cdn.example.com:8443', 'staging'],
            'ローカルの http' => ['http://localhost:8091', 'local'],
            'testing の http' => ['http://cdn.example.com', 'testing'],
        ];
    }

    #[Test]
    #[DataProvider('validProvider')]
    public function 正しい値はそのまま返し警告は出さない(string $value, string $env): void
    {
        Log::shouldReceive('warning')->never();

        $this->assertSame($value, MasterBaseUrl::resolve($value, $env));
    }

    #[Test]
    public function 未設定と空文字は返さず警告も出さない(): void
    {
        Log::shouldReceive('warning')->never();

        $this->assertNull(MasterBaseUrl::resolve(null, 'production'));
        $this->assertNull(MasterBaseUrl::resolve('', 'production'));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'パス付き' => ['https://cdn.example.com/masterdata', 'production'],
            '末尾スラッシュ' => ['https://cdn.example.com/', 'production'],
            'クエリ付き' => ['https://cdn.example.com?a=1', 'production'],
            'ユーザー情報付き' => ['https://user@cdn.example.com', 'production'],
            'スキームなし' => ['cdn.example.com', 'production'],
            '別のスキーム' => ['ftp://cdn.example.com', 'local'],
            '空白' => [' https://cdn.example.com', 'local'],
            '末尾の改行' => ["https://cdn.example.com\n", 'local'],
            'ポートが範囲外' => ['https://cdn.example.com:70000', 'local'],
            'production の http' => ['http://cdn.example.com', 'production'],
            'staging の http' => ['http://cdn.example.com', 'staging'],
            'review の http' => ['http://cdn.example.com', 'review'],
            '文字列でない' => [['https://cdn.example.com'], 'local'],
        ];
    }

    #[Test]
    #[DataProvider('invalidProvider')]
    public function 不正な値は返さず警告ログを1回出す(mixed $value, string $env): void
    {
        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'MASTER_PUBLIC_BASE_URL')
                && isset($context['reason'])
                && ! in_array($value, $context, true)
        );

        $this->assertNull(MasterBaseUrl::resolve($value, $env));
    }
}
