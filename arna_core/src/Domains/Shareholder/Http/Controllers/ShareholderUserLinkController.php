<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;

final class ShareholderUserLinkController extends Controller
{
    /**
     * Return a minimal tenant-scoped account directory for the registration
     * and profile forms. No tenant selector or user-controlled tenant ID is
     * accepted; the active tenant comes from trusted middleware context.
     */
    public function index(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $tenantId = arna_tenant_id();
        if ($tenantId === null) {
            abort(400, 'A tenant context is required.');
        }

        /** @var User $actor */
        $actor = $request->user();
        if (
            !$authorization->hasPermission('shareholder.create', $actor, $tenantId)
            && !$authorization->hasPermission('shareholder.update', $actor, $tenantId)
        ) {
            abort(403, 'Shareholder registration or profile-update permission is required.');
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'for_shareholder' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $forShareholderId = isset($validated['for_shareholder'])
            ? (int) $validated['for_shareholder']
            : null;

        if ($forShareholderId !== null) {
            Shareholder::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($forShareholderId)
                ->firstOrFail();
        }

        $alreadyLinked = Shareholder::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('user_id')
            ->when(
                $forShareholderId !== null,
                static fn ($query) => $query->where('id', '!=', $forShareholderId),
            )
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $users = User::query()
            ->where('is_active', true)
            ->whereHas('memberships', static function ($query) use ($tenantId): void {
                $query->where('tenant_id', $tenantId)
                    ->where('status', TenantMembership::STATUS_ACTIVE);
            })
            ->when(
                $alreadyLinked !== [],
                static fn ($query) => $query->whereNotIn('id', $alreadyLinked),
            )
            ->when(isset($validated['search']) && trim((string) $validated['search']) !== '', function ($query) use ($validated): void {
                $term = trim((string) $validated['search']);
                $query->where(function ($nested) use ($term): void {
                    foreach ([
                        'first_name_am',
                        'first_name_en',
                        'father_name_am',
                        'father_name_en',
                        'grandfather_name_am',
                        'grandfather_name_en',
                        'email',
                        'username',
                    ] as $column) {
                        $nested->orWhere($column, 'like', '%' . addcslashes($term, '%_\\\\') . '%');
                    }
                });
            })
            ->orderBy('first_name_am')
            ->orderBy('first_name_en')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $users->getCollection()->map(static fn (User $user): array => [
                    'id' => (int) $user->getKey(),
                    'display_name' => (string) $user->display_name,
                    'email' => (string) $user->email,
                    'locale' => $user->locale,
                ])->values(),
            ],
            'meta' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }
}
