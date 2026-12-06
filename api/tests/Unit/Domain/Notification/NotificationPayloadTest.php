<?php

namespace Tests\Unit\Domain\Notification;

use App\Domain\Notification\Support\NotificationPayload;
use NexusNotification\Constants\NotificationType;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 通知の payload の許可リスト（内部のプレイヤーID を出さない）のテスト
 */
class NotificationPayloadTest extends TestCase
{
    #[Test]
    public function フレンド申請は申請_i_dだけ残す(): void
    {
        $payload = [
            'sys_friend_apply_id' => 1,
            'sender_sys_player_id' => 10,
            'receiver_sys_player_id' => 11,
        ];

        foreach ([NotificationType::FRIEND_APPLY_RECEIVED, NotificationType::FRIEND_APPLY_ACCEPTED] as $type) {
            $this->assertSame(['sys_friend_apply_id' => 1], NotificationPayload::filter($type, $payload));
        }
    }

    #[Test]
    public function ギルド申請は申請_i_dとギルド_i_dだけ残す(): void
    {
        $payload = [
            'sys_guild_apply_id' => 2,
            'sys_guild_id' => 3,
            'applicant_sys_player_id' => 10,
            'sys_player_id' => 10,
        ];

        foreach ([
            NotificationType::GUILD_APPLY_RECEIVED,
            NotificationType::GUILD_APPLY_ACCEPTED,
            NotificationType::GUILD_APPLY_REJECTED,
        ] as $type) {
            $this->assertSame(
                ['sys_guild_apply_id' => 2, 'sys_guild_id' => 3],
                NotificationPayload::filter($type, $payload),
            );
        }
    }

    #[Test]
    public function ギルド全員宛と許可リストに無い種別は空にする(): void
    {
        $payload = ['sys_player_id' => 10, 'sys_guild_id' => 3];

        $this->assertSame([], NotificationPayload::filter(NotificationType::GUILD_MEMBER_JOINED, $payload));
        $this->assertSame([], NotificationPayload::filter(NotificationType::GUILD_MEMBER_LEFT, $payload));
        $this->assertSame([], NotificationPayload::filter(NotificationType::MAILBOX_RECEIVED, $payload));
    }

    #[Test]
    public function 空の配列はそのまま空(): void
    {
        $this->assertSame([], NotificationPayload::filter(NotificationType::FRIEND_APPLY_RECEIVED, []));
    }
}
