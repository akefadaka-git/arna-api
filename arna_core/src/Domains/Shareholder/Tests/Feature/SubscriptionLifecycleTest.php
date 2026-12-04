<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscriptionEvent;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\SubscriptionService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_founder_subscription_snapshots_confirmed_pricing_and_transitions_without_issuing_shares(): void
    {
        [$tenant, $actor, $shareholder, $class] = $this->fixture('subscription-tenant', 'FOUNDERS');
        $service = app(SubscriptionService::class);
        $subscription = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 10, 'sub-test-001');

        $this->assertSame('100000.0000', $subscription->capital_amount);
        $this->assertSame('5000.0000', $subscription->service_fee_amount);
        $this->assertSame('100.0000', $subscription->registration_fee_amount);
        $this->assertSame('105100.0000', $subscription->total_amount);
        $this->assertSame('draft', $subscription->status);
        $this->assertSame('D10-SUBSCRIPTION-PRICING-1.0', $subscription->pricing_snapshot['policy_version']);

        $replayed = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 10, 'sub-test-001');
        $this->assertSame($subscription->id, $replayed->id);
        $this->assertSame(1, $subscription->events()->count(), 'An idempotent replay must not duplicate the creation event.');

        $submitted = $service->submit($tenant->id, $subscription->id, $actor);
        $this->assertSame((int) $actor->id, (int) $submitted->submitted_by);
        $this->assertNotNull($submitted->submitted_at);
        $this->assertSame('submitted', $submitted->status);

        $accepted = $service->accept($tenant->id, $subscription->id, $actor);
        $this->assertSame('accepted', $accepted->status);
        $this->assertSame(0, ShareHolding::query()->count(), 'Accepting a subscription must not mutate the ownership ledger.');

        $events = $service->findForTenant($tenant->id, $subscription->id)->events;
        $this->assertSame([1, 2, 3], $events->pluck('sequence')->all());
        $this->assertSame(['created', 'submitted', 'accepted'], $events->pluck('event_type')->all());
        $this->assertSame(['draft', 'submitted', 'accepted'], $events->pluck('to_status')->all());
    }

    public function test_ordinary_subscription_has_no_registration_fee_and_idempotency_key_cannot_be_reused_for_different_input(): void
    {
        [$tenant, $actor, $shareholder, $class] = $this->fixture('ordinary-subscription-tenant', 'STANDARD');
        $service = app(SubscriptionService::class);
        $subscription = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 2, 'sub-test-002');

        $this->assertSame('0.0000', $subscription->registration_fee_amount);
        $this->assertSame('21000.0000', $subscription->total_amount);

        try {
            $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 3, 'sub-test-002');
            $this->fail('A reused idempotency key with changed input must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }
    }

    public function test_rejected_subscription_records_reason_and_rejects_invalid_follow_up_transition(): void
    {
        [$tenant, $actor, $shareholder, $class] = $this->fixture('rejected-subscription-tenant', 'STANDARD');
        $service = app(SubscriptionService::class);
        $subscription = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 1);
        $service->submit($tenant->id, $subscription->id, $actor);

        $rejected = $service->reject($tenant->id, $subscription->id, $actor, 'Supporting documents are incomplete.');
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame('Supporting documents are incomplete.', $rejected->review_reason);

        $event = $rejected->events()->where('event_type', 'rejected')->first();
        $this->assertNotNull($event);
        $this->assertSame('submitted', $event->from_status);
        $this->assertSame('rejected', $event->to_status);
        $this->assertSame('Supporting documents are incomplete.', $event->reason);

        $this->expectException(ValidationException::class);
        $service->accept($tenant->id, $subscription->id, $actor);
    }

    public function test_subscription_events_are_append_only_and_tenant_scoped(): void
    {
        [$tenant, $actor, $shareholder, $class] = $this->fixture('event-owner-tenant', 'STANDARD');
        [$otherTenant, $otherActor] = $this->otherTenant('event-other-tenant');
        $service = app(SubscriptionService::class);
        $subscription = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 1);

        $this->assertNotNull($service->findForTenant($tenant->id, $subscription->id));

        try {
            $service->findForTenant($otherTenant->id, $subscription->id);
            $this->fail('A subscription must not be readable from another tenant.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertTrue(true);
        }

        $event = $subscription->events()->firstOrFail();
        try {
            $event->update(['reason' => 'tampered']);
            $this->fail('Subscription events must reject updates.');
        } catch (LogicException $exception) {
            $this->assertSame('Share subscription events are append-only.', $exception->getMessage());
        }

        try {
            $event->delete();
            $this->fail('Subscription events must reject deletion.');
        } catch (LogicException $exception) {
            $this->assertSame('Share subscription events are append-only.', $exception->getMessage());
        }

        $this->assertSame(1, $subscription->events()->count());
        $this->assertNotSame((int) $actor->id, (int) $otherActor->id);
    }


    public function test_database_rejects_subscription_events_with_a_mismatched_tenant(): void
    {
        [$tenant, $actor, $shareholder, $class] = $this->fixture('event-tenant-integrity', 'STANDARD');
        [$otherTenant] = $this->otherTenant('event-tenant-integrity-other');
        $subscription = app(SubscriptionService::class)->createDraft(
            $tenant->id,
            $actor,
            $shareholder->id,
            $class->id,
            1,
        );

        $this->expectException(\Illuminate\Database\QueryException::class);

        ShareSubscriptionEvent::create([
            'tenant_id' => $otherTenant->id,
            'share_subscription_id' => $subscription->id,
            'sequence' => 2,
            'event_type' => 'forged',
            'from_status' => 'draft',
            'to_status' => 'submitted',
            'actor_user_id' => $actor->id,
            'occurred_at' => now(),
        ]);
    }


    public function test_database_rejects_subscriptions_with_a_shareholder_from_another_tenant(): void
    {
        [, $actor, $shareholder, $class] = $this->fixture('subscription-tenant-owner', 'STANDARD');
        [$otherTenant] = $this->otherTenant('subscription-tenant-mismatch');

        $this->expectException(\Illuminate\Database\QueryException::class);

        \MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscription::create([
            'tenant_id' => $otherTenant->id,
            'shareholder_id' => $shareholder->id,
            'share_class_id' => $class->id,
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'requested_quantity' => 1,
            'nominal_value' => '10000.0000',
            'currency' => 'ETB',
            'capital_amount' => '10000.0000',
            'service_fee_rate' => '0.0500',
            'service_fee_amount' => '500.0000',
            'registration_fee_amount' => '0.0000',
            'total_amount' => '10500.0000',
            'pricing_policy_version' => 'D10-SUBSCRIPTION-PRICING-1.0',
            'pricing_snapshot' => ['policy_version' => 'D10-SUBSCRIPTION-PRICING-1.0'],
            'status' => 'draft',
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Shareholder, 3: ShareClass}
     */
    private function fixture(string $slug, string $classCode): array
    {
        $tenant = Tenant::create([
            'slug' => $slug,
            'name_am' => 'የሙከራ ተቋም',
            'name_en' => $slug,
            'domain' => $slug.'.example.test',
            'is_active' => true,
        ]);
        $actor = User::factory()->create(['default_tenant_id' => $tenant->id]);
        $shareholder = Shareholder::create([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am' => 'ሙከራ',
            'is_active' => true,
        ]);
        $class = ShareClass::create([
            'code' => $classCode,
            'name_am' => $classCode === 'FOUNDERS' ? 'መስራች' : 'መደበኛ',
            'name_en' => $classCode,
            'par_value' => '10000.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
        ]);

        return [$tenant, $actor, $shareholder, $class];
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function otherTenant(string $slug): array
    {
        $tenant = Tenant::create([
            'slug' => $slug,
            'name_am' => 'ሌላ ተቋም',
            'name_en' => $slug,
            'domain' => $slug.'.example.test',
            'is_active' => true,
        ]);

        return [$tenant, User::factory()->create(['default_tenant_id' => $tenant->id])];
    }
}
