<?php

namespace App\Http\Controllers;

use App\Models\Admin\AdmAccount;
use App\Support\AdminPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * GET / : 許可された最初のページへ振り分ける（認証だけのルート。設計 6.3）
 *
 * 画面になるのは dashboard・master.view・player.list。AdminPage::menuOrder() の小さい順に、許可されたものへ redirect する。
 * 1 つも許可が無ければ 403（errors/403.blade.php に、ログアウトのフォームがある）。
 */
class HomeRedirectController extends Controller
{
    /** 行き先になるページ ID と URL（menuOrder 順に並べ替えて使う） */
    private const LANDING = [
        'dashboard' => '/dashboard',
        'player.list' => '/player/list',
        'master.view' => '/master-import',
    ];

    public function __invoke(Request $request): RedirectResponse
    {
        $account = $request->user();

        if ($account instanceof AdmAccount) {
            $pages = array_filter(
                AdminPage::cases(),
                fn (AdminPage $page): bool => isset(self::LANDING[$page->value]),
            );
            // 順序は menuOrder() の昇順。現状は AdminPage の宣言順と同じなので、テストでは並べ替えの有無を区別できない
            usort($pages, fn (AdminPage $a, AdminPage $b): int => $a->menuOrder() <=> $b->menuOrder());

            foreach ($pages as $page) {
                if ($account->canAccessPage($page)) {
                    return redirect(self::LANDING[$page->value]);
                }
            }
        }

        abort(403, '権限がありません。管理者に連絡してください。');
    }
}
