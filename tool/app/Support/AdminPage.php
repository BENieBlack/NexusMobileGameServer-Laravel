<?php

namespace App\Support;

/**
 * 運営ツールのページ ID（担当者のロールに許可を付ける単位）
 *
 * コードが正本で、adm_page.id と adm_permission.adm_page_id はこの enum の値と同じ文字列にする。
 * ルートとの対応・依存は docs/design/tool-role-permission/design.md の 3 節。
 * 判定は ID ごとに独立で、書き込みの ID が master.view などを含意することはない。
 */
enum AdminPage: string
{
    case Dashboard = 'dashboard';
    case PlayerList = 'player.list';
    case PlayerDetail = 'player.detail';
    case PlayerLog = 'player.log';
    case MasterView = 'master.view';
    case MasterBuild = 'master.build';
    case MasterImport = 'master.import';
    case MasterSwitch = 'master.switch';
    case MasterMaintenance = 'master.maintenance';

    /**
     * 全ページ ID（値）の配列
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $page): string => $page->value, self::cases());
    }

    /**
     * 画面に出す日本語名
     */
    public function label(): string
    {
        return match ($this) {
            self::Dashboard => 'ダッシュボード',
            self::PlayerList => 'プレイヤー一覧',
            self::PlayerDetail => 'プレイヤー詳細',
            self::PlayerLog => 'プレイヤー履歴',
            self::MasterView => 'マスターデータの閲覧',
            self::MasterBuild => 'マスターデータの build・確定',
            self::MasterImport => 'マスターデータの import（配信の予約・切り替え）',
            self::MasterSwitch => 'マスターデータの版の切り替え（巻き戻し・停止・再開・予約取り消し）',
            self::MasterMaintenance => 'マスターデータの保守（掃除・不明状態の片付け）',
        };
    }

    /**
     * ロール編集画面の見出し
     */
    public function group(): string
    {
        return match ($this) {
            self::Dashboard => 'ダッシュボード',
            self::PlayerList, self::PlayerDetail, self::PlayerLog => 'プレイヤー',
            self::MasterView, self::MasterBuild, self::MasterImport, self::MasterSwitch, self::MasterMaintenance => 'マスターデータ',
        };
    }

    /**
     * メニューと「/」の行き先の並び（小さいほど先）
     */
    public function menuOrder(): int
    {
        return match ($this) {
            self::Dashboard => 10,
            self::PlayerList => 20,
            self::PlayerDetail => 21,
            self::PlayerLog => 22,
            self::MasterView => 30,
            self::MasterBuild => 31,
            self::MasterImport => 32,
            self::MasterSwitch => 33,
            self::MasterMaintenance => 34,
        };
    }

    /**
     * ロールの保存時に、同じロールの中で一緒に許可されている必要がある ID
     *
     * @return list<string>
     */
    public function requires(): array
    {
        return match ($this) {
            self::MasterBuild, self::MasterImport, self::MasterSwitch, self::MasterMaintenance => [self::MasterView->value],
            self::PlayerDetail, self::PlayerLog => [self::PlayerList->value],
            self::Dashboard, self::PlayerList, self::MasterView => [],
        };
    }
}
