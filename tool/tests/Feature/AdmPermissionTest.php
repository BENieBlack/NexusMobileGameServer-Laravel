<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmPermission;
use App\Models\Admin\AdmRole;
use App\Support\AdminPage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * adm_permission は「ロールに許可するページ」の許可リスト（拒否リストではない）。
 * 既定は閉じる（fail-closed）。設計: docs/design/tool-role-permission/design.md の 4.2・4.3
 */
class AdmPermissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', [
            '--database' => 'admin',
            '--path' => 'database/migrations/admin',
            '--force' => true,
        ]);
    }

    private function makeOperator(): AdmAccount
    {
        return AdmAccount::create([
            'name' => 'operator',
            'email' => 'operator@example.com',
            'password' => 'password',
        ]);
    }

    private function grant(AdmRole $role, AdminPage|string $page): void
    {
        $id = $page instanceof AdminPage ? $page->value : $page;
        AdmPage::firstOrCreate(['id' => $id]);
        $role->permittedPages()->attach($id);
    }

    #[Test]
    public function ロールとページを作成して許可ページを関連付けられる(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $page = AdmPage::create(['id' => 'master.view']);

        $role->permittedPages()->attach($page->id);

        $this->assertTrue($role->permittedPages()->whereKey($page->id)->exists());
        $this->assertTrue($page->permittingRoles()->whereKey($role->id)->exists());
    }

    #[Test]
    public function 同じロールとページの許可設定は重複できない(): void
    {
        $role = AdmRole::create(['id' => 'viewer', 'name' => '閲覧者']);
        $page = AdmPage::create(['id' => 'dashboard']);

        $role->permittedPages()->attach($page->id);

        $this->expectException(UniqueConstraintViolationException::class);
        $role->permittedPages()->attach($page->id);
    }

    #[Test]
    public function 古い名前の拒否の関数は残っていない(): void
    {
        $this->assertFalse(method_exists(AdmRole::class, 'deniedPages'));
        $this->assertFalse(method_exists(AdmPage::class, 'denyingRoles'));
    }

    #[Test]
    public function adminアカウントは許可設定に関係なくアクセスできる(): void
    {
        $admin = AdmAccount::create([
            'name' => 'admin',
            'email' => 'admin@example.com',
            'password' => 'admin',
        ]);
        $role = AdmRole::create(['id' => 'restricted', 'name' => '制限ロール']);
        $admin->roles()->attach($role->id);

        foreach (AdminPage::cases() as $page) {
            $this->assertTrue($admin->canAccessPage($page));
            $this->assertTrue($admin->canAccessPage($page->value));
        }
        $this->assertSame(AdminPage::values(), $admin->permittedPageIds());
    }

    #[Test]
    public function ロールが無ければ全ページ不可(): void
    {
        $account = $this->makeOperator();

        foreach (AdminPage::cases() as $page) {
            $this->assertFalse($account->canAccessPage($page));
        }
        $this->assertSame([], $account->permittedPageIds());
    }

    #[Test]
    public function ロールに許可が無ければ全ページ不可(): void
    {
        $account = $this->makeOperator();
        $role = AdmRole::create(['id' => 'empty', 'name' => '許可なし']);
        $account->roles()->attach($role->id);

        foreach (AdminPage::cases() as $page) {
            $this->assertFalse($account->canAccessPage($page));
        }
    }

    #[Test]
    public function 許可したページだけ可になり_他は不可(): void
    {
        $account = $this->makeOperator();
        $role = AdmRole::create(['id' => 'viewer', 'name' => '閲覧者']);
        $account->roles()->attach($role->id);
        $this->grant($role, AdminPage::Dashboard);

        $this->assertTrue($account->canAccessPage(AdminPage::Dashboard));
        $this->assertTrue($account->canAccessPage('dashboard'));
        $this->assertFalse($account->canAccessPage(AdminPage::MasterView));
        $this->assertFalse($account->canAccessPage('master.view'));
    }

    #[Test]
    public function 複数ロールの許可は和集合になる(): void
    {
        $account = $this->makeOperator();
        $roleA = AdmRole::create(['id' => 'a', 'name' => 'A']);
        $roleB = AdmRole::create(['id' => 'b', 'name' => 'B']);
        $account->roles()->attach([$roleA->id, $roleB->id]);
        $this->grant($roleA, AdminPage::Dashboard);
        $this->grant($roleB, AdminPage::MasterView);
        $this->grant($roleB, AdminPage::Dashboard);

        $this->assertTrue($account->canAccessPage(AdminPage::Dashboard));
        $this->assertTrue($account->canAccessPage(AdminPage::MasterView));
        $this->assertFalse($account->canAccessPage(AdminPage::PlayerList));
        $this->assertSame(['dashboard', 'master.view'], $account->permittedPageIds());
    }

    #[Test]
    public function 他のアカウントのロールの許可は効かない(): void
    {
        $account = $this->makeOperator();
        $other = AdmAccount::create(['name' => 'other', 'email' => 'other@example.com', 'password' => 'password']);
        $role = AdmRole::create(['id' => 'a', 'name' => 'A']);
        $other->roles()->attach($role->id);
        $this->grant($role, AdminPage::Dashboard);

        $this->assertFalse($account->canAccessPage(AdminPage::Dashboard));
    }

    #[Test]
    public function enumに無い値は不可で_enumに無いadm_permissionの行は無視する(): void
    {
        $account = $this->makeOperator();
        $role = AdmRole::create(['id' => 'a', 'name' => 'A']);
        $account->roles()->attach($role->id);
        $this->grant($role, 'legacy.page');
        $this->grant($role, AdminPage::Dashboard);

        $this->assertTrue(AdmPermission::query()->where('adm_page_id', 'legacy.page')->exists());
        $this->assertFalse($account->canAccessPage('legacy.page'));
        $this->assertFalse($account->canAccessPage(''));
        $this->assertSame(['dashboard'], $account->permittedPageIds());
    }

    #[Test]
    public function 許可を変えた後は_refreshか_forgetで新しい値になる(): void
    {
        $account = $this->makeOperator();
        $role = AdmRole::create(['id' => 'a', 'name' => 'A']);
        $account->roles()->attach($role->id);
        $this->assertFalse($account->canAccessPage(AdminPage::Dashboard));

        $this->grant($role, AdminPage::Dashboard);

        // 同じインスタンス内では、保持した値を返す（1 リクエスト内で何度も聞かれるため）
        $this->assertFalse($account->canAccessPage(AdminPage::Dashboard));
        $account->refresh();
        $this->assertTrue($account->canAccessPage(AdminPage::Dashboard));

        $role->permittedPages()->detach('dashboard');
        $account->forgetPermittedPages();
        $this->assertFalse($account->canAccessPage(AdminPage::Dashboard));
        // 新しいインスタンス（次のリクエスト）には持ち越さない
        $this->grant($role, AdminPage::MasterView);
        $this->assertTrue(AdmAccount::findOrFail($account->id)->canAccessPage(AdminPage::MasterView));
    }

    #[Test]
    public function アカウントとロールを多対多で関連付けられる(): void
    {
        $account = $this->makeOperator();
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);

        $account->roles()->attach($role->id);

        $this->assertTrue($account->roles()->whereKey($role->id)->exists());
        $this->assertTrue($role->accounts()->whereKey($account->id)->exists());
    }
}
