<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\AI\Registry\AgentRegistry;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class ConversationPersistenceService
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly AgentRegistry $agents,
    ) {}

    public function list(User $actor): LengthAwarePaginator
    {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;

        return DB::table('arna_ai_conversations')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actor->id)
            ->orderByDesc('updated_at')
            ->paginate(20);
    }

    public function create(User $actor, string $agentKey, ?string $title): object
    {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;
        $agent = $this->agents->get($agentKey);
        if (!$agent->enabled) {
            // Registered agents remain at L0; persistence does not activate execution.
            $executionStatus = 'disabled';
        } else {
            $executionStatus = 'disabled';
        }

        return DB::transaction(function () use ($actor, $tenantId, $agentKey, $title, $executionStatus): object {
            $id = (string) Str::uuid();
            DB::table('arna_ai_conversations')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'user_id' => (int) $actor->id,
                'agent_key' => $agentKey,
                'title' => $title,
                'status' => 'active',
                'last_message_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit($actor, $tenantId, 'ai.conversation.created', 'ai_conversation', $id, [
                'conversation_id' => $id,
                'agent_key' => $agentKey,
                'execution_status' => $executionStatus,
            ]);

            return DB::table('arna_ai_conversations')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $actor->id)
                ->where('id', $id)
                ->firstOrFail();
        });
    }

    public function show(User $actor, string $conversationId): array
    {
        $conversation = $this->ownedConversation($actor, $conversationId);
        $messages = DB::table('arna_ai_messages')
            ->where('tenant_id', $conversation->tenant_id)
            ->where('conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->paginate(50);

        return ['conversation' => $conversation, 'messages' => $messages];
    }

    public function appendMessage(User $actor, string $conversationId, string $content, ?string $idempotencyKey): array
    {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;
        $conversation = $this->ownedConversation($actor, $conversationId);

        if ($idempotencyKey !== null) {
            $existing = $this->findIdempotentMessage($tenantId, (int) $actor->id, $idempotencyKey);
            if ($existing !== null) {
                return ['message' => $existing, 'execution' => ['status' => 'disabled']];
            }
        }

        try {
            $message = DB::transaction(function () use ($actor, $tenantId, $conversation, $content, $idempotencyKey): object {
                $locked = DB::table('arna_ai_conversations')
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $actor->id)
                    ->where('id', $conversation->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw new NotFoundHttpException();
                }
                if ($locked->status !== 'active') {
                    throw new UnprocessableEntityHttpException('Archived conversations cannot accept messages.');
                }

                $id = (string) Str::uuid();
                DB::table('arna_ai_messages')->insert([
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'conversation_id' => $conversation->id,
                    'user_id' => (int) $actor->id,
                    'role' => 'user',
                    'content' => $content,
                    'status' => 'stored',
                    'client_idempotency_key' => $idempotencyKey,
                    'created_at' => now(),
                ]);

                DB::table('arna_ai_conversations')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $conversation->id)
                    ->update(['last_message_at' => now(), 'updated_at' => now()]);

                $this->audit($actor, $tenantId, 'ai.message.stored', 'ai_message', $id, [
                    'conversation_id' => $conversation->id,
                    'message_id' => $id,
                    'character_count' => mb_strlen($content),
                    'role' => 'user',
                ]);

                return DB::table('arna_ai_messages')->where('id', $id)->firstOrFail();
            });
        } catch (QueryException $exception) {
            // A concurrent retry may win the unique idempotency constraint.
            if ($idempotencyKey !== null) {
                $existing = $this->findIdempotentMessage($tenantId, (int) $actor->id, $idempotencyKey);
                if ($existing !== null) {
                    return ['message' => $existing, 'execution' => ['status' => 'disabled']];
                }
            }
            throw $exception;
        }

        return ['message' => $message, 'execution' => ['status' => 'disabled']];
    }

    public function archive(User $actor, string $conversationId): object
    {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;

        return DB::transaction(function () use ($actor, $tenantId, $conversationId): object {
            $conversation = DB::table('arna_ai_conversations')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $actor->id)
                ->where('id', $conversationId)
                ->lockForUpdate()
                ->first();

            if ($conversation === null) {
                throw new NotFoundHttpException();
            }

            if ($conversation->status === 'active') {
                DB::table('arna_ai_conversations')->where('id', $conversationId)->update([
                    'status' => 'archived',
                    'updated_at' => now(),
                ]);
                $this->audit($actor, $tenantId, 'ai.conversation.archived', 'ai_conversation', $conversationId, [
                    'conversation_id' => $conversationId,
                    'status' => 'archived',
                ]);
            }

            return DB::table('arna_ai_conversations')->where('id', $conversationId)->firstOrFail();
        });
    }

    private function ownedConversation(User $actor, string $conversationId): object
    {
        $tenantId = (int) $this->tenantContext->requireTenant()->id;
        $conversation = DB::table('arna_ai_conversations')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actor->id)
            ->where('id', $conversationId)
            ->first();

        if ($conversation === null) {
            throw new NotFoundHttpException();
        }

        return $conversation;
    }

    private function findIdempotentMessage(int $tenantId, int $actorId, string $key): ?object
    {
        return DB::table('arna_ai_messages')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actorId)
            ->where('client_idempotency_key', $key)
            ->first();
    }

    /** @param array<string, int|string|null> $metadata */
    private function audit(User $actor, int $tenantId, string $action, string $resourceType, string $resourceId, array $metadata): void
    {
        AuditLog::query()->create([
            'user_id' => (int) $actor->id,
            'tenant_id' => $tenantId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            // audit_logs has old_values/new_values, not a metadata column.
            'new_values' => $metadata,
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 1000),
            'request_id' => mb_substr((string) request()->header('X-Request-ID', ''), 0, 64) ?: null,
        ]);
    }
}
