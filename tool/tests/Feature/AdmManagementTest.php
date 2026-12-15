<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdmManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        $this->actingAs(AdmAccount::create([
            // アカウント・ロール・ページの管理はスーパー管理者だけ（routes/web.php の super.admin）
            'name' => 'admin',
            'email' => config('auth.super_admin_email'),
            'password' => Hash::make('password'),
        ]));
    }

    #[Test]
    public function アカウント作成画面から登録できる(): void
    {
        $this->post(route('adm.accounts.store'), [
            'name' => 'admin2',
            'email' => 'admin2@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHas('status');

        $this->assertDatabaseHas('adm_account', ['email' => 'admin2@example.com'], 'admin');
    }

    #[Test]
    public function ロールとページを作成できる(): void
    {
        $this->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者'])->assertSessionHas('status');
        $this->post(route('adm.pages.store'), ['id' => 'master.view'])->assertSessionHas('status');

        $this->assertDatabaseHas('adm_role', ['id' => 'operator'], 'admin');
        $this->assertDatabaseHas('adm_page', ['id' => 'master.view'], 'admin');
    }

    #[Test]
    public function 一覧画面に作成ボタンと編集リンクがある(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        AdmPage::create(['id' => 'master.view']);

        $this->get(route('adm.accounts.index'))->assertOk()->assertSee('作成');
        $this->get(route('adm.roles.index'))->assertOk()->assertSee(route('adm.roles.edit', 'operator'));
        $this->get(route('adm.pages.index'))->assertOk()->assertSee('master.view')->assertDontSee(route('adm.pages.edit', 'master.view'));
    }

    #[Test]
    public function 一覧から編集内容を更新できる(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $page = AdmPage::create(['id' => 'master.view']);

        $this->put(route('adm.roles.update', $role), ['name' => '管理者'])->assertRedirect(route('adm.roles.index'));
        $this->put(route('adm.pages.update', $page), ['id' => 'master.build'])->assertRedirect(route('adm.pages.index'));

        $this->assertDatabaseHas('adm_role', ['id' => 'operator', 'name' => '管理者'], 'admin');
        $this->assertDatabaseHas('adm_page', ['id' => 'master.build'], 'admin');
    }

    private function operator(string $email = 'operator@example.com'): AdmAccount
    {
        return AdmAccount::create(['name' => 'operator', 'email' => $email, 'password' => Hash::make('password')]);
    }

    /**
     * @return list<string>
     */
    private function permissionsOf(string $roleId): array
    {
        return DB::connection('admin')->table('adm_permission')->where('adm_role_id', $roleId)->orderBy('adm_page_id')->pluck('adm_page_id')->all();
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::connection('admin')->table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'payload' => 'x', 'last_activity' => time(),
        ]);
    }

    #[Test]
    public function ロール作成画面にページのチェックボックスが見出しごとに出る(): void
    {
        $this->get(route('adm.roles.create'))->assertOk()
            ->assertSeeInOrder(['ダッシュボード', 'value="dashboard"', 'プレイヤー', 'value="player.list"', 'value="player.detail"', 'value="player.log"', 'マスターデータ', 'value="master.view"', 'value="master.maintenance"'], false)
            ->assertSee('name="pages[]"', false);
    }

    #[Test]
    public function ロール編集画面で現在の許可が選ばれた状態で出る(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        AdmPage::create(['id' => 'master.view']);
        $role->permittedPages()->sync(['master.view']);

        $html = $this->get(route('adm.roles.edit', $role))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/value="master\.view"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="dashboard"\s+checked/', $html);
    }

    #[Test]
    public function ロール保存で選んだページが入りadm_pageの行が無ければ作られる(): void
    {
        $this->assertDatabaseMissing('adm_page', ['id' => 'player.list'], 'admin');

        $this->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => ['player.list', 'player.log']])
            ->assertRedirect(route('adm.roles.index'));

        $this->assertSame(['player.list', 'player.log'], $this->permissionsOf('operator'));
        $this->assertDatabaseHas('adm_page', ['id' => 'player.list'], 'admin');
        $this->assertDatabaseHas('adm_page', ['id' => 'player.log'], 'admin');
    }

    #[Test]
    public function ロール保存でenum外のページは422になり何も保存されない(): void
    {
        $this->postJson(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => ['dashboard', 'master.items']])
            ->assertStatus(422)->assertJsonValidationErrors(['pages.1']);

        $this->assertDatabaseMissing('adm_role', ['id' => 'operator'], 'admin');
        $this->assertDatabaseMissing('adm_page', ['id' => 'dashboard'], 'admin');
    }

    #[Test]
    public function ロール更新で外したページは消え追加したページが入る(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['dashboard', 'master.view']])->assertRedirect();
        $this->assertSame(['dashboard', 'master.view'], $this->permissionsOf('operator'));

        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['master.view', 'master.build']])->assertRedirect();
        $this->assertSame(['master.build', 'master.view'], $this->permissionsOf('operator'));

        // 何も選ばなければ全部外れる
        $this->put(route('adm.roles.update', $role), ['name' => '運用者'])->assertRedirect();
        $this->assertSame([], $this->permissionsOf('operator'));
    }

    #[Test]
    public function enumに無い古い許可の行は保存のsyncで消える(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        AdmPage::create(['id' => 'master.items']);
        $role->permittedPages()->sync(['master.items']);

        $this->get(route('adm.roles.edit', $role))->assertOk()->assertDontSee('master.items');
        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['dashboard']])->assertRedirect();

        $this->assertSame(['dashboard'], $this->permissionsOf('operator'));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function 依存を満たさない組み合わせ(): array
    {
        return [
            'master.build だけ' => [['master.build'], 'master.view'],
            'master.import だけ' => [['master.import'], 'master.view'],
            'master.switch だけ' => [['master.switch'], 'master.view'],
            'master.maintenance だけ' => [['master.maintenance'], 'master.view'],
            'player.detail だけ' => [['player.detail'], 'player.list'],
            'player.log だけ' => [['player.log'], 'player.list'],
        ];
    }

    /**
     * @param  list<string>  $pages
     */
    #[Test]
    #[DataProvider('依存を満たさない組み合わせ')]
    public function 依存を満たさないロールは検証エラーで保存されない(array $pages, string $required): void
    {
        $this->from(route('adm.roles.create'))
            ->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => array_merge(['dashboard'], $pages)])
            ->assertRedirect(route('adm.roles.create'))
            ->assertSessionHasErrors('pages');

        $this->assertStringContainsString("{$pages[0]} を許可するには {$required} も要ります。", session('errors')->first('pages'));
        $this->assertDatabaseMissing('adm_role', ['id' => 'operator'], 'admin');
        $this->assertSame(0, DB::connection('admin')->table('adm_page')->count());
        $this->assertSame(0, DB::connection('admin')->table('adm_permission')->count());
    }

    #[Test]
    public function 依存の理由が画面に出る(): void
    {
        $this->followingRedirects()->from(route('adm.roles.create'))
            ->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => ['master.build']])
            ->assertSee('master.build を許可するには master.view も要ります。');
    }

    #[Test]
    public function 更新で依存を満たさないと既存の許可も変わらない(): void
    {
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['master.view']])->assertRedirect();

        $this->put(route('adm.roles.update', $role), ['name' => '改名', 'pages' => ['player.log']])->assertSessionHasErrors('pages');

        $this->assertSame(['master.view'], $this->permissionsOf('operator'));
        $this->assertDatabaseHas('adm_role', ['id' => 'operator', 'name' => '運用者'], 'admin');
        $this->assertDatabaseMissing('adm_page', ['id' => 'player.log'], 'admin');
    }

    #[Test]
    public function 依存を満たせば保存できる(): void
    {
        $this->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => [
            'master.view', 'master.build', 'master.import', 'master.switch', 'master.maintenance', 'player.list', 'player.detail', 'player.log',
        ]])->assertSessionHasNoErrors();

        $this->assertCount(8, $this->permissionsOf('operator'));
    }

    #[Test]
    public function ロールの保存中に失敗するとadm_pageの行もロールも残らない(): void
    {
        // トランザクションの確認: 保存の途中（permittedPages の sync）で例外にして、先に作った行が巻き戻ることを見る
        DB::connection('admin')->listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into `adm_permission`') || str_starts_with($query->sql, 'insert into "adm_permission"')) {
                throw new \RuntimeException('forced');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->post(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => ['dashboard']]);
            $this->fail('例外になるはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('forced', $e->getMessage());
        }

        $this->assertDatabaseMissing('adm_role', ['id' => 'operator'], 'admin');
        $this->assertDatabaseMissing('adm_page', ['id' => 'dashboard'], 'admin');
    }

    #[Test]
    public function アカウント作成でロールを付与できる(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);

        $this->post(route('adm.accounts.store'), [
            'name' => 'op', 'email' => 'op@example.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => ['operator'],
        ])->assertSessionHasNoErrors();

        $account = AdmAccount::query()->where('email', 'op@example.com')->firstOrFail();
        $this->assertSame(['operator'], $account->roles()->pluck('adm_role.id')->all());
    }

    #[Test]
    public function アカウントの編集でロールを付け外しでき存在しないロールは422(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        AdmRole::create(['id' => 'viewer', 'name' => '閲覧者']);
        $account = $this->operator();
        $payload = ['name' => 'operator', 'email' => 'operator@example.com'];

        $this->put(route('adm.accounts.update', $account), $payload + ['roles' => ['operator', 'viewer']])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['operator', 'viewer'], $account->roles()->pluck('adm_role.id')->all());

        $this->put(route('adm.accounts.update', $account), $payload + ['roles' => ['viewer']]);
        $this->assertSame(['viewer'], $account->roles()->pluck('adm_role.id')->all());

        $this->putJson(route('adm.accounts.update', $account), $payload + ['roles' => ['nothing']])
            ->assertStatus(422)->assertJsonValidationErrors(['roles.0']);
        $this->assertSame(['viewer'], $account->roles()->pluck('adm_role.id')->all());
    }

    #[Test]
    public function アカウント編集画面にロールのチェックボックスが出て付与済みが選ばれる(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        AdmRole::create(['id' => 'viewer', 'name' => '閲覧者']);
        $account = $this->operator();
        $account->roles()->sync(['viewer']);

        $html = $this->get(route('adm.accounts.edit', $account))->assertOk()
            ->assertSeeInOrder(['name="roles[]"', 'value="operator"', 'value="viewer"'], false)->getContent();

        $this->assertMatchesRegularExpression('/value="viewer"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="operator"\s+checked/', $html);
        $this->get(route('adm.accounts.create'))->assertOk()->assertSee('name="roles[]"', false);
    }

    #[Test]
    public function スーパー管理者の編集画面にロール欄が出ず更新でロールが送られても付与されない(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $super = AdmAccount::query()->where('email', config('auth.super_admin_email'))->firstOrFail();

        $this->get(route('adm.accounts.edit', $super))->assertOk()->assertDontSee('name="roles[]"', false);

        $this->put(route('adm.accounts.update', $super), ['name' => 'admin', 'email' => $super->email, 'roles' => ['operator']])->assertSessionHasNoErrors();
        $this->assertSame([], $super->roles()->pluck('adm_role.id')->all());
    }

    #[Test]
    public function ロールの許可の変更がログに残る(): void
    {
        Log::spy();
        $actor = AdmAccount::query()->firstOrFail();
        $role = AdmRole::create(['id' => 'operator', 'name' => '運用者']);

        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['dashboard', 'master.view']]);
        $this->put(route('adm.roles.update', $role), ['name' => '運用者', 'pages' => ['master.view', 'player.list']]);

        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => ($c['actor_account_id'] ?? null) === $actor->id
            && ($c['role_id'] ?? null) === 'operator'
            && ($c['added_page_ids'] ?? null) === ['player.list']
            && ($c['removed_page_ids'] ?? null) === ['dashboard'])->once();
    }

    #[Test]
    public function アカウントのロールとパスワードの変更がログに残りパスワードの値は出ない(): void
    {
        Log::spy();
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        $actor = AdmAccount::query()->firstOrFail();
        $account = $this->operator();

        $this->put(route('adm.accounts.update', $account), [
            'name' => 'operator', 'email' => 'operator@example.com', 'roles' => ['operator'],
            'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123',
        ]);

        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => ($c['actor_account_id'] ?? null) === $actor->id
            && ($c['target_account_id'] ?? null) === $account->id
            && ($c['added_role_ids'] ?? null) === ['operator']
            && ($c['removed_role_ids'] ?? null) === [])->once();
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => ($c['target_account_id'] ?? null) === $account->id
            && ! isset($c['added_role_ids']))->once();

        $hash = $account->fresh()->password;
        Log::shouldHaveReceived('info')->withArgs(function ($m, $c = []) use ($hash) {
            $dump = $m.json_encode($c);

            return ! str_contains($dump, 'secret-pass-123') && ! str_contains($dump, $hash);
        })->times(2);
    }

    #[Test]
    public function パスワード変更でそのアカウントのsessionsが消えremember_tokenが変わる(): void
    {
        config(['session.driver' => 'database']);
        $target = $this->operator();
        $other = $this->operator('other@example.com');
        $target->forceFill(['remember_token' => 'old-target'])->save();
        $other->forceFill(['remember_token' => 'old-other'])->save();
        $this->insertSession('s-target-1', $target->id);
        $this->insertSession('s-target-2', $target->id);
        $this->insertSession('s-other', $other->id);

        $this->put(route('adm.accounts.update', $target), [
            'name' => 'operator', 'email' => 'operator@example.com', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
        ])->assertRedirect(route('adm.accounts.index'));

        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id], 'admin');
        $this->assertDatabaseHas('sessions', ['id' => 's-other'], 'admin');
        $token = $target->fresh()->remember_token;
        $this->assertNotSame('old-target', $token);
        $this->assertSame(60, strlen($token));
        $this->assertSame('old-other', $other->fresh()->remember_token);
        $this->assertTrue(Hash::check('newpassword1', $target->fresh()->password));
        $this->assertAuthenticated();
    }

    #[Test]
    public function パスワードを変えない更新ではsessionsもremember_tokenも変わらない(): void
    {
        config(['session.driver' => 'database']);
        $target = $this->operator();
        $target->forceFill(['remember_token' => 'old-target'])->save();
        $this->insertSession('s-target', $target->id);

        $this->put(route('adm.accounts.update', $target), ['name' => 'renamed', 'email' => 'operator@example.com', 'password' => ''])
            ->assertRedirect(route('adm.accounts.index'));

        $this->assertDatabaseHas('sessions', ['id' => 's-target'], 'admin');
        $this->assertSame('old-target', $target->fresh()->remember_token);
        $this->assertSame('renamed', $target->fresh()->name);
    }

    #[Test]
    public function 自分のパスワードを変えると現在のセッションが失効しログイン画面へ行く(): void
    {
        config(['session.driver' => 'database']);
        $self = AdmAccount::query()->where('email', config('auth.super_admin_email'))->firstOrFail();
        $self->forceFill(['remember_token' => 'old-self'])->save();
        $this->insertSession('s-self', $self->id);

        $this->put(route('adm.accounts.update', $self), [
            'name' => 'admin', 'email' => $self->email, 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['user_id' => $self->id], 'admin');
        $token = $self->fresh()->remember_token;
        $this->assertNotSame('old-self', $token);
        $this->assertSame(60, strlen($token));
        $this->assertTrue(Hash::check('newpassword1', $self->fresh()->password));
    }

    #[Test]
    public function ページ画面はenumと行の突き合わせを読み取りで出す(): void
    {
        AdmPage::create(['id' => 'dashboard']);
        AdmPage::create(['id' => 'master.items']);

        $this->get(route('adm.pages.index'))->assertOk()
            ->assertSeeInOrder(['dashboard', '行あり', 'player.list', '行が無い（許可が付くと作られる）'])
            ->assertSee('master.items')->assertSee('enum に無い古い行')
            ->assertDontSee(route('adm.pages.create'))
            ->assertDontSee(route('adm.pages.edit', 'dashboard'));
    }

    #[Test]
    public function ページの作成と更新のルートは残りenum外は422(): void
    {
        $this->assertTrue(Route::has('adm.pages.create'));
        $this->assertTrue(Route::has('adm.pages.edit'));
        $this->assertTrue(Route::has('adm.pages.store'));
        $this->assertTrue(Route::has('adm.pages.update'));
        $this->get(route('adm.pages.create'))->assertOk();

        $page = AdmPage::create(['id' => 'dashboard']);
        $this->get(route('adm.pages.edit', $page))->assertOk();

        $this->postJson(route('adm.pages.store'), ['id' => 'master.items'])->assertStatus(422)->assertJsonValidationErrors('id');
        $this->putJson(route('adm.pages.update', $page), ['id' => 'master.items'])->assertStatus(422)->assertJsonValidationErrors('id');
        $this->assertDatabaseHas('adm_page', ['id' => 'dashboard'], 'admin');
    }

    #[Test]
    public function アカウント作成で存在しないロールは検証エラーで保存されない(): void
    {
        $this->postJson(route('adm.accounts.store'), [
            'name' => 'op', 'email' => 'op@example.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => ['nothing'],
        ])->assertStatus(422)->assertJsonValidationErrors(['roles.0']);

        $this->assertDatabaseMissing('adm_account', ['email' => 'op@example.com'], 'admin');
    }

    #[Test]
    public function アカウント作成でスーパー管理者の名前とメールならロールは付かない(): void
    {
        AdmRole::create(['id' => 'operator', 'name' => '運用者']);
        // setUp で作ったスーパー管理者と同じ組は unique で作れないので、一度消してから作る
        AdmAccount::query()->where('email', config('auth.super_admin_email'))->delete();

        $this->post(route('adm.accounts.store'), [
            'name' => 'admin', 'email' => config('auth.super_admin_email'), 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => ['operator'],
        ])->assertSessionHasNoErrors();

        $super = AdmAccount::query()->where('email', config('auth.super_admin_email'))->firstOrFail();
        $this->assertTrue($super->isSuperAdmin());
        $this->assertSame([], $super->roles()->pluck('adm_role.id')->all());
    }

    #[Test]
    public function sessionsのドライバがdatabaseでなくてもパスワード変更は500にならずremember_tokenが変わる(): void
    {
        config(['session.driver' => 'array']);
        DB::connection('admin')->statement('drop table sessions');
        $target = $this->operator();
        $target->forceFill(['remember_token' => 'old-target'])->save();

        $this->put(route('adm.accounts.update', $target), [
            'name' => 'operator', 'email' => 'operator@example.com', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
        ])->assertRedirect(route('adm.accounts.index'));

        $this->assertNotSame('old-target', $target->fresh()->remember_token);
        $this->assertTrue(Hash::check('newpassword1', $target->fresh()->password));
    }

    #[Test]
    public function ページとロールの配列に件数の上限がある(): void
    {
        $this->postJson(route('adm.roles.store'), ['id' => 'operator', 'name' => '運用者', 'pages' => array_fill(0, 10, 'dashboard')])
            ->assertStatus(422)->assertJsonValidationErrors(['pages']);

        $account = $this->operator();
        $this->putJson(route('adm.accounts.update', $account), ['name' => 'operator', 'email' => 'operator@example.com', 'roles' => array_fill(0, 101, 'x')])
            ->assertStatus(422)->assertJsonValidationErrors(['roles']);
    }
}
