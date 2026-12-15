<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use App\Support\AdminPage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * スーパー管理者だけのゲート（super.admin）のテスト
 *
 * 対象: アカウント・ロール・ページの管理（adm.*）。マスターの書き込み系の POST（master-import）は、第 2 段で
 * ページ単位の許可（page.access）に置き換わったので、ここでは「許可の無い担当者は 403」だけを固定する（許可ごとの判定は PageAccessTest）。
 * 守りたいこと: 他のアカウントのパスワードを変えたり、権限を変えたりできるのはスーパー管理者だけ（担当者にどの許可があっても入れない）。
 *
 * 判定は AdmAccount::isSuperAdmin()（名前が admin で、メールアドレスが auth.super_admin_email）。
 */
class SuperAdminGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
    }

    private function loginAs(string $name, string $email): AdmAccount
    {
        $account = AdmAccount::create(['name' => $name, 'email' => $email, 'password' => Hash::make('password')]);
        $this->actingAs($account);

        return $account;
    }

    private function loginAsOperator(): AdmAccount
    {
        return $this->loginAs('operator', 'operator@example.com');
    }

    private function loginAsSuperAdmin(): AdmAccount
    {
        return $this->loginAs('admin', config('auth.super_admin_email'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function adminManagementRoutes(): array
    {
        return [
            'アカウント一覧' => ['get', '/adm/accounts'],
            'アカウント作成画面' => ['get', '/adm/accounts/create'],
            'アカウント登録' => ['post', '/adm/accounts'],
            'アカウント更新' => ['put', '/adm/accounts/1'],
            'アカウント編集画面' => ['get', '/adm/accounts/1/edit'],
            'ロール一覧' => ['get', '/adm/roles'],
            'ロール作成画面' => ['get', '/adm/roles/create'],
            'ロール登録' => ['post', '/adm/roles'],
            'ロール編集画面' => ['get', '/adm/roles/x/edit'],
            'ロール更新' => ['put', '/adm/roles/x'],
            'ページ一覧' => ['get', '/adm/pages'],
            'ページ作成画面' => ['get', '/adm/pages/create'],
            'ページ登録' => ['post', '/adm/pages'],
            'ページ編集画面' => ['get', '/adm/pages/x/edit'],
            'ページ更新' => ['put', '/adm/pages/x'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function masterWriteRoutes(): array
    {
        $names = ['build', 'import', 'finalize', 'rollback', 'cancel-schedule', 'cleanup', 'clear-cache', 'resolve-unknown', 'deactivate', 'activate'];

        return array_combine($names, array_map(fn (string $name) => ['/master-import/'.$name], $names));
    }

    // ---- 担当者（スーパー管理者でない）は 403 ----

    /**
     * 前提: スーパー管理者でないアカウントでログインしている
     * 期待: アカウント・ロール・ページの管理は、読み取りも書き込みも 403（他のアカウントのパスワード変更を防ぐ）
     */
    #[Test]
    #[DataProvider('adminManagementRoutes')]
    public function 担当者はアカウント_ロール_ページの管理に入れない(string $method, string $uri): void
    {
        $this->loginAsOperator();

        $this->{$method}($uri)->assertForbidden();
    }

    /**
     * 前提: スーパー管理者でないアカウントでログインしている
     * 期待: 許可の無い担当者は、マスターの書き込み系の POST が 403。コントローラには届かない（モックを用意せずに 403 になる）
     */
    #[Test]
    #[DataProvider('masterWriteRoutes')]
    public function 担当者はマスターの書き込み系を実行できない(string $uri): void
    {
        $this->loginAsOperator();

        $this->post($uri)->assertForbidden();
    }

    /**
     * 前提: 担当者が、スーパー管理者のパスワードを変えようとする
     * 期待: 403 で、パスワードは変わらない
     */
    #[Test]
    public function 担当者はスーパー管理者のパスワードを変えられない(): void
    {
        $this->loginAsOperator();
        $super = AdmAccount::create(['name' => 'admin', 'email' => config('auth.super_admin_email'), 'password' => Hash::make('original-password')]);

        $this->put(route('adm.accounts.update', $super), [
            'name' => 'admin',
            'email' => config('auth.super_admin_email'),
            'password' => 'taken-over-123',
            'password_confirmation' => 'taken-over-123',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('original-password', $super->fresh()->password));
    }

    /**
     * 前提: 担当者が管理者専用の操作を試みる
     * 期待: 警告ログに、アカウント ID・メソッド・パスが残る（パスワード・本文は残さない）
     */
    #[Test]
    public function 拒否したことを警告ログに残す(): void
    {
        $operator = $this->loginAsOperator();
        Log::spy();

        $this->post('/adm/accounts', ['password' => 'secret-value-123'])->assertForbidden();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($operator) {
            return $context['account_id'] === $operator->id
                && $context['method'] === 'POST'
                && $context['path'] === 'adm/accounts'
                && ! str_contains(json_encode($context), 'secret-value-123');
        })->once();
    }

    // ---- スーパー管理者は通る ----

    /**
     * 前提: スーパー管理者でログインしている
     * 期待: 管理の画面に入れる
     */
    #[Test]
    public function スーパー管理者はアカウント管理に入れる(): void
    {
        $this->loginAsSuperAdmin();

        $this->get('/adm/accounts')->assertOk();
        $this->get('/adm/roles')->assertOk();
        $this->get('/adm/pages')->assertOk();
    }

    /**
     * 前提: 名前は admin だが、メールアドレスが super_admin_email と違う
     * 期待: スーパー管理者として扱わない（名前だけでは通さない）
     */
    #[Test]
    public function 名前がadminでもメールアドレスが違えば通さない(): void
    {
        $this->loginAs('admin', 'someone-else@example.com');

        $this->get('/adm/accounts')->assertForbidden();
    }

    /**
     * 前提: スーパー管理者が、自分の名前・メールアドレスを画面から変えようとする
     * 期待: 名前・メールアドレスは変わらない（変えると、誰もスーパー管理者でなくなるため）。パスワードは変えられる
     */
    #[Test]
    public function スーパー管理者の名前とメールアドレスは画面から変えられない(): void
    {
        $super = $this->loginAsSuperAdmin();

        $this->put(route('adm.accounts.update', $super), [
            'name' => 'renamed',
            'email' => 'renamed@example.com',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHas('status');

        $fresh = $super->fresh();
        $this->assertSame('admin', $fresh->name);
        $this->assertSame(config('auth.super_admin_email'), $fresh->email);
        $this->assertTrue(Hash::check('new-password-123', $fresh->password));
    }

    /**
     * 前提: 別のアカウントを、スーパー管理者の名前・メールアドレス（admin と super_admin_email）に変えようとする
     * 期待: メールアドレスの unique 制約で弾かれ、変わらない（スーパー管理者のなりすましを防ぐ。判定の堅さはこの制約に頼っている）
     */
    #[Test]
    public function 他のアカウントをスーパー管理者と同じメールアドレスにはできない(): void
    {
        $this->loginAsSuperAdmin();
        $other = AdmAccount::create(['name' => 'operator', 'email' => 'operator@example.com', 'password' => Hash::make('password')]);

        $this->put(route('adm.accounts.update', $other), [
            'name' => 'admin',
            'email' => config('auth.super_admin_email'),
        ])->assertSessionHasErrors('email');

        $this->assertSame('operator@example.com', $other->fresh()->email);
        $this->assertFalse($other->fresh()->isSuperAdmin());
    }

    // ---- ゲートの対象外 ----

    /**
     * 前提: master.view だけを許可された担当者でログインしている
     * 期待: マスターの読み取り（GET）は 403 にならない（第 2 段で、全員から許可リストに変わった。許可の無い担当者の 403 は PageAccessTest）
     */
    #[Test]
    public function 許可された担当者は読み取りの画面に入れる(): void
    {
        $operator = $this->loginAsOperator();
        $role = AdmRole::create(['id' => 'viewer', 'name' => 'viewer']);
        AdmPage::create(['id' => AdminPage::MasterView->value]);
        $role->permittedPages()->attach(AdminPage::MasterView->value);
        $operator->roles()->attach($role->id);
        // 画面の描画はフロントエンドのビルド（Vite の manifest）を要るが、見たいのは認可だけ
        $this->withoutVite();

        $this->get('/master-import')->assertOk();
    }

    /**
     * 前提: 担当者に、マスターの 5 つと player・dashboard の許可を全部付けている
     * 期待: それでも adm/* は 403。存在しない ID（/adm/accounts/99999/edit）も 404 でなく 403（判定がモデルバインディングより先）
     */
    #[Test]
    public function 全ページを許可された担当者でも_adm_は403で_存在しないidも404でなく403(): void
    {
        $operator = $this->loginAsOperator();
        $role = AdmRole::create(['id' => 'everything', 'name' => 'everything']);
        foreach (AdminPage::cases() as $page) {
            AdmPage::create(['id' => $page->value]);
            $role->permittedPages()->attach($page->value);
        }
        $operator->roles()->attach($role->id);

        $this->get('/adm/accounts')->assertForbidden();
        $this->get('/adm/accounts/99999/edit')->assertForbidden();
        $this->get('/adm/roles/no-such-role/edit')->assertForbidden();
        $this->put('/adm/accounts/99999')->assertForbidden();
    }

    /**
     * 前提: 未ログイン
     * 期待: ゲートの前の認証（auth）で、ログイン画面へ送られる（403 ではない）
     */
    #[Test]
    public function 未ログインはログイン画面へ送られる(): void
    {
        $this->get('/adm/accounts')->assertRedirect('/login');
        $this->post('/master-import/build')->assertRedirect('/login');
    }
}
