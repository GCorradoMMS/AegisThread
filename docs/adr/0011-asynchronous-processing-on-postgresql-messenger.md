# ADR-0011: Asynchronous processing on Symfony Messenger over the PostgreSQL Doctrine transport

Status: Proposed for human approval; implementation follows the M2-approved plan
Date: 2026-11-01
Deciders: Architect (within the M2-approved plan) / Human (approval pending
in the M2 review)

## Context

M2 requires document processing to run asynchronously, outside the request
path (202 acceptance, non-blocking submission), with durable enqueue before
acknowledgment, retry with operator-configurable backoff, a failure/dead-letter
transport with operator visibility, idempotent tasks, and identifier-only
queue payloads. The queue transport was open
([OQ-07](../development/implementation-plan.md#open-questions-and-assumptions-register)):
candidates were Symfony Messenger with the Doctrine (database) transport, the
AMQP transport (RabbitMQ), or Redis streams.

## Decision

Asynchronous processing runs on **Symfony Messenger with the Doctrine
transport backed by PostgreSQL** — the same database that is the source of
truth ([ADR-0002](0002-postgresql-source-of-truth.md)). Specifics:

1. **Queues and failure transport.** One queue table (`messenger_messages`),
   with `queue_name` separation: the `ingestion` queue carries processing
   tasks; the `failed` queue is the failure transport (`failure_transport:
   failed`). Exhausted retries move there for operator inspection: no silent
   drop, no auto-redelivery.
2. **Atomic enqueue (durability of submission).** Document submission opens
   one database transaction: insert the document row, store the source
   content, dispatch the task, commit. Verified against the installed
   dependencies (symfony/doctrine-messenger 8.1.10, doctrine/dbal 4.5;
   re-verified 2026-11-08 against the vendor sources): the transport
   resolves `doctrine://default` to the *same* DBAL connection the ORM
   uses (the transport factory asks the shared container registry for
   connection `default`) — this shared connection is the PRECONDITION for
   the mechanism. Under that precondition, the transport's send-path
   INSERT (`Connection::executeInsert` in symfony/doctrine-messenger)
   wraps its work in a DBAL `beginTransaction()`/`commit()` pair of its
   own; inside the already-open submitting transaction this is NOT an
   independent transaction — DBAL turns it into a NESTED SAVEPOINT
   (`DOCTRINE_<n>`) that participates in the outer transaction, and the
   inner commit merely releases that savepoint. The task row therefore
   becomes durable exactly when the outer transaction commits, and an
   outer rollback discards the document row and the task row together.
   There is no window in which the document
   exists without its task, or the task without the document. This
   verification is the basis for not needing a dispatch-after-commit
   fallback with a reconciliation sweep.
3. **Payload minimality.** The queue message is an application-owned DTO
   with exactly three string identifiers (document, tenant, owner). No
   document content is serialized into queue rows — verified by marker-scan
   tests over the live ingestion and failed queue rows.
4. **Delete-wins.** Deleting a document purges its queued and failed task
   rows in the same flow; a task that reaches a worker after deletion finds
   no document within tenant scope and acknowledges without effects.
5. **Retry and backoff are configuration, not code.** Retry count, initial
   delay, and multiplier are environment variables with documented defaults
   (3 / 60000 ms / 2.0, jitter 0.1).
6. **Worker outage durability.** Tasks live in PostgreSQL rows; a stopped
   or crashed worker loses nothing. After restart, workers resume from the
   queue; unacknowledged deliveries become available again (the transport's
   redelivery mechanism bounds the wait at its configured timeout, 3600 s
   by default). A 60-minute outage therefore costs zero tasks — this is a
   property of durable rows, demonstrated by the CI worker-outage procedure,
   not a claim about any particular outage length.

This closes OQ-07, including its payload-sensitivity sub-question
(identifiers over content; see also
[system design: asynchronous copies](../architecture/system-design.md#privacy-and-data-protection-requirements)).

## Rationale

- **Single system of record.** Queue rows live in PostgreSQL: isolation,
  deletion, backup/restore, and the delete-wins proof span one transactional
  boundary, consistent with ADR-0002's rationale (proving "deleted
  everywhere" needs cross-store coordination otherwise).
- **No new infrastructure.** RabbitMQ or Redis would add a second stateful
  system to operate, monitor, and justify (D-9) before any current need;
  the reference stack already runs PostgreSQL with pgvector.
- **Atomic enqueue is a measured fact, not an assumption** — see the
  verification in the decision. The fallback design (dispatch after commit
  plus reconciliation sweep) stays documented here as the contingency if a
  future Messenger/DBAL version changes transaction participation (for
  example, if the inner pair ever commits a REAL nested transaction, or
  the transport stops resolving to the shared `default` connection — the
  precondition must be re-checked on either change).
- **Operator visibility.** The `failed` queue is queryable SQL; no message
  is dropped silently, and nothing auto-redelivers.

## Alternatives considered

- **AMQP transport (RabbitMQ).** Rejected for M2: a second durable system
  multiplies isolation, deletion, and backup proofs; atomic
  document+task publication needs publisher confirms or transactional
  channels to be reasoned about separately.
- **Redis streams transport.** Rejected for the same reason, plus a weaker
  default durability story for the zero-task-loss requirement without
  carefully configured persistence.
- **Synchronous in-request processing.** Rejected by R2: submission must
  return 202 without blocking on parse/embed/store.

## Consequences

- The `messenger_messages` table is part of the schema contract (its
  migration is reversible like every M2 migration).
- Queue-row growth is bounded by worker throughput; operator runbooks cover
  inspecting and, when appropriate, removing failed tasks — deletion of the
  originating document always purges them.
- Deletion of documents whose task rows sit in the failed queue is covered
  by the purge path (point 4), keeping failure payloads from outliving
  their documents.
- If the transport's transaction behavior changes upstream, the atomicity
  verification must be re-run (the marker and atomicity tests encode it);
  the fallback is the documented contingency.

## Links

- [ADR-0002](0002-postgresql-source-of-truth.md) — the single source of truth the queue lives in
- [ADR-0012](0012-embedding-dimension-deployment-configuration.md) — the configuration the worker honors
- [System design: Asynchronous processing](../architecture/system-design.md#asynchronous-processing)
- [Implementation plan: Open questions and assumptions register](../development/implementation-plan.md#open-questions-and-assumptions-register) — OQ-07 closure note
