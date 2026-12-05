<?php

namespace App\Domain\Information\Constants;

/**
 * お知らせのカテゴリ
 *
 * DB（sys_information.category）には value（スネークケースの英語）を入れる。DB の ENUM 型は使わない。
 * 表示ラベル（重要・イベント・ガチャ・メンテナンス・不具合）はクライアントが固定文字で持つので、API には載せない
 * （docs/design/information/db.md 8 節）。case の並びは一覧を読むクエリの順になる。
 */
enum InformationCategory: string
{
    case IMPORTANT = 'important';     // 重要
    case EVENT = 'event';             // イベント
    case GACHA = 'gacha';             // ガチャ
    case MAINTENANCE = 'maintenance'; // メンテナンス
    case BUG = 'bug';                 // 不具合
}
