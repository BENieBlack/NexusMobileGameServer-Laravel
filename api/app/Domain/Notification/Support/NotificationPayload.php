<?php

namespace App\Domain\Notification\Support;

use NexusNotification\Constants\NotificationType;

/**
 * NotificationPayload
 *
 * 通知の payload に載せてよいキーを種別ごとに絞る（許可リスト）。
 * 内部のプレイヤーID（sys_player_id の値）を保存・返却・ブロードキャストに出さないため、
 * 書き込み側（発行リスナー・ジョブ）と読み出し側（ListResponse）の両方で通す。
 * 許可リストに無い種別は空にする。種別を発行する機能を足すときは、ここに項目を足す。
 * 設計: docs/design/notification/db.md 6.1
 */
class NotificationPayload
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function filter(NotificationType $type, array $payload): array
    {
        return array_intersect_key($payload, array_flip(self::allowedKeys($type)));
    }

    /**
     * @return array<int, string>
     */
    public static function allowedKeys(NotificationType $type): array
    {
        return match ($type) {
            NotificationType::FRIEND_APPLY_RECEIVED,
            NotificationType::FRIEND_APPLY_ACCEPTED => ['sys_friend_apply_id'],
            NotificationType::GUILD_APPLY_RECEIVED,
            NotificationType::GUILD_APPLY_ACCEPTED,
            NotificationType::GUILD_APPLY_REJECTED => ['sys_guild_apply_id', 'sys_guild_id'],
            default => [],
        };
    }
}
