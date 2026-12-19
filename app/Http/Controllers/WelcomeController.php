<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class WelcomeController
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    /**
     * Return the authenticated member's tenant-scoped Welcome feed.
     * Notifications and announcements are recipient-scoped; no tenant-wide
     * private feed or unauthenticated public content is exposed here.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = $this->tenantContext->getTenantId();
        if ($tenantId === null) {
            abort(400, 'A tenant context is required.');
        }

        $notificationPage = $this->notifications->inbox($user, 10, false);
        $notifications = $notificationPage->getCollection()->map(static function ($item): array {
            return [
                'id' => (string) $item->id,
                'event_key' => $item->event_key,
                'title' => $item->title,
                'body' => $item->body,
                'category' => $item->category,
                'priority' => $item->priority,
                'is_read' => $item->read_at !== null,
                'created_at' => $item->created_at?->toISOString(),
                'action' => $item->action_route_name === null ? null : [
                    'route_name' => $item->action_route_name,
                    'resource_ref' => $item->resource_ref,
                ],
            ];
        })->values();

        $announcements = DB::table('communication_announcements as a')
            ->join('communication_announcement_recipients as ar', function ($join): void {
                $join->on('ar.announcement_id', '=', 'a.id')
                    ->on('ar.tenant_id', '=', 'a.tenant_id');
            })
            ->where('a.tenant_id', $tenantId)
            ->where('ar.user_id', $user->getKey())
            ->whereNotNull('ar.delivered_at')
            ->where('a.status', 'published')
            ->where(function ($query): void {
                $query->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now());
            })
            ->orderByDesc('a.published_at')
            ->limit(10)
            ->get([
                'a.id', 'a.reference', 'a.title', 'a.content', 'a.content_locale',
                'a.priority', 'a.published_at', 'a.expires_at',
                'a.requires_acknowledgement', 'ar.read_at', 'ar.acknowledged_at',
            ])
            ->map(static function ($item): array {
                $title = is_string($item->title)
                    ? json_decode($item->title, true)
                    : $item->title;

                return [
                    'id' => (string) $item->id,
                    'reference' => $item->reference,
                    'title' => is_array($title) ? $title : ['am' => (string) $item->title],
                    'content' => (string) $item->content,
                    'content_locale' => $item->content_locale,
                    'read_at' => $item->read_at,
                    'acknowledged_at' => $item->acknowledged_at,
                    'priority' => $item->priority,
                    'published_at' => $item->published_at,
                    'expires_at' => $item->expires_at,
                    'requires_acknowledgement' => (bool) $item->requires_acknowledgement,
                    'action' => ['route_name' => 'announcements', 'resource_ref' => ['announcement_id' => (string) $item->id]],
                ];
            })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => (string) $user->getKey(),
                    'display_name' => $user->getAttribute('name')
                        ?: ($user->getAttribute('username') ?: $user->getAttribute('email')),
                ],
                'tenant' => ['id' => (string) $tenantId],
                'notifications' => [
                    'items' => $notifications,
                    'unread_count' => $this->notifications->unreadCount($user),
                ],
                'updates' => $announcements,
                'synced_at' => now()->toISOString(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
