<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\LegalContent\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LegalContentPublicReadService
{
    public function index(Request $request, string $locale): array
    {
        $tenantId = $this->resolvePublicTenant($request);
        if ($tenantId === null) {
            return [];
        }

        return $this->publishedQuery($tenantId, $locale)
            ->orderBy('d.slug')
            ->get()
            ->map(fn (object $row): ?array => $this->publicProjection($row))
            ->filter()
            ->values()
            ->all();
    }

    public function show(Request $request, string $slug, string $locale): ?array
    {
        $tenantId = $this->resolvePublicTenant($request);
        if ($tenantId === null) {
            return null;
        }

        $row = $this->publishedQuery($tenantId, $locale)
            ->where('d.slug', $slug)
            ->first();

        return $row ? $this->publicProjection($row) : null;
    }

    private function resolvePublicTenant(Request $request): ?int
    {
        // app.url is server configuration, not a caller-controlled tenant selector.
        // The public API host is bound to exactly one verified public-site tenant.
        $configuredApiHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (!is_string($configuredApiHost) || $configuredApiHost === '') {
            return null;
        }

        $configuredApiHost = strtolower(rtrim($configuredApiHost, '.'));
        if (strtolower(rtrim($request->getHost(), '.')) !== $configuredApiHost) {
            return null;
        }

        if (!$request->isSecure() && !app()->environment('testing')) {
            return null;
        }

        $origin = $request->headers->get('Origin');
        if (is_string($origin) && $origin !== '') {
            $parts = parse_url($origin);
            if (!is_array($parts)
                || ($parts['scheme'] ?? null) !== 'https'
                || !isset($parts['host'])
                || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])
                || (isset($parts['path']) && $parts['path'] !== '')
                || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
                return null;
            }

            $originHost = strtolower(rtrim((string) $parts['host'], '.'));
            $canonicalOrigin = 'https://' . $originHost;
        } else {
            $canonicalOrigin = null;
        }

        $bindingQuery = DB::table('legal_content_public_site_bindings as b')
            ->join('tenants as t', 't.id', '=', 'b.tenant_id')
            ->where('b.canonical_host', $configuredApiHost)
            ->where('t.is_active', true)
            ->whereNull('t.deleted_at');

        if ($canonicalOrigin !== null) {
            $bindingQuery->where('b.canonical_origin', $canonicalOrigin);
        }

        $binding = $bindingQuery->first(['b.id', 'b.tenant_id', 'b.canonical_origin', 'b.created_by_user_id']);
        if (!$binding || !$this->hasCurrentBindingVerification((int) $binding->tenant_id, (int) $binding->id, (int) $binding->created_by_user_id)) {
            return null;
        }

        return (int) $binding->tenant_id;
    }

    private function hasCurrentBindingVerification(int $tenantId, int $bindingId, int $createdByUserId): bool
    {
        $latest = DB::table('legal_content_public_site_binding_events')
            ->where('tenant_id', $tenantId)
            ->where('binding_id', $bindingId)
            ->orderByDesc('sequence')
            ->first();

        return $latest !== null
            && $latest->event_type === 'verified'
            && (int) $latest->actor_user_id !== $createdByUserId
            && preg_match('/^[a-f0-9]{64}$/i', (string) $latest->evidence_sha256) === 1;
    }

    private function publishedQuery(int $tenantId, string $locale)
    {
        $latestPublicationEvents = DB::table('legal_content_publication_events')
            ->select('tenant_id', 'publication_id')
            ->selectRaw('MAX(sequence) as latest_sequence')
            ->groupBy('tenant_id', 'publication_id');

        $latestAuthorityEvents = DB::table('legal_authority_binding_events')
            ->select('tenant_id', 'authority_binding_id')
            ->selectRaw('MAX(sequence) as latest_sequence')
            ->groupBy('tenant_id', 'authority_binding_id');

        return DB::table('legal_content_publications as p')
            ->join('legal_content_documents as d', function ($join): void {
                $join->on('d.id', '=', 'p.document_id')->on('d.tenant_id', '=', 'p.tenant_id');
            })
            ->join('legal_content_document_heads as h', function ($join): void {
                $join->on('h.document_id', '=', 'd.id')->on('h.tenant_id', '=', 'd.tenant_id');
            })
            ->join('legal_content_version_sets as v', function ($join): void {
                $join->on('v.id', '=', 'p.version_set_id')
                    ->on('v.tenant_id', '=', 'p.tenant_id')
                    ->on('v.legal_content_document_id', '=', 'p.document_id');
            })
            ->join('legal_content_locale_versions as l', function ($join) use ($locale): void {
                $join->on('l.version_set_id', '=', 'v.id')
                    ->on('l.tenant_id', '=', 'v.tenant_id')
                    ->where('l.locale', '=', $locale);
            })
            ->join('legal_content_approval_decisions as a', function ($join): void {
                $join->on('a.id', '=', 'p.approval_decision_id')
                    ->on('a.tenant_id', '=', 'p.tenant_id')
                    ->on('a.document_id', '=', 'p.document_id')
                    ->on('a.version_set_id', '=', 'p.version_set_id')
                    ->on('a.manifest_sha256', '=', 'p.manifest_sha256');
            })
            ->join('legal_authority_bindings as b', function ($join): void {
                $join->on('b.id', '=', 'a.authority_binding_id')->on('b.tenant_id', '=', 'a.tenant_id');
            })
            ->join('governance_authority_grants as g', function ($join): void {
                $join->on('g.id', '=', 'b.governance_authority_grant_id')
                    ->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.governance_body_id', '=', 'b.governance_body_id')
                    ->on('g.governance_position_id', '=', 'b.governance_position_id')
                    ->on('g.grantee_person_id', '=', 'b.grantee_person_id')
                    ->on('g.action', '=', 'b.action');
            })
            ->join('people as approver_person', function ($join): void {
                $join->on('approver_person.id', '=', 'b.grantee_person_id')
                    ->on('approver_person.user_id', '=', 'a.actor_user_id');
            })
            ->join('people as grantor_person', 'grantor_person.id', '=', 'g.grantor_person_id')
            ->join('documents as source_document', function ($join): void {
                $join->on('source_document.id', '=', 'b.source_document_id')
                    ->on('source_document.tenant_id', '=', 'b.tenant_id')
                    ->on('source_document.immutable_file_version_id', '=', 'b.source_evidence_version_id')
                    ->on('source_document.file_id', '=', 'b.source_file_id')
                    ->on('source_document.file_version', '=', 'b.source_file_version');
            })
            ->joinSub($latestPublicationEvents, 'latest_publication_event', function ($join): void {
                $join->on('latest_publication_event.tenant_id', '=', 'p.tenant_id')
                    ->on('latest_publication_event.publication_id', '=', 'p.id');
            })
            ->join('legal_content_publication_events as pe', function ($join): void {
                $join->on('pe.tenant_id', '=', 'latest_publication_event.tenant_id')
                    ->on('pe.publication_id', '=', 'latest_publication_event.publication_id')
                    ->on('pe.sequence', '=', 'latest_publication_event.latest_sequence');
            })
            ->joinSub($latestAuthorityEvents, 'latest_authority_event', function ($join): void {
                $join->on('latest_authority_event.tenant_id', '=', 'b.tenant_id')
                    ->on('latest_authority_event.authority_binding_id', '=', 'b.id');
            })
            ->join('legal_authority_binding_events as be', function ($join): void {
                $join->on('be.tenant_id', '=', 'latest_authority_event.tenant_id')
                    ->on('be.authority_binding_id', '=', 'latest_authority_event.authority_binding_id')
                    ->on('be.sequence', '=', 'latest_authority_event.latest_sequence');
            })
            ->join('tenants as t', 't.id', '=', 'p.tenant_id')
            ->where('p.tenant_id', $tenantId)
            ->where('d.tenant_id', $tenantId)
            ->where('v.tenant_id', $tenantId)
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->where('b.tenant_id', $tenantId)
            ->where('g.tenant_id', $tenantId)
            ->where('source_document.tenant_id', $tenantId)
            ->where('t.is_active', true)
            ->whereNull('t.deleted_at')
            ->whereNotNull('d.slug')
            ->where('d.slug', '!=', '')
            ->where('h.lifecycle_state', 'published')
            ->whereColumn('h.published_version_set_id', 'p.version_set_id')
            ->where('a.decision', 'approved')
            ->where('b.action', 'legal.content.approve')
            ->where('g.revoked_at', null)
            ->whereDate('g.effective_from', '<=', now()->toDateString())
            ->where(function ($query): void {
                $query->whereNull('g.effective_until')->orWhereDate('g.effective_until', '>=', now()->toDateString());
            })
            ->where('source_document.status', 'issued')
            ->whereNull('source_document.voided_at')
            ->whereNull('source_document.revoked_at')
            ->where('be.event_type', 'verified')
            ->where('approver_person.status', 'active')
            ->whereNull('approver_person.deleted_at')
            ->where('grantor_person.status', 'active')
            ->whereNull('grantor_person.deleted_at')
            ->where('pe.event_type', 'published')
            ->whereNotNull('p.approval_decision_id')
            ->whereNotNull('p.effective_at')
            ->where('p.effective_at', '<=', now())
            ->where('p.published_at', '<=', now())
            ->whereColumn('a.actor_user_id', '!=', 'v.created_by_user_id')
            ->whereColumn('p.published_by_user_id', '!=', 'v.created_by_user_id')
            ->whereColumn('p.published_by_user_id', '!=', 'a.actor_user_id')
            ->whereColumn('a.actor_user_id', '!=', 'be.actor_user_id')
            ->whereColumn('grantor_person.user_id', '!=', 'a.actor_user_id')
            ->whereColumn('grantor_person.user_id', '!=', 'be.actor_user_id')
            ->whereColumn('p.published_by_user_id', '!=', 'be.actor_user_id')
            ->whereColumn('p.published_by_user_id', '!=', 'grantor_person.user_id')
            ->whereNotNull('pe.evidence_sha256')
            ->whereColumn('pe.evidence_sha256', 'p.manifest_sha256')
            ->where('l.format_version', 'legal-sections-v1')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('legal_content_reviews as review_am')
                    ->join('legal_content_locale_versions as review_locale_am', function ($join): void {
                        $join->on('review_locale_am.id', '=', 'review_am.locale_version_id')
                            ->on('review_locale_am.tenant_id', '=', 'review_am.tenant_id')
                            ->on('review_locale_am.version_set_id', '=', 'review_am.version_set_id');
                    })
                    ->whereColumn('review_am.tenant_id', 'v.tenant_id')
                    ->whereColumn('review_am.version_set_id', 'v.id')
                    ->where('review_locale_am.locale', 'am')
                    ->where('review_am.review_dimension', 'legal')
                    ->where('review_am.disposition', 'pass')
                    ->whereColumn('review_am.locale_content_sha256', 'review_locale_am.content_sha256')
                    ->whereColumn('review_am.manifest_sha256', 'v.manifest_sha256');
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('legal_content_reviews as review_en')
                    ->join('legal_content_locale_versions as review_locale_en', function ($join): void {
                        $join->on('review_locale_en.id', '=', 'review_en.locale_version_id')
                            ->on('review_locale_en.tenant_id', '=', 'review_en.tenant_id')
                            ->on('review_locale_en.version_set_id', '=', 'review_en.version_set_id');
                    })
                    ->whereColumn('review_en.tenant_id', 'v.tenant_id')
                    ->whereColumn('review_en.version_set_id', 'v.id')
                    ->where('review_locale_en.locale', 'en')
                    ->where('review_en.review_dimension', 'legal')
                    ->where('review_en.disposition', 'pass')
                    ->whereColumn('review_en.locale_content_sha256', 'review_locale_en.content_sha256')
                    ->whereColumn('review_en.manifest_sha256', 'v.manifest_sha256');
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('legal_content_reviews as unresolved_issue')
                    ->whereColumn('unresolved_issue.tenant_id', 'v.tenant_id')
                    ->whereColumn('unresolved_issue.version_set_id', 'v.id')
                    ->where('unresolved_issue.disposition', 'issue')
                    ->whereNotExists(function ($resolved): void {
                        $resolved->selectRaw('1')->from('legal_content_reviews as resolution')
                            ->whereColumn('resolution.tenant_id', 'unresolved_issue.tenant_id')
                            ->whereColumn('resolution.version_set_id', 'unresolved_issue.version_set_id')
                            ->whereColumn('resolution.locale_version_id', 'unresolved_issue.locale_version_id')
                            ->whereColumn('resolution.review_dimension', 'unresolved_issue.review_dimension')
                            ->whereColumn('resolution.id', '>', 'unresolved_issue.id')
                            ->where('resolution.disposition', 'pass');
                    });
            })
            ->select([
                'd.slug', 'l.tenant_id', 'l.version_set_id', 'l.locale', 'l.title', 'l.summary', 'l.body', 'l.format_version',
                'l.content_sha256', 'v.manifest_sha256', 'v.revision',
                'p.published_at', 'p.effective_at',
            ]);
    }

    private function publicProjection(object $row): ?array
    {
        if (!is_string($row->summary) || trim($row->summary) === '') {
            return null;
        }

        $localeRows = DB::table('legal_content_locale_versions')
            ->where('tenant_id', (int) $row->tenant_id)
            ->where('version_set_id', (int) $row->version_set_id)
            ->orderBy('locale')
            ->get(['locale', 'title', 'summary', 'body', 'format_version'])
            ->keyBy('locale');

        if (!$localeRows->has('am') || !$localeRows->has('en') || $localeRows->count() !== 2) {
            return null;
        }

        $sectionIdsByLocale = [];
        foreach (['am', 'en'] as $requiredLocale) {
            $snapshot = $localeRows[$requiredLocale];
            if ($snapshot->format_version !== 'legal-sections-v1'
                || !is_string($snapshot->summary) || trim($snapshot->summary) === '') {
                return null;
            }

            try {
                $structured = json_decode((string) $snapshot->body, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }

            if (!is_array($structured) || ($structured['schema'] ?? null) !== 'arna-legal-sections-v1'
                || !is_array($structured['sections'] ?? null) || $structured['sections'] === []) {
                return null;
            }

            $sectionIds = [];
            foreach ($structured['sections'] as $section) {
                if (!is_array($section) || !is_string($section['id'] ?? null)
                    || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $section['id']) !== 1) {
                    return null;
                }
                $sectionIds[] = $section['id'];
            }
            if (count(array_unique($sectionIds)) !== count($sectionIds)) {
                return null;
            }
            $sectionIdsByLocale[$requiredLocale] = $sectionIds;
        }

        if ($sectionIdsByLocale['am'] !== $sectionIdsByLocale['en']) {
            return null;
        }

        try {
            $canonical = LegalContentCanonicalizer::canonicalize([
                'am' => [
                    'title' => $localeRows['am']->title,
                    'summary' => $localeRows['am']->summary,
                    'body' => $localeRows['am']->body,
                    'format_version' => $localeRows['am']->format_version,
                ],
                'en' => [
                    'title' => $localeRows['en']->title,
                    'summary' => $localeRows['en']->summary,
                    'body' => $localeRows['en']->body,
                    'format_version' => $localeRows['en']->format_version,
                ],
            ]);
            if (!hash_equals((string) $row->manifest_sha256, $canonical['manifest_sha256'])
                || !hash_equals((string) $row->content_sha256, $canonical['content_sha256'][$row->locale])) {
                return null;
            }
            $body = json_decode((string) $row->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($body) || ($body['schema'] ?? null) !== 'arna-legal-sections-v1'
            || !isset($body['sections']) || !is_array($body['sections']) || $body['sections'] === []) {
            return null;
        }

        $sections = [];
        foreach ($body['sections'] as $section) {
            if (!is_array($section)
                || !is_string($section['id'] ?? null)
                || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $section['id']) !== 1
                || !is_string($section['heading'] ?? null) || trim($section['heading']) === ''
                || !is_array($section['paragraphs'] ?? null) || $section['paragraphs'] === []) {
                return null;
            }

            foreach ($section['paragraphs'] as $paragraph) {
                if (!is_string($paragraph) || trim($paragraph) === '') {
                    return null;
                }
            }

            $sections[] = [
                'id' => $section['id'],
                'heading' => $section['heading'],
                'paragraphs' => array_values($section['paragraphs']),
            ];
        }

        return [
            'slug' => (string) $row->slug,
            'locale' => (string) $row->locale,
            'title' => (string) $row->title,
            'summary' => (string) $row->summary,
            'version' => (string) $row->revision,
            'content_sha256' => (string) $row->content_sha256,
            'manifest_sha256' => (string) $row->manifest_sha256,
            'published_at' => \Illuminate\Support\Carbon::parse($row->published_at)->utc()->toISOString(),
            'effective_at' => \Illuminate\Support\Carbon::parse($row->effective_at)->utc()->toISOString(),
            'sections' => $sections,
            'related_slugs' => [],
        ];
    }

}
