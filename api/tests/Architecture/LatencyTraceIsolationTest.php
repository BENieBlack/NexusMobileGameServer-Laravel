<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * api-trace の記録の仕組み（App\Debug\LatencyTrace）は開発ツール。業務コードから参照しない。
 *
 * 参照してよいのは bootstrap/providers.php（プロバイダの登録）だけ（走査から除く）。
 * 業務コードが参照すると、production で登録されないクラスに依存して落ちる。
 */
class LatencyTraceIsolationTest extends TestCase
{
    private const PATTERN = '/App\\\\Debug\b|\bDebug\\\\LatencyTrace/';

    #[Test]
    public function app_の_debug_の外とパッケージから参照していない(): void
    {
        $violations = [];

        foreach ([base_path('app'), base_path('../packages'), base_path('routes'), base_path('config'), base_path('bootstrap'), base_path('database'), base_path('resources')] as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $path = str_replace('\\', '/', $file->getPathname());

                if (str_contains($path, '/app/Debug/') || str_contains($path, '/vendor/') || str_contains($path, '/node_modules/')) {
                    continue;
                }

                // bootstrap/providers.php は登録のために参照してよい
                if (str_ends_with($path, '/bootstrap/providers.php')) {
                    continue;
                }

                // `Debug\LatencyTrace`・`use App\Debug;` + `Debug\…`・`App\Debug` の別名のどれでも検出する
                if (preg_match(self::PATTERN, (string) file_get_contents($file->getPathname())) === 1) {
                    $violations[] = $path;
                }
            }
        }

        $this->assertSame([], $violations, 'App\Debug\LatencyTrace を app/Debug の外から参照している');
    }

    #[Test]
    public function プロバイダの登録は_bootstrap_providers_だけにある(): void
    {
        $this->assertStringContainsString('LatencyTraceServiceProvider::class', (string) file_get_contents(base_path('bootstrap/providers.php')));
    }

    #[Test]
    public function 検出の正規表現は_use_の別名形も拾う(): void
    {
        foreach (['use App\\Debug\\LatencyTrace\\TraceStore;', 'use App\\Debug;', '\\App\\Debug\\X::y()', 'new Debug\\LatencyTrace\\X'] as $code) {
            $this->assertSame(1, preg_match(self::PATTERN, $code), $code);
        }

        $this->assertSame(0, preg_match(self::PATTERN, 'use App\\Domain\\Debugger;'));
    }
}
