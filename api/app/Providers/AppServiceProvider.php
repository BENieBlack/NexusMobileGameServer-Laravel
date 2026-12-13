<?php

namespace App\Providers;

use App\Exceptions\GameErrorCode;
use App\Persistence\ApiSession;
use App\Persistence\CurrentMasterVersion;
use App\Persistence\DirectWriteGuard;
use App\Repositories\System\DeployRepositoryAdapter;
use App\Repositories\System\SysMaintenanceRepository;
use App\Repositories\System\SysPlayerDeviceRepository;
use App\Repositories\System\SysPlayerTokenRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Nexus\Core\Repositories\PlayerDeviceRepositoryInterface;
use Nexus\Core\UnitOfWork\Contracts\PlayerSessionResolverInterface;
use NexusAuth\Contracts\ExternalIdTokenVerifierInterface;
use NexusAuth\Contracts\TokenRepositoryInterface;
use NexusAuth\Services\JwksIdTokenVerifier;
use NexusAuth\Services\PlayerAuthService;
use NexusAuth\Services\TokenService;
use NexusAuth\Services\TokenValidator;
use NexusSecurity\Contracts\PlayerSessionInterface;
use NexusSecurity\Contracts\TokenValidatorInterface;
use NexusVersion\Repositories\DeployRepositoryInterface;
use NexusVersion\Repositories\MaintenanceRepositoryInterface;

/**
 * アプリの基盤（認証・マスター版・セッション・起動時の共通設定）
 *
 * Repository の bind は RepositoryServiceProvider、ドメインの公開 API・イベント・配送・
 * ログインボーナス戦略は DomainServiceProvider に置く。
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ==========================================
        // NexusAuth Package Bindings
        // ==========================================

        // Repository interfaces
        $this->app->bind(PlayerDeviceRepositoryInterface::class, SysPlayerDeviceRepository::class);
        $this->app->bind(TokenRepositoryInterface::class, SysPlayerTokenRepository::class);

        // TokenService
        //
        // singletonではなくscopedを使う。TokenServiceはSystem配下のRepositoryを
        // コンストラクタで受け取って持ち続けるため、singletonにすると
        // Octaneやキューワーカーでリクエストを跨いでインスタンスが残り、
        // 別プレイヤーのキャッシュを持ち越してしまう
        $this->app->scoped(TokenService::class, function ($app) {
            return new TokenService(
                tokenRepository: $app->make(TokenRepositoryInterface::class),
                appKey: config('app.key'),
                accessTokenExpiration: 3600, // 1時間
                refreshTokenExpirationDays: 30, // 30日
            );
        });

        // PlayerAuthService
        $this->app->bind(PlayerAuthService::class);

        // 外部アカウント（Apple / Google）のIDトークン検証（データ引き継ぎ）
        // 持つのはHTTPクライアントとキャッシュだけで、リクエストをまたいで残しても問題ない
        $this->app->singleton(ExternalIdTokenVerifierInterface::class, fn ($app) => new JwksIdTokenVerifier(
            http: $app->make(HttpFactory::class),
            cache: $app->make('cache.store'),
            providers: config('account_transfer.external_providers'),
            cacheSeconds: (int) config('account_transfer.jwks_cache_seconds'),
        ));

        // ==========================================
        // NexusVersion Package Bindings
        // ==========================================

        // Repository interfaces
        // リクエスト頭で固定した「いまの版」（リクエスト単位。db.md 8.1）
        $this->app->scoped(CurrentMasterVersion::class);

        // 直接書き込みの検査（detect / narrow）の状態。リクエストごとに空から始めるので scoped
        $this->app->scoped(DirectWriteGuard::class);
        $this->app->bind(DeployRepositoryInterface::class, DeployRepositoryAdapter::class);
        $this->app->bind(MaintenanceRepositoryInterface::class, SysMaintenanceRepository::class);
        // ==========================================
        // Security Package Bindings
        // ==========================================

        // セキュリティミドルウェアパッケージ用のインターフェースバインディング
        $this->app->bind(TokenValidatorInterface::class, TokenValidator::class);

        // P2-5: ApiSessionをscopedバインドに変更（リクエストスコープ）
        // リクエストごとに新しいインスタンスを生成し、リクエスト内では同一インスタンスを共有
        $this->app->scoped(PlayerSessionInterface::class, ApiSession::class);

        // Unit of Work パッケージ用のPlayerSessionResolverInterfaceバインディング
        $this->app->scoped(PlayerSessionResolverInterface::class, ApiSession::class);

        // ApiSessionクラス自体もscopedバインドとして登録
        $this->app->scoped(ApiSession::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 文字列（string / varchar）の既定の長さ。255 文字（TEXT 列は対象外）。
        // utf8mb4 は 1 文字 4 バイトで、InnoDB の索引キー長の上限は 3072 バイト（= 768 文字）。
        // 1 つの索引（主キー・unique・index）に入れる string 列の長さの合計が 768 文字以内に収まるようにする。
        // 255 文字だと 3 列までなら収まる（3 列 unique = 3060 バイト。4 列目を足すと超える）。
        Schema::defaultStringLength(255);

        // リレーションの遅延読み込み（1件ごとにSELECTが走るN+1）を、本番以外では例外にする。
        // リレーションを使うときは、Repository で with() して先に読む
        Model::preventLazyLoading(! $this->app->isProduction());
        // Load migrations from subdirectories
        $this->loadMigrationsFrom([
            database_path('migrations/master'),
            database_path('migrations/system'),
        ]);
        // ==========================================
        // Slack Error Notification - Ignore Error Codes
        // ==========================================

        // Slack通知をしないエラーコードを設定する。
        // ユーザー起因の想定内エラー（認証失敗・入力ミス等）を除外することで
        // 通知のノイズを減らす。
        config(['security.slack_ignore_error_codes' => [
            // 認証関連（ユーザー起因の想定内エラー）
            GameErrorCode::AUTHENTICATION_FAILED,     // 10001
            GameErrorCode::PLAYER_NOT_FOUND,          // 10002
            GameErrorCode::INVALID_TOKEN,             // 10003

            // バリデーション・パラメータエラー
            GameErrorCode::INVALID_PARAMETER,         // 99001
            GameErrorCode::VALIDATION_FAILED,         // 99002
        ]]);
    }
}
