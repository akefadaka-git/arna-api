# Governance sequence status amendment — 20 December 2026

> **Controlling amendment:** This status block supersedes the historical Form 01-only active-scope snapshot and any text below that says Form 02 is blocked. It does not change the approved 24-form inventory or renumber any form.

## Accepted baseline — Form 02

Form 02 — Candidate Application Receipt and Verification — has passed its accepted implementation/CI evidence gate. Preserve this exact App–API pair as immutable:
- App: `akefadaka-git/arna-app`, PR #278, SHA `b501f1e469167eb99ef48ef8791fae92f07b8d14` (draft, unmerged).
- API: `akefadaka-git/arna-api`, PR #396, SHA `56f26a0a394606d24c1d3ed1092efd3e15ba3dbc` (draft, unmerged).
- App browser workflow #50622283118 succeeded on the exact App SHA.
- Exact App–API integration workflow #50622288927 succeeded on both exact SHAs; API focused regression: 25 tests, 160 assertions.
- This acceptance is implementation/CI-evidence level only. No merge, deployment, production migration, or production-data change is authorized.

## Active scope — Form 03

Form 03 — Candidate Eligibility Verification / `BOARD-FORM-03` — is now the next sequential form. Form 01 and Form 02 are historical completed sequence entries for purposes of this delivery order. Form 04 and Form 05 remain blocked until Form 03 passes its own complete acceptance gate.

Current exact candidate pair for Form 03 verification:
- API candidate: `akefadaka-git/arna-api`, draft PR #397, latest SHA `95d1a2accb137ec7c7661d2daf17ef260a974a3e`.
- App candidate: `akefadaka-git/arna-app`, draft PR #280, verified head SHA `70510257c6d5b7b641fce5d2b131f1b989b3950b`.
- The API candidate is based on main `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e`; the App candidate is based on main `a1bcafe76d179f5d13278017b9603952f97cc285` (Form 03 implementation merged in App PR #262).
- API focused Form 03 MySQL run #50636174365 succeeded on API SHA `95d1a2accb137ec7c7661d2daf17ef260a974a3e`; job #156245800296 passed exact-SHA assertion, clean MySQL migrations, focused authorization/persistence/security regressions, migration idempotence and evidence upload. Artifact #17371765137, SHA-256 `66293be1596dc6ee1dd6a690a4dc7892e56f323af7886156897394d25b87c2aa`.
- App exact-pair run #50636182052 succeeded on App SHA `70510257c6d5b7b641fce5d2b131f1b989b3950b`, pinning API SHA `95d1a2accb137ec7c7661d2daf17ef260a974a3e`. Job #156255868900 passed exact-pair SHA/contract assertions, fresh API MySQL migration and focused API tests, App contract verification, Chromium decision/recusal/print acceptance, migration idempotence and evidence upload. Artifact #17371582813, SHA-256 `8dbc951af3c6705dcbd9cc3462bb617fca7c6525910027c729858deaf0278375`.
- App frontend run #50636182016 succeeded on App SHA `70510257c6d5b7b641fce5d2b131f1b989b3950b`; job #156245826855 passed typecheck/build and the Form 03, localization, security, browser, accessibility and five-platform build gates. Artifacts include frontend build #17371638528 and localization inventory #17371232900.
- The earlier fixture defect was repaired without changing production authorization: the evidence-owning manager is authenticated before the fixture attaches the manager-owned evidence. All three fresh validations above now pass. Form 03 remains subject to the separate legal-validation and bilingual field-label/manual-digital parity gates below; passing CI alone does not authorize acceptance.
## Form 03 acceptance gaps and legal boundary

- **Passed on the current exact pair:** API HTTP authorization and persistence, tenant/security and evidence-ownership regressions, recusal/separation-of-duties, version-conflict and immutable-decision coverage; clean MySQL migration and idempotence.
- **Passed on the current exact pair:** App contract checks and real Chromium decision, recusal, permission-gate and print acceptance; exact App/API SHA compatibility and frontend typecheck/build/browser/accessibility gates.
- **A5 parity audit completed — FAIL:** the dedicated Form 03 component is Amharic-only; the inspected browser test verifies Amharic labels only. Multiple paper/digital mismatches were recorded, including absent English labels/print mode, reviewer identity/signature/date print treatment, and missing document-control/approving-authority fields. Full field-by-field matrix and file-level source references: `docs/governance/forms/BOARD-FORM-03-BILINGUAL-PARITY-AND-LEGAL-HANDOFF.md`.
- **Legal handoff prepared — awaiting authorized reviewer:** no controlled registered memorandum/articles, current bylaws/election regulations, applicable legal source schedule, or approved authority resolutions were present in the inspected Form 03 materials. No eligibility criterion or legal approval has been inferred. The handoff includes the source-document checklist and reviewer disposition/signature fields.
- **Final Form 03 decision: WITHHELD — NOT ACCEPTED.** CI gates passed, but bilingual/manual-digital parity failed and legal validation remains outstanding. Form 04 must not start before both gates are closed and any resulting code changes pass new exact-SHA verification.

## Release boundary

All Form 03 work remains on isolated branches and draft PRs. No merge, deployment, production access, production migration, or production-data change is authorized.

---

# Governance Forms — Sequential Implementation Baseline

**Status:** Corrected execution baseline — 20 December 2026  
**Scope authority:** 24-form inventory approved 19 December 2026  
**Execution rule:** One form at a time, in the exact approved order. Form N+1 remains blocked until Form N passes its full acceptance gate.

## 1. Authoritative 24-form inventory

This inventory supersedes the obsolete 18-form list. Preserve this exact sequence and purpose; do not add, omit, merge, or renumber forms.

1. Director Candidate Nomination and Consent
2. Candidate Application Receipt and Verification
3. Candidate Eligibility Verification
4. Public Notice and Objections
5. Objection Investigation and Decision
6. Final Candidate List
7. Voting Record
8. Election Result Verification
9. Director Appointment and Commencement
10. First Board Meeting
11. Conflict of Interest and Confidentiality
12. Board Meeting Notice and Attendance
13. Board Decision and Action Register
14. Board Performance Evaluation
15. Delegation and Signature Authority
16. Procurement
17. Risk and Internal Control
18. Audit Corrective Action Follow-up
19. Asset Protection
20. Board Meeting Minutes
21. Financial Monitoring
22. Legal and Regulatory Compliance
23. Related-Party and Conflict Approval
24. Annual Work Plan and Performance

## 2. Mandatory numbering reconciliation

The earlier 18-form implementation assigned Form 04 to final candidate-list approval. That is not the current approved sequence:
- Current Form 04 is **Public Notice and Objections**.
- Current Form 05 is **Objection Investigation and Decision**.
- Current Form 06 is **Final Candidate List**.

Existing final-candidate-list implementation work must be audited and preserved as Form 06 functionality where it matches the approved purpose. Do not relabel its routes, API resources, data, or UI as Form 04. Form 04 and Form 05 require their own purpose-specific contracts and acceptance checks when their turns arrive. This reconciliation does not authorize implementing either before Form 01 passes.

## 3. Sequential delivery protocol

For each form N, complete all stages before starting N+1:

- **A1 — Contract freeze:** freeze purpose, legal/organizational authority, actors, exact field sequence, who completes/signs, bilingual labels, paper layout, digital behavior, lifecycle states, validation, evidence, and dependencies.
- **A2 — Existing-state audit:** inspect API routes/controllers/services/models/migrations/policies/permissions/events, ARNA canonical-domain integration and persistence, frontend page/components/API client, router and route guards, navigation links, print/manual output, localization, and tests. Mark each item present, partial, missing, or blocked with file-level evidence.
- **A3 — Gap-only implementation:** preserve valid existing behavior and assertions; implement only demonstrated gaps. Keep API and App work isolated to the active form and paired by exact SHA.
- **A4 — Exact-SHA verification:** API lint, focused feature tests, clean-install migrations and MySQL acceptance, required full API suite; App typecheck/build/contract/browser tests; exact App/API pair compatibility. Record exact SHAs, run IDs, states, artifacts, test counts, failures, errors, and skips.
- **A5 — Acceptance gate:** verify manual/print and digital field parity; routes and navigation; UI and server permission enforcement; canonical ARNA persistence/read-back; tenant isolation; auditability; bilingual behavior; validation and failure states; regression safety. Do not advance while any required gate is failed, skipped without approval, or unverified.

## 4. Mandatory cross-form requirements

Every form must provide:
- printable/manual and digital representations with identical field order and meaning;
- one authoritative API contract and persistent ARNA-domain integration, reusing canonical People, Shareholder, Governance, File and other domain records rather than creating duplicate registries;
- reachable frontend routes and contextual navigation links with permission gates;
- server-side authentication, tenant scoping, authorization, validation, idempotency/concurrency controls where applicable, audit events and persisted read-back;
- Amharic and English labels and usable loading, empty, error, forbidden, validation and conflict states;
- automated contract and behavior tests, including paper/digital parity and exact-SHA evidence.

## 5. Form 01 — active scope

**Approved title:** Director Candidate Nomination and Consent.

Existing implementation evidence:
- API PR #366 and App PR #260 were previously merged and provide the established nomination workflow.
- Current-main audit identified canonical Person/Shareholder-backed candidate and nominator selection, nomination persistence, idempotency, receipt state, API route registration, guarded admin election workspace/navigation, and frontend contract coverage.
- API PR #394 adds an authenticated HTTP persistence regression for manually entered candidate/nominator fields. This test addition still requires focused execution on the final paired SHA.
- App PR #277 adds blank paper and completed-form print views in Amharic and English. Its paper field sequence, consent/signature completeness, print isolation, and actual browser behavior still require acceptance verification.

Sequential working branches:
- API: `feat/governance-forms-sequential-form01`
- App: `feat/governance-forms-sequential-form01`

Current candidate SHAs at this baseline revision:
- API: `2d286148625e4836f12dc884273ae25e20ff1366`
- App: `dccc83816cf6e6e3ef6d96c85437984d5c42a87d`

Observed validation evidence (not final acceptance):
- API exact-SHA candidate-intake/MySQL workflow #50591751630 completed successfully on the API candidate SHA; its job reports lint, empty-MySQL migrations, candidate intake/eligibility, nomination-race, committee-conflict/tenant-security, lifecycle regressions, migration idempotence, and security advisory gate all passed.
- API full PHPUnit workflow #50591751650 failed on merge commit `1f9e4aa677bcdcdaac1aef20ccb0ce729eda8d32`: 2,488 tests, 10,667 assertions, 14 failures, 2 errors, 38 skips. The reported failures/errors are in `Tests.Feature.AdminTenantAccessHttpTest`; they are not Form 01 test failures by name. Preserve the JUnit/log evidence and investigate separately; do not weaken assertions or classify this as a Form 01 pass.
- App frontend verification #50591826075 completed successfully on the App candidate SHA.
- App/API account-pair workflow #50591826071 completed successfully, but it is an account/notification integration gate, not Form 01 nomination print/persistence acceptance.

Latest candidate revision (20 December 2026):
- API SHA `2d286148625e4836f12dc884273ae25e20ff1366` adds authenticated HTTP read-back assertions for candidate and nominator form fields, plus HTTP 403 checks preventing an ordinary shareholder from searching/selecting another shareholder as nominator.
- App SHA `dccc83816cf6e6e3ef6d96c85437984d5c42a87d` adds a real Vue-component Chromium fixture/spec for Amharic blank printing, completed-form print styling, signed-field submission, saved receipt display, and saved receipt printing. It also fixes the saved-receipt print guard.
- Prior API exact-SHA MySQL verification #50592798031 succeeded on preceding API SHA `b24f75b403a86b321492a43b0a0f66eb7998b251`: 25 candidate intake/eligibility tests (158 assertions), 1 parallel nomination-race test (5 assertions), 5 committee-security tests (21 assertions), and 16 lifecycle tests (106 assertions). Fresh MySQL migration, migration idempotence, and Composer advisory checks passed. Artifact #17353490498, SHA-256 `ce5f8ff2f379bc36e694e34ecbbda05c712b585cd91af4813014d86377b70ae7`.
- That earlier API evidence is not exact-SHA proof for the new API test additions. The exact-SHA candidate intake run #50594668905 was cancelled after the API branch advanced; AGE candidate intake run #50594668960 is pending on current SHA. A4.1 isolated MySQL run #50594668942 and full PHPUnit #50594668916 are queued on current SHA.
- App frontend verification #50594676772 is queued on current App SHA. Earlier App verification #50592874594 passed on the preceding App SHA but did not run the newly added Form 01-specific browser suite.
- The new App browser suite is now a mandatory workflow step; it must pass on exact App SHA before print/browser acceptance is considered verified.

Form 01 remains **not accepted**. Required remaining checks include:
1. Correct A1 field contract and exact paper/digital parity for nomination **and consent**.
2. API authenticated HTTP persistence test on the final API SHA, including read-back and authorization/tenant boundaries.
3. App real browser print validation for blank and completed forms, Amharic/English rendering, page layout, and shell/control exclusion.
4. Verify Form 01 route, navigation, route guard, API permissions, and unauthorized/forbidden states on the paired SHAs.
5. Reconcile and document full-suite failures without modifying unrelated assertions; obtain passing required exact-SHA gates.
6. Record final acceptance evidence before opening Form 02.

## 6. Change and release boundaries

- Keep all work on the isolated sequential Form 01 branches and draft PRs.
- Do not merge, deploy, access production, run production migrations, or alter production data without explicit authorization.
- Do not advance to Form 02 because implementation files exist or unrelated workflows pass; require the complete Form 01 acceptance gate.
- The approved scope is exactly the 24 forms above. Any scope change requires separate explicit approval.
