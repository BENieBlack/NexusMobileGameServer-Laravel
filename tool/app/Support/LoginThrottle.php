<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * LoginThrottle
 *
 * 運営ツールのログインの総当たり対策（失敗した試行を、IP とメールアドレスの 2 軸で数える）。
 * 上限と窓は config('auth.login_throttle')。
 *
 * - どちらかの軸が上限に達したら、正しいパスワードでもログインさせない
 * - 失敗は、メールアドレスが存在するかどうかに関わらず数える（応答からアカウントの有無は分からない）
 * - メールアドレスは、キャッシュのキーに入れる前にハッシュにする
 * - 成功したら、そのメールアドレスの失敗回数を戻す（IP の回数は窓が過ぎるまで残る）
 */
class LoginThrottle
{
    /**
     * 上限に達していれば、ログインフォームのエラー（メールアドレス欄）として投げる
     *
     * @throws ValidationException
     */
    public function ensureNotThrottled(Request $request, string $email): void
    {
        $keys = [
            $this->ipKey($request) => $this->maxPerIp(),
            $this->emailKey($email) => $this->maxPerEmail(),
        ];

        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                throw ValidationException::withMessages([
                    'email' => "ログインの試行が多すぎます。{$seconds} 秒後にもう一度お試しください。",
                ]);
            }
        }
    }

    /**
     * 失敗した試行を数える
     */
    public function hitFailure(Request $request, string $email): void
    {
        $decay = $this->decaySeconds();

        RateLimiter::hit($this->ipKey($request), $decay);
        RateLimiter::hit($this->emailKey($email), $decay);
    }

    /**
     * ログインに成功したので、そのメールアドレスの失敗回数を戻す
     */
    public function clearEmail(string $email): void
    {
        RateLimiter::clear($this->emailKey($email));
    }

    private function ipKey(Request $request): string
    {
        return 'tool_login:ip:'.$request->ip();
    }

    private function emailKey(string $email): string
    {
        return 'tool_login:email:'.hash('sha256', mb_strtolower(trim($email)));
    }

    private function maxPerIp(): int
    {
        return (int) config('auth.login_throttle.max_attempts_per_ip', 20);
    }

    private function maxPerEmail(): int
    {
        return (int) config('auth.login_throttle.max_attempts_per_email', 10);
    }

    private function decaySeconds(): int
    {
        return (int) config('auth.login_throttle.decay_seconds', 900);
    }
}
