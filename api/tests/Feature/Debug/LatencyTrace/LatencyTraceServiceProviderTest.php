<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\LatencyTraceServiceProvider;
use App\Debug\LatencyTrace\TraceController;
use App\Debug\LatencyTrace\TraceRecorder;
use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\Events\CommandExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * 環境による有効・無効。`app()->environment()` を書き換えて登録し直す方式にはせず、
 * 登録処理（環境を引数で受けるクラスメソッド）を、空のアプリに対して環境を変えて呼ぶ。
 */
class LatencyTraceServiceProviderTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function disabledEnvironments(): array
    {
        return ['production' => ['production'], 'qa' => ['qa'], 'staging' => ['staging'], '空' => ['']];
    }

    #[Test]
    #[DataProvider('disabledEnvironments')]
    public function local_testing_以外では何も登録されずルートは_404(string $environment): void
    {
        $app = $this->bareApp();

        $this->assertFalse(LatencyTraceServiceProvider::registerFor($app, $environment));

        $this->assertFalse($app->bound(TraceRecorder::class));
        $this->assertFalse($app->bound(TraceStore::class));
        $this->assertCount(0, $app->make('router')->getRoutes());
        $this->assertNoListeners($app);

        // booted のコールバックも足されない（ヘッダーが付いても何も起きない）
        $app->boot();
        $this->assertFalse($app->bound(TraceRecorder::class));

        $this->expectException(NotFoundHttpException::class);
        $app->make('router')->getRoutes()->match(Request::create('/api/debug/latency-trace/get', 'POST'));
    }

    #[Test]
    #[DataProvider('enabledEnvironments')]
    public function local_testing_では記録クラスとルートが登録される(string $environment): void
    {
        $app = $this->bareApp();

        $this->assertTrue(LatencyTraceServiceProvider::registerFor($app, $environment));

        $this->assertTrue($app->bound(TraceRecorder::class));
        $this->assertTrue($app->bound(TraceStore::class));

        $route = $app->make('router')->getRoutes()->match(Request::create('/api/debug/latency-trace/get', 'POST'));
        $this->assertSame(TraceController::class.'@get', ltrim($route->getActionName(), '\\'));
        // 登録しただけではリスナーは付かない（付くのはヘッダーのあるリクエストの begin() だけ）
        $this->assertNoListeners($app);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function enabledEnvironments(): array
    {
        return ['local' => ['local'], 'testing' => ['testing']];
    }

    #[Test]
    public function 有効な環境の判定(): void
    {
        $this->assertTrue(LatencyTraceServiceProvider::isEnabledFor('local'));
        $this->assertTrue(LatencyTraceServiceProvider::isEnabledFor('testing'));
        $this->assertFalse(LatencyTraceServiceProvider::isEnabledFor('production'));
        $this->assertFalse(LatencyTraceServiceProvider::isEnabledFor('qa'));
    }

    #[Test]
    public function 実アプリは_testing_で登録済み(): void
    {
        $this->assertTrue($this->app->bound(TraceRecorder::class));
        $this->assertNotNull($this->app->make('router')->getRoutes()->getByName('debug.latency-trace.get'));
    }

    private function bareApp(): Application
    {
        $app = new Application(base_path());
        // routesAreCached() が使う（実アプリでは FilesystemServiceProvider が束ねる）
        $app->instance('files', new Filesystem);

        return $app;
    }

    private function assertNoListeners(Application $app): void
    {
        $events = $app->make('events');

        foreach ([QueryExecuted::class, CommandExecuted::class, CacheHit::class] as $event) {
            $this->assertSame([], $events->getListeners($event));
        }
    }
}
