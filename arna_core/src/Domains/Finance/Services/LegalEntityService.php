<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Finance\Events\LegalEntityCreated;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceEntityProfile;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;

/**
 * Owns legal-entity write invariants for the Finance domain.
 *
 * HTTP requests validate payload shape; this service normalizes values,
 * applies tenant scope, and persists changes transactionally. Database
 * constraints remain authoritative for concurrent uniqueness checks.
 *
 * Authorization is intentionally outside this service and must be enforced
 * by the route/controller policy boundary before calling it.
 */
final class LegalEntityService
{
    /**
     * Create a legal entity for an already-resolved tenant.
     *
     * @param array<string, mixed> $data Validated request data.
     */
    public function create(int $tenantId, array $data, int $actorId): LegalEntity
    {
        if ($tenantId < 1) {
            abort(403, 'A resolved tenant context is required.');
        }

        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $nameEn = trim((string) ($data['name_en'] ?? ''));
        $nameAm = isset($data['name_am']) ? trim((string) $data['name_am']) : null;
        $currency = strtoupper(trim((string) ($data['base_currency'] ?? 'ETB')));

        if ($code === '' || $nameEn === '') {
            throw ValidationException::withMessages([
                'code' => [__('finance::validation.legal_entity_code_required')],
                'name_en' => [__('finance::validation.legal_entity_name_en_required')],
            ]);
        }

        if ($currency !== 'ETB') {
            throw ValidationException::withMessages([
                'base_currency' => [__('finance::validation.base_currency_must_be_etb')],
            ]);
        }

        if (array_key_exists('accounting_profile', $data) && !is_array($data['accounting_profile'])) {
            throw ValidationException::withMessages(['accounting_profile' => ['Accounting profile must be an object.']]);
        }
        $profile = $data['accounting_profile'] ?? [];
        $basis = strtolower(trim((string) ($profile['accounting_basis'] ?? 'accrual')));
        $functionalCurrency = strtoupper(trim((string) ($profile['functional_currency'] ?? $currency)));
        $reportingCurrency = strtoupper(trim((string) ($profile['reporting_currency'] ?? $functionalCurrency)));
        $calendarSystem = strtolower(trim((string) ($profile['calendar_system'] ?? 'gregorian')));
        $month = isset($profile['fiscal_year_start_month']) ? (int) $profile['fiscal_year_start_month'] : null;
        $day = isset($profile['fiscal_year_start_day']) ? (int) $profile['fiscal_year_start_day'] : null;

        if ($basis !== 'accrual' || $functionalCurrency !== $currency || $reportingCurrency !== $functionalCurrency || $calendarSystem !== 'gregorian') {
            throw ValidationException::withMessages([
                'accounting_profile' => ['Only accrual accounting, entity-functional currency reporting, and Gregorian stored dates are currently supported.'],
            ]);
        }
        if (($month === null) !== ($day === null) || ($month !== null && ($month < 1 || $month > 12 || $day < 1 || $day > 31 || !checkdate($month, $day, 2023)))) {
            throw ValidationException::withMessages([
                'accounting_profile.fiscal_year_start' => ['Fiscal-year start month and day must both be omitted or form a valid calendar date.'],
            ]);
        }

        try {
            return DB::transaction(function () use ($tenantId, $code, $nameAm, $nameEn, $currency, $actorId, $basis, $functionalCurrency, $reportingCurrency, $calendarSystem, $month, $day): LegalEntity {
                $entity = LegalEntity::query()->create([
                    'tenant_id' => $tenantId,
                    'code' => $code,
                    'name_am' => $nameAm === '' ? null : $nameAm,
                    'name_en' => $nameEn,
                    'base_currency' => $currency,
                    'status' => 'active',
                ]);
                FinanceEntityProfile::query()->create([
                    'tenant_id' => $tenantId,
                    'legal_entity_id' => $entity->id,
                    'accounting_basis' => $basis,
                    'functional_currency' => $functionalCurrency,
                    'reporting_currency' => $reportingCurrency,
                    'fiscal_year_start_month' => $month,
                    'fiscal_year_start_day' => $day,
                    'calendar_system' => $calendarSystem,
                    'status' => $month === null ? 'setup_required' : 'active',
                ]);
                event(new LegalEntityCreated($entity, $actorId));
                return $entity;
            });
        } catch (QueryException $exception) {
            // The tenant/code unique index is the race-safe authority. Convert
            // duplicate-key failures into the same field-level API contract.
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            $message = strtolower($exception->getMessage());
            $isUniqueViolation = (
                in_array($sqlState, ['23000', '23505'], true)
                || in_array($driverCode, [19, 1062, 2601, 2627], true)
            ) && (
                str_contains($message, 'unique')
                || str_contains($message, 'duplicate')
            );

            if ($isUniqueViolation && str_contains($message, 'legal_entities')) {
                throw ValidationException::withMessages([
                    'code' => [__('finance::validation.legal_entity_code_unique')],
                ]);
            }

            throw $exception;
        }
    }
}
