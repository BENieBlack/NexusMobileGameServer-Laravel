<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * アーキテクチャテスト: 整数列は boolean 以外 BigInt（ADR 0006・.claude/database.md）
 *
 * マイグレーションで整数系の列（integer・unsignedInteger・smallInteger・tinyInteger など）を新しく定義すると失敗する。
 * 列の型は boolean 以外 BigInt にする（値の範囲を後から広げる変更を避けるため）。
 *
 * 既存の違反は ALLOWED_LEGACY に、「ファイル|定義の型|列名 => 件数」で積んである。
 * 移行の PR で列を BigInt にしたら、その行を消す。列を直したのに行が残っていても失敗する（消し忘れを防ぐ）。
 * 設計: docs/design/bigint-integer/overview.md
 */
class IntegerColumnBigIntTest extends TestCase
{
    /**
     * 整数系の列の定義（boolean は含まない）
     */
    private const INTEGER_TYPES = 'integer|unsignedInteger|smallInteger|unsignedSmallInteger|tinyInteger|unsignedTinyInteger|mediumInteger|unsignedMediumInteger';

    /**
     * 既存の違反（移行の PR で 1 行ずつ消す）
     *
     * @var array<string, int>
     */
    private const ALLOWED_LEGACY = [
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|cancelled_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|created_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|expiration' => 2,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|failed_jobs' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|finished_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|pending_jobs' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|integer|total_jobs' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|available_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|created_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|reserved_at' => 1,
        'api/database/migrations/master/0001_01_01_000001_create_laravel_tables.php|unsignedTinyInteger|attempts' => 1,
        'api/database/migrations/shard/2026_01_01_000001_create_game_log_tables.php|unsignedInteger|cost_amount' => 1,
        'api/database/migrations/shard/2026_01_01_000001_create_game_log_tables.php|unsignedInteger|draw_count' => 1,
        'api/database/migrations/shard/2026_01_01_000001_create_game_log_tables.php|unsignedInteger|status_code' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|cancelled_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|created_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|expiration' => 2,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|failed_jobs' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|finished_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|pending_jobs' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|integer|total_jobs' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|available_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|created_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|reserved_at' => 1,
        'api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php|unsignedTinyInteger|attempts' => 1,
        'packages/nexus-chat/database/migrations/system/2026_01_01_000001_create_chat_tables.php|unsignedSmallInteger|member_count' => 1,
        'packages/nexus-core-auth/database/migrations/system/2026_01_01_000001_create_auth_tables.php|unsignedInteger|failed_count' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|amount' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|effect_duration_days' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|paid_diamond_amount' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|purchase_limit_count' => 1,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|sort_desc' => 2,
        'packages/nexus-core-billing/database/migrations/master/2026_01_01_000001_create_billing_tables.php|unsignedInteger|vip_point' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|integer|amount_diff' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|integer|paid_amount_diff' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|integer|purchase_count_diff' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|unsignedInteger|after_current_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|unsignedInteger|after_paid_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|unsignedInteger|before_current_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|unsignedInteger|before_paid_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_log_tables.php|unsignedInteger|total_purchase_count' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_tables.php|unsignedInteger|current_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_tables.php|unsignedInteger|paid_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_tables.php|unsignedInteger|purchase_amount' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_tables.php|unsignedInteger|purchase_count' => 1,
        'packages/nexus-core-billing/database/migrations/shard/2026_01_01_000001_create_billing_tables.php|unsignedInteger|total_purchase_count' => 1,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|attack' => 1,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|defense' => 1,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|hp' => 1,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|level' => 2,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|required_exp' => 2,
        'packages/nexus-core/database/migrations/master/2026_01_01_000001_create_resource_tables.php|unsignedInteger|sort_desc' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|delete_count' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|inconsistent_data' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|insert_count' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|missing_logs' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|orphaned_logs' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|total_operations' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|total_records' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php|unsignedInteger|update_count' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_log_tables.php|integer|free_amount_diff' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_log_tables.php|integer|paid_amount_diff' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_tables.php|unsignedInteger|free_amount' => 1,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_tables.php|unsignedInteger|grade' => 2,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_tables.php|unsignedInteger|level' => 2,
        'packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_resource_tables.php|unsignedInteger|paid_amount' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|integer|current_player_count' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|integer|max_connections' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|integer|weight' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|unsignedInteger|level' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|unsignedInteger|node_count' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|unsignedInteger|vip_point' => 1,
        'packages/nexus-core/database/migrations/system/2026_01_01_000001_create_core_tables.php|unsignedTinyInteger|node_no' => 1,
        'packages/nexus-event/database/migrations/master/2026_01_01_000001_create_event_tables.php|unsignedInteger|sort_order' => 2,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|amount' => 2,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|bonus_count' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|content_quantity' => 2,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|cost_amount' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|daily_limit' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|draw_count' => 2,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|position' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|rate' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|sort_desc' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|sort_order' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|step_number' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|weight' => 2,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedTinyInteger|bonus_rarity' => 1,
        'packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php|unsignedTinyInteger|rarity' => 2,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_log_tables.php|unsignedInteger|current_step' => 1,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_log_tables.php|unsignedInteger|daily_draw_count' => 1,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_log_tables.php|unsignedInteger|total_draw_count' => 1,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|current_step' => 1,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|daily_draw_count' => 1,
        'packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_tables.php|unsignedInteger|total_draw_count' => 1,
        'packages/nexus-guild/database/migrations/system/2026_01_01_000001_create_guild_tables.php|unsignedInteger|level' => 1,
        'packages/nexus-guild/database/migrations/system/2026_01_01_000001_create_guild_tables.php|unsignedInteger|max_members' => 1,
        'packages/nexus-level/database/migrations/master/2026_01_01_000001_create_level_tables.php|unsignedInteger|level' => 1,
        'packages/nexus-level/database/migrations/master/2026_01_01_000001_create_level_tables.php|unsignedInteger|max_stamina' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|amount' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|loop_days' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|priority' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|required_absent_days' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|sort_desc' => 1,
        'packages/nexus-login/database/migrations/master/2026_01_01_000001_create_login_tables.php|unsignedInteger|valid_days' => 1,
        'packages/nexus-login/database/migrations/shard/2026_01_01_000001_create_login_log_tables.php|unsignedInteger|absent_days' => 1,
        'packages/nexus-login/database/migrations/shard/2026_01_01_000001_create_login_log_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-login/database/migrations/shard/2026_01_01_000001_create_login_log_tables.php|unsignedInteger|reward_amount' => 1,
        'packages/nexus-login/database/migrations/shard/2026_01_01_000001_create_login_tables.php|unsignedInteger|absent_days' => 1,
        'packages/nexus-login/database/migrations/shard/2026_01_01_000001_create_login_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-mailbox/database/migrations/master/2026_01_01_000001_create_mailbox_tables.php|unsignedInteger|amount' => 1,
        'packages/nexus-mailbox/database/migrations/master/2026_01_01_000001_create_mailbox_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-mailbox/database/migrations/master/2026_01_01_000001_create_mailbox_tables.php|unsignedInteger|expires_in_days' => 1,
        'packages/nexus-mailbox/database/migrations/master/2026_01_01_000001_create_mailbox_tables.php|unsignedInteger|sort_desc' => 1,
        'packages/nexus-mission/database/migrations/master/2026_01_01_000001_create_mission_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-mission/database/migrations/master/2026_01_01_000001_create_mission_tables.php|unsignedInteger|sort_order' => 2,
        'packages/nexus-mission/database/migrations/master/2026_01_01_000001_create_mission_tables.php|unsignedInteger|target_value' => 1,
        'packages/nexus-mission/database/migrations/shard/2026_01_01_000001_create_mission_tables.php|unsignedInteger|progress_value' => 1,
        'packages/nexus-reward-track/database/migrations/master/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|amount' => 1,
        'packages/nexus-reward-track/database/migrations/master/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-reward-track/database/migrations/master/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|required_progress' => 1,
        'packages/nexus-reward-track/database/migrations/master/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|sort_desc' => 1,
        'packages/nexus-reward-track/database/migrations/master/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|sort_order' => 3,
        'packages/nexus-reward-track/database/migrations/shard/2026_01_01_000001_create_reward_track_tables.php|unsignedInteger|current_progress' => 1,
        'packages/nexus-stamina/database/migrations/shard/2026_01_01_000001_create_stamina_log_tables.php|integer|stamina_diff' => 1,
        'packages/nexus-stamina/database/migrations/shard/2026_01_01_000001_create_stamina_log_tables.php|unsignedInteger|after_stamina' => 1,
        'packages/nexus-stamina/database/migrations/shard/2026_01_01_000001_create_stamina_log_tables.php|unsignedInteger|before_stamina' => 1,
        'packages/nexus-stamina/database/migrations/shard/2026_01_01_000001_create_stamina_tables.php|unsignedInteger|current_stamina' => 1,
        'packages/nexus-tag/database/migrations/master/2026_01_01_000001_create_tag_tables.php|unsignedInteger|sort_order' => 1,
        'packages/nexus-trade/database/migrations/master/2026_01_01_000001_create_trade_tables.php|unsignedInteger|content_quantity' => 1,
        'packages/nexus-trade/database/migrations/master/2026_01_01_000001_create_trade_tables.php|unsignedInteger|cost_amount' => 1,
        'packages/nexus-trade/database/migrations/master/2026_01_01_000001_create_trade_tables.php|unsignedInteger|sort_order' => 3,
        'packages/nexus-trade/database/migrations/master/2026_01_01_000001_create_trade_tables.php|unsignedInteger|trade_limit' => 1,
        'packages/nexus-trade/database/migrations/shard/2026_01_01_000001_create_trade_log_tables.php|unsignedInteger|cost_amount' => 1,
        'packages/nexus-trade/database/migrations/shard/2026_01_01_000001_create_trade_log_tables.php|unsignedInteger|quantity' => 1,
        'packages/nexus-trade/database/migrations/shard/2026_01_01_000001_create_trade_tables.php|unsignedInteger|trade_count' => 1,
        'packages/nexus-version/database/migrations/system/2026_01_01_000001_create_version_tables.php|integer|file_count' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|smallInteger|level' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|smallInteger|vip_level' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|amount' => 2,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|content_quantity' => 2,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|loop_days' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|required_point' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|sort_desc' => 2,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedInteger|sort_order' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedSmallInteger|daily_diamond_bonus' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedSmallInteger|max_stamina_bonus' => 1,
        'packages/nexus-vip/database/migrations/master/2026_01_01_000001_create_vip_tables.php|unsignedTinyInteger|vip_level' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|integer|point_diff' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedInteger|after_vip_point' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedInteger|before_vip_point' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedInteger|reward_amount' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedTinyInteger|after_vip_level' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedTinyInteger|before_vip_level' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_log_tables.php|unsignedTinyInteger|vip_level' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_tables.php|unsignedInteger|day' => 1,
        'packages/nexus-vip/database/migrations/shard/2026_01_01_000001_create_vip_tables.php|unsignedTinyInteger|vip_level' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|integer|amount_diff' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|integer|free_amount_diff' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|integer|paid_amount_diff' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|after_current_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|after_free_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|after_paid_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|before_current_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|before_free_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php|unsignedInteger|before_paid_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_tables.php|unsignedInteger|current_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_tables.php|unsignedInteger|free_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_tables.php|unsignedInteger|initial_amount' => 1,
        'packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_tables.php|unsignedInteger|paid_amount' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|cancelled_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|created_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|expiration' => 2,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|failed_jobs' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|finished_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|pending_jobs' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|integer|total_jobs' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|available_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|created_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|reserved_at' => 1,
        'tool/database/migrations/admin/0001_01_01_000001_create_laravel_tables.php|unsignedTinyInteger|attempts' => 1,
        'tool/database/migrations/admin/2026_01_01_000001_create_game_tables.php|integer|last_activity' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|cancelled_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|created_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|expiration' => 2,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|failed_jobs' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|finished_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|pending_jobs' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|integer|total_jobs' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|available_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|created_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|unsignedInteger|reserved_at' => 1,
        'tool/database/migrations/tool/0001_01_01_000001_create_laravel_tables.php|unsignedTinyInteger|attempts' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|integer|display_order' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|integer|priority' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|unsignedInteger|error_count' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|unsignedInteger|new_users' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|unsignedInteger|total_count' => 1,
        'tool/database/migrations/tool/2026_01_01_000001_create_game_tables.php|unsignedInteger|unique_users' => 1,
    ];

    #[Test]
    public function test_integer_columns_are_bigint_except_boolean(): void
    {
        $actual = $this->integerColumnDefinitions();

        $newViolations = [];
        foreach ($actual as $key => $count) {
            $allowed = self::ALLOWED_LEGACY[$key] ?? 0;
            if ($count > $allowed) {
                $newViolations[] = "{$key} （{$count} 件。許可 {$allowed} 件）";
            }
        }

        $this->assertSame(
            [],
            $newViolations,
            "整数系の列を新しく定義しています。列は boolean 以外 BigInt にしてください（.claude/database.md）:\n"
            .implode("\n", $newViolations)
        );

        $staleEntries = [];
        foreach (self::ALLOWED_LEGACY as $key => $allowed) {
            $count = $actual[$key] ?? 0;
            if ($count < $allowed) {
                $staleEntries[] = "{$key} （許可 {$allowed} 件、実在 {$count} 件）";
            }
        }

        $this->assertSame(
            [],
            $staleEntries,
            "BigInt に直した列が、許可リストに残っています。ALLOWED_LEGACY から消してください:\n"
            .implode("\n", $staleEntries)
        );
    }

    /**
     * @return array<string, int> 「ファイル|定義の型|列名」 => 件数
     */
    private function integerColumnDefinitions(): array
    {
        $root = dirname(__DIR__, 3);

        $patterns = [
            $root.'/api/database/migrations/*/*.php',
            $root.'/packages/*/database/migrations/*/*.php',
            $root.'/tool/database/migrations/*/*.php',
        ];

        $counts = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $source = (string) file_get_contents($file);
                $relative = substr($file, strlen($root) + 1);

                preg_match_all(
                    '/\$table->('.self::INTEGER_TYPES.")\(\s*'([^']+)'/",
                    $source,
                    $matches,
                    PREG_SET_ORDER
                );

                foreach ($matches as $match) {
                    $key = "{$relative}|{$match[1]}|{$match[2]}";
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
        }

        ksort($counts);

        return $counts;
    }
}
