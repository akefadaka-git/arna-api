<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceMeetingLifecycleService;

final class GovernanceMeetingLifecycleController extends Controller
{
    public function start(Request $request, int $meeting, GovernanceMeetingLifecycleService $service): JsonResponse
    {
        return $this->apply($request, $meeting, 'start', $service);
    }

    public function adjourn(Request $request, int $meeting, GovernanceMeetingLifecycleService $service): JsonResponse
    {
        return $this->apply($request, $meeting, 'adjourn', $service);
    }

    public function resume(Request $request, int $meeting, GovernanceMeetingLifecycleService $service): JsonResponse
    {
        return $this->apply($request, $meeting, 'resume', $service);
    }

    public function complete(Request $request, int $meeting, GovernanceMeetingLifecycleService $service): JsonResponse
    {
        return $this->apply($request, $meeting, 'complete', $service);
    }

    public function cancel(Request $request, int $meeting, GovernanceMeetingLifecycleService $service): JsonResponse
    {
        return $this->apply($request, $meeting, 'cancel', $service);
    }

    private function apply(
        Request $request,
        int $meeting,
        string $action,
        GovernanceMeetingLifecycleService $service,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'reason' => [$action === 'cancel' ? 'required' : 'nullable', 'string', 'max:2000'],
        ]);

        $tenantId = (int) (function_exists('arna_tenant_id') ? arna_tenant_id() : 0);
        if ($tenantId < 1) {
            throw new NotFoundHttpException('Tenant context is required.');
        }

        $record = $service->transition(
            $tenantId,
            $meeting,
            (int) $request->user()->id,
            $action,
            (int) $data['expected_version'],
            $data['reason'] ?? null,
            $request->header('Idempotency-Key'),
        );

        return response()->json(['success' => true, 'data' => $record]);
    }
}
