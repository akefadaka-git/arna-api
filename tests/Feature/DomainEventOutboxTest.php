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
    public function test_event_is_persisted_and_claimed_with_a_lease_token(): void
    {
        $tenant=Tenant::factory()->create(); $service=app(DomainEventOutboxService::class);
        $event=$service->append((int)$tenant->id,'Shareholder','42','shareholder.registered',1,['shareholder_id'=>42]);
        $claimed=$service->claim(10);
        self::assertCount(1,$claimed);
        self::assertSame('processing',$claimed[0]->status);
        self::assertNotNull($claimed[0]->claim_token);
        self::assertSame(1,$claimed[0]->attempts);
        self::assertCount(0,$service->claim(10));
        $service->markDelivered($claimed[0]);
        self::assertSame('delivered',DomainEventOutbox::query()->findOrFail($event->id)->status);
    }
    public function test_retry_releases_a_lease_and_records_the_failure(): void
    {
        $service=app(DomainEventOutboxService::class);
        $service->append(null,'FinanceJournal','JRN-1','finance.journal.posted',1,['journal_id'=>'JRN-1']);
        $claimed=$service->claim();
        $service->releaseForRetry($claimed[0],'temporary provider failure',30);
        $retry=DomainEventOutbox::query()->findOrFail($claimed[0]->id);
        self::assertSame('pending',$retry->status);
        self::assertNull($retry->claim_token);
        self::assertSame('temporary provider failure',$retry->last_error);
    }
    public function test_stale_processing_lease_can_be_reclaimed(): void
    {
        $service=app(DomainEventOutboxService::class);
        $service->append(null,'FinanceJournal','JRN-2','finance.journal.posted',1,['journal_id'=>'JRN-2']);
        $first=$service->claim();
        DomainEventOutbox::query()->whereKey($first[0]->id)->update(['locked_at'=>now()->subMinutes(10)]);
        $second=$service->claim(10,300);
        self::assertCount(1,$second);
        self::assertNotSame($first[0]->claim_token,$second[0]->claim_token);
        self::assertSame(2,$second[0]->attempts);
    }
    public function test_event_type_must_be_stable_and_schema_version_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(DomainEventOutboxService::class)->append(null,'X','1','Bad Event Type',0,[]);
    }
}
