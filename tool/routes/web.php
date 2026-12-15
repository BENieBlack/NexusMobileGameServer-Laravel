<?php

use App\Http\Controllers\AdmManagementController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeRedirectController;
use App\Http\Controllers\MasterImportController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\PlayerHistoryController;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

// ゲストユーザー用ルート（未ログイン）
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login']);
});

// 認証済みユーザー用ルート
// AuthenticateSession: パスワードを変えたアカウントの既存のセッションを、ドライバに依らず無効にする
// （セッションに持たせたパスワードのハッシュが DB と合わなくなったら失効。設計 8.2）。auth の後ろに置く
Route::middleware(['auth', AuthenticateSession::class])->group(function () {
    // 認証だけのルート（権限が無くてもログアウトでき、/ は許可された最初のページへ振り分ける。設計 6.3）
    Route::get('/', HomeRedirectController::class)->name('home');
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    // ページ単位の許可（page.access）。ページ ID と対応は docs/design/tool-role-permission/design.md の 3.3
    Route::middleware('page.access:dashboard')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/dashboard/access-status', [DashboardController::class, 'accessStatus'])->name('dashboard.access-status');
        Route::get('/dashboard/retention-status', [DashboardController::class, 'retentionStatus'])->name('dashboard.retention-status');
    });

    Route::get('/player/list', [PlayerController::class, 'list'])->name('player.list')->middleware('page.access:player.list');
    Route::get('/player/index', [PlayerController::class, 'index'])->name('player.index')->middleware('page.access:player.detail');
    Route::get('/player/log', [PlayerHistoryController::class, 'index'])->name('player.log')->middleware('page.access:player.log');

    // アカウント・ロール・ページの管理は、スーパー管理者だけ（誰でも他のアカウントのパスワードを変えられないように）
    Route::prefix('adm')->name('adm.')->middleware('super.admin')->group(function () {
        Route::get('/accounts', [AdmManagementController::class, 'accounts'])->name('accounts.index');
        Route::get('/accounts/create', [AdmManagementController::class, 'createAccount'])->name('accounts.create');
        Route::post('/accounts', [AdmManagementController::class, 'storeAccount'])->name('accounts.store');
        Route::get('/accounts/{account}/edit', [AdmManagementController::class, 'editAccount'])->name('accounts.edit');
        Route::put('/accounts/{account}', [AdmManagementController::class, 'updateAccount'])->name('accounts.update');
        Route::get('/roles', [AdmManagementController::class, 'roles'])->name('roles.index');
        Route::get('/roles/create', [AdmManagementController::class, 'createRole'])->name('roles.create');
        Route::post('/roles', [AdmManagementController::class, 'storeRole'])->name('roles.store');
        Route::get('/roles/{role}/edit', [AdmManagementController::class, 'editRole'])->name('roles.edit');
        Route::put('/roles/{role}', [AdmManagementController::class, 'updateRole'])->name('roles.update');
        Route::get('/pages', [AdmManagementController::class, 'pages'])->name('pages.index');
        Route::get('/pages/create', [AdmManagementController::class, 'createPage'])->name('pages.create');
        Route::post('/pages', [AdmManagementController::class, 'storePage'])->name('pages.store');
        Route::get('/pages/{page}/edit', [AdmManagementController::class, 'editPage'])->name('pages.edit');
        Route::put('/pages/{page}', [AdmManagementController::class, 'updatePage'])->name('pages.update');
    });

    // マスターデータインポート。読み取り（GET）は master.view、書き込み（POST）は操作ごとのページ ID（設計 3.3）。
    // スーパー管理者は canAccessPage が常に可なので、どれも通る
    Route::prefix('master-import')->name('master-import.')->group(function () {
        Route::middleware('page.access:master.view')->group(function () {
            Route::get('/', [MasterImportController::class, 'index'])->name('index');
            Route::get('/all-sheets', [MasterImportController::class, 'allSheets'])->name('all-sheets');
            Route::get('/spreadsheets', [MasterImportController::class, 'spreadsheets'])->name('spreadsheets');
            Route::get('/sheets', [MasterImportController::class, 'sheets'])->name('sheets');
            Route::get('/preview', [MasterImportController::class, 'preview'])->name('preview');
            Route::get('/target', [MasterImportController::class, 'target'])->name('target');
            Route::get('/artifact-list', [MasterImportController::class, 'artifactList'])->name('artifact-list');
        });
        Route::post('/build', [MasterImportController::class, 'build'])->name('build')->middleware('page.access:master.build');
        Route::post('/finalize', [MasterImportController::class, 'finalize'])->name('finalize')->middleware('page.access:master.build');
        Route::post('/import', [MasterImportController::class, 'import'])->name('import')->middleware('page.access:master.import');
        Route::post('/rollback', [MasterImportController::class, 'rollback'])->name('rollback')->middleware('page.access:master.switch');
        Route::post('/cancel-schedule', [MasterImportController::class, 'cancelSchedule'])->name('cancel-schedule')->middleware('page.access:master.switch');
        Route::post('/deactivate', [MasterImportController::class, 'deactivate'])->name('deactivate')->middleware('page.access:master.switch');
        Route::post('/activate', [MasterImportController::class, 'activate'])->name('activate')->middleware('page.access:master.switch');
        Route::post('/cleanup', [MasterImportController::class, 'cleanup'])->name('cleanup')->middleware('page.access:master.maintenance');
        Route::post('/resolve-unknown', [MasterImportController::class, 'resolveUnknown'])->name('resolve-unknown')->middleware('page.access:master.maintenance');
        // import・activate などの後の警告の再試行にも使うので、いずれか 1 つの許可で通す
        Route::post('/clear-cache', [MasterImportController::class, 'clearCache'])->name('clear-cache')->middleware('page.access:master.import,master.switch,master.maintenance');
        // 旧 deploy・execute・export は廃止（404。S3-16）
    });
});
