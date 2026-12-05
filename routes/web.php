<?php

use App\Http\Controllers\CustomerController;
use App\Http\Controllers\GoogleSheetSyncController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\ProductSearchController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::post('/', [SessionController::class, 'login']);

// Reset Password Routes
Route::get('/forgot-password', [SessionController::class, 'showForgotPasswordForm'])->name('forgot.password');
Route::post('/forgot-password', [SessionController::class, 'resetPassword'])->middleware('throttle:5,1')->name('reset.password');

Route::get('pdf/{order}', PdfController::class)->middleware(['auth', 'can:view_transaction'])->name('pdf');
// Bearer access to one invoice, issued only in customer notifications.
Route::get('customer-invoices/{order}', PdfController::class)->middleware('signed')->name('customer.invoice');
Route::post('/sync', [GoogleSheetSyncController::class, 'sync'])
    ->middleware(['auth', 'can:create_customer', 'can:update_customer'])->name('sync');

// Registration Routes
Route::get('/register', [RegistrationController::class, 'showForm'])->name('registration.form');
Route::post('/register', [RegistrationController::class, 'register'])->name('registration.store');
Route::get('/registration/success', [RegistrationController::class, 'success'])->name('registration.success');
Route::get('/email/verify/{id}/{hash}', [RegistrationController::class, 'verifyEmail'])
    ->middleware(['signed'])
    ->name('verification.verify');
Route::post('/email/resend', [RegistrationController::class, 'resendVerification'])
    ->name('verification.resend');

// Product Search Route
Route::get('/search-products', [ProductSearchController::class, 'index'])->name('product.search');

// Email Check API Route
Route::post('/api/check-email', [App\Http\Controllers\Api\EmailCheckController::class, 'checkEmail'])->name('api.check-email');

// Region API Routes
Route::prefix('api/regions')->group(function () {
    Route::get('/provinces', [App\Http\Controllers\Api\RegionController::class, 'getProvinces'])->name('api.provinces');
    Route::get('/regencies/{provinceId}', [App\Http\Controllers\Api\RegionController::class, 'getRegencies'])->name('api.regencies');
    Route::get('/districts/{regencyId}', [App\Http\Controllers\Api\RegionController::class, 'getDistricts'])->name('api.districts');
    Route::get('/villages/{districtId}', [App\Http\Controllers\Api\RegionController::class, 'getVillages'])->name('api.villages');
});

// Admin Panel Redirect
Route::get('/admin-login', function () {
    return redirect('/admin');
});

// Customer Management Routes
Route::prefix('customers')->name('customers.')->middleware('auth')->group(function () {
    Route::get('/', [CustomerController::class, 'index'])->middleware('can:viewAny,App\Models\Customer')->name('index');
    Route::get('/create', [CustomerController::class, 'create'])->name('create');
    Route::post('/', [CustomerController::class, 'store'])->name('store');
    // Import/Export routes must precede the customer wildcard route.
    Route::get('/export', [CustomerController::class, 'export'])->name('export');
    Route::get('/import/form', [CustomerController::class, 'importForm'])->name('import.form');
    Route::post('/import', [CustomerController::class, 'import'])->name('import');
    Route::get('/import/template', [CustomerController::class, 'downloadTemplate'])->name('import.template');
    Route::get('/{customer}', [CustomerController::class, 'show'])->middleware('can:view,customer')->name('show');
    Route::get('/{customer}/edit', [CustomerController::class, 'edit'])->name('edit');
    Route::put('/{customer}', [CustomerController::class, 'update'])->name('update');
    Route::delete('/{customer}', [CustomerController::class, 'destroy'])->name('destroy');
    Route::post('/bulk-action', [CustomerController::class, 'bulkAction'])->name('bulk-action');

    // Enhanced bulk action routes with progress tracking
    Route::post('/bulk-action/start', [App\Http\Controllers\BulkActionProgressController::class, 'startBulkAction'])->name('bulk-action.start');
    Route::get('/bulk-action/progress', [App\Http\Controllers\BulkActionProgressController::class, 'getProgress'])->name('bulk-action.progress');
});

// WhatsApp Management Routes (protected by auth)
Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
    // Root whatsapp route - redirect to dashboard (will be protected by middleware)
    Route::get('/', function () {
        return redirect()->route('whatsapp.dashboard');
    })->middleware('whatsapp.auth')->name('index');

    // Login routes (no middleware)
    Route::get('/login', function () {
        return view('admin.whatsapp.login');
    })->name('login.form');

    Route::post('/login', function (\Illuminate\Http\Request $request) {
        $expectedUser = (string) config('services.waha.admin_user');
        $expectedPass = (string) config('services.waha.admin_password');
        $username = (string) $request->input('username', '');
        $password = (string) $request->input('password', '');

        $valid = $expectedUser !== '' && $expectedPass !== ''
            && hash_equals($expectedUser, $username)
            && hash_equals($expectedPass, $password);

        if ($valid) {
            $request->session()->regenerate();
            $request->session()->put('whatsapp_authenticated', true);
            return redirect()->route('whatsapp.dashboard');
        }

        return redirect()->back()->withErrors(['Invalid credentials']);
    })->middleware('throttle:5,1')->name('login');

    Route::post('/auth-logout', function (\Illuminate\Http\Request $request) {
        $request->session()->forget('whatsapp_authenticated');
        return redirect()->route('whatsapp.dashboard');
    })->name('auth.logout');

    // Protected routes (with middleware)
    Route::middleware('whatsapp.auth')->group(function () {
        Route::get('/dashboard', [App\Http\Controllers\Admin\WhatsAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/status', [App\Http\Controllers\Admin\WhatsAppController::class, 'getSessionStatus'])->name('status');
        Route::get('/qr', [App\Http\Controllers\Admin\WhatsAppController::class, 'getQrCode'])->name('qr');
        Route::post('/test', [App\Http\Controllers\Admin\WhatsAppController::class, 'sendTestMessage'])->name('test');
        Route::post('/restart', [App\Http\Controllers\Admin\WhatsAppController::class, 'restartSession'])->name('restart');
        Route::post('/logout-session', [App\Http\Controllers\Admin\WhatsAppController::class, 'logoutSession'])->name('logout');
        Route::get('/logs', [App\Http\Controllers\Admin\WhatsAppController::class, 'getSessionLogs'])->name('logs');
    });
});

// Failed Import Download Routes
Route::get('/failed-import/download', [App\Http\Controllers\FailedImportDownloadController::class, 'download'])->name('failed-import.download');
Route::post('/failed-import/clear', [App\Http\Controllers\FailedImportDownloadController::class, 'clearNotification'])->name('failed-import.clear');

// Include import error handling routes
require __DIR__ . '/import.php';

// Include debug routes for local development
if (app()->environment('local')) {
    require __DIR__ . '/debug.php';
}
