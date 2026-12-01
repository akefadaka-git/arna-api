<?php

declare(strict_types=1);

namespace App\Domain\Identity;

use InvalidArgumentException;

/**
 * Validates an authoritative identity/shareholder import manifest.
 *
 * This class is deliberately side-effect free: it never opens a database
 * connection and cannot create or modify production records.
 */
final class ProductionIdentityManifest
{
    private const ENTITY_TYPES = [
        'individual', 'company', 'trust', 'cooperative', 'government', 'religious_body',
    ];

    private const DISPOSITIONS = ['insert', 'link', 'skip'];

    /**
     * @param array<mixed> $records
     * @return array{valid: bool, errors: list<string>, counts: array<string, int>}
     */
    public function validate(array $records): array
    {
        $errors = [];
        $seenSourceKeys = [];
        $seenShareholderNumbers = [];
        $counts = ['insert' => 0, 'link' => 0, 'skip' => 0];

        if ($records === []) {
            $errors[] = 'Manifest must contain at least one record.';
        }

        foreach ($records as $index => $record) {
            $row = $index + 1;
            if (! is_array($record)) {
                $errors[] = "Record {$row}: expected an object.";
                continue;
            }

            foreach (['source_reference', 'source_record_key', 'shareholder_number', 'disposition', 'reason', 'evidence_reference'] as $field) {
                if (! isset($record[$field]) || ! is_string($record[$field]) || trim($record[$field]) === '') {
                    $errors[] = "Record {$row}: {$field} must be a non-empty string.";
                }
            }
            if (! isset($record['record_type']) || ! is_string($record['record_type']) || trim($record['record_type']) === '') {
                $errors[] = "Record {$row}: record_type must be a non-empty string.";
            }
            if (! isset($record['tenant_id']) || ! is_int($record['tenant_id'])) {
                $errors[] = "Record {$row}: tenant_id must be an integer.";
            }
            $type = $record['record_type'] ?? null;
            if (! is_string($type) || ! in_array($type, self::ENTITY_TYPES, true)) {
                $errors[] = "Record {$row}: record_type is not an approved ShareholderType.";
            }

            $disposition = $record['disposition'] ?? null;
            if (! is_string($disposition) || ! in_array($disposition, self::DISPOSITIONS, true)) {
                $errors[] = "Record {$row}: disposition must be insert, link, or skip.";
            } else {
                $counts[$disposition]++;
            }

            $tenantKey = isset($record['tenant_id']) ? (string) $record['tenant_id'] : '';
            $sourceReferenceKey = isset($record['source_reference']) ? (string) $record['source_reference'] : '';
            $sourceKey = isset($record['source_record_key']) ? (string) $record['source_record_key'] : '';
            $compositeSourceKey = $tenantKey . '|' . $sourceReferenceKey . '|' . $sourceKey;
            if ($sourceKey !== '') {
                if (isset($seenSourceKeys[$compositeSourceKey])) {
                    $errors[] = "Record {$row}: duplicate source_record_key '{$sourceKey}' for this tenant and source reference.";
                }
                $seenSourceKeys[$compositeSourceKey] = true;
            }

            $shareholderNumber = isset($record['shareholder_number']) ? (string) $record['shareholder_number'] : '';
            $compositeShareholderNumber = $tenantKey . '|' . $shareholderNumber;
            if ($shareholderNumber !== '') {
                if (isset($seenShareholderNumbers[$compositeShareholderNumber])) {
                    $errors[] = "Record {$row}: duplicate shareholder_number '{$shareholderNumber}' in this tenant.";
                }
                $seenShareholderNumbers[$compositeShareholderNumber] = true;
            }

            $tenantId = $record['tenant_id'] ?? null;
            if (! is_int($tenantId) || $tenantId < 1) {
                $errors[] = "Record {$row}: tenant_id must be a positive integer.";
            }

            foreach (['existing_user_id', 'existing_person_id', 'existing_shareholder_id', 'representative_user_id'] as $idField) {
                if (array_key_exists($idField, $record) && $record[$idField] !== null
                    && (! is_int($record[$idField]) || $record[$idField] < 1)) {
                    $errors[] = "Record {$row}: {$idField} must be null or a positive integer.";
                }
            }

            $nameLimits = [
                'first_name_am' => 100, 'first_name_en' => 100,
                'father_name_am' => 100, 'father_name_en' => 100,
                'grandfather_name_am' => 100, 'grandfather_name_en' => 100,
                'entity_name_am' => 200, 'entity_name_en' => 200,
            ];
            foreach ($nameLimits as $nameField => $maxLength) {
                if (array_key_exists($nameField, $record) && $record[$nameField] !== null
                    && (! is_string($record[$nameField]) || mb_strlen($record[$nameField]) > $maxLength)) {
                    $errors[] = "Record {$row}: {$nameField} must be a string of at most {$maxLength} characters.";
                }
            }

            if ($type === 'individual') {
                if ($this->hasName($record, ['entity_name_am', 'entity_name_en'])) {
                    $errors[] = "Record {$row}: individual records cannot contain legal-entity names.";
                }
                if (! $this->hasName($record, ['first_name_am', 'father_name_am', 'grandfather_name_am', 'first_name_en', 'father_name_en', 'grandfather_name_en'])) {
                    $errors[] = "Record {$row}: individual requires at least one name component.";
                }
                if (! empty($record['representative_user_id'])) {
                    $errors[] = "Record {$row}: individual cannot use representative_user_id.";
                }
            } else {
                if ($this->hasName($record, ['first_name_am', 'father_name_am', 'grandfather_name_am', 'first_name_en', 'father_name_en', 'grandfather_name_en'])) {
                    $errors[] = "Record {$row}: legal entities cannot contain natural-person name fields.";
                }
                if (! $this->hasName($record, ['entity_name_am', 'entity_name_en'])) {
                    $errors[] = "Record {$row}: legal entity requires an Amharic or English entity name.";
                }
            }

            if ($disposition === 'insert' && $type === 'individual' && empty($record['existing_user_id'])) {
                $errors[] = "Record {$row}: individual shareholder insertion requires an existing_user_id; accounts are never provisioned.";
            }
            if ($disposition === 'insert' && $type !== 'individual' && empty($record['representative_user_id'])) {
                $errors[] = "Record {$row}: legal-entity shareholder insertion requires an existing representative_user_id.";
            }
            if ($disposition === 'link' && ($type !== 'individual' || empty($record['existing_person_id']) || empty($record['existing_shareholder_id']))) {
                $errors[] = "Record {$row}: link disposition requires an individual record with explicit existing_person_id and existing_shareholder_id.";
            }
            if ($type !== 'individual' && (! empty($record['existing_user_id']) || ! empty($record['existing_person_id']))) {
                $errors[] = "Record {$row}: legal entities cannot carry direct User or natural-person references.";
            }
            if ($disposition === 'link' && ! empty($record['existing_user_id'])) {
                $errors[] = "Record {$row}: link disposition uses the existing shareholder and Person account relationship, not existing_user_id.";
            }
            foreach (['source_reference', 'source_record_key', 'evidence_reference'] as $boundedField) {
                if (isset($record[$boundedField]) && is_string($record[$boundedField]) && mb_strlen($record[$boundedField]) > 191) {
                    $errors[] = "Record {$row}: {$boundedField} exceeds 191 characters.";
                }
            }
            if (isset($record['reason']) && is_string($record['reason']) && mb_strlen($record['reason']) > 500) {
                $errors[] = "Record {$row}: reason exceeds 500 characters.";
            }
            if (isset($record['shareholder_number']) && is_string($record['shareholder_number'])) {
                if (! preg_match('/^SH-(\\d+)$/', $record['shareholder_number'], $numberParts)
                    || strlen($numberParts[1]) > 18) {
                    $errors[] = "Record {$row}: shareholder_number must use the established SH-numeric format with at most 18 digits.";
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'counts' => $counts,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $fields
     */
    private function hasName(array $record, array $fields): bool
    {
        foreach ($fields as $field) {
            if (isset($record[$field]) && is_string($record[$field]) && trim($record[$field]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Decode and validate a JSON manifest without performing any writes.
     *
     * @return array{valid: bool, errors: list<string>, counts: array<string, int>}
     */
    public function validateJson(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Manifest is not valid JSON.', previous: $exception);
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new InvalidArgumentException('Manifest root must be a JSON array of records.');
        }

        return $this->validate($decoded);
    }
}
