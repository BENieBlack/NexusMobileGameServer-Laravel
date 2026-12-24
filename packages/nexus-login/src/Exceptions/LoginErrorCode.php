<?php

namespace NexusLogin\Exceptions;

/**
 * LoginErrorCode
 *
 * nexus-loginパッケージのエラーコード定義（4桁: 1700-1799）
 *
 * パッケージ層エラーコードルール：
 * - 4桁のコードを使用（再利用可能性を考慮）
 * - nexus-loginの範囲: 1700-1799
 */
class LoginErrorCode
{
    /**
     * 日付の区切りをまたいだ
     * sys_player.last_login_at が今日の区切り（ClockUtility::calcGameDayStart()）より前のとき、
     * 日付をまたぐ操作（ガチャの draw など）が返す。クライアントはログインし直す
     */
    public const DAY_CHANGED = 1700;
}
