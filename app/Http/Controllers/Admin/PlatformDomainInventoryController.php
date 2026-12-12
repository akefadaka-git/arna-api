<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;

final class PlatformDomainInventoryController extends Controller
{
    /**
     * Platform-wide inventory projection from application and tenant records.
     * This endpoint does not probe DNS, TLS or hosting and does not claim
     * ownership verification.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:253'],
            'source' => ['sometimes', 'in:all,application,tenant'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $source = $validated['source'] ?? 'all';
        $perPage = (int) ($validated['per_page'] ?? 25);
        $items = collect();

        if ($source === 'all' || $source === 'application') {
            $applications = PlatformApplication::query()
                ->whereNotNull('domain')
                ->where('domain', '<>', '')
                ->when($search !== '', fn ($query) => $query->where(function ($inner) use ($search): void {
                    $inner->where('domain', 'like', '%' . $search . '%')
                        ->orWhere('slug', 'like', '%' . $search . '%')
                        ->orWhere('name_en', 'like', '%' . $search . '%')
                        ->orWhere('name_am', 'like', '%' . $search . '%');
                }))
                ->get()
                ->map(static fn (PlatformApplication $application): array => [
                    'id' => 'application:' . $application->getKey(),
                    'source' => 'application',
                    'source_id' => (int) $application->getKey(),
                    'slug' => (string) $application->slug,
                    'fqdn' => strtolower(rtrim((string) $application->domain, '.')),
                    'name_am' => (string) ($application->name_am ?? ''),
                    'name_en' => (string) ($application->name_en ?? ''),
                    'is_active' => (bool) $application->is_active,
                    'frontend_ready' => (bool) $application->is_frontend_ready,
                    'ownership_state' => 'not_verified',
                    'dns_state' => 'not_observed',
                    'tls_state' => 'not_observed',
                    'hosting_state' => 'not_observed',
                ]);
            $items = $items->concat($applications);
        }

        if ($source === 'all' || $source === 'tenant') {
            $tenants = Tenant::query()
                ->whereNotNull('domain')
                ->where('domain', '<>', '')
                ->when($search !== '', fn ($query) => $query->where(function ($inner) use ($search): void {
                    $inner->where('domain', 'like', '%' . $search . '%')
                        ->orWhere('slug', 'like', '%' . $search . '%')
                        ->orWhere('name_en', 'like', '%' . $search . '%')
                        ->orWhere('name_am', 'like', '%' . $search . '%');
                }))
                ->get()
                ->map(static fn (Tenant $tenant): array => [
                    'id' => 'tenant:' . $tenant->getKey(),
                    'source' => 'tenant',
                    'source_id' => (int) $tenant->getKey(),
                    'slug' => (string) $tenant->slug,
                    'fqdn' => strtolower(rtrim((string) $tenant->domain, '.')),
                    'name_am' => (string) ($tenant->name_am ?? ''),
                    'name_en' => (string) ($tenant->name_en ?? ''),
                    'is_active' => (bool) $tenant->is_active,
                    'frontend_ready' => null,
                    'ownership_state' => 'not_verified',
                    'dns_state' => 'not_observed',
                    'tls_state' => 'not_observed',
                    'hosting_state' => 'not_observed',
                ]);
            $items = $items->concat($tenants);
        }

        $items = $items->sortBy([
            ['fqdn', 'asc'],
            ['source', 'asc'],
        ])->values();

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
                    'source' => 'application_and_tenant_registry',
                    'persistent_domain_registry' => false,
                    'ownership_verification_available' => false,
                    'dns_provider_connected' => false,
                    'tls_provider_connected' => false,
                    'hosting_provider_connected' => false,
                    'live_provider_mutations_enabled' => false,
                ],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
