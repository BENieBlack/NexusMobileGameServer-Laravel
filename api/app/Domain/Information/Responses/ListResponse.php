<?php

namespace App\Domain\Information\Responses;

use App\Domain\_BaseResponse;
use App\Models\System\SysInformation;

/**
 * ListResponse
 *
 * POST /api/information/list のレスポンス
 */
class ListResponse extends _BaseResponse
{
    /**
     * @param  array<int, SysInformation>  $informationList  公開中のお知らせ（表示順に並んだ最大 40 件）
     */
    public function __construct(
        private readonly array $informationList,
    ) {}

    /**
     * @param  array<int, SysInformation>  $informationList
     */
    public static function from(array $informationList): self
    {
        return new self($informationList);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            // 0 件は空の配列（array_values で添字を詰め、JSON のオブジェクトにならないようにする）
            'information_list' => array_values(array_map(
                fn (SysInformation $information) => $information->toResponseArray(),
                $this->informationList
            )),
        ];
    }
}
