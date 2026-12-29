# ARNA reconstructed workflow candidates

These are newly reconstructed candidates based on the repository `main` workflow contents retrieved on 2026-12-29. They are not the missing original December 29 diffs and have not been merged or deployed.

## Candidates
- `api/owner-approved-branch-deletion.yml`: read-only preflight; no ref mutation.
- `api/owner-governed-branch-lifecycle.yml`: merge-and-retain only; no source ref deletion.
- `app/owner-governed-branch-lifecycle.yml`: same merge-and-retain contract for the app repository, with `frontend-ci.yml` as post-merge test workflow.

## Base commits
- `akefadaka-git/arna-api` main: `1141d4b0ac39b0b8d6dd32aecb8ef443b1702ca6`
- `akefadaka-git/arna-app` main: `6fb8861381033b9989272816511e0f8f61855255`

## Validation
- PyYAML: PASS for all three files.
- ruamel.yaml: PASS for all three files.
- Contract assertions: PASS for all three files.
- Initial actionlint v1.7.12 run: failed on SC2129, SC2016, and SC2034; findings and run evidence remain preserved in `actionlint-diagnostics.log`.
- Corrected actionlint v1.7.12 run: PASS on a GitHub-hosted runner against the exact API candidate blobs `adea1b46d09182bf02eb4fc7e3278075122d5f78` and `3a48b239a427b9afc9ddc50959d8842150dc3a6d`.
- Corrected run: https://github.com/akefadaka-git/arna-api/actions/runs/52444678246 (run ID `52444678246`, exact checkout commit `fba637a05b4ee87babd433a0711ebb0516441c26`, job `162235960118`, `ACTIONLINT_EXIT_CODE=0`).
- Pinned actionlint v1.7.12 archive SHA-256 verified; clean diagnostic artifact retained for 90 days at https://github.com/akefadaka-git/arna-api/actions/runs/52444678246/artifacts/18112274248.
- Earlier failed-run findings are retained as historical diagnostics; no PR, merge, or deployment was performed.
- The candidate files were not modified by validation; no PR, merge, or deployment was performed.

See `validation/` for parser and contract checks, and `actionlint-diagnostics.log` for preserved runner diagnostics.