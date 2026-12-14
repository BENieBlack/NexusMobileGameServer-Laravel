<?php

use App\Models\Admin\AdmAccount;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', AdmAccount::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Login Throttle
    |--------------------------------------------------------------------------
    |
    | 運営ツールのログインの総当たり対策。失敗した試行を、次の 2 つの軸で数える。
    | - IP アドレスごと: 分散元でなく 1 か所からの総当たりを抑える
    | - メールアドレスごと: 特定のアカウントへの集中攻撃を抑える
    | どちらかが上限に達すると、decay_seconds の間は（正しいパスワードでも）ログインできない。
    | 成功したら、そのメールアドレスの失敗回数は 0 に戻る。
    |
    */

    'login_throttle' => [
        'max_attempts_per_ip' => (int) env('LOGIN_THROTTLE_MAX_PER_IP', 20),
        'max_attempts_per_email' => (int) env('LOGIN_THROTTLE_MAX_PER_EMAIL', 10),
        'decay_seconds' => (int) env('LOGIN_THROTTLE_DECAY_SECONDS', 900),
    ],

    'initial_admin' => [
        // 初期の管理者アカウント（AdminAccountSeeder）。ローカル・テスト以外の環境では、両方を必ず渡す
        'email' => env('ADMIN_INITIAL_EMAIL'),
        'password' => env('ADMIN_INITIAL_PASSWORD'),
    ],

    // スーパー管理者のメールアドレス（AdmAccount::isSuperAdmin()）。初期の管理者と同じものを使う
    'super_admin_email' => env('ADMIN_INITIAL_EMAIL') ?: 'admin@example.com',

];
