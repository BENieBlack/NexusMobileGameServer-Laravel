<?php

namespace App\Repositories\System;

use App\Domain\Information\Constants\InformationCategory;
use App\Models\System\SysInformation;
use Nexus\Core\Support\CustomCollection;

/**
 * SysInformationRepository
 *
 * お知らせ（sys_information）の読み取りを担当。書き込みは API に無い（運営が DB へ直接登録する）
 *
 * @extends _BaseSysRepository<SysInformation>
 */
class SysInformationRepository extends _BaseSysRepository
{
    protected string $modelClass = SysInformation::class;

    /**
     * 指定カテゴリの公開中のお知らせを、表示順の上位から取得する（キャッシュを通さない）
     *
     * 公開中: start_at <= now かつ（end_at が NULL または end_at > now）。end_at ちょうどは非公開。
     * 並び: display_order 降順 → start_at 降順 → id 降順（同点でも、どの行が上位かが決まる）。
     * 条件（category・公開中）と件数の上限を必ず付ける（sys の全件取得を避ける規約）。
     *
     * @param  string  $now  基準日時（Y-m-d H:i:s 形式・UTC）
     * @param  int  $limit  最大件数
     * @return CustomCollection<int, SysInformation>
     */
    public function selectPublishedByCategory(string $now, InformationCategory $category, int $limit): CustomCollection
    {
        /** @var CustomCollection<int, SysInformation> */
        return new CustomCollection(
            $this->selectWithoutCache()
                ->where('category', $category->value)
                ->where('start_at', '<=', $now)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('end_at')->orWhere('end_at', '>', $now);
                })
                ->orderByDesc('display_order')
                ->orderByDesc('start_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->all()
        );
    }
}
