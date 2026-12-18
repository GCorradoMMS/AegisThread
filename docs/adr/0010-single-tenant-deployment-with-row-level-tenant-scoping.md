# ADR-0010: Single-tenant deployment with row-level tenant scoping

Status: Accepted
Date: 2026-11-01
Deciders: Human (constraint fixed 2026-10-24: tenant isolation is a hard
requirement independent of topology) / Architect (formalization)

## Context

M2 storage design is blocked on the tenancy topology question
([OQ-01](../development/implementation-plan.md#open-questions-and-assumptions-register)):
is AegisThread deployed once per customer (single-tenant deployment), or as
one multi-tenant deployment serving many customer organizations? The system
design fixes the invariant either way — data is isolated per tenant at every
layer and no cross-tenant read path exists at any layer
([system design: privacy](../architecture/system-design.md#privacy-and-data-protection-requirements)).
Only the enforcement level of the topology decision was open.

## Decision

1. **Deployment topology: single-tenant.** Each AegisThread deployment serves
   exactly one tenant organization. No M2 work builds multi-tenant
   infrastructure (tenant provisioning, per-tenant quotas, cross-tenant
   administration).
2. **Isolation is nevertheless enforced at the row level, in the storage
   layer, now.** Every tenant-scoped row carries its tenant identity; every
   storage port method takes the tenant identity as a required parameter
   (or via an aggregate that itself carries the tenant, as the
   storage-boundary test asserts), so no storage API exists that admits an
   unscoped query; schema-level belt constraints (composite keys and
   composite foreign keys keyed by tenant) make a cross-tenant row
   reference unrepresentable.
3. **PostgreSQL row-level security (RLS) is deferred** to post-M2 hardening.
   It is recorded as candidate defense-in-depth, not as an M2 dependency.

This closes OQ-01.

## Rationale

- The single-tenant answer unblocks storage design without committing to
  multi-tenant infrastructure that no current requirement demands
  (D-9: no infrastructure without concrete need).
- Enforcing the row-level mechanism now costs little (the tenant identity is
  already on every row by design) and keeps the door open: a later move to
  multi-tenant deployment becomes a deployment/product decision, not a
  storage-layer rewrite.
- Storage-port-level scoping is mechanically testable (a cross-tenant lookup
  returns nothing), while deployment-level isolation alone is not testable
  from inside the application.
- RLS is deferred, not rejected: the application-layer mechanism above does
  not by itself protect against a forgotten raw query; RLS would add a
  database-enforced backstop. Hardening scope and session-variable plumbing
  are a post-M2 review topic, tracked by the deferred threat model
  ([OQ-12](../development/implementation-plan.md#open-questions-and-assumptions-register)).

## Alternatives considered

- **Multi-tenant deployment from M2.** Rejected: no current product need;
  would pull tenant-lifecycle infrastructure into every milestone.
- **Deployment-level isolation only (no row-level mechanism).** Rejected:
  it leaves no in-application enforcement to test, and it forecloses any
  future topology change without a storage rewrite.
- **Row-level security now.** Deferred (see above): real value, but the
  session-variable plumbing and policy surface deserve the post-M2 hardening
  review rather than a ride-along in the storage milestone.

## Consequences

- Every M2 storage access is tenant-scoped by construction and by test; the
  scoping contract is a reviewed boundary change (storage ports, schema
  constraints).
- A future multi-tenant decision must revisit: tenant provisioning flows,
  per-tenant operations, and the RLS backstop — each as a reviewed decision.
- The M2 schema carries tenant columns and composite constraints from the
  first migration, so no retrofit migration is needed later.

## Links

- [ADR-0002](0002-postgresql-source-of-truth.md) — PostgreSQL, the source of truth these rows live in
- [System design: Privacy and data protection requirements](../architecture/system-design.md#privacy-and-data-protection-requirements) — the isolation invariant this ADR implements
- [Implementation plan: Open questions and assumptions register](../development/implementation-plan.md#open-questions-and-assumptions-register) — OQ-01 closure note
