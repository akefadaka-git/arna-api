<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantContextMiddleware;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class TenantContextServiceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function tenant_context_is_shared_and_cleared_when_the_http_kernel_terminates_a_request(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $context = app(TenantContextService::class);
        $this->assertSame($context, app(TenantContextService::class));
        $this->assertSame($tenant->id, $context->setTenantById($tenant->id)?->id);
        $this->assertSame($tenant->id, $context->getTenantId());

        $kernel = app(HttpKernel::class);
        $this->assertContains(TenantContextMiddleware::class, $kernel->getMiddleware());

        $request = Request::create('/_test/tenant-context-cleanup', 'GET');
        $response = new Response('ok');
        $kernel->terminate($request, $response);

        $this->assertSame($context, app(TenantContextService::class));
        $this->assertNull($context->getTenant());
        $this->assertNull($context->getTenantId());
    }
}
