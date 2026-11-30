<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use Symfony\Component\HttpFoundation\StreamedResponse;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;

/**
 * Shareholder proxy authorization lifecycle.
 *
 * All records are tenant-scoped. Identity values are encrypted at rest.
 * Legal deadlines and proxy-count limits are intentionally not inferred:
 * those controls remain configuration/authority decisions until validated
 * against the operative law and corporate instruments.
 */
final class GovernanceProxyAuthorizationController extends Controller
{
    private function tenantId(): int
    {
        $tenantId = (int) (function_exists('arna_tenant_id') ? arna_tenant_id() : 0);
        if ($tenantId < 1) {
            throw new NotFoundHttpException('Tenant context is required.');
        }
        return $tenantId;
    }

    private function assertAppointmentScopeTarget(int $tenantId, ?string $scopeType, int $scopeId, array $activities): void
    {
        if (!in_array($scopeType, ['meeting', 'election'], true) || $scopeId < 1) {
            throw ValidationException::withMessages([
                'appointment_scope_id' => 'A written proxy appointment must identify one specific meeting or election.',
            ]);
        }

        if ($scopeType === 'meeting') {
            $exists = DB::table('governance_meetings')
                ->where('tenant_id', $tenantId)->where('id', $scopeId)
                ->where('meeting_kind', 'general_assembly')->exists();
            if (!$exists) {
                throw ValidationException::withMessages(['appointment_scope_id' => 'The target must be a General Assembly meeting in this tenant.']);
            }
            if (!in_array('attend_meeting', $activities, true) || in_array('vote', $activities, true)) {
                throw ValidationException::withMessages([
                    'permitted_activities' => 'A meeting-scoped appointment must explicitly grant attendance only. Election voting requires a separate election-scoped written appointment.',
                ]);
            }
            return;
        }

        $exists = DB::table('governance_elections')
            ->where('tenant_id', $tenantId)->where('id', $scopeId)->exists();
        if (!$exists) {
            throw ValidationException::withMessages(['appointment_scope_id' => 'The target election was not found in this tenant.']);
        }
        if (!in_array('vote', $activities, true) || in_array('attend_meeting', $activities, true)) {
            throw ValidationException::withMessages([
                'permitted_activities' => 'An election-scoped appointment must explicitly grant voting only. Meeting attendance requires a separate meeting-scoped written appointment.',
            ]);
        }
    }

    private function actorId(): int
    {
        return (int) auth()->id();
    }

    private function authorization(int $tenantId, int $id, bool $lock = false): object
    {
        $query = DB::table('governance_proxy_authorizations')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $record = $query->first();
        if (!$record) {
            throw new NotFoundHttpException('Proxy authorization was not found in this tenant.');
        }
        // The ciphertext is storage-only. Never expose even encrypted identity
        // values through the API; verification uses the submitted evidence.
        unset($record->representative_identity_ciphertext);
        return $record;
    }

    private function event(int $tenantId, int $id, string $type, ?string $from, ?string $to, array $payload = []): void
    {
        DB::table('governance_proxy_events')->insert([
            'tenant_id' => $tenantId,
            'authorization_id' => $id,
            'actor_id' => $this->actorId(),
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
    }

    private function assertTenantRepresentative(?int $representativeUserId, int $tenantId, object $shareholder): void
    {
        if (!$representativeUserId) return;
        if ((int) ($shareholder->user_id ?? 0) === $representativeUserId
            || (int) ($shareholder->representative_user_id ?? 0) === $representativeUserId) {
            throw ValidationException::withMessages(['representative_user_id' => 'The shareholder or current representative cannot appoint themselves as proxy.']);
        }
        $active = DB::table('users')
            ->join('tenant_memberships', 'tenant_memberships.user_id', '=', 'users.id')
            ->where('users.id', $representativeUserId)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->where('tenant_memberships.tenant_id', $tenantId)
            ->where('tenant_memberships.status', TenantMembership::STATUS_ACTIVE)
            ->exists();
        if (!$active) {
            throw ValidationException::withMessages(['representative_user_id' => 'The selected ARNA account is not an active member of this tenant.']);
        }
    }

    private function notifyApplicant(int $tenantId, int $shareholderId, int $authorizationId, string $eventKey, string $titleAm, string $titleEn, string $bodyAm, string $bodyEn): void
    {
        $tenant = Tenant::query()->find($tenantId);
        if (!$tenant) return;
        $shareholder = DB::table('shareholders')->where('tenant_id', $tenantId)->where('id', $shareholderId)
            ->first(['user_id', 'representative_user_id']);
        if (!$shareholder) return;
        $ids = array_values(array_unique(array_filter([
            (int) ($shareholder->user_id ?? 0),
            (int) ($shareholder->representative_user_id ?? 0),
        ])));
        if ($ids === []) return;
        $activeIds = TenantMembership::query()->where('tenant_id', $tenantId)
            ->whereIn('user_id', $ids)->where('status', TenantMembership::STATUS_ACTIVE)->pluck('user_id');
        $recipients = User::query()->whereIn('id', $activeIds)->where('is_active', true)->get();
        if ($recipients->isEmpty()) return;
        try {
            app(NotificationService::class)->publish($tenant, $recipients->all(), [
                'event_key' => $eventKey,
                'category' => 'governance',
                'priority' => 'normal',
                'title' => ['am' => $titleAm, 'en' => $titleEn],
                'body' => ['am' => $bodyAm, 'en' => $bodyEn],
                'action_route_name' => 'portal-my-proxies',
                'resource_ref' => ['type' => 'proxy_authorization', 'id' => $authorizationId],
                'dedupe_key' => $eventKey . ':' . $authorizationId . ':' . now()->format('YmdHis'),
            ]);
        } catch (\Throwable $exception) {
            // The lifecycle event remains authoritative if delivery fails;
            // notification delivery failure is logged, never reported as a
            // failed authorization transition after the transition committed.
            report($exception);
        }
    }

    private function ownedShareholder(int $tenantId, int $shareholderId): object
    {
        $shareholder = DB::table('shareholders')
            ->where('tenant_id', $tenantId)
            ->where('id', $shareholderId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first(['id', 'user_id', 'representative_user_id']);
        if (!$shareholder) {
            throw new NotFoundHttpException('Active shareholder was not found in this tenant.');
        }
        if ((int) ($shareholder->user_id ?? 0) !== $this->actorId()
            && (int) ($shareholder->representative_user_id ?? 0) !== $this->actorId()) {
            abort(403, 'Only the shareholder or their registered representative may manage this authorization.');
        }
        return $shareholder;
    }

    private function isShareholderOwner(int $tenantId, int $shareholderId, int $actorId): bool
    {
        return DB::table('shareholders')->where('tenant_id', $tenantId)->where('id', $shareholderId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($actorId): void {
                $query->where('user_id', $actorId)->orWhere('representative_user_id', $actorId);
            })->exists();
    }

    /**
     * Search active individual shareholders who may be selected as a proxy.
     * The response is intentionally minimal and tenant-scoped; KYC,
     * contact details and holdings are not exposed by this lookup.
     */
    public function searchRepresentativeShareholders(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:100']]);
        $tenantId = $this->tenantId();
        $actorId = $this->actorId();

        $canCreateOwnProxy = DB::table('shareholders')
            ->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')
            ->where(function ($query) use ($actorId): void {
                $query->where('user_id', $actorId)->orWhere('representative_user_id', $actorId);
            })->exists();
        if (!$canCreateOwnProxy) {
            abort(403, 'Only an active shareholder or their registered representative may search proxy representatives.');
        }

        $term = trim($data['search']);
        $rows = DB::table('shareholders')
            ->where('tenant_id', $tenantId)
            ->where('shareholder_type', 'individual')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($term): void {
                foreach ([
                    'shareholder_number', 'first_name_am', 'first_name_en',
                    'father_name_am', 'father_name_en',
                    'grandfather_name_am', 'grandfather_name_en',
                ] as $column) {
                    $query->orWhere($column, 'like', '%' . $term . '%');
                }
            })
            ->orderBy('first_name_am')->orderBy('first_name_en')->orderBy('id')
            ->limit(10)
            ->get([
                'id', 'shareholder_number', 'shareholder_type',
                'first_name_am', 'first_name_en', 'father_name_am', 'father_name_en',
                'grandfather_name_am', 'grandfather_name_en', 'user_id',
            ])
            ->map(static function ($row): array {
                $join = static fn (array $parts): string => implode(' ', array_filter(
                    $parts,
                    static fn ($part): bool => is_string($part) && trim($part) !== ''
                ));
                return [
                    'id' => (int) $row->id,
                    'shareholder_number' => $row->shareholder_number,
                    'shareholder_type' => $row->shareholder_type,
                    'name_am' => $join([$row->first_name_am, $row->father_name_am, $row->grandfather_name_am]),
                    'name_en' => $join([$row->first_name_en, $row->father_name_en, $row->grandfather_name_en]),
                ];
            })
            ->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    private function resolveRepresentativeShareholder(int $tenantId, int $representativeShareholderId, int $principalShareholderId): object
    {
        if ($representativeShareholderId === $principalShareholderId) {
            throw ValidationException::withMessages(['representative_shareholder_id' => 'A shareholder cannot appoint themselves as their own proxy.']);
        }

        $representative = DB::table('shareholders')
            ->where('tenant_id', $tenantId)
            ->where('id', $representativeShareholderId)
            ->where('shareholder_type', 'individual')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first([
                'id', 'shareholder_number', 'user_id',
                'first_name_am', 'first_name_en', 'father_name_am', 'father_name_en',
                'grandfather_name_am', 'grandfather_name_en',
            ]);

        if (!$representative) {
            throw ValidationException::withMessages(['representative_shareholder_id' => 'Select an active individual shareholder from this tenant.']);
        }

        return $representative;
    }

    private function representativeNamesFromShareholder(object $representative): array
    {
        $join = static fn (array $parts): string => implode(' ', array_filter(
            $parts,
            static fn ($part): bool => is_string($part) && trim($part) !== ''
        ));
        return [
            $join([$representative->first_name_am, $representative->father_name_am, $representative->grandfather_name_am]),
            $join([$representative->first_name_en, $representative->father_name_en, $representative->grandfather_name_en]),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $query = DB::table('governance_proxy_authorizations')
            ->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->orderByDesc('created_at');
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('shareholder_id')) {
            $query->where('shareholder_id', (int) $request->input('shareholder_id'));
        }
        $rows = $query->limit(100)->get();
        $rows->each(function ($row) use ($tenantId): void {
            unset($row->representative_identity_ciphertext);
            $row->entitlement_claims = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('proxy_authorization_id', $row->id)
                ->orderByDesc('id')->get();
        });
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function mine(): JsonResponse
    {
        $tenantId = $this->tenantId();
        $actor = $this->actorId();
        $shareholderIds = DB::table('shareholders')->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($actor): void {
                $query->where('user_id', $actor)->orWhere('representative_user_id', $actor);
            })->pluck('id');
        $rows = DB::table('governance_proxy_authorizations')->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')->whereIn('shareholder_id', $shareholderIds)
            ->orderByDesc('created_at')->limit(100)->get();
        $rows->each(function ($row) use ($tenantId): void {
            unset($row->representative_identity_ciphertext);
            $row->entitlement_claims = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('proxy_authorization_id', $row->id)
                ->orderByDesc('id')->get();
        });
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function show(Request $request, int $authorization): JsonResponse
    {
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization);
        if (!$this->isShareholderOwner($tenantId, (int) $record->shareholder_id, $this->actorId())) {
            app(AuthorizationService::class)->requirePermission('governance.proxy.view', $request->user(), $tenantId);
        }
        $record->documents = DB::table('governance_proxy_documents')
            ->leftJoin('files', function ($join): void {
                $join->on('files.id', '=', 'governance_proxy_documents.file_id')
                    ->on('files.tenant_id', '=', 'governance_proxy_documents.tenant_id');
            })
            ->where('governance_proxy_documents.tenant_id', $tenantId)
            ->where('governance_proxy_documents.authorization_id', $authorization)
            ->orderBy('governance_proxy_documents.id')
            ->get([
                'governance_proxy_documents.*',
                'files.original_name',
                'files.mime_type',
                'files.size',
            ]);
        $record->events = DB::table('governance_proxy_events')
            ->where('tenant_id', $tenantId)->where('authorization_id', $authorization)->orderBy('id')->get();
        $record->entitlement_claims = DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenantId)->where('proxy_authorization_id', $authorization)
            ->orderByDesc('id')->get()
            ->map(function ($claim) use ($tenantId) {
                $claim->events = DB::table('governance_election_entitlement_claim_events')
                    ->where('tenant_id', $tenantId)->where('claim_id', $claim->id)
                    ->orderBy('id')->get();
                return $claim;
            });
        return response()->json(['success' => true, 'data' => $record]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shareholder_id' => ['required', 'integer', 'min:1'],
            'representative_shareholder_id' => ['nullable', 'integer', 'min:1'],
            'representative_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'representative_name_am' => ['nullable', 'string', 'max:190'],
            'representative_name_en' => ['nullable', 'string', 'max:190'],
            'representative_identity_number' => ['nullable', 'string', 'max:100'],
            'representative_contact' => ['nullable', 'string', 'max:100'],
            'authority_scope' => ['required', 'in:general,limited'],
            'appointment_scope_type' => ['required', 'in:meeting,election'],
            'appointment_scope_id' => ['required', 'integer', 'min:1'],
            'permitted_activities' => ['required', 'array', 'min:1', 'max:2'],
            'permitted_activities.*' => ['required', 'string', 'in:attend_meeting,vote'],
            'restrictions' => ['nullable', 'string', 'max:4000'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ]);
        $tenantId = $this->tenantId();
        $this->assertAppointmentScopeTarget($tenantId, $data['appointment_scope_type'], (int) $data['appointment_scope_id'], $data['permitted_activities']);
        $shareholder = $this->ownedShareholder($tenantId, (int) $data['shareholder_id']);
        $representativeShareholder = !empty($data['representative_shareholder_id'])
            ? $this->resolveRepresentativeShareholder($tenantId, (int) $data['representative_shareholder_id'], (int) $data['shareholder_id'])
            : null;
        if ($representativeShareholder && !empty($data['representative_user_id'])
            && (int) $data['representative_user_id'] !== (int) ($representativeShareholder->user_id ?? 0)) {
            throw ValidationException::withMessages(['representative_user_id' => 'The ARNA account must belong to the selected shareholder representative.']);
        }
        $representativeUserId = $representativeShareholder
            ? (($representativeShareholder->user_id && DB::table('users')->where('id', $representativeShareholder->user_id)->where('is_active', true)->whereNull('deleted_at')->exists()
                && DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $representativeShareholder->user_id)->where('status', TenantMembership::STATUS_ACTIVE)->exists())
                ? (int) $representativeShareholder->user_id : null)
            : (isset($data['representative_user_id']) ? (int) $data['representative_user_id'] : null);
        $this->assertTenantRepresentative($representativeUserId, $tenantId, $shareholder);
        [$representativeNameAm, $representativeNameEn] = $representativeShareholder
            ? $this->representativeNamesFromShareholder($representativeShareholder)
            : [$data['representative_name_am'] ?? null, $data['representative_name_en'] ?? null];
        if (!$representativeUserId
            && !$representativeShareholder
            && trim((string) ($data['representative_name_am'] ?? '')) === ''
            && trim((string) ($data['representative_name_en'] ?? '')) === '') {
            throw ValidationException::withMessages(['representative_name_am' => 'Provide a representative account or legal name.']);
        }
        if ($data['authority_scope'] === 'limited' && empty($data['permitted_activities'])) {
            throw ValidationException::withMessages(['permitted_activities' => 'Limited authority must specify at least one permitted activity.']);
        }
        $reference = 'PX-' . strtoupper(bin2hex(random_bytes(6)));
        $id = DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenantId,
            'shareholder_id' => $data['shareholder_id'],
            'representative_shareholder_id' => $representativeShareholder ? (int) $representativeShareholder->id : null,
            'representative_user_id' => $representativeUserId,
            'representative_name_am' => $representativeNameAm,
            'representative_name_en' => $representativeNameEn,
            'representative_identity_ciphertext' => !empty($data['representative_identity_number'])
                ? Crypt::encryptString($data['representative_identity_number']) : null,
            'representative_contact' => $data['representative_contact'] ?? null,
            'reference_code' => $reference,
            'authority_scope' => $data['authority_scope'],
            'appointment_scope_type' => $data['appointment_scope_type'],
            'appointment_scope_id' => (int) $data['appointment_scope_id'],
            'permitted_activities' => isset($data['permitted_activities']) ? json_encode(array_values(array_unique($data['permitted_activities'])), JSON_THROW_ON_ERROR) : null,
            'restrictions' => $data['restrictions'] ?? null,
            'effective_from' => $data['effective_from'],
            'effective_until' => $data['effective_until'] ?? null,
            'status' => 'draft',
            'submitted_by' => $this->actorId(),
            'created_by' => $this->actorId(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->event($tenantId, $id, 'created', null, 'draft', ['reference_code' => $reference]);
        $this->notifyApplicant($tenantId, (int) $data['shareholder_id'], $id, 'governance.proxy.created', 'ረቂቅ ውክልና ተፈጥሯል', 'Proxy draft created', 'የውክልና ማመልከቻዎ ተፈጥሯል።', 'Your proxy authorization draft was created.');
        return response()->json(['success' => true, 'data' => $this->authorization($tenantId, $id)], 201);
    }

    public function update(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate([
            'representative_shareholder_id' => ['nullable', 'integer', 'min:1'],
            'representative_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'representative_name_am' => ['nullable', 'string', 'max:190'],
            'representative_name_en' => ['nullable', 'string', 'max:190'],
            'representative_identity_number' => ['nullable', 'string', 'max:100'],
            'representative_contact' => ['nullable', 'string', 'max:100'],
            'authority_scope' => ['sometimes', 'in:general,limited'],
            'appointment_scope_type' => ['sometimes', 'required', 'in:meeting,election'],
            'appointment_scope_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'permitted_activities' => ['sometimes', 'required', 'array', 'min:1', 'max:2'],
            'permitted_activities.*' => ['required', 'string', 'in:attend_meeting,vote'],
            'restrictions' => ['nullable', 'string', 'max:4000'],
            'effective_from' => ['sometimes', 'date'],
            'effective_until' => ['nullable', 'date'],
        ]);
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization);
        $shareholder = $this->ownedShareholder($tenantId, (int) $record->shareholder_id);
        $representativeShareholderId = array_key_exists('representative_shareholder_id', $data)
            ? ($data['representative_shareholder_id'] === null ? null : (int) $data['representative_shareholder_id'])
            : ($record->representative_shareholder_id === null ? null : (int) $record->representative_shareholder_id);
        $representativeShareholder = $representativeShareholderId
            ? $this->resolveRepresentativeShareholder($tenantId, $representativeShareholderId, (int) $record->shareholder_id)
            : null;
        if ($representativeShareholder && !empty($data['representative_user_id'])
            && (int) $data['representative_user_id'] !== (int) ($representativeShareholder->user_id ?? 0)) {
            throw ValidationException::withMessages(['representative_user_id' => 'The ARNA account must belong to the selected shareholder representative.']);
        }
        $representativeUserId = $representativeShareholder
            ? (($representativeShareholder->user_id && DB::table('users')->where('id', $representativeShareholder->user_id)->where('is_active', true)->whereNull('deleted_at')->exists()
                && DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $representativeShareholder->user_id)->where('status', TenantMembership::STATUS_ACTIVE)->exists())
                ? (int) $representativeShareholder->user_id : null)
            : (array_key_exists('representative_user_id', $data) ? ($data['representative_user_id'] === null ? null : (int) $data['representative_user_id']) : ($record->representative_user_id === null ? null : (int) $record->representative_user_id));
        $this->assertTenantRepresentative($representativeUserId, $tenantId, $shareholder);
        if ($record->status !== 'draft' && $record->status !== 'correction_requested') {
            throw new ConflictHttpException('Only draft or correction-requested authorizations may be edited.');
        }
        $effectiveFrom = $data['effective_from'] ?? $record->effective_from;
        $effectiveUntil = array_key_exists('effective_until', $data) ? $data['effective_until'] : $record->effective_until;
        if ($effectiveUntil !== null && $effectiveUntil < $effectiveFrom) {
            throw ValidationException::withMessages(['effective_until' => 'Expiry must not precede the effective date.']);
        }
        $updates = [];
        foreach (['representative_user_id','representative_shareholder_id','representative_name_am','representative_name_en','representative_contact','authority_scope','appointment_scope_type','appointment_scope_id','restrictions','effective_from','effective_until'] as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }
        if ($representativeShareholder) {
            [$nameAm, $nameEn] = $this->representativeNamesFromShareholder($representativeShareholder);
            $updates['representative_shareholder_id'] = (int) $representativeShareholder->id;
            $updates['representative_user_id'] = $representativeUserId;
            $updates['representative_name_am'] = $nameAm;
            $updates['representative_name_en'] = $nameEn;
        } elseif (array_key_exists('representative_shareholder_id', $data)) {
            $updates['representative_shareholder_id'] = null;
            if (!array_key_exists('representative_user_id', $data)) $updates['representative_user_id'] = null;
        }
        if (array_key_exists('representative_identity_number', $data)) {
            $updates['representative_identity_ciphertext'] = $data['representative_identity_number'] !== null
                ? Crypt::encryptString($data['representative_identity_number']) : null;
        }
        if (array_key_exists('permitted_activities', $data)) {
            $updates['permitted_activities'] = json_encode(array_values(array_unique($data['permitted_activities'] ?? [])), JSON_THROW_ON_ERROR);
        }
        $activities = array_key_exists('permitted_activities', $data)
            ? ($data['permitted_activities'] ?? [])
            : (is_array($record->permitted_activities)
                ? $record->permitted_activities
                : (json_decode((string) $record->permitted_activities, true) ?: []));
        if ($activities === []) {
            throw ValidationException::withMessages(['permitted_activities' => 'Every proxy appointment must explicitly identify its permitted activities.']);
        }
        $scopeType = $data['appointment_scope_type'] ?? $record->appointment_scope_type;
        $scopeId = (int) ($data['appointment_scope_id'] ?? $record->appointment_scope_id ?? 0);
        $this->assertAppointmentScopeTarget($tenantId, $scopeType, $scopeId, $activities);
        $updates['status'] = 'draft';
        $updates['updated_at'] = now();
        DB::table('governance_proxy_authorizations')->where('tenant_id', $tenantId)->where('id', $authorization)->update($updates);
        $this->event($tenantId, $authorization, 'updated', $record->status, 'draft');
        return response()->json(['success' => true, 'data' => $this->authorization($tenantId, $authorization)]);
    }

    public function attachDocument(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate([
            'file_id' => ['required', 'integer', 'min:1'],
            'document_type' => ['required', 'in:signed_instrument,representative_identity,shareholder_identity,supporting'],
        ]);
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization);
        $this->ownedShareholder($tenantId, (int) $record->shareholder_id);
        if (!in_array($record->status, ['draft', 'correction_requested'], true)) {
            throw new ConflictHttpException('Documents can only be attached while drafting or correcting an authorization.');
        }
        $file = DB::table('files')->where('tenant_id', $tenantId)->where('id', $data['file_id'])
            ->whereNull('deleted_at')->first(['id', 'user_id', 'mime_type', 'is_public', 'status']);
        if (!$file) throw new NotFoundHttpException('Uploaded file was not found in this tenant.');
        if ((int) $file->user_id !== $this->actorId()) {
            abort(403, 'Only the authenticated applicant may attach files they uploaded.');
        }
        if ((bool) $file->is_public || !in_array(strtolower((string) $file->mime_type), ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw ValidationException::withMessages(['file_id' => 'Proxy evidence must be a private PDF, JPEG or PNG file.']);
        }
        if (($file->status ?? 'published') === 'archived') {
            throw ValidationException::withMessages(['file_id' => 'Archived files cannot be attached as proxy evidence.']);
        }
        $id = DB::table('governance_proxy_documents')->insertGetId([
            'tenant_id' => $tenantId, 'authorization_id' => $authorization, 'file_id' => $data['file_id'],
            'document_type' => $data['document_type'], 'verification_status' => 'pending',
            'uploaded_by' => $this->actorId(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->event($tenantId, $authorization, 'document.attached', $record->status, $record->status, ['document_id' => $id, 'document_type' => $data['document_type']]);
        return response()->json(['success' => true, 'data' => DB::table('governance_proxy_documents')->where('id', $id)->first()], 201);
    }

    /**
     * Download private evidence only through its owning proxy authorization.
     * Applicants may retrieve their own evidence; governance viewers may
     * retrieve evidence only within the active tenant. No public URL is issued.
     */
    public function downloadDocument(Request $request, int $authorization, int $document): StreamedResponse
    {
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization);
        $actorId = $this->actorId();
        if (!$this->isShareholderOwner($tenantId, (int) $record->shareholder_id, $this->actorId())) {
            app(AuthorizationService::class)->requirePermission('governance.proxy.view', $request->user(), $tenantId);
        }
        $evidence = DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)
            ->where('authorization_id', $authorization)->where('id', $document)->first(['file_id']);
        if (!$evidence) throw new NotFoundHttpException('Proxy evidence document was not found.');
        $file = File::query()->where('tenant_id', $tenantId)->whereKey($evidence->file_id)
            ->where('is_public', false)->where('status', 'published')->first();
        if (!$file) throw new NotFoundHttpException('Private proxy evidence is unavailable.');
        $this->event($tenantId, $authorization, 'document.downloaded', $record->status, $record->status, [
            'document_id' => $document, 'file_id' => (int) $file->id, 'actor_id' => $actorId,
        ]);
        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
    public function removeDocument(int $authorization, int $document): JsonResponse
    {
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization);
        $this->ownedShareholder($tenantId, (int) $record->shareholder_id);
        if (!in_array($record->status, ['draft', 'correction_requested'], true)) {
            throw new ConflictHttpException('Evidence can only be removed while drafting or correcting an authorization.');
        }
        $deleted = DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)
            ->where('authorization_id', $authorization)->where('id', $document)->delete();
        if (!$deleted) throw new NotFoundHttpException('Proxy evidence document was not found.');
        $this->event($tenantId, $authorization, 'document.removed', $record->status, $record->status, ['document_id' => $document]);
        return response()->json(['success' => true, 'data' => ['removed' => true]]);
    }

    public function submit(int $authorization): JsonResponse
    {
        $tenantId = $this->tenantId();
        $record = $this->authorization($tenantId, $authorization, true);
        $this->ownedShareholder($tenantId, (int) $record->shareholder_id);
        if (!in_array($record->status, ['draft', 'correction_requested'], true)) {
            throw new ConflictHttpException('Only a draft or corrected authorization may be submitted.');
        }
        $documents = DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)->where('authorization_id', $authorization)->get();
        foreach (['signed_instrument', 'representative_identity'] as $required) {
            if (!$documents->contains('document_type', $required)) {
                throw ValidationException::withMessages(['documents' => 'A signed instrument and representative identity document are required before submission.']);
            }
        }
        DB::table('governance_proxy_authorizations')->where('tenant_id', $tenantId)->where('id', $authorization)->update([
            'status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => $this->actorId(), 'updated_at' => now(),
            'identity_verification_status' => 'pending', 'identity_verified_by' => null, 'identity_verified_at' => null,
            'document_verification_status' => 'pending', 'document_verified_by' => null, 'document_verified_at' => null,
            'reviewed_by' => null, 'reviewed_at' => null, 'decision_reason' => null,
        ]);
        DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)->where('authorization_id', $authorization)
            ->update(['verification_status' => 'pending', 'verified_by' => null, 'verified_at' => null, 'verification_note' => null, 'updated_at' => now()]);
        $this->event($tenantId, $authorization, 'submitted', $record->status, 'submitted');
        $this->notifyApplicant($tenantId, (int) $record->shareholder_id, $authorization, 'governance.proxy.submitted', 'ውክልና ተልኳል', 'Proxy submitted', 'ውክልናዎ ለማንነትና ሰነድ ማረጋገጫ ተልኳል።', 'Your proxy authorization was submitted for independent verification.');
        return response()->json(['success' => true, 'data' => $this->authorization($tenantId, $authorization)]);
    }

    public function verifyIdentity(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:verified,failed'], 'note' => ['nullable', 'string', 'max:2000']]);
        return $this->verifyStage($request, $authorization, 'identity', $data);
    }

    public function verifyDocuments(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate([
            'document_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:verified,failed'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $tenantId = $this->tenantId();
        app(AuthorizationService::class)->requirePermission('governance.proxy.verify_document', $request->user(), $tenantId);

        $result = DB::transaction(function () use ($tenantId, $authorization, $data): object {
            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->status !== 'submitted') {
                throw new ConflictHttpException('Only submitted authorizations may be verified.');
            }
            if ((int) $record->submitted_by === $this->actorId()
                || (int) ($record->identity_verified_by ?? 0) === $this->actorId()) {
                throw new ConflictHttpException('The document verifier must be independent of the submitter and identity verifier.');
            }

            $document = DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)
                ->where('authorization_id', $authorization)->where('id', $data['document_id'])
                ->lockForUpdate()->first();
            if (!$document) {
                throw new NotFoundHttpException('Proxy evidence document was not found.');
            }

            DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)->where('id', $document->id)->update([
                'verification_status' => $data['decision'],
                'verified_by' => $this->actorId(),
                'verified_at' => now(),
                'verification_note' => $data['note'] ?? null,
                'updated_at' => now(),
            ]);

            $documents = DB::table('governance_proxy_documents')->where('tenant_id', $tenantId)
                ->where('authorization_id', $authorization)->get(['verification_status']);
            $allVerified = $documents->isNotEmpty() && $documents->every(fn ($item): bool => $item->verification_status === 'verified');
            $anyFailed = $documents->contains('verification_status', 'failed');
            $parentStatus = $allVerified ? 'verified' : ($anyFailed ? 'failed' : 'pending');

            DB::table('governance_proxy_authorizations')->where('tenant_id', $tenantId)->where('id', $authorization)->update([
                'document_verification_status' => $parentStatus,
                'document_verified_by' => $parentStatus === 'pending' ? null : $this->actorId(),
                'document_verified_at' => $parentStatus === 'pending' ? null : now(),
                'updated_at' => now(),
            ]);

            $this->event($tenantId, $authorization, 'document.verification', $record->status, $record->status, [
                'document_id' => (int) $document->id,
                'decision' => $data['decision'],
                'note' => $data['note'] ?? null,
                'aggregate_status' => $parentStatus,
            ]);

            return $this->authorization($tenantId, $authorization);
        }, 3);

        $this->notifyApplicant(
            $tenantId,
            (int) $result->shareholder_id,
            $authorization,
            'governance.proxy.document.verification',
            'የሰነድ ማረጋገጫ ተዘምኗል',
            'Proxy document verification updated',
            $data['note'] ?? 'የሰነድ ሁኔታ ተዘምኗል።',
            $data['note'] ?? 'A proxy evidence document status was updated.'
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function verifyStage(Request $request, int $authorization, string $stage, array $data): JsonResponse
    {
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($tenantId, $authorization, $stage, $data): object {
            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->status !== 'submitted') {
                throw new ConflictHttpException('Only submitted authorizations may be verified.');
            }
            if ((int) $record->submitted_by === $this->actorId()) {
                throw new ConflictHttpException('The submitter cannot verify their own authorization.');
            }

            $otherVerifier = $stage === 'identity' ? $record->document_verified_by : $record->identity_verified_by;
            if ($otherVerifier && (int) $otherVerifier === $this->actorId()) {
                throw new ConflictHttpException('Identity and document verification must be performed by different people.');
            }

            $statusColumn = $stage . '_verification_status';
            $actorColumn = $stage . '_verified_by';
            $timeColumn = $stage . '_verified_at';
            $updated = DB::table('governance_proxy_authorizations')
                ->where('tenant_id', $tenantId)->where('id', $authorization)
                ->where('status', 'submitted')
                ->update([
                    $statusColumn => $data['decision'],
                    $actorColumn => $this->actorId(),
                    $timeColumn => now(),
                    'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The proxy authorization changed concurrently; reload before verifying.');
            }

            $this->event($tenantId, $authorization, $stage . '.verification', $record->status, $record->status, [
                'decision' => $data['decision'],
                'note' => $data['note'] ?? null,
            ]);

            return $this->authorization($tenantId, $authorization);
        }, 3);

        $this->notifyApplicant(
            $tenantId,
            (int) $result->shareholder_id,
            $authorization,
            'governance.proxy.' . $stage . '.verification',
            $data['decision'] === 'verified' ? 'ማረጋገጫ ተጠናቋል' : 'የማረጋገጫ ችግር ተገኝቷል',
            $stage === 'identity' ? 'Identity verification updated' : 'Document verification updated',
            $data['note'] ?? 'የማረጋገጫ ሁኔታ ተቀይሯል።',
            $data['note'] ?? 'A verification status was updated.'
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function review(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:correction_requested,reviewed'], 'reason' => ['required', 'string', 'max:2000']]);
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($tenantId, $authorization, $data): object {
            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->status !== 'submitted') {
                throw new ConflictHttpException('Only submitted authorizations may enter review.');
            }
            if ((int) $record->submitted_by === $this->actorId()
                || (int) ($record->identity_verified_by ?? 0) === $this->actorId()
                || (int) ($record->document_verified_by ?? 0) === $this->actorId()) {
                throw new ConflictHttpException('The reviewer must be independent of the submitter and both verifiers.');
            }
            if ($data['decision'] === 'reviewed'
                && ($record->identity_verification_status !== 'verified' || $record->document_verification_status !== 'verified')) {
                throw new ConflictHttpException('Identity and document verification must both pass before review completion.');
            }

            $next = $data['decision'];
            $updated = DB::table('governance_proxy_authorizations')
                ->where('tenant_id', $tenantId)->where('id', $authorization)
                ->where('status', 'submitted')
                ->update([
                    'status' => $next,
                    'reviewed_by' => $this->actorId(),
                    'reviewed_at' => now(),
                    'decision_reason' => $data['reason'],
                    'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The proxy authorization changed concurrently; reload before reviewing.');
            }

            $this->event($tenantId, $authorization, 'review.' . $next, $record->status, $next, ['reason' => $data['reason']]);
            return $this->authorization($tenantId, $authorization);
        }, 3);

        $this->notifyApplicant(
            $tenantId,
            (int) $result->shareholder_id,
            $authorization,
            'governance.proxy.review.' . $data['decision'],
            $data['decision'] === 'correction_requested' ? 'ማስተካከያ ያስፈልጋል' : 'የውክልና ግምገማ ተጠናቋል',
            $data['decision'] === 'correction_requested' ? 'Proxy correction requested' : 'Proxy review completed',
            $data['reason'],
            $data['reason']
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function approve(Request $request, int $authorization): JsonResponse
    {
        $request->merge(['decision' => 'approved']);
        return $this->decide($request, $authorization);
    }

    public function reject(Request $request, int $authorization): JsonResponse
    {
        $request->merge(['decision' => 'rejected']);
        return $this->decide($request, $authorization);
    }

    public function decide(Request $request, int $authorization): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected'], 'reason' => ['required', 'string', 'max:2000']]);
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($tenantId, $authorization, $data): object {
            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->status !== 'reviewed') {
                throw new ConflictHttpException('Only independently reviewed authorizations may be decided.');
            }
            if ((int) $record->submitted_by === $this->actorId()
                || (int) ($record->identity_verified_by ?? 0) === $this->actorId()
                || (int) ($record->document_verified_by ?? 0) === $this->actorId()
                || (int) ($record->reviewed_by ?? 0) === $this->actorId()) {
                throw new ConflictHttpException('The approver must be independent of the submitter, verifiers and reviewer.');
            }

            $next = $data['decision'];
            $updated = DB::table('governance_proxy_authorizations')
                ->where('tenant_id', $tenantId)->where('id', $authorization)
                ->where('status', 'reviewed')
                ->update(['status' => $next, 'decision_reason' => $data['reason'], 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The proxy authorization changed concurrently; reload before deciding.');
            }

            $this->event($tenantId, $authorization, 'decision.' . $next, $record->status, $next, ['reason' => $data['reason']]);
            return $this->authorization($tenantId, $authorization);
        }, 3);

        $this->notifyApplicant(
            $tenantId,
            (int) $result->shareholder_id,
            $authorization,
            'governance.proxy.' . $data['decision'],
            $data['decision'] === 'approved' ? 'ውክልና ጸድቋል' : 'ውክልና ውድቅ ተደርጓል',
            $data['decision'] === 'approved' ? 'Proxy approved' : 'Proxy rejected',
            $data['reason'],
            $data['reason']
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function suspend(Request $request, int $authorization): JsonResponse
    {
        return $this->changeActiveState($request, $authorization, 'suspended', 'suspend');
    }

    public function revoke(Request $request, int $authorization): JsonResponse
    {
        return $this->changeActiveState($request, $authorization, 'revoked', 'revoke');
    }

    private function changeActiveState(Request $request, int $authorization, string $next, string $event): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($tenantId, $authorization, $next, $event, $data): object {
            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->status !== 'approved' && !($next === 'revoked' && $record->status === 'suspended')) {
                throw new ConflictHttpException('Only an approved authorization, or suspended authorization for revocation, may be changed.');
            }
            $updated = DB::table('governance_proxy_authorizations')
                ->where('tenant_id', $tenantId)->where('id', $authorization)
                ->whereIn('status', $next === 'revoked' ? ['approved', 'suspended'] : ['approved'])
                ->update([
                    'status' => $next, 'decision_reason' => $data['reason'], 'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The proxy authorization changed concurrently; reload before changing its active state.');
            }
            DB::table('governance_meeting_proxies')->where('tenant_id', $tenantId)->where('authorization_id', $authorization)
                ->whereIn('status', ['submitted', 'approved', 'suspended'])
                ->update(['status' => $next, 'updated_at' => now()]);

            $revokedEntitlements = 0;
            if (in_array($next, ['suspended', 'revoked'], true)) {
                $revokedEntitlements = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionProxyEntitlementService::class)
                    ->revokeUnusedProxyEntitlements($tenantId, $authorization, $this->actorId(), $data['reason']);
            }

            $this->event($tenantId, $authorization, $event, $record->status, $next, [
                'reason' => $data['reason'],
                'unused_election_entitlements_revoked' => $revokedEntitlements,
            ]);
            return $this->authorization($tenantId, $authorization);
        }, 3);

        $this->notifyApplicant($tenantId, (int) $result->shareholder_id, $authorization, 'governance.proxy.' . $event, $next === 'suspended' ? 'ውክልና ታግዷል' : 'ውክልና ተሰርዟል', $next === 'suspended' ? 'Proxy suspended' : 'Proxy revoked', $data['reason'], $data['reason']);
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function assignMeeting(Request $request, int $meeting, int $authorization): JsonResponse
    {
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($tenantId, $meeting, $authorization): array {
            $meetingRecord = DB::table('governance_meetings')
                ->where('tenant_id', $tenantId)->where('id', $meeting)->lockForUpdate()->first();
            if (!$meetingRecord) throw new NotFoundHttpException('Meeting was not found in this tenant.');
            if ($meetingRecord->meeting_kind !== 'general_assembly' || $meetingRecord->status !== 'scheduled') {
                throw ValidationException::withMessages(['meeting' => 'Shareholder proxy authorizations may only be assigned to scheduled General Assembly meetings.']);
            }

            $record = $this->authorization($tenantId, $authorization, true);
            if ($record->appointment_scope_type !== 'meeting' || (int) $record->appointment_scope_id !== $meeting) {
                throw new ConflictHttpException('The written proxy appointment does not identify this General Assembly meeting.');
            }
            $meetingDate = CarbonImmutable::parse($meetingRecord->starts_at)->startOfDay();
            if ($record->status !== 'approved'
                || CarbonImmutable::parse($record->effective_from)->startOfDay()->greaterThan($meetingDate)
                || ($record->effective_until && CarbonImmutable::parse($record->effective_until)->startOfDay()->lessThan($meetingDate))) {
                throw new ConflictHttpException('The authorization is not currently effective and approved.');
            }

            $activities = is_array($record->permitted_activities)
                ? $record->permitted_activities
                : json_decode((string) $record->permitted_activities, true);
            if (!is_array($activities) || !in_array('attend_meeting', $activities, true)) {
                throw new ConflictHttpException('The written proxy appointment does not explicitly authorize meeting attendance.');
            }

            $existing = DB::table('governance_meeting_proxies')
                ->where('tenant_id', $tenantId)->where('meeting_id', $meeting)
                ->where('principal_type', 'shareholder')->where('principal_id', $record->shareholder_id)
                ->lockForUpdate()->first();
            if ($existing) {
                throw new ConflictHttpException('A proxy assignment already exists for this shareholder and meeting.');
            }

            $id = DB::table('governance_meeting_proxies')->insertGetId([
                'tenant_id' => $tenantId, 'meeting_id' => $meeting, 'authorization_id' => $authorization,
                'principal_type' => 'shareholder', 'principal_id' => $record->shareholder_id,
                'proxy_user_id' => $record->representative_user_id,
                'proxy_name_am' => $record->representative_name_am, 'proxy_name_en' => $record->representative_name_en,
                'proxy_reference' => $record->reference_code, 'submitted_by' => $record->submitted_by,
                'submitted_at' => now(), 'deadline_at' => $meetingRecord->starts_at, 'status' => 'approved',
                'instrument_reference' => $record->reference_code, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($tenantId, $authorization, 'meeting.assigned', $record->status, $record->status, [
                'meeting_id' => $meeting, 'meeting_proxy_id' => $id,
            ]);
            return [
                'row' => DB::table('governance_meeting_proxies')->where('tenant_id', $tenantId)->find($id),
                'created' => true,
                'shareholder_id' => (int) $record->shareholder_id,
            ];
        }, 3);

        if ($result['created']) {
            $this->notifyApplicant($tenantId, $result['shareholder_id'], $authorization, 'governance.proxy.meeting_assigned', 'ውክልና ለጉባኤ ተመድቧል', 'Proxy assigned to meeting', 'የተፈቀደው ውክልና ለጠቅላላ ጉባኤ ተመድቧል።', 'Your approved proxy authorization was assigned to the meeting.');
        }
        return response()->json(['success' => true, 'data' => $result['row']], 201);
    }
}
