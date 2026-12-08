<?php

namespace App\Domain\Friend\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Friend\Responses\ListResponse;
use App\Repositories\System\SysFriendApplyRepository;

/**
 * ListUseCase
 *
 * フレンドリスト取得ユースケース
 * status=Acceptedのフレンド関係を取得
 */
class ListUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly SysFriendApplyRepository $sysFriendApplyRepository,
    ) {}

    /**
     * フレンドリスト取得処理を実行
     *
     * sender_sys_player_idまたはreceiver_sys_player_idが自分で、
     * statusがAcceptedのものを取得
     *
     * @param  int  $sysPlayerId  プレイヤーID
     */
    public function handle(int $sysPlayerId): ListResponse
    {
        // 読み取りだけなのでトランザクションを張らない（全接続の BEGIN/COMMIT を省く）
        // （eager load の SELECT は別スナップショットになりうるが、表示用なので許容する）
        $sysFriendApplyCollection = $this->executeReadOnly(function () use ($sysPlayerId) {
            // 自分が関連する承認済みフレンド一覧を取得
            return $this->sysFriendApplyRepository->selectAcceptedFriendsByPlayerId($sysPlayerId);
        });

        return ListResponse::from($sysFriendApplyCollection, $sysPlayerId);
    }
}
