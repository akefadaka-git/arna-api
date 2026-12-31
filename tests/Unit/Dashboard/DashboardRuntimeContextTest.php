<?php

declare(strict_types=1);

namespace Tests\\Unit\\Dashboard;

use DateTimeImmutable;
use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Dashboard\\Security\\DashboardRuntimeContext;
use PHPUnit\\Framework\\Attributes\\Test;
use PHPUnit\\Framework\\TestCase;

final class DashboardRuntimeContextTest extends TestCase
{
    #[Test]
    public function accepts_a_complete_immutable_context(): void
    {
        $context = new DashboardRuntimeContext(
            principalId: 7,
            tenantId: 11,
            legalEntityId: 19,
            currencyCode: 'ETB',
            applicationSlug: 'finance',
            resolvedAt: new DateTimeImmutable('2026-12-31T10:00:00+03:00'),
        );

        self::assertSame(7, $context->principalId);
        self::assertSame(11, $context->tenantId);
        self::assertSame(19, $context->legalEntityId);
        self::assertSame('ETB', $context->currencyCode);
        self::assertSame('finance', $context->applicationSlug);
        self::assertTrue((new \\ReflectionClass($context))->isReadOnly());
    }

    #[Test]
    public function rejects_entity_scope_without_tenant(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DashboardRuntimeContext(7, null, 19, 'ETB', null, new DateTimeImmutable());
    }

    #[Test]
    public function rejects_currency_without_entity_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DashboardRuntimeContext(7, 11, null, 'ETB', null, new DateTimeImmutable());
    }

    #[Test]
    public function rejects_invalid_currency_and_application_identifiers(): void
    {
        try {
            new DashboardRuntimeContext(7, 11, 19, 'etb', null, new DateTimeImmutable());
            self::fail('Currency identifiers must be uppercase ISO codes.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        new DashboardRuntimeContext(7, 11, null, null, 'Finance App', new DateTimeImmutable());
    }
}
