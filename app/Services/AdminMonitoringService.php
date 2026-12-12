<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AdminMonitoringService
{
    public function __construct(private readonly TenantContextService $tenantContext)
    {
    }

    public function tenantId(): int|string
    {
        $id = $this->tenantContext->getTenantId();
        abort_if($id === null, 400, 'A tenant context is required.');
        return $id;
    }

    public function configurations(): array
    {
        return DB::table('tenant_monitoring_configurations')
            ->where('tenant_id', $this->tenantId())
            ->orderBy('monitor_key')
            ->get()
            ->map(fn ($row) => $this->configurationRow($row))
            ->all();
    }

    public function updateConfiguration(string $key, array $input, int $actorId): object
    {
        abort_unless($key === 'database_connectivity', 404);
        $tenantId = $this->tenantId();
        return DB::transaction(function () use ($tenantId, $key, $input, $actorId): object {
            $row = DB::table('tenant_monitoring_configurations')
                ->where('tenant_id', $tenantId)->where('monitor_key', $key)
                ->lockForUpdate()->first();

            $values = [
                'enabled' => $input['enabled'],
                'interval_seconds' => $input['interval_seconds'],
                'timeout_seconds' => $input['timeout_seconds'],
                'stale_after_seconds' => $input['stale_after_seconds'],
                'thresholds' => json_encode([], JSON_THROW_ON_ERROR),
                'config_version' => (int) ($row->config_version ?? 0) + 1,
                'updated_by' => $actorId,
                'next_check_at' => $input['enabled'] ? now()->addSeconds($input['interval_seconds']) : null,
                // A new config version invalidates any in-flight worker lease.
                'lease_token' => null,
                'lease_expires_at' => null,
                'updated_at' => now(),
            ];

            if ($row) {
                DB::table('tenant_monitoring_configurations')->where('id', $row->id)->update($values);
                $id = $row->id;
            } else {
                $id = DB::table('tenant_monitoring_configurations')->insertGetId($values + [
                    'tenant_id' => $tenantId,
                    'monitor_key' => $key,
                    'created_at' => now(),
                ]);
            }

            return DB::table('tenant_monitoring_configurations')->where('id', $id)->first();
        });
    }

    public function overview(): array
    {
        $tenantId = $this->tenantId();
        $configs = DB::table('tenant_monitoring_configurations')->where('tenant_id', $tenantId)->orderBy('monitor_key')->get();
        $monitors = [];
        foreach ($configs as $config) {
            $last = DB::table('monitoring_checks')->where('tenant_id', $tenantId)
                ->where('configuration_id', $config->id)->orderByDesc('checked_at')->first();
            $checkedAt = $last?->checked_at ? now()->parse($last->checked_at) : null;
            $stale = $checkedAt === null || $checkedAt->copy()->addSeconds((int) $config->stale_after_seconds)->isPast();
            $status = $last?->status ?? 'unknown';
            if ($stale && $status !== 'unknown') {
                $status = 'unknown';
            }
            $monitors[] = [
                'monitor_key' => $config->monitor_key,
                'name' => ['am' => 'የዳታቤዝ ግንኙነት', 'en' => 'Database connectivity'],
                'enabled' => (bool) $config->enabled,
                'status' => $status,
                'last_checked_at' => $last?->checked_at,
                'next_check_at' => $config->enabled ? $config->next_check_at : null,
                'stale_after_seconds' => (int) $config->stale_after_seconds,
                'is_stale' => $stale,
                'last_duration_ms' => $last?->duration_ms,
                'last_summary_code' => $last?->summary_code,
            ];
        }
        $counts = ['healthy' => 0, 'degraded' => 0, 'unhealthy' => 0, 'unknown' => 0, 'stale' => 0];
        foreach ($monitors as $monitor) {
            $counts[$monitor['status']]++;
            if ($monitor['is_stale']) $counts['stale']++;
        }
        $counts['open_alerts'] = DB::table('monitoring_alerts')->where('tenant_id', $tenantId)->where('status', 'open')->count();
        $counts['acknowledged_alerts'] = DB::table('monitoring_alerts')->where('tenant_id', $tenantId)->where('status', 'acknowledged')->count();
        $statuses = array_filter(array_column($monitors, 'status'), fn ($s) => $s !== 'unknown');
        $overall = !$monitors || count($statuses) !== count($monitors) ? 'unknown'
            : (in_array('unhealthy', $statuses, true) ? 'unhealthy'
                : (in_array('degraded', $statuses, true) ? 'degraded' : 'healthy'));

        return ['tenant_id' => $tenantId, 'generated_at' => now()->toIso8601String(),
            'overall_status' => $overall, 'monitors' => $monitors, 'counts' => $counts];
    }

    public function checks(array $filters): LengthAwarePaginator
    {
        $page = DB::table('monitoring_checks')->where('tenant_id', $this->tenantId())
            ->when($filters['monitor_key'] ?? null, fn ($q, $v) => $q->where('monitor_key', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('checked_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('checked_at', '<=', $v))
            ->orderByDesc('checked_at')->paginate($filters['per_page'] ?? 25);

        // Only expose explicitly approved diagnostic fields; never serialize
        // raw exception text, SQL, credentials or provider payloads.
        $page->getCollection()->transform(static function (object $row): array {
            $details = is_string($row->details ?? null) ? json_decode($row->details, true) : ($row->details ?? []);
            $details = is_array($details) ? array_intersect_key($details, array_flip(['probe', 'latency_ms', 'reason_code'])) : [];

            return [
                'id' => $row->id, 'monitor_key' => $row->monitor_key, 'status' => $row->status,
                'checked_at' => $row->checked_at, 'duration_ms' => $row->duration_ms,
                'summary_code' => $row->summary_code, 'details' => $details,
                'config_version' => (int) $row->config_version, 'correlation_id' => $row->correlation_id,
            ];
        });

        return $page;
    }

    public function alerts(array $filters): LengthAwarePaginator
    {
        return DB::table('monitoring_alerts')->where('tenant_id', $this->tenantId())
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['severity'] ?? null, fn ($q, $v) => $q->where('severity', $v))
            ->when($filters['monitor_key'] ?? null, fn ($q, $v) => $q->where('monitor_key', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('opened_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('opened_at', '<=', $v))
            ->orderByDesc('opened_at')->paginate($filters['per_page'] ?? 25);
    }

    public function alert(string $id): object
    {
        return DB::table('monitoring_alerts')->where('tenant_id', $this->tenantId())->where('id', $id)->first()
            ?? throw new NotFoundHttpException();
    }

    public function events(string $id): array
    {
        $this->alert($id);
        return DB::table('monitoring_alert_events')->where('tenant_id', $this->tenantId())
            ->where('alert_id', $id)->orderBy('sequence_number')->get()->all();
    }

    public function transition(string $id, string $target, int $actorId, ?string $reason): object
    {
        $tenantId = $this->tenantId();
        return DB::transaction(function () use ($tenantId, $id, $target, $actorId, $reason): object {
            $alert = DB::table('monitoring_alerts')->where('tenant_id', $tenantId)->where('id', $id)->lockForUpdate()->first();
            if (!$alert) throw new NotFoundHttpException();
            if ($alert->status === $target) return $alert;
            abort_if($alert->status === 'resolved' || ($target === 'acknowledged' && $alert->status !== 'open'), 409, 'The alert cannot transition to the requested state.');
            $now = now();
            $updates = ['status' => $target, 'updated_at' => $now];
            if ($target === 'acknowledged') $updates += ['acknowledged_at' => $now, 'acknowledged_by' => $actorId];
            if ($target === 'resolved') $updates += ['resolved_at' => $now, 'resolved_by' => $actorId];
            DB::table('monitoring_alerts')->where('id', $id)->update($updates);
            $sequence = ((int) DB::table('monitoring_alert_events')
                ->where('tenant_id', $tenantId)->where('alert_id', $id)->max('sequence_number')) + 1;
            DB::table('monitoring_alert_events')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'alert_id' => $id,
                'sequence_number' => $sequence, 'actor_id' => $actorId, 'event_type' => $target,
                'from_status' => $alert->status, 'to_status' => $target,
                'reason' => $reason, 'occurred_at' => $now,
            ]);
            return DB::table('monitoring_alerts')->where('tenant_id', $tenantId)->where('id', $id)->first();
        });
    }

    public function deliveries(array $filters): LengthAwarePaginator
    {
        return DB::table('notification_deliveries')->where('tenant_id', $this->tenantId())
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->orderByDesc('created_at')->paginate($filters['per_page'] ?? 25);
    }

    private function configurationRow(object $row): array
    {
        return ['monitor_key' => $row->monitor_key, 'enabled' => (bool) $row->enabled,
            'interval_seconds' => (int) $row->interval_seconds, 'timeout_seconds' => (int) $row->timeout_seconds,
            'stale_after_seconds' => (int) $row->stale_after_seconds, 'thresholds' => json_decode($row->thresholds ?? '[]', true),
            'config_version' => (int) $row->config_version, 'updated_at' => $row->updated_at,
            'next_check_at' => $row->next_check_at];
    }
}
