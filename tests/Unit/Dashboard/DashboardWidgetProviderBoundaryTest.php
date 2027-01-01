<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use DateTimeImmutable;
use LogicException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetExecutionAuthorizer;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimeContext;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardWidgetProviderExecutor;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardWidgetProviderRegistry;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class DashboardWidgetProviderBoundaryTest extends TestCase
{
    #[Test]
    public function registry_resolves_only_enabled_server_registered_providers(): void
    {
        $enabled = new DashboardBoundaryFakeProvider('metrics.overview');
        $disabled = new DashboardBoundaryFakeProvider('metrics.disabled');
        $registry = new DashboardWidgetProviderRegistry();

        $registry->register($enabled);
        $registry->register($disabled, enabled: false);

        self::assertSame($enabled, $registry->resolve('metrics.overview'));
        self::assertNull($registry->resolve('metrics.disabled'));
        self::assertNull($registry->resolve('metrics.unknown'));
        self::assertNull($registry->resolve('Metrics.Overview'));
    }

    #[Test]
    public function registry_rejects_duplicate_provider_keys(): void
    {
        $registry = new DashboardWidgetProviderRegistry();
        $registry->register(new DashboardBoundaryFakeProvider('metrics.overview'));

        $this->expectException(LogicException::class);
        $registry->register(new DashboardBoundaryFakeProvider('metrics.overview'), enabled: false);
    }

    #[Test]
    public function unauthorized_widget_never_resolves_or_invokes_a_provider(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $registry = new DashboardWidgetProviderRegistry([$provider]);
        $authorization = new DashboardBoundaryFakeAuthorizer(false);
        $executor = $this->executor($registry, $authorization);

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('Unauthorized widgets must not execute.');
        } catch (AuthorizationException) {
            self::assertSame(1, $authorization->calls);
            self::assertSame(0, $provider->calls);
        }
    }

    #[Test]
    public function authorized_widget_receives_only_the_immutable_server_context_and_a_bounded_value(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $registry = new DashboardWidgetProviderRegistry([$provider]);
        $executor = $this->executor($registry, new DashboardBoundaryFakeAuthorizer(true));

        $result = $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');

        self::assertSame(1, $provider->calls);
        self::assertInstanceOf(DashboardWidgetProviderContext::class, $provider->lastContext);
        self::assertSame(17, $provider->lastContext->tenantId);
        self::assertSame(29, $provider->lastContext->legalEntityId);
        self::assertSame('ETB', $provider->lastContext->currencyCode);
        self::assertSame(['total' => 3, 'labels' => ['a', 'b']], $result->value);
    }

    #[Test]
    public function scope_mismatch_prevents_provider_invocation(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $registry = new DashboardWidgetProviderRegistry([$provider]);
        $executor = $this->executor($registry, new DashboardBoundaryFakeAuthorizer(true));

        try {
            $executor->execute(
                new User(),
                $this->context(tenantId: null, legalEntityId: null, currencyCode: null),
                $this->manifest(),
                'overview.kpi',
            );
            self::fail('A tenant-required widget must reject a platform context.');
        } catch (AuthorizationException) {
            self::assertSame(0, $provider->calls);
        }
    }

    #[Test]
    public function not_applicable_scope_dimensions_are_not_forwarded_to_providers(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $registry = new DashboardWidgetProviderRegistry([$provider]);
        $manifest = $this->manifest();
        $manifest['widgets'][0]['scope']['legal_entity'] = 'not_applicable';
        $manifest['widgets'][0]['scope']['currency'] = 'not_applicable';
        $executor = $this->executor($registry, new DashboardBoundaryFakeAuthorizer(true));

        $executor->execute(new User(), $this->context(), $manifest, 'overview.kpi');

        self::assertSame(17, $provider->lastContext->tenantId);
        self::assertNull($provider->lastContext->legalEntityId);
        self::assertNull($provider->lastContext->currencyCode);
    }

    #[Test]
    public function unknown_provider_fails_closed_after_authorization(): void
    {
        $registry = new DashboardWidgetProviderRegistry();
        $authorization = new DashboardBoundaryFakeAuthorizer(true);
        $executor = $this->executor($registry, $authorization);

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('An unregistered provider must fail closed.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::NotConfigured, $failure->failureCode);
            self::assertSame(1, $authorization->calls);
        }
    }

    #[Test]
    public function provider_overrun_returns_a_safe_timeout_code(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $provider->delayMicroseconds = 5000;
        $executor = new DashboardWidgetProviderExecutor(
            new DashboardFamilyManifestValidator(),
            new DashboardBoundaryFakeAuthorizer(true),
            new DashboardWidgetProviderRegistry([$provider]),
            maxExecutionMilliseconds: 1,
        );

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('An over-budget provider result must be discarded.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::Timeout, $failure->failureCode);
            self::assertSame('Dashboard widget provider failed.', $failure->getMessage());
        }
    }

    #[Test]
    public function provider_exception_does_not_cross_the_boundary(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $provider->failure = new \RuntimeException('secret SQL, credentials and stack details');
        $executor = $this->executor(
            new DashboardWidgetProviderRegistry([$provider]),
            new DashboardBoundaryFakeAuthorizer(true),
        );

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('Provider exceptions must become typed safe failures.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::Failed, $failure->failureCode);
            self::assertSame('Dashboard widget provider failed.', $failure->getMessage());
            self::assertStringNotContainsString('secret SQL', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[Test]
    public function provider_typed_failures_do_not_retain_previous_exceptions(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $provider->failure = new DashboardWidgetProviderFailure(
            DashboardWidgetProviderFailureCode::Failed,
            new \\RuntimeException('sensitive provider internals'),
        );
        $executor = $this->executor(
            new DashboardWidgetProviderRegistry([$provider]),
            new DashboardBoundaryFakeAuthorizer(true),
        );

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('Provider failures must be rewrapped at the boundary.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::Failed, $failure->failureCode);
            self::assertSame('Dashboard widget provider failed.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[Test]
    public function provider_values_cannot_expose_secret_bearing_fields(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $provider->value = ['access_token' => 'never-return-this'];
        $executor = $this->executor(
            new DashboardWidgetProviderRegistry([$provider]),
            new DashboardBoundaryFakeAuthorizer(true),
        );

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('Secret-bearing fields must not cross the provider response boundary.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::Failed, $failure->failureCode);
        }
    }

    #[Test]
    public function unsupported_and_oversized_provider_values_are_rejected(): void
    {
        $provider = new DashboardBoundaryFakeProvider('metrics.overview');
        $provider->value = ['entity' => new \stdClass()];
        $executor = $this->executor(
            new DashboardWidgetProviderRegistry([$provider]),
            new DashboardBoundaryFakeAuthorizer(true),
        );

        try {
            $executor->execute(new User(), $this->context(), $this->manifest(), 'overview.kpi');
            self::fail('Objects must not cross the provider response boundary.');
        } catch (DashboardWidgetProviderFailure $failure) {
            self::assertSame(DashboardWidgetProviderFailureCode::Failed, $failure->failureCode);
        }
    }

    private function executor(
        DashboardWidgetProviderRegistry $registry,
        DashboardWidgetExecutionAuthorizer $authorization,
    ): DashboardWidgetProviderExecutor {
        return new DashboardWidgetProviderExecutor(
            new DashboardFamilyManifestValidator(),
            $authorization,
            $registry,
        );
    }

    private function context(
        ?int $tenantId = 17,
        ?int $legalEntityId = 29,
        ?string $currencyCode = 'ETB',
    ): DashboardRuntimeContext {
        return new DashboardRuntimeContext(
            principalId: 5,
            tenantId: $tenantId,
            legalEntityId: $legalEntityId,
            currencyCode: $currencyCode,
            applicationSlug: 'executive',
            resolvedAt: new DateTimeImmutable('2027-01-01T10:00:00+03:00'),
        );
    }

    private function manifest(): array
    {
        return [
            'schema_version' => '1.1.0',
            'family_id' => 'db02.executive',
            'entry_permission' => 'dashboard.family.view',
            'audiences' => ['executive'],
            'widgets' => [[
                'id' => 'overview.kpi',
                'provider' => 'metrics.overview',
                'permission' => 'dashboard.widget.view',
                'audiences' => ['executive'],
                'scope' => [
                    'tenant' => 'required',
                    'legal_entity' => 'required',
                    'currency' => 'required',
                ],
                'freshness' => ['max_age_seconds' => 60],
                'cache' => ['mode' => 'private_no_store'],
                'empty_state' => 'unavailable',
                'lineage' => [
                    'domain' => 'executive',
                    'source_key' => 'overview',
                    'calculation_version' => 'v1',
                ],
            ]],
        ];
    }
}

final class DashboardBoundaryFakeAuthorizer implements DashboardWidgetExecutionAuthorizer
{
    public int $calls = 0;

    public function __construct(private readonly bool $allowed)
    {
    }

    public function allowsWidget(
        User $user,
        DashboardRuntimeContext $context,
        array $manifest,
        string $widgetId,
    ): bool {
        $this->calls++;

        return $this->allowed;
    }
}

final class DashboardBoundaryFakeProvider implements DashboardWidgetProvider
{
    public int $calls = 0;
    public ?DashboardWidgetProviderContext $lastContext = null;
    public mixed $value = ['total' => 3, 'labels' => ['a', 'b']];
    public ?Throwable $failure = null;
    public int $delayMicroseconds = 0;

    public function __construct(private readonly string $providerKey)
    {
    }

    public function key(): string
    {
        return $this->providerKey;
    }

    public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
    {
        $this->calls++;
        $this->lastContext = $context;
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return DashboardWidgetProviderResult::available($this->value, new DateTimeImmutable());
    }
}
