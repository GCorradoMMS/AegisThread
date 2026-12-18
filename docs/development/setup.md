<!-- aegis-thread doc header -->
# Setup

Status: Current (M2 — describes the development stack as implemented)
Date: 2026-11-01

This document describes the M2 development environment: how to start the
Docker Compose stack, which URLs and environment variables it uses, and
which checks a developer runs locally. The
[implementation plan](implementation-plan.md) remains the authority for
what M2 delivers.

## Prerequisites

- Docker Engine with Compose **v5.6 or newer** (`docker compose version`
  must work): the stack's `compose.yaml` is authored against v5.6
  syntax — it runs the whole stack.
- The frontend checks additionally need Node.js with npm on the host
  (CI uses Node 26). PHP and Composer are never needed on the host —
  every backend check runs inside the backend image.

## Quickstart

```console
$ docker compose up -d --build
$ docker compose ps                 # wait until postgres, backend,
                                    # worker, and frontend all report
                                    # (healthy)
$ curl -fsS http://127.0.0.1:8081/api/health
$ docker compose down               # add -v to also delete the data volume
```

Copying the root `.env.example` to `.env` is **optional**. Exact behavior:

- Without a root `.env` file, `compose.yaml` interpolates its baked-in
  fallback values (`aegisthread` for database name, user, and password).
  A clean clone therefore boots without any setup.
- To customize `POSTGRES_DB`, `POSTGRES_USER`, or `POSTGRES_PASSWORD`,
  create `.env` **before the first boot**. The PostgreSQL image applies
  these variables only when its data directory is empty; the named volume
  `postgres_data` keeps earlier values, so changing them after a first
  boot has no effect until the volume is recreated with
  `docker compose down -v` (this deletes all local stack data).
- Constraint: `POSTGRES_PASSWORD` must not contain characters that break
  compose interpolation (`` $ ` ``) or URL parsing (`: / @ ? # [ ] %`),
  because it is embedded in `DATABASE_URL` strings by consumers
  (see [.env.example](../../.env.example)).

## Services and URLs

| Service | URL | Notes |
|---|---|---|
| frontend | http://127.0.0.1:3000 | Next.js; renders the backend status (healthy / degraded / unavailable) |
| backend | http://127.0.0.1:8081 | Symfony; `GET /api/health`, `GET /api/configuration`, and the M2 document surface (`POST/GET/DELETE /api/documents`) |
| worker | — (no port) | Messenger consumer for the ingestion queue (ADR-0011); heartbeat-file healthcheck |
| postgres | 127.0.0.1:5432 | PostgreSQL 18 + pgvector 0.8.7 (image `pgvector/pgvector:0.8.7-pg18`) |

All ports are bound to `127.0.0.1` only (the backend's host port is
8081; the container port remains 8080). The skeleton MUST NOT be exposed
beyond loopback: no authentication exists yet — the security baseline is
an open decision
([OQ-16](implementation-plan.md#open-questions-and-assumptions-register)) —
and no network controls exist. Until both are in place, loopback-only
binding is the only permitted exposure; this document states no firewall
or network-policy claims beyond the compose binding itself.

### The worker service

The `worker` service runs the same backend dev image and consumes the
`async_ingestion` transport (`queue_name=ingestion` in
`messenger_messages`; `php bin/console messenger:consume
async_ingestion --time-limit=300 --memory-limit=512M`) under a restart
wrapper: each consume run is bounded, the wrapper refreshes a heartbeat
file between runs, and the healthcheck fails only when that file goes
stale (360 s) — "is the worker making progress", not "is a process
alive". The heartbeat is refreshed only after a consume run lasting at
least 30 s, and five consecutive short-lived runs trip the crash-loop
exit — so a crash-looping worker goes unhealthy and is restarted instead
of reporting healthy. The compose `restart` policy is the outer belt.
Tasks are rows in
`messenger_messages` (PostgreSQL, per
[ADR-0011](../adr/0011-asynchronous-processing-on-postgresql-messenger.md)),
so a stopped or crashed worker loses nothing; `docker compose stop worker`
is safe at any time and a later `docker compose start worker` resumes
from the queue.

### Before any non-loopback exposure

A requirements checklist — not a claim that any of it exists yet:

- An operator-auth decision for the two diagnostic endpoints
  ([OQ-16](implementation-plan.md#open-questions-and-assumptions-register)),
  and a re-assessment of what they disclose.
- `APP_ENV=prod` and an explicit `APP_DEBUG=0`.
- A production runtime instead of `php -S`.
- A per-environment `APP_SECRET` from the real environment or a vault —
  never a committed value.
- Database least privilege: a runtime role separate from the migration
  superuser, with extension provisioning by an admin.
- Digest-pinned images instead of version tags.
- An actual network control — the compose loopback binding is not one.

## Environment variables

This table is the canonical inventory for the current development stack
(M2). "Scope" is where the variable is read. R-/NF-/AC- identifiers
reference the M2 increment brief, which is external to this repository.

| Variable | Scope | Purpose | Default | Secret? |
|---|---|---|---|---|
| `POSTGRES_DB` | root `.env` → compose (postgres service) | Database created on first boot | `aegisthread` | no |
| `POSTGRES_USER` | root `.env` → compose (postgres service) | Superuser created on first boot | `aegisthread` | no |
| `POSTGRES_PASSWORD` | root `.env` → compose (postgres service) | Password for that superuser; interpolated into consumers' DSNs | `aegisthread` | yes — dev-only value; never reuse outside the local stack |
| `DATABASE_URL` | backend (Symfony) | PostgreSQL DSN; the source of truth per [ADR-0002](../adr/0002-postgresql-source-of-truth.md). The DSN deliberately carries no `serverVersion` — it is pinned in `config/packages/doctrine.yaml` | `pdo-pgsql://aegisthread:aegisthread@postgres:5432/aegisthread?connect_timeout=2&charset=utf8` (baked from [backend/.env.example](../../backend/.env.example)) | contains credentials — dev-only here; required by the boot guard |
| `APP_ENV` | backend (Symfony) | Kernel environment: `dev`, `test`, or `prod` | `dev` | no |
| `APP_SECRET` | backend (Symfony) | Framework secret; required by the boot guard | `dev_only_not_a_secret_change_me` | yes — must be replaced with a generated value in every real environment |
| `APP_DEBUG` | backend (Symfony) | Debug mode (detailed error pages). Explicit in `backend/.env.example` because Symfony would otherwise silently default it to enabled outside `prod` — a deliberate loopback-only dev choice (see the checklist below) | `1` | no — but it must be `0` before any non-loopback exposure |
| `DEFAULT_URI` | backend (Symfony) | Base URI for URL generation in non-HTTP (CLI) contexts (`framework.router.default_uri`) | `http://localhost:8080` | no |
| `INGESTION_MAX_DOCUMENT_BYTES` | backend + worker (Symfony) | Submission size limit in bytes (R1); submissions above it are rejected with 413 | `52428800` | no |
| `EMBEDDING_DIMENSION` | backend + worker (Symfony) | Embedding dimension the adapter produces and the pipeline validates against the schema column (R18, ADR-0012); a disagreement with the `vector(1536)` column fails ingestion terminally | `1536` | no |
| `INGESTION_RETRY_COUNT` | backend + worker (Messenger) | Transport retry count before a failing task moves to the failure transport (ADR-0011) | `3` | no |
| `INGESTION_RETRY_DELAY_MS` | backend + worker (Messenger) | Initial retry delay in milliseconds (multiplier grows it) | `60000` | no |
| `INGESTION_RETRY_MULTIPLIER` | backend + worker (Messenger) | Retry backoff multiplier | `2.0` | no |
| `BACKEND_BASE_URL` | frontend (Next.js server process) | Base URL the server uses to fetch `/api/health`; server-only — never prefix with `NEXT_PUBLIC_` | `http://localhost:8081` (code fallback; the compose stack sets `http://backend:8080`) | no |

Notes:

- [backend/.env.dev](../../backend/.env.dev) carries a
  Symfony-skeleton-convention, dev-only `APP_SECRET` (it applies when
  running the app on the host in the `dev` environment; it is not baked
  into the image). Real deployments must override `APP_SECRET` with a
  generated secret regardless.
- Real environment variables always win over values from `.env` files
  (Symfony's dotenv never overrides the process environment).

## Running checks

Where each check runs:

| Check | Where | Command |
|---|---|---|
| Documentation validation (V1–V18) | host, repository root | `bash tools/validate-docs.sh` |
| Backend static analysis | inside the backend image | `docker compose run --rm backend composer stan` (run the cache warmup below first) |
| Backend code style (fix / check) | inside the backend image | `docker compose run --rm backend composer cs-fix` / `composer cs-check` |
| Backend default test suite | inside the backend image | see below — requires an **unreachable** database |
| Backend database tests | inside the backend image | `docker compose run --rm backend vendor/bin/phpunit --group requires-db` (requires the live postgres of the stack) |
| Frontend lint / typecheck / build | host, in `frontend/` | `npm ci`, then `npm run lint`, `npm run typecheck`, `npm run build` |
| Frontend unit tests | host, in `frontend/` | `npm run test` (`npm run test:watch` during development) |

Notes:

- The frontend `typecheck` script runs `next typegen` before
  `tsc --noEmit`: the generated `next-env.d.ts` and route types are
  gitignored, so type-checking without generating them first fails on a
  fresh checkout. Generating first makes the check work on any clone.
- The phpunit configuration pins `APP_ENV` to `test` with PHPUnit's
  `force="true"` attribute. This is deliberate: real process environment
  (for example an `APP_ENV=dev` injected by a `docker compose run` on a
  machine with a local `backend/.env`) would otherwise win and boot the
  suites onto the dev kernel, where `framework.test` is not applied.
- On a dev machine with a local, gitignored `backend/.env`, `docker
  compose run` injects that file's variables into the check containers —
  they apply to every in-container check, which is safe by construction:
  the phpunit suites are force-pinned to `APP_ENV=test` by
  `phpunit.xml.dist` (see the previous note), and the default suite
  overrides `DATABASE_URL` as documented in the backend details below.

Backend details:

```console
# Static analysis. One container for warmup + analysis: PHPStan reads the
# Symfony dev container that the warmup produces, and containers started by
# `docker compose run` are ephemeral — separate invocations would discard
# the warmed cache before the analysis reads it.
$ docker compose run --rm backend \
    sh -c 'php bin/console cache:warmup --env=dev && composer stan'

# Default suite. The -e override points DATABASE_URL at a closed port on
# purpose: the default suite excludes the `requires-db` group and two of
# its contract tests assert database-unavailable behavior — against a
# reachable database they fail BY DESIGN.
$ docker compose run --rm \
    -e DATABASE_URL='pdo-pgsql://aegisthread:aegisthread@127.0.0.1:59999/aegisthread?connect_timeout=2' \
    backend composer test

# Live-database suite (stack must be up; the one-shot `migrate` service has
# then already applied the migrations). One-time fixture: the tests connect
# to the suffixed test database (<db>_test) — create it once per volume:
$ echo "SELECT 'CREATE DATABASE aegisthread_test' WHERE NOT EXISTS \
    (SELECT FROM pg_database WHERE datname = 'aegisthread_test')\gexec" \
    | docker compose exec -T postgres psql -U aegisthread -d aegisthread
$ docker compose run --rm backend vendor/bin/phpunit --group requires-db
```

Run `requires-db` suites serially. They share and purge data in the same
scratch test database, so concurrent invocations against that database can
interfere with one another.

## M2 ingestion: usage and operator procedures

### Identity (provisional, no security claims)

The document routes resolve identity from the documented **`X-Aegis-User`
request header** (a user id from the `users` table; the user's row also
determines the tenant). The header is UNAUTHENTICATED — provisional
identity for development while the auth baseline is open
([OQ-16](implementation-plan.md#open-questions-and-assumptions-register));
no security property is claimed for it. An unresolvable identity is
denied like any other denial: a persisted denial record first
([ADR-0010](../adr/0010-single-tenant-deployment-with-row-level-tenant-scoping.md),
R14), then a static 404.

User and tenant rows are operator data — create them as needed:

```console
$ docker compose exec -T postgres psql -U aegisthread -d aegisthread \
    -c "INSERT INTO users (id, email, tenant_id, created_at)
        VALUES ('<uuid>', 'dev@example.com', '00000000-0000-0000-0000-000000000001', now())"
```

### Document lifecycle

```console
# Submit (raw bytes as the body; identifiers-only 202 answer):
$ curl -sS -X POST -H 'Content-Type: text/plain' -H 'X-Aegis-User: <user-id>' \
    --data-binary @document.txt http://127.0.0.1:8081/api/documents
{"documentId":"…","status":"pending"}

# Poll state; reason codes surface here for failed documents (R5):
$ curl -sS -H 'X-Aegis-User: <user-id>' http://127.0.0.1:8081/api/documents/<id>

# Derived artifacts (extracted text, chunks, embedding dimensions):
$ curl -sS -H 'X-Aegis-User: <user-id>' http://127.0.0.1:8081/api/documents/<id>/artifacts

# List the caller's own documents; delete (cascades derived data, purges
# queued and failed tasks for the document):
$ curl -sS -H 'X-Aegis-User: <user-id>' http://127.0.0.1:8081/api/documents
$ curl -sS -X DELETE -H 'X-Aegis-User: <user-id>' http://127.0.0.1:8081/api/documents/<id>
```

Submission rejections map to defined error bodies: 415 unsupported
content type, 413 over `INGESTION_MAX_DOCUMENT_BYTES`, 400 empty body.
Accepted submissions commit the document row and its queue task in ONE
transaction (atomic enqueue, ADR-0011) and answer 202 immediately.

### Rebuild derived artifacts (R17)

```console
$ docker compose exec backend php bin/console aegis:ingestion:rebuild-artifacts --all
$ docker compose exec backend php bin/console aegis:ingestion:rebuild-artifacts --document=<id>
```

The rebuild re-runs the same parse → chunk → embed → store pipeline over
the authoritative source content; output carries identifiers and lengths
only.

### Changing the embedding dimension

The embedding dimension is deployment configuration, while the schema
column is fixed by migration
([ADR-0012](../adr/0012-embedding-dimension-deployment-configuration.md));
changing the dimension is therefore an ordered procedure, not a
configuration edit alone:

1. Write the reviewed migration that recreates the
   `document_chunks.embedding` vector column (and its index) for the new
   dimension. The one-shot `migrate` compose service applies pending
   migrations on every stack start (step 3), so the migration is applied
   by restarting, not by editing configuration.
2. Set `EMBEDDING_DIMENSION` to the same value on the backend **and** the
   worker (both services read it; see the environment table above).
3. Restart the stack (`docker compose up -d`) so both services and the
   migration runner pick up the change.
4. Re-derive every existing embedding:
   `docker compose exec backend php bin/console aegis:ingestion:rebuild-artifacts --all`.
5. Verify via the configuration report
   (`curl -fsS http://127.0.0.1:8081/api/configuration`), which exposes
   the configured dimension truthfully.

Until the rebuild completes, stored embeddings still carry the old
dimension; any task processed against a disagreeing dimension fails
terminally with `DIMENSION_MISMATCH` and writes nothing.

### Latency demonstration (NF1, reference stack only)

```console
$ docker compose exec backend \
    php -d memory_limit=1G bin/console aegis:ingestion:latency-demo
```

Submits 20 documents spanning ~1 KiB to ~50 MB, polls to completion,
writes `var/ingestion-latency.csv` (per-document sizes and timings), and
FAILS unless ≥95 % complete within 300 s. Options: `--documents`,
`--min-bytes`, `--max-bytes`, `--timeout-seconds`, `--csv`.

### Failure transport (R8)

Tasks that fail through every retry sit in the `failed` queue for
operator inspection — no silent drop, no auto-redelivery:

```console
$ docker compose exec backend php bin/console messenger:failed:show
$ docker compose exec backend php bin/console messenger:failed:retry <id>   # explicit operator action
$ docker compose exec backend php bin/console messenger:failed:remove <id>  # explicit operator action
```

Terminal ingestion failures (unsupported/malformed/empty/dimension
mismatch) are a different path by design: the document itself carries the
failure — `status=failed` with the machine-readable reason code (R5) —
and the task acknowledges on redelivery instead of retrying forever.
Deleting the document removes its queued and failed task rows in the same
transaction (R11).

## Dev-grade caveats

- The backend serves through `php -S`, PHP's single-threaded development
  server: one request at a time. It exists to make the skeleton runnable,
  not to serve concurrent traffic.
- `php -S` reads and buffers the full request body before the
  Content-Length preflight check rejects an oversized submission with 413:
  an oversized submission costs memory and transfer before it is
  rejected. A production front layer with a body-size limit caps that
  cost; `php -S` alone does not.
- The backend image includes the development dependencies (PHPUnit,
  PHPStan, PHP-CS-Fixer) and runs the dev server as its default command.
  It is a development image, not a deployment artifact.
- The backend container healthcheck accepts both HTTP 200 (healthy) and
  503 (degraded — for example, database down) as proof of liveness: it
  answers "is the backend process alive", not "is every dependency
  healthy". Dependency state is visible in the `/api/health` body and in
  the frontend rendering. The rationale is documented in the
  [compose.yaml](../../compose.yaml).
- Stack data (including all database contents) lives in the named volume
  `postgres_data`; `docker compose down -v` deletes it.

## Architecture pointers

- `backend/` — Symfony application, layered as `src/Domain` (no framework
  dependencies), `src/Application` (use cases), `src/Infrastructure`
  (adapters), `src/Interface` (HTTP controllers).
- `frontend/` — Next.js client; `tools/` — the documentation validation
  suite.
- The application-owned domain seams: `src/Domain/Ai` (`ModelGateway`,
  `EmbeddingGateway` — [ADR-0008](../adr/0008-provider-neutral-ai-boundary.md))
  and `src/Domain/Ohttp` (`OhttpTransport` —
  [ADR-0005](../adr/0005-ohttp-behind-transport-abstraction.md)).
  M2 ships the single M2 seam adapter, the deterministic test adapter
  behind `EmbeddingGateway` (`Infrastructure\Ai`);
  `ModelGateway` and `OhttpTransport` have no adapter behind them yet —
  real provider selection is OQ-05, and no provider SDK exists in the
  dependency set.
- Database schema changes live as versioned Doctrine PHP migrations in
  `backend/migrations/`; the one-shot `migrate` compose service applies
  them (`--all-or-nothing`) on every stack start.

## Links

- [Implementation plan](implementation-plan.md)
- [System design](../architecture/system-design.md)
- [Glossary](../product/glossary.md)
