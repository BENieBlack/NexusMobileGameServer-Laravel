<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MasterImportController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\PlayerHistoryController;
use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use App\Support\AdminPage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 実ルートへのページ単位の許可（page.access）のテスト（設計 3.3・6.3・6.5・9 節）
 *
 * 担当者（許可あり・許可なし・別の ID だけ）とスーパー管理者の 3 種類で、各ルートの 200／403 を確かめる。
 * 判定（ミドルウェア）だけを見たいので、コントローラは「届いたら 200」の代役に差し替える（マスターの POST を本当に走らせない）。
 * 実コントローラの動きは各機能のテスト（MasterImportHttpTest など）が固定する。
 * 代役コントローラを使うので、コントローラが共有プロップなどを壊す不具合は拾えない。実コントローラ経由の共有プロップは InertiaSharedPropsTest で固定する。
 */
class RoutePageAccessTest extends TestCase
{
    private const FORBIDDEN_MESSAGE = 'このページを開く権限がありません。';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
    }

    /**
     * ルートが呼ぶコントローラを、どのメソッドでも 'ok' を返す代役に差し替える
     */
    private function stubControllers(): void
    {
        $plain = new class
        {
            public function __call(string $name, array $arguments): mixed
            {
                return response('ok');
            }
        };
        // 共有プロップを見るテスト用に、ダッシュボードの画面だけ Inertia の応答にする
        $dashboard = new class
        {
            public function __call(string $name, array $arguments): mixed
            {
                return $name === 'index' ? Inertia::render('Dashboard') : response('ok');
            }
        };
        $this->app->bind(DashboardController::class, fn () => $dashboard);
        foreach ([MasterImportController::class, PlayerController::class, PlayerHistoryController::class] as $class) {
            $this->app->bind($class, fn () => $plain);
        }
        $this->withoutVite();
    }

    private function makeAccount(string $name = 'operator', string $email = 'operator@example.com'): AdmAccount
    {
        return AdmAccount::create(['name' => $name, 'email' => $email, 'password' => Hash::make('password')]);
    }

    /**
     * 指定の ID を許可するロールを持つ担当者を作ってログインする
     *
     * @param  list<AdminPage>  $pages
     */
    private function loginAsOperatorWith(array $pages): AdmAccount
    {
        // 同じテストの中で許可を差し替えて呼び直せる（アカウント・ロールは 1 つを使い回し、許可だけ入れ替える）
        $account = AdmAccount::firstOrCreate(['email' => 'operator@example.com'], ['name' => 'operator', 'password' => Hash::make('password')]);
        $role = AdmRole::firstOrCreate(['id' => 'role-a'], ['name' => 'role-a']);
        foreach ($pages as $page) {
            AdmPage::firstOrCreate(['id' => $page->value]);
        }
        $role->permittedPages()->sync(array_map(fn (AdminPage $page): string => $page->value, $pages));
        $account->roles()->syncWithoutDetaching([$role->id]);
        // 判定は許可済み ID をインスタンスに保持するので、毎回取り直したインスタンスでログインする
        $this->switchAccount();
        $this->actingAs($account->fresh());

        return $account;
    }

    /**
     * 同じテストの中で別のアカウントに切り替える前に、前のアカウントのセッションを捨てる
     *
     * 実ルートには AuthenticateSession が付いていて、セッションに残った前のアカウントのパスワードのハッシュが
     * 次のアカウントのものと合わないと、セッションを無効にする（302）。ブラウザを替えるのと同じ扱いにする
     */
    private function switchAccount(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    private function loginAsSuperAdmin(): AdmAccount
    {
        $account = $this->makeAccount('admin', config('auth.super_admin_email'));
        $this->switchAccount();
        $this->actingAs($account);

        return $account;
    }

    /**
     * 3.3 の表。[メソッド, URI, 通すページ ID（いずれか 1 つで通る）]
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function routes(): array
    {
        $import = ['master.import', 'master.switch', 'master.maintenance'];

        return [
            'ダッシュボード' => ['get', '/dashboard', ['dashboard']],
            'ダッシュボードのアクセス数' => ['get', '/dashboard/access-status', ['dashboard']],
            'ダッシュボードの継続率' => ['get', '/dashboard/retention-status', ['dashboard']],
            'プレイヤー一覧' => ['get', '/player/list', ['player.list']],
            'プレイヤー詳細' => ['get', '/player/index', ['player.detail']],
            'プレイヤー履歴' => ['get', '/player/log', ['player.log']],
            'マスター画面' => ['get', '/master-import', ['master.view']],
            'マスター target' => ['get', '/master-import/target', ['master.view']],
            'マスター artifact-list' => ['get', '/master-import/artifact-list', ['master.view']],
            'マスター all-sheets' => ['get', '/master-import/all-sheets', ['master.view']],
            'マスター spreadsheets' => ['get', '/master-import/spreadsheets', ['master.view']],
            'マスター sheets' => ['get', '/master-import/sheets', ['master.view']],
            'マスター preview' => ['get', '/master-import/preview', ['master.view']],
            'マスター build' => ['post', '/master-import/build', ['master.build']],
            'マスター finalize' => ['post', '/master-import/finalize', ['master.build']],
            'マスター import' => ['post', '/master-import/import', ['master.import']],
            'マスター rollback' => ['post', '/master-import/rollback', ['master.switch']],
            'マスター cancel-schedule' => ['post', '/master-import/cancel-schedule', ['master.switch']],
            'マスター deactivate' => ['post', '/master-import/deactivate', ['master.switch']],
            'マスター activate' => ['post', '/master-import/activate', ['master.switch']],
            'マスター cleanup' => ['post', '/master-import/cleanup', ['master.maintenance']],
            'マスター resolve-unknown' => ['post', '/master-import/resolve-unknown', ['master.maintenance']],
            'マスター clear-cache' => ['post', '/master-import/clear-cache', $import],
        ];
    }

    // ---- ルートごとの 200／403 ----

    #[Test]
    #[DataProvider('routes')]
    public function 許可の無い担当者は403(string $method, string $uri, array $allowed): void
    {
        $this->stubControllers();
        $this->loginAsOperatorWith([]);

        $this->{$method}($uri)->assertForbidden();
    }

    #[Test]
    #[DataProvider('routes')]
    public function ロールが無い担当者は403(string $method, string $uri, array $allowed): void
    {
        $this->stubControllers();
        $this->actingAs($this->makeAccount());

        $this->{$method}($uri)->assertForbidden();
    }

    #[Test]
    #[DataProvider('routes')]
    public function 別の_i_dの許可だけでは403で_許可の_i_dごとに通る(string $method, string $uri, array $allowed): void
    {
        $this->stubControllers();

        // 通すページ ID 以外の全 ID を 1 つずつ許可しても 403（書き込みの ID が別の ID を含意しない）
        foreach (AdminPage::cases() as $other) {
            if (in_array($other->value, $allowed, true)) {
                continue;
            }
            $this->loginAsOperatorWith([$other]);
            $this->{$method}($uri)->assertForbidden("{$other->value} だけでは {$uri} が 403 になる");
        }

        // 通すページ ID のどれか 1 つだけで通る
        foreach ($allowed as $id) {
            $this->loginAsOperatorWith([AdminPage::from($id)]);
            $this->{$method}($uri)->assertOk("{$id} だけで {$uri} が通る");
        }
    }

    #[Test]
    #[DataProvider('routes')]
    public function スーパー管理者は許可が無くても全ルートに入れる(string $method, string $uri, array $allowed): void
    {
        $this->stubControllers();
        $this->loginAsSuperAdmin();

        $this->{$method}($uri)->assertOk();
    }

    #[Test]
    #[DataProvider('routes')]
    public function 名前がadminでもメールアドレスが違えば許可リストで判定される(string $method, string $uri, array $allowed): void
    {
        $this->stubControllers();
        $this->actingAs($this->makeAccount('admin', 'someone-else@example.com'));

        $this->{$method}($uri)->assertForbidden();
    }

    #[Test]
    public function clear_cacheはimport_switch_maintenanceのいずれかで通り_buildだけ_viewだけでは403(): void
    {
        $this->stubControllers();

        $this->loginAsOperatorWith([AdminPage::MasterView, AdminPage::MasterBuild]);
        $this->post('/master-import/clear-cache')->assertForbidden();

        $this->loginAsOperatorWith([AdminPage::MasterView]);
        $this->post('/master-import/clear-cache')->assertForbidden();

        $this->loginAsOperatorWith([AdminPage::MasterView, AdminPage::MasterSwitch]);
        $this->post('/master-import/clear-cache')->assertOk();
    }

    #[Test]
    public function cleanupとresolve_unknownはmaintenanceだけで通り_importだけでは403(): void
    {
        $this->stubControllers();
        $this->loginAsOperatorWith([AdminPage::MasterView, AdminPage::MasterImport]);

        $this->post('/master-import/cleanup')->assertForbidden();
        $this->post('/master-import/resolve-unknown')->assertForbidden();
    }

    // ---- 403 の応答（XHR・画面） ----

    #[Test]
    public function xh_rの403は文言つきの_jso_nで返る(): void
    {
        // MasterImport/Index.vue は axios（Accept: application/json, text/plain, */*）で POST する。
        // 403 の本文が JSON の {message} なら、画面の call() の catch が結果パネルに message を出す
        $this->stubControllers();
        $this->loginAsOperatorWith([AdminPage::MasterView]);

        $this->post('/master-import/build', [], [
            'Accept' => 'application/json, text/plain, */*',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertForbidden()->assertJson(['message' => self::FORBIDDEN_MESSAGE]);
    }

    #[Test]
    public function 画面の403は権限なしの文言とログアウトのフォームを出す(): void
    {
        $this->stubControllers();
        $this->loginAsOperatorWith([]);

        $this->get('/master-import')
            ->assertForbidden()
            ->assertSee('権限がありません。管理者に連絡してください。')
            ->assertSee('action="'.route('logout').'"', false)
            ->assertSee('name="_token"', false);
    }

    // ---- / の行き先 ----

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function landings(): array
    {
        return [
            'dashboard だけ' => [['dashboard'], '/dashboard'],
            'master.view だけ' => [['master.view'], '/master-import'],
            'player.list だけ' => [['player.list'], '/player/list'],
            'master.view と player.list は menuOrder の小さい player.list' => [['master.view', 'player.list'], '/player/list'],
            'dashboard と master.view は dashboard' => [['dashboard', 'master.view'], '/dashboard'],
            '全部は dashboard' => [AdminPage::values(), '/dashboard'],
        ];
    }

    /**
     * @param  list<string>  $ids
     */
    #[Test]
    #[DataProvider('landings')]
    public function 入口の行き先は許可された最初のページ(array $ids, string $expected): void
    {
        $this->loginAsOperatorWith(array_map(fn (string $id): AdminPage => AdminPage::from($id), $ids));

        $this->get('/')->assertRedirect($expected);
    }

    #[Test]
    public function スーパー管理者の入口の行き先はダッシュボード(): void
    {
        $this->loginAsSuperAdmin();

        $this->get('/')->assertRedirect('/dashboard');
    }

    #[Test]
    public function 画面にならない許可だけでは入口は403で_ログアウトのフォームがある(): void
    {
        // master.build・player.detail などは画面の入口にならない（ロールの保存では master.view などが必須だが、DB を直接編集された場合の保険）
        $this->loginAsOperatorWith([AdminPage::MasterBuild, AdminPage::PlayerLog]);

        $this->get('/')
            ->assertForbidden()
            ->assertSee('権限がありません。管理者に連絡してください。')
            ->assertSee('action="'.route('logout').'"', false);
    }

    #[Test]
    public function 許可が1つも無い担当者の入口は403で_ログアウトのフォームがある(): void
    {
        $this->actingAs($this->makeAccount());

        $this->get('/')
            ->assertForbidden()
            ->assertSee('権限がありません。管理者に連絡してください。')
            ->assertSee('action="'.route('logout').'"', false);
    }

    #[Test]
    public function 許可が無い担当者でもログアウトできる(): void
    {
        $this->actingAs($this->makeAccount());

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    #[Test]
    public function 未ログインの入口はログイン画面へ送られる(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    // ---- ログイン後の行き先 ----

    #[Test]
    public function ログイン後の行き先は入口(): void
    {
        $this->makeAccount();

        $this->post('/login', ['email' => 'operator@example.com', 'password' => 'password'])->assertRedirect('/');
    }

    #[Test]
    public function ログイン前に開こうとしたページがあれば_そこへ戻る(): void
    {
        $this->makeAccount();

        $this->withSession(['url.intended' => 'http://localhost/master-import'])
            ->post('/login', ['email' => 'operator@example.com', 'password' => 'password'])
            ->assertRedirect('http://localhost/master-import');
    }

    // ---- 共有プロップ（実ルート経由） ----

    #[Test]
    public function 共有プロップは実ルートの応答で担当者とスーパー管理者の値になる(): void
    {
        $this->stubControllers();
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];

        $this->loginAsOperatorWith([AdminPage::Dashboard, AdminPage::MasterView]);
        $auth = $this->withHeaders($headers)->get('/dashboard')->assertOk()->json('props.auth');
        $this->assertSame(['dashboard', 'master.view'], $auth['permitted_pages']);
        $this->assertFalse($auth['is_super_admin']);

        $this->loginAsSuperAdmin();
        $auth = $this->withHeaders($headers)->get('/dashboard')->assertOk()->json('props.auth');
        $this->assertSame(AdminPage::values(), $auth['permitted_pages']);
        $this->assertTrue($auth['is_super_admin']);
    }

    // ---- Blade のリンクの出し分け ----

    #[Test]
    public function プレイヤー一覧は詳細の許可があるときだけ行にリンクを出す(): void
    {
        $this->ensureSysPlayerTable();
        DB::connection('system')->table('sys_player')->updateOrInsert(
            ['my_id' => 'LINK0001'],
            ['uuid' => 'link-uuid-1', 'name' => 'リンク確認', 'created_at' => now(), 'updated_at' => now()],
        );
        $player = DB::connection('system')->table('sys_player')->where('my_id', 'LINK0001')->first();
        $detailUrl = route('player.index', ['player_id' => $player->id]);

        $this->loginAsOperatorWith([AdminPage::PlayerList]);
        $this->get('/player/list?q=LINK0001')->assertOk()->assertSee('リンク確認')->assertDontSee($detailUrl, false);

        $this->loginAsOperatorWith([AdminPage::PlayerList, AdminPage::PlayerDetail]);
        $this->get('/player/list?q=LINK0001')->assertOk()->assertSee($detailUrl, false);
    }

    #[Test]
    public function プレイヤー詳細は履歴の許可があるときだけ履歴タブを出す(): void
    {
        $this->ensureSysPlayerTable();
        DB::connection('system')->table('sys_player')->updateOrInsert(
            ['my_id' => 'LINK0002'],
            ['uuid' => 'link-uuid-2', 'name' => 'タブ確認', 'created_at' => now(), 'updated_at' => now()],
        );
        $player = DB::connection('system')->table('sys_player')->where('my_id', 'LINK0002')->first();
        $logUrl = route('player.log', ['player_id' => $player->id]);

        $this->loginAsOperatorWith([AdminPage::PlayerList, AdminPage::PlayerDetail]);
        $this->get(route('player.index', ['player_id' => $player->id]))->assertOk()->assertSee('情報')->assertDontSee($logUrl, false);

        $this->loginAsOperatorWith([AdminPage::PlayerList, AdminPage::PlayerDetail, AdminPage::PlayerLog]);
        $this->get(route('player.index', ['player_id' => $player->id]))->assertOk()->assertSee($logUrl, false);
    }
}
