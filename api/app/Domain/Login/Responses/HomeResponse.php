<?php

namespace App\Domain\Login\Responses;

use App\Domain\_BaseResponse;
use App\Models\Shard\TrxDiamond;
use App\Models\Shard\TrxEquipment;
use App\Models\Shard\TrxItem;
use App\Models\Shard\TrxStamina;
use App\Models\Shard\TrxUnit;
use App\Models\Shard\TrxWallet;
use App\Models\System\SysInformation;
use App\Models\System\SysPlayer;
use Nexus\Core\Resource\DataTransferObjects\Resource;

/**
 * HomeResponse
 *
 * ログインAPIのレスポンス
 * プレイヤーの現在値（対象の全テーブル）とログインボーナス情報を返す。現在値を渡す API なので、updated_resources ではなく全量を返す
 */
class HomeResponse extends _BaseResponse
{
    /**
     * @param  SysPlayer  $sysPlayer  プレイヤー情報
     * @param  array<int, TrxUnit>  $trxUnits  所持ユニット一覧
     * @param  array<int, TrxItem>  $trxItems  所持アイテム一覧
     * @param  array<int, TrxWallet>  $trxWallets  ウォレット一覧
     * @param  TrxDiamond|null  $trxDiamond  X-Platform の platform のダイヤ 1 行（行が無ければ null）
     * @param  array<int, TrxEquipment>  $trxEquipments  所持装備一覧
     * @param  array<int, TrxStamina>  $trxStaminas  スタミナ（自然回復を加算した現在値）
     * @param  array<int, \Nexus\Core\Resource\DataTransferObjects\Resource>  $loginBonusContents  ログインボーナス内容
     * @param  string|null  $normalBonusId  通常ログインボーナスの ID（マスターが無ければ null。段ごと null になる）
     * @param  string|null  $vipBonusId  今のレベルの VIP ログインボーナスの ID（無ければ null）
     * @param  array<int, SysInformation>  $informationList  公開中のお知らせ（表示順。読み取りに失敗したときは空）
     * @param  array<int, array<string, mixed>>  $trxGachaList  開催中のガチャごとの進行状況（mst_gacha_id の昇順。行が無いガチャは既定値）
     * @param  string  $dailyResetAt  ガチャの日次リセットの基準（ISO 8601。DB の値、行が無ければ今日の区切り）
     */
    public function __construct(
        public readonly SysPlayer $sysPlayer,
        public readonly array $trxUnits,
        public readonly array $trxItems,
        public readonly array $trxWallets,
        public readonly ?TrxDiamond $trxDiamond,
        public readonly array $trxEquipments,
        public readonly array $trxStaminas,
        public readonly array $loginBonusContents,
        public readonly ?string $normalBonusId,
        public readonly ?int $normalLastReceivedDay,
        public readonly bool $isNormalGrantedToday,
        public readonly bool $isNormalGrantedNow,
        public readonly ?string $vipBonusId,
        public readonly int $vipLevel,
        public readonly ?int $vipLastReceivedDay,
        public readonly bool $isVipGrantedToday,
        public readonly bool $isVipGrantedNow,
        public readonly bool $canVipReReceive,
        public readonly array $informationList,
        public readonly array $trxGachaList,
        public readonly string $dailyResetAt,
    ) {}

    /**
     * 配列に変換
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sys_player' => $this->sysPlayer->toResponseArray(),
            'trx_unit_list' => array_map(
                fn ($unit) => $unit->toResponseArray(),
                $this->trxUnits
            ),
            'trx_item_list' => array_map(
                fn ($item) => $item->toResponseArray(),
                $this->trxItems
            ),
            'trx_wallet_list' => array_map(
                fn ($wallet) => $wallet->toResponseArray(),
                $this->trxWallets
            ),
            // 端末の platform の 1 行だけをオブジェクトで返す（無ければ null）
            'trx_diamond' => $this->trxDiamond?->toResponseArray(),
            'trx_equipment_list' => array_map(
                fn ($equipment) => $equipment->toResponseArray(),
                $this->trxEquipments
            ),
            'trx_stamina_list' => array_map(
                fn ($stamina) => $stamina->toResponseArray(),
                $this->trxStaminas
            ),
            'login_bonus_list' => array_map(
                fn (Resource $resource) => $resource->toArray(),
                $this->loginBonusContents
            ),
            // カレンダー用の 2 キー。常に出し、マスターが無い段は null。整形は 3 つの API で共通の部品が行う
            'login_bonus_calendar' => $this->normalStage(),
            'vip_login_bonus_calendar' => $this->vipStage(),
            // ガチャの進行状況（開催中のガチャごとに 1 要素）と、日次リセットの基準。docs/design/gacha/api.md
            'trx_gacha_list' => $this->trxGachaList,
            'daily_reset_at' => $this->dailyResetAt,
            // 運営のお知らせ（7 テーブルの updated_resources の対象ではない）。0 件は []。形は POST /information/list と同じ
            'information_list' => array_values(array_map(
                fn (SysInformation $information) => $information->toResponseArray(),
                $this->informationList
            )),
        ];
    }

    /**
     * 通常ログインボーナスの段（マスターが無ければ null）。形は docs/design/login-bonus-calendar/api.md 2.1 節
     *
     * @return array<string, mixed>|null
     */
    private function normalStage(): ?array
    {
        if ($this->normalBonusId === null) {
            return null;
        }

        return [
            'mst_login_bonus_id' => $this->normalBonusId,
            'last_received_day' => $this->normalLastReceivedDay,
            'is_granted_today' => $this->isNormalGrantedToday,
            'is_granted_now' => $this->isNormalGrantedNow,
        ];
    }

    /**
     * VIP ログインボーナスの段（今のレベルのマスターが無ければ null）。形は同 2.2 節
     *
     * @return array<string, mixed>|null
     */
    private function vipStage(): ?array
    {
        if ($this->vipBonusId === null) {
            return null;
        }

        return [
            'mst_vip_login_bonus_id' => $this->vipBonusId,
            'vip_level' => $this->vipLevel,
            'last_received_day' => $this->vipLastReceivedDay,
            'is_granted_today' => $this->isVipGrantedToday,
            'is_granted_now' => $this->isVipGrantedNow,
            'can_re_receive' => $this->canVipReReceive,
        ];
    }
}
