<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ConversationEvidenceService
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly PermissionAwareRetrievalService $retrieval,
    ) {
    }

    /**
     * Retrieve only an explicitly requested, allowlisted evidence domain and metric.
     * Conversation ownership is checked before the domain permission gate.
     *
     * @return array{status:string,items:list<array<string,mixed>>}
     */
    public function retrieveForConversation(
        User $actor,
        string $conversationId,
        string $domain,
        string $metric,
    ): array {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;

        $owned = DB::table('arna_ai_conversations')
            ->where('tenant_id', $tenantId)
            ->where('user_id', (int) $actor->getKey())
            ->where('id', $conversationId)
            ->exists();

        if (!$owned) {
            throw new NotFoundHttpException();
        }

        // Explicit allowlist: no client-selected tool names or arbitrary sources.
        if ($domain !== 'people' || $metric !== 'active_workforce') {
            return ['status' => 'unavailable', 'items' => []];
        }

        $records = $this->retrieval->retrieve(
            'people.workforce.active.read',
            ['tenant_id' => $tenantId, 'actor_id' => (int) $actor->getKey()],
            ['domain' => 'people', 'metric' => 'active_workforce'],
        );

        $items = [];
        foreach ($records as $record) {
            // Normalize trusted domain output into a deliberately small public contract.
            // Never serialize raw domain payloads, tenant IDs, employee rows, or URLs.
            if (($record['tenant_id'] ?? null) !== $tenantId
                || ($record['source_ref'] ?? null) !== 'people://workforce/active'
                || ($record['domain'] ?? null) !== 'people'
                || ($record['metric'] ?? null) !== 'active_workforce'
                || !is_string($record['evidence_id'] ?? null)
                || !is_string($record['observed_at'] ?? null)
                || !is_array($record['value'] ?? null)
                || !is_int($record['value']['active'] ?? null)
                || $record['value']['active'] < 0) {
                continue;
            }

            $items[] = [
                'evidence_id' => $record['evidence_id'],
                'source' => [
                    'domain' => 'people',
                    'reference' => 'people://workforce/active',
                    'label' => 'People · Active workforce',
                ],
                'metric' => 'active_workforce',
                'observed_at' => $record['observed_at'],
                'summary' => sprintf('Active workforce count: %d.', $record['value']['active']),
                'values' => ['active' => $record['value']['active']],
            ];
        }

        // Audit retrieval metadata only; never persist prompt/message/evidence content.
        AuditLog::query()->create([
            'user_id' => (int) $actor->getKey(),
            'tenant_id' => $tenantId,
            'action' => 'ai.evidence.retrieved',
            'resource_type' => 'ai_conversation',
            'resource_id' => $conversationId,
            'new_values' => [
                'conversation_id' => $conversationId,
                'domain' => $domain,
                'metric' => $metric,
                'result_count' => count($items),
            ],
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 1000),
            'request_id' => mb_substr((string) request()->header('X-Request-ID', ''), 0, 64) ?: null,
        ]);

        return ['status' => $items === [] ? 'unavailable' : 'available', 'items' => $items];
    }
}
