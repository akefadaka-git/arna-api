<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use RuntimeException;

final class PlatformIntegrationRegistryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:160'],
            'state' => ['sometimes', 'in:all,draft,active,suspended,retired'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('platform_integrations')->whereNull('deleted_at')
            ->when(($filters['state'] ?? 'all') !== 'all', fn ($q) => $q->where('lifecycle_state', $filters['state']))
            ->when($filters['search'] ?? null, function ($q, string $term): void {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($nested) => $nested->where('integration_key', 'like', $like)
                    ->orWhere('provider_key', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderBy('integration_key');

        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->payload($row));

        return response()->json(['success' => true, 'data' => $page])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'integration_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]+$/', 'unique:platform_integrations,integration_key'],
            'provider_key' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9][a-z0-9._-]+$/'],
            'name' => ['required', 'string', 'max:180'],
            'category' => ['required', 'in:internal_service,external_provider,webhook'],
            'environment' => ['required', 'in:development,staging,production'],
            'endpoint_url' => ['nullable', 'url', 'max:2048'],
            'credential_reference' => ['nullable', 'string', 'max:255', 'regex:/^[a-z][a-z0-9+.-]*:\\/\\/[A-Za-z0-9._\\/-]+$/'],
            'metadata' => ['nullable', 'array'],
        ]);

        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = $data['metadata'] === null ? null : json_encode($data['metadata'], JSON_THROW_ON_ERROR);
        }

        $id = DB::transaction(function () use ($data, $request, $audit): int {
            $id = DB::table('platform_integrations')->insertGetId([
                ...$data,
                'lifecycle_state' => 'draft',
                'health_state' => 'not_observed',
                'evidence_state' => 'registration_only',
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit($audit, $request, 'platform.integration.registered', $id, null, [
                'integration_key' => $data['integration_key'],
                'provider_key' => $data['provider_key'],
                'category' => $data['category'],
                'environment' => $data['environment'],
                'lifecycle_state' => 'draft',
                'credential_reference_present' => !empty($data['credential_reference']),
            ]);

            return $id;
        });

        return response()->json([
            'success' => true,
            'data' => $this->payload((object) DB::table('platform_integrations')->where('id', $id)->first()),
        ], 201);
    }

    public function update(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:180'],
            'category' => ['sometimes', 'in:internal_service,external_provider,webhook'],
            'environment' => ['sometimes', 'in:development,staging,production'],
            'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'credential_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ]);

        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = $data['metadata'] === null ? null : json_encode($data['metadata'], JSON_THROW_ON_ERROR);
        }

        if ($data === []) {
            throw ValidationException::withMessages(['integration' => 'At least one mutable registration field is required.']);
        }

        DB::transaction(function () use ($id, $data, $request, $audit): void {
            $row = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft registrations can be edited.']);
            }

            DB::table('platform_integrations')->where('id', $id)->update([...$data, 'updated_at' => now()]);
            $safeBefore = ['name' => $row->name, 'category' => $row->category, 'environment' => $row->environment, 'endpoint_url' => $row->endpoint_url, 'credential_reference_present' => $row->credential_reference !== null];
            $safeAfter = array_intersect_key($data, array_flip(['name', 'category', 'environment', 'endpoint_url']));
            if (array_key_exists('credential_reference', $data)) {
                $safeAfter['credential_reference_present'] = $data['credential_reference'] !== null;
            }
            $this->audit($audit, $request, 'platform.integration.updated', $id, $safeBefore, $safeAfter);
        });

        return response()->json(['success' => true, 'data' => $this->payload((object) DB::table('platform_integrations')->find($id))]);
    }

    public function approve(Request $request, int $id, AuditService $audit): JsonResponse
    {
        DB::transaction(function () use ($id, $request, $audit): void {
            $row = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft registrations can be approved.']);
            }
            DB::table('platform_integrations')->where('id', $id)->update([
                'lifecycle_state' => 'active', 'approved_by' => $request->user()->id,
                'approved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.integration.approved', $id,
                ['lifecycle_state' => 'draft'], ['lifecycle_state' => 'active', 'approved_by' => $request->user()->id]);
        });

        return response()->json(['success' => true, 'data' => $this->payload((object) DB::table('platform_integrations')->find($id))]);
    }

    public function suspend(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        DB::transaction(function () use ($id, $request, $audit, $data): void {
            $row = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only active registrations can be suspended.']);
            }
            DB::table('platform_integrations')->where('id', $id)->update(['lifecycle_state' => 'suspended', 'updated_at' => now()]);
            $this->audit($audit, $request, 'platform.integration.suspended', $id,
                ['lifecycle_state' => 'active'], ['lifecycle_state' => 'suspended', 'reason' => $data['reason']]);
        });

        return response()->json(['success' => true, 'data' => $this->payload((object) DB::table('platform_integrations')->find($id))]);
    }

    public function retire(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        DB::transaction(function () use ($id, $request, $audit, $data): void {
            $row = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'suspended') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only suspended registrations can be retired.']);
            }
            DB::table('platform_integrations')->where('id', $id)->update(['lifecycle_state' => 'retired', 'updated_at' => now()]);
            $this->audit($audit, $request, 'platform.integration.retired', $id,
                ['lifecycle_state' => 'suspended'], ['lifecycle_state' => 'retired', 'reason' => $data['reason']]);
        });

        return response()->json(['success' => true, 'data' => $this->payload((object) DB::table('platform_integrations')->find($id))]);
    }

    private function payload(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'integration_key' => $row->integration_key,
            'provider_key' => $row->provider_key,
            'adapter_id' => $row->adapter_id === null ? null : (int) $row->adapter_id,
            'name' => $row->name,
            'category' => $row->category,
            'environment' => $row->environment,
            'endpoint_url' => $row->endpoint_url,
            'credential_reference_present' => $row->credential_reference !== null,
            'lifecycle_state' => $row->lifecycle_state,
            'health_state' => $row->health_state,
            'evidence_state' => $row->evidence_state,
            'monitoring_enabled' => (bool) ($row->monitoring_enabled ?? false),
            'monitoring_interval_minutes' => (int) ($row->monitoring_interval_minutes ?? 15),
            'last_health_check_at' => $row->last_health_check_at ?? null,
            'next_health_check_at' => $row->next_health_check_at ?? null,
            'approved_by' => $row->approved_by === null ? null : (int) $row->approved_by,
            'approved_at' => $row->approved_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function audit(AuditService $audit, Request $request, string $action, int $id, ?array $before, array $after): void
    {
        $entry = $audit->log(
            action: $action,
            user: $request->user(),
            tenantId: null,
            resourceType: 'platform_integration',
            resourceId: (string) $id,
            oldValues: $before,
            newValues: $after,
        );
        if ($entry === null) {
            throw new RuntimeException('The platform integration audit record could not be persisted.');
        }
    }
}
