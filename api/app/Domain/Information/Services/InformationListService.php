<?php

namespace App\Domain\Information\Services;

use App\Domain\Information\Constants\InformationCategory;
use App\Domain\Information\Constants\InformationConst;
use App\Domain\Information\Contracts\InformationListInterface;
use App\Models\System\SysInformation;
use App\Repositories\System\SysInformationRepository;

/**
 * InformationListService
 *
 * 公開中のお知らせの一覧を組み立てる。login（Contract 経由）と POST /information/list（ListUseCase）の
 * 両方が呼ぶので、2 つの応答で項目・並び・上限が食い違わない。
 * 読み取りの例外は握りつぶさずそのまま投げる（InformationListInterface の docblock）。
 */
class InformationListService implements InformationListInterface
{
    public function __construct(
        private readonly SysInformationRepository $sysInformationRepository,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function findPublishedList(string $now): array
    {
        // カテゴリごとに 1 クエリ（ウィンドウ関数は使わない。docs/design/information/db.md 5 節）
        $list = [];
        foreach (InformationCategory::cases() as $category) {
            $rows = $this->sysInformationRepository->selectPublishedByCategory(
                $now,
                $category,
                InformationConst::LIST_LIMIT_PER_CATEGORY,
            );
            foreach ($rows as $row) {
                $list[] = $row;
            }
        }

        // 全体を display_order 降順 → start_at 降順 → id 降順に並べ直す
        usort($list, static fn (SysInformation $a, SysInformation $b): int => [$b->getDisplayOrder(), $b->getStartAt(), $b->getId()]
            <=> [$a->getDisplayOrder(), $a->getStartAt(), $a->getId()]);

        return $list;
    }
}
