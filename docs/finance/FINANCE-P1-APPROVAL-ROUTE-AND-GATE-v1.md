# ARNA Finance — P1 approval route and technical gate

**Version:** 1.0.0  
**Status:** A3 technical control package; corporate approval authority unresolved  
**Baseline:** main `911c286aa639e157dfe681d2424e6996727bb6aa`; Finance P0 candidate `dd1755cc97c5a071b0af5335da834eea8441946a`

## 1. Determination: no lawful final approver can yet be named

The Owner-approved provisional control matrix `ARNA-GOV-MAT-PSC-001-AM` v0.2.0 records that its approval establishes control principles only. It expressly does not create or verify Board, General Assembly, executive or committee authority; monetary limits; bank signatures; appointments; quorum; or delegation. Its authority hierarchy defers to applicable law, operative constitutional instruments and duly adopted resolutions.

The document approval authority matrix independently records financial reports, journal support and financial statements as unresolved and says Governance permissions do not grant Finance approval authority. The bylaw scan has signatures/stamps but is image-only and not authenticated for currentness; the matched certified Memorandum/Articles, amendments and current adopted financial delegations/resolutions have not been verified.

Therefore the route cannot safely assign the Owner, General Manager, Board, Finance Manager, administrator or any named person as final approver. This is not a refusal to implement the workflow; it is the required authority boundary.

## 2. Authorized approval route — evidence-first sequence

1. **Corporate Secretary / legally authorized records custodian (preparer only):** assemble certified current Memorandum and Articles, amendments, operative bylaws, current Board and General Assembly resolutions/minutes, appointments and financial signing/delegation instruments. The records custodian does not gain approval power by preparing the package.
2. **Qualified Ethiopian corporate counsel (verification):** confirm currentness, registration/operative status, statutory reservations, competent corporate organ, quorum/voting requirements, delegability, office-holder mandates and any joint-signature requirements. Counsel verifies; counsel does not replace the corporate decision-maker.
3. **Authority determination:** produce a source-cited matrix mapping each Finance decision to the competent organ/office under those verified instruments. Where the matter is reserved to the General Assembly, route it there; where validly delegated to the Board or an officer, use only that evidenced delegation. No hierarchy is presumed.
4. **Qualified accounting and tax review:** prepare accounting framework, CoA, currency/FX, fiscal calendar, tax, loan and shareholder accounting recommendations. Reviewers provide professional analysis, not corporate adoption.
5. **Competent corporate approval:** the organ/office identified in step 3 adopts each policy through the legally required meeting, quorum, vote and signed resolution or policy instrument. Record decision ID, exact approved version/hash, effective date, scope and signatories.
6. **Independent evidence verification:** verify the signed decision, authority source, approver mandate, quorum/sequence, effective period, conflicts and separation of duties. Approval and implementation permissions remain separate.
7. **Technical activation review:** Finance policy gate evaluates all required approvals, entity mappings, control-account designations and reconciliation evidence. Missing, expired, conflicting or out-of-scope evidence blocks activation.

No approval route is active until steps 1–3 have produced a verified competent-authority matrix. A chat instruction, Owner architecture approval, role slug, application permission, draft framework or scanned signature alone is not a corporate resolution.

## 3. Required Finance approval packages

The machine-readable register is `arna_core/src/Domains/Finance/Config/finance_policy_approval_requirements_v1.php`. It defines 11 independent gates:

- Corporate authority and financial delegation.
- Accounting basis and reporting framework.
- Chart of Accounts and control-account classification.
- Legal-entity and tenant mapping.
- Functional/reporting currency, precision, rounding and FX.
- Fiscal year, accounting periods and close/reopen authority.
- Ethiopian tax and statutory treatment.
- Journal preparation, review, approval, posting and reversal.
- Loan principal, interest, penalties, impairment and write-off.
- Share capital, share premium, subscriptions, transfers and dividends.
- Opening balances, cutover and source-to-GL control totals.

The register names evidence required but deliberately does not nominate a legal approving body where the governing source is unverified.

## 4. Technical gate contract

`FinancePolicyApprovalGate` evaluates the 11 requirements. A requirement can pass only when:

- The decision is final and has a stable reference.
- The exact decision document/version is SHA-256 bound.
- The authority instrument is separately referenced and SHA-256 bound.
- An approver actor and office are recorded.
- Approval and effective dates are valid.
- A trusted authority resolver independently verifies the source instrument, competent body/office, approver mandate, scope, signatures, quorum/sequence, conflicts and delegation.

The supplied approval record cannot self-assert authority. The default resolver is `UnresolvedFinanceApprovalAuthorityResolver`, which always returns unresolved until the certified instrument register and adopted resolutions are reconciled and a trusted resolver is implemented. Therefore the current gate is intentionally closed for every policy requirement.

## 5. Safety invariants

- Existing `finance_entity_profiles` remain setup-required/pending when accounting basis, reporting currency, fiscal calendar, tax policy or approval provenance is absent.
- The 79-account CoA remains a structural technical catalogue, not an adopted production posting chart.
- Control-account named owners remain null and designation status pending.
- Wallet, Loan and Shareholder posting adapters remain inactive.
- Inbox events remain quarantined unless an already-authorized workflow resolves them; this package does not create journals.
- No historical bylaws capital values are loaded as opening balances.
- No approval is inferred from the Owner-approved provisional governance control matrix or the Finance A1 architecture approval.
- This package does not change production data, run migrations, seed the CoA, merge to `main`, or deploy.

## 6. Verification scope

Unit tests cover missing evidence, self-asserted authority, incomplete/hashless evidence, and expired approvals. A4 must additionally test resolver integration against certified authority records, tenant isolation, concurrency, revocation, supersession, conflicting decisions, segregation of duties and every adapter activation path before any release.

## 7. Current disposition

The approval route is established as a conditional, evidence-first corporate route; the actual competent approving organ remains **UNRESOLVED / BLOCKED** pending certified instruments and adopted resolutions. The technical approval gate is implemented fail-closed. No corporate policy is approved by this code or document.
