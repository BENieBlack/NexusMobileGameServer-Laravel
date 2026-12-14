<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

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
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

// Load environment variables from project root
// Docker では /var/www、チェックアウト上ではリポジトリ直下を指す。
// 絶対パスで書くとCIのようにDocker外で動かしたときに .env が見つからない
$app->useEnvironmentPath(dirname($app->basePath()));

return $app;
