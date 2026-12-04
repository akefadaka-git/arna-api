<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSiteLayout;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSiteLayoutRevision;

final class CorporateSiteLayoutController extends Controller
{
    private const COMPONENT_TYPES = [
        'hero', 'rich_text', 'image', 'call_to_action', 'divider', 'quote', 'notice', 'spacer',
    ];

    public function publicShow(Request $request): JsonResponse
    {
        $locale = $request->query('locale') === 'en' ? 'en' : 'am';
        $layout = CorporateSiteLayout::query()->where('site_key', 'public')
            ->whereNotNull('published_config')
            ->whereNotNull('published_version')
            ->first();

        if (!$layout) {
            return response()->json(['success' => true, 'data' => null])
                ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=120');
        }

        return response()->json(['success' => true, 'data' => [
            'schema_version' => 1,
            'locale' => $locale,
            'config' => $layout->published_config,
            'version' => $layout->published_version,
            'published_at' => $layout->published_at?->toIso8601String(),
        ]])->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=120');
    }

    public function adminShow(): JsonResponse
    {
        $layout = CorporateSiteLayout::query()->where('site_key', 'public')->first();

        return response()->json(['success' => true, 'data' => $layout ? $this->adminResource($layout) : [
            'site_key' => 'public',
            'draft_config' => $this->baselineConfig(),
            'published_config' => null,
            'version' => 0,
            'approved_version' => null,
            'published_version' => null,
            'status' => 'draft',
            'published_at' => null,
            'updated_by' => null,
        ]]);
    }

    public function save(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:0'],
            'config' => ['required', 'array'],
        ])->validate();

        $config = $validated['config'];
        // Preserve compatibility with already-saved schema v1 layouts and older Admin clients.
        // Named templates remain separate from legacy route component lists so existing published snapshots keep rendering.
        $config['template_library'] = is_array($config['template_library'] ?? null) ? $config['template_library'] : [];
        $config['page_template_assignments'] = is_array($config['page_template_assignments'] ?? null) ? $config['page_template_assignments'] : [];
        abort_if(strlen((string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 65536, 422, 'Layout configuration exceeds 64 KB.');
        $this->validateConfig($config);

        return DB::transaction(function () use ($request, $validated, $config): JsonResponse {
            $layout = CorporateSiteLayout::query()->where('site_key', 'public')->lockForUpdate()->first();
            $expected = (int) $validated['expected_version'];

            if (!$layout) {
                abort_unless($expected === 0, 409, 'The layout was created by another administrator. Reload it before editing.');
                $layout = CorporateSiteLayout::query()->create([
                    'site_key' => 'public',
                    'draft_config' => $config,
                    'version' => 1,
                    'status' => 'draft',
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                ]);
                $old = null;
            } else {
                abort_unless($layout->version === $expected, 409, 'The layout changed after it was loaded. Reload before saving.');
                $old = ['version' => $layout->version, 'status' => $layout->status];
                $layout->draft_config = $config;
                $layout->version++;
                $layout->approved_version = null;
                $layout->reviewed_by = null;
                $layout->status = 'draft';
                $layout->updated_by = $request->user()->id;
                $layout->save();
            }

            $this->audit($request, 'corporate_site_layout.saved', $layout, $old, [
                'version' => $layout->version,
                'status' => $layout->status,
            ]);

            return response()->json(['success' => true, 'data' => $this->adminResource($layout)]);
        });
    }

    public function approve(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($request, $validated): JsonResponse {
            $layout = CorporateSiteLayout::query()->where('site_key', 'public')->lockForUpdate()->firstOrFail();
            abort_unless($layout->version === (int) $validated['expected_version'], 409, 'The layout changed. Reload before approval.');
            abort_unless((int) ($layout->updated_by ?? $layout->created_by) !== (int) $request->user()->id, 403, 'The author or latest editor cannot approve their own layout version.');
            abort_unless($layout->status === 'draft', 422, 'Only a draft layout can be approved.');

            $old = ['version' => $layout->version, 'status' => $layout->status];
            $layout->approved_version = $layout->version;
            $layout->reviewed_by = $request->user()->id;
            $layout->status = 'approved';
            $layout->save();
            $this->audit($request, 'corporate_site_layout.approved', $layout, $old, [
                'version' => $layout->version,
                'approved_version' => $layout->approved_version,
                'status' => $layout->status,
            ]);

            return response()->json(['success' => true, 'data' => $this->adminResource($layout)]);
        });
    }

    public function publish(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($request, $validated): JsonResponse {
            $layout = CorporateSiteLayout::query()->where('site_key', 'public')->lockForUpdate()->firstOrFail();
            abort_unless($layout->version === (int) $validated['expected_version'], 409, 'The layout changed. Reload before publication.');
            abort_unless($layout->status === 'approved' && $layout->approved_version === $layout->version, 422, 'Only the exact approved layout version can be published.');

            $old = ['published_version' => $layout->published_version, 'status' => $layout->status];
            $layout->published_config = $layout->draft_config;
            $layout->published_version = $layout->version;
            $layout->published_at = now();
            $layout->published_by = $request->user()->id;
            $layout->status = 'published';
            $layout->save();
            CorporateSiteLayoutRevision::query()->create([
                'layout_id' => $layout->id,
                'version' => $layout->version,
                'config' => $layout->published_config,
                'published_by' => $request->user()->id,
                'published_at' => $layout->published_at,
            ]);
            $this->audit($request, 'corporate_site_layout.published', $layout, $old, [
                'version' => $layout->version,
                'published_version' => $layout->published_version,
                'status' => $layout->status,
            ]);

            return response()->json(['success' => true, 'data' => $this->adminResource($layout)]);
        });
    }

    public function history(): JsonResponse
    {
        $layout = CorporateSiteLayout::query()->where('site_key', 'public')->first();
        if (!$layout) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $revisions = CorporateSiteLayoutRevision::query()
            ->where('layout_id', $layout->id)
            ->orderByDesc('version')
            ->limit(30)
            ->get(['id', 'version', 'published_by', 'published_at']);

        return response()->json(['success' => true, 'data' => $revisions]);
    }

    public function restore(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'expected_version' => ['required', 'integer', 'min:1'],
            'revision_id' => ['required', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($request, $validated): JsonResponse {
            $layout = CorporateSiteLayout::query()->where('site_key', 'public')->lockForUpdate()->firstOrFail();
            abort_unless($layout->version === (int) $validated['expected_version'], 409, 'The layout changed. Reload before restoring a revision.');
            $revision = CorporateSiteLayoutRevision::query()
                ->where('layout_id', $layout->id)
                ->findOrFail((int) $validated['revision_id']);

            $old = ['version' => $layout->version, 'status' => $layout->status];
            $layout->draft_config = $revision->config;
            $layout->version++;
            $layout->approved_version = null;
            $layout->reviewed_by = null;
            $layout->status = 'draft';
            $layout->updated_by = $request->user()->id;
            $layout->save();

            $this->audit($request, 'corporate_site_layout.revision_restored', $layout, $old, [
                'version' => $layout->version,
                'restored_from_version' => $revision->version,
                'status' => 'draft',
            ]);

            return response()->json(['success' => true, 'data' => $this->adminResource($layout)]);
        });
    }

    public function preview(): JsonResponse
    {
        $layout = CorporateSiteLayout::query()->where('site_key', 'public')->first();

        return response()->json(['success' => true, 'data' => [
            'config' => $layout?->draft_config ?? $this->baselineConfig(),
            'version' => $layout?->version ?? 0,
            'status' => $layout?->status ?? 'draft',
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function baselineConfig(): array
    {
        return [
            'schema_version' => 1,
            'header' => ['sticky' => true, 'show_brand' => true, 'show_locale_switcher' => true, 'show_search' => false, 'navigation' => []],
            'sidebar' => ['enabled' => false, 'position' => 'start', 'width' => 'narrow', 'groups' => []],
            'footer' => ['columns' => [], 'show_contact' => false, 'show_social' => false, 'copyright' => ['am' => 'መብቱ በሕግ የተጠበቀ ነው', 'en' => 'All rights reserved']],
            'theme' => ['content_width' => 'wide', 'density' => 'comfortable', 'radius' => 'medium'],
            'components' => [],
            'page_templates' => [],
            'template_library' => [],
            'page_template_assignments' => [],
        ];
    }

    private function validateConfig(array $config): void
    {
        $allowed = ['schema_version', 'header', 'sidebar', 'footer', 'theme', 'components', 'page_templates', 'template_library', 'page_template_assignments'];
        abort_if(array_diff(array_keys($config), $allowed) !== [], 422, 'Layout contains unsupported configuration keys.');
        abort_unless(($config['schema_version'] ?? null) === 1, 422, 'Unsupported layout schema version.');
        foreach (['header', 'sidebar', 'footer', 'theme'] as $key) {
            abort_unless(isset($config[$key]) && is_array($config[$key]), 422, 'Layout section '.$key.' is required.');
        }
        abort_unless(
            is_array($config['components'] ?? null) &&
            is_array($config['page_templates'] ?? null) &&
            is_array($config['template_library'] ?? []) &&
            is_array($config['page_template_assignments'] ?? []),
            422,
            'Components and page templates must be arrays.',
        );

        $header = $config['header'];
        $sidebar = $config['sidebar'];
        $footer = $config['footer'];
        $theme = $config['theme'];
        abort_unless(is_bool($header['sticky'] ?? null) && is_bool($header['show_brand'] ?? null), 422, 'Header flags must be boolean.');
        abort_unless(is_bool($header['show_locale_switcher'] ?? null) && is_bool($header['show_search'] ?? null), 422, 'Header flags must be boolean.');
        abort_unless(is_array($header['navigation'] ?? null) && count($header['navigation']) <= 20, 422, 'Header navigation is invalid.');
        abort_unless(is_bool($sidebar['enabled'] ?? null), 422, 'Sidebar enabled must be boolean.');
        abort_unless(in_array($sidebar['position'] ?? null, ['start', 'end'], true), 422, 'Sidebar position is invalid.');
        abort_unless(in_array($sidebar['width'] ?? null, ['narrow', 'normal', 'wide'], true), 422, 'Sidebar width is invalid.');
        abort_unless(is_array($sidebar['groups'] ?? null) && count($sidebar['groups']) <= 12, 422, 'Sidebar groups are invalid.');
        abort_unless(is_array($footer['columns'] ?? null) && count($footer['columns']) <= 6, 422, 'Footer columns are invalid.');
        abort_unless(is_bool($footer['show_contact'] ?? null) && is_bool($footer['show_social'] ?? null), 422, 'Footer flags must be boolean.');
        abort_unless(in_array($theme['content_width'] ?? null, ['narrow', 'wide', 'full'], true), 422, 'Content width token is invalid.');
        abort_unless(in_array($theme['density'] ?? null, ['compact', 'comfortable', 'spacious'], true), 422, 'Density token is invalid.');
        abort_unless(in_array($theme['radius'] ?? null, ['small', 'medium', 'large'], true), 422, 'Radius token is invalid.');

        $this->validateLinks($header['navigation']);
        foreach ($sidebar['groups'] as $group) {
            abort_unless(is_array($group) && is_array($group['links'] ?? null), 422, 'Sidebar group is invalid.');
            $this->validateLinks($group['links']);
        }
        foreach ($footer['columns'] as $column) {
            abort_unless(is_array($column) && is_array($column['links'] ?? null), 422, 'Footer column is invalid.');
            $this->validateLinks($column['links']);
        }

        $this->validateNestedValues($config);

        $componentIds = [];
        foreach ($config['components'] as $component) {
            abort_unless(is_array($component) && is_string($component['id'] ?? null) && is_string($component['type'] ?? null), 422, 'Component definition is invalid.');
            abort_unless(in_array($component['type'], self::COMPONENT_TYPES, true), 422, 'Component type is not allowed.');
            abort_unless(!in_array($component['id'], $componentIds, true), 422, 'Component IDs must be unique.');
            $componentIds[] = $component['id'];
            abort_unless(!array_intersect(array_keys($component), ['html', 'raw_html', 'script', 'javascript', 'css', 'iframe']), 422, 'Executable or raw markup component properties are forbidden.');
        }

        foreach ($config['page_templates'] as $path => $ids) {
            abort_unless(is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//'), 422, 'Page template route must be a same-origin path.');
            abort_unless(is_array($ids) && count($ids) <= 50, 422, 'Page template component list is invalid.');
            foreach ($ids as $id) {
                abort_unless(is_string($id) && in_array($id, $componentIds, true), 422, 'Page templates may reference only defined components.');
            }
        }

        $templateLibrary = $config['template_library'] ?? [];
        abort_unless(count($templateLibrary) <= 50, 422, 'The reusable page template library is too large.');
        foreach ($templateLibrary as $templateId => $ids) {
            abort_unless(
                is_string($templateId) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $templateId) === 1,
                422,
                'Reusable page template identifiers must be lowercase slugs.',
            );
            abort_unless(is_array($ids) && count($ids) <= 50, 422, 'Reusable page template component list is invalid.');
            foreach ($ids as $id) {
                abort_unless(is_string($id) && in_array($id, $componentIds, true), 422, 'Reusable page templates may reference only defined components.');
            }
        }

        $assignments = $config['page_template_assignments'] ?? [];
        abort_unless(count($assignments) <= 100, 422, 'Too many reusable page template assignments.');
        foreach ($assignments as $path => $templateId) {
            abort_unless(is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//'), 422, 'Page template assignment route must be a same-origin path.');
            abort_unless(is_string($templateId) && array_key_exists($templateId, $templateLibrary), 422, 'Page template assignments must reference a saved reusable template.');
        }

        $encoded = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        abort_if($encoded === false || preg_match('/<(script|iframe|object|embed)\b/i', $encoded) === 1, 422, 'Executable markup is not allowed in layout configuration.');
    }


    private function validateNestedValues(array $value): void
    {
        foreach ($value as $key => $item) {
            $name = is_string($key) ? strtolower($key) : '';
            abort_if(in_array($name, ['html', 'raw_html', 'script', 'javascript', 'css', 'iframe', 'srcdoc'], true), 422, 'Executable or raw markup properties are forbidden.');

            if (is_string($item) && in_array($name, ['href', 'url', 'cta_url', 'image_url', 'canonical_url', 'asset_url'], true) && trim($item) !== '') {
                $safe = (str_starts_with($item, '/') && !str_starts_with($item, '//'))
                    || preg_match('/^https:\\/\\//i', $item) === 1;
                abort_unless($safe && preg_match('/[\\r\\n]/', $item) !== 1, 422, 'Layout URLs must be same-origin paths or HTTPS URLs.');
            }

            if (is_array($item)) {
                $this->validateNestedValues($item);
            }
        }
    }

    private function validateLinks(array $links): void
    {
        abort_if(count($links) > 30, 422, 'Too many navigation links.');
        foreach ($links as $link) {
            abort_unless(is_array($link), 422, 'Navigation link is invalid.');
            $href = $link['href'] ?? null;
            abort_unless(is_string($href) && (str_starts_with($href, '/') && !str_starts_with($href, '//') || preg_match('/^https:\/\//i', $href) === 1), 422, 'Navigation links must be same-origin paths or HTTPS URLs.');
            abort_if(preg_match('/[\r\n]/', $href) === 1, 422, 'Navigation URL is invalid.');
        }
    }

    private function adminResource(CorporateSiteLayout $layout): array
    {
        return [
            'site_key' => $layout->site_key,
            'draft_config' => $layout->draft_config,
            'published_config' => $layout->published_config,
            'version' => $layout->version,
            'approved_version' => $layout->approved_version,
            'published_version' => $layout->published_version,
            'status' => $layout->status,
            'published_at' => $layout->published_at?->toIso8601String(),
            'updated_by' => $layout->updated_by,
        ];
    }

    private function audit(Request $request, string $action, CorporateSiteLayout $layout, ?array $old, array $new): void
    {
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'tenant_id' => null,
            'action' => $action,
            'resource_type' => 'corporate_site_layout',
            'resource_id' => (string) $layout->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'request_id' => $request->header('X-Request-ID') ? substr((string) $request->header('X-Request-ID'), 0, 64) : null,
            'metadata' => ['site_key' => $layout->site_key],
        ]);
    }
}
