<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class CommunicationConversationController
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly NotificationService $notifications,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $rows = DB::table('communication_conversations as c')
            ->join('communication_conversation_participants as mine', function ($join) use ($tenantId, $user): void {
                $join->on('mine.conversation_id', '=', 'c.id')
                    ->where('mine.tenant_id', '=', $tenantId)
                    ->where('mine.user_id', '=', $user->getKey())
                    ->whereNull('mine.left_at');
            })
            ->where('c.tenant_id', $tenantId)
            ->select([
                'c.id', 'c.kind', 'c.title', 'c.created_by', 'c.last_message_at',
                'mine.last_read_at',
            ])
            ->orderByDesc('c.last_message_at')
            ->orderByDesc('c.created_at')
            ->paginate(min(max((int) $request->integer('per_page', 20), 1), 50));

        $items = collect($rows->items())->map(function (object $row) use ($tenantId, $user): array {
            $participants = DB::table('communication_conversation_participants as p')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.conversation_id', $row->id)->where('p.tenant_id', $tenantId)
                ->whereNull('p.left_at')
                ->select(['u.id', 'u.first_name_am', 'u.first_name_en', 'u.father_name_am', 'u.father_name_en'])
                ->get();
            $lastMessage = DB::table('communication_messages')->where('conversation_id', $row->id)
                ->whereNull('deleted_at')->orderByDesc('created_at')->first(['id', 'sender_id', 'body', 'created_at']);
            $unread = DB::table('communication_messages')->where('conversation_id', $row->id)
                ->whereNull('deleted_at')->where('sender_id', '!=', $user->getKey())
                ->when($row->last_read_at !== null, fn ($q) => $q->where('created_at', '>', $row->last_read_at))
                ->count();

            return [
                'id' => $row->id, 'kind' => $row->kind, 'title' => $row->title,
                'participants' => $participants, 'last_message' => $lastMessage,
                'unread_count' => $unread, 'last_message_at' => $row->last_message_at,
            ];
        })->values();

        return response()->json(['success' => true, 'data' => [
            'items' => $items,
            'pagination' => ['page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()],
            'can_create_conversation' => $user->hasPermission('communications.conversation.create', (int) $tenantId),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $data = $request->validate([
            'kind' => ['required', 'in:direct,group'],
            'title' => ['nullable', 'string', 'max:180'],
            'participant_ids' => ['required', 'array', 'min:1', 'max:100'],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $participantIds = array_values(array_unique(array_map('intval', $data['participant_ids'])));
        if (!in_array((int) $user->getKey(), $participantIds, true)) {
            $participantIds[] = (int) $user->getKey();
        }
        if ($data['kind'] === 'direct' && count($participantIds) !== 2) {
            abort(422, 'A direct conversation must have exactly two participants.');
        }
        if ($data['kind'] === 'group' && count($participantIds) < 2) {
            abort(422, 'A group conversation must have at least two participants.');
        }

        $activeUsers = User::query()->whereIn('id', $participantIds)->where('is_active', true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($activeUsers);
        $expectedUsers = $participantIds;
        sort($expectedUsers);
        if ($activeUsers !== $expectedUsers) abort(422, 'Every conversation participant must have an active account.');

        $members = TenantMembership::query()->where('tenant_id', $tenantId)
            ->where('status', TenantMembership::STATUS_ACTIVE)->whereIn('user_id', $participantIds)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        sort($members);
        $expected = $participantIds;
        sort($expected);
        if ($members !== $expected) {
            abort(422, 'Every conversation participant must be an active member of the current tenant.');
        }

        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $tenantId, $user, $data, $participantIds): void {
            DB::table('communication_conversations')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'created_by' => $user->getKey(),
                'kind' => $data['kind'], 'title' => $data['kind'] === 'group' ? ($data['title'] ?? null) : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($participantIds as $participantId) {
                DB::table('communication_conversation_participants')->insert([
                    'id' => (string) Str::uuid(), 'conversation_id' => $id, 'tenant_id' => $tenantId,
                    'user_id' => $participantId, 'added_by' => $user->getKey(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return response()->json(['success' => true, 'data' => ['id' => $id, 'kind' => $data['kind']]], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $conversation = $this->conversationFor($id, $tenantId, $user);
        $messages = DB::table('communication_messages as m')
            ->join('users as u', 'u.id', '=', 'm.sender_id')
            ->where('m.conversation_id', $id)->where('m.tenant_id', $tenantId)->whereNull('m.deleted_at')
            ->orderByDesc('m.created_at')->orderByDesc('m.id')
            ->paginate(min(max((int) $request->integer('per_page', 40), 1), 100), [
                'm.id', 'm.sender_id', 'u.first_name_am', 'u.first_name_en', 'm.body', 'm.edited_at', 'm.created_at',
            ]);
        $participants = DB::table('communication_conversation_participants as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.conversation_id', $id)->where('p.tenant_id', $tenantId)->whereNull('p.left_at')
            ->get(['u.id', 'u.first_name_am', 'u.first_name_en', 'p.added_by']);
        return response()->json(['success' => true, 'data' => [
            'conversation' => $conversation,
            'can_send_messages' => $user->hasPermission('communications.message.send', (int) $tenantId),
            'can_manage_participants' => (int) $conversation->created_by === (int) $user->getKey()
                && $conversation->kind === 'group'
                && $user->hasPermission('communications.group.manage', (int) $tenantId),
            'participants' => $participants,
            'messages' => array_reverse($messages->items()),
            'pagination' => ['page' => $messages->currentPage(), 'per_page' => $messages->perPage(), 'total' => $messages->total()],
        ]]);
    }

    public function send(Request $request, string $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $this->conversationFor($id, $tenantId, $user);
        $data = $request->validate(['body' => ['required', 'string', 'min:1', 'max:10000']]);
        $messageId = (string) Str::uuid();

        DB::transaction(function () use ($id, $tenantId, $user, $data, $messageId): void {
            DB::table('communication_messages')->insert([
                'id' => $messageId, 'conversation_id' => $id, 'tenant_id' => $tenantId,
                'sender_id' => $user->getKey(), 'body' => trim($data['body']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_conversations')->where('id', $id)->where('tenant_id', $tenantId)
                ->update(['last_message_at' => now(), 'updated_at' => now()]);
            DB::table('communication_conversation_participants')->where('conversation_id', $id)
                ->where('tenant_id', $tenantId)->where('user_id', $user->getKey())->update(['last_read_at' => now(), 'updated_at' => now()]);

            $recipientIds = DB::table('communication_conversation_participants')
                ->where('conversation_id', $id)->where('tenant_id', $tenantId)
                ->whereNull('left_at')->where('user_id', '!=', $user->getKey())->pluck('user_id')->all();
            if ($recipientIds !== []) {
                $recipients = User::query()->whereIn('id', $recipientIds)->where('is_active', true)->get();
                $tenant = Tenant::query()->findOrFail($tenantId);
                $this->notifications->publish($tenant, $recipients->all(), [
                    'event_key' => 'communication.message.created', 'category' => 'communication',
                    'priority' => 'normal',
                    'title' => ['am' => 'አዲስ መልዕክት', 'en' => 'New message'],
                    'body' => ['am' => mb_substr(trim($data['body']), 0, 240), 'en' => mb_substr(trim($data['body']), 0, 240)],
                    'action_route_name' => 'communications',
                    'resource_ref' => ['conversation_id' => $id, 'message_id' => $messageId],
                ]);
            }
        });

        return response()->json(['success' => true, 'data' => [
            'id' => $messageId, 'conversation_id' => $id, 'sender_id' => $user->getKey(),
            'body' => trim($data['body']), 'created_at' => now()->toISOString(),
        ]], 201);
    }

    public function addParticipants(Request $request, string $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $conversation = $this->conversationFor($id, $tenantId, $user);
        if ($conversation->kind !== 'group') abort(409, 'Participants can only be added to group conversations.');
        if ((int) $conversation->created_by !== (int) $user->getKey()) abort(403);
        $data = $request->validate([
            'participant_ids' => ['required', 'array', 'min:1', 'max:100'],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['participant_ids'])));
        $activeUsers = User::query()->whereIn('id', $ids)->where('is_active', true)
            ->pluck('id')->map(fn ($value) => (int) $value)->all();
        sort($activeUsers);
        $expectedUsers = $ids;
        sort($expectedUsers);
        if ($activeUsers !== $expectedUsers) abort(422, 'Every added participant must have an active account.');

        $members = TenantMembership::query()->where('tenant_id', $tenantId)
            ->where('status', TenantMembership::STATUS_ACTIVE)->whereIn('user_id', $ids)
            ->pluck('user_id')->map(fn ($value) => (int) $value)->all();
        sort($members);
        $expected = $ids;
        sort($expected);
        if ($members !== $expected) abort(422, 'Every added participant must be an active member of the current tenant.');

        DB::transaction(function () use ($id, $tenantId, $user, $ids): void {
            foreach ($ids as $participantId) {
                $existing = DB::table('communication_conversation_participants')
                    ->where('conversation_id', $id)->where('tenant_id', $tenantId)->where('user_id', $participantId)->first();
                if ($existing === null) {
                    DB::table('communication_conversation_participants')->insert([
                        'id' => (string) Str::uuid(), 'conversation_id' => $id, 'tenant_id' => $tenantId,
                        'user_id' => $participantId, 'added_by' => $user->getKey(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } elseif ($existing->left_at !== null) {
                    DB::table('communication_conversation_participants')->where('id', $existing->id)
                        ->update(['left_at' => null, 'added_by' => $user->getKey(), 'updated_at' => now()]);
                }
            }
        });
        return response()->json(['success' => true, 'data' => ['added' => count($ids)]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $this->conversationFor($id, $tenantId, $user);
        DB::table('communication_conversation_participants')->where('conversation_id', $id)
            ->where('tenant_id', $tenantId)->where('user_id', $user->getKey())
            ->update(['last_read_at' => now(), 'updated_at' => now()]);
        return response()->json(['success' => true, 'data' => ['read' => true]]);
    }

    public function leave(Request $request, string $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $this->user($request);
        $this->conversationFor($id, $tenantId, $user);
        DB::table('communication_conversation_participants')->where('conversation_id', $id)
            ->where('tenant_id', $tenantId)->where('user_id', $user->getKey())
            ->update(['left_at' => now(), 'updated_at' => now()]);
        return response()->json(['success' => true, 'data' => ['left' => true]]);
    }

    private function conversationFor(string $id, int|string $tenantId, User $user): object
    {
        $conversation = DB::table('communication_conversations')->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->whereExists(function ($query) use ($id, $tenantId, $user): void {
                $query->selectRaw('1')->from('communication_conversation_participants')
                    ->whereColumn('communication_conversation_participants.conversation_id', 'communication_conversations.id')
                    ->where('conversation_id', $id)->where('tenant_id', $tenantId)
                    ->where('user_id', $user->getKey())->whereNull('left_at');
            })->first();
        if ($conversation === null) abort(404);
        return $conversation;
    }

    private function tenantId(): int|string
    {
        $id = $this->tenantContext->getTenantId();
        if ($id === null) abort(400, 'A tenant context is required.');
        return $id;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) abort(401);
        return $user;
    }
}
