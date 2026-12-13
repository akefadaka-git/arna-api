# ARNA AI — A2 current-main reconciliation

**Assessment date:** 2026-12-13  
**Disposition:** A2 findings recorded; historical AI branches are not merge candidates.  
**Scope:** Read-only inspection of the existing ARNA AI API and Workspace foundations against the current API/App main branches. No main branch, production configuration, database, or deployment was changed.

## 1. Current baselines

| Repository | Current main SHA |
|---|---|
| `akefadaka-git/arna-api` | `eac001edec910a7b8577997b41a3228fc0a38755` |
| `akefadaka-git/arna-app` | `f74815d3fcc66f6c5d353821cf1466e81a3e3bed` |

These are the base commits returned by GitHub's compare operation at assessment time.

## 2. Historical branch reconciliation

| Repository | Historical branch | Ahead | Behind | Compare status |
|---|---|---:|---:|---|
| API | `a3/arna-ai-platform-foundation` | 26 | 1,245 | diverged |
| App | `a3/arna-ai-workspace-foundation` | 3 | 1,450 | diverged |

Do not merge, rebase wholesale, or cherry-pick either branch as a stack. Use individual implementation ideas and tests only after porting them to current-main contracts.

### API historical foundation

Historical API branch head recorded in PR #236: `7187e7299fefa1de34cfd447e29ba63acadc4a97`.

Inspected components include:
- Provider-neutral `ModelGatewayContract` and disabled gateway.
- Agent definitions and registry (nine disabled L0 definitions).
- Deny-all tool permission contract.
- Tenant/actor-scoped evidence retrieval requiring permission and tenant-matched evidence identifiers.
- Execution policy and disabled-by-default provider configuration.
- Unit tests for the foundation.

**Exact historical verification:** API MySQL clean-install run [45949237189](https://github.com/akefadaka-git/arna-api/actions/runs/45949237189) completed successfully on the recorded foundation SHA. Its job verified exact checkout and SHA, PHP lint, locked Composer install, the existing regression suites, all registered migrations on disposable MySQL, AI proposal regressions, a second migration/idempotence pass, no pending migrations, and evidence uploads. Additional exact-SHA runs recorded for this commit: authorization audit [45949237286], tenant isolation [45949237273], shareholder seed [45949237181], Governance authorization [45949237218], and Executive Overview security [45949237209]. This evidence validates the historical branch snapshot, not compatibility with current main.

### App historical foundation

Historical App implementation commit: `a004aea8e28fafb82d16ec38a5aa9cf38e8c8e22`.

Inspected components include:
- Authenticated Workspace route `/ai`.
- Amharic-first static workspace shell.
- Nine proposed agents displayed as disabled.
- Explicit provider-egress and prohibited-action notices.

**Exact historical verification:** frontend run [45948738360](https://github.com/akefadaka-git/arna-app/actions/runs/45948738360) succeeded on the exact commit. Type-check, all five static application builds, route and deployment contracts, browser/accessibility suites, and artifact upload completed. This is historical evidence only.

## 3. Current-main compatibility findings

### API

- Current Composer PSR-4 maps `MaaleArna\\Arna\\Core\\` to `arna_core/src/`.
- The historical AI foundation uses `MaaleArna\\MASES\\Core\\` and `mases_core/src/`.
- The current main branch does not contain the historical `config/arna_ai.php`, AI registry, or AI retrieval service at the inspected paths.
- Current provider registration is centralized in `bootstrap/providers.php`; the historical AI registration was inserted into the old Finance provider in the legacy tree.
- Therefore the old AI implementation cannot be copied unchanged. Port classes into the current Core namespace/layout and register a dedicated capability provider in the current provider lifecycle.
- Current main has a mature Finance AI proposal boundary; ARNA AI must reuse it as a domain-owned capability and must not duplicate or bypass Finance authorization, maker-checker, audit, or posting controls.

### App

- Current App main's Workspace route file has no `/ai` route.
- The historical AI view is not present on current main.
- The existing App architecture is a multi-build static Vue application. The AI workspace must remain inside the authenticated Workspace build; do not introduce a separate session-bearing AI SPA or place model credentials in browser assets.
- The historical route used authentication metadata only. Current integration must add an explicit backend-authorized capability/permission contract and must not rely on a frontend route guard as security.

### Authentication and deployment

Retain the existing Workspace SPA session and API origin. Do not add `ai.maalearna.com.et` to Sanctum stateful domains, create a second session surface, widen cookie scope, or add CSRF exceptions. CORS approval is not authentication.

## 4. Frozen safety and execution constraints

- Model provider and outbound egress remain disabled by default.
- Execution kill switch remains off; monthly ETB budget remains zero until separately approved.
- No model key, credential, or secret enters a browser build or repository.
- No direct database retrieval. Evidence must come from owning-domain services and carry stable source/evidence references.
- Tenant and actor scope are mandatory; authorization is enforced server-side on every request and tool.
- Tools are deny-by-default and require explicit domain permission/resource policy.
- No autonomous financial posting, payment, journal reversal, approval, role grant, governance certification, or direct database write.
- Human approval and existing domain maker-checker controls remain authoritative.
- Preserve auditability, bounded token usage, rate limits, cost accounting, retention/privacy controls, and an immediate global kill switch.

## 5. A2 conclusion and A3 entry plan

**A2 conclusion: historical branch reconciliation complete for the inspected AI foundation; integration is NOT current-main-ready.**

Proceed on fresh feature branches from the exact current main baselines. Do not merge the historical AI PRs.

Recommended implementation order:

1. API A3.1: port the provider-neutral contracts, registry, execution policy, and disabled gateway into current `arna_core/src/AI` namespace/layout; add a dedicated AI capability provider and explicit tests.
2. API A3.2: authenticated conversation/session APIs, tenant/actor authorization, durable audit events, request lifecycle, rate/token limits, and safe error handling.
3. API A3.3: domain-owned evidence adapters and source-cited retrieval, starting with a narrow read-only domain slice.
4. API A3.4: model gateway adapter behind disabled provider/egress and budget gates; no provider selected or activated by this reconciliation.
5. App A3: port the Amharic-first workspace into current main, add navigation/route permission contracts, API-backed conversation lifecycle, source citations, loading/error states, and accessibility tests.
6. Paired exact-SHA API/App verification, including MySQL tenant-isolation and authorization regressions, frontend type-check/build/browser tests, and a documented security gate.

**Not done:** no code implementation on current main, no AI provider selection, no paid service activation, no merge, no production migration, and no deployment.
