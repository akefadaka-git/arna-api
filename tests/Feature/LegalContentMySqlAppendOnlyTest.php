<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Database\\QueryException;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Str;
use Tests\\TestCase;

final class LegalContentMySqlAppendOnlyTest extends TestCase
{
    public function test_all_legal_content_ledgers_reject_updates_and_deletes_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL trigger enforcement is exercised by the MySQL security job.');
        }

        $tenantId = 910001;
        $actorId = 910001;
        $documentId = 910001;
        $versionSetId = 910001;
        $localeVersionId = 910001;
        $bindingId = 910001;
        $hash = str_repeat('a', 64);
        $now = now()->format('Y-m-d H:i:s');

        // These are disposable CI rows. Foreign-key checks are disabled only
        // on this test connection so each ledger can be exercised independently.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $rows = [
                'legal_content_version_sets' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'legal_content_document_id' => $documentId, 'revision' => 1,
                    'manifest_sha256' => $hash, 'materiality' => 'minor',
                    'change_summary' => 'Append-only enforcement fixture',
                    'created_by_user_id' => $actorId, 'created_at' => $now,
                ],
                'legal_content_locale_versions' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'version_set_id' => $versionSetId, 'locale' => 'en',
                    'title' => 'Append-only fixture', 'summary' => null,
                    'body' => 'Fixture body', 'format_version' => '1',
                    'content_sha256' => $hash, 'created_by_user_id' => $actorId,
                    'created_at' => $now,
                ],
                'legal_content_events' => [
                    'tenant_id' => $tenantId, 'document_id' => $documentId,
                    'version_set_id' => $versionSetId, 'sequence' => 1,
                    'event_type' => 'fixture', 'from_state' => null, 'to_state' => 'draft',
                    'actor_user_id' => $actorId, 'actor_type' => 'user',
                    'reason' => 'Append-only enforcement fixture', 'metadata' => '{}',
                    'request_id' => null, 'occurred_at' => $now,
                ],
                'legal_content_reviews' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'document_id' => $documentId, 'version_set_id' => $versionSetId,
                    'locale_version_id' => $localeVersionId, 'review_dimension' => 'legal',
                    'disposition' => 'issue', 'reviewer_user_id' => $actorId,
                    'reviewer_capacity' => 'test_reviewer',
                    'reasoned_finding' => 'Append-only enforcement fixture',
                    'issue_severity' => null, 'locale_content_sha256' => $hash,
                    'manifest_sha256' => $hash, 'reviewed_at' => $now,
                ],
                'legal_content_evidence_links' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'document_id' => $documentId, 'version_set_id' => $versionSetId,
                    'evidence_kind' => 'authority_instrument',
                    'description' => 'Append-only enforcement fixture',
                    'file_id' => 910001, 'file_version' => 1,
                    'immutable_file_version_id' => 910001, 'sha256' => $hash,
                    'created_by_user_id' => $actorId, 'created_at' => $now,
                ],
                'legal_authority_bindings' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'governance_authority_grant_id' => 910001,
                    'governance_body_id' => 910001, 'governance_position_id' => 910001,
                    'grantee_person_id' => 910001, 'action' => 'legal_content.review',
                    'source_document_id' => 910001, 'source_evidence_version_id' => 910001,
                    'source_file_id' => 910001, 'source_file_version' => 1,
                    'source_sha256' => $hash, 'source_clause_locator' => 'fixture:1',
                    'created_by_user_id' => $actorId, 'created_at' => $now,
                ],
                'legal_authority_binding_events' => [
                    'tenant_id' => $tenantId, 'authority_binding_id' => $bindingId,
                    'sequence' => 1, 'event_type' => 'fixture',
                    'actor_user_id' => $actorId,
                    'reason' => 'Append-only enforcement fixture',
                    'metadata' => '{}', 'occurred_at' => $now,
                ],
                'legal_content_approval_decisions' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'document_id' => $documentId, 'version_set_id' => $versionSetId,
                    'manifest_sha256' => $hash, 'authority_binding_id' => $bindingId,
                    'actor_user_id' => $actorId, 'decision' => 'fixture',
                    'reason' => 'Append-only enforcement fixture', 'decided_at' => $now,
                    'decision_document_id' => null,
                ],
                'legal_content_publications' => [
                    'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'document_id' => $documentId, 'version_set_id' => $versionSetId,
                    'manifest_sha256' => $hash, 'published_by_user_id' => $actorId,
                    'published_at' => $now, 'publication_channel' => 'fixture',
                ],
            ];

            foreach ($rows as $table => $row) {
                $id = DB::table($table)->insertGetId($row);
                self::assertGreaterThan(0, $id, "Fixture insert failed for {$table}.");

                $triggers = DB::table('information_schema.TRIGGERS')
                    ->where('TRIGGER_SCHEMA', DB::getDatabaseName())
                    ->where('EVENT_OBJECT_TABLE', $table)
                    ->pluck('TRIGGER_NAME')->all();

                self::assertContains($table.'_no_update', $triggers, "Missing MySQL UPDATE guard for {$table}.");
                self::assertContains($table.'_no_delete', $triggers, "Missing MySQL DELETE guard for {$table}.");

                try {
                    DB::table($table)->where('id', $id)->update(['id' => $id]);
                    self::fail("MySQL allowed UPDATE on append-only table {$table}.");
                } catch (QueryException $exception) {
                    self::assertStringContainsString('Legal Content records are append-only', $exception->getMessage());
                }

                try {
                    DB::table($table)->where('id', $id)->delete();
                    self::fail("MySQL allowed DELETE on append-only table {$table}.");
                } catch (QueryException $exception) {
                    self::assertStringContainsString('Legal Content records are append-only', $exception->getMessage());
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
