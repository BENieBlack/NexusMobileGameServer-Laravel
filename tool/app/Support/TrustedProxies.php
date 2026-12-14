<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Request;

/**
 * TrustedProxies
 *
 * ロードバランサ（AWS の ALB など）の背後で、クライアントの IP・スキームを X-Forwarded-* から読むための設定。
 * 環境変数 TRUSTED_PROXIES（カンマ区切りの IP / CIDR。Symfony の `PRIVATE_SUBNETS` も使える）で、
 * 「ここから来た要求の X-Forwarded-* は信じる」範囲を渡す。
 *
 * - 未設定・空: 何も信頼しない（ローカルや直接公開のとき。従来どおり、IP は接続元のアドレス）
 * - ALB の背後: ALB が属する VPC の CIDR（または PRIVATE_SUBNETS）を渡す
 * - `*` は渡さないこと。全員を信頼すると、クライアントが送った X-Forwarded-For の左端が
 *   クライアント IP として採用され、IP 制限・レート制限・メンテナンスの許可 IP を偽装できる
 *
 * 信頼するヘッダーは FOR・PORT・PROTO だけ（HOST・PREFIX は使わない。Host の偽装を避ける）。
 */
class TrustedProxies
{
    /**
     * @return array<int, string>|null null なら信頼しない
     */
    public static function fromEnv(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $proxies = array_values(array_filter(
            array_map('trim', explode(',', $value)),
            fn (string $proxy): bool => $proxy !== ''
        ));

        return $proxies === [] ? null : $proxies;
    }

    /**
     * 信頼するヘッダー（ビット和）
     */
    public static function headers(): int
    {
        return Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO;
    }
}
