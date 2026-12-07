<?php

namespace App\Domain\Information\Contracts;

use App\Models\System\SysInformation;

/**
 * InformationListInterface
 *
 * Information ドメインの公開 API。Login（HomeUseCase）が、公開中のお知らせの一覧を応答に載せるための読み取り。
 *
 * 呼ぶ時点の指針:
 * - DB へは書かない。プレイヤーの状態に依存しない（ログインボーナスの配布・last_login_at の更新との順序の依存は無い）
 * - login ではトランザクション（executeWithTransaction）の外で呼ぶ
 * - 例外は握りつぶさず投げる（login では呼び出し側の HomeUseCase が捕まえて空の一覧にする。
 *   POST /information/list ではそのまま 500 になる）
 */
interface InformationListInterface
{
    /**
     * 公開中のお知らせを、カテゴリごとに上位 InformationConst::LIST_LIMIT_PER_CATEGORY 件まで集め、
     * display_order 降順 → start_at 降順 → id 降順に並べて返す（最大 カテゴリ数 × 上限 件。0 件は空の配列）
     *
     * @param  string  $now  基準日時（Y-m-d H:i:s 形式・UTC。リクエスト時刻）
     * @return array<int, SysInformation>
     */
    public function findPublishedList(string $now): array;
}
