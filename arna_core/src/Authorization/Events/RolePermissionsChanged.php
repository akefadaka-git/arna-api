<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Events;

use DateTimeImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Invalidates authorization caches after a role's permissions change. */
final class RolePermissionsChanged
{
    use Dispatchable;
    use SerializesModels;

    /** Role primary key. */
    public readonly int $roleId;

    /** Role slug for logging without an additional database lookup. */
    public readonly string $roleSlug;

    /**
     * Complete post-sync permission ID set, normalized to integers.
     *
     * @var array<int, int>
     */
    public readonly array $permissionIds;

    /** Time the permission mutation completed. */
    public readonly DateTimeImmutable $occurredAt;

    /**
     * Normalize permission IDs to a re-indexed integer list; default the
     * event timestamp to now when none is supplied.
     *
     * @param array<int|string, int|string> $permissionIds
     */
    public function __construct(
        int $roleId,
        string $roleSlug,
        array $permissionIds,
        ?DateTimeImmutable $occurredAt = null
    ) {
        $this->roleId = $roleId;
        $this->roleSlug = $roleSlug;
        $this->permissionIds = array_values(
            array_map(static fn (int|string $id): int => (int) $id, $permissionIds)
        );
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable('now');
    }

    /** Describe the role and permission count for structured logging. */
    public function description(): string
    {
        return sprintf(
            'Role permissions changed: role="%s" (id=%d), %d permission(s) assigned',
            $this->roleSlug,
            $this->roleId,
            count($this->permissionIds)
        );
    }
}