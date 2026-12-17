# Form 04 — Final Candidate List Approval: API and governance contract

## Purpose
Persist the Election Committee's final ballot-candidate list approval as a tenant-scoped, versioned, auditable record. This is not a vote tally, election result, or ballot operation.

## Eligibility and inclusion invariants
1. The source of truth is the existing candidate register and recorded Form 03 eligibility decisions. The client cannot nominate, mark eligible, or change eligibility.
2. Only candidates with a latest, authoritative `eligible` decision may be proposed for inclusion.
3. Candidates with `ineligible`, `deferred_unresolved`, no decision, or unresolved blocking objection/appeal are excluded from the proposed final list.
4. Every included candidate must have a stable candidate ID, person identity, application reference where present, election scope/position, and eligibility-decision ID/date reference.
5. The API must re-check the latest candidate versions and decision outcomes inside one transaction; client-submitted names/statuses are never trusted.
6. Approval is immutable once recorded. Corrections require a separately authorized superseding record with a reason; no overwrite/delete.
7. The approval record captures election ID/version, included candidate IDs, excluded candidate IDs and reasons, nomination closure reference, objections/appeals disposition references, legal/authority reference, meeting date, minutes reference, resolution number, committee declaration, member attestations/recusals, rationale, authenticated actor, timestamp, and a canonical digest.
8. Committee permission is least-privilege and must be registered without automatic role grants. The actor must be an active, authorized committee member; conflicts/recusals and separation-of-duties must be enforced server-side.
9. No candidate status or Form 03 decision is mutated by Form 04.
10. No production migration, seeding, election activation, ballot issuance, or public candidate publication is implied.

## Intended endpoint contract
- `GET /api/governance/elections/{election}/final-candidate-list-approval`: read current approval record and derived eligible candidate set; permission-gated.
- `POST /api/governance/elections/{election}/final-candidate-list-approval`: submit one approval decision using `expected_election_version`, `candidate_ids`, `meeting_date`, `minutes_reference`, `resolution_number`, `authority_reference`, `member_attestations`, `conflict_declarations`, and `rationale`.
- Server response includes immutable approval ID/version, exact candidate snapshot, excluded-record inventory, actor/timestamp, digest, and decision status.
- The API must reject stale election/candidate versions, non-eligible candidates, missing authoritative references, duplicate candidate IDs, unauthorized actors, unresolved conflicts, and attempts to overwrite an existing approval.

## Status
Contract baseline for paired Form 04 implementation. Endpoint is not claimed to exist until implemented and verified in the API repository.
