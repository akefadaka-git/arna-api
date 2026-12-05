# ARNA API — Manual Plesk Git Deployment

This repository is the source of truth for API code. Production deployment is a separate, manual operation performed by the site owner in Plesk.

## Required sequence

1. Complete implementation on the approved existing Git branch.
2. Run the required tests and exact-commit verification in GitHub Actions.
3. Review the exact commit SHA and changed-file list.
4. Merge to `main) only after the verification gate and explicit merge authorization.
5. In Plesk, open **Websites & Domains → api.maalearna.com.et → Git**.
6. Confirm the deployment target is the approved `main` branch and inspect the latest commit SHA.
7. Use **Pull Updates** to retrieve the approved `main` revision.
8. Confirm the retrieved SHA exactly matches the approved GitHub SHA.
9. Use Plesk's manual **Deploy** action.
10. Perform the post-deployment health and authentication smoke checks; record their timestamps and results.

## Controls

- Do not enable automatic deployment or webhooks.
- Do not change Plesk hosting properties, PHP settings, environment variables, document roots, or deployment actions as part of a code repair.
- Do not run migrations, seeders, database writes, credential resets, or other production mutations unless separately approved under the production deployment stage.
- Do not deploy an unverified branch or a commit whose SHA differs from the approved SHA.
- Keep API and App deployments separate; verify each repository and target site independently.
- If the Plesk Git extension cannot pull the approved commit, stop and report the exact Plesk error. Do not substitute SSH or an unapproved deployment path.

## Rollback

If post-deployment smoke checks fail, stop further deployment actions. Record the deployed SHA and failure evidence, then use the approved Plesk Git revision/rollback procedure to restore the previously recorded known-good revision. Verify the restored SHA and repeat the health check. Do not make ad hoc production database changes to mask a failed release.
