<?php

declare(strict_types=1);

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MaaleArna\Arna\Core\AI\Registry\AgentRegistry;
use MaaleArna\Arna\Core\AI\Services\ConversationPersistenceService;
use MaaleArna\Arna\Core\AI\Services\ConversationEvidenceService;

final class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationPersistenceService $conversations,
        private readonly AgentRegistry $agents,
        private readonly ConversationEvidenceService $evidence,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->conversations->list($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agent_key' => ['required', 'string', 'max:80', Rule::in(array_map(
                static fn ($agent): string => $agent->key,
                $this->agents->all(),
            ))],
            'title' => ['nullable', 'string', 'max:160'],
        ]);

        $conversation = $this->conversations->create(
            $request->user(),
            $validated['agent_key'],
            $validated['title'] ?? null,
        );

        return $this->success(['conversation' => $conversation, 'execution' => ['status' => 'disabled']], 201);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        return $this->success($this->conversations->show($request->user(), $conversation));
    }

    public function evidence(Request $request, string $conversation): JsonResponse
    {
        $validated = $request->validate([
            'domain' => ['required', 'string', Rule::in(['people'])],
            'metric' => ['required', 'string', Rule::in(['active_workforce'])],
        ]);

        return $this->success($this->evidence->retrieveForConversation(
            $request->user(),
            $conversation,
            $validated['domain'],
            $validated['metric'],
        ));
    }

    public function storeMessage(Request $request, string $conversation): JsonResponse
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'min:1', 'max:12000'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        $result = $this->conversations->appendMessage(
            $request->user(),
            $conversation,
            $validated['content'],
            $validated['idempotency_key'] ?? null,
        );

        return $this->success($result, 201);
    }

    public function archive(Request $request, string $conversation): JsonResponse
    {
        return $this->success(['conversation' => $this->conversations->archive($request->user(), $conversation)]);
    }

    private function success(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
