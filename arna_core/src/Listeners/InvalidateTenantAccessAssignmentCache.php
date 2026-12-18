<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Listeners;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;

final class InvalidateTenantAccessAssignmentCache
{
    private const CHUNK_SIZE = 250;

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function handle(TenantAccessAssignmentChanged $event): void
    {
        $userIds = match ($event->subjectType) {
            'user' => User::query()->whereKey($event->subjectId)->select('id'),
            'group' => DB::table('tenant_group_memberships')
                ->where('tenant_id', $event->tenantId)
                ->where('group_id', $event->subjectId)
                ->select('user_id'),
            'role' => User::query()->where(function ($query) use ($event): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('roles.id', $event->subjectId))
                    ->orWhereIn('id', DB::table('tenant_user_role_assignments')
                        ->where('role_id', $event->subjectId)->where('status', 'active')->whereNull('revoked_at')->select('user_id'))
                    ->orWhereIn('id', DB::table('tenant_group_role_assignments as tgra')
                        ->join('tenant_group_memberships as tgm', function ($join): void {
                            $join->on('tgm.tenant_id', '=', 'tgra.tenant_id')->on('tgm.group_id', '=', 'tgra.group_id');
                        })
                        ->where('tgra.role_id', $event->subjectId)->where('tgra.status', 'active')->whereNull('tgra.revoked_at')
                        ->where('tgm.status', 'active')->select('tgm.user_id'));
            })->select('id'),
            'tenant' => DB::table('tenant_memberships')
                ->where('tenant_id', $event->tenantId)
                ->where('status', 'active')
                ->select('user_id'),
            default => throw new \InvalidArgumentException('Unsupported access-assignment cache subject type.'),
        };

        User::query()->whereIn('id', $userIds)->orderBy('id')->chunkById(self::CHUNK_SIZE,
            function ($users): void {
                foreach ($users as $user) {
                    $this->authorization->clearUserCache($user);
                }
            });
    }
}
