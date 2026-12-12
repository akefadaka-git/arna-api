<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MonitoringOperationsController extends Controller
{
    public function __construct(private readonly AdminMonitoringService $service)
    {
    }

    public function overview(): JsonResponse
    {
        return $this->ok($this->service->overview());
    }

    public function configurations(): JsonResponse
    {
        return $this->ok(['data' => $this->service->configurations()]);
    }

    public function updateConfiguration(Request $request, string $monitorKey): JsonResponse
    {
        $unknown = array_diff(array_keys($request->all()), ['enabled', 'interval_seconds', 'timeout_seconds', 'stale_after_seconds']);
        abort_if($unknown !== [], 422, 'Unsupported monitoring configuration fields were supplied.');

        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'interval_seconds' => ['required', 'integer', 'min:60', 'max:86400'],
            'timeout_seconds' => ['required', 'integer', 'min:1', 'max:30'],
            'stale_after_seconds' => ['required', 'integer', 'min:60', 'max:604800'],
        ]);
        abort_if($input['timeout_seconds'] >= $input['interval_seconds'], 422, 'Timeout must be shorter than the check interval.');
        abort_if($input['stale_after_seconds'] < $input['interval_seconds'], 422, 'Stale threshold must be at least the check interval.');
        abort_if($monitorKey !== 'database_connectivity', 404);
        return $this->ok(['configuration' => $this->service->updateConfiguration($monitorKey, $input, (int) $request->user()->getKey())]);
    }

    public function checks(Request $request): JsonResponse
    {
        return $this->ok($this->service->checks($request->validate([
            'monitor_key' => ['sometimes', 'string', 'max:80'],
            'status' => ['sometimes', 'in:healthy,degraded,unhealthy,unknown'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])));
    }

    public function alerts(Request $request): JsonResponse
    {
        return $this->ok($this->service->alerts($request->validate([
            'status' => ['sometimes', 'in:open,acknowledged,resolved'],
            'severity' => ['sometimes', 'in:info,warning,critical'],
            'monitor_key' => ['sometimes', 'string', 'max:80'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])));
    }

    public function showAlert(string $alertId): JsonResponse
    {
        return $this->ok(['alert' => $this->service->alert($alertId)]);
    }

    public function alertEvents(string $alertId): JsonResponse
    {
        return $this->ok(['events' => $this->service->events($alertId)]);
    }

    public function acknowledge(Request $request, string $alertId): JsonResponse
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        return $this->ok(['alert' => $this->service->transition($alertId, 'acknowledged', (int) $request->user()->getKey(), $input['reason'] ?? null)]);
    }

    public function resolve(Request $request, string $alertId): JsonResponse
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        return $this->ok(['alert' => $this->service->transition($alertId, 'resolved', (int) $request->user()->getKey(), $input['reason'] ?? null)]);
    }

    public function deliveries(Request $request): JsonResponse
    {
        return $this->ok($this->service->deliveries($request->validate([
            'status' => ['sometimes', 'in:pending,leased,sent,failed,suppressed'],
            'channel' => ['sometimes', 'in:database,email'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])));
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
