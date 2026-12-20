# ARNA API integration status — 2026-12-20

## Integration branch
- Repository: ake fadaka-git/arna-api
- Branch: integration/arna-api-release-2026-12-20
- Base: main (mainline baseline at integration creation: 5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e)
- No feature PR has been merged into this integration branch yet.

## Candidate evidence and blockers
- PR #388 Organization Management API candidate SHA 073273b793808e69cdf7e4d56792645fb265155b had exact-SHA run #50495001617 with 157 tests, 762 assertions, zero failures/errors/skips. However, the PR was merged into an older feature base, not current main; its verified commit is not proven to be in this integration branch.
- PR #391 Admin identity/tenant directory API SHA 69dd77203d0279395de52eaae810d3d396443832: focused Platform Directory API run #50524268925 failed; Full PHPUnit #50524268958 failed; A4.1 MySQL #50524269021 failed. Do not merge.
- PR #392 Communications API SHA 79bdaee83d48b740e36453eca6b7314bbede7ee8: Communications-specific acceptance #50577143951 passed; Full PHPUnit #50577144116 failed; A4.1 MySQL #50577144245 failed. Do not merge as a release candidate until broad gates are repaired.
- PR #375 Policy v2 SHA 7f0c88ec25fcb014e003a1808815b15beb7b4a6a: Full PHPUnit, clean-install MySQL, A4.1 and Executive Overview security checks failed. Do not merge.
- PR #396 Form 02 API baseline SHA 56f26a0a394606d24c1d3ed1092efd3e15ba3dbc: accepted Form 02 exact-pair baseline, but Full PHPUnit #50604784256 and A4.1 #50604784312 failed. Preserve the accepted Form 02 evidence; do not treat this as a clean full-API release.
- PR #397 Form 03 API SHA 61015b3eb6f4c5c5b328bc999f5b6e436ead6bc6: exact-SHA workflows were queued/pending at inspection.
- PR #398 Tenant Access API: latest recorded head a21914efdf0ee33d86aa8db626fa3d17275fa06c; exact-SHA workflows were still pending at inspection. PR #398 is the current remediation source; PR #393 is superseded.

## Release boundary
This is an integration branch, not a production release. API feature candidates must be reconciled onto current main and pass exact-SHA PHPUnit, MySQL, authorization, tenant-isolation and release-build gates before deployment packaging. No production migrations, data changes, Plesk operations or deployment are performed.
