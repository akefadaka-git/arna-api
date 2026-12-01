<?php

declare(strict_types=1);

namespace App\Domain\Identity;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Services\PersonIdentityService;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderService;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Throwable;

/**
 * Controlled, insert/link/skip-only importer for authoritative identity records.
 *
 * It never provisions accounts or credentials, grants access, creates share
 * classes, changes holdings, or executes itself from a seeder/command.
 */
final class ProductionIdentityImporter
{
    public function __construct(
        private readonly ProductionIdentityManifest $manifest,
        private readonly PersonIdentityService $identities,
        private readonly ShareholderService $shareholders,
        private readonly SecurityEventService $securityEvents,
    ) {
    }

    /**
     * @param array<mixed> $records
     * @return array{valid: bool, complete: bool, counts: array<string, int>, errors: list<array{source_record_key: string, message: string}>}
     */
    public function import(array $records, User $actor): array
    {
        $validation = $this->manifest->validate($records);
        if (! $validation['valid']) {
            return [
                'valid' => false,
                'complete' => false,
                'counts' => [
                    'inserted' => 0, 'linked' => 0, 'skipped' => 0,
                    'already_applied' => 0, 'rejected' => count($validation['errors']),
                ],
                'errors' => array_map(
                    static fn (string $message): array => ['source_record_key' => '', 'message' => $message],
                    $validation['errors'],
                ),
            ];
        }

        $this->assertImporterSchema();
        $counts = [
            'inserted' => 0,
            'linked' => 0,
            'skipped' => 0,
            'already_applied' => 0,
            'rejected' => 0,
        ];
        $errors = [];

        foreach ($records as $record) {
            try {
                $outcome = $this->processRecord($record, $actor);
                $counts[$outcome]++;
            } catch (Throwable $exception) {
                $counts['rejected']++;
                $errors[] = [
                    'source_record_key' => (string) ($record['source_record_key'] ?? ''),
                    'message' => $this->safeErrorMessage($exception),
                ];
            }
        }

        return [
            'valid' => true,
            'complete' => $counts['rejected'] === 0,
            'counts' => $counts,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function processRecord(array $record, User $actor): string
    {
        return DB::transaction(function () use ($record, $actor): string {
            $tenantId = (int) $record['tenant_id'];
            $sourceReference = (string) $record['source_reference'];
            $sourceKey = (string) $record['source_record_key'];
            $hash = $this->recordHash($record);

            $tenant = Tenant::query()->whereKey($tenantId)->where('is_active', true)->first();
            if ($tenant === null) {
                throw new DomainException('The target tenant is not active or does not exist.');
            }
            $this->assertActorCanManageTenant($tenantId, $actor, $record['disposition'] === 'insert');

            $existingImport = DB::table('production_identity_import_records')
                ->where('tenant_id', $tenantId)
                ->where('source_reference', $sourceReference)
                ->where('source_record_key', $sourceKey)
                ->lockForUpdate()
                ->first();

            if ($existingImport !== null) {
                if (! hash_equals((string) $existingImport->record_hash, $hash)) {
                    throw new DomainException('The source record was previously imported with different content; reconciliation is required.');
                }

                return 'already_applied';
            }

            $personId = null;
            $shareholderId = null;
            $disposition = (string) $record['disposition'];

            if ($disposition === 'skip') {
                $this->logRequiredEvent('identity.import_record_skipped', $tenantId, $actor, [
                    'source_reference' => $sourceReference,
                    'source_record_key' => $sourceKey,
                    'reason' => $record['reason'],
                    'evidence_reference' => $record['evidence_reference'],
                ]);
                $outcome = 'skipped';
            } elseif ($disposition === 'link') {
                $personId = (int) $record['existing_person_id'];
                $shareholderId = (int) $record['existing_shareholder_id'];
                $this->assertIndividualLinkTargets($tenantId, $shareholderId, $personId, (string) $record['shareholder_number']);
                $this->identities->linkShareholder(
                    $tenantId,
                    $shareholderId,
                    $personId,
                    $actor,
                    (string) $record['reason'] . ' | ' . (string) $record['evidence_reference'],
                );
                $this->logRequiredEvent('identity.import_record_linked', $tenantId, $actor, [
                    'source_reference' => $sourceReference,
                    'source_record_key' => $sourceKey,
                    'person_id' => $personId,
                    'shareholder_id' => $shareholderId,
                    'evidence_reference' => $record['evidence_reference'],
                ]);
                $outcome = 'linked';
            } else {
                if ($record['record_type'] === 'individual') {
                    $user = $this->activeTenantUser($tenantId, (int) $record['existing_user_id']);
                    $person = $this->resolvePerson($tenantId, $record, $actor, $user);
                    $personId = (int) $person->getKey();
                } else {
                    $this->activeTenantUser($tenantId, (int) $record['representative_user_id']);
                }

                $shareholder = $this->createShareholder($tenantId, $record);
                $shareholderId = (int) $shareholder->getKey();

                if ($personId !== null) {
                    $this->identities->linkShareholder(
                        $tenantId,
                        $shareholderId,
                        $personId,
                        $actor,
                        (string) $record['reason'] . ' | ' . (string) $record['evidence_reference'],
                    );
                }

                $this->logRequiredEvent('identity.import_record_inserted', $tenantId, $actor, [
                    'source_reference' => $sourceReference,
                    'source_record_key' => $sourceKey,
                    'person_id' => $personId,
                    'shareholder_id' => $shareholderId,
                    'shareholder_number' => $record['shareholder_number'],
                    'evidence_reference' => $record['evidence_reference'],
                ]);
                $outcome = 'inserted';
            }

            DB::table('production_identity_import_records')->insert([
                'tenant_id' => $tenantId,
                'source_reference' => $sourceReference,
                'source_record_key' => $sourceKey,
                'record_hash' => $hash,
                'disposition' => $disposition,
                'person_id' => $personId,
                'shareholder_id' => $shareholderId,
                'processed_by' => $actor->getKey(),
                'evidence_reference' => (string) $record['evidence_reference'],
                'reason' => (string) $record['reason'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $outcome;
        }, 3);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function resolvePerson(int $tenantId, array $record, User $actor, User $user): Person
    {
        if (! empty($record['existing_person_id'])) {
            $person = Person::query()->whereKey((int) $record['existing_person_id'])
                ->where('status', 'active')->firstOrFail();
        } else {
            $person = $this->identities->create($tenantId, $actor, [
                'first_name_am' => $record['first_name_am'] ?? null,
                'father_name_am' => $record['father_name_am'] ?? null,
                'grandfather_name_am' => $record['grandfather_name_am'] ?? null,
                'first_name_en' => $record['first_name_en'] ?? null,
                'father_name_en' => $record['father_name_en'] ?? null,
                'grandfather_name_en' => $record['grandfather_name_en'] ?? null,
            ]);
        }

        if ($person->user_id === null) {
            $person = $this->identities->linkAccount(
                $tenantId,
                (int) $person->getKey(),
                (int) $user->getKey(),
                $actor,
                (string) $record['reason'] . ' | ' . (string) $record['evidence_reference'],
            );
        } elseif ((int) $person->user_id !== (int) $user->getKey()) {
            throw new DomainException('The existing Person is already linked to a different User account.');
        }

        return $person;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function createShareholder(int $tenantId, array $record): Shareholder
    {
        $attributes = [
            'shareholder_type' => $record['record_type'],
            'user_id' => $record['record_type'] === 'individual' ? (int) $record['existing_user_id'] : null,
            'representative_user_id' => $record['record_type'] === 'individual'
                ? null
                : (int) $record['representative_user_id'],
            'is_active' => true,
        ];

        foreach ([
            'first_name_am', 'first_name_en', 'father_name_am', 'father_name_en',
            'grandfather_name_am', 'grandfather_name_en', 'entity_name_am', 'entity_name_en',
        ] as $field) {
            if (isset($record[$field])) {
                $attributes[$field] = $record[$field];
            }
        }

        return $this->shareholders->registerWithStatutoryNumber(
            $attributes,
            $tenantId,
            (string) $record['shareholder_number'],
        );
    }

    private function assertActorCanManageTenant(int $tenantId, User $actor, bool $requiresShareholderCreate): void
    {
        if (! $actor->is_active || ! DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->exists()) {
            throw new DomainException('An active importer account with active membership in the target tenant is required.');
        }

        $directGlobal = $actor->permissions()
            ->where('slug', 'people.manage')
            ->where('scope', 'global')
            ->whereNull('permissions.tenant_id')
            ->where('is_active', true)
            ->exists();

        $tenantRole = $actor->roles()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereHas('permissions', function ($query): void {
                $query->where('slug', 'people.manage')
                    ->whereIn('scope', ['global', 'tenant'])
                    ->whereNull('permissions.tenant_id')
                    ->where('is_active', true);
            })
            ->exists();

        if (! $directGlobal && ! $tenantRole) {
            throw new DomainException('The importer requires the tenant-scoped people.manage permission.');
        }

        if ($requiresShareholderCreate) {
            $canCreateShareholder = $actor->roles()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereHas('permissions', function ($query): void {
                    $query->where('slug', 'shareholder.create')
                        ->where('scope', 'tenant')
                        ->whereNull('permissions.tenant_id')
                        ->where('is_active', true);
                })
                ->exists();

            if (! $canCreateShareholder) {
                throw new DomainException('The importer requires the tenant-scoped shareholder.create permission for new register rows.');
            }
        }
    }

    private function activeTenantUser(int $tenantId, int $userId): User
    {
        $user = User::query()->whereKey($userId)->where('is_active', true)->first();
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();

        if ($user === null || ! $membership) {
            throw new DomainException('The referenced User must be active and have an active membership in the target tenant.');
        }

        return $user;
    }

    private function assertIndividualLinkTargets(int $tenantId, int $shareholderId, int $personId, string $shareholderNumber): void
    {
        $holder = DB::table('shareholders')->where('tenant_id', $tenantId)
            ->where('id', $shareholderId)->where('shareholder_number', $shareholderNumber)->where('shareholder_type', 'individual')
            ->whereNull('deleted_at')->where('is_active', true)->first();

        $person = Person::query()->whereKey($personId)->where('status', 'active')->first();

        if ($holder === null || $person === null) {
            throw new DomainException('The existing active individual shareholder and Person must both exist in the target tenant.');
        }
        if ($person->user_id === null || (int) $person->user_id !== (int) $holder->user_id) {
            throw new DomainException('The existing Person and individual shareholder must reference the same existing User account.');
        }
    }

    private function logRequiredEvent(string $eventType, int $tenantId, User $actor, array $data): void
    {
        $event = $this->securityEvents->log($eventType, array_merge([
            'tenant_id' => $tenantId,
            'user_id' => $actor->getKey(),
            'actor_user_id' => $actor->getKey(),
        ], $data), 'info', 'Controlled production identity import event.');

        if ($event === null) {
            throw new \RuntimeException('Mandatory identity import audit event could not be persisted; the record transaction was rolled back.');
        }
    }

    private function assertImporterSchema(): void
    {
        foreach ([
            'production_identity_import_records',
            'shareholder_number_sequences',
            'shareholder_number_reservations',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new DomainException("Required production identity import schema is missing: {$table}.");
            }
        }
    }

    /**
     * Canonicalize associative arrays so semantically identical JSON objects hash identically.
     *
     * @param array<string, mixed> $record
     */
    private function recordHash(array $record): string
    {
        $canonicalize = function (mixed $value) use (&$canonicalize): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as $key => $child) {
                $value[$key] = $canonicalize($child);
            }
            return $value;
        };

        return hash('sha256', json_encode(
            $canonicalize($record),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    private function safeErrorMessage(Throwable $exception): string
    {
        if ($exception instanceof DomainException) {
            return $exception->getMessage();
        }

        if ($exception instanceof \Illuminate\Validation\ValidationException) {
            return 'The record failed domain validation.';
        }

        if ($exception instanceof \Illuminate\Database\QueryException) {
            return 'The record conflicted with a database constraint or persisted state.';
        }

        return 'The record transaction failed; inspect the correlated server-side exception and audit log.';
    }
}
