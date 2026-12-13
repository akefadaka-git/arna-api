# W1.2 API runtime implementation notes

- Server-owned family manifests are schema-validated at registry construction.
- Only tagged read-only provider implementations are eligible; duplicate provider keys fail closed.
- Discovery and composition re-evaluate audience, trusted tenant context, active membership and current permission grants on each request.
- Executive Overview preserves the owner-frozen CEO / President / Finance Manager role boundary.
- Providers receive immutable server-resolved tenant scope. Legal-entity and currency-required widgets remain hidden until a trusted server-side resolver is registered.
- Missing providers produce unavailable / PROVIDER_NOT_CONFIGURED. Typed failures are reduced to contract-approved codes; exception messages and stack traces are never serialized.
- Data older than manifest max-age is returned as stale with value, freshness and lineage.
- Success and rendered error responses receive private no-store headers.
- No domain provider adapters are registered in W1.2; read-only domain adapters are a later package.
