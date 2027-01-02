# ARNA-UDME-002 — API current-main reconciliation record

**Repository:** `akefadaka-git/arna-api`  
**Target branch:** `main`  
**Main SHA:** `cdbb52d56538409b0c022f87e3e524925bcb575f`  
**Existing PR:** [#464](https://github.com/akefadaka-git/arna-api/pull/464)  
**Original W1.2 head:** `ca1f1ca70f60a1440bed2a2ce6c5c58ceb5455f5`  
**Reconciliation method:** merge current main into the existing branch with a two-parent merge commit; no force-push and no new branch.

## Scope decision

PR #464 contributes six dashboard-specific files: four runtime security/context classes, one feature test, and one unit test. These are retained.

The PR also changes `.github/a4-1-skip-allowlist.txt` and `.github/workflows/arna-audit-listener-targeted.yml` from the current-main `feature-2` skip delegation to `feature-1`. Those changes are unrelated to UDME and conflict with the current-main A4.1 sharding contract. They are deliberately **not carried forward**; current-main versions are retained unchanged.

## Reconciliation diff

- Added `arna_core/src/Dashboard/Security/DashboardFamilyWidgetAuthorizer.php` (+64)
- Added `arna_core/src/Dashboard/Security/DashboardRuntimeContext.php` (+48)
- Added `arna_core/src/Dashboard/Security/DashboardRuntimeContextResolver.php` (+133)
- Added `arna_core/src/Dashboard/Security/DashboardRuntimePermissionGate.php` (+106)
- Added `tests/Feature/Dashboard/DashboardRuntimeSecurityFoundationTest.php` (+234)
- Added `tests/Unit/Dashboard/DashboardRuntimeContextTest.php` (+64)
- Added this reconciliation record and the governing architecture decision.
- Retained current-main versions of the two unrelated A4.1 files listed above.

The original PR comparison was 22 commits ahead / 21 behind current main; current-main merge-base was `4679832c8fc17981ed3c22f49d2cc97d61e9e649`. This reconciliation preserves the existing PR head as first parent and current main as second parent, avoiding history rewrite.

## Validation still required

The retained security foundation requires exact-SHA PHPUnit and security regression evidence after the reconciliation commit. Original checks on `ca1f1ca70f60a1440bed2a2ce6c5c58ceb5455f5` do not validate the new commit. No workflow was triggered as part of this reconciliation record.
