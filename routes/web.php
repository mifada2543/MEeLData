<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MeTaskController;
use App\Http\Controllers\TaskLiveController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Root
|--------------------------------------------------------------------------
| Guest -> /login, MeTask/Admin -> /dashboard atau /admin/dashboard
| sesuai perannya.
*/
Route::get('/', function () {
    /*
     * `Auth::user()` bertipe `Authenticatable|null` menurut deklarasi
     * facade-nya, sehingga IDE menganggap `isAdmin()` tidak ada - padahal
     * guard `web` memakai `App\Models\User` (config/auth.php). Anotasi ini
     * hanya memberi tahu IDE apa yang sebenarnya dikembalikan.
     */
    /** @var User|null $user */
    $user = Auth::user();

    if ($user?->isAdmin()) {
        return redirect()->route('admin.dashboard');
    }

    return redirect()->route($user ? 'dashboard' : 'login');
})->name('home');

/*
|--------------------------------------------------------------------------
| Authentication — satu gateway untuk admin & metask
|--------------------------------------------------------------------------
| Admin dapat login melalui halaman yang sama dengan metask. Akun admin
| hanya dibuat oleh AdminSeeder; tidak ada registrasi admin.
*/
Route::middleware('guest:web')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');

    Route::get('register', [RegisterController::class, 'create'])->name('register');
    Route::post('register', [RegisterController::class, 'store'])->name('register.store');
});

Route::post('logout', [LoginController::class, 'destroy'])
    ->middleware('auth:web')
    ->name('logout');

/*
|--------------------------------------------------------------------------
| MeTask area
|--------------------------------------------------------------------------
*/
Route::middleware('auth:web')->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Data live (waktu server + task terlambat) untuk hitungan mundur.
    Route::get('metasks/live', TaskLiveController::class)->name('metasks.live');

    Route::get('metasks', [MeTaskController::class, 'index'])->name('metasks.index');
    Route::get('metasks/create', [MeTaskController::class, 'create'])->name('metasks.create');
    Route::post('metasks', [MeTaskController::class, 'store'])->name('metasks.store');
    Route::get('metasks/export', [MeTaskController::class, 'export'])->name('metasks.export');

    // MeTask mengimpor untuk dirinya sendiri; kolom email tidak diperlukan.
    Route::post('metasks/import', [MeTaskController::class, 'import'])->name('metasks.import');
    Route::get('metasks/import/template', [MeTaskController::class, 'importTemplate'])->name('metasks.import.template');

    Route::get('metasks/{task}/edit', [MeTaskController::class, 'edit'])->name('metasks.edit');
    Route::match(['put', 'patch'], 'metasks/{task}', [MeTaskController::class, 'update'])->name('metasks.update');
    Route::patch('metasks/{task}/status', [MeTaskController::class, 'status'])->name('metasks.status');
});

/*
|--------------------------------------------------------------------------
| Admin area
|--------------------------------------------------------------------------
| `can:admin` menghasilkan 403 untuk metask yang membuka route di sini.
*/
Route::prefix('admin')->name('admin.')->middleware(['auth:web', 'can:admin'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('metasks/live', TaskLiveController::class)->name('metasks.live');

    Route::get('metasks', [MeTaskController::class, 'index'])->name('metasks.index');
    Route::get('metasks/create', [MeTaskController::class, 'create'])->name('metasks.create');
    Route::post('metasks', [MeTaskController::class, 'store'])->name('metasks.store');
    Route::get('metasks/export', [MeTaskController::class, 'export'])->name('metasks.export');

    Route::post('metasks/import', [MeTaskController::class, 'import'])->name('metasks.import');
    Route::get('metasks/import/template', [MeTaskController::class, 'importTemplate'])->name('metasks.import.template');

    Route::post('metasks/bulk-delete', [MeTaskController::class, 'bulkDelete'])->name('metasks.bulk-delete');

    /*
     * Sampah & pemulihan task. Terdaftar sebelum route `{task}` agar tidak
     * tertangkap route parametrik. Tetap berada di dalam grup `can:admin`.
     */
    Route::get('metasks/trash', [MeTaskController::class, 'trashed'])->name('metasks.trash');
    Route::get('metasks/{task}/restore', [MeTaskController::class, 'restoreForm'])->name('metasks.restore.form');
    Route::post('metasks/{task}/restore', [MeTaskController::class, 'restore'])->name('metasks.restore');

    Route::get('metasks/{task}/edit', [MeTaskController::class, 'edit'])->name('metasks.edit');
    Route::match(['put', 'patch'], 'metasks/{task}', [MeTaskController::class, 'update'])->name('metasks.update');
    Route::patch('metasks/{task}/status', [MeTaskController::class, 'status'])->name('metasks.status');
    Route::delete('metasks/{task}', [MeTaskController::class, 'destroy'])->name('metasks.destroy');
});

/*
 * Alias lama: bookmark /tasks dialihkan ke /metasks. Query string ikut dibawa.
 */
Route::get('tasks/{any?}', function (?string $any = null) {
    $target = '/metasks'.($any ? '/'.$any : '');

    if ($query = request()->getQueryString()) {
        $target .= '?'.$query;
    }

    return redirect()->to($target, 301);
})->where('any', '.*')->name('tasks.legacy');
