<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\People\Services;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonProfileAccessGrant;

final class PersonProfileAccessService
{
    /** @var list<string> */
    public const PROFILE_FIELDS = [
        'first_name_am',
        'father_name_am',
        'grandfather_name_am',
        'first_name_en',
        'father_name_en',
        'grandfather_name_en',
    ];

    /** @var list<string> */
    public const ACTIONS = ['view', 'edit', 'export'];

    /**
     * Resolve field access for one exact purpose and one trusted data scope.
     * This first implementation deliberately supports tenant scope only;
     * unsupported scope types fail closed until their authoritative
     * department/project/committee assignment providers are integrated.
     *
     * @return list<string>
     */
    public function visibleFields(
        User $actor,
        Person $person,
        int $tenantId,
        string $purpose,
        string $action = 'view',
        string $scopeType = 'tenant',
        ?string $scopeId = null,
    ): array {
        if (! $this->actorHasTenantMembership($actor, $tenantId)
            || ! $this->personHasTenantAccess($person, $tenantId)
            || ! in_array($action, self::ACTIONS, true)
            || trim($purpose) === ''
            || $scopeType !== 'tenant'
            || (string) ($scopeId ?? $tenantId) !== (string) $tenantId) {
            return [];
        }

        if ($person->user_id !== null && (int) $person->user_id === (int) $actor->getKey()) {
            return $action === 'export' ? [] : self::PROFILE_FIELDS;
        }

        $now = now();
        $grants = PersonProfileAccessGrant::query()
            ->where('tenant_id', $tenantId)
            ->where('person_id', $person->getKey())
            ->where('grantee_user_id', $actor->getKey())
            ->where('purpose', trim($purpose))
            ->where('action', $action)
            ->where('scope_type', 'tenant')
            ->where('scope_id', (string) $tenantId)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->get(['field_key', 'effect']);

        $denied = $grants->where('effect', 'deny')->pluck('field_key')->all();
        $allowed = $grants->where('effect', 'allow')->pluck('field_key')->all();

        return array_values(array_filter(
            self::PROFILE_FIELDS,
            static fn (string $field): bool => in_array($field, $allowed, true) && ! in_array($field, $denied, true),
        ));
    }

    public function canAccessField(
        User $actor,
        Person $person,
        int $tenantId,
        string $field,
        string $action,
        string $purpose,
        string $scopeType = 'tenant',
        ?string $scopeId = null,
    ): bool {
        return in_array($field, self::PROFILE_FIELDS, true)
            && in_array($field, $this->visibleFields($actor, $person, $tenantId, $purpose, $action, $scopeType, $scopeId), true);
    }

    public function grant(
        int $tenantId,
        Person $person,
        User $grantor,
        int $granteeUserId,
        string $field,
        string $action,
        string $purpose,
        string $effect,
        ?Carbon $startsAt,
        ?Carbon $endsAt,
        string $reason,
    ): PersonProfileAccessGrant {
        $this->assertGrantAuthority($tenantId, $grantor);
        $this->assertPersonTenantAccess($person, $tenantId);

        if (! in_array($field, self::PROFILE_FIELDS, true)
            || ! in_array($action, self::ACTIONS, true)
            || ! in_array($effect, ['allow', 'deny'], true)
            || trim($purpose) === ''
            || trim($reason) === ''
            || ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt))) {
            throw new DomainException('The profile access grant is invalid.');
        }

        $grantee = User::query()->whereKey($granteeUserId)->where('is_active', true)->first();
        if ($grantee === null || ! $this->actorHasTenantMembership($grantee, $tenantId)) {
            throw new DomainException('The grantee must be an active member of the same tenant.');
        }

        return PersonProfileAccessGrant::query()->create([
            'tenant_id' => $tenantId,
            'person_id' => $person->getKey(),
            'grantee_user_id' => $granteeUserId,
            'field_key' => $field,
            'action' => $action,
            'purpose' => trim($purpose),
            'scope_type' => 'tenant',
            'scope_id' => (string) $tenantId,
            'effect' => $effect,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'granted_by' => $grantor->getKey(),
            'reason' => trim($reason),
        ]);
    }

    public function revoke(
        int $tenantId,
        Person $person,
        int $grantId,
        User $revoker,
        string $reason,
    ): void {
        $this->assertGrantAuthority($tenantId, $revoker);
        $this->assertPersonTenantAccess($person, $tenantId);
        if (trim($reason) === '') {
            throw new DomainException('A revocation reason is required.');
        }

        $grant = PersonProfileAccessGrant::query()
            ->where('tenant_id', $tenantId)
            ->where('person_id', $person->getKey())
            ->whereKey($grantId)
            ->whereNull('revoked_at')
            ->firstOrFail();

        $grant->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $revoker->getKey(),
            'revocation_reason' => trim($reason),
        ])->save();
    }

    private function assertGrantAuthority(int $tenantId, User $actor): void
    {
        if (! $this->actorHasTenantMembership($actor, $tenantId)) {
            throw new DomainException('An active membership in the validated tenant is required.');
        }

        $direct = $actor->permissions()
            ->where('slug', 'people.profile.grant')
            ->where('scope', 'global')
            ->whereNull('permissions.tenant_id')
            ->where('is_active', true)
            ->exists();

        $viaRole = $actor->roles()
            ->where('tenant_id', $tenantId)
            ->whereHas('permissions', static fn ($query) => $query
                ->where('slug', 'people.profile.grant')
                ->whereIn('scope', ['global', 'tenant'])
                ->whereNull('permissions.tenant_id')
                ->where('is_active', true))
            ->exists();

        if (! $direct && ! $viaRole) {
            throw new DomainException('The tenant-scoped people.profile.grant permission is required.');
        }
    }

    private function actorHasTenantMembership(User $actor, int $tenantId): bool
    {
        if (! $actor->is_active || $actor->trashed()) {
            return false;
        }

        return DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->exists();
    }

    private function personHasTenantAccess(Person $person, int $tenantId): bool
    {
        return $person->status === 'active'
            && ! $person->trashed()
            && DB::table('person_tenant_accesses')
                ->where('person_id', $person->getKey())
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->exists();
    }

    private function assertPersonTenantAccess(Person $person, int $tenantId): void
    {
        if (! $this->personHasTenantAccess($person, $tenantId)) {
            throw new DomainException('The Person is not visible in the validated tenant context.');
        }
    }
}
