<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService;

final class TenantMembershipAdminController extends Controller
{
    public function __construct(
        private readonly TenantContextService $context,
        private readonly TenantMembershipService $memberships,
        private readonly AuthorizationService $authorization,
    ) {
    }

    private function tenantId(): int
    {
        return (int) $this->context->requireTenant()->id;
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:active,suspended,revoked'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        $tenantId = $this->tenantId();
        $query = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->select([
                'tm.tenant_id',
                'tm.user_id',
                'tm.status',
                'tm.joined_at',
                'tm.created_at',
                'tm.updated_at',
                'u.email',
                'u.first_name_am', 'u.father_name_am', 'u.grandfather_name_am',
                'u.first_name_en', 'u.father_name_en', 'u.grandfather_name_en',
                'u.is_active as account_is_active',
            ])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('tm.status', $status))
            ->when($filters['search'] ?? null, function ($q, $search): void {
                $q->where(function ($inner) use ($search): void {
                    $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
                    foreach (['u.email', 'u.first_name_am', 'u.father_name_am', 'u.grandfather_name_am', 'u.first_name_en', 'u.father_name_en', 'u.grandfather_name_en'] as $column) {
                        $inner->orWhereRaw($column." LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
                    }
                    if (ctype_digit($search)) {
                        $inner->orWhere('tm.user_id', (int) $search);
                    }
                });
            })
            ->orderByDesc('tm.created_at')
            ->orderBy('tm.user_id');

        return $this->ok($query->paginate(50)->toArray());
    }

    public function show(int $user): JsonResponse
    {
        $membership = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $this->tenantId())
            ->where('tm.user_id', $user)
            ->first([
                'tm.tenant_id',
                'tm.user_id',
                'tm.status',
                'tm.joined_at',
                'tm.created_at',
                'tm.updated_at',
                'u.email',
                'u.first_name_am',
                'u.father_name_am',
                'u.grandfather_name_am',
                'u.first_name_en',
                'u.father_name_en',
                'u.grandfather_name_en',
                'u.is_active as account_is_active',
            ]);

        abort_if($membership === null, 404, 'Tenant membership was not found.');

        return $this->ok((array) $membership);
    }

    public function suspend(Request $request, int $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $this->assertNotSelf($request, $user);
        $this->assertMembershipExists($user);
        $this->assertNotLastActiveTenantAdmin($user);
        try {
            $this->memberships->suspend($this->tenantId(), $user, $request->user(), $data['reason']);
        } catch (DomainException $exception) {
            abort(409, $exception->getMessage());
        }
        return $this->ok(['status' => 'suspended']);
    }

    public function reactivate(Request $request, int $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $this->assertMembershipExists($user);
        try {
            $this->memberships->reactivate($this->tenantId(), $user, $request->user(), $data['reason']);
        } catch (DomainException $exception) {
            abort(409, $exception->getMessage());
        }
        return $this->ok(['status' => 'active']);
    }

    public function revoke(Request $request, int $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $this->assertNotSelf($request, $user);
        $this->assertMembershipExists($user);
        $this->assertNotLastActiveTenantAdmin($user);
        try {
            $this->memberships->revoke($this->tenantId(), $user, $request->user(), $data['reason']);
        } catch (DomainException $exception) {
            abort(409, $exception->getMessage());
        }
        return $this->ok(['status' => 'revoked']);
    }

    private function assertMembershipExists(int $targetUserId): void
    {
        abort_unless(
            DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
                ->where('user_id', $targetUserId)->exists(),
            404,
            'Tenant membership was not found.',
        );
    }

    private function assertNotSelf(Request $request, int $targetUserId): void
    {
        abort_if((int) $request->user()->id === $targetUserId, 422, 'An administrator cannot suspend or revoke their own tenant membership.');
    }

    private function assertNotLastActiveTenantAdmin(int $targetUserId): void
    {
        $tenantId = $this->tenantId();
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)->where('user_id', $targetUserId)->first();

        if ($membership === null || $membership->status !== 'active') {
            return;
        }

        $target = User::query()->where('is_active', true)->find($targetUserId);
        if ($target === null || !$this->authorization->hasRole('tenant_admin', $target, $tenantId)) {
            return;
        }

        $otherActiveAdminIds = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.status', 'active')
            ->where('u.is_active', true)
            ->where('tm.user_id', '<>', $targetUserId)
            ->pluck('tm.user_id');

        foreach ($otherActiveAdminIds as $userId) {
            $other = User::query()->find((int) $userId);
            if ($other !== null && $this->authorization->hasRole('tenant_admin', $other, $tenantId)) {
                return;
            }
        }

        abort(409, 'The last active tenant administrator cannot be suspended or revoked.');
    }
}
