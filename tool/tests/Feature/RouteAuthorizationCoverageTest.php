<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePageAccess;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Support\AdminPage;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ルートの付け漏れの検出（設計 9 節 (a)〜(f)）
 *
 * PR 1 の時点では、web.php のルートに page.access を付けていない。そのため:
 * - 検査の仕組み（inspect() と usedPageIds()）を、テスト用に登録したルートで確かめる（このファイルの上半分。常に有効）
 * - 実ルートへの適用は、いま成り立つ検査（(a) 除外、(b) auth、(d) 引数が enum、(e) excludedMiddleware が空）だけ有効
 * - 実ルートの (c)「page.access か super.admin が付く」と (f)「enum の全値が使われる」は、PR 4（全ルートに page.access を付ける）で
 *   `実ルートの全検査` の markTestSkipped を外して有効にする
 */
class RouteAuthorizationCoverageTest extends TestCase
{
    private const TEST_PREFIX = '__coverage_test/';

    /** 認証なしで開けるルート（(メソッド, URI) の明示リスト。guest を持つかどうかのような条件にしない） */
    private const UNAUTHENTICATED = ['GET /login', 'POST /login', 'GET /up'];

    /** auth だけでよいルート（権限が無くてもログアウトでき、/ は行き先を振り分けるだけ） */
    private const AUTH_ONLY = ['POST /logout', 'GET /'];

    /**
     * 検査の仕組み。違反を文字列の配列で返す（空なら問題なし）
     *
     * @param  iterable<RoutingRoute>  $routes
     * @param  list<string>  $unauthenticated  「METHOD /uri」（HEAD 除去・先頭 / 付きの形）
     * @param  list<string>  $authOnly
     * @param  bool  $requireGate  false なら (c) を検査しない（PR 1 の実ルート用）
     * @return list<string>
     */
    private function inspect(iterable $routes, array $unauthenticated, array $authOnly, bool $requireGate): array
    {
        $violations = [];

        foreach ($routes as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $middleware = $this->middlewareOf($route);

            // (e) 除外されたミドルウェアが無い（withoutMiddleware の抜け道を塞ぐ）
            if ($route->excludedMiddleware() !== []) {
                $violations[] = "(e) {$uri}: excludedMiddleware が空でない";
            }

            // (d) page.access の引数が全部 enum の値
            foreach ($this->pageAccessArguments($middleware) as $argument) {
                if (AdminPage::tryFrom($argument) === null) {
                    $violations[] = "(d) {$uri}: page.access の引数 {$argument} が AdminPage に無い";
                }
            }

            foreach ($methods as $method) {
                $key = "{$method} {$uri}";

                // (a) 除外は明示リストだけ
                if (in_array($key, $unauthenticated, true)) {
                    continue;
                }

                // (b) 除外以外は auth が付く（page.access・super.admin は未認証を弾かない）
                if (! $this->hasMiddleware($middleware, Authenticate::class)) {
                    $violations[] = "(b) {$key}: auth が付いていない";
                }

                // (c) auth だけでよいリスト以外は、page.access か super.admin が付く
                if ($requireGate
                    && ! in_array($key, $authOnly, true)
                    && ! $this->hasMiddleware($middleware, EnsurePageAccess::class)
                    && ! $this->hasMiddleware($middleware, EnsureSuperAdmin::class)) {
                    $violations[] = "(c) {$key}: page.access も super.admin も付いていない";
                }
            }
        }

        return $violations;
    }

    /**
     * (f) ルートに使われている page.access のページ ID（値）の一覧
     *
     * @param  iterable<RoutingRoute>  $routes
     * @return list<string>
     */
    private function usedPageIds(iterable $routes): array
    {
        $used = [];
        foreach ($routes as $route) {
            foreach ($this->pageAccessArguments($this->middlewareOf($route)) as $argument) {
                $used[$argument] = true;
            }
        }

        return array_keys($used);
    }

    /**
     * グループ・別名を展開した後のミドルウェア（除外分は取り除かれる）
     *
     * @return list<string>
     */
    private function middlewareOf(RoutingRoute $route): array
    {
        // 別名・グループはルーターに HTTP カーネルが登録する（カーネルの生成が先に要る）
        app(Kernel::class);
        $router = app('router');

        return array_values(array_filter(
            $router->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware()),
            'is_string',
        ));
    }

    /**
     * @param  list<string>  $middleware
     */
    private function hasMiddleware(array $middleware, string $class): bool
    {
        foreach ($middleware as $name) {
            if ($name === $class || str_starts_with($name, $class.':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string>
     */
    private function pageAccessArguments(array $middleware): array
    {
        $arguments = [];
        foreach ($middleware as $name) {
            if (str_starts_with($name, EnsurePageAccess::class.':')) {
                array_push($arguments, ...explode(',', substr($name, strlen(EnsurePageAccess::class) + 1)));
            }
        }

        return $arguments;
    }

    /**
     * @return list<RoutingRoute>
     */
    private function registeredCoverageRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route): bool => str_starts_with($route->uri(), self::TEST_PREFIX),
        ));
    }

    /**
     * @return list<RoutingRoute>
     */
    private function realRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route): bool => ! str_starts_with($route->uri(), self::TEST_PREFIX),
        ));
    }

    private function register(string $method, string $path, array|string $middleware): RoutingRoute
    {
        return Route::match([$method], self::TEST_PREFIX.$path, fn () => new Response('ok'))->middleware($middleware);
    }

    // ---- 検査の仕組み（テスト用に登録したルートで確かめる） ----

    #[Test]
    public function 仕組み_正しく付けたルートは違反にならない(): void
    {
        $this->register('GET', 'ok-single', ['web', 'auth', 'page.access:dashboard']);
        $this->register('POST', 'ok-multi', ['web', 'auth', 'page.access:master.import,master.switch,master.maintenance']);
        $this->register('GET', 'ok-super', ['web', 'auth', 'super.admin']);

        $this->assertSame([], $this->inspect($this->registeredCoverageRoutes(), [], [], true));
    }

    #[Test]
    public function 仕組み_authが無いルートを検出する(): void
    {
        $this->register('GET', 'no-auth', ['web', 'page.access:dashboard']);

        $violations = $this->inspect($this->registeredCoverageRoutes(), [], [], true);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('(b) GET /'.self::TEST_PREFIX.'no-auth', $violations[0]);
    }

    #[Test]
    public function 仕組み_authだけで_権限のミドルウェアが無いルートを検出する(): void
    {
        $this->register('GET', 'auth-only', ['web', 'auth']);

        $violations = $this->inspect($this->registeredCoverageRoutes(), [], [], true);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('(c) GET /'.self::TEST_PREFIX.'auth-only', $violations[0]);
        // PR 1 の実ルート用に (c) を外すと、同じルートは違反にならない
        $this->assertSame([], $this->inspect($this->registeredCoverageRoutes(), [], [], false));
    }

    #[Test]
    public function 仕組み_authだけでよい明示リストは_c_の対象外(): void
    {
        $this->register('POST', 'logout-like', ['web', 'auth']);

        $this->assertSame([], $this->inspect($this->registeredCoverageRoutes(), [], ['POST /'.self::TEST_PREFIX.'logout-like'], true));
    }

    #[Test]
    public function 仕組み_ページ_idがenumに無い引数を検出する(): void
    {
        $this->register('GET', 'bogus', ['web', 'auth', 'page.access:dashboard,no.such.page']);

        $violations = $this->inspect($this->registeredCoverageRoutes(), [], [], true);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('(d)', $violations[0]);
        $this->assertStringContainsString('no.such.page', $violations[0]);
    }

    #[Test]
    public function 仕組み_without_middlewareで外したルートを検出する(): void
    {
        $this->register('GET', 'excluded', ['web', 'auth', 'page.access:dashboard'])->withoutMiddleware(EnsurePageAccess::class);

        $violations = $this->inspect($this->registeredCoverageRoutes(), [], [], true);

        $this->assertNotEmpty(array_filter($violations, fn (string $v): bool => str_starts_with($v, '(e)')), implode("\n", $violations));
    }

    #[Test]
    public function 仕組み_guestだけのルートは明示リストに無ければ検出し_リストにあれば除外する(): void
    {
        $this->register('GET', 'guest-page', ['web', 'guest']);

        $violations = $this->inspect($this->registeredCoverageRoutes(), [], [], true);
        $this->assertStringContainsString('(b) GET /'.self::TEST_PREFIX.'guest-page', implode("\n", $violations));

        $this->assertSame([], $this->inspect($this->registeredCoverageRoutes(), ['GET /'.self::TEST_PREFIX.'guest-page'], [], true));
    }

    #[Test]
    public function 仕組み_hea_d除去と先頭スラッシュの正規化で比較する(): void
    {
        // Route::get は GET|HEAD になる。リストは HEAD を含まず、先頭 / 付き
        Route::get(self::TEST_PREFIX.'norm', fn () => new Response('ok'))->middleware(['web']);
        $route = $this->registeredCoverageRoutes()[0];
        $this->assertContains('HEAD', $route->methods());
        $this->assertStringStartsNotWith('/', $route->uri());

        $this->assertSame([], $this->inspect([$route], ['GET /'.self::TEST_PREFIX.'norm'], [], true));
        // HEAD 付き・先頭 / 無しのキーでは除外されない
        $this->assertNotSame([], $this->inspect([$route], ['GET|HEAD '.self::TEST_PREFIX.'norm'], [], true));
        $this->assertNotSame([], $this->inspect([$route], ['GET '.self::TEST_PREFIX.'norm'], [], true));
    }

    #[Test]
    public function 仕組み_使われているページ_idを集められ_未使用の_idが分かる(): void
    {
        $this->register('GET', 'used-a', ['web', 'auth', 'page.access:dashboard']);
        $this->register('POST', 'used-b', ['web', 'auth', 'page.access:master.import,master.switch']);

        $used = $this->usedPageIds($this->registeredCoverageRoutes());

        $this->assertEqualsCanonicalizing(['dashboard', 'master.import', 'master.switch'], $used);
        $unused = array_diff(AdminPage::values(), $used);
        $this->assertContains('player.list', $unused);
        $this->assertNotContains('dashboard', $unused);
    }

    // ---- 実ルート ----

    #[Test]
    public function 実ルート_除外と_auth_と_excluded_middleware_と_page_access_の引数(): void
    {
        // (a)(b)(d)(e)。(c) は PR 1 では付けていないので検査しない
        $violations = $this->inspect($this->realRoutes(), self::UNAUTHENTICATED, self::AUTH_ONLY, false);

        $this->assertSame([], $violations, implode("\n", $violations));
    }

    #[Test]
    public function 実ルート_storage_localが登録されていない(): void
    {
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }

    #[Test]
    public function 実ルート_inertiaのdevtoolsはlocal以外では登録されない(): void
    {
        // vendor（inertia-laravel の DevTools）が、local だけ認証なしの GET を登録する（設計 3.5）。
        // 本番・QA・testing で登録されないことを固定する。local の扱いは人の判断事項（PR 本文）
        $paths = [];
        foreach ($this->realRoutes() as $route) {
            $paths[] = $route->uri();
        }
        $devtools = array_filter($paths, fn (string $uri): bool => str_starts_with(ltrim($uri, '/'), '_inertia/devtools'));

        if (app()->environment('local')) {
            $this->markTestSkipped('local では devtools が登録される（設計 3.5）');
        }
        $this->assertSame([], array_values($devtools));
    }

    #[Test]
    public function 実ルート_認証なしの明示リストが実在する(): void
    {
        // リストの typo（検査をすり抜ける）を防ぐ。(メソッド, URI) が実在すること
        $existing = [];
        foreach ($this->realRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $existing[] = $method.' /'.ltrim($route->uri(), '/');
            }
        }

        foreach ([...self::UNAUTHENTICATED, ...self::AUTH_ONLY] as $key) {
            $this->assertContains($key, $existing, "{$key} が実ルートに無い");
        }
    }

    #[Test]
    public function 実ルートの全検査(): void
    {
        // PR 4 で有効にする: 次の markTestSkipped を外す。
        // 全ルートに page.access か super.admin を付けた後、(c) と (f) が成り立つ
        $this->markTestSkipped('PR 4（全ルートへの page.access の付与）で有効にする。いまは (c)(f) が成り立たない');

        $routes = $this->realRoutes();

        $violations = $this->inspect($routes, self::UNAUTHENTICATED, self::AUTH_ONLY, true);
        $this->assertSame([], $violations, implode("\n", $violations));

        $unused = array_diff(AdminPage::values(), $this->usedPageIds($routes));
        $this->assertSame([], array_values($unused), '使われていないページ ID: '.implode(', ', $unused));
    }
}
