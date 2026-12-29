<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * シャード DB 用スタミナテーブル作成マイグレーション
 *
 * 注意: このマイグレーションは`php artisan shard:migrate`で実行してください。
 * ShardMigrateCommandが全シャード（shard1, shard2, ...）に対して自動的に実行します。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ========================================
        // trx_stamina: プレイヤースタミナ管理
        // ========================================
        Schema::create('trx_stamina', function (Blueprint $table) {
            $table->unsignedBigInteger('sys_player_id')->comment('sys_playerテーブルのID');
            $table->string('type', 50)->default('normal')->comment('スタミナタイプ（normal, raid, pvp, event等）');
            $table->unsignedBigInteger('current_stamina')->default(0)->comment('現在のスタミナ');
            $table->decimal('recovery_rate_multiplier', 5, 2)->default(1.00)->comment('回復速度倍率（VIP特典等）');
            $table->dateTime('last_recovery_at')->comment('最後の回復計算時刻');
            $table->boolean('is_delete')->default(false)->comment('論理削除フラグ');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'))->comment('作成日時');
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'))->comment('更新日時');

            $table->primary(['sys_player_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trx_stamina');
    }
};
