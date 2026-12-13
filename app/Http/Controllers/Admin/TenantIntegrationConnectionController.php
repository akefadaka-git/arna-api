<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use RuntimeException;

final class TenantIntegrationConnectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $filters = $request->validate([
            'state' => ['sometimes', 'in:all,draft,active,suspended'],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = DB::table('tenant_integration_connections as c')
            ->join('platform_integrations as i', 'i.id', '=', 'c.integration_id')
            ->where('c.tenant_id', $tenantId)->whereNull('c.deleted_at')->whereNull('i.deleted_at')
            ->when(($filters['state'] ?? 'all') !== 'all', fn ($q) => $q->where('c.lifecycle_state', $filters['state']))
            ->when($filters['search'] ?? null, function ($q, string $term): void {
                $like = '%' . addcslashes($term, '%_\\\\') . '%';
                $q->where(fn ($n) => $n->where('c.connection_key', 'like', $like)->orWhere('c.display_name', 'like', $like)
                    ->orWhere('i.name', 'like', $like));
            })
            ->select('c.*', 'i.integration_key', 'i.name as integration_name', 'i.provider_key')
            ->orderBy('c.connection_key')->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->resource($row));

        return $this->ok($page);
    }

    public function show(int $id): JsonResponse
    {
        return $this->ok($this->findResource($id));
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'integration_id' => ['required', 'integer', Rule::exists('platform_integrations', 'id')->where(fn ($q) => $q->where('lifecycle_state', 'active')->whereNull('deleted_at'))],
            'connection_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]+$/'],
            'display_name' => ['required', 'string', 'max:180'],
            'environment' => ['sometimes', 'in:development,staging,production'],
            'endpoint_url' => ['nullable', 'url', 'max:2048'],
            'credential_reference' => ['nullable', 'string', 'max:255', 'regex:/^[a-z][a-z0-9+.-]*:\\/\\/[A-Za-z0-9._\\/-]+$/'],
        ]);

        $id = DB::transaction(function () use ($data, $tenantId, $request, $audit): int {
            $integration = DB::table('platform_integrations')->where('id', $data['integration_id'])
                ->where('lifecycle_state', 'active')->whereNull('deleted_at')->lockForUpdate()->first();
            if ($integration === null) {
                throw ValidationException::withMessages(['integration_id' => 'An active platform integration is required.']);
            }
            $id = (int) DB::table('tenant_integration_connections')->insertGetId([
                'tenant_id' => $tenantId, 'integration_id' => $integration->id,
                'connection_key' => $data['connection_key'], 'display_name' => $data['display_name'],
                'environment' => $data['environment'] ?? 'production', 'endpoint_url' => $data['endpoint_url'] ?? null,
                'credential_reference' => $data['credential_reference'] ?? null, 'lifecycle_state' => 'draft',
                'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_connection.created', $id, null, [
                'integration_id' => (int) $integration->id, 'connection_key' => $data['connection_key'],
                'lifecycle_state' => 'draft', 'credential_reference_present' => ! empty($data['credential_reference']),
            ]);
            return $id;
        });

        return response()->json(['success' => true, 'data' => $this->findResource($id)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:180'],
            'environment' => ['sometimes', 'in:development,staging,production'],
            'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'credential_reference' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[a-z][a-z0-9+.-]*:\\/\\/[A-Za-z0-9._\\/-]+$/'],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['connection' => 'At least one editable field is required.']);
        }
        DB::transaction(function () use ($data, $id, $tenantId, $request, $audit): void {
            $row = DB::table('tenant_integration_connections')->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft tenant connections can be edited.']);
            }
            $changes = [...$data, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            DB::table('tenant_integration_connections')->where('id', $id)->where('tenant_id', $tenantId)->update($changes);
            $safeBefore = ['lifecycle_state' => $row->lifecycle_state];
            $safeAfter = ['lifecycle_state' => 'draft', 'fields_updated' => array_values(array_diff(array_keys($data), ['credential_reference'])),
                'credential_reference_present' => array_key_exists('credential_reference', $data) ? $data['credential_reference'] !== null : $row->credential_reference !== null];
            $this->audit($audit, $request, $tenantId, 'tenant.integration_connection.updated', $id, $safeBefore, $safeAfter);
        });
        return $this->ok($this->findResource($id));
    }

    public function activate(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $tenantId = $this->tenantId();
        DB::transaction(function () use ($id, $tenantId, $request, $audit): void {
            $row = DB::table('tenant_integration_connections')->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft connections can be activated.']);
            }
            $integration = DB::table('platform_integrations')->where('id', $row->integration_id)
                ->where('lifecycle_state', 'active')->whereNull('deleted_at')->lockForUpdate()->first();
            if ($integration === null) {
                throw ValidationException::withMessages(['integration_id' => 'The parent platform integration must remain active before a tenant connection can be activated.']);
            }
            if ($row->credential_reference === null) {
                throw ValidationException::withMessages(['credential_reference' => 'A secret-manager reference is required before activation.']);
            }
            DB::table('tenant_integration_connections')->where('id', $id)->where('tenant_id', $tenantId)
                ->update(['lifecycle_state' => 'active', 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_connection.activated', $id,
                ['lifecycle_state' => 'draft'], ['lifecycle_state' => 'active']);
        });
        return $this->ok($this->findResource($id));
    }

    public function suspend(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $tenantId = $this->tenantId();
        DB::transaction(function () use ($id, $tenantId, $request, $audit, $data): void {
            $row = DB::table('tenant_integration_connections')->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only active connections can be suspended.']);
            }
            DB::table('tenant_integration_connections')->where('id', $id)->where('tenant_id', $tenantId)
                ->update(['lifecycle_state' => 'suspended', 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_connection.suspended', $id,
                ['lifecycle_state' => 'active'], ['lifecycle_state' => 'suspended', 'reason' => $data['reason']]);
        });
        return $this->ok($this->findResource($id));
    }

    private function findResource(int $id): array
    {
        $row = DB::table('tenant_integration_connections as c')
            ->join('platform_integrations as i', 'i.id', '=', 'c.integration_id')
            ->where('c.tenant_id', $this->tenantId())->whereNull('c.deleted_at')->whereNull('i.deleted_at')
            ->where('c.id', $id)->select('c.*', 'i.integration_key', 'i.name as integration_name', 'i.provider_key')->first();
        abort_if($row === null, 404);
        return $this->resource($row);
    }

    private function resource(object $row): array
    {
        return [
            'id' => (int) $row->id, 'tenant_id' => (int) $row->tenant_id,
            'integration_id' => (int) $row->integration_id, 'integration_key' => $row->integration_key,
            'integration_name' => $row->integration_name, 'provider_key' => $row->provider_key,
            'connection_key' => $row->connection_key, 'display_name' => $row->display_name,
            'environment' => $row->environment, 'endpoint_url' => $row->endpoint_url,
            'credential_reference_present' => $row->credential_reference !== null,
            'lifecycle_state' => $row->lifecycle_state, 'created_by' => $row->created_by === null ? null : (int) $row->created_by,
            'updated_by' => $row->updated_by === null ? null : (int) $row->updated_by,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function tenantId(): int
    {
        $tenantId = arna_tenant()?->id;
        abort_if(! is_numeric($tenantId) || (int) $tenantId < 1, 400, 'A tenant context is required.');
        return (int) $tenantId;
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function audit(AuditService $audit, Request $request, int $tenantId, string $action, int $id, ?array $before, array $after): void
    {
        $entry = $audit->log(action: $action, user: $request->user(), tenantId: $tenantId,
            resourceType: 'tenant_integration_connection', resourceId: (string) $id,
            oldValues: $before, newValues: $after);
        if ($entry === null) {
            throw new RuntimeException('The tenant integration connection audit record could not be persisted.');
        }
    }
}
