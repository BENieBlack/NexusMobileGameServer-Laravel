<?php

namespace App\Http\Controllers;

use App\Models\Admin\AdmAccount;
use App\Models\Admin\AdmPage;
use App\Models\Admin\AdmRole;
use App\Support\AdminPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdmManagementController extends Controller
{
    public function accounts(): View
    {
        return view('adm.accounts.index', ['accounts' => AdmAccount::query()->orderBy('id')->get()]);
    }

    public function createAccount(): View
    {
        return view('adm.accounts.create', ['roles' => AdmRole::query()->orderBy('id')->get()]);
    }

    public function editAccount(AdmAccount $account): View
    {
        return view('adm.accounts.edit', [
            'account' => $account,
            'roles' => AdmRole::query()->orderBy('id')->get(),
            'assignedRoleIds' => $account->roles()->pluck('adm_role.id')->all(),
        ]);
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:admin.adm_account,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'roles' => ['nullable', 'array', 'max:100'],
            'roles.*' => ['string', Rule::exists('admin.adm_role', 'id')],
        ]);

        $actorId = $this->actorId($request);

        $roleChanges = null;
        $account = DB::connection('admin')->transaction(function () use ($data, &$roleChanges): AdmAccount {
            $account = AdmAccount::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
            ]);

            // スーパー管理者の名前・メールアドレスで作られた場合も、ロールは付けない（判定に使わないため）
            if (! $account->isSuperAdmin()) {
                $roleChanges = $account->roles()->sync($data['roles'] ?? []);
            }

            return $account;
        });

        // ログはコミット後に出す（ロールバックされた変更を残さない）
        if ($roleChanges !== null) {
            $this->logRoleAssignment($actorId, $account, $roleChanges);
        }

        // パスワードの値・ハッシュは残さない
        Log::info('アカウントのパスワードを設定しました', [
            'actor_account_id' => $actorId,
            'target_account_id' => $account->id,
        ]);

        return redirect()->route('adm.accounts.index')->with('status', 'アカウントを作成しました。');
    }

    public function updateAccount(Request $request, AdmAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:admin.adm_account,email,'.$account->id],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'roles' => ['nullable', 'array', 'max:100'],
            'roles.*' => ['string', Rule::exists('admin.adm_role', 'id')],
        ]);

        $actorId = $this->actorId($request);
        $passwordChanged = (bool) ($data['password'] ?? null);

        $roleChanges = null;
        DB::connection('admin')->transaction(function () use ($data, $account, $passwordChanged, &$roleChanges): void {
            // スーパー管理者の名前・メールアドレスは変えない（スーパー管理者の判定に使うため。変えると、誰もスーパー管理者でなくなる）
            if (! $account->isSuperAdmin()) {
                $account->fill(['name' => $data['name'], 'email' => $data['email']]);
            }
            if ($passwordChanged) {
                $account->password = Hash::make($data['password']);
                // remember cookie を無効にする（古い remember_token では再ログインできなくなる）
                $account->remember_token = Str::random(60);
            }
            $account->save();

            // スーパー管理者にはロールを付与しない（送られても無視する。判定に使わないため）
            if (! $account->isSuperAdmin()) {
                $roleChanges = $account->roles()->sync($data['roles'] ?? []);
                $account->forgetPermittedPages();
            }

            if ($passwordChanged && config('session.driver') === 'database') {
                // そのアカウントの既存のセッションを失効させる。
                // sessions は SESSION_DRIVER=database のときだけ消す（防御の二重化。file・redis などのドライバでは効かない。そちらは AuthenticateSession（routes/web.php）が無効にする。テーブルが無くても例外にしない。remember_token の作り直しは効く）。
                // SESSION_CONNECTION が admin 以外のときは、この削除はトランザクションの外で走る（コミット失敗でセッションだけ消えうる。安全側）。
                // 接続は SESSION_CONNECTION（未指定なら既定の接続）、テーブルは session.table。
                DB::connection(config('session.connection'))
                    ->table((string) config('session.table', 'sessions'))
                    ->where('user_id', $account->id)
                    ->delete();
            }
        });

        // ログはコミット後に出す
        if ($roleChanges !== null) {
            $this->logRoleAssignment($actorId, $account, $roleChanges);
        }

        if ($passwordChanged) {
            // パスワードの値・ハッシュは残さない
            Log::info('アカウントのパスワードを変更しました', [
                'actor_account_id' => $actorId,
                'target_account_id' => $account->id,
            ]);

            // 自分自身のパスワードを変えたときは、現在のセッションも失効させる（再ログインが要る）
            if ($actorId === $account->id) {
                Auth::guard()->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with('status', 'パスワードを変更しました。再度ログインしてください。');
            }
        }

        return redirect()->route('adm.accounts.index')->with('status', 'アカウントを更新しました。');
    }

    public function roles(): View
    {
        return view('adm.roles.index', ['roles' => AdmRole::query()->orderBy('id')->get()]);
    }

    public function createRole(): View
    {
        return view('adm.roles.create', ['pageGroups' => $this->pageGroups()]);
    }

    public function editRole(AdmRole $role): View
    {
        return view('adm.roles.edit', [
            'role' => $role,
            'pageGroups' => $this->pageGroups(),
            'permittedPageIds' => $role->permittedPages()->pluck('adm_page.id')->all(),
        ]);
    }

    public function storeRole(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_.-]+$/', 'unique:admin.adm_role,id'],
            'name' => ['required', 'string', 'max:255', 'unique:admin.adm_role,name'],
            'pages' => ['nullable', 'array', 'max:'.count(AdminPage::cases())],
            'pages.*' => ['string', Rule::in(AdminPage::values())],
        ]);
        $pages = $this->validatedPages($data['pages'] ?? []);
        $actorId = $this->actorId($request);

        $role = new AdmRole;
        $changes = DB::connection('admin')->transaction(function () use ($data, $pages, &$role): array {
            $role = AdmRole::create(['id' => $data['id'], 'name' => $data['name']]);

            return $this->syncPages($role, $pages);
        });
        $this->logPermissionChange($actorId, $role, $changes);

        return redirect()->route('adm.roles.index')->with('status', 'ロールを作成しました。');
    }

    public function updateRole(Request $request, AdmRole $role): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:admin.adm_role,name,'.$role->id.',id'],
            'pages' => ['nullable', 'array', 'max:'.count(AdminPage::cases())],
            'pages.*' => ['string', Rule::in(AdminPage::values())],
        ]);
        $pages = $this->validatedPages($data['pages'] ?? []);
        $actorId = $this->actorId($request);

        $changes = DB::connection('admin')->transaction(function () use ($role, $data, $pages): array {
            $role->update(['name' => $data['name']]);

            return $this->syncPages($role, $pages);
        });
        $this->logPermissionChange($actorId, $role, $changes);

        return redirect()->route('adm.roles.index')->with('status', 'ロールを更新しました。');
    }

    /**
     * enum と adm_page の行の突き合わせを出す読み取りの画面
     */
    public function pages(): View
    {
        $rows = AdmPage::query()->orderBy('id')->pluck('id')->all();

        $known = array_map(fn (AdminPage $page): array => [
            'id' => $page->value,
            'label' => $page->label(),
            'exists' => in_array($page->value, $rows, true),
        ], AdminPage::cases());

        $stale = array_values(array_filter($rows, fn (string $id): bool => AdminPage::tryFrom($id) === null));

        return view('adm.pages.index', ['known' => $known, 'stale' => $stale]);
    }

    public function createPage(): View
    {
        return view('adm.pages.create');
    }

    public function editPage(AdmPage $page): View
    {
        return view('adm.pages.edit', compact('page'));
    }

    public function storePage(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:255', Rule::in(AdminPage::values()), 'unique:admin.adm_page,id'],
        ]);

        AdmPage::create($data);

        return redirect()->route('adm.pages.index')->with('status', 'ページを作成しました。');
    }

    public function updatePage(Request $request, AdmPage $page): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:255', Rule::in(AdminPage::values()), 'unique:admin.adm_page,id,'.$page->id.',id'],
        ]);

        if ($data['id'] !== $page->id) {
            $page->id = $data['id'];
            $page->save();
        }

        return redirect()->route('adm.pages.index')->with('status', 'ページを更新しました。');
    }

    private function actorId(Request $request): int|string|null
    {
        return $request->user()?->getAuthIdentifier();
    }

    /**
     * ロール編集画面のチェックボックス（見出しごと）
     *
     * @return array<string, list<AdminPage>>
     */
    private function pageGroups(): array
    {
        $groups = [];
        $cases = AdminPage::cases();
        usort($cases, fn (AdminPage $a, AdminPage $b): int => $a->menuOrder() <=> $b->menuOrder());
        foreach ($cases as $page) {
            $groups[$page->group()][] = $page;
        }

        return $groups;
    }

    /**
     * 選ばれたページが、同じロールの中で依存（AdminPage::requires()）を満たしているか確かめる。自動では足さない
     *
     * @param  array<int, string>  $pages
     * @return list<string>
     */
    private function validatedPages(array $pages): array
    {
        $pages = array_values(array_unique($pages));
        $messages = [];
        foreach ($pages as $id) {
            $page = AdminPage::from($id);
            foreach ($page->requires() as $required) {
                if (! in_array($required, $pages, true)) {
                    $messages[] = "{$id} を許可するには {$required} も要ります。";
                }
            }
        }
        if ($messages !== []) {
            throw ValidationException::withMessages(['pages' => $messages]);
        }

        return $pages;
    }

    /**
     * 許可するページを保存する。呼び出し側のトランザクション（admin 接続）の中で呼ぶ。
     * adm_permission は adm_page への外部キーなので、先に行を作る（設計 3.2 の案 D）。
     * enum に無い古い許可の行は、選ばれていないので sync で消える。
     *
     * @param  list<string>  $pages
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    private function syncPages(AdmRole $role, array $pages): array
    {
        foreach ($pages as $id) {
            AdmPage::firstOrCreate(['id' => $id]);
        }

        return $role->permittedPages()->sync($pages);
    }

    /**
     * ロールの許可の変更のログ。トランザクションのコミット後に呼ぶ
     *
     * @param  array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}  $changes
     */
    private function logPermissionChange(int|string|null $actorId, AdmRole $role, array $changes): void
    {
        if ($changes['attached'] === [] && $changes['detached'] === []) {
            return;
        }

        Log::info('ロールの許可するページを変更しました', [
            'actor_account_id' => $actorId,
            'role_id' => $role->id,
            'added_page_ids' => array_values($changes['attached']),
            'removed_page_ids' => array_values($changes['detached']),
        ]);
    }

    /**
     * @param  array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}  $changes
     */
    private function logRoleAssignment(int|string|null $actorId, AdmAccount $account, array $changes): void
    {
        if ($changes['attached'] === [] && $changes['detached'] === []) {
            return;
        }

        Log::info('アカウントのロールを変更しました', [
            'actor_account_id' => $actorId,
            'target_account_id' => $account->id,
            'added_role_ids' => array_map('strval', array_values($changes['attached'])),
            'removed_role_ids' => array_map('strval', array_values($changes['detached'])),
        ]);
    }
}
