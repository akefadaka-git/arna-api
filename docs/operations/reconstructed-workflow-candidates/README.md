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
- actionlint v1.7.12: EXECUTED on a GitHub-hosted runner against the exact committed API candidate blobs; exit code 1.
- Findings: SC2129 at deletion-preflight line 57; SC2016 and SC2129 at lifecycle line 66; SC2034 at lifecycle line 156.
- Run: https://github.com/akefadaka-git/arna-api/actions/runs/52432068072 (run ID `52432068072`, commit `6524ab4ce6d52f47be2752ed2b0fdbecd2bad5a5`).
- GitHub Actions diagnostic artifact retained for 90 days; a repository copy is stored in `actionlint-diagnostics.log`.
- The candidate files were not modified by validation; no PR, merge, or deployment was performed.

See `validation/` for parser and contract checks, and `actionlint-diagnostics.log` for preserved runner diagnostics.