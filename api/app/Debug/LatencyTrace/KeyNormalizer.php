<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

/**
 * Redis・Cache のキーを、値（ID・IP・端末・nonce・ハッシュ）を含まない形に直す。
 *
 * 「ID っぽいものを探す」方式ではなく、既知プレフィックスの許可リストで決める。
 * 許可リストに無いキーは、先頭 1 セグメント＋`…` だけにする（`unknown_key:SECRET` → `unknown_key:…`）。
 * 許可リストの根拠は README の「キーの許可リスト」。キーを組み立てる場所を足したら、ここと README に足す。
 */
final class KeyNormalizer
{
    /** ラベルの長さの上限（SQL・キーとも） */
    public const MAX_LABEL_LENGTH = 200;

    /**
     * Cache のプレフィックス（`config('cache.prefix')`）を外す。付いていなければそのまま返す。
     */
    public function stripCachePrefix(string $key, string $prefix): string
    {
        if ($prefix !== '' && str_starts_with($key, $prefix)) {
            return substr($key, strlen($prefix));
        }

        return $key;
    }

    /**
     * @param  string  $key  Cache のプレフィックスを外したキー
     */
    public function normalize(string $key): string
    {
        return $this->limit($this->normalizeKnown($key) ?? $this->unknown($key));
    }

    private function normalizeKnown(string $key): ?string
    {
        // マスター: mst:{版のDB名}:{テーブル}:all
        if (str_starts_with($key, 'mst:')) {
            return preg_match('/^mst:[^:]+:([a-z0-9_]+):all$/', $key, $m) === 1 ? "mst:{db}:{$m[1]}:all" : null;
        }

        // sys 系: sys:{テーブル}:{キー}
        if (str_starts_with($key, 'sys:')) {
            return $this->normalizeSys($key);
        }

        if (str_starts_with($key, 'shard:player:')) {
            return 'shard:player:{id}';
        }

        if (str_starts_with($key, 'player_request:')) {
            return 'player_request:{id}';
        }

        // idempotency:{プレイヤー}:{冪等キー}:{パス}（プレフィックス名は設定で変えられるが、既定値だけ許可する）
        if (str_starts_with($key, 'idempotency:')) {
            return preg_match('/^idempotency:[^:]+:[^:]+:.+$/', $key) === 1 ? 'idempotency:{id}:{uuid}:{path}' : null;
        }

        if (str_starts_with($key, 'signup_rate_limit:device:')) {
            return 'signup_rate_limit:device:{device}'.$this->ttlSuffix($key);
        }

        if (str_starts_with($key, 'signup_rate_limit:ip:')) {
            return 'signup_rate_limit:ip:{ip}'.$this->ttlSuffix($key);
        }

        if (str_starts_with($key, 'client_nonce:')) {
            return 'client_nonce:{nonce}';
        }

        // RateLimiter: throttle_auth:{名前}:ip:{IP} / throttle_auth:{名前}:credential:{ハッシュ}（末尾に :timer が付く）
        if (preg_match('/^throttle_auth:([a-z0-9_]+):(ip|credential):.*?(:timer)?$/', $key, $m) === 1) {
            return "throttle_auth:{$m[1]}:{$m[2]}:".($m[2] === 'ip' ? '{ip}' : '{hash}').($m[3] ?? '');
        }

        if (preg_match('/^throttle_public_read:([a-z0-9_]+):ip:.*?(:timer)?$/', $key, $m) === 1) {
            return "throttle_public_read:{$m[1]}:ip:{ip}".($m[2] ?? '');
        }

        if ($key === 'maintenance:status:cache') {
            return $key;
        }

        // 課金: billing:idempotency:{冪等キー} / billing:google_play:access_token:{ハッシュ} / billing:app_store:jwt:{ハッシュ}
        if (str_starts_with($key, 'billing:idempotency:')) {
            return 'billing:idempotency:{id}';
        }

        if (str_starts_with($key, 'billing:google_play:access_token:')) {
            return 'billing:google_play:access_token:{hash}';
        }

        if (str_starts_with($key, 'billing:app_store:jwt:')) {
            return 'billing:app_store:jwt:{hash}';
        }

        return null;
    }

    /**
     * sys:{テーブル}:{キー}。キーは固定の語（schedule など）だけ残し、`deploy_key:…`・`id:…` は値を置換、それ以外は {key}。
     */
    private function normalizeSys(string $key): ?string
    {
        if (preg_match('/^sys:([a-z0-9_]+):(.+)$/', $key, $m) !== 1) {
            return null;
        }

        $rest = $m[2];

        if (preg_match('/^(deploy_key|id):/', $rest, $r) === 1) {
            return "sys:{$m[1]}:{$r[1]}:{{$r[1]}}";
        }

        return preg_match('/^[a-z0-9_]+$/', $rest) === 1 ? "sys:{$m[1]}:{$rest}" : "sys:{$m[1]}:{key}";
    }

    private function ttlSuffix(string $key): string
    {
        return str_ends_with($key, ':ttl') ? ':ttl' : '';
    }

    /**
     * 許可リスト外: 先頭 1 セグメント＋`…`。先頭が安全な形でない（コロンが無い・大文字や記号を含む）ときは `…` だけ。
     */
    private function unknown(string $key): string
    {
        $pos = strpos($key, ':');

        if ($pos === false) {
            return '…';
        }

        $head = substr($key, 0, $pos);

        return preg_match('/^[a-z][a-z0-9_]{0,31}$/', $head) === 1 ? $head.':…' : '…';
    }

    private function limit(string $label): string
    {
        return mb_strlen($label) > self::MAX_LABEL_LENGTH ? mb_substr($label, 0, self::MAX_LABEL_LENGTH).'…' : $label;
    }
}
