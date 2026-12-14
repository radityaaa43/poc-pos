# 0003. Deploy automatically from main to Coolify

- **Status:** accepted
- **Date:** 2026-12-06
- **Issue:** #735

## Context

ADR 0001 removed the upstream VPS deploy job: deploying was a manual step. The maintainer now wants a
running site that follows `main` without manual work, on free hosting (Oracle Cloud Always Free).

## Decision

Every push to `main` deploys automatically. Coolify, self-hosted on the Oracle VM, watches the
repository through its GitHub App, builds `docker/prod/Dockerfile` and runs `docker-compose.prod.yml`
(app, queue, scheduler, MySQL). GitHub Actions still only build and test; they do not deploy.
Setup and operations: `docs/deployment.md`.

Update 2026-12-13: Oracle had no free A1 capacity, so the demo runs on Northflank's free Sandbox
instead. Northflank builds the same `docker/prod/Dockerfile` on every push and runs the same three
roles. The Coolify setup stays documented for a self-hosted VM.

Update 2026-12-14 (#753): on Northflank a commit deploys only after the `Tests` workflow is green on it.
Northflank's build on push is off; `.github/workflows/deploy-demo.yml` starts the build through the
Northflank API. Each deploy also runs `PermissionSeeder` and `RoleSeeder` after migrating.

## Consequences

- What merges to `main` is live minutes after its `Tests` run is green; `main` must stay releasable.
- Migrations run on every deploy (`migrate --force`); a broken migration fails the deploy and is fixed
  forward.
- Secrets live only in the host's environment (Coolify, or a Northflank secret group), never in the
  repository.
- Supersedes the "No automatic deploy" point of ADR 0001.
