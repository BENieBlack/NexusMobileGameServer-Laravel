<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * パスワード変更で、既存のセッションが SESSION_DRIVER に依らず無効になることのテスト
 *
 * AuthenticateSession（routes/web.php の認証済みルート）が、セッションに持たせたパスワードのハッシュと DB を突き合わせる。
 * テストの SESSION_DRIVER は file でも database でもなく array だが、突き合わせはセッションの値で行うので、ドライバに依らない。
 * 設計: docs/design/tool-role-permission/design.md の 8.2
 */
class PasswordChangeSessionInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        // 完全な HTML の画面を描画するので、Vite の manifest が無い環境（CI）でも動くようにする
        $this->withoutVite();
    }

    private function operator(string $email = 'operator@example.com'): AdmAccount
    {
        $account = AdmAccount::create(['name' => 'operator', 'email' => $email, 'password' => Hash::make('password')]);
        $role = AdmRole::firstOrCreate(['id' => 'viewer'], ['name' => 'viewer']);
        AdmPage::firstOrCreate(['id' => 'master.view']);
        $role->permittedPages()->syncWithoutDetaching(['master.view']);
        $account->roles()->syncWithoutDetaching([$role->id]);

        return $account->fresh();
    }

    /**
     * 実際のログイン（POST /login）で、セッションにパスワードのハッシュを持たせた状態を作り、その中身を返す
     *
     * @return array<string, mixed>
     */
    private function loginSessionOf(AdmAccount $account): array
    {
        $this->post('/login', ['email' => $account->email, 'password' => 'password'])->assertRedirect();
        $data = session()->all();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $data;
    }

    /**
     * 保存済みのセッションの中身を持つ、そのアカウントのブラウザとして次のリクエストを送る
     *
     * @param  array<string, mixed>  $sessionData
     */
    private function asBrowser(AdmAccount $account, array $sessionData): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->withSession($sessionData)->actingAs($account->fresh());
    }

    #[Test]
    public function パスワードが変わっていなければ保護されたルートを開ける(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);
        $this->assertArrayHasKey('password_hash_web', $session);

        $this->asBrowser($operator, $session)->get('/master-import')->assertOk();
    }

    #[Test]
    public function パスワードが変わったアカウントの古いセッションはログイン画面へ戻される(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);

        $operator->forceFill(['password' => Hash::make('changed-password-1')])->save();

        $this->asBrowser($operator, $session)->get('/master-import')->assertRedirect(route('login'));
    }

    #[Test]
    public function 変更前のハッシュを持つセッションは無効になり変更後のハッシュなら通る(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);
        $stale = $session['password_hash_web'];
        $operator->forceFill(['password' => Hash::make('changed-password-2')])->save();

        $this->asBrowser($operator, array_merge($session, ['password_hash_web' => $stale]))
            ->get('/master-import')->assertRedirect(route('login'));

        // 変更後のパスワードで入り直したセッションは通る
        $fresh = $operator->fresh();
        $this->post('/login', ['email' => $fresh->email, 'password' => 'changed-password-2'])->assertRedirect();
        $this->get('/master-import')->assertOk();
    }

    #[Test]
    public function xh_rのリクエストでは401になる(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);
        $operator->forceFill(['password' => Hash::make('changed-password-3')])->save();

        $this->asBrowser($operator, $session)->getJson('/master-import/target')->assertUnauthorized();
    }

    #[Test]
    public function スーパー管理者がパスワードを変えると担当者の古いセッションは次のリクエストで弾かれる(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);
        $this->asBrowser($operator, $session)->get('/master-import')->assertOk();

        $super = AdmAccount::create(['name' => 'admin', 'email' => config('auth.super_admin_email'), 'password' => Hash::make('password')]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($super)->put(route('adm.accounts.update', $operator), [
            'name' => 'operator', 'email' => 'operator@example.com', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
            'roles' => ['viewer'],
        ])->assertRedirect(route('adm.accounts.index'));

        $this->asBrowser($operator, $session)->get('/master-import')->assertRedirect(route('login'));
    }

    #[Test]
    public function パスワードを変えない更新では担当者の古いセッションは切れない(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);

        $super = AdmAccount::create(['name' => 'admin', 'email' => config('auth.super_admin_email'), 'password' => Hash::make('password')]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($super)->put(route('adm.accounts.update', $operator), [
            'name' => 'renamed', 'email' => 'renamed@example.com', 'password' => '', 'password_confirmation' => '',
            'roles' => ['viewer'],
        ])->assertRedirect(route('adm.accounts.index'));
        $this->assertSame('renamed', $operator->fresh()->name);

        $this->asBrowser($operator, $session)->get('/master-import')->assertOk();
    }

    #[Test]
    public function パスワードを変えていない別のアカウントのセッションは影響を受けない(): void
    {
        $operator = $this->operator();
        $other = $this->operator('other@example.com');
        $otherSession = $this->loginSessionOf($other);

        $operator->forceFill(['password' => Hash::make('changed-password-4')])->save();

        $this->asBrowser($other, $otherSession)->get('/master-import')->assertOk();
    }

    #[Test]
    public function ログイン画面とログアウトは影響を受けない(): void
    {
        $operator = $this->operator();
        $session = $this->loginSessionOf($operator);

        $this->get('/login')->assertOk();
        $this->asBrowser($operator, $session)->post('/logout')->assertRedirect();
        $this->assertGuest();
    }
}
