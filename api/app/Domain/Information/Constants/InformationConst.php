<?php

namespace App\Domain\Information\Constants;

/**
 * InformationConst
 *
 * お知らせの定数。上限は設定値にしない（人が決めた固定の値で、変えるときはコードの変更としてレビューする。N13）
 */
class InformationConst
{
    /** 1 カテゴリあたりの一覧の最大件数（全体は カテゴリ数 × この値 = 最大 50 件） */
    public const LIST_LIMIT_PER_CATEGORY = 10;
}
