<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DashboardFamilyManifestValidatorTest extends TestCase
{
    #[Test]
    public function accepts_a_complete_manifest(): void
    {
        $manifest = $this->manifest();
        self::assertSame($manifest, (new DashboardFamilyManifestValidator())->validate($manifest));
    }

    #[Test]
    public function rejects_unsupported_versions(): void
    {
        $manifest = $this->manifest(); $manifest['schema_version'] = '2.0.0';
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function requires_a_valid_family_entry_permission(): void
    {
        $missing = $this->manifest();
        unset($missing['entry_permission']);
        try {
            (new DashboardFamilyManifestValidator())->validate($missing);
            self::fail('A family entry permission is mandatory.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $invalid = $this->manifest();
        $invalid['entry_permission'] = 'not a permission';
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($invalid);
    }

    #[Test]
    public function rejects_unknown_fields(): void
    {
        $manifest = $this->manifest(); $manifest['is_public'] = true;
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function rejects_duplicate_widget_ids(): void
    {
        $manifest = $this->manifest(); $manifest['widgets'][] = $manifest['widgets'][0];
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function rejects_widget_audiences_not_in_family(): void
    {
        $manifest = $this->manifest(); $manifest['widgets'][0]['audiences'] = ['platform_admin'];
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function rejects_public_cache_modes(): void
    {
        $manifest = $this->manifest(); $manifest['widgets'][0]['cache']['mode'] = 'public';
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function rejects_ambiguous_tenant_scope(): void
    {
        $manifest = $this->manifest(); $manifest['widgets'][0]['scope']['tenant'] = 'optional';
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    #[Test]
    public function rejects_negative_freshness(): void
    {
        $manifest = $this->manifest(); $manifest['widgets'][0]['freshness']['max_age_seconds'] = -1;
        $this->expectException(InvalidArgumentException::class);
        (new DashboardFamilyManifestValidator())->validate($manifest);
    }

    private function manifest(): array
    {
        return [
            'schema_version' => '1.1.0',
            'family_id' => 'db02.executive',
            'entry_permission' => 'dashboard.executive.view',
            'audiences' => ['ceo', 'president'],
            'widgets' => [[
                'id' => 'finance.trial_balance',
                'provider' => 'finance.trial_balance',
                'permission' => 'finance.report.trial_balance.view',
                'audiences' => ['ceo'],
                'scope' => ['tenant' => 'required', 'legal_entity' => 'required', 'currency' => 'required'],
                'freshness' => ['max_age_seconds' => 3600],
                'cache' => ['mode' => 'private_no_store'],
                'empty_state' => 'unavailable',
                'lineage' => ['domain' => 'finance', 'source_key' => 'trial_balance', 'calculation_version' => 'v1'],
            ]],
        ];
    }
}
