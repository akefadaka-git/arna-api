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

final class TenantIntegrationOperationsController extends Controller
{
    public function webhooks(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $filters = $request->validate([
            'connection_id' => ['sometimes', 'integer', 'min:1'],
            'state' => ['sometimes', 'in:all,draft,active,suspended'],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = DB::table('tenant_integration_webhooks as w')
            ->join('tenant_integration_connections as c', function ($join) use ($tenantId): void {
                $join->on('c.id', '=', 'w.connection_id')->where('c.tenant_id', '=', $tenantId)->whereNull('c.deleted_at');
            })
            ->where('w.tenant_id', $tenantId)->whereNull('w.deleted_at')
            ->when(isset($filters['connection_id']), fn ($q) => $q->where('w.connection_id', $filters['connection_id']))
            ->when(($filters['state'] ?? 'all') !== 'all', fn ($q) => $q->where('w.lifecycle_state', $filters['state']))
            ->when($filters['search'] ?? null, function ($q, string $term): void {
                $like = '%' . addcslashes($term, '%_\\\\') . '%';
                $q->where(fn ($n) => $n->where('w.webhook_key', 'like', $like)->orWhere('w.event_type', 'like', $like));
            })
            ->select('w.*', 'c.connection_key', 'c.display_name as connection_name')
            ->orderBy('w.webhook_key')->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->webhookResource($row));
        return $this->ok($page);
    }

    public function webhook(int $id): JsonResponse
    {
        return $this->ok($this->findWebhook($id));
    }

    public function createWebhook(Request $request, AuditService $audit): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'connection_id' => ['required', 'integer', Rule::exists('tenant_integration_connections', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)->where('lifecycle_state', 'active')->whereNull('deleted_at'))],
            'webhook_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]+$/', Rule::unique('tenant_integration_webhooks', 'webhook_key')->where(fn ($q) => $q->where('tenant_id', $tenantId))],
            'event_type' => ['required', 'string', 'max:160', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._:-]*$/'],
            'endpoint_path' => ['required', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._~\/-]*$/'],
            'signing_secret_reference' => ['nullable', 'string', 'max:255', 'regex:/^[a-z][a-z0-9+.-]*:\/\/[A-Za-z0-9._\/-]+$/'],
            'signature_algorithm' => ['sometimes', 'in:hmac-sha256'],
        ]);
        if (str_contains($data['endpoint_path'], '..') || str_contains($data['endpoint_path'], '//') || str_contains($data['endpoint_path'], '?') || str_contains($data['endpoint_path'], '#')) {
            throw ValidationException::withMessages(['endpoint_path' => 'Webhook endpoint path must be a fixed safe relative path.']);
        }
        $id = DB::transaction(function () use ($data, $tenantId, $request, $audit): int {
            $connection = $this->activeConnection($tenantId, (int) $data['connection_id'], true);
            if ($connection === null) {
                throw ValidationException::withMessages(['connection_id' => 'An active tenant connection with an active platform integration is required.']);
            }
            $id = (int) DB::table('tenant_integration_webhooks')->insertGetId([
                'tenant_id' => $tenantId, 'connection_id' => $connection->id,
                'webhook_key' => $data['webhook_key'], 'event_type' => $data['event_type'],
                'endpoint_path' => $data['endpoint_path'], 'signing_secret_reference' => $data['signing_secret_reference'] ?? null,
                'signature_algorithm' => $data['signature_algorithm'] ?? 'hmac-sha256', 'lifecycle_state' => 'draft',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_webhook.created', $id, null, [
                'connection_id' => (int) $connection->id, 'webhook_key' => $data['webhook_key'],
                'event_type' => $data['event_type'], 'lifecycle_state' => 'draft',
                'signing_secret_reference_present' => ! empty($data['signing_secret_reference']),
            ]);
            return $id;
        });
        return response()->json(['success' => true, 'data' => $this->findWebhook($id)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function approveWebhook(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $tenantId = $this->tenantId();
        DB::transaction(function () use ($id, $tenantId, $request, $audit): void {
            $row = DB::table('tenant_integration_webhooks')->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            $connection = $this->activeConnection($tenantId, (int) $row->connection_id, true);
            if ($row->lifecycle_state !== 'draft' || $connection === null) {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft webhooks on active tenant connections with active platform integrations can be approved.']);
            }
            if ($row->signing_secret_reference === null) {
                throw ValidationException::withMessages(['signing_secret_reference' => 'A secret-manager reference is required before activation.']);
            }
            DB::table('tenant_integration_webhooks')->where('tenant_id', $tenantId)->where('id', $id)->update([
                'lifecycle_state' => 'active', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_webhook.approved', $id,
                ['lifecycle_state' => 'draft'], ['lifecycle_state' => 'active']);
        });
        return $this->ok($this->findWebhook($id));
    }

    public function suspendWebhook(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $tenantId = $this->tenantId();
        DB::transaction(function () use ($id, $tenantId, $request, $audit, $data): void {
            $row = DB::table('tenant_integration_webhooks')->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only active webhooks can be suspended.']);
            }
            DB::table('tenant_integration_webhooks')->where('tenant_id', $tenantId)->where('id', $id)
                ->update(['lifecycle_state' => 'suspended', 'updated_at' => now()]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_webhook.suspended', $id,
                ['lifecycle_state' => 'active'], ['lifecycle_state' => 'suspended', 'reason' => $data['reason']]);
        });
        return $this->ok($this->findWebhook($id));
    }

    public function deliveries(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $filters = $request->validate([
            'connection_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:pending,processing,retry_queued,delivered,failed,dead_letter'],
            'direction' => ['sometimes', 'in:inbound,outbound'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = DB::table('tenant_integration_deliveries as d')
            ->join('tenant_integration_connections as c', function ($join) use ($tenantId): void {
                $join->on('c.id', '=', 'd.connection_id')->where('c.tenant_id', '=', $tenantId)->whereNull('c.deleted_at');
            })
            ->where('d.tenant_id', $tenantId)
            ->when(isset($filters['connection_id']), fn ($q) => $q->where('d.connection_id', $filters['connection_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('d.status', $filters['status']))
            ->when(isset($filters['direction']), fn ($q) => $q->where('d.direction', $filters['direction']))
            ->select('d.*', 'c.connection_key', 'c.display_name as connection_name')
            ->orderByDesc('d.created_at')->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->deliveryResource($row));
        return $this->ok($page);
    }

    public function delivery(int $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $row = DB::table('tenant_integration_deliveries as d')
            ->join('tenant_integration_connections as c', function ($join) use ($tenantId): void {
                $join->on('c.id', '=', 'd.connection_id')->where('c.tenant_id', '=', $tenantId)->whereNull('c.deleted_at');
            })
            ->where('d.tenant_id', $tenantId)->where('d.id', $id)
            ->select('d.*', 'c.connection_key', 'c.display_name as connection_name')->first();
        abort_if($row === null, 404);
        $attempts = DB::table('tenant_integration_delivery_attempts')->where('delivery_id', $id)->orderBy('attempt_number')
            ->get()->map(fn (object $a): array => [
                'id' => (int) $a->id, 'attempt_number' => (int) $a->attempt_number, 'outcome' => $a->outcome,
                'http_status' => $a->http_status === null ? null : (int) $a->http_status,
                'latency_ms' => $a->latency_ms === null ? null : (int) $a->latency_ms,
                'error_code' => $a->error_code, 'evidence_sha256' => $a->evidence_sha256, 'attempted_at' => $a->attempted_at,
            ])->all();
        $retries = DB::table('tenant_integration_delivery_retries')->where('delivery_id', $id)->orderBy('id')
            ->get()->map(fn (object $r): array => ['id' => (int) $r->id, 'state' => $r->state, 'requested_at' => $r->requested_at])->all();
        return $this->ok(['delivery' => $this->deliveryResource($row), 'attempts' => $attempts, 'retry_requests' => $retries]);
    }

    public function retryDelivery(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || strlen($key) < 8 || strlen($key) > 100 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'A valid Idempotency-Key header is required.']);
        }
        $tenantId = $this->tenantId();
        $result = DB::transaction(function () use ($id, $key, $tenantId, $request, $audit): array {
            $delivery = DB::table('tenant_integration_deliveries')->where('tenant_id', $tenantId)->lockForUpdate()->find($id);
            abort_if($delivery === null, 404);
            if ($this->activeConnection($tenantId, (int) $delivery->connection_id, true) === null) {
                throw ValidationException::withMessages(['connection_id' => 'Delivery retry is blocked because its tenant connection or parent platform integration is inactive.']);
            }
            $existing = DB::table('tenant_integration_delivery_retries')->where('delivery_id', $id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return ['id' => (int) $existing->id, 'state' => $existing->state, 'duplicate' => true];
            }
            if (! in_array($delivery->status, ['failed', 'dead_letter'], true)) {
                throw ValidationException::withMessages(['status' => 'Only failed or dead-letter deliveries can be queued for retry.']);
            }
            if ($delivery->status === 'dead_letter' && (int) $delivery->max_attempts >= 20) {
                throw ValidationException::withMessages(['max_attempts' => 'The maximum manual retry allowance has been reached.']);
            }
            $retryId = (int) DB::table('tenant_integration_delivery_retries')->insertGetId([
                'delivery_id' => $id, 'idempotency_key' => $key, 'requested_by' => $request->user()->id,
                'state' => 'queued', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $newMax = (int) $delivery->max_attempts + ($delivery->status === 'dead_letter' ? 1 : 0);
            DB::table('tenant_integration_deliveries')->where('tenant_id', $tenantId)->where('id', $id)->update([
                'status' => 'retry_queued', 'next_attempt_at' => now(), 'max_attempts' => $newMax, 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, $tenantId, 'tenant.integration_delivery.retry_queued', $id,
                ['status' => $delivery->status, 'max_attempts' => (int) $delivery->max_attempts],
                ['status' => 'retry_queued', 'max_attempts' => $newMax, 'retry_request_id' => $retryId, 'idempotency_key_sha256' => hash('sha256', $key)]);
            return ['id' => $retryId, 'state' => 'queued', 'duplicate' => false];
        });
        return response()->json(['success' => true, 'data' => ['retry_request' => $result, 'delivery_id' => $id]], $result['duplicate'] ? 200 : 202)
            ->header('Cache-Control', 'private, no-store');
    }

    private function findWebhook(int $id): array
    {
        $tenantId = $this->tenantId();
        $row = DB::table('tenant_integration_webhooks as w')
            ->join('tenant_integration_connections as c', function ($join) use ($tenantId): void {
                $join->on('c.id', '=', 'w.connection_id')->where('c.tenant_id', '=', $tenantId)->whereNull('c.deleted_at');
            })
            ->where('w.tenant_id', $tenantId)->whereNull('w.deleted_at')->where('w.id', $id)
            ->select('w.*', 'c.connection_key', 'c.display_name as connection_name')->first();
        abort_if($row === null, 404);
        return $this->webhookResource($row);
    }

    private function webhookResource(object $row): array
    {
        return [
            'id' => (int) $row->id, 'tenant_id' => (int) $row->tenant_id,
            'connection_id' => (int) $row->connection_id, 'connection_key' => $row->connection_key,
            'connection_name' => $row->connection_name, 'webhook_key' => $row->webhook_key,
            'event_type' => $row->event_type, 'endpoint_path' => $row->endpoint_path,
            'signature_algorithm' => $row->signature_algorithm,
            'signing_secret_reference_present' => $row->signing_secret_reference !== null,
            'lifecycle_state' => $row->lifecycle_state,
            'approved_by' => $row->approved_by === null ? null : (int) $row->approved_by,
            'approved_at' => $row->approved_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function deliveryResource(object $row): array
    {
        return [
            'id' => (int) $row->id, 'tenant_id' => (int) $row->tenant_id,
            'connection_id' => (int) $row->connection_id, 'connection_key' => $row->connection_key,
            'connection_name' => $row->connection_name, 'webhook_id' => $row->webhook_id === null ? null : (int) $row->webhook_id,
            'delivery_key' => $row->delivery_key, 'event_type' => $row->event_type, 'direction' => $row->direction,
            'status' => $row->status, 'attempt_count' => (int) $row->attempt_count, 'max_attempts' => (int) $row->max_attempts,
            'payload_sha256' => $row->payload_sha256, 'last_http_status' => $row->last_http_status === null ? null : (int) $row->last_http_status,
            'last_error_code' => $row->last_error_code, 'next_attempt_at' => $row->next_attempt_at,
            'completed_at' => $row->completed_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function activeConnection(int $tenantId, int $connectionId, bool $lock = false): ?object
    {
        $query = DB::table('tenant_integration_connections as c')
            ->join('platform_integrations as i', 'i.id', '=', 'c.integration_id')
            ->where('c.id', $connectionId)->where('c.tenant_id', $tenantId)
            ->where('c.lifecycle_state', 'active')->whereNull('c.deleted_at')
            ->where('i.lifecycle_state', 'active')->whereNull('i.deleted_at')
            ->select('c.*', 'i.lifecycle_state as integration_lifecycle_state');
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->first();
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
            resourceType: 'tenant_integration_operations', resourceId: (string) $id,
            oldValues: $before, newValues: $after);
        if ($entry === null) {
            throw new RuntimeException('The tenant integration operation audit record could not be persisted.');
        }
    }
}
