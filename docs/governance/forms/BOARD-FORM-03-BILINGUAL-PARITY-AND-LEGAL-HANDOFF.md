# BOARD-FORM-03 — Bilingual parity audit and legal-validation handoff

**Audit date:** 20 December 2026  
**Status:** Audit completed; parity NOT passed; legal approval NOT obtained; final acceptance WITHHELD.  
**Scope:** Compare the manual Amharic form, the digital Form 03 component and the Chromium acceptance contract. This is a document/implementation audit, not a legal opinion.

## 1. Sources inspected

- API manual form: `docs/governance/forms/BOARD-FORM-03.md` (API candidate branch `feat/governance-form03-http-acceptance`, blob SHA `835cda82fd9144fdaa90316098e57bff4700c414`).
- App manual form: `docs/governance/elections/forms/FORM-03-CANDIDATE-ELIGIBILITY.md` (App candidate branch, blob SHA `db77c96cc59ac5c8ac3c6f50aa20e408c73a6456`).
- App digital component: `src/features/governance/DirectorCandidateEligibilityForm.vue` (App candidate branch, blob SHA `34d9ba1b8198ce77f32fce6b475ce300880f9ba8`).
- App browser acceptance spec: `tests/governance-election-form03-browser.spec.mjs` (App candidate branch, blob SHA `34d9ba1b8198ce77f32fce6b475ce300880f9ba8`).
- Current exact-pair CI evidence: API run #50636174365; App exact-pair run #50636182052; App frontend run #50636182016.

## 2. Field-by-field parity matrix

| # | Manual form field / purpose | Digital implementation observed | Result |
|---|---|---|---|
| 1 | Election year / identifier | Election code or election ID displayed | Partial: label says year/identifier; displayed value is code/ID, not necessarily year |
| 2 | Application number | First nomination application number | Pass, subject to multiple-nomination rule confirmation |
| 3 | Candidate full name | Person's Amharic name, English fallback | Partial: no explicit bilingual display switch/paired name |
| 4 | Candidate/person identifier | Public ID or person ID | Pass |
| 5 | Director position / election scope | Election scope/type | Partial: no validated position mapping |
| 6 | Candidate record status/version | Digital-only status and version | Extra digital metadata; decide whether it belongs on the paper record |
| 7 | Eligibility criteria reviewed | Editable Amharic textarea; stored in decision rationale | Partial: no English label or explicit bilingual output |
| 8 | Law / articles / bylaw clause | Editable Amharic legal-basis textarea | Partial: no English label; legal source is unverified |
| 9 | Committee review notes | Editable Amharic notes textarea | Partial: no English label |
| 10 | Selected evidence: number, type, attached date | Evidence IDs/types/dates displayed and selected | Partial: manual table reserves three rows; digital list is variable; evidence metadata and order need parity rule |
| 11 | Conflict / recusal declaration and details | Amharic no-conflict/conflict radios and details | Partial: no English labels; reviewer recusal blocks submission |
| 12 | Committee outcome: eligible / ineligible / deferred | Three outcomes are implemented | Partial: status words in UI and stored values need bilingual display mapping |
| 13 | Reasoned decision | Amharic textarea, stored in rationale | Partial: no English label |
| 14 | Reviewer name / user ID | Authenticated reviewer identity recorded by API; displayed as a generic system note | Partial: manual expects identity on paper; actual identity is not rendered in print |
| 15 | Committee role | Reviewer role text input | Partial: not present in the static manual form variant that has only reviewer identity/signature/date |
| 16 | Reviewer signature | Digital audit identity/signature statement | Partial: no printable signature line/value |
| 17 | Decision date/time | API audit timestamp | Partial: timestamp appears in prior decision block after save; not a clearly labelled signature/date field in the current blank form |
| 18 | Meeting minutes reference | Editable Amharic field | Pass in meaning; print/manual placement must be aligned |
| 19 | Organization/form identifier and document control | Header/form number; API manual includes preparer/reviewer/approver control fields | Partial: the App print sheet omits several document-control fields from the API manual form |
| 20 | Approving body/authority reference and decision/meeting number | API manual document-control fields | Missing from current App print sheet |

## 3. Bilingual audit result

**FAIL / NOT DEMONSTRATED.** The current Form 03 digital component and manual forms are Amharic-first; the inspected Form 03 component does not implement a complete English field-label set or a bilingual Amharic/English print mode. The wider candidate workspace has a language toggle, but the dedicated Form 03 component inspected here does not receive or apply a language prop. The browser test validates Amharic labels only.

Therefore, do not record bilingual parity as passed. Required remediation:
1. Approve one canonical field inventory and order for both paper and digital forms.
2. Add paired Amharic and English labels, helper text, outcomes, and print rendering to the dedicated Form 03 component.
3. Align the print sheet with document-control fields and reviewer identity/signature/date requirements. If authenticated audit identity replaces handwritten signature, obtain governance/legal approval and state that equivalence explicitly.
4. Define evidence row/list behavior and the authoritative mapping for election year, election scope/position, and multiple nominations.
5. Add automated parity tests comparing both language variants and manual/print/digital field keys/order, then run Chromium print checks in both languages on a new exact App SHA.

## 4. Legal-validation handoff — action required from authorized reviewer

**No legal approval is asserted by this audit.** The current manual form explicitly remains draft pending legal validation. No controlling law, registered memorandum/articles, bylaws, amendments, or approved shareholder/board resolutions were supplied in the inspected repository materials. The form itself correctly warns that it must not create eligibility criteria, authority, quorum, voting rules or deadlines.

The authorized Ethiopian legal counsel / company secretary / governance authority must supply and verify the following source set before approval:

- Current registered memorandum and articles of association, including registration evidence and all amendments.
- Current registered/approved bylaws and election regulations.
- Applicable current Ethiopian commercial/company legislation and any binding directives relevant to share companies and director eligibility.
- Shareholder General Assembly and Board resolutions that establish election authority, committee mandate, chairperson-specific conditions (if any), and the applicable election rule set.
- Any authoritative interpretation or regulator/court direction relied upon.

For every proposed criterion, the reviewer must record: exact source title; issuing/registration authority; version/date and effective status; exact article/clause; whether mandatory or discretionary; evidence required; decision-maker; and any appeal/review route. Separately confirm whether chairperson-specific shareholder qualifications differ from ordinary director eligibility. Do not insert assumptions or generic eligibility rules.

### Legal reviewer disposition (to be completed by authorized person)

- Reviewer name, professional/company role and authority: ____________________
- Source documents reviewed and controlled copies/registration details: ____________________
- Criterion-to-clause schedule attached: Yes / No
- Chairperson-specific rule separately verified: Yes / No / Not applicable
- Authority and delegation confirmed: Yes / No
- Conflict/recusal and independent decision process confirmed: Yes / No
- Effective date and version of approved rule set: ____________________
- Disposition: Approved / Approved with required amendments / Rejected / More evidence required
- Conditions and exact amendments: ____________________
- Signature and date: ____________________

## 5. Final Form 03 acceptance decision

**WITHHELD — NOT ACCEPTED.**

Passed: exact-SHA API MySQL/security/persistence validation; App/API exact-pair validation; Chromium decision, recusal and print acceptance; frontend typecheck/build/browser/accessibility gates.

Outstanding mandatory gates:
- bilingual field-by-field parity and manual/digital/print order alignment;
- legal validation and documented approval by an authorized reviewer against controlled source documents;
- follow-up exact-SHA tests for any resulting implementation changes.

Form 04 remains blocked. PRs remain draft/unmerged. No merge, deployment, production migration or production-data change is authorized.
