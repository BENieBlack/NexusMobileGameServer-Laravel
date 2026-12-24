<?php

namespace App\Domain\Gacha\Contracts;

/**
 * GachaLoginInterface
 *
 * Gacha ドメインの公開 API。Login（HomeUseCase）が、ガチャの日次リセットの永続化と、
 * 応答の trx_gacha_list・daily_reset_at を作るために呼ぶ。
 *
 * 呼ぶ時点の指針:
 * - resetDailyDrawCounts は executeWithTransaction の中で呼ぶ（shard の書き込み。行は作らない）
 * - 残りの 2 つは読み取りだけ。resetDailyDrawCounts の後に呼ぶ（更新後の値を返すため）
 */
interface GachaLoginInterface
{
    /**
     * 区切り（calcGameDayStart()）を過ぎた既存の trx_gacha の行の daily_reset_at を今日の区切りへ、
     * daily_draw_count を 0 へ更新する。同じ日の 2 回目以降（更新の要る行が無い）は何も書かない。行は作らない
     */
    public function resetDailyDrawCounts(): void;

    /**
     * 開催中のガチャごとの進行状況（mst_gacha_id の昇順）。行が無いガチャは既定値の要素
     *
     * @return array<int, array<string, mixed>>
     */
    public function findTrxGachaList(): array;

    /**
     * 応答のトップレベルの daily_reset_at（ISO 8601）。
     * DB の trx_gacha.daily_reset_at の値。行が 1 つも無いときは calcGameDayStart()
     */
    public function findDailyResetAt(): string;
}
