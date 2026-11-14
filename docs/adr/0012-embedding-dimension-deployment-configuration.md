# ADR-0012: Embedding dimension as deployment configuration

Status: Proposed for human approval; implementation follows the M2-approved plan
Date: 2026-11-01
Deciders: Architect (within the M2-approved plan) / Human (approval pending
in the M2 review)

## Context

The M2 vector schema freeze needs an embedding dimension, but the provider
and embedding-model selection is open
([OQ-05](../development/implementation-plan.md#open-questions-and-assumptions-register)).
The provider-neutral embedding seam deliberately does not fix dimensions
([ADR-0008](0008-provider-neutral-ai-boundary.md)); the schema is the only
place that must care. Blocking M2 storage design on the provider choice
would couple a schema decision to an unresolved procurement/privacy
decision.

## Decision

1. **The embedding dimension is deployment configuration** (environment
   variable `EMBEDDING_DIMENSION`), defaulting to **1536**.
2. **The migration defines the schema dimension**: the M2 migration creates
   `document_chunks.embedding` as `vector(1536)`. The dimension reader
   checks that live column against `EMBEDDING_DIMENSION` at processing time;
   changing the schema dimension requires a reviewed migration that recreates
   the column for the new dimension.
3. **The adapter honors it**: the deterministic test adapter produces
   vectors of exactly the configured dimension.
4. **Mismatch fails safe**: at processing time the pipeline requires the
   adapter output count, the configured dimension, and the live schema
   column dimension to agree; on disagreement the task fails terminally
   with the reason code `DIMENSION_MISMATCH` and nothing is written —
   no partial artifacts, no silent truncation or padding.
5. **The provider selection remains open.** OQ-05 stays open for the
   provider/embedding-model choice (and its privacy terms); only its
   dimension sub-question is resolved by this ADR. When a provider is
   chosen with a different native dimension, the deployment is reconfigured
   and the dimension change is applied as a reviewed migration (the column
   type is recreated), not silently.

## Rationale

- Unblocks the M2 schema freeze without presuming a provider.
- A single configured value shared by schema, adapter, and validation makes
  a dimension drift a loud, terminal, per-task failure instead of corrupt
  data in the vector column.
- Failing safe on mismatch protects the future retrieval milestone: an
  index mixing vector widths is unusable, so writing wrong-width vectors
  would be the worse failure mode.

## Alternatives considered

- **Hard-code 1536 as a constant.** Rejected: deployment configuration is
  the requirement (NF4 truthful configuration reporting), and a constant
  would make the provider swap a code change instead of an environment
  change.
- **Dimension-less vector column (`vector` without typmod).** Rejected:
  without a fixed width PostgreSQL accepts mixed-width vectors, which
  silently corrupts the future retrieval index; the fixed width is the
  fail-safe.
- **Block M2 on OQ-05.** Rejected: couples storage design to an open
  procurement/privacy decision with no technical need.

## Consequences

- Changing `EMBEDDING_DIMENSION` on a database with data requires a
  reviewed migration that recreates the vector column and its index;
  existing embeddings are rebuildable ([ADR-0002](0002-postgresql-source-of-truth.md)),
  so the rebuild path is the data migration path.
- The configuration report exposes the configured dimension truthfully.
- The M2 evidence for pgvector (vector column with typmod, HNSW index)
  doubles as the confirmation evidence for the vector-capability status
  flip recorded in [ADR-0002](0002-postgresql-source-of-truth.md).

## Links

- [ADR-0002](0002-postgresql-source-of-truth.md) — pgvector status and the rebuild rule this ADR leans on
- [ADR-0008](0008-provider-neutral-ai-boundary.md) — the provider-neutral seam the adapter implements
- [ADR-0011](0011-asynchronous-processing-on-postgresql-messenger.md) — the asynchronous path that runs the validation
- [Implementation plan: Open questions and assumptions register](../development/implementation-plan.md#open-questions-and-assumptions-register) — OQ-05 annotation
