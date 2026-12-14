<?php

namespace App\Http\Middleware;

use App\Models\Admin\AdmAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * EnsureSuperAdmin
 *
 * スーパー管理者（AdmAccount::isSuperAdmin()）だけを通す。それ以外は 403。
 * 使い方: ->middleware('super.admin')
 *
 * 付ける先（routes/web.php）:
 * - アカウント・ロール・ページの管理（adm.*）: ログイン済みの誰でも、他のアカウントのパスワードを変えられた
 * - マスターデータの書き込み系（master-import の POST）: 本番のマスターを変える操作
 * ロールごとの許可（担当者に開く形）は、この次の段階。それまでは、スーパー管理者だけに閉じる。
 *
 * 認証（auth）の後ろに置くこと。未ログインはここに来る前に /login へ飛ぶ。
 */
class EnsureSuperAdmin
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();

        if (! $account instanceof AdmAccount || ! $account->isSuperAdmin()) {
            Log::warning('スーパー管理者でないアカウントが、管理者専用の操作を試みました', [
                'account_id' => $account?->getAuthIdentifier(),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            abort(403, 'この操作はスーパー管理者だけができます。');
        }

        return $next($request);
    }
}
