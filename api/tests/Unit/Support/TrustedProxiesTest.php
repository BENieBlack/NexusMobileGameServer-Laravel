<?php

namespace Tests\Unit\Support;

use App\Support\TrustedProxies;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * TRUSTED_PROXIES の読み取り（未設定なら何も信頼しない）
 */
class TrustedProxiesTest extends TestCase
{
    #[Test]
    public function 未設定と空は何も信頼しない(): void
    {
        $this->assertNull(TrustedProxies::fromEnv(null));
        $this->assertNull(TrustedProxies::fromEnv(''));
        $this->assertNull(TrustedProxies::fromEnv(' , ,'));
    }

    #[Test]
    public function カンマ区切りの_ip_と_cidr_を空白を除いて読む(): void
    {
        $this->assertSame(['10.0.0.0/16', '192.168.1.5'], TrustedProxies::fromEnv(' 10.0.0.0/16 , 192.168.1.5,'));
        $this->assertSame(['PRIVATE_SUBNETS'], TrustedProxies::fromEnv('PRIVATE_SUBNETS'));
    }

    #[Test]
    public function 信頼するヘッダーは_for_port_proto_だけで_host_と_prefix_は含まない(): void
    {
        $headers = TrustedProxies::headers();

        $this->assertSame(
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
            $headers
        );
        $this->assertSame(0, $headers & Request::HEADER_X_FORWARDED_HOST);
        $this->assertSame(0, $headers & Request::HEADER_X_FORWARDED_PREFIX);
    }
}
