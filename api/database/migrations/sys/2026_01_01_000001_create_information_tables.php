<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * お知らせ（運営からの告知）テーブル（sysDB）。設計: docs/design/information/db.md
     * 置き場所が api/ 側なのは、お知らせが他の機能・他のタイトルから使われない小さい機能のため（db.md 9 節。.claude/database.md 3 節）
     */
    public function up(): void
    {
        Schema::create('sys_information', function (Blueprint $table) {
            $table->id()->comment('お知らせID（API の sys_information_id。端末の既読の鍵なので、払い出した ID は再利用しない）');
            $table->string('title', 255)->comment('一覧に出すタイトル（日本語のみ）');
            $table->string('category', 32)->comment('カテゴリ（important / event / gacha / maintenance / bug）。ENUM 型は使わない');
            $table->string('url', 500)->comment('本文（HTML）の場所。/ で始まる相対パス、または http(s):// の絶対 URL');
            $table->bigInteger('display_order')->default(0)->comment('表示順（大きいほど先。負の値も可）');
            $table->dateTime('start_at')->comment('公開開始（この日時以降に公開。UTC）');
            $table->dateTime('end_at')->nullable()->comment('公開終了（この日時になると非公開。UTC。NULL = 無期限）');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'))->comment('作成日時');
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'))->comment('更新日時');

            // カテゴリで絞り、display_order 降順・start_at 降順で上位 N 件を取るクエリに合わせる
            $table->index(['category', 'display_order', 'start_at'], 'idx_category_display_order');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sys_information');
    }
};
