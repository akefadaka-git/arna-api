<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use RuntimeException;

final class PlatformIntegrationOperationsController extends Controller
{
    public function webhooks(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'integration_id' => ['sometimes', 'integer', 'min:1'],
            'state' => ['sometimes', 'in:all,draft,active,suspended'],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('platform_integration_webhooks as w')
            ->join('platform_integrations as i', 'i.id', '=', 'w.integration_id')
            ->whereNull('w.deleted_at')->whereNull('i.deleted_at')
            ->when(isset($filters['integration_id']), fn ($q) => $q->where('w.integration_id', $filters['integration_id']))
            ->when(($filters['state'] ?? 'all') !== 'all', fn ($q) => $q->where('w.lifecycle_state', $filters['state']))
            ->when($filters['search'] ?? null, function ($q, string $term): void {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($n) => $n->where('w.webhook_key', 'like', $like)->orWhere('w.event_type', 'like', $like));
            })
            ->select('w.*', 'i.integration_key', 'i.name as integration_name')
            ->orderBy('w.webhook_key');

        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->webhookResource($row));

        return $this->ok($page);
    }

    public function webhook(int $id): JsonResponse
    {
        return $this->webhookShowResponse($id);
    }

    public function createWebhook(Request $request, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => ['required', 'integer', 'exists:platform_integrations,id'],
            'webhook_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]+$/', 'unique:platform_integration_webhooks,webhook_key'],
            'event_type' => ['required', 'string', 'max:160', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._:-]*$/'],
            'endpoint_path' => ['required', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._~\/-]*$/'],
            'signing_secret_reference' => ['nullable', 'string', 'max:255', 'regex:/^[a-z][a-z0-9+.-]*:\/\/[A-Za-z0-9._\/-]+$/'],
            'signature_algorithm' => ['sometimes', 'in:hmac-sha256'],
        ]);
        if (str_contains($data['endpoint_path'], '..') || str_contains($data['endpoint_path'], '//') || str_contains($data['endpoint_path'], '?') || str_contains($data['endpoint_path'], '#')) {
            throw ValidationException::withMessages(['endpoint_path' => 'Webhook endpoint path must be a fixed safe relative path.']);
        }

        $id = DB::transaction(function () use ($data, $request, $audit): int {
            $integration = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($data['integration_id']);
            if ($integration === null || $integration->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['integration_id' => 'An active integration is required.']);
            }

            $id = (int) DB::table('platform_integration_webhooks')->insertGetId([
                'integration_id' => $integration->id,
                'webhook_key' => $data['webhook_key'],
                'event_type' => $data['event_type'],
                'endpoint_path' => $data['endpoint_path'],
                'signing_secret_reference' => $data['signing_secret_reference'] ?? null,
                'signature_algorithm' => $data['signature_algorithm'] ?? 'hmac-sha256',
                'lifecycle_state' => 'draft',
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.integration_webhook.registered', $id, null, [
                'integration_id' => (int) $integration->id,
                'webhook_key' => $data['webhook_key'],
                'event_type' => $data['event_type'],
                'lifecycle_state' => 'draft',
                'signing_secret_reference_present' => ! empty($data['signing_secret_reference']),
            ]);
            return $id;
        });

        return response()->json(['success' => true, 'data' => $this->webhookResource(
            (object) DB::table('platform_integration_webhooks as w')
                ->join('platform_integrations as i', 'i.id', '=', 'w.integration_id')
                ->where('w.id', $id)->select('w.*', 'i.integration_key', 'i.name as integration_name')->first()
        )], 201)->header('Cache-Control', 'private, no-store');
    }

    public function approveWebhook(Request $request, int $id, AuditService $audit): JsonResponse
    {
        DB::transaction(function () use ($id, $request, $audit): void {
            $webhook = DB::table('platform_integration_webhooks')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($webhook === null, 404);
            $integration = DB::table('platform_integrations')->whereNull('deleted_at')->find($webhook->integration_id);
            if ($webhook->lifecycle_state !== 'draft' || $integration === null || $integration->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft webhooks attached to active integrations can be approved.']);
            }
            if ($webhook->signing_secret_reference === null) {
                throw ValidationException::withMessages(['signing_secret_reference' => 'A secret-manager reference is required before webhook activation.']);
            }
            DB::table('platform_integration_webhooks')->where('id', $id)->update([
                'lifecycle_state' => 'active', 'approved_by' => $request->user()->id,
                'approved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.integration_webhook.approved', $id,
                ['lifecycle_state' => 'draft'], ['lifecycle_state' => 'active', 'approved_by' => $request->user()->id]);
        });
        return $this->webhookShowResponse($id);
    }

    public function suspendWebhook(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        DB::transaction(function () use ($id, $request, $audit, $data): void {
            $row = DB::table('platform_integration_webhooks')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only active webhooks can be suspended.']);
            }
            DB::table('platform_integration_webhooks')->where('id', $id)->update(['lifecycle_state' => 'suspended', 'updated_at' => now()]);
            $this->audit($audit, $request, 'platform.integration_webhook.suspended', $id,
                ['lifecycle_state' => 'active'], ['lifecycle_state' => 'suspended', 'reason' => $data['reason']]);
        });
        return $this->webhookShowResponse($id);
    }

    public function deliveries(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'integration_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:pending,processing,retry_queued,delivered,failed,dead_letter'],
            'direction' => ['sometimes', 'in:inbound,outbound'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('platform_integration_deliveries as d')
            ->join('platform_integrations as i', 'i.id', '=', 'd.integration_id')
            ->whereNull('i.deleted_at')
            ->when(isset($filters['integration_id']), fn ($q) => $q->where('d.integration_id', $filters['integration_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('d.status', $filters['status']))
            ->when(isset($filters['direction']), fn ($q) => $q->where('d.direction', $filters['direction']))
            ->select('d.*', 'i.integration_key', 'i.name as integration_name')
            ->orderByDesc('d.created_at');
        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->getCollection()->transform(fn (object $row): array => $this->deliveryResource($row));
        return $this->ok($page);
    }

    public function delivery(int $id): JsonResponse
    {
        $row = DB::table('platform_integration_deliveries as d')
            ->join('platform_integrations as i', 'i.id', '=', 'd.integration_id')
            ->whereNull('i.deleted_at')->where('d.id', $id)
            ->select('d.*', 'i.integration_key', 'i.name as integration_name')->first();
        abort_if($row === null, 404);
        $attempts = DB::table('platform_integration_delivery_attempts')->where('delivery_id', $id)
            ->orderBy('attempt_number')->get()->map(fn (object $a): array => [
                'id' => (int) $a->id, 'attempt_number' => (int) $a->attempt_number,
                'outcome' => $a->outcome, 'http_status' => $a->http_status === null ? null : (int) $a->http_status,
                'latency_ms' => $a->latency_ms === null ? null : (int) $a->latency_ms,
                'error_code' => $a->error_code, 'evidence_sha256' => $a->evidence_sha256,
                'attempted_at' => $a->attempted_at,
            ])->all();
        $retries = DB::table('platform_integration_delivery_retries')->where('delivery_id', $id)
            ->orderBy('id')->get()->map(fn (object $r): array => [
                'id' => (int) $r->id, 'state' => $r->state, 'requested_at' => $r->requested_at,
            ])->all();

        return $this->ok(['delivery' => $this->deliveryResource($row), 'attempts' => $attempts, 'retry_requests' => $retries]);
    }

    public function retryDelivery(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || strlen($key) < 8 || strlen($key) > 100 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'A valid Idempotency-Key header (8–100 safe characters) is required.']);
        }

        $result = DB::transaction(function () use ($id, $key, $request, $audit): array {
            $delivery = DB::table('platform_integration_deliveries')->lockForUpdate()->find($id);
            abort_if($delivery === null, 404);
            $existing = DB::table('platform_integration_delivery_retries')
                ->where('delivery_id', $id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return ['id' => (int) $existing->id, 'state' => $existing->state, 'duplicate' => true];
            }
            if (! in_array($delivery->status, ['failed', 'dead_letter'], true)) {
                throw ValidationException::withMessages(['status' => 'Only failed or dead-letter deliveries can be queued for retry.']);
            }
            $retryId = (int) DB::table('platform_integration_delivery_retries')->insertGetId([
                'delivery_id' => $id, 'idempotency_key' => $key,
                'requested_by' => $request->user()->id, 'state' => 'queued',
                'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($delivery->status === 'dead_letter' && (int) $delivery->max_attempts >= 20) {
                throw ValidationException::withMessages(['max_attempts' => 'The maximum manual retry allowance has been reached.']);
            }
            $newMaxAttempts = (int) $delivery->max_attempts + ($delivery->status === 'dead_letter' ? 1 : 0);
            DB::table('platform_integration_deliveries')->where('id', $id)->update([
                'status' => 'retry_queued', 'next_attempt_at' => now(),
                'max_attempts' => $newMaxAttempts, 'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.integration_delivery.retry_queued', $id,
                ['status' => $delivery->status, 'max_attempts' => (int) $delivery->max_attempts],
                ['status' => 'retry_queued', 'max_attempts' => $newMaxAttempts, 'retry_request_id' => $retryId, 'idempotency_key_sha256' => hash('sha256', $key)]);
            return ['id' => $retryId, 'state' => 'queued', 'duplicate' => false];
        });

        return response()->json(['success' => true, 'data' => ['retry_request' => $result, 'delivery_id' => $id]], $result['duplicate'] ? 200 : 202)
            ->header('Cache-Control', 'private, no-store');
    }

    private function webhookShowResponse(int $id): JsonResponse
    {
        $row = DB::table('platform_integration_webhooks as w')
            ->join('platform_integrations as i', 'i.id', '=', 'w.integration_id')
            ->where('w.id', $id)->select('w.*', 'i.integration_key', 'i.name as integration_name')->first();
        abort_if($row === null, 404);
        return $this->ok($this->webhookResource($row));
    }

    private function webhookResource(object $row): array
    {
        return [
            'id' => (int) $row->id, 'integration_id' => (int) $row->integration_id,
            'integration_key' => $row->integration_key, 'integration_name' => $row->integration_name,
            'webhook_key' => $row->webhook_key, 'event_type' => $row->event_type,
            'endpoint_path' => $row->endpoint_path, 'signature_algorithm' => $row->signature_algorithm,
            'signing_secret_reference_present' => $row->signing_secret_reference !== null,
            'lifecycle_state' => $row->lifecycle_state,
            'approved_by' => $row->approved_by === null ? null : (int) $row->approved_by,
            'approved_at' => $row->approved_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function deliveryResource(object $row): array
    {
        return [
            'id' => (int) $row->id, 'integration_id' => (int) $row->integration_id,
            'integration_key' => $row->integration_key, 'integration_name' => $row->integration_name,
            'webhook_id' => $row->webhook_id === null ? null : (int) $row->webhook_id,
            'delivery_key' => $row->delivery_key, 'event_type' => $row->event_type,
            'direction' => $row->direction, 'status' => $row->status,
            'attempt_count' => (int) $row->attempt_count, 'max_attempts' => (int) $row->max_attempts,
            'payload_sha256' => $row->payload_sha256, 'last_http_status' => $row->last_http_status === null ? null : (int) $row->last_http_status,
            'last_error_code' => $row->last_error_code, 'next_attempt_at' => $row->next_attempt_at,
            'completed_at' => $row->completed_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function audit(AuditService $audit, Request $request, string $action, int $id, ?array $before, array $after): void
    {
        $entry = $audit->log(action: $action, user: $request->user(), tenantId: null,
            resourceType: 'platform_integration_operation', resourceId: (string) $id,
            oldValues: $before, newValues: $after);
        if ($entry === null) {
            throw new RuntimeException('The platform integration operation audit record could not be persisted.');
        }
    }
}
