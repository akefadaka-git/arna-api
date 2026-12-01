# ARNA Finance dimensions and Documents integration baseline

## Scope

This change adds tenant- and legal-entity-scoped accounting dimensions and Finance-owned references to canonical Documents records. It does not replace the canonical FIN-01 entity profile or FIN-02 opening-balance provenance implementation already present on `main`.

## Accounting dimensions

- Supported types are versioned in `dimension_types_v1.php`: department, branch, project, cost center, contract, fund and region.
- Dimensions and values are configured per legal entity. No values are seeded automatically.
- Values support same-dimension parent relationships and effective dates.
- Journal-line assignments are persisted with tenant, legal-entity, journal, line, dimension and value identity enforced by composite foreign keys.
- Draft assignments are mutable only while the journal is a draft. Posted journal assignments and referenced dimension metadata are protected by database triggers.
- A legal entity may mark dimensions as required for posting. Every line must carry every active required dimension before posting.
- Journal creation validates tenant/entity ownership, active status and effective dates. System-generated reversals preserve the original historical assignments through a private service path; the public journal API cannot opt into historical-value bypass.
- The posted-journal outbox advances to schema version 2 and includes the persisted dimension IDs/codes on each line.

## Documents boundary

- Documents remains authoritative for document identity, classification, numbering, issue/void/revoke lifecycle and record metadata.
- Files remains authoritative for binary storage and file versions.
- Finance stores append-only references in `finance_document_links`; it does not allocate document numbers, mutate document lifecycle, copy binaries or issue signatures.
- A link is accepted only for an issued, non-voided, non-revoked document belonging to the same tenant and legal entity, with a registered source-domain/use and a valid canonical document type.
- Link identity is unique and links cannot be updated or deleted.
- The Finance read endpoint returns document metadata and file-version references only; it does not expose binary content or bypass Documents/Files authorization.

## Authorization and activation

- New permissions are `finance.document.view`, `finance.dimension.view` and `finance.dimension.manage`.
- These grants are assigned only to the Finance Manager role. Cashier and Board do not inherit document evidence or dimension-management permissions.
- Cross-domain posting adapters remain inactive. A registry entry is a contract declaration, not approval to post from another domain.
- No direct user grants, wildcard grants, automatic opening balances, production data changes or external provider activation are introduced.

## Verification

The clean-install MySQL workflow runs the dimension lifecycle, journal-line persistence/posting, required-dimension rejection, reversal preservation, domain/document registry and permission catalogue regressions. The same workflow lints the new migrations and core integration services. Merge remains blocked until these checks pass on the exact PR head.
