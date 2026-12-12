<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Admin;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;

final class PlatformIntegrationInventoryController extends Controller
{
    /**
     * Return the code-owned integration catalogue without probing providers,
     * resolving credentials, or executing external actions.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:160'],
            'category' => ['sometimes', 'in:all,internal_service,external_provider,webhook'],
            'state' => ['sometimes', 'in:all,not_configured,configured,unknown'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = mb_strtolower(trim((string) ($validated['search'] ?? '')));
        $category = $validated['category'] ?? 'all';
        $state = $validated['state'] ?? 'all';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $items = collect(config('admin_integrations', []))
            ->filter(static function (array $item) use ($search, $category, $state): bool {
                if ($category !== 'all' && $item['category'] !== $category) {
                    return false;
                }
                if ($state !== 'all' && $item['connection_state'] !== $state) {
                    return false;
                }
                if ($search === '') {
                    return true;
                }

                $haystack = mb_strtolower(implode(' ', [
                    $item['key'],
                    $item['name_en'],
                    $item['name_am'],
                    $item['implementation'],
                    $item['category'],
                ]));

                return str_contains($haystack, $search);
            })
            ->sortBy('key')
            ->values();

        $total = $items->count();
        $page = (int) ($validated['page'] ?? 1);
        $lastPage = max(1, (int) ceil($total / $perPage));

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items->slice(($page - 1) * $perPage, $perPage)->values(),
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                ],
                'capabilities' => [
                    'source' => 'code_owned_catalogue',
                    'live_health_probes_enabled' => false,
                    'credential_values_exposed' => false,
                    'provider_mutations_enabled' => false,
                    'webhook_delivery_monitoring_available' => false,
                    'configuration_writes_enabled' => false,
                ],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
