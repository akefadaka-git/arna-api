<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use Tests\TestCase;

final class ApplicationAccessRouteBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function registerFinanceBoundaryRoute(): void
    {
        Route::middleware('auth.application:finance')
            ->get('/__acceptance/application-boundary/finance', static fn () => response()->json([
                'success' => true,
                'application' => 'finance',
            ]));
    }

    private function financeApplication(): PlatformApplication
    {
        return PlatformApplication::query()->create([
            'name_am' => 'ፋይናንስ',
            'name_en' => 'Finance',
            'slug' => 'finance',
            'domain' => 'finance.example.test',
            'is_active' => true,
        ]);
    }

    private function grantFinanceApplicationAccess(User $user, PlatformApplication $application, string $slug = 'app.finance.access'): void
    {
        $permission = Permission::query()->create([
            'name_am' => 'የመተግበሪያ መዳረሻ',
            'name_en' => 'Application access',
            'slug' => $slug,
            'scope' => 'application',
            'application_id' => $application->id,
            'is_active' => true,
        ]);

        $user->permissions()->attach($permission->id);
    }

    public function test_finance_application_route_rejects_unauthenticated_requests(): void
    {
        $this->financeApplication();
        $this->registerFinanceBoundaryRoute();

        $this->getJson('/__acceptance/application-boundary/finance')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'AUTH_UNAUTHENTICATED');
    }

    public function test_finance_application_route_denies_a_user_without_finance_access(): void
    {
        $this->financeApplication();
        $adminApplication = PlatformApplication::query()->create([
            'name_am' => 'አድሚኒስትሬሽን',
            'name_en' => 'Administration',
            'slug' => 'admin',
            'domain' => 'admin.example.test',
            'is_active' => true,
        ]);
        $user = User::factory()->create(['is_active' => true]);
        $this->grantFinanceApplicationAccess($user, $adminApplication, 'app.admin.access');
        Sanctum::actingAs($user);
        $this->registerFinanceBoundaryRoute();

        $this->getJson('/__acceptance/application-boundary/finance')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_APPLICATION_DENIED');
    }

    public function test_finance_application_route_allows_only_the_matching_application_grant(): void
    {
        $application = $this->financeApplication();
        $user = User::factory()->create(['is_active' => true]);
        $this->grantFinanceApplicationAccess($user, $application);
        Sanctum::actingAs($user);
        $this->registerFinanceBoundaryRoute();

        $this->getJson('/__acceptance/application-boundary/finance')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('application', 'finance');
    }
}
