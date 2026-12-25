# UDME v2 — Domain Catalogue Disposition

**Status:** W0 implementation constraint — resolved conservatively  
**Date:** 2026-12-23 (EAT)

## Decision

The current-main constitutional 24-domain model is the governing business-domain authority for the present architecture baseline. The D01–D30 foundation candidate is not canonical: it is unmerged and has no verified owner ratification in the current-main evidence reviewed for this work.

This decision does not publish or synthesize a 24-row machine registry. The authoritative 24-domain source must be located and reconciled into a versioned catalogue artifact before domain-node registration is enabled. The number 24 is a constitutional model count, not a substitute for canonical keys, names, ownership, lifecycle, and application mappings.

## Runtime rule

1. Never import D01–D30 as canonical domain keys.
2. Never infer domain identities from the 11 current API directory roots or provider registration.
3. Every domain node must carry non-empty domain_catalogue_id, domain_catalogue_version, and owner_domain_key.
4. The registry must fail closed if those values are absent or do not resolve against the approved catalogue version.
5. Non-domain node types must not carry domain catalogue metadata.
6. No domain catalogue migration, seeding, production data change, or permission grant is included in W0.

## Required owner evidence before registry population

- Exact constitutional source path and immutable revision defining the 24-domain model.
- Canonical domain key/name/owner mapping for all 24 entries.
- Application and platform ownership mapping, including explicitly shared domains.
- Lifecycle and deprecation rules.
- Explicit disposition of the D01–D30 candidate (retain as historical proposal, supersede, or revise); it remains non-canonical until ratified.

## Implementation consequence

W0 may implement catalogue-neutral node identity, schema, DTOs, validation, fixtures, and fail-closed catalogue resolution interfaces. W1 may not populate or expose domain nodes until the owner-approved versioned catalogue artifact is available and validated.

This resolves the implementation ambiguity without silently changing the constitutional model or granting the unmerged proposal authority.
