<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ========================================
        // tol_master_status: マスターデータステータス管理
        // ========================================
        Schema::connection('tool')->create('tol_master_status', function (Blueprint $table) {
            $table->id()->comment('ID');
            $table->bigInteger('deploy_key')->comment('デプロイキー');
            $table->enum('status', ['preparing', 'ready', 'active', 'archived'])->comment('ステータス');
            $table->text('note')->nullable()->comment('備考');
            $table->dateTime('created_at')->nullable()->comment('作成日時');
            $table->dateTime('updated_at')->nullable()->comment('更新日時');

            $table->index('deploy_key');
            $table->index('status');
        });

        // ========================================
        // tol_asset_status: アセットステータス管理
        // ========================================
        Schema::connection('tool')->create('tol_asset_status', function (Blueprint $table) {
            $table->id()->comment('ID');
            $table->bigInteger('deploy_key')->comment('デプロイキー');
            $table->string('asset_type', 50)->comment('アセットタイプ');
            $table->string('version', 50)->comment('バージョン');
            $table->enum('status', ['preparing', 'ready', 'active', 'archived'])->comment('ステータス');
            $table->string('cdn_url', 255)->nullable()->comment('CDN URL');
            $table->text('note')->nullable()->comment('備考');
            $table->dateTime('created_at')->nullable()->comment('作成日時');
            $table->dateTime('updated_at')->nullable()->comment('更新日時');

            $table->index('deploy_key');
            $table->index('status');
        });

        // ========================================
        // tol_master_deploy_run: マスターデプロイ操作の実行記録
        // 設計: docs/design/master-distribution/db.md 5 節
        // ========================================
        Schema::connection('tool')->create('tol_master_deploy_run', function (Blueprint $table) {
            $table->id()->comment('ID');
            $table->enum('kind', ['build', 'import', 'rollback', 'cancel_schedule', 'deactivate', 'cleanup', 'finalize'])
                ->comment('操作の種類 (build = シートから畳んで成果物を作る, import = 上流の成果物を取り込む, rollback = 巻き戻し, cancel_schedule = 予約の取り消し, deactivate = 緊急停止・再開, cleanup = 掃除, finalize = QA完了の印)');
            $table->enum('mode', ['explicit', 'fixed'])->nullable()->comment('buildのみ。Tを環境の明示キーで決めた(explicit)か固定キー(fixed)か。他のkindはnull');
            $table->bigInteger('deploy_key')->nullable()->comment('対象のdeploy_key（buildはT。cleanupと開始前の失敗はnull）');
            $table->enum('status', ['running', 'succeeded', 'failed', 'aborted'])->comment('実行状態');
            $table->enum('phase', [
                'lock', 'read', 'validate', 'fold', 'work_db', 'artifact', 'pull', 'verify', 'check',
                'version_db', 'check_rows', 'store', 'register', 'drop', 'done',
            ])->comment('最後に着手した段階（kindごとに取りうる値が違う。version_dbはbuild・import・rollback・deactivateで共有）');
            $table->unsignedBigInteger('adm_account_id')->nullable()->comment('実行した管理者（adm_account.id。CLI 実行は null）');
            $table->string('app_env', 32)->comment('実行時の APP_ENV');
            $table->string('master_hash', 64)->nullable()->comment('成果物のhash（完全な64文字）');
            $table->string('artifact_dir', 128)->nullable()->comment('成果物のディレクトリ名（{deploy_key}_{hash}）');
            $table->string('mst_database', 64)->nullable()->comment('作った版のDB名（DBを作る直前に書く。孤児の追跡用）');
            $table->string('schema_fingerprint', 64)->nullable()->comment('作ったDBのスキーマ版');
            $table->dateTime('start_at')->nullable()->comment('登録したsys_deploy.start_at（UTC）');
            $table->unsignedBigInteger('sys_deploy_master_id')->nullable()->comment('登録または再利用した sys_deploy_master の ID');
            $table->unsignedBigInteger('sys_deploy_id')->nullable()->comment('足した sys_deploy の ID');
            $table->boolean('is_new')->nullable()->comment('新しい (deploy_key, hash) を登録したか（既存を再利用したら false）');
            $table->json('summary')->nullable()->comment('表ごとの件数・row_digest・work_database・created_database_list（この run が新規に作ったDB名）・warning_list・cache_invalidated・follow_check など');
            $table->string('error_code', 50)->nullable()->comment('エラーコード');
            $table->text('error_message')->nullable()->comment('利用者に出したメッセージ');
            $table->dateTime('started_at')->comment('開始日時（UTC）');
            $table->dateTime('finished_at')->nullable()->comment('終了日時');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'))->comment('作成日時');
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'))->comment('更新日時');

            $table->index('kind');
            $table->index('mst_database');
            $table->index('deploy_key');
            $table->index('status');
            $table->index('started_at');
        });

        // ========================================
        // tol_banner: バナー管理
        // ========================================
        Schema::connection('tool')->create('tol_banner', function (Blueprint $table) {
            $table->id()->comment('バナーID');
            $table->string('title')->comment('タイトル');
            $table->enum('banner_type', ['home', 'gacha', 'event', 'shop', 'news'])->comment('バナータイプ');
            $table->string('image_url')->comment('画像URL');
            $table->enum('link_type', ['external', 'internal', 'gacha', 'shop', 'event'])->comment('リンクタイプ');
            $table->string('link_url')->nullable()->comment('リンクURL');
            $table->bigInteger('display_order')->default(0)->comment('表示順序');
            $table->dateTime('start_at')->nullable()->comment('開始日時');
            $table->dateTime('end_at')->nullable()->comment('終了日時');
            $table->boolean('is_active')->default(true)->comment('有効フラグ');
            $table->dateTime('created_at')->nullable()->comment('作成日時');
            $table->dateTime('updated_at')->nullable()->comment('更新日時');

            $table->index('banner_type');
            $table->index('display_order');
            $table->index('is_active');
        });

        // ========================================
        // tol_cache_control: キャッシュ管理
        // ========================================
        Schema::connection('tool')->create('tol_cache_control', function (Blueprint $table) {
            $table->id()->comment('ID');
            $table->string('cache_key')->comment('キャッシュキー');
            $table->enum('cache_type', ['player', 'master', 'ranking', 'all'])->comment('キャッシュタイプ');
            $table->unsignedBigInteger('target_id')->nullable()->comment('対象ID');
            $table->unsignedBigInteger('executed_by')->nullable()->comment('実行者ID');
            $table->dateTime('executed_at')->nullable()->comment('実行日時');
            $table->text('note')->nullable()->comment('備考');

            $table->index('cache_type');
            $table->index('executed_at');
        });

        // ========================================
        // tol_maintenance: メンテナンス管理
        // ========================================
        Schema::connection('tool')->create('tol_maintenance', function (Blueprint $table) {
            $table->id()->comment('メンテナンスID');
            $table->string('title')->comment('タイトル');
            $table->text('message')->comment('メッセージ');
            $table->dateTime('start_at')->comment('開始日時');
            $table->dateTime('end_at')->comment('終了日時');
            $table->boolean('is_active')->default(true)->comment('有効フラグ');
            $table->unsignedBigInteger('created_by')->nullable()->comment('作成者ID');
            $table->dateTime('created_at')->nullable()->comment('作成日時');
            $table->dateTime('updated_at')->nullable()->comment('更新日時');

            $table->index('is_active');
        });

        // ========================================
        // tol_notice: お知らせ管理
        // ========================================
        Schema::connection('tool')->create('tol_notice', function (Blueprint $table) {
            $table->id()->comment('お知らせID');
            $table->string('title')->comment('タイトル');
            $table->text('content')->comment('内容');
            $table->enum('notice_type', ['maintenance', 'update', 'event', 'bug', 'other'])->comment('お知らせタイプ');
            $table->bigInteger('priority')->default(0)->comment('優先度');
            $table->dateTime('start_at')->nullable()->comment('開始日時');
            $table->dateTime('end_at')->nullable()->comment('終了日時');
            $table->boolean('is_active')->default(true)->comment('有効フラグ');
            $table->unsignedBigInteger('created_by')->nullable()->comment('作成者ID');
            $table->dateTime('created_at')->nullable()->comment('作成日時');
            $table->dateTime('updated_at')->nullable()->comment('更新日時');

            $table->index('notice_type');
            $table->index('priority');
            $table->index('is_active');
        });

        Schema::connection('tool')->create('tol_dashboard_retention', function (Blueprint $table) {
            $table->id()->comment('自動採番ID');
            $table->date('cohort_date')->unique()->comment('コホート日（初回アクセス日）');
            $table->unsignedBigInteger('new_users')->default(0)->comment('新規ユーザー数');
            $table->decimal('d1', 5, 2)->nullable();
            $table->decimal('d2', 5, 2)->nullable();
            $table->decimal('d3', 5, 2)->nullable();
            $table->decimal('d4', 5, 2)->nullable();
            $table->decimal('d5', 5, 2)->nullable();
            $table->decimal('d6', 5, 2)->nullable();
            $table->decimal('d7', 5, 2)->nullable();
            $table->decimal('d14', 5, 2)->nullable();
            $table->decimal('d30', 5, 2)->nullable();
            $table->decimal('d60', 5, 2)->nullable();
            $table->decimal('d90', 5, 2)->nullable();
            $table->dateTime('calculated_at')->comment('集計実行日時');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'));
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'));
            $table->index('cohort_date');
            $table->index('calculated_at');
        });

        Schema::connection('tool')->create('tol_dashboard_access_cache', function (Blueprint $table) {
            $table->id();
            $table->date('access_date')->unique()->comment('集計対象日');
            $table->unsignedBigInteger('total_count')->default(0)->comment('総アクセス数（全シャード合計）');
            $table->unsignedBigInteger('unique_users')->default(0)->comment('ユニークユーザー数');
            $table->unsignedBigInteger('error_count')->default(0)->comment('エラー数（status_code >= 400）');
            $table->dateTime('calculated_at')->comment('集計実行日時');
            $table->dateTime('created_at')->default(DB::raw('CURRENT_TIMESTAMP'));
            $table->dateTime('updated_at')->default(DB::raw('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'));
            $table->index('access_date');
            $table->index('calculated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('tool')->dropIfExists('tol_dashboard_access_cache');
        Schema::connection('tool')->dropIfExists('tol_dashboard_retention');
        Schema::connection('tool')->dropIfExists('tol_notice');
        Schema::connection('tool')->dropIfExists('tol_maintenance');
        Schema::connection('tool')->dropIfExists('tol_cache_control');
        Schema::connection('tool')->dropIfExists('tol_banner');
        Schema::connection('tool')->dropIfExists('tol_master_deploy_run');
        Schema::connection('tool')->dropIfExists('tol_asset_status');
        Schema::connection('tool')->dropIfExists('tol_master_status');
    }
};
