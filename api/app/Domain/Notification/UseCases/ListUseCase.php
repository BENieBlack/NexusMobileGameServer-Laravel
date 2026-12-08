<?php

namespace App\Domain\Notification\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Notification\Constants\NotificationConst;
use App\Domain\Notification\Responses\ListResponse;
use NexusNotification\Services\NotificationService;

/**
 * ListUseCase
 *
 * 通知一覧の取得
 */
class ListUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(int $sysPlayerId, bool $onlyUnread = false): ListResponse
    {
        // 読み取りだけなのでトランザクションを張らない（全接続の BEGIN/COMMIT を省く）
        return $this->executeReadOnly(fn () => new ListResponse(
            notifications: $this->notificationService->findByPlayer($sysPlayerId, $onlyUnread, NotificationConst::LIST_LIMIT),
            unreadCount: $this->notificationService->countUnread($sysPlayerId),
        ));
    }
}
