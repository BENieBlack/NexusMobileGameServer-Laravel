<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\CallerResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CallerResolverTest extends TestCase
{
    private const API = '/srv/repo/api';

    private const ROOT = '/srv/repo';

    #[Test]
    public function app_のフレームは_api_起点の相対パスになる(): void
    {
        $result = $this->resolver()->fromFrames([
            ['file' => self::API.'/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 10],
            ['file' => self::API.'/app/Debug/LatencyTrace/TraceRecorder.php', 'line' => 5],
            ['file' => self::API.'/app/Repositories/System/SysDeployRepository.php', 'line' => 72],
            ['file' => self::API.'/app/Persistence/CurrentMasterVersion.php', 'line' => 47],
            ['file' => self::API.'/vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php', 'line' => 1],
            ['file' => self::API.'/app/Http/Middleware/ResolveMasterVersion.php', 'line' => 20],
        ]);

        $this->assertSame('app/Repositories/System/SysDeployRepository.php:72', $result['caller']);
        $this->assertSame([
            'app/Persistence/CurrentMasterVersion.php:47',
            'app/Http/Middleware/ResolveMasterVersion.php:20',
        ], $result['stack']);
    }

    #[Test]
    public function packages_のフレームは_repo_ルート起点の相対パスになる(): void
    {
        $result = $this->resolver()->fromFrames([
            ['file' => self::API.'/vendor/laravel/framework/src/Illuminate/Database/Eloquent/Builder.php', 'line' => 3],
            ['file' => self::ROOT.'/packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php', 'line' => 62],
            ['file' => self::API.'/app/Repositories/Master/MstItemRepository.php', 'line' => 15],
        ]);

        $this->assertSame('packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php:62', $result['caller']);
        $this->assertSame(['app/Repositories/Master/MstItemRepository.php:15'], $result['stack']);
    }

    #[Test]
    public function 保存する値に絶対パスが入らない(): void
    {
        $result = $this->resolver()->fromFrames([
            ['file' => self::API.'/app/A.php', 'line' => 1],
            ['file' => self::ROOT.'/packages/nexus-x/src/B.php', 'line' => 2],
            ['file' => '/usr/local/lib/php/C.php', 'line' => 3],
            ['file' => self::ROOT.'/packages/nexus-x/vendor/z/D.php', 'line' => 4],
        ]);

        foreach ([$result['caller'], ...$result['stack']] as $entry) {
            $this->assertIsString($entry);
            $this->assertStringStartsNotWith('/', $entry);
            $this->assertStringNotContainsString('/srv/repo', $entry);
        }

        $this->assertCount(1, $result['stack']);
    }

    #[Test]
    public function app_と_packages_が無いときだけ_tests_のフレームを使う(): void
    {
        $resolver = $this->resolver();

        $this->assertSame('tests/Feature/X.php:9', $resolver->fromFrames([
            ['file' => self::API.'/tests/Feature/X.php', 'line' => 9],
        ])['caller']);

        $this->assertSame('app/A.php:1', $resolver->fromFrames([
            ['file' => self::API.'/tests/Feature/X.php', 'line' => 9],
            ['file' => self::API.'/app/A.php', 'line' => 1],
        ])['caller']);
    }

    #[Test]
    public function 見つからないときは_null(): void
    {
        $this->assertSame(['caller' => null, 'stack' => []], $this->resolver()->fromFrames([
            ['file' => self::API.'/vendor/x.php', 'line' => 1],
            ['function' => 'x'],
        ]));
    }

    private function resolver(): CallerResolver
    {
        return new CallerResolver(self::API, self::ROOT);
    }
}
