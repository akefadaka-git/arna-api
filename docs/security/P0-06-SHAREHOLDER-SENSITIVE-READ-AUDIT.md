# P0-06 — Shareholder sensitive-read audit policy and implementation

**Approval:** Owner-authorized on 2027-01-02.  
**Scope:** Shareholder register, share-holding and certificate list/detail reads.

## Required audit coverage

After tenant resolution, object/collection authorization, tenant ownership checks and successful data retrieval, append one audit_logs row for:

- Shareholder register list and detail reads.
- Share-holding list and detail reads.
- Share-certificate list and detail reads.

The row records only the authenticated actor ID, trusted tenant ID, action, resource type/ID, request correlation ID and result count. The metadata object contains only result_count. IP address, user agent, query/search filters, request bodies, returned personal/financial values and serialized resources are excluded.

The shareholder /me identity endpoint, global reference data and search filters are outside this sensitive-read event scope. Failed, unauthorized, cross-tenant and not-found reads do not emit successful-read events.

## Persistence failure semantics

- Ordinary read audit is best-effort. A persistence outage is logged without sensitive exception text and does not fail an otherwise authorized read.
- Security-critical tenant membership, role and authorization mutations must persist their security event in the same transaction as the state change. A null/failed event write aborts the transaction.
- This policy does not change the separate immutable audit-ledger contract or authorize production database operations.

## Implementation notes

ShareholderReadAuditService writes directly to the existing append-only audit_logs table rather than using the legacy AuditService, whose generic behavior adds request IP/user-agent and has an audit feature-flag short circuit. The dedicated writer deliberately limits persisted attributes to this approved scope.

Tests assert all six successful list/detail surfaces, actor/tenant/request/resource/count fields, absence of response payload and request metadata, /me exclusion, best-effort behavior when the audit writer fails, and no success-audit rows for denied or cross-tenant reads. The existing TenantMembershipLifecycleTest also verifies rollback when a required security event cannot be persisted; the current TenantAccessManagementService role-permission mutation applies the same transactional fail-closed check.
