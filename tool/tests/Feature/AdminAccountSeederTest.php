<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use Database\Seeders\AdminAccountSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * 初期の管理者アカウント（AdminAccountSeeder）のテスト
 *
 * ローカル・テストでは admin@example.com / admin を作る（開発の手間を省く）。
 * それ以外の環境では、環境変数で渡した資格情報だけを使い、既知の既定値や弱いパスワードでは何も作らずに失敗する。
 */
class AdminAccountSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        config(['auth.initial_admin.email' => null, 'auth.initial_admin.password' => null]);
    }

    private function seedIn(string $environment): void
    {
        $this->app['env'] = $environment;
        // db:seed 経由だと本番で確認を求められるため、シーダーを直接実行する
        (new AdminAccountSeeder)->run();
    }

    #[Test]
    public function ローカルでは環境変数が無ければ既定の_admin_admin_を作る(): void
    {
        $this->seedIn('local');

        $account = AdmAccount::query()->where('email', 'admin@example.com')->first();
        $this->assertNotNull($account);
        $this->assertTrue(Hash::check('admin', $account->password));
        $this->assertTrue($account->isSuperAdmin());
    }

    #[Test]
    public function 本番では環境変数が無ければ何も作らずに失敗する(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->seedIn('production');
        } finally {
            $this->assertSame(0, AdmAccount::query()->count());
        }
    }

    #[Test]
    #[DataProvider('既知の既定値や弱い資格情報')]
    public function 本番では既知の既定値や弱いパスワードを拒否する(string $email, string $password): void
    {
        config(['auth.initial_admin.email' => $email, 'auth.initial_admin.password' => $password]);

        $this->expectException(RuntimeException::class);

        try {
            $this->seedIn('production');
        } finally {
            $this->assertSame(0, AdmAccount::query()->count());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function 既知の既定値や弱い資格情報(): array
    {
        return [
            '既定のメールアドレス' => ['admin@example.com', 'a-long-random-password-1'],
            '既定のパスワード' => ['ops@corp.invalid', 'admin'],
            '12 文字未満' => ['ops@corp.invalid', 'short-pass1'],
        ];
    }

    #[Test]
    public function 本番では環境変数で渡した資格情報で作る(): void
    {
        config(['auth.initial_admin.email' => 'ops@corp.invalid', 'auth.initial_admin.password' => 'a-long-random-password-1']);

        $this->seedIn('production');

        $account = AdmAccount::query()->where('email', 'ops@corp.invalid')->first();
        $this->assertNotNull($account);
        $this->assertTrue(Hash::check('a-long-random-password-1', $account->password));
        $this->assertNull(AdmAccount::query()->where('email', 'admin@example.com')->first());
    }

    #[Test]
    public function 流し直しても既存のアカウントのパスワードを戻さない(): void
    {
        $this->seedIn('local');
        AdmAccount::query()->where('email', 'admin@example.com')->first()->update(['password' => 'changed-password-123']);

        $this->seedIn('local');

        $account = AdmAccount::query()->where('email', 'admin@example.com')->first();
        $this->assertTrue(Hash::check('changed-password-123', $account->password));
        $this->assertSame(1, AdmAccount::query()->count());
    }

    #[Test]
    public function スーパー管理者のメールアドレスは設定で変えられる(): void
    {
        config(['auth.super_admin_email' => 'ops@corp.invalid']);

        $ops = new AdmAccount(['name' => 'admin', 'email' => 'ops@corp.invalid']);
        $default = new AdmAccount(['name' => 'admin', 'email' => 'admin@example.com']);

        $this->assertTrue($ops->isSuperAdmin());
        $this->assertFalse($default->isSuperAdmin());
    }
}
