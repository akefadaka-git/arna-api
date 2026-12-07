<?php

declare(strict_types=1);

namespace Tests\Unit;

use MaaleArna\Arna\Core\Exceptions\TenantException;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Mockery;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TenantContextServiceTest extends TestCase
{
    #[Test]
    public function database_lookup_failure_is_reported_as_tenant_context_unavailable(): void
    {
        $databaseFailure = new RuntimeException('Database connection refused.');

        DB::shouldReceive('table')
            ->once()
            ->with('tenants')
            ->andThrow($databaseFailure);

        Log::shouldReceive('error')
            ->once()
            ->with(
                'Tenant lookup failed because the data store is unavailable',
                Mockery::on(static function (array $context): bool {
                    return ($context['tenant_id'] ?? null) === 42
                        && ($context['exception'] ?? null) === RuntimeException::class;
                }),
            );

        try {
            (new TenantContextService())->setTenantById(42);
            $this->fail('A database failure must not be treated as a missing tenant.');
        } catch (TenantException $exception) {
            $this->assertSame(
                TenantException::ERROR_TENANT_CONTEXT_UNAVAILABLE,
                $exception->getErrorCode(),
            );
            $this->assertSame(503, $exception->getHttpStatusCode());
            $this->assertSame($databaseFailure, $exception->getPrevious());
        }
    }

    #[Test]
    public function tenant_exception_preserves_public_error_code_and_native_exception_code(): void
    {
        $previous = new RuntimeException('Underlying failure.');

        $exception = new TenantException(
            'Tenant context unavailable.',
            TenantException::ERROR_TENANT_CONTEXT_UNAVAILABLE,
            503,
            17,
            $previous,
        );

        $this->assertSame(
            TenantException::ERROR_TENANT_CONTEXT_UNAVAILABLE,
            $exception->getErrorCode(),
        );
        $this->assertSame(503, $exception->getHttpStatusCode());
        $this->assertSame(17, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }
}
