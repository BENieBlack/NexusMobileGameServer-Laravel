<?php

namespace App\Http\Controllers;

use App\Domain\Information\UseCases\ListUseCase;
use App\Http\Requests\Information\ListRequest;
use Illuminate\Http\JsonResponse;

/**
 * InformationController
 *
 * お知らせ機能のエンドポイント
 */
class InformationController extends _BaseController
{
    /**
     * お知らせ一覧の再取得
     *
     * POST /api/information/list
     */
    public function list(ListRequest $request, ListUseCase $useCase): JsonResponse
    {
        return $this->execute(fn () => $useCase->handle());
    }
}
