<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Calendar\Services\CalendarNotificationReminderAdapter;
use MaaleArna\Arna\Core\Calendar\Services\CalendarOrganizationActivityAdapter;
use MaaleArna\Arna\Core\Calendar\Services\CalendarTaskDeadlineAdapter;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNotificationDeliveryService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class TenantContextServiceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function tenant_context_and_dependent_adapters_are_scoped_and_cleared_at_request_termination(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $context = app(TenantContextService::class);
        $deadlineAdapter = app(CalendarTaskDeadlineAdapter::class);
        $notificationAdapter = app(CalendarNotificationReminderAdapter::class);
        $organizationAdapter = app(CalendarOrganizationActivityAdapter::class);
        $shareholderDelivery = app(ShareholderNotificationDeliveryService::class);

        $this->assertSame($context, app(TenantContextService::class));
        $this->assertSame($deadlineAdapter, app(CalendarTaskDeadlineAdapter::class));
        $this->assertSame($notificationAdapter, app(CalendarNotificationReminderAdapter::class));
        $this->assertSame($organizationAdapter, app(CalendarOrganizationActivityAdapter::class));
        $this->assertSame($shareholderDelivery, app(ShareholderNotificationDeliveryService::class));
        $this->assertSame($tenant->id, $context->setTenantById($tenant->id)?->id);
        $this->assertSame($tenant->id, $context->getTenantId());

        $kernel = app(HttpKernel::class);
        $request = Request::create('http://localhost/_test/tenant-context-cleanup', 'GET');
        $response = $kernel->handle($request);
        $this->assertNull($context->getTenant());
        $this->assertNull($context->getTenantId());

        $context->setTenantById($tenant->id);
        $kernel->terminate($request, $response);

        $this->assertNull($context->getTenant());
        $this->assertNull($context->getTenantId());

        // Simulate Laravel flushing scoped instances for the next worker lifecycle.
        $this->app->forgetScopedInstances();

        $nextContext = app(TenantContextService::class);
        $this->assertNotSame($context, $nextContext);
        $this->assertNull($nextContext->getTenant());

        $this->assertNotSame($deadlineAdapter, app(CalendarTaskDeadlineAdapter::class));
        $this->assertNotSame($notificationAdapter, app(CalendarNotificationReminderAdapter::class));
        $this->assertNotSame($organizationAdapter, app(CalendarOrganizationActivityAdapter::class));
        $this->assertNotSame($shareholderDelivery, app(ShareholderNotificationDeliveryService::class));
    }
}
