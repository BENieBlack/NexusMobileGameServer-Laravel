<?php

namespace Database\Seeders;

use App\Models\Admin\AdmAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * 初期の管理者アカウント（スーパー管理者）を作る
 *
 * - ローカル・テスト（APP_ENV が local / testing）: 環境変数が無ければ admin@example.com / admin（開発の手間を省く）
 * - それ以外の環境: ADMIN_INITIAL_EMAIL と ADMIN_INITIAL_PASSWORD を必ず渡す。無い・弱い（既知の初期値・12 文字未満）なら
 *   何も作らずに失敗する（既知の資格情報の管理者が本番に残らないように）
 * - 既に同じメールアドレスのアカウントがあれば何もしない（流し直してパスワードを戻さない）
 */
class AdminAccountSeeder extends Seeder
{
    private const DEFAULT_EMAIL = 'admin@example.com';

    private const DEFAULT_PASSWORD = 'admin';

    private const MIN_PASSWORD_LENGTH = 12;

    public function run(): void
    {
        [$email, $password] = $this->credentials();

        if (AdmAccount::query()->where('email', $email)->exists()) {
            $this->command?->info("管理者アカウントは作成済みのため、何もしません: {$email}");

            return;
        }

        AdmAccount::create([
            'name' => 'admin',
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ]);

        $this->command?->info("管理者アカウントを作成しました: {$email}");
    }

    /**
     * @return array{0: string, 1: string} [メールアドレス, パスワード]
     */
    private function credentials(): array
    {
        $email = (string) config('auth.initial_admin.email');
        $password = (string) config('auth.initial_admin.password');

        if (app()->environment('local', 'testing')) {
            return [$email !== '' ? $email : self::DEFAULT_EMAIL, $password !== '' ? $password : self::DEFAULT_PASSWORD];
        }

        if ($email === '' || $password === '') {
            throw new RuntimeException('ADMIN_INITIAL_EMAIL と ADMIN_INITIAL_PASSWORD を渡してください（ローカル・テスト以外では既定の管理者を作りません）');
        }

        if ($email === self::DEFAULT_EMAIL || $password === self::DEFAULT_PASSWORD || strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException('初期の管理者に、既知の既定値（admin@example.com・admin）や '.self::MIN_PASSWORD_LENGTH.' 文字未満のパスワードは使えません');
        }

        return [$email, $password];
    }
}
