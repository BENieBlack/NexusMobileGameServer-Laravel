<?php

namespace App\Domain\Information\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Information\Contracts\InformationListInterface;
use App\Domain\Information\Responses\ListResponse;
use App\Persistence\ApiSession;

/**
 * ListUseCase
 *
 * 公開中のお知らせの一覧の再取得（読み取りのみ。トランザクションなし）。
 * 読み取りの例外は握りつぶさず、そのまま 500 にする（login は HomeUseCase が捕まえて空で続ける。docs/design/information/api.md 2.3 節）
 */
class ListUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly InformationListInterface $informationList,
    ) {}

    public function handle(): ListResponse
    {
        // 読み取りだけなのでトランザクションを張らない（全接続の BEGIN/COMMIT を省く）
        return $this->executeReadOnly(fn () => ListResponse::from($this->informationList->findPublishedList(
            ApiSession::getNow()->format('Y-m-d H:i:s')
        )));
    }
}
