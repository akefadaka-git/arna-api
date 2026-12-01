<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Identity\ProductionIdentityManifest;
use InvalidArgumentException;
use Tests\TestCase;

final class ProductionIdentityManifestTest extends TestCase
{
    public function test_accepts_a_complete_individual_record_without_creating_accounts(): void
    {
        $result = (new ProductionIdentityManifest())->validate([[
            'source_reference' => 'shareholder-register/rev-2026-01',
            'source_record_key' => 'REG-001',
            'record_type' => 'individual',
            'tenant_id' => 1,
            'shareholder_number' => 'SH-9001',
            'existing_user_id' => 1,
            'first_name_am' => 'ሀና',
            'disposition' => 'insert',
            'reason' => 'Authoritative register import',
            'evidence_reference' => 'board-resolution/2026-01',
        ]]);

        $this->assertTrue($result['valid']);
        $this->assertSame(['insert' => 1, 'link' => 0, 'skip' => 0], $result['counts']);
    }

    public function test_rejects_duplicate_source_keys_and_register_numbers(): void
    {
        $record = [
            'source_reference' => 'register/rev-1',
            'source_record_key' => 'ROW-1',
            'record_type' => 'individual',
            'tenant_id' => 1,
            'shareholder_number' => 'SH-1',
            'first_name_en' => 'A',
            'disposition' => 'skip',
            'reason' => 'Already reconciled',
            'evidence_reference' => 'evidence-1',
        ];

        $result = (new ProductionIdentityManifest())->validate([$record, $record]);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('duplicate source_record_key', implode(' ', $result['errors']));
        $this->assertStringContainsString('duplicate shareholder_number', implode(' ', $result['errors']));
    }

    public function test_rejects_legal_entity_without_entity_name(): void
    {
        $result = (new ProductionIdentityManifest())->validate([[
            'source_reference' => 'register/rev-1',
            'source_record_key' => 'ROW-2',
            'record_type' => 'company',
            'tenant_id' => 1,
            'shareholder_number' => 'SH-2',
            'disposition' => 'insert',
            'reason' => 'Import',
            'evidence_reference' => 'resolution-1',
        ]]);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('legal entity requires', implode(' ', $result['errors']));
    }

    public function test_rejects_individual_insert_without_an_existing_account(): void
    {
        $record = [
            'source_reference' => 'register/rev-1',
            'source_record_key' => 'ROW-3',
            'record_type' => 'individual',
            'tenant_id' => 1,
            'shareholder_number' => 'SH-3',
            'first_name_en' => 'A',
            'disposition' => 'insert',
            'reason' => 'Import',
            'evidence_reference' => 'evidence-3',
        ];

        $result = (new ProductionIdentityManifest())->validate([$record]);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('existing_user_id', implode(' ', $result['errors']));
    }

    public function test_rejects_link_without_both_existing_person_and_shareholder_ids(): void
    {
        $record = [
            'source_reference' => 'register/rev-1',
            'source_record_key' => 'ROW-4',
            'record_type' => 'individual',
            'tenant_id' => 1,
            'shareholder_number' => 'SH-4',
            'first_name_en' => 'A',
            'disposition' => 'link',
            'reason' => 'Link',
            'evidence_reference' => 'evidence-4',
        ];

        $result = (new ProductionIdentityManifest())->validate([$record]);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('existing_person_id', implode(' ', $result['errors']));
        $this->assertStringContainsString('existing_shareholder_id', implode(' ', $result['errors']));
    }

    public function test_rejects_non_array_manifest_root(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ProductionIdentityManifest())->validateJson('{"source_record_key":"ROW-1"}');
    }
}
