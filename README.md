<!-- aegis-thread doc header -->
# AegisThread

Status: M1 foundation and M2 ingestion/persistence implemented; specification documents remain the authority for what comes next
Date: 2026-11-01

AegisThread is a Symfony/PHP application for privacy-conscious,
retrieval-based AI assistance. The specification documents below define
the product and architecture; the M1 foundation and M2 ingestion and
persistence increments are implemented — see
[Implementation status](#implementation-status).

## Documentation index

| Document | Purpose | Audience |
|---|---|---|
| [Product vision](docs/product/product-vision.md) | Who this is for, the problems it solves, the value proposition | Everyone |
| [MVP scope](docs/product/mvp-scope.md) | Capabilities, measurable criteria, requirements, evaluation policy | Product and engineering |
| [System design](docs/architecture/system-design.md) | Modules, responsibilities, architecture diagrams, technology stack | Engineering |
| [Implementation plan](docs/development/implementation-plan.md) | Milestones, decision traceability, open-questions register | Engineering and the project owner |
| [Setup guide](docs/development/setup.md) | Dev environment, env vars, checks | Engineering |
| [Glossary](docs/product/glossary.md) | The single home for term definitions | Everyone |
| [ADRs](docs/adr/0001-modular-monolith-first.md) | Architecture decision records 0001–0012 | Engineering |

## Implementation status

The M1 foundation and M2 ingestion and persistence increment are implemented:

- Symfony 8.1 backend with health and configuration endpoints, document
  submission and retrieval, asynchronous ingestion, and tenant-scoped
  PostgreSQL persistence with pgvector-backed derived chunks.
- Symfony Messenger worker with PostgreSQL-backed queues, retries, and a
  failure transport ([ADR-0011](docs/adr/0011-asynchronous-processing-on-postgresql-messenger.md));
  single-tenant deployment and row-level tenant scoping
  ([ADR-0010](docs/adr/0010-single-tenant-deployment-with-row-level-tenant-scoping.md)).
- Provider-neutral AI and OHTTP transport seams. A deterministic embedding
  adapter supports ingestion; no real AI provider or OHTTP transport adapter
  is selected ([ADR-0008](docs/adr/0008-provider-neutral-ai-boundary.md),
  [ADR-0005](docs/adr/0005-ohttp-behind-transport-abstraction.md),
  [ADR-0012](docs/adr/0012-embedding-dimension-deployment-configuration.md)).
- Minimal Next.js 16 frontend demonstrating backend integration
  (healthy / degraded / unavailable states).
- Docker Compose development stack with health checks, all services bound
  to 127.0.0.1.
- Quality baselines: PHPUnit, PHPStan, PHP-CS-Fixer, Vitest,
  ESLint/TypeScript; the documentation validation suite (V1–V18);
  GitHub Actions CI.

Not implemented yet: authentication — the security baseline is an open
decision ([OQ-16](docs/development/implementation-plan.md#open-questions-and-assumptions-register));
no real AI provider, retrieval-augmented generation (RAG), agent runtime, or
OHTTP flow.

## Quickstart

```console
$ docker compose up -d --build
$ docker compose ps    # wait until all services report (healthy)
# frontend: http://127.0.0.1:3000
# backend:  http://127.0.0.1:8081
$ docker compose down
```

The full environment-variable table and every local check are documented
in the [setup guide](docs/development/setup.md).

## Engineering process

Engineering conventions, agent workflow, and review rules live in
[AGENTS.md](AGENTS.md) and in the documents under `docs/engineering/`.
