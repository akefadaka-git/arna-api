<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\CorporateSite\CorporateHomeInvariant;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSitePage;

final class CorporateSiteController extends Controller
{
    public function home(Request $request): JsonResponse
    {
        $locale = $this->locale($request->query('locale', 'am'));
        $page = CorporateSitePage::query()->published()->where('page_key', 'home')->first();

        if (!$page) {
            return response()->json(['success' => true, 'data' => null]);
        }

        return response()->json(['success' => true, 'data' => $this->resource($page, $locale)]);
    }


    public function pages(Request $request): JsonResponse
    {
        $locale = $this->locale($request->query('locale', 'am'));
        $pages = CorporateSitePage::query()->published()->orderBy('page_key')->limit(100)->get()
            ->filter(static fn (CorporateSitePage $page): bool => is_array($page->translations[$locale] ?? null))
            ->map(fn (CorporateSitePage $page): array => $this->resource($page, $locale))
            ->values();

        return response()->json(['success' => true, 'data' => $pages]);
    }

    public function page(string $locale, string $slug): JsonResponse
    {
        $locale = $this->locale($locale);
        $column = $locale === 'am' ? 'slug_am' : 'slug_en';
        $page = CorporateSitePage::query()->published()->where($column, $slug)->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->resource($page, $locale)]);
    }


    public function adminIndex(Request $request): JsonResponse
    {
        $query = CorporateSitePage::query();
        if ($request->boolean('include_deleted')) $query->withTrashed();
        $pages = $query->orderBy('page_key')->paginate(30);

        return response()->json(['success' => true, 'data' => $pages]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $page = CorporateSitePage::withTrashed()->findOrFail($id);
        $history = AuditLog::query()
            ->with('user:id,email')
            ->whereNull('tenant_id')
            ->where('resource_type', 'corporate_site_page')
            ->where('resource_id', (string) $page->id)
            ->latest('id')
            ->paginate(50);
        $history->getCollection()->transform(static fn (AuditLog $entry): array => [
            'id' => $entry->id,
            'action' => $entry->action,
            'actor_id' => $entry->user_id,
            'actor_email' => $entry->user?->email,
            'created_at' => $entry->created_at?->toIso8601String(),
            'old_values' => array_intersect_key($entry->old_values ?? [], array_flip(['version', 'status'])),
            'new_values' => array_intersect_key($entry->new_values ?? [], array_flip(['version', 'status', 'changed_fields', 'moderation_note'])),
        ]);

        return response()->json(['success' => true, 'data' => $history]);
    }

    public function adminStore(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'page_key' => ['required', 'string', 'max:100', 'alpha_dash', 'unique:corporate_site_pages,page_key'],
            'slug_am' => ['nullable', 'string', 'max:180', 'unique:corporate_site_pages,slug_am'],
            'slug_en' => ['nullable', 'string', 'max:180', 'unique:corporate_site_pages,slug_en'],
            'translations' => ['required', 'array'],
            'translations.am' => ['sometimes', 'array'],
            'translations.en' => ['sometimes', 'array'],
            'sections' => ['nullable', 'array', 'max:50'],
            'seo' => ['nullable', 'array'],
        ])->validate();

        if ($validated['page_key'] === 'home') {
            abort_unless(CorporateHomeInvariant::hasRequiredCommunityResponsibilitySection($validated['sections'] ?? []), 422, 'The homepage must retain a bilingual Community Responsibility section.');
        }

        $page = CorporateSitePage::query()->create([
            ...$validated,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $this->audit($request, 'corporate_site_page.created', $page, null, ['page_key' => $page->page_key, 'status' => $page->status]);

        return response()->json(['success' => true, 'data' => $page], 201);
    }

    public function adminUpdate(Request $request, int $id): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
            'slug_am' => ['sometimes', 'nullable', 'string', 'max:180', 'unique:corporate_site_pages,slug_am,' . $id],
            'slug_en' => ['sometimes', 'nullable', 'string', 'max:180', 'unique:corporate_site_pages,slug_en,' . $id],
            'translations' => ['sometimes', 'required', 'array'],
            'sections' => ['sometimes', 'nullable', 'array', 'max:50'],
            'seo' => ['sometimes', 'nullable', 'array'],
        ])->validate();

        return DB::transaction(function () use ($request, $id, $validated): JsonResponse {
            $page = CorporateSitePage::query()->lockForUpdate()->findOrFail($id);
            abort_unless($page->version === (int) $validated['expected_version'], 409, 'This page changed after it was loaded.');

            $old = ['version' => $page->version, 'status' => $page->status];
            $changes = collect($validated)->except('expected_version')->all();
            if ($page->page_key === 'home') {
                $candidateSections = array_key_exists('sections', $changes) ? ($changes['sections'] ?? []) : ($page->sections ?? []);
                abort_unless(CorporateHomeInvariant::hasRequiredCommunityResponsibilitySection($candidateSections), 422, 'The homepage must retain a bilingual Community Responsibility section.');
            }
            $page->fill($changes);
            $page->status = 'draft';
            $page->scheduled_at = null;
            $page->published_at = null;
            $page->reviewed_by = null;
            $page->updated_by = $request->user()->id;
            $page->version++;
            $page->save();
            $this->audit($request, 'corporate_site_page.updated', $page, $old, ['version' => $page->version, 'status' => 'draft', 'changed_fields' => array_values(array_keys($changes))]);

            return response()->json(['success' => true, 'data' => $page]);
        });
    }

    public function adminReview(Request $request, int $id, string $decision): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
            'scheduled_at' => [$decision === 'schedule' ? 'required' : 'nullable', 'date', 'after:now'],
            'moderation_note' => [in_array($decision, ['reject', 'request_changes'], true) ? 'required' : 'nullable', 'string', 'min:3', 'max:1000'],
        ])->validate();

        abort_unless(in_array($decision, ['approve', 'publish', 'schedule', 'unpublish', 'reject', 'request_changes'], true), 404);

        return DB::transaction(function () use ($request, $id, $decision, $validated): JsonResponse {
            $page = CorporateSitePage::query()->lockForUpdate()->findOrFail($id);
            abort_unless($page->version === (int) $validated['expected_version'], 409, 'This page changed after it was loaded.');
            $old = ['version' => $page->version, 'status' => $page->status];
            if ($page->page_key === 'home' && in_array($decision, ['approve', 'publish', 'schedule'], true)) {
                abort_unless(CorporateHomeInvariant::hasRequiredCommunityResponsibilitySection($page->sections ?? []), 422, 'The homepage must retain a bilingual Community Responsibility section before publication.');
            }

            if (in_array($decision, ['approve', 'publish', 'schedule', 'reject', 'request_changes'], true)) {
                abort_unless(
                    (int) $page->created_by !== (int) $request->user()->id &&
                    (int) ($page->updated_by ?? $page->created_by) !== (int) $request->user()->id,
                    403,
                    'The page author or latest editor cannot approve or publish their own version.',
                );
            }

            if ($decision === 'approve') {
                abort_unless($page->status === 'draft', 422, 'Only draft pages can be approved.');
                foreach (['am', 'en'] as $requiredLocale) {
                    abort_unless(
                        is_array($page->translations[$requiredLocale] ?? null) &&
                        filled($page->translations[$requiredLocale]['title'] ?? null) &&
                        filled($requiredLocale === 'am' ? $page->slug_am : $page->slug_en),
                        422,
                        'Both Amharic and English titles and slugs are required before approval.',
                    );
                }
                $page->status = 'approved';
                $page->reviewed_by = $request->user()->id;
            } elseif ($decision === 'publish') {
                abort_unless($page->status === 'approved', 422, 'Only approved pages can be published.');
                $page->status = 'published';
                $page->published_at = now();
                $page->scheduled_at = null;
            } elseif ($decision === 'schedule') {
                abort_unless($page->status === 'approved', 422, 'Only approved pages can be scheduled.');
                $page->status = 'scheduled';
                $page->scheduled_at = $validated['scheduled_at'];
                $page->published_at = null;
            } elseif ($decision === 'reject') {
                abort_unless(in_array($page->status, ['draft', 'approved'], true), 422);
                $page->status = 'rejected';
                $page->reviewed_by = $request->user()->id;
            } elseif ($decision === 'request_changes') {
                abort_unless(in_array($page->status, ['draft', 'approved'], true), 422);
                $page->status = 'changes_requested';
                $page->reviewed_by = $request->user()->id;
            } else {
                abort_unless(in_array($page->status, ['published', 'scheduled', 'approved'], true), 422);
                $page->status = 'unpublished';
                $page->scheduled_at = null;
                $page->published_at = null;
            }

            $page->version++;
            $page->save();
            $this->audit($request, 'corporate_site_page.' . $decision, $page, $old, [
                'version' => $page->version,
                'status' => $page->status,
                'moderation_note' => $validated['moderation_note'] ?? null,
            ]);

            return response()->json(['success' => true, 'data' => $page]);
        });
    }

    public function lifecycle(Request $request, int $id): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:enable,disable,archive,restore,delete'],
        ])->validate();

        return DB::transaction(function () use ($request, $id, $validated): JsonResponse {
            $page = CorporateSitePage::withTrashed()->lockForUpdate()->findOrFail($id);
            abort_unless($page->version === (int) $validated['expected_version'], 409, 'This page changed after it was loaded.');
            $action = $validated['action'];
            $wasDeleted = $page->trashed();
            $old = [
                'status' => $page->status,
                'version' => $page->version,
                'is_enabled' => (bool) $page->is_enabled,
                'archived_at' => $page->archived_at?->toIso8601String(),
                'deleted_at' => $page->deleted_at?->toIso8601String(),
            ];

            if ($action === 'enable') {
                abort_unless(!$wasDeleted && $page->status !== 'archived' && !$page->archived_at, 422, 'Archived or deleted content must be restored before enabling.');
                $page->is_enabled = true;
            } elseif ($action === 'disable') {
                abort_unless(!$wasDeleted && $page->status !== 'archived', 422, 'Archived or deleted content cannot be disabled.');
                $page->is_enabled = false;
            } elseif ($action === 'archive') {
                abort_unless(!$wasDeleted && $page->status !== 'archived', 422, 'This page is already archived or deleted.');
                $page->status = 'archived';
                $page->is_enabled = false;
                $page->archived_at = now();
                $page->published_at = null;
                $page->scheduled_at = null;
            } elseif ($action === 'restore') {
                abort_unless($wasDeleted || $page->status === 'archived' || $page->archived_at !== null, 422, 'Only archived or deleted content can be restored.');
                if ($wasDeleted) {
                    $page->restore();
                }
                $page->status = 'draft';
                $page->is_enabled = true;
                $page->archived_at = null;
                $page->published_at = null;
                $page->scheduled_at = null;
                $page->reviewed_by = null;
            } else {
                abort_unless(!$wasDeleted && ($page->status === 'archived' || $page->archived_at !== null), 422, 'Archive this page before deleting it.');
                $page->version++;
                $page->updated_by = $request->user()->id;
                $page->save();
                $page->delete();
            }

            if ($action !== 'delete') {
                $page->version++;
                $page->updated_by = $request->user()->id;
                $page->save();
            }

            $this->audit($request, 'corporate_site_page.' . $action, $page, $old, [
                'status' => $page->status,
                'version' => $page->version,
                'is_enabled' => (bool) $page->is_enabled,
                'archived_at' => $page->archived_at?->toIso8601String(),
                'deleted_at' => $page->deleted_at?->toIso8601String(),
            ]);

            return response()->json(['success' => true, 'data' => [
                'id' => $page->id,
                'public_id' => $page->public_id,
                'status' => $page->status,
                'version' => $page->version,
                'is_enabled' => (bool) $page->is_enabled,
                'archived_at' => $page->archived_at?->toIso8601String(),
                'deleted_at' => $page->deleted_at?->toIso8601String(),
            ]]);
        });
    }

    /**
     * Public project claims in the permanent Community Responsibility section
     * require both an explicit approval state and a documentary evidence reference.
     * Corporate priorities remain visible independently of project publication.
     * The homepage's independent reviewer approves the complete version.
     *
     * @param array<int, mixed> $sections
     * @return array<int, array<string, mixed>>
     */
    private function publicSections(array $sections, string $locale): array
    {
        $public = [];
        foreach ($sections as $section) {
            if (!is_array($section) || !isset($section['type'], $section['content'][$locale])) {
                continue;
            }

            $isCommunityResponsibility = in_array(strtolower(trim((string) $section['type'])), [
                'community_responsibility', 'community-responsibility', 'responsibility',
            ], true);

            if (!$isCommunityResponsibility && (($section['content']['visible'] ?? true) === false)) {
                continue;
            }

            if ($isCommunityResponsibility) {
                foreach (['am', 'en'] as $language) {
                    if (!is_array($section['content'][$language] ?? null)) {
                        continue;
                    }
                    $content = $section['content'][$language];
                    $projects = is_array($content['projects'] ?? null) ? $content['projects'] : [];
                    $approvedProjects = array_values(array_filter($projects, static fn ($project): bool =>
                        is_array($project) &&
                        ($project['approval_status'] ?? null) === 'approved' &&
                        is_string($project['evidence_reference'] ?? null) &&
                        trim($project['evidence_reference']) !== ''
                    ));
                    $items = is_array($content['items'] ?? null) ? $content['items'] : [];
                    $content['items'] = array_values(array_filter($items, static fn ($item): bool =>
                        is_array($item) && ($item['kind'] ?? null) === 'priority'
                    ));
                    $content['projects'] = array_map(static function (array $project): array {
                        unset($project['approval_status'], $project['evidence_reference']);
                        $project['public_approved'] = true;
                        return $project;
                    }, $approvedProjects);
                    $section['content'][$language] = $content;
                }
            }

            $public[] = $section;
        }

        return $public;
    }

    private function audit(Request $request, string $action, CorporateSitePage $page, ?array $old, array $new): void
    {
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'tenant_id' => null,
            'action' => $action,
            'resource_type' => 'corporate_site_page',
            'resource_id' => (string) $page->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'request_id' => $request->header('X-Request-ID') ? substr((string) $request->header('X-Request-ID'), 0, 64) : null,
            'metadata' => ['public_id' => $page->public_id],
        ]);
    }

    private function locale(mixed $value): string
    {
        return in_array($value, ['am', 'en'], true) ? $value : 'am';
    }

    private function resource(CorporateSitePage $page, string $locale): array
    {
        $translation = $page->translations[$locale] ?? null;

        if (!is_array($translation)) {
            abort(404);
        }

        return [
            'public_id' => $page->public_id,
            'page_key' => $page->page_key,
            'locale' => $locale,
            'slug' => $locale === 'am' ? $page->slug_am : $page->slug_en,
            'alternate_slug' => $locale === 'am' ? $page->slug_en : $page->slug_am,
            'title' => (string) ($translation['title'] ?? ''),
            'summary' => (string) ($translation['summary'] ?? ''),
            'body' => (string) ($translation['body'] ?? ''),
            'sections' => $this->publicSections($page->sections ?? [], $locale),
            'seo' => $page->seo[$locale] ?? null,
            'published_at' => $page->published_at?->toIso8601String(),
        ];
    }
}
