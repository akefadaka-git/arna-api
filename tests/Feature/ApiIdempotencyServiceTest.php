<?php
declare(strict_types=1);
namespace Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Platform\Idempotency\Services\ApiIdempotencyService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Auth\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;
final class ApiIdempotencyServiceTest extends TestCase
{
    use RefreshDatabase;
    public function test_same_completed_request_reuses_the_original_record(): void
    {
        $tenant=Tenant::factory()->create(); $user=User::factory()->create();
        $service=app(ApiIdempotencyService::class);
        $first=$service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'A']);
        $service->complete($first,201,['id'=>123]);
        $second=$service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'A']);
        self::assertSame($first->id,$second->id);
        self::assertSame(201,$second->response_status);
        self::assertSame(['id'=>123],$second->response_body);
    }
    public function test_reusing_key_for_a_different_request_is_rejected(): void
    {
        $tenant=Tenant::factory()->create(); $user=User::factory()->create();
        $service=app(ApiIdempotencyService::class);
        $service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'A']);
        $this->expectException(ConflictHttpException::class);
        $service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'B']);
    }
    public function test_incomplete_duplicate_is_rejected_until_completed_or_abandoned(): void
    {
        $tenant=Tenant::factory()->create(); $user=User::factory()->create();
        $service=app(ApiIdempotencyService::class);
        $record=$service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'A']);
        $this->expectException(ConflictHttpException::class);
        $service->reserve((int)$tenant->id,(int)$user->id,'shareholder.register','0123456789abcdef',['name'=>'A']);
    }
}
