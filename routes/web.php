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

// Serve the corporate Vue SPA at the API host's browser root and deep links.
// Laravel's API route group retains ownership of /api/*, including its JSON
// 404 fallback. Route::fallback also ensures explicit application/test routes
// always take precedence over the public-site catch-all.
Route::get('/', $serveCorporateSite)->name('corporate-site.home');
Route::fallback($serveCorporateSite)->name('corporate-site.spa');
