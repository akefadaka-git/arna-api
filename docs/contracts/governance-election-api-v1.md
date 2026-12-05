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

## Entitlement channel contract

The only supported non-proxy entitlement channels are `personal` and `physical`. Proxy is a representation/authorization attached to the shareholder entitlement, not a voting channel. `online` is deliberately not accepted by the reservation API. The App must not relabel `personal` as online.

## Safety and authority

- Every election read is tenant-scoped and permission-checked by the API.
- The client must not infer electorate, share weighting, quorum, record date, or legal authority from UI state.
- A source snapshot status of `matched` is not legal verification; `blocked_unverified` remains fail-closed.
- The election workspace is read-only in this first vertical slice. Lifecycle transitions, ballot marking, tally, and certification are not exposed by this slice.
- Online voting and election activation remain disabled until independently approved authority and security evidence exists.
