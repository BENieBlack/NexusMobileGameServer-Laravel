<?php

namespace Tests\Feature;

use App\Support\TrustedProxies;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ロードバランサの背後でのクライアント IP・スキームの読み取りのテスト
 *
 * 信頼するのは、環境変数 TRUSTED_PROXIES で渡した範囲（ALB なら VPC の CIDR）から来た要求だけ。
 * クライアントが送った X-Forwarded-* は、その外では信じない。
 */
class TrustedProxiesRequestTest extends TestCase
{
    private const ALB = '10.0.1.5';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__test/client-info', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
        ]));
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{ip: string, secure: bool, host: string}
     */
    private function clientInfo(string $remoteAddr, array $headers = []): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->withHeaders($headers)
            ->getJson('/__test/client-info')
            ->assertOk()
            ->json();
    }

    private function trust(?string $envValue): void
    {
        TrustProxies::at(TrustedProxies::fromEnv($envValue) ?? []);
        TrustProxies::withHeaders(TrustedProxies::headers());
    }

    #[Test]
    public function 未設定なら_x_forwarded_forを信じず接続元のアドレスを返す(): void
    {
        $this->trust(null);

        $info = $this->clientInfo(self::ALB, ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']);

        $this->assertSame(self::ALB, $info['ip']);
        $this->assertFalse($info['secure']);
    }

    #[Test]
    public function 信頼する範囲のプロキシからの要求は_x_forwarded_forの実のクライアントを返す(): void
    {
        $this->trust('10.0.0.0/16');

        $info = $this->clientInfo(self::ALB, ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']);

        $this->assertSame('203.0.113.7', $info['ip']);
        $this->assertTrue($info['secure']);
    }

    #[Test]
    public function クライアントが偽装した左側の値は採用せず_プロキシが付けた右端の実の_ipを返す(): void
    {
        $this->trust('10.0.0.0/16');

        // クライアントが「9.9.9.9」を先に付けて送り、ALB が実の接続元（203.0.113.7）を右に足した形
        $info = $this->clientInfo(self::ALB, ['X-Forwarded-For' => '9.9.9.9, 203.0.113.7']);

        $this->assertSame('203.0.113.7', $info['ip']);
    }

    #[Test]
    public function 信頼する範囲の外から直接来た要求の_x_forwarded_forは信じない(): void
    {
        $this->trust('10.0.0.0/16');

        $info = $this->clientInfo('198.51.100.9', ['X-Forwarded-For' => '9.9.9.9', 'X-Forwarded-Proto' => 'https']);

        $this->assertSame('198.51.100.9', $info['ip']);
        $this->assertFalse($info['secure']);
    }

    #[Test]
    public function x_forwarded_hostは信頼する範囲からでも使わない(): void
    {
        $this->trust('10.0.0.0/16');

        $info = $this->clientInfo(self::ALB, ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Host' => 'evil.example.com']);

        $this->assertNotSame('evil.example.com', $info['host']);
    }
}
