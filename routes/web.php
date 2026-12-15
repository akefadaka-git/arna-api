<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use App\Http\Controllers\Auth\TemporaryAccountRecoveryController;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$serveCorporateSite = static function () {
    $index = public_path('index.html');

    if (is_file($index)) {
        $html = file_get_contents($index);

        if ($html !== false) {
            return response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-cache, no-store, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }
    }

    return response()->view('welcome', [], 503);
};

// Temporary recovery can change account identifiers as well as credentials.
// Keep the routes absent unless an operator explicitly enables the time-bounded flow.
if (app()->environment('testing') || config('app.temporary_account_recovery_enabled', false)) {
    Route::prefix('temporary-account-recovery')->name('temporary-account-recovery.')->group(static function (): void {
        Route::get('/', [TemporaryAccountRecoveryController::class, 'show'])->middleware('throttle:10,1')->name('show');
        Route::post('/', [TemporaryAccountRecoveryController::class, 'recover'])->middleware('throttle:5,10')->name('store');
        Route::get('/complete', [TemporaryAccountRecoveryController::class, 'complete'])->name('complete');
    });
}

// Serve the corporate Vue SPA when installed; otherwise show the branded API
// service landing page. Unknown /api/* requests always retain the JSON 404 contract.
Route::get('/', $serveCorporateSite)->name('corporate-site.home');
Route::fallback(static function (Request $request) use ($serveCorporateSite) {
    if ($request->is('api') || $request->is('api/*')) {
        throw new NotFoundHttpException('The requested endpoint does not exist.');
    }

    return $serveCorporateSite();
})->name('corporate-site.spa');
