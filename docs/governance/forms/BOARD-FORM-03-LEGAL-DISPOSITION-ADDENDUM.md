# Form 03 — Legal Disposition Addendum (Statutory Issues and Reserved Interpretations)

**Research date:** 20 December 2026  
**Scope:** Statutory construction for Board eligibility and election administration under Commercial Code Proclamation No. 1243/2021, read with the owner-supplied company-source records described in the original-scan reconciliation matrix.  
**Status:** Technical legal-research disposition for implementation controls. **Not** a legal opinion, counsel's advice, certified translation, registry certificate, or corporate resolution. The Federal Negarit Gazette's authoritative Amharic text controls.

## A. Statutory points sufficiently clear for system controls

| Issue | Statutory position | System disposition |
|---|---|---|
| Board size | Art. 296(1): 3–13 directors. Art. 296(3): if the Memorandum does not clearly specify the number, the subscribers' meeting decides. | Never hard-code the company's proposed 3–8 range as a statutory rule. Require a valid company-specific instrument/resolution to establish the actual number of seats. |
| Non-shareholder directors | Art. 296(2) expressly permits non-shareholders, capped at one-third of the Board. | A blanket shareholder-only qualification for every director must not be implemented without a legally valid basis consistent with Art. 296(2). |
| Director eligibility | Art. 297(1) sets statutory qualifications, including applicable age requirement, good moral character, conviction-related bar and additional requirements set by the Memorandum or another law. Art. 297(2)–(3) addresses proven misuse/conflict and the two-year bar. | The form must demand the exact applicable clause and evidence. An allegation, disclosed conflict, ordinary recusal or unproven objection is not an automatic statutory disqualification. |
| Appointment and term | Art. 298(2) places subsequent director appointment with the general meeting; Art. 298(3) sets a three-year term and allows re-election unless a contrary stipulation is made in the Memorandum; Art. 298(4) requires separate votes for each director when multiple directors are elected. | Apply three years and separate candidate votes. Do not apply a term limit unless the certified operative Memorandum contains the contrary stipulation. |
| Chairperson | Art. 300(1) requires the chairperson to be a shareholder and prohibits a director engaged in day-to-day management from becoming chairperson. | Apply these criteria only to the chairperson role, not every director candidate. |
| Director security | Art. 302(1) allows the Memorandum to require security and requires it to prescribe type, amount and custody; Art. 302(2) governs release. | Do not treat an unspecified one-share rule in a bylaw/transcription as security. Do not collect, hold or reject candidates for security until the certified Memorandum and all Art. 302 particulars are verified. |
| Proxy at ordinary GA | Art. 397(2): unless otherwise provided in the Memorandum, a shareholder may be represented by another person, shareholder or non-shareholder. | A non-shareholder-proxy prohibition can only be applied if the restriction is established in the operative Memorandum. A clause found only in a separate bylaw is not enough on the evidence currently available. |
| Ordinary GA quorum/majority | Arts. 374(2)–(3) and 398: quorum is calculated by voting capital; first-call ordinary meeting requires at least one-quarter of company capital represented; a second-call meeting may proceed without regard to represented voting-share quantity; decisions use the statutory simple-majority rule. Art. 374(3) says the Memorandum may not vary Code provisions on quorum and majority. | A blanket three-quarter quorum cannot replace the mandatory statutory ordinary-GA quorum/majority. Configure meeting type and call number; do not use one universal quorum. |
| Board committees | Art. 301(2)–(4): Board-created committees consist of directors and cannot exceed Board powers; the Audit Committee is Board-member-only, and day-to-day management directors cannot serve on it. | Do not confuse Board committees with GA-appointed election or supervisory bodies. Record the appointing organ and source of authority for each committee. |

## B. Material interpretation/source questions reserved to authorized Ethiopian counsel or competent corporate authority

1. **Instrument identity and priority:** Is the 17-page signed/stamped document a registered bylaw only, part of the Memorandum, or an annex to the registered Memorandum? Obtain the registry-certified instrument set and every amendment. This determines whether contrary provisions required by Arts. 298(3), 302 and 397(2) are actually present in the Memorandum.
2. **Re-election restriction:** The 22-page transcription's reported consecutive-term restriction is effective for Form 03 only if it is part of a valid contrary stipulation in the operative Memorandum. The 17-page source has been reported as allowing re-election. Counsel must inspect exact Amharic wording, instrument status and amendment history.
3. **One-share provision:** Determine whether the exact clause is (a) a valid additional qualification under Art. 297(1)(d), (b) security under Art. 302, or (c) inconsistent with Art. 296(2). Confirm whether it is in the Memorandum and, if security, whether type, amount and custody are specified. Until resolved, it is not an automatic rejection criterion.
4. **Three-quarter quorum:** The statutory text in Art. 374(3) prevents the Memorandum from varying Code quorum/majority provisions. Counsel should confirm the clause's precise text and application to the relevant meeting category, but the software must not apply 3/4 as a universal replacement for Arts. 398 and 402.
5. **Proxy-holder restriction:** Confirm whether the restriction is in the registered Memorandum, not merely a bylaw or transcription. If not, apply Art. 397(2)'s statutory default.
6. **Company-specific Board range:** Verify the proposed 3–8 range in the operative Memorandum and the valid GA resolution setting seats for this election.
7. **Election authority and Committee:** The owner has expressly confirmed that the General Assembly elected the seven named Board members and selected the five named Election Committee members, with the effective dates recorded in `ORGANIZATION-CURRENT-ROSTER-REGISTER.md`. Treat that declaration as authoritative for ARNA's internal organization register and implementation; do not keep the roster in an unknown/unconfirmed state or require a further user restatement. The repository register is a record of the owner's declaration, not the original GA minutes/resolution. Formal legal review of the exact appointing organ, delegated scope, committee powers, quorum, voting eligibility and appeal/certification limits remains a separate legal-disposition question. The earlier proposed 3 GA members + Legal Advisor ex officio + Supervisory Committee member model is superseded where it conflicts with the owner-confirmed five-person roster; do not infer role equivalence.
8. **Current Board status:** Verify each current appointment, vacancy, resignation/removal, term commencement/expiry and any replacement appointment from signed resolutions and company registers.
9. **Notice and historical procedure:** Verify the exact operative 30-day notice provision and its compatibility with statutory meeting notice requirements for the specific meeting and election.

## C. Form 03 implementation decision rules pending reserved review

- Permit outcomes: eligible, ineligible, and deferred/referred.
- A missing certified source, unresolved interpretation, unverified committee authority, or reviewer conflict must route to deferred/referred.
- A candidate must not be rejected solely for the unresolved one-share provision or an unverified term-limit interpretation.
- The committee must not decide beyond its valid appointment/charter.
- The reviewer must record the precise legal instrument, article/clause, evidence references, reasoning, authority, recusal declaration, date/time and available review/appeal route.
- No UI label, automated rule, or software test can substitute for the competent authority's legal determination.

## D. Disposition

**Resolved for technical control design:** statutory director term/re-election default, non-shareholder director allowance and one-third cap, chairperson-specific restriction, director-security prerequisites, proxy default and Memorandum exception, ordinary meeting quorum/majority framework and statutory non-variation rule.

**Reserved:** whether the supplied company clauses are part of the registered operative Memorandum; exact Amharic wording; any valid amendments; one-share legal characterization; re-election restriction; company-specific Board range; formal legal characterization and scope of the owner-confirmed GA election/committee selections; committee powers, quorum and voting eligibility; and documentary authentication of the underlying corporate instruments. The owner-confirmed Board and committee roster and effective dates are accepted as the authoritative internal ARNA record; the absence of a scanned resolution does not negate that owner declaration.

**Authorized legal disposition:** NOT ISSUED. No signed opinion or written determination from authorized Ethiopian corporate counsel/company secretary/competent corporate organ is present in the reviewed evidence. This addendum does not purport to issue one.

**Form 03:** NOT ACCEPTED. Do not change the acceptance decision until the exact App/API acceptance gate passes and all material reserved issues have an authorized written disposition.  
**Form 04:** BLOCKED.  
**Production:** no merge, deployment, migration or production data changes authorized or performed.

## E. References

- Commercial Code of Ethiopia, Proclamation No. 1243/2021, Arts. 296–302, 374, 397–398 and 402: https://ethiodata.et/wp-content/uploads/2023/01/Commercial-Code-of-Ethiopia-English-Proclamation-No.-1243_2021.pdf
- WIPO Lex legislation record: https://www.wipo.int/wipolex/en/legislation/details/21658
- The authoritative Amharic text in the Federal Negarit Gazette prevails where translations differ.
