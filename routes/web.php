<?php

declare(strict_types=1);

use Illuminate\Http\Request;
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

// Serve the corporate Vue SPA at the API host's browser root and deep links.
// The API namespace must never fall through to HTML: preserve the canonical
// JSON 404 contract for unknown /api/* requests as well as all known endpoints.
Route::get('/', $serveCorporateSite)->name('corporate-site.home');
Route::fallback(static function (Request $request) use ($serveCorporateSite) {
    if ($request->is('api') || $request->is('api/*')) {
        throw new NotFoundHttpException('The requested endpoint does not exist.');
    }

    return $serveCorporateSite();
})->name('corporate-site.spa');
