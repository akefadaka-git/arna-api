# PR #403 — Isolated-base history and Legal Content prerequisites

Date: 2026-12-23  
Repository: `akefadaka-git/arna-api`  
Intended release base: `main`  
Mode: read-only reconciliation; this document is the only repository change.

## Decision

Do not merge the isolated base wholesale and do not retarget PR #403. Its 61 commits are a coherent Legal Content implementation/fix/test/CI history after common ancestor `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e`, not 61 unrelated commits. The isolated-base cumulative diff against current `main` touches 13 Legal Content paths. Current `main` has 7 commits after that common ancestor, all documentation/progress/architecture changes and no overlapping Legal Content runtime paths.

Recommended approach: build a separate integration branch from current `main`, port only the Legal Content core prerequisites, preserve current-main route/permission files, test on disposable SQLite and MySQL 8.0.32, then rerun PR #403 acceptance against the resulting exact SHA. Keep public-read implementation in PR #403 and keep its CI workflow separate from core runtime integration.

## 1. Live refs

| Ref | SHA / relation |
|---|---|
| Current `main` | `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6` |
| Isolated base tip | `93c5e6f36d23a057132b83467c5df1579744663a` |
| PR metadata base SHA | `f7bc7b7c4186c033dd9dc8d7645e4d7ca61ac3d6` |
| PR #403 candidate | `11c52ee5d64810d354309cc8a35975435d81beef` |
| Common merge base | `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e` |

GitHub compare:
- `main...ci/legal-content-a3-5-pr-base`: 61 ahead, 7 behind; diverged.
- `main...11c52ee5d64810d354309cc8a35975435d81beef`: 101 ahead, 7 behind; diverged.
- `5b00c3ab...main`: 7 commits, all docs/progress/architecture.
- Isolated branch tip is `93c5e6f...`, while PR metadata still reports `f7bc7b7...`. The isolated base advanced by the MySQL migration-gate commit `93c5e6f...` after the PR base SHA; refresh PR metadata before any future base operation.

## 2. The 61 commits: classified history

The branch commit-list endpoint returned 100 commits. The common ancestor `5b00c3ab...` is at index 61; therefore the first 61 entries are the isolated-base-only history. The sequence is focused on Legal Content. It consists of:
- schema and tenant-safe Governance/Document authority references;
- Legal Content document/version/locale/head/event tables;
- review, evidence, authority-binding and approval-decision tables;
- RBAC permission vocabulary and tenant-scoped workflow routes;
- bilingual draft/review/evidence/metadata service and controller;
- FileService evidence ACL integration;
- reviewer-capacity anti-spoofing and review return/reject lifecycle;
- deterministic Unicode/line-ending canonicalization and hash vectors;
- migration preflight, SQLite append-only trigger and migration-test fixes;
- authorization/integrity regression coverage;
- exact-SHA CI and MySQL migration-gate workflow.

The 61 commit identities, in newest-to-oldest order, are preserved below. Adjacent corrections are grouped by purpose in this record; commit SHAs are exact short prefixes:

1. `93c5e6f36d23` MySQL migration gate for A3.5 PR base.
2. `f7bc7b7c4186` A3.5 exact-SHA PR verification.
3. `62b5ee5e5af5` Evidence-folder ACL enforcement test.
4. `266d11bd230c` Authorization and integrity coverage.
5. `66b096ae7786` Focused workflow feature CI.
6. `5e4bb1378bac` Persist selected historical evidence version.
7. `6dd48778308a` Constrain version locale payload keys.
8. `7931a7aece23` Workflow authorization/evidence invariant tests.
9. `6d462285206e` Reject unsupported locale snapshots.
10. `a36cf4a9d47d` Validate historical evidence and review decisions.
11. `f662eb412fe6` Dedicated version authorization assertion.
12. `594ab6e0d975` Enforce distinct version permission.
13. `85e39e18a69c` Add distinct version permission.
14. `df9b65ee3c40` Keep SQLite trigger migration/assertions in one process.
15. `f233c5a0e0a9` Run SQLite trigger migrations in test process.
16. `f77122e01ee3` Run SQLite migrations before trigger assertions.
17. `a2c153c12bc6` Bounded exact-SHA A3 verification gate.
18. `835940f855b0` Document metadata lifecycle boundary.
19. `a7fcdd593f95` Metadata endpoint registration test.
20. `6f61a15e7378` Register tenant-scoped metadata route.
21. `c9c975c7d2d3` Expose audited metadata update.
22. `33b47ea59a5c` Add audited metadata updates.
23. `2b655934ea20` Controller route namespace fix.
24. `47357bd033c1` Include tenant-scoped review/evidence metadata in detail.
25. `7f5075356859` Deterministic bilingual hash test vectors.
26. `455331d9c3d1` Frozen canonicalizer for immutable bilingual hashes.
27. `d727632da75b` Add frozen bilingual canonicalizer.
28. `48d643b7f8cc` Deterministic legal-text hashing without runtime intl dependency.
29. `9295028970db` Canonical line-ending normalization fix.
30. `696d2b17eb10` PHP Normalizer reference fix.
31. `96e1750c8c15` Freeze Unicode and line-ending canonicalization.
32. `c190c47e7093` Permission catalogue test reference fix.
33. `299228da77ed` Review-route and disabled corporate-authority permission assertions.
34. `c22024ecc061` Migration preflight exception namespace fix.
35. `0c7a7853ddc5` Fully qualified migration preflight exception.
36. `d8da382bdcdb` Remove client-supplied reviewer capacity claim.
37. `8a98eb1614df` Prevent client-asserted reviewer authority labels.
38. `61b6795819b1` Register return/reject routes.
39. `2038f088ec7b` Expose reasoned review dispositions.
40. `f11a12e132c8` Implement review return/rejection transitions.
41. `72653c5545bb` Bind FileService for evidence ACL checks.
42. `c574d250fbb1` Legal Content schema and route-guard tests.
43. `2e7cb5114cd0` Legal Content service import formatting fix.
44. `0473e7043282` FileService import fix.
45. `d5a1d73e44b2` Register evidence-link endpoint.
46. `ca4f63cf1887` Expose ACL-checked evidence linking.
47. `7ad94e684a79` Normalize imports and route class reference.
48. `2741f05fe24d` Normalize imports and route class reference.
49. `4a0bc47ff1d3` Namespace separator correction.
50. `04ecb6bff959` Namespace separator correction.
51. `b00c501d5227` Namespace separator correction.
52. `83614252821e` Namespace separator correction.
53. `2cf5a8898655` Namespace separator correction.
54. `dbb8a51f70b3` Enforce File Management ACLs for evidence links.
55. `8b62dbc1f852` Register tenant-scoped draft/review API.
56. `cb603d13d844` Add Legal Content API controller.
57. `20ce2afb9026` Implement bilingual draft/review service.
58. `3be22c95c4c1` Register distinct Legal Content RBAC permissions.
59. `8deed879623d` Create review/evidence/authority tables.
60. `269aaf0ac7e3` Create core aggregate tables.
61. `849a1bc421c2` Add tenant-safe legal authority reference keys.

## 3. Exact 13-path isolated-base diff

| Path | Role | Disposition |
|---|---|---|
| `.github/workflows/legal-content-a3-verification.yml` | Core exact-SHA CI | Review and retain as a separate validation workflow. |
| `.github/workflows/legal-content-public-read-a3-5.yml` | PR #403 acceptance CI | Not runtime; keep with PR #403 or review separately. |
| `arna_core/src/Domains/LegalContent/Http/Controllers/LegalContentController.php` | Core workflow controller | Required. |
| `arna_core/src/Domains/LegalContent/Services/LegalContentCanonicalizer.php` | Immutable bilingual hashing | Required. |
| `arna_core/src/Domains/LegalContent/Services/LegalContentService.php` | Draft/review/evidence/metadata workflow | Required. |
| `database/migrations/2026_12_20_000004_add_legal_authority_binding_reference_keys.php` | Composite key/preflight prerequisite | Required; inspect duplicate preflight and exact current-main schema. |
| `database/migrations/2026_12_20_000005_create_legal_content_core_tables.php` | Core aggregate/version/event schema | Required. |
| `database/migrations/2026_12_20_000006_create_legal_content_review_evidence_authority_tables.php` | Review/evidence/authority/approval schema | Required. |
| `database/seeders/Data/PermissionCatalogue.php` | Legal Content RBAC vocabulary | Required; port only Legal Content rows. |
| `routes/api.php` | Tenant-scoped workflow route registration | Required; port only Legal Content additions. |
| `tests/Feature/LegalContentMigrationTest.php` | Migration/append-only regression | Required. |
| `tests/Feature/LegalContentWorkflowTest.php` | Workflow/auth/evidence regression | Required. |
| `tests/Unit/LegalContentCanonicalizerTest.php` | Canonicalizer/hash regression | Required. |

The first 11 paths (6 runtime/schema, 2 registration/authorization, 3 tests) form the core integration set. The 2 workflows are CI infrastructure, not runtime prerequisites.

PR #403 adds public-read-specific code on top of this base: `LegalContentPublicController`, `LegalContentPublicReadService`, migration `000007`, public-read/CORS tests and design documentation. Keep those candidate additions separate from the core integration.

## 4. Current-main-only changes after merge base

The seven commits after the common ancestor affect only documentation, architecture, audit and progress files:
- `docs/OPERATING-GUIDELINES.md`
- `docs/architecture/ARNA-ENTERPRISE-IMPLEMENTATION-MASTER-PLAN-001.md`
- `docs/architecture/ARNA-EPMP-001-A1-IMPLEMENTATION-TRACEABILITY-MATRIX-001.md`
- `docs/audit/GITHUB_ACTIONS_STALE_QUEUE_ESCALATION_EVIDENCE_2026-12-22.md`
- `docs/delivery/15-day-implementation-plan.md`
- `docs/delivery/hourly-progress.md`
- `docs/progress/daily/2026-12-21.md`
- `docs/progress/daily/2026-12-22.md`
- `docs/progress/daily/2026-12-23.md`
- `docs/progress/latest.md`

There is no runtime-file overlap with the isolated-base Legal Content delta. Preserve all current-main documentation; do not overwrite it with the isolated branch.

## 5. Existing dependencies that the integration PR must preflight

- `tenants` and `users` tables and restrictive foreign-key behavior.
- Governance authority grant schema/relations: tenant, governance body, position, grantee person and action.
- `documents` and immutable `document_file_versions` schema/tenant/file/version/hash relationships.
- File Management `FileService` and tenant-scoped evidence-folder ACL behavior.
- Existing permission catalogue seeding and permission assignment semantics.
- Migration ordering and SQLite/MySQL 8.0.32 append-only trigger support.

Migration 000004 adds composite unique keys to `governance_authority_grants` and `documents` after duplicate preflight. It must be checked against the exact current-main schema and assumptions. No migration was run by this reconciliation.

## 6. Minimal integration sequence

1. Create a fresh integration branch from latest `main`; do not use the isolated branch as parent.
2. Port the 6 runtime/schema paths.
3. Port only Legal Content route imports/groups and permission rows into the current-main files, preserving all newer main content.
4. Port the 3 regression tests.
5. Review the core verification workflow separately; keep public-read workflow PR-specific unless justified.
6. Run clean migration and focused tests on disposable SQLite and MySQL 8.0.32, covering duplicate preflight, append-only triggers, tenant isolation, permission enforcement, evidence ACL, bilingual hash vectors.
7. Confirm only intended Legal Content paths changed, then rerun PR #403 acceptance on the resulting exact integration SHA.
8. Keep R2 independent security assurance separate from functional CI. Do not authorize source activation, production migration, merge or deployment through this record.

## 7. PR #403 and A3.7 evidence boundary

PR #403 remains open/draft/unmerged, targeting `ci/legal-content-a3-5-pr-base`, head `11c52ee5d64810d354309cc8a35975435d81beef`. This work did not change its base, head or state.

Previously accepted A3.7 exact-SHA run:
- [Run 51211618408](https://github.com/akefadaka-git/arna-api/actions/runs/51211618408), candidate SHA `11c52ee5d64810d354309cc8a35975435d81beef`.
- SQLite: 28 tests, 187 assertions; no failures/errors/skips.
- MySQL 8.0.32: 7 tests, 40 assertions; no failures/errors/skips.
- Total: 35 tests, 227 assertions; no failures/errors/skips.
- SQLite JUnit ZIP SHA-256: `2e95ccebef0c72e913658120642e7df098c6074ed4cf43e682afd3a4f5b08428`.
- MySQL JUnit ZIP SHA-256: `87fa073e4b00be699ae2f311a35a7e8a73513fff485bad3839e78ca38431c6f5`.

This evidence proves the candidate passed its prior test matrix, not that it is compatible with current `main`.

## 8. Status and control

- 61-commit history reconciliation: complete.
- Exact 13-path base delta: identified.
- Minimal core integration set: identified.
- Current-main integration: not performed.
- PR #403 base/head/state: unchanged.
- Production migrations/seeding, source activation, merge and deployment: not performed or authorized.
- R1 release-base compatibility: open pending current-main integration and exact-SHA tests.
- R2 independent security assurance: open.
- R3 API/App integration and source activation: blocked pending R1/R2 and explicit Owner authorization.

**Next action:** prepare a separate current-main integration branch from `e48bde4...`, porting the 11 core runtime/schema/registration/test paths without importing the isolated branch's 61-commit ancestry; review the two workflow files separately. This is a recommendation, not work performed here.
