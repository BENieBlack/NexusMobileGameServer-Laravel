<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePageAccess;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use App\Support\AdminPage;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ページ単位の許可（page.access）のテスト
 *
 * PR 1 では本物のルートに page.access を付けていないので、テスト用ルート（/__page_access/*）に直接付けて確かめる。
 * 設計: docs/design/tool-role-permission/design.md の 4 節・9 節
 */
class PageAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);

        Route::middleware(['web', 'auth', 'page.access:dashboard'])->get('/__page_access/dashboard', fn () => 'ok');
        Route::middleware(['web', 'auth', 'page.access:master.build'])->post('/__page_access/build', fn () => 'ok');
        Route::middleware(['web', 'auth', 'page.access:master.import,master.switch,master.maintenance'])->post('/__page_access/any', fn () => 'ok');
        Route::middleware(['web', 'auth', 'page.access:dashboard,no.such.page'])->get('/__page_access/bogus', fn () => 'ok');
        Route::middleware(['web', 'auth', 'page.access'])->get('/__page_access/no-argument', fn () => 'ok');
        Route::middleware(['web', 'page.access:dashboard'])->get('/__page_access/no-auth', fn () => 'ok');
        // ルートモデルバインディング（存在しない ID は 404）より前に判定されるか
        Route::middleware(['web', 'auth', 'page.access:master.build'])->get('/__page_access/accounts/{account}', fn (AdmAccount $account) => 'ok');
        Route::middleware(['web', 'auth', 'super.admin'])->get('/__page_access/super/{account}', fn (AdmAccount $account) => 'ok');
        Route::middleware(['web', 'auth', 'page.access:dashboard'])->get('/__page_access/inertia', fn () => Inertia::render('Dashboard'));
    }

    private function makeAccount(string $name = 'operator', string $email = 'operator@example.com'): AdmAccount
    {
        return AdmAccount::create(['name' => $name, 'email' => $email, 'password' => Hash::make('password')]);
    }

    /**
     * @param  list<AdminPage>  $pages
     */
    private function operatorWith(array $pages, string $roleId = 'role-a', ?AdmAccount $account = null): AdmAccount
    {
        $account ??= $this->makeAccount();
        $role = AdmRole::firstOrCreate(['id' => $roleId], ['name' => $roleId]);
        foreach ($pages as $page) {
            AdmPage::firstOrCreate(['id' => $page->value]);
            $role->permittedPages()->syncWithoutDetaching([$page->value]);
        }
        $account->roles()->syncWithoutDetaching([$role->id]);

        return $account->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];
    }

    private function loginAsSuperAdmin(): AdmAccount
    {
        $account = $this->makeAccount('admin', config('auth.super_admin_email'));
        $this->actingAs($account);

        return $account;
    }

    // ---- 許可・拒否 ----

    #[Test]
    public function ロールが無ければ403(): void
    {
        $this->actingAs($this->makeAccount());

        $this->get('/__page_access/dashboard')->assertForbidden();
    }

    #[Test]
    public function 許可が空のロールだけでは403(): void
    {
        $this->actingAs($this->operatorWith([]));

        $this->get('/__page_access/dashboard')->assertForbidden();
    }

    #[Test]
    public function 別のページだけ許可されていれば403(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::MasterView, AdminPage::MasterImport]));

        $this->post('/__page_access/build')->assertForbidden();
    }

    #[Test]
    public function 許可を足した後の別のリクエストでは判定が変わる(): void
    {
        // 本番はリクエストごとにアカウントを取り直す。権限の変更は次のリクエストから効く
        $account = $this->operatorWith([AdminPage::Dashboard]);
        $this->actingAs($account);
        $this->post('/__page_access/build')->assertForbidden();

        $this->operatorWith([AdminPage::MasterBuild], 'role-a', $account);
        $this->actingAs($account->fresh());

        $this->post('/__page_access/build')->assertOk();
    }

    #[Test]
    public function 許可されたページは通る(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::Dashboard, AdminPage::MasterBuild]));

        $this->get('/__page_access/dashboard')->assertOk();
        $this->post('/__page_access/build')->assertOk();
    }

    #[Test]
    public function ロールが複数なら許可は和集合になる(): void
    {
        $account = $this->operatorWith([AdminPage::Dashboard], 'role-a');
        $account = $this->operatorWith([AdminPage::MasterBuild], 'role-b', $account);
        $this->actingAs($account);

        $this->get('/__page_access/dashboard')->assertOk();
        $this->post('/__page_access/build')->assertOk();
        $this->post('/__page_access/any')->assertForbidden();
    }

    #[Test]
    public function スーパー管理者は許可が無くても常に通る(): void
    {
        $this->loginAsSuperAdmin();

        $this->get('/__page_access/dashboard')->assertOk();
        $this->post('/__page_access/build')->assertOk();
        $this->post('/__page_access/any')->assertOk();
    }

    #[Test]
    public function 名前がadminでもメールアドレスが違えば許可リストで判定される(): void
    {
        $this->actingAs($this->makeAccount('admin', 'someone-else@example.com'));
        $this->get('/__page_access/dashboard')->assertForbidden();

        $this->actingAs($this->operatorWith([AdminPage::Dashboard], 'role-x', $this->makeAccount('admin', 'another@example.com')));
        $this->get('/__page_access/dashboard')->assertOk();
        $this->post('/__page_access/build')->assertForbidden();
    }

    #[Test]
    public function 複数の_i_dはいずれか1つで通り_どれも無ければ403(): void
    {
        foreach ([AdminPage::MasterImport, AdminPage::MasterSwitch, AdminPage::MasterMaintenance] as $i => $page) {
            $this->actingAs($this->operatorWith([$page], 'any-'.$i, $this->makeAccount('op'.$i, "op{$i}@example.com")));
            $this->post('/__page_access/any')->assertOk();
        }

        $this->actingAs($this->operatorWith([AdminPage::MasterBuild, AdminPage::MasterView], 'none', $this->makeAccount('op9', 'op9@example.com')));
        $this->post('/__page_access/any')->assertForbidden();
    }

    #[Test]
    public function 未ログインは403(): void
    {
        $this->get('/__page_access/no-auth')->assertForbidden();
    }

    #[Test]
    public function enumに無い_i_dの指定は_logic_exception(): void
    {
        $this->withoutExceptionHandling();
        $this->actingAs($this->operatorWith([AdminPage::Dashboard]));

        $this->expectException(LogicException::class);
        $this->get('/__page_access/bogus');
    }

    #[Test]
    public function 引数が無い指定は_logic_exception(): void
    {
        $this->withoutExceptionHandling();
        $this->actingAs($this->operatorWith([AdminPage::Dashboard]));

        $this->expectException(LogicException::class);
        $this->get('/__page_access/no-argument');
    }

    // ---- 拒否の応答とログ ----

    #[Test]
    public function 拒否の応答の本文にページ_i_dなどを出さない(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::Dashboard], 'role-secret'));

        $response = $this->post('/__page_access/build')->assertForbidden();

        $this->assertStringNotContainsString('master.build', $response->getContent());
        $this->assertStringNotContainsString('role-secret', $response->getContent());
    }

    #[Test]
    public function 拒否を警告ログに残す_メールアドレスと本文は残さない(): void
    {
        $operator = $this->makeAccount();
        $this->actingAs($operator);
        Log::spy();

        $this->post('/__page_access/any?token=query-secret', ['password' => 'secret-value-123'])->assertForbidden();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($operator) {
            $encoded = json_encode($context);

            return $context['account_id'] === $operator->id
                && $context['method'] === 'POST'
                && $context['path'] === '__page_access/any'
                && $context['pages'] === ['master.import', 'master.switch', 'master.maintenance']
                && ! str_contains($encoded, 'secret-value-123')
                && ! str_contains($encoded, 'query-secret')
                && ! str_contains($encoded, 'operator@example.com');
        })->once();
    }

    // ---- クエリ数 ----

    #[Test]
    public function 判定の_selec_tは1リクエストで1回(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::Dashboard]));
        DB::connection('admin')->enableQueryLog();

        $this->get('/__page_access/dashboard')->assertOk();

        $selects = array_filter(
            DB::connection('admin')->getQueryLog(),
            fn (array $q): bool => str_contains($q['query'], 'adm_permission'),
        );
        $this->assertCount(1, $selects);
    }

    #[Test]
    public function 同じインスタンスで繰り返し聞いても_selec_tは1回(): void
    {
        $account = $this->operatorWith([AdminPage::Dashboard]);
        DB::connection('admin')->enableQueryLog();

        $account->canAccessPage(AdminPage::Dashboard);
        $account->canAccessPage(AdminPage::MasterView);
        $account->permittedPageIds();

        $this->assertCount(1, DB::connection('admin')->getQueryLog());
    }

    // ---- 共有プロップ ----

    /**
     * @return array<string, mixed>
     */
    private function sharedAuth(string $uri): array
    {
        $response = $this->get($uri, $this->inertiaHeaders())->assertOk();

        /** @var array<string, mixed> */
        return $response->json('props.auth');
    }

    #[Test]
    public function 共有プロップは担当者に許可されたページを返す(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::Dashboard, AdminPage::MasterView]));

        $auth = $this->sharedAuth('/__page_access/inertia');

        $this->assertSame(['dashboard', 'master.view'], $auth['permitted_pages']);
        $this->assertFalse($auth['is_super_admin']);
        $this->assertSame('operator@example.com', $auth['user']['email']);
        $this->assertSame(['user', 'permitted_pages', 'is_super_admin'], array_keys($auth));
    }

    #[Test]
    public function 共有プロップはスーパー管理者に全_i_dを返す(): void
    {
        $this->loginAsSuperAdmin();

        $auth = $this->sharedAuth('/__page_access/inertia');

        $this->assertSame(AdminPage::values(), $auth['permitted_pages']);
        $this->assertTrue($auth['is_super_admin']);
    }

    #[Test]
    public function 共有プロップは未ログインなら空とfalse(): void
    {
        $auth = $this->sharedAuth('/login');

        $this->assertNull($auth['user']);
        $this->assertSame([], $auth['permitted_pages']);
        $this->assertFalse($auth['is_super_admin']);
    }

    // ---- 優先順位 ----

    #[Test]
    public function 存在しない_i_dのルートモデルバインディングより前に403(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::Dashboard]));

        $this->get('/__page_access/accounts/99999')->assertForbidden();
        $this->get('/__page_access/super/99999')->assertForbidden();
    }

    #[Test]
    public function 許可があれば存在しない_i_dは404(): void
    {
        $this->actingAs($this->operatorWith([AdminPage::MasterBuild]));

        $this->get('/__page_access/accounts/99999')->assertNotFound();
    }

    #[Test]
    public function 優先順位の登録を2回呼んでも_2つとも_substitute_bindingsより前に並ぶ(): void
    {
        $priority = app(Kernel::class)->getMiddlewarePriority();
        $bindings = array_search(SubstituteBindings::class, $priority, true);

        $this->assertIsInt($bindings);
        $this->assertLessThan($bindings, array_search(EnsureSuperAdmin::class, $priority, true));
        $this->assertLessThan($bindings, array_search(EnsurePageAccess::class, $priority, true));
        $this->assertSame(1, count(array_keys($priority, EnsurePageAccess::class, true)));
        $this->assertSame(1, count(array_keys($priority, EnsureSuperAdmin::class, true)));
    }
}
