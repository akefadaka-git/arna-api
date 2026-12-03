<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\SubscriptionService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_founder_subscription_snapshots_confirmed_pricing_and_transitions_without_issuing_shares(): void
    {
        $tenant = Tenant::create([
            'slug' => 'subscription-tenant',
            'name_am' => 'የሙከራ ተቋም',
            'name_en' => 'Subscription Tenant',
            'domain' => 'subscription.example.test',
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
            'code' => 'FOUNDERS',
            'name_am' => 'መስራች',
            'name_en' => 'Founders',
            'par_value' => '10000.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
        ]);

        $service = app(SubscriptionService::class);
        $subscription = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 10, 'sub-test-001');

        $this->assertSame('100000.0000', $subscription->capital_amount);
        $this->assertSame('5000.0000', $subscription->service_fee_amount);
        $this->assertSame('100.0000', $subscription->registration_fee_amount);
        $this->assertSame('105100.0000', $subscription->total_amount);
        $this->assertSame('draft', $subscription->status);

        $replayed = $service->createDraft($tenant->id, $actor, $shareholder->id, $class->id, 10, 'sub-test-001');
        $this->assertSame($subscription->id, $replayed->id);

        $submitted = $service->submit($tenant->id, $subscription->id, $actor);
        $this->assertSame((int) $actor->id, (int) $submitted->submitted_by);
        $this->assertNotNull($submitted->submitted_at);
        $this->assertSame('submitted', $submitted->status);

        $accepted = $service->accept($tenant->id, $subscription->id, $actor);
        $this->assertSame('accepted', $accepted->status);
        $this->assertSame(0, \MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding::query()->count());
    }

    public function test_ordinary_subscription_has_no_registration_fee_and_idempotency_key_cannot_be_reused_for_different_input(): void
    {
        $tenant = Tenant::create([
            'slug' => 'ordinary-subscription-tenant',
            'name_am' => 'የሙከራ ተቋም',
            'name_en' => 'Ordinary Subscription Tenant',
            'domain' => 'ordinary-subscription.example.test',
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
            'code' => 'STANDARD',
            'name_am' => 'መደበኛ',
            'name_en' => 'Ordinary',
            'par_value' => '10000.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
        ]);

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
}
