# ARNA Shareholder App — A3.1 Contract

**App baseline:** `4f90b4086dc41cc5dda364274a4b78ab83fd827f`  
**Paired API contract baseline:** `ab59ae732a3614d2c1eb31d37a7e012ee80f5259`

The App continues to use the existing Shareholder Workspace and Portal surfaces. A3.1 does not add a competing election or shareholder identity workspace.

The statutory-register evidence experience will be a separate, permission-gated administrative workflow. It must show source type, issuer, source reference, optional document reference, SHA-256 digest, page reference, source date, receipt time, submitter, verifier, decision note, status and version. It must distinguish source provenance from the operational shareholder record and from current shareholding projections.

A `verified` state means a distinct authorized reviewer recorded a source check. It is not a legal opinion, statutory-compliance determination, proof of title, confirmation of a share balance, or voting-eligibility decision. The UI must not display it as any of those things.

No evidence-management controls are added until the API endpoints and permissions are available and verified. The initial A3.1 App change is this binding contract only; subsequent App implementation must reuse current-main routes, permission gates, document links, localization and shell patterns.

Required App acceptance: Amharic-first/English support; explicit loading, empty, error, forbidden and stale-version states; no client-side mutation of provenance; no client-side calculation of legal ownership or voting eligibility; no source file upload/storage outside the governed Documents & Files path.
