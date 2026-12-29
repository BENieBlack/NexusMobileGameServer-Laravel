<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ========================================
        // mst_player_level: プレイヤーレベルマスター
        // ========================================
        Schema::create('mst_player_level', function (Blueprint $table) {
            $table->string('id')->primary()->comment('ID（levelの文字列。例 1）');
            $table->bigInteger('deploy_key')->default(2026010101)->comment('デプロイキー');
            $table->unsignedBigInteger('level')->comment('レベル');
            $table->unsignedBigInteger('required_exp')->comment('このレベルに到達するために必要な累積経験値');
            $table->unsignedBigInteger('max_stamina')->comment('このレベルでの最大スタミナ');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'))->comment('作成日時');
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'))->comment('更新日時');

            $table->unique('level', 'uk_player_level');
            $table->index('deploy_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mst_player_level');
    }
};
