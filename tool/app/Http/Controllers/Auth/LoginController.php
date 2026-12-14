<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\LoginThrottle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function __construct(private readonly LoginThrottle $loginThrottle) {}

    /**
     * ログインフォームを表示
     */
    public function showLoginForm(): Response
    {
        return Inertia::render('Auth/Login');
    }

    /**
     * ログイン処理
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // 上限に達していれば、パスワードを確かめる前に止める（正しいパスワードでも通さない）
        $this->loginThrottle->ensureNotThrottled($request, $credentials['email']);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $this->loginThrottle->clearEmail($credentials['email']);
            $request->session()->regenerate();

            return redirect()->intended('/dashboard');
        }

        $this->loginThrottle->hitFailure($request, $credentials['email']);

        throw ValidationException::withMessages([
            'email' => __('auth.failed'),
        ]);
    }

    /**
     * ログアウト処理
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
