<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

$serveCorporateSite = static function () {
    $index = public_path('index.html');

    if (is_file($index)) {
        return response()->file($index, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    return response()->view('welcome', [], 503);
};

// The same static corporate-site build is installed at www and at the API
// document root. Laravel serves the SPA entry for browser routes while the
// /api namespace remains owned exclusively by routes/api.php.
Route::get('/', $serveCorporateSite)->name('corporate-site.home');
Route::get('/{path}', $serveCorporateSite)
    ->where('path', '^(?!api(?:/|$)).*')
    ->name('corporate-site.spa');
