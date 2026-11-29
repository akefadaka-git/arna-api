# Finance accounting profile and opening-balance provenance contract

## Accounting profile

Each legal entity has exactly one finance_entity_profiles row scoped by
tenant_id and legal_entity_id.

- accounting_basis is accrual, the currently supported ledger basis.
- functional_currency equals legal_entities.base_currency.
- reporting_currency equals functional currency until an approved FX/reporting
  contract is implemented.
- calendar_system is gregorian; stored ledger dates remain Gregorian.
  Ethiopian-calendar conversion is a presentation adapter, not a second date
  authority.
- fiscal_year_start_month and fiscal_year_start_day are either both null or a
  valid month/day pair. Null means setup_required, not an assumed January fiscal
  year. A configured pair means active.

Entity creation and profile creation are one database transaction. The
profile's tenant/entity pair is immutable by foreign key and unique constraint.

## Opening-balance provenance

An opening-balance draft has exactly one journal_opening_balance_provenance
row. It records tenant, legal entity, journal, source-record type/reference,
effective date, currency, creator, evidence reference, and evidence SHA-256.
The source-record type must be an enabled external JournalSourceType. Before a draft is created, the registered authoritative source resolver must prove that the referenced source exists in the tenant and has an approved mapping to the requested legal entity. Unsupported or unregistered source types fail closed. The source-record pair is unique within the tenant/legal entity; the journal
has a one-to-one provenance record. The journal date and currency are copied
from the validated journal header. Evidence is required and provenance is
append-only on MySQL.

OpeningBalanceService::createDraft delegates line/account/date validation and
exact decimal balancing to JournalEntryService, then attaches provenance and
marks the draft opening_balance in the same outer transaction. It never posts.
The normal explicit posting workflow remains authoritative.
