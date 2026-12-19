<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceRecordEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only access to the shared event history for Governance meetings.
 */
final class GovernanceRecordEventController extends Controller
{
    public function meetingIndex(int $meeting): JsonResponse
    {
        $tenantId = (int) (function_exists('arna_tenant_id') ? arna_tenant_id() : 0);
        if ($tenantId < 1) {
            throw new NotFoundHttpException('Tenant context is required.');
        }

        $exists = DB::table('governance_meetings')
            ->where('tenant_id', $tenantId)
            ->where('id', $meeting)
            ->exists();

        if (!$exists) {
            throw new NotFoundHttpException('Meeting was not found in this tenant.');
        }

        $events = GovernanceRecordEvent::query()
            ->where('tenant_id', $tenantId)
            ->where('record_type', 'meeting')
            ->where('record_id', $meeting)
            ->orderBy('record_version')
            ->limit(200)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $events,
            'meta' => [
                'history_coverage' => 'incremental_since_a3_1',
                'complete_history' => false,
                'limit' => 200,
            ],
        ]);
    }
}
