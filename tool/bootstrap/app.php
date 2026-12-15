<?php

use App\Http\Middleware\EnsurePageAccess;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ロードバランサの背後で、クライアントの IP・スキームを X-Forwarded-* から読む（TRUSTED_PROXIES。未設定なら信頼しない）
        $middleware->trustProxies(
            at: TrustedProxies::fromEnv(env('TRUSTED_PROXIES')),
            headers: TrustedProxies::headers(),
        );

        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        // スーパー管理者だけを通す（アカウント管理・マスターの書き込み。routes/web.php）
        $middleware->alias([
            'super.admin' => EnsureSuperAdmin::class,
            // ページ ID の許可を持つアカウントだけを通す（担当者のロールの許可リスト。PR 1 時点ではルートに付けていない）
            'page.access' => EnsurePageAccess::class,
        ]);
        // ルートモデルバインディング（存在しない ID で 404）より前に判定する。後ろだと、担当者にロール・ページの ID の有無が分かってしまう
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureSuperAdmin::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsurePageAccess::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

// Load environment variables from project root
// Docker では /var/www、チェックアウト上ではリポジトリ直下を指す。
// 絶対パスで書くとCIのようにDocker外で動かしたときに .env が見つからない
$app->useEnvironmentPath(dirname($app->basePath()));

return $app;
