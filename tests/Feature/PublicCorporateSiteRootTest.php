<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class PublicCorporateSiteRootTest extends TestCase
{
    private string $indexPath;

    private ?string $originalIndex = null;

    private bool $indexOriginallyExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexPath = public_path('index.html');
        $this->indexOriginallyExisted = is_file($this->indexPath);

        if ($this->indexOriginallyExisted) {
            $contents = file_get_contents($this->indexPath);
            $this->originalIndex = $contents === false ? null : $contents;
        }

        @unlink($this->indexPath);
    }

    protected function tearDown(): void
    {
        @unlink($this->indexPath);

        if ($this->indexOriginallyExisted && $this->originalIndex !== null) {
            file_put_contents($this->indexPath, $this->originalIndex);
        }

        parent::tearDown();
    }

    public function test_root_serves_the_installed_corporate_site_entry(): void
    {
        file_put_contents($this->indexPath, '<!doctype html><html><body><div id="app">ARNA corporate site</div></body></html>');

        $response = $this->get('/');

        $response->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('ARNA corporate site');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    public function test_corporate_deep_links_resolve_to_the_same_spa_entry(): void
    {
        file_put_contents($this->indexPath, '<!doctype html><html><body><div id="app">ARNA corporate site</div></body></html>');

        $this->get('/am/about-arna')
            ->assertOk()
            ->assertSee('ARNA corporate site');
    }

    public function test_api_health_route_is_not_intercepted_by_the_spa_fallback(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok');
    }

    public function test_unknown_api_paths_keep_the_canonical_json_not_found_response(): void
    {
        $this->getJson('/api/not-a-real-endpoint')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'ROUTE_NOT_FOUND');
    }

    public function test_missing_corporate_site_artifact_returns_a_clear_service_unavailable_fallback(): void
    {
        $this->get('/')
            ->assertStatus(503)
            ->assertSee('ARNA corporate website')
            ->assertSee('package is not installed');
    }
    public function test_api_fallback_uses_the_canonical_shared_platform_brand_assets(): void
    {
        $response = $this->get('/');

        $response->assertStatus(503)
            ->assertSee('https://www.maalearna.com.et/logo.png')
            ->assertSee('https://www.maalearna.com.et/favicon.png')
            ->assertSee('ARNA API | ዓርና')
            ->assertDontSee('/arna-logo.svg')
            ->assertDontSee('/favicon.svg');
    }

}
