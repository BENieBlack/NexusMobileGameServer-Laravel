<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use App\Services\AccessCacheService;
use App\Services\MasterDeployTargetService;
use App\Services\RetentionCacheService;
use App\Support\AdminPage;
use App\Support\LogShardConnections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 実コントローラ経由で、Inertia の共有プロップ auth（permitted_pages・is_super_admin）が画面に届くことのテスト
 *
 * コントローラが Inertia::render に 'auth' を渡すと、共有プロップの auth が丸ごと置き換わり（トップレベルのキーはマージされない）、
 * 画面のボタン・メニューの出し分けが全部消える。RoutePageAccessTest は代役のコントローラを使うので、これは拾えない。
 */
class InertiaSharedPropsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        $this->withoutVite();

        // /master-import: target の組み立ては DB・設定を要るので差し替える（見たいのは共有プロップだけ）
        $this->mock(MasterDeployTargetService::class, function ($mock): void {
            $mock->shouldReceive('build')->andReturn([]);
        });
        // /dashboard: 集計サービスは差し替える。売上は shard のテーブルを読むので、最小のテーブルを作る
        $this->mock(AccessCacheService::class, function ($mock): void {
            $mock->shouldReceive('getAccessStats')->andReturn(['labels' => [], 'data' => [], 'is_calculating' => false]);
        });
        $this->mock(RetentionCacheService::class, function ($mock): void {
            $mock->shouldReceive('getRetentionStatsWithStatus')->andReturn(['rows' => [], 'is_calculating' => false]);
        });
        foreach (LogShardConnections::names() as $connection) {
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_in_app_purchase');
            DB::connection($connection)->statement(
                'CREATE TABLE log_action_in_app_purchase ('
                .'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, status VARCHAR(32) NOT NULL, currency_code VARCHAR(8) NOT NULL, '
                .'pay_amount DECIMAL(12,2) NOT NULL, system_at DATETIME NOT NULL)'
            );
        }
    }

    protected function tearDown(): void
    {
        foreach (LogShardConnections::names() as $connection) {
            DB::connection($connection)->statement('DROP TABLE IF EXISTS log_action_in_app_purchase');
        }
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];
    }

    private function loginAsOperatorWith(AdminPage ...$pages): void
    {
        $account = AdmAccount::create(['name' => 'operator', 'email' => 'operator@example.com', 'password' => Hash::make('password')]);
        $role = AdmRole::create(['id' => 'role-a', 'name' => 'role-a']);
        foreach ($pages as $page) {
            AdmPage::firstOrCreate(['id' => $page->value]);
            $role->permittedPages()->attach($page->value);
        }
        $account->roles()->attach($role->id);
        $this->actingAs($account->fresh());
    }

    private function loginAsSuperAdmin(): void
    {
        $this->actingAs(AdmAccount::create(['name' => 'admin', 'email' => config('auth.super_admin_email'), 'password' => Hash::make('password')]));
    }

    /**
     * @return array<string, mixed>
     */
    private function authProps(string $uri): array
    {
        return $this->withHeaders($this->inertiaHeaders())->get($uri)->assertOk()->json('props.auth');
    }

    #[Test]
    public function マスター画面の共有プロップはスーパー管理者に全_i_dとtrueを返す(): void
    {
        $this->loginAsSuperAdmin();

        $auth = $this->authProps('/master-import');

        $this->assertSame(AdminPage::values(), $auth['permitted_pages']);
        $this->assertTrue($auth['is_super_admin']);
        $this->assertSame(config('auth.super_admin_email'), $auth['user']['email']);
    }

    #[Test]
    public function マスター画面の共有プロップは担当者に許可した_i_dだけとfalseを返す(): void
    {
        $this->loginAsOperatorWith(AdminPage::MasterView, AdminPage::MasterSwitch);

        $auth = $this->authProps('/master-import');

        $this->assertSame(['master.view', 'master.switch'], $auth['permitted_pages']);
        $this->assertFalse($auth['is_super_admin']);
        $this->assertSame('operator@example.com', $auth['user']['email']);
    }

    #[Test]
    public function ダッシュボードの共有プロップも実コントローラ経由で残る(): void
    {
        $this->loginAsOperatorWith(AdminPage::Dashboard);
        $auth = $this->authProps('/dashboard');
        $this->assertSame(['dashboard'], $auth['permitted_pages']);
        $this->assertFalse($auth['is_super_admin']);
    }

    #[Test]
    public function ダッシュボードの共有プロップはスーパー管理者に全_i_dを返す(): void
    {
        $this->loginAsSuperAdmin();
        $auth = $this->authProps('/dashboard');
        $this->assertSame(AdminPage::values(), $auth['permitted_pages']);
        $this->assertTrue($auth['is_super_admin']);
    }
}
