<?php
declare(strict_types=1);
namespace Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Platform\Events\Models\DomainEventOutbox;
use MaaleArna\Arna\Core\Platform\Events\Services\DomainEventOutboxService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;
final class DomainEventOutboxTest extends TestCase
{
    use RefreshDatabase;
    public function test_event_is_persisted_with_stable_identity_and_claimed_once_per_claim(): void
    {
        $tenant=Tenant::factory()->create();
        $service=app(DomainEventOutboxService::class);
        $event=$service->append((int)$tenant->id,'Shareholder',(string)42,'shareholder.registered',1,['shareholder_id'=>42]);
        self::assertSame('pending',$event->status);
        self::assertSame(1,$event->schema_version);
        $claimed=$service->claim(10);
        self::assertCount(1,$claimed);
        self::assertSame('processing',DomainEventOutbox::query()->findOrFail($event->id)->status);
        self::assertSame(1,DomainEventOutbox::query()->findOrFail($event->id)->attempts);
        self::assertCount(0,$service->claim(10));
    }
    public function test_failed_delivery_can_be_released_for_retry(): void
    {
        $service=app(DomainEventOutboxService::class);
        $event=$service->append(null,'FinanceJournal','JRN-1','finance.journal.posted',1,['journal_id'=>'JRN-1']);
        $service->claim();
        $event->refresh();
        $service->releaseForRetry($event,'temporary provider failure',30);
        self::assertSame('pending',$event->fresh()->status);
        self::assertSame('temporary provider failure',$event->fresh()->last_error);
    }
    public function test_event_type_must_be_stable_and_schema_version_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(DomainEventOutboxService::class)->append(null,'X','1','Bad Event Type',0,[]);
    }
}
