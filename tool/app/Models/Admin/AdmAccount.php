<?php

namespace App\Models\Admin;

use App\Support\AdminPage;
use Database\Factories\Admin\AdmAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * 管理アカウントモデル
 *
 * adminデータベースのadm_accountテーブルに対応
 */
class AdmAccount extends Authenticatable
{
    /** @use HasFactory<AdmAccountFactory> */
    use HasFactory;

    use Notifiable;

    /**
     * データベース接続名
     */
    protected $connection = 'admin';

    /**
     * テーブル名
     */
    protected $table = 'adm_account';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->name === 'admin' && $this->email === config('auth.super_admin_email');
    }

    /**
     * 許可されたページ ID を、このインスタンスの間だけ保持する（1 リクエスト内で何度も聞かれるため）。
     * 次のリクエストには持ち越さない（アカウントのインスタンスはリクエストごとに作られる）。
     * 権限を変えた後に古い値を返さないよう、refresh() と forgetPermittedPages() で捨てる。
     *
     * @var list<string>|null
     */
    private ?array $permittedPageIdsCache = null;

    /**
     * このアカウントがページを開いてよいか（許可リスト。fail-closed）
     *
     * - スーパー管理者は常に可
     * - それ以外は、所属ロールのどれか 1 つの adm_permission に行があれば可（和集合）
     * - AdminPage に無い値は不可。ロール無し・許可が空も不可
     */
    public function canAccessPage(AdminPage|string $page): bool
    {
        $page = $page instanceof AdminPage ? $page : AdminPage::tryFrom($page);

        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($page === null) {
            return false;
        }

        return in_array($page->value, $this->permittedPageIds(), true);
    }

    /**
     * 許可されたページ ID（AdminPage の定義順）。スーパー管理者は全 ID。
     * 保持が無ければ 1 回のクエリで引く。AdminPage に無い値の行は無視する。
     *
     * @return list<string>
     */
    public function permittedPageIds(): array
    {
        if ($this->isSuperAdmin()) {
            return AdminPage::values();
        }

        if ($this->permittedPageIdsCache === null) {
            $granted = AdmPermission::query()
                ->join('adm_account_role', 'adm_account_role.adm_role_id', '=', 'adm_permission.adm_role_id')
                ->where('adm_account_role.adm_account_id', $this->getKey())
                ->distinct()
                ->pluck('adm_permission.adm_page_id')
                ->all();

            $this->permittedPageIdsCache = array_values(array_filter(
                AdminPage::values(),
                fn (string $id): bool => in_array($id, $granted, true),
            ));
        }

        return $this->permittedPageIdsCache;
    }

    /**
     * 保持している許可を捨てる（ロール・許可を変えた後に、同じインスタンスで再判定するとき）
     */
    public function forgetPermittedPages(): void
    {
        $this->permittedPageIdsCache = null;
    }

    public function refresh(): static
    {
        $this->forgetPermittedPages();

        return parent::refresh();
    }

    /**
     * @return BelongsToMany<AdmRole, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            AdmRole::class,
            'adm_account_role',
            'adm_account_id',
            'adm_role_id',
        );
    }
}
