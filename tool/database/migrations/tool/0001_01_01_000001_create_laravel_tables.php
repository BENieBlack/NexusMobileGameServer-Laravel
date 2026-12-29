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
        // Cache tables
        Schema::connection('tool')->create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration');
        });

        Schema::connection('tool')->create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration');
        });

        // Job tables
        Schema::connection('tool')->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedBigInteger('attempts');
            $table->unsignedBigInteger('reserved_at')->nullable();
            $table->unsignedBigInteger('available_at');
            $table->unsignedBigInteger('created_at');
        });

        Schema::connection('tool')->create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->bigInteger('total_jobs');
            $table->bigInteger('pending_jobs');
            $table->bigInteger('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->bigInteger('cancelled_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('finished_at')->nullable();
        });

        Schema::connection('tool')->create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->dateTime('failed_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('tool')->dropIfExists('failed_jobs');
        Schema::connection('tool')->dropIfExists('job_batches');
        Schema::connection('tool')->dropIfExists('jobs');
        Schema::connection('tool')->dropIfExists('cache_locks');
        Schema::connection('tool')->dropIfExists('cache');
    }
};
