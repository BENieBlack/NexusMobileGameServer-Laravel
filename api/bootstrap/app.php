<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Exceptions\GameException;
use App\Http\Middleware\CheckMaintenance;
use App\Http\Middleware\CheckMasterHash;
use App\Http\Middleware\LockPlayerRequest;
use App\Http\Middleware\ResolveBroadcastUser;
use App\Http\Middleware\ResolveLanguage;
use App\Http\Middleware\ResolveMasterVersion;
use App\Http\Middleware\ResolvePlatform;
use App\Http\Middleware\VerifyAdminToken;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use NexusSecurity\Middleware\IdempotencyMiddleware;
use NexusSecurity\Middleware\ThrottleAuth;
use NexusSecurity\Middleware\ThrottlePublicRead;
use NexusSecurity\Middleware\ThrottleSignUp;
use NexusSecurity\Middleware\VerifyAccessToken;
use NexusSecurity\Middleware\VerifyClientSignature;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // /broadcasting/auth はプレイヤーのアクセストークンで認証する。
    // withRouting(channels:) だと web ミドルウェアで登録され、auth.token が掛からない
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'middleware' => ['auth.token', ResolveBroadcastUser::class],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // ロードバランサの背後で、クライアントの IP・スキームを X-Forwarded-* から読む（TRUSTED_PROXIES。未設定なら信頼しない）
        $middleware->trustProxies(
            at: TrustedProxies::fromEnv(env('TRUSTED_PROXIES')),
            headers: TrustedProxies::headers(),
        );

        // 全APIリクエストでAccept-Languageから言語を解決する
        $middleware->api(prepend: [
            ResolveLanguage::class,
            CheckMasterHash::class,
        ]);

        // ミドルウェアエイリアスを登録
        $middleware->alias([
            'auth.token' => VerifyAccessToken::class,
            'auth.admin' => VerifyAdminToken::class,
            'idempotency' => IdempotencyMiddleware::class,
            'player.lock' => LockPlayerRequest::class,
            'client.signature' => VerifyClientSignature::class,
            'throttle.signup' => ThrottleSignUp::class,
            'throttle.auth' => ThrottleAuth::class,
            'throttle.public' => ThrottlePublicRead::class,
            'maintenance' => CheckMaintenance::class,
            'platform' => ResolvePlatform::class,
            'master.version' => ResolveMasterVersion::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // GameExceptionはビジネスロジックエラーとしてHTTP 299 + error_codeで返す。
        //
        // 通常は _BaseController::execute() が捕捉するが、
        // Controllerが execute() の外で投げる場合（商品が見つからない、認証情報が無い等）は
        // ここを通る。拾わないとスタックトレース付きの500になり、
        // クライアントがエラー種別を判別できない。
        //
        // 変換の規則は App\Exceptions\ApiExceptionRenderer に集約している
        // （_BaseController と同じ処理）。GameException 以外は Laravel 標準の描画に任せる。
        $exceptions->render(
            fn (GameException $e) => app(ApiExceptionRenderer::class)->renderGameException($e)
        );
    })->create();

// Load environment variables from project root
// Use parent directory of api folder (one level up from basePath)
$app->useEnvironmentPath(dirname($app->basePath()));

return $app;
