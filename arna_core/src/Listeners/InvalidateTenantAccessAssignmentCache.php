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
            'role' => DB::table('user_has_roles')->where('role_id', $event->subjectId)->select('user_id'),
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
