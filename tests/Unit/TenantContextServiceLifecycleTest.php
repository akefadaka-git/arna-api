<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TenantContextServiceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function tenant_context_is_shared_within_a_lifecycle_and_reset_when_scoped_instances_are_flushed(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $firstLifecycle = app(TenantContextService::class);
        $this->assertSame($firstLifecycle, app(TenantContextService::class));
        $this->assertSame($tenant->id, $firstLifecycle->setTenantById($tenant->id)?->id);
        $this->assertSame($tenant->id, $firstLifecycle->getTenantId());

        // Laravel flushes scoped instances between long-lived worker lifecycles.
        $this->app->forgetScopedInstances();

        $nextLifecycle = app(TenantContextService::class);

        $this->assertNotSame($firstLifecycle, $nextLifecycle);
        $this->assertNull($nextLifecycle->getTenant());
        $this->assertNull($nextLifecycle->getTenantId());
    }
}
