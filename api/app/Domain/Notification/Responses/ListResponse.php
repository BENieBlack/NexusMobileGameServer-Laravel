<?php

namespace App\Domain\Notification\Responses;

use App\Domain\_BaseResponse;
use App\Domain\Notification\Support\NotificationPayload;
use NexusNotification\DataTransferObjects\Notification;

/**
 * ListResponse
 *
 * 通知一覧
 */
class ListResponse extends _BaseResponse
{
    /**
     * @param  array<Notification>  $notifications
     */
    public function __construct(
        private readonly array $notifications,
        private readonly int $unreadCount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'notification_list' => array_map(
                fn (Notification $notification): array => [
                    'trx_notification_id' => $notification->getId(),
                    'type' => $notification->getType()->value,
                    'title' => $notification->getTitle(),
                    'body' => $notification->getBody(),
                    'payload' => $this->payload($notification),
                    'is_read' => $notification->isRead(),
                    'read_at' => $notification->getReadAt(),
                    'created_at' => $notification->getCreatedAt(),
                ],
                $this->notifications
            ),
            'unread_count' => $this->unreadCount,
        ];
    }

    /**
     * 許可リストのキーだけを残す。空は {} になるよう stdClass で返す
     *
     * @return array<string, mixed>|\stdClass
     */
    private function payload(Notification $notification): array|\stdClass
    {
        $payload = NotificationPayload::filter($notification->getType(), $notification->getPayload());

        return $payload === [] ? new \stdClass : $payload;
    }
}
