<?php

namespace App\Domain\Version\Support;

use Illuminate\Support\Facades\Log;

/**
 * version 応答の master.base_url（マスター配信の基準 URL）の検査
 *
 * 値の形はスキーム + ホスト + 任意のポート（末尾スラッシュ・パス・クエリ・ユーザー情報なし）。
 * クライアントは base_url + url（url は `/` 始まり）で連結するだけにできる。
 * production / staging / review では https のみ。
 * 未設定（null・空）は「返さない」で、警告は出さない。不正な値は返さず、警告ログを出す（応答は壊さない）。
 */
class MasterBaseUrl
{
    /** https のみを許す環境（APP_ENV） */
    private const HTTPS_ONLY_ENVIRONMENTS = ['production', 'staging', 'review'];

    private const PATTERN = '#^(?<scheme>https?)://(?<host>[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*)(?::(?<port>[0-9]{1,5}))?$#D';

    /**
     * 返してよい基準 URL を返す。返さないときは null
     *
     * @param  mixed  $configured  config('master_distribution.base_url') の値
     * @param  string  $environment  APP_ENV
     */
    public static function resolve(mixed $configured, string $environment): ?string
    {
        if ($configured === null || $configured === '') {
            return null;
        }

        $reason = is_string($configured) ? self::invalidReason($configured, $environment) : 'not_a_string';
        if ($reason === null) {
            return $configured;
        }

        // 値そのものは載せない（設定ミスで秘密が混ざっていてもログに残さない）
        Log::warning('MASTER_PUBLIC_BASE_URL is invalid, master.base_url is omitted from the version response', [
            'reason' => $reason,
            'environment' => $environment,
        ]);

        return null;
    }

    /**
     * 不正な理由。正しければ null
     */
    private static function invalidReason(string $value, string $environment): ?string
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            return 'invalid_format';
        }
        if (isset($m['port']) && ((int) $m['port'] < 1 || (int) $m['port'] > 65535)) {
            return 'invalid_port';
        }
        if ($m['scheme'] !== 'https' && in_array($environment, self::HTTPS_ONLY_ENVIRONMENTS, true)) {
            return 'https_required';
        }

        return null;
    }
}
