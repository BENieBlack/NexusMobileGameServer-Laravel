<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

/**
 * SQL の文字列リテラル（'…'・"…"）と数値リテラルを `?` に置き換える。
 *
 * バインド値は読まない・保存しない（QueryExecuted::$bindings に触れない）。それでも
 * `DB::raw('x + '.$delta)` のように値が SQL に直接入ることがあるので、保存前に必ず通す。
 * バッククォートの識別子（`` `col1` ``）・`in (?, ?)` の並びは残す。
 */
final class SqlNormalizer
{
    private const PATTERN = <<<'REGEX'
/(`(?:[^`]|``)*`)|'(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*"|(?<![\w.$@])(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?)(?![\w])/is
REGEX;

    public function normalize(string $sql): string
    {
        $result = preg_replace_callback(
            self::PATTERN,
            static fn (array $m): string => ($m[1] ?? '') !== '' ? $m[1] : '?',
            $sql,
        );

        // 失敗時（不正な UTF-8 など）は中身を出さない
        $normalized = $result ?? '…';

        return mb_strlen($normalized) > KeyNormalizer::MAX_LABEL_LENGTH * 2
            ? mb_substr($normalized, 0, KeyNormalizer::MAX_LABEL_LENGTH * 2).'…'
            : $normalized;
    }
}
