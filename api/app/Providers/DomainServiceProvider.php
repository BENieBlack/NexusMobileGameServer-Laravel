<?php

namespace App\Providers;

use App\Broadcasting\ReverbNotificationDispatcher;
use App\Domain\Album\Handlers\AlbumRecordingDeliveryHandler;
use App\Domain\Diamond\Services\ApiSessionPlatformProvider;
use App\Domain\Equipment\Contracts\EquipmentExperienceInterface;
use App\Domain\Equipment\Services\EquipmentLevelService;
use App\Domain\Gacha\Contracts\GachaLoginInterface;
use App\Domain\Gacha\Services\GachaLoginService;
use App\Domain\InAppPurchase\Contracts\DiamondBalanceInterface;
use App\Domain\InAppPurchase\Services\InAppPurchaseDiamondBalanceService;
use App\Domain\Information\Contracts\InformationListInterface;
use App\Domain\Information\Services\InformationListService;
use App\Domain\Item\Contracts\ItemInventoryInterface;
use App\Domain\Item\Services\ItemGranterAdapter;
use App\Domain\Item\Services\ItemService;
use App\Domain\Item\Support\WalletItemMigrator;
use App\Domain\Login\Services\ComeBackLoginBonusService;
use App\Domain\Login\Services\LoginBonusService;
use App\Domain\Login\Services\VipLoginBonusService;
use App\Domain\LoginBonus\Contracts\LoginBonusCalendarInterface;
use App\Domain\LoginBonus\Contracts\VipLoginBonusReceiveRecorderInterface;
use App\Domain\LoginBonus\Services\LoginBonusCalendarService;
use App\Domain\LoginBonus\Services\VipLoginBonusReceiveRecordService;
use App\Domain\Mission\Listeners\RecordMissionProgressOnUnitLevelUp;
use App\Domain\MstConfig\Contracts\MstConfigReaderInterface;
use App\Domain\MstConfig\Services\MstConfigService;
use App\Domain\Notification\Listeners\NotifyOnFriendApplyAccepted;
use App\Domain\Notification\Listeners\NotifyOnFriendApplySent;
use App\Domain\Notification\Listeners\NotifyOnGuildApplyAccepted;
use App\Domain\Notification\Listeners\NotifyOnGuildApplyRejected;
use App\Domain\Notification\Listeners\NotifyOnGuildApplySent;
use App\Domain\Notification\Listeners\NotifyOnGuildMemberLeft;
use App\Domain\Player\Contracts\InitialGrantInterface;
use App\Domain\Player\Services\ExperienceGranterAdapter;
use App\Domain\Player\Services\InitialGrantService;
use App\Domain\Player\Services\PlayerLevelServiceAdapter;
use App\Domain\Sharding\Contracts\ShardAssignerInterface;
use App\Domain\Sharding\Services\ShardAssignmentService;
use App\Domain\Stamina\Contracts\StaminaInitializerInterface;
use App\Domain\Stamina\Listeners\RecoverStaminaOnPlayerLevelUp;
use App\Domain\Stamina\Services\StaminaGranterAdapter;
use App\Domain\Stamina\Services\StaminaInitializerService;
use App\Domain\Stamina\Services\StaminaRecoveryIntervalAdapter;
use App\Domain\Trade\Services\TradeCostPayerAdapter;
use App\Domain\Unit\Contracts\UnitExperienceInterface;
use App\Domain\Unit\Services\UnitLevelService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Nexus\Core\Resource\Events\UnitLeveledUp;
use Nexus\Core\ResourceDelivery\Contracts\DefaultPlatformProviderInterface;
use Nexus\Core\ResourceDelivery\Contracts\ExperienceGranterInterface;
use Nexus\Core\ResourceDelivery\Contracts\ItemGranterInterface;
use Nexus\Core\ResourceDelivery\Contracts\StaminaGranterInterface;
use Nexus\Core\ResourceDelivery\Handlers\CurrencyDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\DiamondDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\EquipmentDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\ExperienceDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\ItemDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\NaturalResourceDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\PointsDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\ResourceDeliveryHandlerInterface;
use Nexus\Core\ResourceDelivery\Handlers\StaminaDeliveryHandler;
use Nexus\Core\ResourceDelivery\Handlers\UnitDeliveryHandler;
use Nexus\Core\ResourceDelivery\Managers\ResourceDeliveryManager;
use Nexus\Core\ResourceDelivery\Managers\ResourceDeliveryManagerInterface;
use Nexus\Core\ResourceDelivery\Services\ResourceDeliveryService;
use NexusAlbum\Services\AlbumService;
use NexusEvent\Services\EventPeriodResolver;
use NexusFriend\Events\FriendApplyAccepted;
use NexusFriend\Events\FriendApplySent;
use NexusGuild\Events\GuildApplyAccepted;
use NexusGuild\Events\GuildApplyRejected;
use NexusGuild\Events\GuildApplySent;
use NexusGuild\Events\GuildMemberLeft;
use NexusLevel\Events\PlayerLeveledUp;
use NexusLogin\Services\LoginBonusOrchestrator;
use NexusNotification\Contracts\NotificationDispatcherInterface;
use NexusStamina\Services\PlayerLevelServiceInterface;
use NexusStamina\Services\StaminaRecoveryIntervalProviderInterface;
use NexusTrade\Contracts\TradeCostPayerInterface;

/**
 * ドメインの公開 API（Contracts）・サービス・外部連携の bind と、イベントの受け手・配送ハンドラ・ログインボーナス戦略の登録
 */
class DomainServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // LoginBonusOrchestrator（リクエストスコープ）
        // 登録する戦略が scoped の QueryManager を使う Repository を持つため、singleton にしない
        $this->app->scoped(LoginBonusOrchestrator::class);

        // スタミナ・設定
        $this->app->bind(PlayerLevelServiceInterface::class, PlayerLevelServiceAdapter::class);
        // MstConfig の公開 API（他コンテキストはこの interface だけを使う）
        $this->app->bind(MstConfigReaderInterface::class, MstConfigService::class);

        // 回復間隔の読み出し口。アダプタが 1 リクエスト内で値をメモ化するので scoped にする
        // （リクエストをまたぐと、運営ツールでの設定変更やテストの行の差し替えが反映されない）
        $this->app->scoped(StaminaRecoveryIntervalProviderInterface::class, StaminaRecoveryIntervalAdapter::class);

        // レベルアップ時のゲーム固有処理は PlayerLeveledUp の受け手として boot() で登録する

        // モジュールの公開API（app/Domain/{Context}/Contracts）
        // 他のモジュールは内部のServiceではなく、これらのインターフェースだけを参照する
        $this->app->bind(ItemInventoryInterface::class, ItemService::class);
        // Login（HomeUseCase）が LoginBonus のカレンダーを読むための公開 API
        $this->app->bind(LoginBonusCalendarInterface::class, LoginBonusCalendarService::class);
        // Login（HomeUseCase）が公開中のお知らせの一覧を読むための公開 API
        $this->app->bind(InformationListInterface::class, InformationListService::class);
        // Login（HomeUseCase）が、ガチャの日次リセットの永続化と trx_gacha_list・daily_reset_at を作るための公開 API
        $this->app->bind(GachaLoginInterface::class, GachaLoginService::class);
        // Login（VipLoginBonusService）が VIP の受け取りの記録（trx と log を組で書く）を共有するための公開 API
        $this->app->bind(VipLoginBonusReceiveRecorderInterface::class, VipLoginBonusReceiveRecordService::class);
        $this->app->bind(DiamondBalanceInterface::class, InAppPurchaseDiamondBalanceService::class);
        $this->app->bind(ShardAssignerInterface::class, ShardAssignmentService::class);
        $this->app->bind(InitialGrantInterface::class, InitialGrantService::class);
        $this->app->bind(StaminaInitializerInterface::class, StaminaInitializerService::class);
        $this->app->bind(EquipmentExperienceInterface::class, EquipmentLevelService::class);
        $this->app->bind(UnitExperienceInterface::class, UnitLevelService::class);

        // ゲーム内通知の配信（Reverb）
        $this->app->bind(NotificationDispatcherInterface::class, ReverbNotificationDispatcher::class);

        // イベント基盤。期間の解決はリクエストごとに1回だけ読み、メモリに持つ
        $this->app->scoped(EventPeriodResolver::class);

        // 交換所のコスト支払い
        $this->app->bind(TradeCostPayerInterface::class, TradeCostPayerAdapter::class);

        // リソース配送（ResourceDelivery）
        $this->app->bind(ItemGranterInterface::class, ItemGranterAdapter::class);

        // 同じリクエスト内で二重に移さないよう、移行済みの記憶を共有する
        $this->app->scoped(WalletItemMigrator::class);

        $this->app->bind(StaminaGranterInterface::class, StaminaGranterAdapter::class);
        // ダイヤ付与の既定 platform（X-Platform）。ジョブ等で未設定なら null を返し、ハンドラが Apple にする
        $this->app->bind(DefaultPlatformProviderInterface::class, ApiSessionPlatformProvider::class);
        $this->app->bind(ExperienceGranterInterface::class, ExperienceGranterAdapter::class);

        // ResourceDeliveryManager のバインディング
        // リクエストスコープ: 各リクエストごとに新しいインスタンスを生成
        // 配送待ちコンテンツはリクエスト内でのみ保持される
        $this->app->bind(
            ResourceDeliveryManagerInterface::class,
            ResourceDeliveryManager::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ドメインイベントの受け手（同期・同一UnitOfWork内で処理する）
        Event::listen(PlayerLeveledUp::class, RecoverStaminaOnPlayerLevelUp::class);
        Event::listen(UnitLeveledUp::class, RecordMissionProgressOnUnitLevelUp::class);

        // 通知の受け手。受け手は別のシャードにいることがあるため、
        // リスナー自体は同期で受け、書き込みはコミット後に動くキューのジョブへ渡す
        Event::listen(FriendApplySent::class, NotifyOnFriendApplySent::class);
        Event::listen(FriendApplyAccepted::class, NotifyOnFriendApplyAccepted::class);
        Event::listen(GuildApplySent::class, NotifyOnGuildApplySent::class);
        Event::listen(GuildApplyAccepted::class, NotifyOnGuildApplyAccepted::class);
        Event::listen(GuildApplyRejected::class, NotifyOnGuildApplyRejected::class);
        Event::listen(GuildMemberLeft::class, NotifyOnGuildMemberLeft::class);
        // ==========================================
        // ResourceDeliveryService Handlers Registration
        // ==========================================

        // ResourceDeliveryServiceにHandlerを登録
        $this->app->afterResolving(ResourceDeliveryService::class, function (ResourceDeliveryService $service, $app) {
            // アイテム・ユニット・装備はアルバムの記録対象。
            // findHandler()は最初に一致した1つしか返さないため、
            // 並べて登録するのではなく本来のHandlerを包む
            $recordToAlbum = fn (ResourceDeliveryHandlerInterface $handler) => new AlbumRecordingDeliveryHandler(
                $handler,
                $app->make(AlbumService::class),
            );

            $service->registerHandler($recordToAlbum($app->make(ItemDeliveryHandler::class)));
            $service->registerHandler($recordToAlbum($app->make(UnitDeliveryHandler::class)));
            $service->registerHandler($recordToAlbum($app->make(EquipmentDeliveryHandler::class)));
            $service->registerHandler($app->make(DiamondDeliveryHandler::class));
            $service->registerHandler($app->make(CurrencyDeliveryHandler::class));
            $service->registerHandler($app->make(NaturalResourceDeliveryHandler::class));
            $service->registerHandler($app->make(PointsDeliveryHandler::class));
            $service->registerHandler($app->make(StaminaDeliveryHandler::class));
            $service->registerHandler($app->make(ExperienceDeliveryHandler::class));
        });
        // ==========================================
        // LoginBonusOrchestrator Strategies Registration
        // ==========================================

        // LoginBonusOrchestratorに戦略を登録
        $this->app->afterResolving(LoginBonusOrchestrator::class, function ($orchestrator, $app) {
            // 通常ログインボーナス戦略（優先度: 100）
            $orchestrator->registerStrategy(
                $app->make(LoginBonusService::class),
                100
            );

            // VIPログインボーナス戦略（優先度: 150）
            $orchestrator->registerStrategy(
                $app->make(VipLoginBonusService::class),
                150
            );

            // カムバックログインボーナス戦略（優先度: 200、最優先）
            $orchestrator->registerStrategy(
                $app->make(ComeBackLoginBonusService::class),
                200
            );
        });
    }
}
