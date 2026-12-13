<?php

namespace App\Providers;

use App\Repositories\Master\AlbumCatalogRepositoryAdapter;
use App\Repositories\Master\EventMasterRepositoryAdapter;
use App\Repositories\Master\LoginBonusRepositoryAdapter;
use App\Repositories\Master\MissionMasterRepositoryAdapter;
use App\Repositories\Master\MstGachaPrizeRepository;
use App\Repositories\Master\MstGachaRarityRateRepository;
use App\Repositories\Master\MstGachaStepBonusContentRepository;
use App\Repositories\Master\MstGachaStepBonusRepository;
use App\Repositories\Master\MstGachaStepRepository;
use App\Repositories\Master\MstVipLevelRepository;
use App\Repositories\Master\MstVipLevelRewardRepository;
use App\Repositories\Master\MstVipLoginBonusRepository;
use App\Repositories\Master\PlayerLevelRepositoryAdapter;
use App\Repositories\Master\RewardTrackMasterRepositoryAdapter;
use App\Repositories\Master\TagRepositoryAdapter;
use App\Repositories\Master\TradeMasterRepositoryAdapter;
use App\Repositories\Master\VipLoginBonusRepositoryInterface;
use App\Repositories\Shard\AlbumEntryRepositoryAdapter;
use App\Repositories\Shard\DiamondRepositoryAdapter;
use App\Repositories\Shard\EquipmentRepositoryAdapter;
use App\Repositories\Shard\GachaProgressRepositoryAdapter;
use App\Repositories\Shard\ItemRepositoryAdapter;
use App\Repositories\Shard\LoginBonusHistoryRepositoryAdapter;
use App\Repositories\Shard\LogVipPointRepository;
use App\Repositories\Shard\MailboxRepositoryAdapter;
use App\Repositories\Shard\MissionReceiptRepositoryAdapter;
use App\Repositories\Shard\NotificationRepositoryAdapter;
use App\Repositories\Shard\ProgressRepositoryAdapter;
use App\Repositories\Shard\RewardTrackLineRepositoryAdapter;
use App\Repositories\Shard\RewardTrackMilestoneRepositoryAdapter;
use App\Repositories\Shard\RewardTrackRepositoryAdapter;
use App\Repositories\Shard\StaminaRepositoryAdapter;
use App\Repositories\Shard\TradeLogRepositoryAdapter;
use App\Repositories\Shard\TradeProductCountRepositoryAdapter;
use App\Repositories\Shard\TrxVipLoginBonusRepository;
use App\Repositories\Shard\UnitRepositoryAdapter;
use App\Repositories\Shard\VipLoginBonusHistoryRepositoryInterface;
use App\Repositories\Shard\WalletBalanceRepositoryAdapter;
use App\Repositories\Shard\WalletRepositoryAdapter;
use App\Repositories\System\AgreementRepositoryAdapter;
use App\Repositories\System\ChatMessageRepositoryAdapter;
use App\Repositories\System\ChatRoomMemberRepositoryAdapter;
use App\Repositories\System\ChatRoomRepositoryAdapter;
use App\Repositories\System\FriendApplyRepositoryAdapter;
use App\Repositories\System\GuildApplyRepositoryAdapter;
use App\Repositories\System\GuildMemberRepositoryAdapter;
use App\Repositories\System\GuildRepositoryAdapter;
use App\Repositories\System\PlayerRepositoryAdapter;
use Illuminate\Support\ServiceProvider;
use Nexus\Core\Repositories\PlayerRepositoryInterface as PlayerRepoInterface;
use Nexus\Core\Resource\Contracts\DiamondRepositoryInterface;
use Nexus\Core\Resource\Contracts\ItemRepositoryInterface;
use Nexus\Core\ResourceDelivery\Contracts\EquipmentRepositoryInterface;
use Nexus\Core\ResourceDelivery\Contracts\UnitRepositoryInterface;
use NexusAgreement\Repositories\AgreementRepositoryInterface;
use NexusAlbum\Repositories\AlbumCatalogRepositoryInterface;
use NexusAlbum\Repositories\AlbumEntryRepositoryInterface;
use NexusChat\Contracts\ChatMessageRepositoryInterface;
use NexusChat\Contracts\ChatRoomMemberRepositoryInterface;
use NexusChat\Contracts\ChatRoomRepositoryInterface;
use NexusEvent\Contracts\EventMasterRepositoryInterface;
use NexusFriend\Repositories\FriendApplyRepositoryInterface;
use NexusGacha\Repositories\GachaPrizeRepositoryInterface;
use NexusGacha\Repositories\GachaProgressRepositoryInterface;
use NexusGacha\Repositories\GachaRarityRateRepositoryInterface;
use NexusGacha\Repositories\GachaStepBonusContentRepositoryInterface;
use NexusGacha\Repositories\GachaStepBonusRepositoryInterface;
use NexusGacha\Repositories\GachaStepRepositoryInterface;
use NexusGuild\Repositories\GuildApplyRepositoryInterface;
use NexusGuild\Repositories\GuildMemberRepositoryInterface;
use NexusGuild\Repositories\GuildRepositoryInterface;
use NexusLevel\Repositories\PlayerLevelRepositoryInterface;
use NexusLogin\Repositories\LoginBonusHistoryRepositoryInterface;
use NexusLogin\Repositories\LoginBonusRepositoryInterface;
use NexusMailbox\Repositories\MailboxRepositoryInterface;
use NexusMission\Contracts\MissionMasterRepositoryInterface;
use NexusMission\Repositories\MissionReceiptRepositoryInterface;
use NexusMission\Repositories\ProgressRepositoryInterface;
use NexusNotification\Contracts\NotificationRepositoryInterface;
use NexusRewardTrack\Contracts\RewardTrackMasterRepositoryInterface;
use NexusRewardTrack\Repositories\RewardTrackLineRepositoryInterface;
use NexusRewardTrack\Repositories\RewardTrackMilestoneRepositoryInterface;
use NexusRewardTrack\Repositories\RewardTrackRepositoryInterface;
use NexusStamina\Repositories\StaminaRepositoryInterface;
use NexusTag\Repositories\TagRepositoryInterface;
use NexusTrade\Contracts\TradeMasterRepositoryInterface;
use NexusTrade\Repositories\TradeLogRepositoryInterface;
use NexusTrade\Repositories\TradeProductCountRepositoryInterface;
use NexusVip\Repositories\PlayerVipRepositoryInterface;
use NexusVip\Repositories\VipLevelRepositoryInterface;
use NexusVip\Repositories\VipLevelRewardRepositoryInterface;
use NexusVip\Repositories\VipPointLogRepositoryInterface;
use NexusWallet\Repositories\WalletBalanceRepositoryInterface;
use NexusWallet\Repositories\WalletRepositoryInterface;

/**
 * Repository の bind（契約 → Repository / Adapter）と、リクエストスコープで共有する Repository の登録
 */
class RepositoryServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Repository interfaces
        $this->app->bind(LoginBonusRepositoryInterface::class, LoginBonusRepositoryAdapter::class);
        $this->app->bind(LoginBonusHistoryRepositoryInterface::class, LoginBonusHistoryRepositoryAdapter::class);

        // VIPログインボーナス用Repository
        $this->app->bind(VipLoginBonusRepositoryInterface::class, MstVipLoginBonusRepository::class);
        $this->app->bind(VipLoginBonusHistoryRepositoryInterface::class, TrxVipLoginBonusRepository::class);
        $this->app->bind(StaminaRepositoryInterface::class, StaminaRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(GachaRarityRateRepositoryInterface::class, MstGachaRarityRateRepository::class);
        $this->app->bind(GachaPrizeRepositoryInterface::class, MstGachaPrizeRepository::class);
        $this->app->bind(GachaStepRepositoryInterface::class, MstGachaStepRepository::class);
        $this->app->bind(GachaStepBonusRepositoryInterface::class, MstGachaStepBonusRepository::class);
        $this->app->bind(GachaStepBonusContentRepositoryInterface::class, MstGachaStepBonusContentRepository::class);
        $this->app->bind(GachaProgressRepositoryInterface::class, GachaProgressRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(MailboxRepositoryInterface::class, MailboxRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(PlayerRepoInterface::class, PlayerRepositoryAdapter::class);
        $this->app->bind(PlayerLevelRepositoryInterface::class, PlayerLevelRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(VipLevelRepositoryInterface::class, MstVipLevelRepository::class);
        $this->app->bind(VipLevelRewardRepositoryInterface::class, MstVipLevelRewardRepository::class);
        $this->app->bind(VipPointLogRepositoryInterface::class, LogVipPointRepository::class);
        $this->app->bind(PlayerVipRepositoryInterface::class, PlayerRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(GuildRepositoryInterface::class, GuildRepositoryAdapter::class);
        $this->app->bind(GuildMemberRepositoryInterface::class, GuildMemberRepositoryAdapter::class);
        $this->app->bind(GuildApplyRepositoryInterface::class, GuildApplyRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(FriendApplyRepositoryInterface::class, FriendApplyRepositoryAdapter::class);
        // ゲーム内通知
        $this->app->bind(NotificationRepositoryInterface::class, NotificationRepositoryAdapter::class);
        // チャット（フレンドDM・ギルド・グループ）
        $this->app->bind(ChatRoomRepositoryInterface::class, ChatRoomRepositoryAdapter::class);
        $this->app->bind(ChatMessageRepositoryInterface::class, ChatMessageRepositoryAdapter::class);
        $this->app->bind(ChatRoomMemberRepositoryInterface::class, ChatRoomMemberRepositoryAdapter::class);
        // アルバム（収集記録）
        $this->app->bind(AlbumEntryRepositoryInterface::class, AlbumEntryRepositoryAdapter::class);
        $this->app->bind(AlbumCatalogRepositoryInterface::class, AlbumCatalogRepositoryAdapter::class);
        // タグ（ミッション・図鑑・ガチャなどで使い回す）
        $this->app->bind(TagRepositoryInterface::class, TagRepositoryAdapter::class);
        // ミッション
        $this->app->bind(MissionMasterRepositoryInterface::class, MissionMasterRepositoryAdapter::class);
        $this->app->bind(ProgressRepositoryInterface::class, ProgressRepositoryAdapter::class);
        $this->app->bind(MissionReceiptRepositoryInterface::class, MissionReceiptRepositoryAdapter::class);
        // イベント基盤。マスターはリクエストごとに1回だけ読み、メモリに持つ
        $this->app->bind(EventMasterRepositoryInterface::class, EventMasterRepositoryAdapter::class);
        // 交換所
        $this->app->bind(TradeMasterRepositoryInterface::class, TradeMasterRepositoryAdapter::class);
        $this->app->bind(TradeProductCountRepositoryInterface::class, TradeProductCountRepositoryAdapter::class);
        $this->app->bind(TradeLogRepositoryInterface::class, TradeLogRepositoryAdapter::class);
        // 利用規約
        $this->app->bind(AgreementRepositoryInterface::class, AgreementRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(ItemRepositoryInterface::class, ItemRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(DiamondRepositoryInterface::class, DiamondRepositoryAdapter::class);
        // Repository interfaces
        $this->app->bind(WalletRepositoryInterface::class, WalletRepositoryAdapter::class);
        $this->app->bind(WalletBalanceRepositoryInterface::class, WalletBalanceRepositoryAdapter::class);
        // Repository interfaces
        // ユニット/装備はパッケージ側にDTOを持たないため、Adapterが直接Modelを組み立てる
        $this->app->bind(UnitRepositoryInterface::class, UnitRepositoryAdapter::class);
        $this->app->bind(EquipmentRepositoryInterface::class, EquipmentRepositoryAdapter::class);
        // ==========================================
        // NexusRewardTrack Package Bindings
        // ==========================================
        $this->app->singleton(RewardTrackMasterRepositoryInterface::class, RewardTrackMasterRepositoryAdapter::class);
        $this->app->scoped(RewardTrackRepositoryInterface::class, RewardTrackRepositoryAdapter::class);
        $this->app->scoped(RewardTrackLineRepositoryInterface::class, RewardTrackLineRepositoryAdapter::class);
        $this->app->scoped(RewardTrackMilestoneRepositoryInterface::class, RewardTrackMilestoneRepositoryAdapter::class);

        $this->registerScopedRepositories();
    }

    /**
     * Repositoryをリクエストスコープで共有する
     *
     * Shard（Trx系・Log系）とSystemのRepositoryは取得したモデルをインスタンス内にキャッシュする。
     * 注入のたびに別インスタンスだと同じSELECTがUseCaseごとに走り、
     * 書き込みキューもインスタンスごとに分かれてしまうため、
     * リクエスト（キューならジョブ）単位で1つを共有する。
     *
     * singletonではなくscopedを使う。singletonはOctaneやキューワーカーで
     * リクエストを跨いでインスタンスが残り、別プレイヤーのキャッシュを
     * 持ち越してしまう。
     *
     * Masterは_BaseMstRepositoryが静的にキャッシュするため対象外。
     */
    private function registerScopedRepositories(): void
    {
        foreach (['Shard', 'System'] as $group) {
            foreach (glob(app_path("Repositories/{$group}/*.php")) ?: [] as $file) {
                $class = "App\\Repositories\\{$group}\\".basename($file, '.php');

                // 抽象基底クラス（_Base*）とインターフェースは解決対象にしない
                if (str_starts_with(basename($file), '_') || str_ends_with($file, 'Interface.php')) {
                    continue;
                }

                $this->app->scoped($class);
            }
        }
    }
}
