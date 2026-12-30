<?php

namespace Database\Seeders\Recording\Scenarios;

/**
 * RecordingDiamondLowSeeder
 *
 * 動画撮影のケース E（足りない）用。有償ダイヤを 500 にする（通常ガチャの 1 回 300 は引けて、10 連 3000 は引けない）。
 *
 * 対象と書き方は RecordingDiamondSeeder と同じ（全シャードの既存の trx_diamond の行。行が無いプレイヤーには作らない）。
 * 録画用のシナリオは同じ行を書き換えるので、E の後は RecordingDiamondSeeder を流して 5000 に戻す（順序に注意）。
 */
class RecordingDiamondLowSeeder extends RecordingDiamondSeeder
{
    /** 入れる有償ダイヤ（通常ガチャの 1 回 300 は引け、10 連 3000 は引けない） */
    public const PAID_AMOUNT = 500;
}
