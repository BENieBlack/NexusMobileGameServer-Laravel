<?php

namespace App\Http\Requests\Information;

use App\Http\Requests\_BaseRequest;

/**
 * ListRequest
 *
 * お知らせ一覧の再取得リクエスト（入力なし。余計なキーは無視する）
 */
class ListRequest extends _BaseRequest
{
    /**
     * バリデーションルール
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
