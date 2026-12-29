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
- actionlint: NOT RUN; executable is not installed in the execution environment.
- GitHub Actions were not triggered.
- No repository files or settings were changed by this local reconstruction.

See `validation/` for raw parser output, exit codes, contract checks, actionlint availability, and SHA-256 checksums.