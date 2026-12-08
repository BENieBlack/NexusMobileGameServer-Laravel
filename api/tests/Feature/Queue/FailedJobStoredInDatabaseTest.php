<?php

namespace Tests\Feature\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * 失敗したキュージョブが system 接続の failed_jobs に残ることを検証する
 *
 * 既定のまま（file）だとコンテナを作り直すと失敗の記録が消え、queue:failed / queue:retry も使えない。
 * ワーカー（queue:work）を実際に1回動かし、失敗がテーブルに入るところまで通しで確かめる。
 */
class FailedJobStoredInDatabaseTest extends TestCase
{
    use RefreshMultipleDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        // テストの既定キューは sync（失敗が記録されず例外になる）。jobs も system に置いた
        // database キューに切り替え、本番のワーカー と同じ経路を通す
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'system',
            'queue.failed.driver' => 'database-uuids',
        ]);
        $this->app->forgetInstance('queue');
        $this->app->forgetInstance('queue.failer');
        $this->app->forgetInstance('queue.worker');
        // Queue ファサードが切り替え前の実体を握っていると dispatch が古い接続へ行く
        Facade::clearResolvedInstance('queue');
    }

    /**
     * 環境変数が未設定のときの既定が database-uuids / system であること
     *
     * 上のテストは driver を上書きするため、既定や .env が file に戻っても気づけない。
     * phpunit.xml・.env の値に左右されないよう、環境変数を外して設定ファイルを読み直す。
     */
    #[Test]
    public function test_failed_job_defaults_are_database_uuids_on_system_when_env_is_unset(): void
    {
        $names = ['QUEUE_FAILED_DRIVER', 'QUEUE_FAILED_DATABASE'];
        $repository = Env::getRepository();
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = $repository->get($name);
            $repository->clear($name);
        }

        try {
            $config = require config_path('queue.php');
        } finally {
            foreach ($saved as $name => $value) {
                if ($value !== null) {
                    $repository->set($name, $value);
                }
            }
        }

        $this->assertSame('database-uuids', $config['failed']['driver']);
        $this->assertSame('system', $config['failed']['database']);
        $this->assertSame('failed_jobs', $config['failed']['table']);
    }

    #[Test]
    public function test_failed_queue_job_is_stored_in_system_failed_jobs_table(): void
    {
        $this->assertSame('system', config('queue.failed.database'));
        $this->assertSame('failed_jobs', config('queue.failed.table'));

        dispatch(new AlwaysFailingJob);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
        ]);

        $failed = DB::connection('system')->table('failed_jobs')->get();
        $this->assertCount(1, $failed);
        $this->assertSame('database', $failed[0]->connection);
        $this->assertStringContainsString('always failing job', $failed[0]->exception);
        // payload は JSON（バックスラッシュがエスケープされる）なのでデコードして比べる
        $payload = json_decode($failed[0]->payload, true);
        $this->assertSame(AlwaysFailingJob::class, $payload['displayName']);
        $this->assertNotEmpty($failed[0]->uuid);
        // 処理済みのジョブはキューに残らない
        $this->assertSame(0, DB::connection('system')->table('jobs')->count());
    }
}

/**
 * 必ず失敗するジョブ（テスト専用）
 */
class AlwaysFailingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('always failing job');
    }
}
