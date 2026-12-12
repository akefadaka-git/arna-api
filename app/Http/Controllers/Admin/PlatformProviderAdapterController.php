<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use RuntimeException;

final class PlatformProviderAdapterController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = DB::table('platform_provider_adapters')->whereNull('deleted_at')
            ->orderBy('adapter_key')->get()
            ->map(fn (object $row): array => $this->adapterPayload($row));

        return response()->json(['success' => true, 'data' => $rows])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'adapter_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]+$/', 'unique:platform_provider_adapters,adapter_key'],
            'name' => ['required', 'string', 'max:180'],
            'version' => ['required', 'string', 'max:40'],
            'health_check_path' => ['required', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._~\/-]*$/'],
            'allowed_hosts' => ['required', 'array', 'min:1', 'max:20'],
            'allowed_hosts.*' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
        ]);

        $path = $data['health_check_path'];
        if (str_contains($path, '..') || str_contains($path, '//') || str_contains($path, '?') || str_contains($path, '#')) {
            throw ValidationException::withMessages(['health_check_path' => 'The health-check path must be a fixed safe path.']);
        }

        $hosts = array_values(array_unique(array_map('strtolower', $data['allowed_hosts'])));
        $id = DB::transaction(function () use ($data, $hosts, $request, $audit): int {
            $id = DB::table('platform_provider_adapters')->insertGetId([
                'adapter_key' => $data['adapter_key'],
                'name' => $data['name'],
                'version' => $data['version'],
                'transport' => 'https',
                'health_check_path' => $data['health_check_path'],
                'allowed_hosts' => json_encode($hosts, JSON_THROW_ON_ERROR),
                'lifecycle_state' => 'draft',
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.provider_adapter.registered', $id, null, [
                'adapter_key' => $data['adapter_key'],
                'version' => $data['version'],
                'allowed_hosts' => $hosts,
                'lifecycle_state' => 'draft',
            ]);
            return $id;
        });

        return response()->json(['success' => true, 'data' => $this->adapterPayload((object) DB::table('platform_provider_adapters')->find($id))], 201);
    }

    public function approve(Request $request, int $id, AuditService $audit): JsonResponse
    {
        DB::transaction(function () use ($id, $request, $audit): void {
            $row = DB::table('platform_provider_adapters')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($row === null, 404);
            if ($row->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'Only draft provider adapters can be approved.']);
            }
            DB::table('platform_provider_adapters')->where('id', $id)->update([
                'lifecycle_state' => 'active',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.provider_adapter.approved', $id,
                ['lifecycle_state' => 'draft'], ['lifecycle_state' => 'active', 'approved_by' => $request->user()->id]);
        });

        return response()->json(['success' => true, 'data' => $this->adapterPayload((object) DB::table('platform_provider_adapters')->find($id))]);
    }

    public function attach(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['adapter_id' => ['required', 'integer', 'exists:platform_provider_adapters,id']]);
        DB::transaction(function () use ($id, $data, $request, $audit): void {
            $integration = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($id);
            abort_if($integration === null, 404);
            if ($integration->lifecycle_state !== 'draft') {
                throw ValidationException::withMessages(['lifecycle_state' => 'An adapter can only be attached to a draft integration.']);
            }
            $adapter = DB::table('platform_provider_adapters')->whereNull('deleted_at')->find($data['adapter_id']);
            abort_if($adapter === null, 404);
            if ($adapter->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['adapter_id' => 'Only an approved active adapter can be attached.']);
            }
            DB::table('platform_integrations')->where('id', $id)->update(['adapter_id' => $adapter->id, 'updated_at' => now()]);
            $this->audit($audit, $request, 'platform.integration.adapter_attached', $id,
                ['adapter_id' => $integration->adapter_id], ['adapter_id' => $adapter->id, 'adapter_key' => $adapter->adapter_key]);
        });

        return response()->json(['success' => true, 'data' => ['integration_id' => $id, 'adapter_id' => (int) $data['adapter_id']]]);
    }

    public function checks(int $id): JsonResponse
    {
        abort_unless(DB::table('platform_integrations')->whereNull('deleted_at')->where('id', $id)->exists(), 404);
        $rows = DB::table('platform_integration_health_checks')->where('integration_id', $id)
            ->orderByDesc('checked_at')->limit(50)->get();
        return response()->json(['success' => true, 'data' => $rows])
            ->header('Cache-Control', 'private, no-store');
    }

    public function runHealthCheck(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $integration = DB::table('platform_integrations')->whereNull('deleted_at')->find($id);
        abort_if($integration === null, 404);
        if ($integration->lifecycle_state !== 'active' || $integration->adapter_id === null) {
            throw ValidationException::withMessages(['integration' => 'Only active integrations with an attached adapter can be checked.']);
        }
        $adapter = DB::table('platform_provider_adapters')->whereNull('deleted_at')->find($integration->adapter_id);
        if ($adapter === null || $adapter->lifecycle_state !== 'active') {
            throw ValidationException::withMessages(['adapter' => 'The attached provider adapter is not active.']);
        }

        $endpoint = $integration->endpoint_url;
        $parts = is_string($endpoint) ? parse_url($endpoint) : false;
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $allowedHosts = json_decode((string) $adapter->allowed_hosts, true, 512, JSON_THROW_ON_ERROR);
        $validEndpoint = is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && $host !== ''
            && in_array($host, $allowedHosts, true)
            && !isset($parts['user'], $parts['pass'])
            && !isset($parts['query'], $parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443)
            && filter_var($host, FILTER_VALIDATE_IP) === false;

        if (!$validEndpoint) {
            throw ValidationException::withMessages(['endpoint_url' => 'The endpoint must use HTTPS and an explicitly allowlisted public DNS hostname on port 443.']);
        }

        $url = rtrim($endpoint, '/') . $adapter->health_check_path;
        $started = microtime(true);
        $status = null;
        $errorCode = null;
        $outcome = 'unhealthy';
        try {
            $response = Http::connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->withOptions(['verify' => true])->acceptJson()->get($url);
            $status = $response->status();
            $outcome = $response->successful() ? 'healthy' : ($status >= 300 && $status < 400 ? 'degraded' : 'unhealthy');
            if (!$response->successful()) {
                $errorCode = 'http_' . $status;
            }
        } catch (ConnectionException) {
            $outcome = 'unreachable';
            $errorCode = 'connection_failed';
        }

        $latency = (int) min(5000, round((microtime(true) - $started) * 1000));
        $checkedAt = now();
        $evidence = [
            'integration_id' => $id,
            'adapter_id' => (int) $adapter->id,
            'outcome' => $outcome,
            'http_status' => $status,
            'latency_ms' => $latency,
            'checked_at' => $checkedAt->toIso8601String(),
        ];
        $evidenceHash = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($id, $adapter, $request, $audit, $outcome, $status, $latency, $errorCode, $checkedAt, $evidenceHash, $integration): void {
            $checkId = DB::table('platform_integration_health_checks')->insertGetId([
                'integration_id' => $id,
                'adapter_id' => $adapter->id,
                'initiated_by' => $request->user()->id,
                'outcome' => $outcome,
                'http_status' => $status,
                'latency_ms' => $latency,
                'error_code' => $errorCode,
                'evidence_sha256' => $evidenceHash,
                'checked_at' => $checkedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('platform_integrations')->where('id', $id)->update([
                'health_state' => $outcome, 'evidence_state' => 'verified_probe',
                'last_health_check_at' => $checkedAt, 'updated_at' => now(),
            ]);
            if ((string) $integration->health_state !== $outcome) {
                DB::table('platform_integration_health_state_history')->insert([
                    'integration_id' => $id, 'from_state' => (string) $integration->health_state,
                    'to_state' => $outcome, 'source' => 'manual', 'health_check_id' => $checkId,
                    'occurred_at' => $checkedAt, 'created_at' => $checkedAt, 'updated_at' => $checkedAt,
                ]);
            }
            $this->audit($audit, $request, 'platform.integration.health_checked', $id, null, [
                'outcome' => $outcome, 'http_status' => $status, 'latency_ms' => $latency,
                'error_code' => $errorCode, 'evidence_sha256' => $evidenceHash,
            ]);
        });

        return response()->json(['success' => true, 'data' => [...$evidence, 'evidence_sha256' => $evidenceHash]]);
    }


    public function updateMonitoring(Request $request, int $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'interval_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
        ]);
        $integration = DB::table('platform_integrations')->whereNull('deleted_at')->find($id);
        abort_if($integration === null, 404);
        if ($data['enabled'] && ($integration->lifecycle_state !== 'active' || $integration->adapter_id === null)) {
            throw ValidationException::withMessages(['enabled' => 'Monitoring requires an active integration with an attached approved adapter.']);
        }
        $adapter = $integration->adapter_id ? DB::table('platform_provider_adapters')->whereNull('deleted_at')->find($integration->adapter_id) : null;
        if ($data['enabled'] && (!$adapter || $adapter->lifecycle_state !== 'active')) {
            throw ValidationException::withMessages(['enabled' => 'Monitoring requires an active approved adapter.']);
        }
        DB::transaction(function () use ($id, $data, $request, $audit): void {
            $row = DB::table('platform_integrations')->where('id', $id)->lockForUpdate()->first();
            $enabled = (bool) $data['enabled'];
            DB::table('platform_integrations')->where('id', $id)->update([
                'monitoring_enabled' => $enabled,
                'monitoring_interval_minutes' => (int) $data['interval_minutes'],
                'next_health_check_at' => $enabled ? now() : null,
                'updated_at' => now(),
            ]);
            $this->audit($audit, $request, 'platform.integration.monitoring_configured', $id,
                ['monitoring_enabled' => (bool) $row->monitoring_enabled, 'interval_minutes' => (int) $row->monitoring_interval_minutes],
                ['monitoring_enabled' => $enabled, 'interval_minutes' => (int) $data['interval_minutes']]);
        });
        $row = DB::table('platform_integrations')->find($id);
        return response()->json(['success' => true, 'data' => [
            'integration_id' => $id, 'enabled' => (bool) $row->monitoring_enabled,
            'interval_minutes' => (int) $row->monitoring_interval_minutes,
            'next_check_at' => $row->next_health_check_at,
        ]]);
    }

    public function monitoringHistory(int $id): JsonResponse
    {
        abort_unless(DB::table('platform_integrations')->whereNull('deleted_at')->where('id', $id)->exists(), 404);
        $history = DB::table('platform_integration_health_state_history')
            ->where('integration_id', $id)->orderByDesc('occurred_at')->limit(100)->get();
        return response()->json(['success' => true, 'data' => $history])
            ->header('Cache-Control', 'private, no-store');
    }

    public function monitoringAlerts(int $id): JsonResponse
    {
        abort_unless(DB::table('platform_integrations')->whereNull('deleted_at')->where('id', $id)->exists(), 404);
        $deliverySummary = DB::table('platform_integration_health_notification_deliveries')
            ->select('alert_id')
            ->selectRaw("SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as email_sent_count")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as email_failed_count")
            ->selectRaw("SUM(CASE WHEN status = 'suppressed' THEN 1 ELSE 0 END) as email_suppressed_count")
            ->selectRaw("SUM(CASE WHEN status IN ('queued', 'sending', 'retrying') THEN 1 ELSE 0 END) as email_pending_count")
            ->groupBy('alert_id');
        $alerts = DB::table('platform_integration_health_alerts as a')
            ->leftJoinSub($deliverySummary, 'd', static fn ($join) => $join->on('d.alert_id', '=', 'a.id'))
            ->where('a.integration_id', $id)->orderByDesc('a.last_seen_at')->limit(50)
            ->get(['a.*',
                DB::raw('COALESCE(d.email_sent_count, 0) as email_sent_count'),
                DB::raw('COALESCE(d.email_failed_count, 0) as email_failed_count'),
                DB::raw('COALESCE(d.email_suppressed_count, 0) as email_suppressed_count'),
                DB::raw('COALESCE(d.email_pending_count, 0) as email_pending_count'),
            ]);
        return response()->json(['success' => true, 'data' => $alerts])
            ->header('Cache-Control', 'private, no-store');
    }

    private function adapterPayload(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'adapter_key' => $row->adapter_key,
            'name' => $row->name,
            'version' => $row->version,
            'transport' => $row->transport,
            'health_check_path' => $row->health_check_path,
            'allowed_hosts' => json_decode((string) $row->allowed_hosts, true),
            'lifecycle_state' => $row->lifecycle_state,
            'approved_by' => $row->approved_by === null ? null : (int) $row->approved_by,
            'approved_at' => $row->approved_at,
        ];
    }

    private function audit(AuditService $audit, Request $request, string $action, int $id, ?array $before, array $after): void
    {
        $entry = $audit->log(action: $action, user: $request->user(), tenantId: null,
            resourceType: 'platform_provider_adapter', resourceId: (string) $id,
            oldValues: $before, newValues: $after);
        if ($entry === null) {
            throw new RuntimeException('The provider adapter audit record could not be persisted.');
        }
    }
}
