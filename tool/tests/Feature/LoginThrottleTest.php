<?php

namespace Tests\Feature;

use App\Models\Admin\AdmAccount;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 運営ツールのログインの総当たり対策のテスト
 *
 * 失敗した試行を、IP とメールアドレスの 2 軸で数える。どちらかが上限に達したら、
 * 正しいパスワードでもログインさせない。上限は config('auth.login_throttle')。
 */
class LoginThrottleTest extends TestCase
{
    private const PASSWORD = 'correct-password';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth.login_throttle.max_attempts_per_ip' => 6,
            'auth.login_throttle.max_attempts_per_email' => 3,
            'auth.login_throttle.decay_seconds' => 900,
        ]);

        Artisan::call('migrate:fresh', ['--database' => 'admin', '--path' => 'database/migrations/admin', '--force' => true]);
        AdmAccount::create([
            'name' => 'operator',
            'email' => 'operator@example.com',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function tryLogin(string $email, string $password): TestResponse
    {
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    #[Test]
    public function 正しいパスワードならログインできる(): void
    {
        $this->tryLogin('operator@example.com', self::PASSWORD)->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    #[Test]
    public function 同じメールアドレスで失敗が上限に達すると_正しいパスワードでも通らない(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->tryLogin('operator@example.com', 'wrong')->assertSessionHasErrors('email');
        }

        $response = $this->tryLogin('operator@example.com', self::PASSWORD);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('ログインの試行が多すぎます', session('errors')->first('email'));
        $this->assertGuest();
    }

    #[Test]
    public function メールアドレスの大文字小文字や空白の違いは同じ軸として数える(): void
    {
        $this->tryLogin('operator@example.com', 'wrong');
        $this->tryLogin('Operator@Example.com', 'wrong');
        $this->tryLogin('operator@example.com', 'wrong');

        $this->tryLogin('operator@example.com', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    #[Test]
    public function 成功するとそのメールアドレスの失敗回数が戻る(): void
    {
        $this->tryLogin('operator@example.com', 'wrong');
        $this->tryLogin('operator@example.com', 'wrong');
        $this->tryLogin('operator@example.com', self::PASSWORD)->assertRedirect('/dashboard');
        $this->post('/logout');

        // 戻っているので、さらに 2 回失敗しても上限（3 回）に達しない
        $this->tryLogin('operator@example.com', 'wrong');
        $this->tryLogin('operator@example.com', 'wrong');
        $this->tryLogin('operator@example.com', self::PASSWORD)->assertRedirect('/dashboard');
    }

    #[Test]
    public function 別のメールアドレスを順に試しても_i_pの上限で止まる(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->tryLogin("target{$i}@example.com", 'wrong')->assertSessionHasErrors('email');
        }

        // 7 つ目のメールアドレス（メールアドレスの軸は未到達）でも、IP の上限で止まる。正しいパスワードでも通らない
        $response = $this->tryLogin('operator@example.com', self::PASSWORD);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('ログインの試行が多すぎます', session('errors')->first('email'));
        $this->assertGuest();
    }

    #[Test]
    public function 存在しないメールアドレスも同じ数え方で_上限に達したら同じエラーになる(): void
    {
        foreach (['nobody@example.com', 'operator@example.com'] as $email) {
            for ($i = 0; $i < 3; $i++) {
                $this->tryLogin($email, 'wrong')->assertSessionHasErrors('email');
            }

            // 上限に達した後は、アカウントの有無に関わらず同じ種類のエラーを返す
            $this->tryLogin($email, 'wrong')->assertSessionHasErrors('email');
            $this->assertStringContainsString('ログインの試行が多すぎます', session('errors')->first('email'));
        }
    }

    #[Test]
    public function 入力が足りない要求は数えない(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'operator@example.com'])->assertSessionHasErrors('password');
        }

        $this->tryLogin('operator@example.com', self::PASSWORD)->assertRedirect('/dashboard');
    }
}
