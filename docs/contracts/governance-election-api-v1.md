# Governance Elections API v1 contract

This contract documents the existing tenant-scoped Governance Election endpoints consumed by the ARNA election workspace.

## Envelope

Successful responses use `{ "success": true, "data": ... }`. Laravel paginator responses are nested under the envelope's `data` member; consumers must accept `data.data` plus `data.current_page`, `data.last_page`, and `data.total`. Detail responses return the election in `data` and lifecycle transitions in `meta.transitions`.

## Read operations

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `/api/governance/elections?per_page=25` | `governance.election.view` | Tenant-scoped election list |
| GET | `/api/governance/elections/{election}` | `governance.election.view` | Election detail and lifecycle history |
| GET | `/api/governance/elections/{election}/authority-evidence` | `governance.election.view` | Authority evidence |
| GET | `/api/governance/elections/{election}/committee/members` | `governance.election.committee.view` | Committee roster |
| GET | `/api/governance/elections/{election}/shareholder-source-snapshots` | `governance.election.register.view` | Register snapshots |\n| GET | `/api/governance/elections/{election}/shareholder-source-snapshots/{snapshot}` | `governance.election.register.view` | Immutable snapshot contents and reconciliation evidence |
| GET | `/api/governance/elections/{election}/proxy-entitlements` | `governance.election.proxy.view` | Reserved/consumed/revoked claims |


## Physical ballot inventory and custody

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | /api/governance/elections/{election}/manual-ballots | governance.election.ballot.inventory.view | Tenant-scoped serial inventory and custody history |
| POST | /api/governance/elections/{election}/manual-ballots/allocate | governance.election.ballot.inventory.manage | Allocate unique physical stock serials |
| POST | /api/governance/elections/{election}/manual-ballots/{ballot}/issue | governance.election.ballot.custody.manage | Issue stock to a station and tenant-member custodian |
| POST | /api/governance/elections/{election}/manual-ballots/{ballot}/return | governance.election.ballot.custody.manage | Return unused stock with a reason |
| POST | /api/governance/elections/{election}/manual-ballots/{ballot}/spoil | governance.election.ballot.custody.manage | Record spoilage with a reason |
| POST | /api/governance/elections/{election}/manual-ballots/{ballot}/replace | governance.election.ballot.custody.manage | Issue one linked replacement for a spoiled serial |

Allocation creates sequential serials and append-only allocation events. Custody operations append an event for each transition. The database enforces tenant/election consistency, unique serials, and at most one replacement for each spoiled original. Custody events have no update/delete endpoint. Custody issue/replacement fail closed unless independently verified authority evidence is attached to an authorized election. The assigned custodian must be a member of the same tenant.

This inventory represents blank physical stock only. It does not issue ballots to shareholders, consume shareholder entitlements, record marked choices, count votes, or certify results. Personal and physical remain the only non-proxy entitlement channels; proxy remains representation attached to entitlement. No online voting route or channel is added. The three ballot permissions are registered by the existing Governance permissions seeder and are not granted to any role or user automatically.

## Entitlement channel contract

The only supported non-proxy entitlement channels are `personal` and `physical`. Proxy is a representation/authorization attached to the shareholder entitlement, not a voting channel. `online` is deliberately not accepted by the reservation API. The App must not relabel `personal` as online.

## Safety and authority

- Every election read is tenant-scoped and permission-checked by the API.
- The client must not infer electorate, share weighting, quorum, record date, or legal authority from UI state.
- A source snapshot status of `matched` is not legal verification; `blocked_unverified` remains fail-closed.
- Election authority, committee, shareholder snapshot, and proxy supporting-record panels remain read-only. Physical ballot stock/custody is a separate permission-gated workflow; it does not expose shareholder ballot submission, ballot marking, tally, or certification.
- Online voting and election activation remain disabled until independently approved authority and security evidence exists.
