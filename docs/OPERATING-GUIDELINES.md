# Operating Guidelines

## No Paid Tool Funding Requests

- Do not ask the repository owner to top up, deposit, add funds, or pay to unblock ChatGPT-connected tools, browser automation, CI orchestration, or other execution services.
- Treat this as a standing project constraint. The owner has stated that they cannot fund paid services from their country.
- Prefer available no-cost GitHub-native capabilities, connected GitHub actions, and public-repository workflows.
- If a required execution capability is unavailable, report the exact platform/tool limitation and the specific capability needed. Do not present payment or top-up as the next step.
- Do not repeatedly ask the owner to restate this constraint or to provide approval already granted.
- Preserve project stage gates: tool availability does not authorize merge, deployment, production operations, or other separately gated actions.


## GitHub Actions stale/orphaned queue disposition

- Once the owner formally classifies a workflow queue record as stale/orphaned and excludes it from execution, do not rerun, duplicate, replay, or create a replacement run for that record.
- Exclude formally dispositioned records from routine progress reports, active queued/running inventories, readiness calculations and blocker summaries. Do not repeatedly surface them in ordinary status updates.
- Preserve the immutable run identifiers, exact source SHA, workflow names, links, timestamps and diagnostic evidence in the dedicated operational escalation record only. Keep that record separate from routine progress reporting.
- A reporting exclusion is not a test pass, a successful cancellation, a workflow repair, a release approval or a waiver of current-candidate validation. Continue to require exact-SHA evidence for current work.
- Do not claim that a GitHub Support escalation has been submitted unless submission is independently confirmed.
