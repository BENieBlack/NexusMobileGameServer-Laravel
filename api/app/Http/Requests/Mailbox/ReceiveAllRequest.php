<?php

namespace App\Http\Requests\Mailbox;

use App\Domain\Mailbox\Constants\Category;
use App\Http\Requests\_BaseRequest;
use Illuminate\Validation\Rule;

/**
 * ReceiveAllRequest
 *
 * 一括受取リクエスト
 */
class ReceiveAllRequest extends _BaseRequest
{
    /**
     * ID 指定の一括受け取りで 1 回に指定できる件数の上限
     *
     * ID ごとに行ロック（SELECT ... FOR UPDATE）を 1 件ずつ取るため、無制限だと 1 回の要求で
     * 大量の行ロックとクエリを発行できる。クライアントは ID 指定なしを使うので、上限は実用上の余裕を見た値。
     */
    public const MAX_TRX_MAILBOX_IDS = 100;

    /**
     * バリデーションルール
     */
    public function rules(): array
    {
        return [
            'trx_mailbox_ids' => ['nullable', 'array', 'max:'.self::MAX_TRX_MAILBOX_IDS],
            'trx_mailbox_ids.*' => ['integer', 'min:1'],
            'category' => ['nullable', 'string', Rule::in(Category::all())],
        ];
    }

    /**
     * メールIDリストを取得
     *
     * @return array<int>|null
     */
    public function getTrxMailboxIds(): ?array
    {
        return $this->input('trx_mailbox_ids');
    }

    /**
     * カテゴリを取得
     */
    public function getCategory(): ?string
    {
        return $this->input('category');
    }
}
