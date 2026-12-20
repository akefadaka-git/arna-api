<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\LegalContent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MaaleArna\Arna\Core\Domains\LegalContent\Services\LegalContentPublicReadService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class LegalContentPublicController
{
    public function __construct(private readonly LegalContentPublicReadService $service) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(['am', 'en'])]]);
        $items = $this->service->index($request, $data['locale']);
        $etag = '"' . hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response()->json(null, 304, ['ETag' => $etag, 'Cache-Control' => $this->cachePolicy()]);
        }

        return response()->json(['success' => true, 'data' => $items], 200, [
            'ETag' => $etag,
            'Cache-Control' => $this->cachePolicy(),
            'Vary' => 'Origin',
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(['am', 'en'])]]);
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            throw new NotFoundHttpException();
        }

        $item = $this->service->show($request, $slug, $data['locale']);
        if ($item === null) {
            throw new NotFoundHttpException();
        }

        $etag = '"' . hash('sha256', $item['manifest_sha256'] . ':' . $item['content_sha256'] . ':' . $item['locale']) . '"';
        if ($request->headers->get('If-None-Match') === $etag) {
            return response()->json(null, 304, ['ETag' => $etag, 'Cache-Control' => $this->cachePolicy()]);
        }

        return response()->json(['success' => true, 'data' => $item], 200, [
            'ETag' => $etag,
            'Cache-Control' => $this->cachePolicy(),
            'Vary' => 'Origin',
        ]);
    }

    private function cachePolicy(): string
    {
        return 'public, max-age=60, s-maxage=300, stale-while-revalidate=60';
    }
}
