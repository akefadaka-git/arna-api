<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DocumentWorkspaceApiContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_workspace_routes_are_registered_inside_tenant_membership_and_permission_gates(): void
    {
        $expected = [
            'api.documents.categories' => 'auth.permission:documents.view',
            'api.documents.issuers' => 'auth.permission:documents.create',
            'api.documents.templates.index' => 'auth.permission:documents.view',
            'api.documents.templates.store' => 'auth.permission:documents.templates.manage',
            'api.documents.templates.publish' => 'auth.permission:documents.templates.manage',
            'api.documents.workflows.index' => 'auth.permission:documents.view',
            'api.documents.workflows.store' => 'auth.permission:documents.create',
            'api.documents.workflows.show' => 'auth.permission:documents.view',
            'api.documents.workflows.content.update' => 'auth.permission:documents.update',
            'api.documents.workflows.preview' => 'auth.permission:documents.view',
            'api.documents.workflows.submit' => 'auth.permission:documents.submit',
        ];

        foreach ($expected as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}.");
            $middleware = $route->middleware();
            self::assertContains('tenant.membership', $middleware, "{$name} must be tenant scoped.");
            self::assertContains($permission, $middleware, "{$name} must have its action-specific permission.");
        }
    }

    public function test_template_and_content_revision_schema_is_installed_with_tenant_boundaries(): void
    {
        self::assertTrue(Schema::hasTable('document_templates'));
        self::assertTrue(Schema::hasColumns('document_templates', [
            'tenant_id', 'legal_entity_id', 'document_type_number', 'template_key',
            'version', 'field_schema', 'layout', 'status', 'created_by', 'published_by',
        ]));

        self::assertTrue(Schema::hasTable('document_content_revisions'));
        self::assertTrue(Schema::hasColumns('document_content_revisions', [
            'tenant_id', 'workflow_id', 'revision', 'template_id', 'template_version',
            'content', 'content_sha256', 'created_by', 'created_at',
        ]));

        self::assertTrue(Schema::hasTable('document_content_submissions'));
        self::assertTrue(Schema::hasColumns('document_content_submissions', [
            'tenant_id', 'workflow_id', 'content_revision_id', 'submission_sequence', 'file_id',
            'file_version', 'file_sha256', 'content_sha256', 'submitted_by', 'submitted_at',
        ]));
    }

    public function test_document_category_endpoint_rejects_anonymous_access(): void
    {
        $this->getJson('/api/documents/categories')->assertUnauthorized();
    }
}
