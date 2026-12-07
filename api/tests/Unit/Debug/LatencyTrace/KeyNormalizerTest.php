<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\KeyNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class KeyNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function knownKeys(): array
    {
        return [
            'マスターの版の DB 名は {db}' => ['mst:nexus-local-master-2026010101-ab12cd34ef56ab78:mst_item:all', 'mst:{db}:mst_item:all'],
            'sys の固定キー' => ['sys:sys_deploy:schedule', 'sys:sys_deploy:schedule'],
            'sys の deploy_key' => ['sys:sys_deploy:deploy_key:2026010101', 'sys:sys_deploy:deploy_key:{deploy_key}'],
            'sys の id' => ['sys:sys_deploy:id:42', 'sys:sys_deploy:id:{id}'],
            'sys の未知のキーの形' => ['sys:sys_x:SECRET-1', 'sys:sys_x:{key}'],
            'メンテナンス' => ['sys:sys_maintenance:current_maintenance', 'sys:sys_maintenance:current_maintenance'],
            'メンテナンスのパッケージ側' => ['maintenance:status:cache', 'maintenance:status:cache'],
            'シャード割当' => ['shard:player:123456', 'shard:player:{id}'],
            'プレイヤーのロック' => ['player_request:123456', 'player_request:{id}'],
            '冪等' => ['idempotency:123:0b0cbe6e-6d0e-4a0f-9a7e-3b4f5f6a7b8c:api:x:y', 'idempotency:{id}:{uuid}:{path}'],
            '課金の冪等' => ['billing:idempotency:SECRET-UNIQUE', 'billing:idempotency:{id}'],
            'Google のトークン' => ['billing:google_play:access_token:da39a3ee5e6b4b0d3255bfef95601890afd80709', 'billing:google_play:access_token:{hash}'],
            'App Store のトークン' => ['billing:app_store:jwt:da39a3ee5e6b4b0d3255bfef95601890afd80709', 'billing:app_store:jwt:{hash}'],
            '端末のレート制限' => ['signup_rate_limit:device:SECRET-DEVICE', 'signup_rate_limit:device:{device}'],
            '端末のレート制限 ttl' => ['signup_rate_limit:device:SECRET-DEVICE:ttl', 'signup_rate_limit:device:{device}:ttl'],
            'IP のレート制限' => ['signup_rate_limit:ip:203.0.113.9', 'signup_rate_limit:ip:{ip}'],
            'IPv6 のレート制限 ttl' => ['signup_rate_limit:ip:2001:db8::1:ttl', 'signup_rate_limit:ip:{ip}:ttl'],
            'nonce' => ['client_nonce:SECRET-NONCE', 'client_nonce:{nonce}'],
            'ThrottleAuth の IP' => ['throttle_auth:sign_in:ip:203.0.113.9', 'throttle_auth:sign_in:ip:{ip}'],
            'ThrottleAuth の IP timer' => ['throttle_auth:sign_in:ip:203.0.113.9:timer', 'throttle_auth:sign_in:ip:{ip}:timer'],
            'ThrottleAuth の資格情報' => ['throttle_auth:account_transfer:credential:'.'a1b2c3d4e5f6', 'throttle_auth:account_transfer:credential:{hash}'],
            'ThrottlePublicRead' => ['throttle_public_read:guild_read:ip:2001:db8::1', 'throttle_public_read:guild_read:ip:{ip}'],
            'ThrottlePublicRead timer' => ['throttle_public_read:guild_read:ip:203.0.113.9:timer', 'throttle_public_read:guild_read:ip:{ip}:timer'],
        ];
    }

    #[Test]
    #[DataProvider('knownKeys')]
    public function 許可リストのキーは値を含まない形になる(string $key, string $expected): void
    {
        $this->assertSame($expected, (new KeyNormalizer)->normalize($key));
    }

    #[Test]
    public function 許可リスト外のキーは先頭1セグメントと省略記号だけになる(): void
    {
        $normalizer = new KeyNormalizer;

        $this->assertSame('unknown_key:…', $normalizer->normalize('unknown_key:SECRET'));
        $this->assertSame('queues:…', $normalizer->normalize('queues:default:notify'));
        // コロンが無い・先頭が安全な形でないキーは、先頭も出さない
        $this->assertSame('…', $normalizer->normalize('SECRET'));
        $this->assertSame('…', $normalizer->normalize('SECRET-DEVICE:x'));
    }

    #[Test]
    public function 形の合わない許可リストのプレフィックスは出さない(): void
    {
        $normalizer = new KeyNormalizer;

        $this->assertSame('mst:…', $normalizer->normalize('mst:SECRET'));
        $this->assertSame('idempotency:…', $normalizer->normalize('idempotency:SECRET'));
    }

    #[Test]
    public function キャッシュのプレフィックスを外す(): void
    {
        $normalizer = new KeyNormalizer;

        $this->assertSame('player_request:1', $normalizer->stripCachePrefix('nexus-cache-player_request:1', 'nexus-cache-'));
        $this->assertSame('player_request:1', $normalizer->stripCachePrefix('player_request:1', 'nexus-cache-'));
        $this->assertSame('x', $normalizer->stripCachePrefix('x', ''));
    }

    #[Test]
    public function 長いラベルは切る(): void
    {
        $label = (new KeyNormalizer)->normalize('mst:db:'.str_repeat('a', 500).':all');

        $this->assertLessThanOrEqual(KeyNormalizer::MAX_LABEL_LENGTH + 1, mb_strlen($label));
    }
}
