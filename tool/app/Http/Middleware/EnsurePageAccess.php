<?php

namespace App\Http\Middleware;

use App\Models\Admin\AdmAccount;
use App\Support\AdminPage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * EnsurePageAccess
 *
 * 指定したページ ID のいずれか 1 つを許可されたアカウントだけを通す。それ以外は 403。
 * 使い方: ->middleware('page.access:master.build')
 *         ->middleware('page.access:master.import,master.switch,master.maintenance')  // いずれか 1 つで通す
 *
 * - 引数は 1 つ以上の AdminPage の値。直せない値（enum に無い）は LogicException（設定の誤り）
 * - 認証（auth）の後ろに置くこと。ログインしていなければ 403
 * - 拒否の応答の本文にページ ID などを出さない。警告ログにはアカウント ID・メソッド・パス・要求されたページ ID だけを残す
 *   （メールアドレス・リクエストの本文・クエリは残さない）
 *
 * 設計: docs/design/tool-role-permission/design.md の 4 節。
 */
class EnsurePageAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$pages): Response
    {
        if ($pages === []) {
            throw new LogicException('page.access にはページ ID を 1 つ以上指定してください。');
        }

        $required = [];
        foreach ($pages as $page) {
            $enum = AdminPage::tryFrom($page);
            if ($enum === null) {
                throw new LogicException("page.access に、AdminPage に無いページ ID が指定されています: {$page}");
            }
            $required[] = $enum;
        }

        $account = $request->user();

        if ($account instanceof AdmAccount) {
            foreach ($required as $page) {
                if ($account->canAccessPage($page)) {
                    return $next($request);
                }
            }
        }

        Log::warning('ページの許可が無いアカウントが、ページを開こうとしました', [
            'account_id' => $account?->getAuthIdentifier(),
            'method' => $request->method(),
            'path' => $request->path(),
            'pages' => $pages,
        ]);

        abort(403, 'このページを開く権限がありません。');
    }
}
