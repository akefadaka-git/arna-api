# Manual ballot inventory and custody — A3

This is physical stock control only. It does not issue a ballot to a shareholder, consume an entitlement, record a marked choice, count votes, or activate voting.

- Allocate unique serial ranges to an election; election-row locking and tenant/election unique keys prevent concurrent duplicate serials.
- Issue an available or returned-unused ballot to a polling-station code and custodian.
- Return an issued ballot unused with a mandatory reason.
- Mark an issued ballot spoiled with a mandatory reason.
- Issue a replacement only for a spoiled ballot; link the new serial to the original.
- List inventory with custody event history.

Each transition appends an event. This service exposes no event update/delete operation. All reads and writes are tenant- and election-scoped. Physical custody changes are blocked until independently verified election authority exists and the election is in an authorized operational state.

No online voting, voter entitlement, candidate, vote-weight, or ballot-choice fields are introduced. No production migration or deployment is performed.