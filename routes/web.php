<?php

declare(strict_types=1);

use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Route;
use Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException;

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

    return response()->view('welcome');
};

// Serve the corporate Vue SPA when installed; otherwise show the branded API
// service landing page. Unknown /api/* requests always retain the JSON 404 contract.
Route::get('/', $serveCorporateSite)->name('corporate-site.home');
Route::fallback(static function (Request $request) use ($serveCorporateSite) {
    if ($request->is('api') || $request->is('api/*')) {
        throw new NotFoundHttpException('The requested endpoint does not exist.');
    }

    return $serveCorporateSite();
})->name('corporate-site.spa');
