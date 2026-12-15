# ARNA application and role authorization matrix

**Status:** implementation contract for the authorization-matrix branch. This matrix describes application-entry grants; it does not replace page/feature permissions or record-level policies.

## Registered applications

| Application slug | Domain / entry | Frontend ready in registry |
|---|---|---:|
| `app` — Workspace | `app.maalearna.com.et` | Yes |
| `portal` — Shareholder Portal | `portal.maalearna.com.et` | Yes |
| `calendar` — Calendar | `app.maalearna.com.et/calendar` | Yes |
| `finance` — Finance | `finance.maalearna.com.et` | No |
| `admin` — Administration | `admin.maalearna.com.et` | No |
| `hr` — Human Resources | `hr.maalearna.com.et` | No |
| `arna` — ARNA AI Assistant | `arna.maalearna.com.et` | No |
| `launcher` — Application Launcher | `app.maalearna.com.et/launcher` | No |
| `governance` — Governance | `app.maalearna.com.et/governance` | No (workspace-integrated routes exist) |

A false frontend-ready flag means the application is not returned as a launcher tile. It does not silently grant access or imply that its deployment is complete. Finance is contributed by the Finance application catalogue; Governance is registered by its domain seeder.

## Application-entry matrix

**X** means the role receives the corresponding application-entry permission. It never implies unrestricted page or data access.

| Existing role | Workspace | Launcher | Portal | Calendar | Governance | Finance | Administration | HR | ARNA AI |
|---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| `super_admin` | X | X | X | X | X | X | X | X | X |
| `platform_admin` | X | X | — | X | X | — | X | — | — |
| `tenant_admin` | X | X | X | X | X | X | X | X | X |
| `manager` | X | X | X | X | X | X | — | X | — |
| `finance_manager` (CFO role) | X | X | — | — | — | X | — | — | — |
| `hr_manager` | X | X | — | — | — | — | — | X | — |
| `shareholder` | X | X | X | X | X | — | — | — | — |
| `board` | X | X | X | X | X | X | — | — | — |
| `president` | X | X | X | X | X | X | X | X | X |
| `secretary` | X | X | X | X | X | — | — | — | — |
| `cashier` | X | X | — | — | — | X | — | — | — |
| `ceo` | X | X | X | X | X | X | X | X | X |

There is no generic `employee` role in the current role catalogue. Employee access is represented by existing job roles such as `manager`, `hr_manager`, and `secretary`. There is no separate `cfo` role slug; the existing Finance executive role is `finance_manager`.

## Page and feature boundaries

- **Workspace:** the root requires `app.app.access`. Each feature route also checks its page permission. Notifications are caller-scoped; announcements are limited by the API to published items addressed to the caller.
- **Shareholder Portal:** the root requires `app.portal.access`. Own-record endpoints additionally require Portal application access and retain server-side ownership checks. A role grant does not permit another shareholder's holdings, certificates, wallet or loans.
- **Calendar:** routes and API endpoints require `app.calendar.access` plus the relevant `calendar.*` permission.
- **Governance:** routes and API endpoints require `app.governance.access` plus the relevant `governance.*` permission. Shareholders receive `governance.view` and `governance.body.view`, plus only own-scoped proxy self-service (`governance.proxy.view_own`, `create_own`, `update_own`, `submit`). The proxy controller enforces tenant and shareholder-owner/representative scope. Shareholders do **not** receive general meeting, attendance, member-directory, proxy list/review/verification/approval/audit, election-committee or confidential-document permissions. The general meeting detail API includes attendance, proxies, penalties, settlements and disputes without a shareholder-publication filter; granting its broad view permission would be unsafe.
- **Finance:** routes and API endpoints require `app.finance.access` plus their Finance page permission. `finance_manager` retains the Finance operational set; Cashier remains limited to its settlement capability. Board, President and CEO receive Finance application entry but do not gain ledger/report permissions merely from that entry. Shareholders do not receive Finance application access until a dedicated approved-and-published report surface exists.
- **Administration:** the application tile remains governed by `app.admin.access`, but an individual Admin module is governed by its own page permission. The Admin frontend parent route and Admin API module groups must not impose `app.admin.access` as a blanket prerequisite. This permits an explicitly granted module to be used without granting the whole Administration application. A user without `app.admin.access` does not receive the general Admin launcher tile.
- **HR and ARNA AI:** application-entry grants are role-scoped as shown, but their registry entries are not frontend-ready. No frontend route or API surface should be treated as deployed solely because the role has the application permission.
- **Data layer:** API permissions and model policies remain authoritative. Tenant scoping, record ownership, publication state, audience, approval state and operation-specific permissions must be enforced server-side; frontend route guards are only a presentation layer.

## Role-domain permission highlights

| Role | Domain-level boundary beyond app entry |
|---|---|
| `shareholder` | Own shareholder/shareholding/certificate records; own wallet and wallet statement; own loan view/application/schedule/statement; recipient-scoped announcements/notifications; Governance overview/body structure; own proxy appointment create/view/update/submit only. No broad Governance proxy administration, Finance, Admin, HR or ARNA AI permissions. |
| `board` | Workspace and Launcher entry, Shareholder Portal, Calendar, Governance, and Board-specific Finance entry only. No Administration, HR, or ARNA AI application-entry grants. Finance entry does not itself grant ledger/report permissions. Board retains the explicitly governed Documents workflow permissions but receives no generic tenant-wide File list/view/download grants; deliberations and privileged records remain governed by specific page, action, and record-level permissions. |
| `president` | Board-President Governance and operational permissions plus cross-application entry. Finance data permissions remain separate. |
| `ceo` | CEO operational and governance permissions plus cross-application entry. Finance data permissions remain separate from Finance app entry. |
| `finance_manager` (CFO role) | Finance operational permission set; no blanket Administration, HR or ARNA AI entry. |
| `cashier` | Finance app entry and settlement-execution capability only; no general ledger/report permission. |
| `manager` | Workspace, HR, Portal, Calendar, Finance and Governance app entry, with page/feature grants from the Manager domain matrices. |
| `hr_manager` | Workspace and HR app entry; HR feature permissions remain job-scoped. |
| `secretary` | Workspace, Portal, Calendar and Governance entry; Governance permissions are operational rather than Board-wide. |
| `tenant_admin` / `platform_admin` / `super_admin` | Existing tenant/global/system scopes remain governed by their dedicated core and domain seeders; the Core role seeder reconciles only its own Core/Finance/Documents catalogue and preserves domain-owned pivots. |

The shareholder role's own-record grants are intentionally split across the Shareholder, Wallet and Loan seeders. The Core role seeder must preserve those domain grants when it reconciles its own catalogue. The current document/vault equivalent is the file/document permission set; no separate `vault.*` permission family is registered.

Cashier's current Finance settlement-execution permission is not yet a safe end-to-end UI entitlement: the existing shared Governance settlement screen reads general meeting details and mixes mapping approval, payable approval and execution actions. Do not grant Cashier broad Governance meeting access or Finance account/report access to make that screen work. A dedicated settlement-only API response and UI, with operation-specific controls, is required before Cashier execution is production-ready.

**File/document safety:** the current generic File API lists tenant files and does not apply a shareholder owner/recipient visibility filter. The Shareholder role therefore receives no generic `file.list`, `file.view` or `file.download` grants. Own/shared documents remain unavailable until a dedicated owner-or-recipient-scoped API and matching UI permissions are implemented; do not restore tenant-wide file grants as a workaround.

## Shareholder publication gates

The shareholder role may use Workspace, Portal, Calendar, the safe Governance overview and its own proxy appointment workflow. The following broader content is intentionally not granted by this matrix until its server-side publication and audience contract exists:

1. approved quarterly, half-yearly and annual Finance reports;
2. shareholder-visible Governance notices, agendas, approved minutes and resolutions;
3. election/voting data beyond the caller's own eligible self-service workflow;
4. any Administration page, except one for which a specific page permission is explicitly assigned.

Board deliberations, private personnel data, privileged legal documents, unpublished financial information and other non-shareholder-audience records remain restricted.

## Domains not registered in the current application/domain catalogue

No Organization or Projects application/domain route registration was found in the current mainline catalogues. Do not invent grants for unregistered domains. When either domain is registered and its API/page contracts exist, add it to this matrix with its own application, page and data permissions.
