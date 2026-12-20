# Governance Forms — Sequential Implementation Baseline

**Status:** Revised execution baseline, 20 December 2026  
**Scope authority:** Frozen 18-form election inventory  
**Execution rule:** One form at a time; no parallel implementation of later forms.

## 1. Canonical inventory

The approved inventory remains exactly 18 forms. A ledger proposal or implementation reference to a Form 20 does not amend this scope.

1. Director Candidate Nomination
2. Candidate Application Receipt
3. Candidate Eligibility Verification
4. Final Candidate List Approval
5. Ballot Paper
6. Vote Counting Sheet
7. Election Results Certification
8. Election Report and Minutes
9. Director Handover
10. Shareholder Attendance Register
11. Proxy Authorization Form
12. Complaint and Appeal Form
13. Additional Evidence Submission
14. Director Acceptance and Conflict-of-Interest Declaration
15. Election Committee Appointment and Responsibility Record
16. Election Meeting Notice and Agenda
17. Shareholders’ Meeting Resolution Record
18. Board Chairperson Election Minutes

## 2. Sequential delivery protocol

For form N, complete and record all stages below before opening form N+1:

- **A1 — Contract freeze:** approved purpose, authority, who completes/signs, exact field sequence, bilingual labels, paper layout, digital behavior, lifecycle states, and dependencies.
- **A2 — Existing-state audit:** inspect current API routes/controllers/services/models/migrations/permissions/events, ARNA canonical-domain integration, frontend page/components/API client, route guards, navigation links, print/export, and tests. Mark each item present, partial, missing, or blocked with exact evidence.
- **A3 — Gap-only implementation:** preserve valid existing behavior and assertions; change only demonstrated gaps. Keep API and App branches paired and isolated from unrelated work.
- **A4 — Exact-SHA verification:** API lint, focused feature tests, MySQL clean-install/migrations and full required API suite; App typecheck/build/contract/browser tests; verify API/App compatibility at the exact paired SHAs. Record run IDs, status, artifacts and test counts.
- **A5 — Acceptance gate:** confirm manual/printable and digital field parity, route and navigation reachability, permission enforcement in both UI and API, persistence/read-back, auditability, tenant isolation, bilingual behavior and failure states. Do not advance while any required gate is failed, skipped without approval, or unverified.

## 3. Mandatory cross-form requirements

Every form must have:
- a printable/manual representation and a digital representation with identical field order and meaning;
- one authoritative API contract and persistent ARNA-domain integration, reusing canonical People, Shareholder, Governance, File and other domain records rather than creating duplicate registries;
- reachable frontend routes and contextual navigation links with permission gates;
- server-side authentication, tenant scoping, authorization, validation, idempotency or concurrency controls where applicable, audit events and persisted read-back;
- Amharic and English labels and usable validation, loading, empty, error, forbidden and conflict states;
- automated contract and behavior tests, including print/manual parity and exact-SHA evidence.

## 4. Current execution position

**Active form: Form 01 — Director Candidate Nomination.**

Prior implementation evidence exists in API PR #366 and App PR #260. The current-main audit confirms the canonical People/Shareholder-backed API workflow, tenant-scoped persistence, nomination idempotency, receipt state, route registration, guarded admin election navigation and an existing Form 01 contract test. This does not by itself certify the current candidate SHA or all acceptance criteria.

The current sequential branch pair is:
- API: `feat/governance-forms-sequential-form01`
- App: `feat/governance-forms-sequential-form01`

The App branch adds a printable Form 01 preview and a contract assertion for that behavior. This is a gap remediation, not a declaration that Form 01 has passed A4. Form 01 remains active until exact-SHA API/App verification and the complete acceptance checklist pass.

## 5. Change and release boundaries

- Keep all work on the isolated sequential Form 01 branches and draft PRs.
- Do not merge, deploy, access production, run production migrations, or alter production data without explicit authorization.
- Do not advance to Form 02 merely because implementation files exist; require the Form 01 acceptance gate.
- Do not expand the inventory without a separately approved scope change.
