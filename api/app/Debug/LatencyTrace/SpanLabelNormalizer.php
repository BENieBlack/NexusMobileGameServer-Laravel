<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

/**
 * 区間のラベルを許可リスト方式で正規化する（設計 4.5.3。KeyNormalizer と同じ考え方）。
 *
 * 通すのは `FQCN（先頭の App\ は外す）` ＋ 任意で `::メソッド名` だけ。
 * 値・ID・パス・引数が入りうる形は `…` に落とす。無名クラスは `(anonymous)`、closure は `{closure}`。
 * App\ 以外は Nexus で始まる名前空間（packages）だけそのまま出し、他（Illuminate\ など）は先頭 1 セグメント＋`…`。
 */
final class SpanLabelNormalizer
{
    private const PATTERN = '/^[A-Za-z_][A-Za-z0-9_\\\\]*(::[A-Za-z_][A-Za-z0-9_]*)?$/';

    private const MAX_LENGTH = 200;

    public function normalize(string $label): string
    {
        if ($label === '{closure}') {
            return '{closure}';
        }

        if (str_contains($label, '@anonymous')) {
            return '(anonymous)';
        }

        if (strlen($label) > self::MAX_LENGTH || preg_match(self::PATTERN, $label) !== 1) {
            return '…';
        }

        if (str_starts_with($label, 'App\\')) {
            return substr($label, 4);
        }

        // packages の名前空間（Nexus\Core\・NexusSecurity\ など）はそのまま
        if (preg_match('/^Nexus[A-Za-z0-9_]*\\\\/', $label) === 1) {
            return $label;
        }

        // 許可リスト外（Illuminate\ など）は先頭 1 セグメントだけ
        $parts = preg_split('/\\\\|::/', $label);
        $first = is_array($parts) ? $parts[0] : '';

        return $first === '' ? '…' : $first.'…';
    }
}
