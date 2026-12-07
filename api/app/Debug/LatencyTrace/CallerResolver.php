<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

/**
 * 呼び出し元（リポジトリ相対の `ファイル:行`）と、その上の数フレーム（呼び出し階層）を取る。
 *
 * 取るのは `app/`（api 起点の相対）と `packages/`（リポジトリのルート起点の相対）のフレームだけ。
 * `vendor/`・記録クラス自身（`app/Debug/LatencyTrace/`）は除く。絶対パスは返さない。
 * `app/`・`packages/` に無いときだけ `tests/` のフレームを使う（テストから直接呼んだとき）。
 */
final class CallerResolver
{
    public const STACK_DEPTH = 3;

    private readonly string $apiBase;

    private readonly string $repoRoot;

    public function __construct(?string $apiBase = null, ?string $repoRoot = null)
    {
        $this->apiBase = rtrim($apiBase ?? (realpath(base_path()) ?: base_path()), '/');
        $this->repoRoot = rtrim($repoRoot ?? (realpath(base_path('..')) ?: base_path('..')), '/');
    }

    /**
     * @return array{caller: ?string, stack: list<string>}
     */
    public function capture(): array
    {
        return $this->fromFrames(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40));
    }

    /**
     * @param  array<int, array<string, mixed>>  $frames
     * @return array{caller: ?string, stack: list<string>}
     */
    public function fromFrames(array $frames): array
    {
        $primary = [];
        $fallback = [];

        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;

            if (! is_string($file) || ! is_int($line)) {
                continue;
            }

            $relative = $this->relativize($file);

            if ($relative === null) {
                continue;
            }

            $entry = $relative['path'].':'.$line;

            if ($relative['kind'] === 'tests') {
                $fallback[] = $entry;
            } else {
                $primary[] = $entry;
            }
        }

        $entries = $primary !== [] ? $primary : $fallback;
        $entries = array_values(array_unique($entries));

        if ($entries === []) {
            return ['caller' => null, 'stack' => []];
        }

        return [
            'caller' => $entries[0],
            'stack' => array_slice($entries, 1, self::STACK_DEPTH),
        ];
    }

    /**
     * @return array{path: string, kind: string}|null
     */
    private function relativize(string $file): ?array
    {
        $appDir = $this->apiBase.'/app/';
        $packagesDir = $this->repoRoot.'/packages/';
        $testsDir = $this->apiBase.'/tests/';

        if (str_starts_with($file, $appDir)) {
            if (str_starts_with($file, $appDir.'Debug/LatencyTrace/')) {
                return null;
            }

            return ['path' => substr($file, strlen($this->apiBase) + 1), 'kind' => 'app'];
        }

        if (str_starts_with($file, $packagesDir)) {
            if (str_contains($file, '/vendor/')) {
                return null;
            }

            return ['path' => substr($file, strlen($this->repoRoot) + 1), 'kind' => 'packages'];
        }

        if (str_starts_with($file, $testsDir)) {
            return ['path' => substr($file, strlen($this->apiBase) + 1), 'kind' => 'tests'];
        }

        return null;
    }
}
