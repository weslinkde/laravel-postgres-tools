# Local setup

## Requirements

- PHP 8.2+ with `pdo_pgsql` (CI tests 8.3 and 8.4; PHPStan runs on 8.2)
- Composer
- Docker with Compose (`composer docker:up` calls `docker-compose`; Compose v2 works as well)
- PostgreSQL client binaries (`pg_dump`, `pg_restore`, `psql`, `createdb`, `dropdb`) **of major version 16 or newer**. See the version rule below.

## Test database

`docker-compose.yml` starts `postgres:16-alpine` as container `postgres_tools_test`:

| Setting | Value |
|---------|-------|
| Host / port | `127.0.0.1:5433` (5433, so it does not collide with a local Postgres on 5432) |
| Database / user / password | `postgres_tools_test` / `postgres_tools_test` / `secret` |
| Volume | `laravel-postgres-tools_postgres_data` (small, safe to delete) |

```bash
composer docker:up     # docker-compose up -d --wait, returns once the healthcheck passes
composer docker:down
```

You do not need a `.env`. `tests/Integration/IntegrationTestCase.php` falls back to exactly these values when `DB_*` env vars are missing. `.env.sample` documents the same values. To test against another server, export `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. CI does that and uses port 5432.

The Compose warning "the attribute `version` is obsolete" is harmless.

## The client version rule

`pg_restore` reads only archives written by a `pg_dump` of the **same major version or older**. `pg_dump` refuses to dump a server newer than itself. So the client on the machine has to be at least as new as the server:

Archive versions observed in 2026: a pg_dump 16.15 wrote format **1.15**, and a newer production server (17 or 18) wrote **1.16**, which a PG 16 client could not read. Do not rely on a fixed mapping table. Read the header instead: `pg_restore --list <file> | head` prints the format and the dumping version, and `head -c 16 <file> | xxd` shows the raw `PGDMP` magic followed by the major, minor and revision bytes.

The error you get when the client is too old:

```
pg_restore: error: unsupported version (1.15) in file header
```

This error caused the August 2026 incident (a PG 14 `pg_restore` first on `PATH`, a dump from PG 16). On macOS with Homebrew, the versioned formulas `postgresql@16`, `postgresql@17` etc. are keg-only and **not** on `PATH`, so an old unversioned `postgresql` install can win silently. Check with:

```bash
which pg_restore && pg_restore --version
```

Two ways to fix it:

1. Put the right client first on `PATH`, e.g. `export PATH="/opt/homebrew/opt/postgresql@16/bin:$PATH"`.
2. Pin the client for the package: `PG_BIN_PATH=/opt/homebrew/opt/postgresql@16/bin` (config key `postgres-tools.bin_path`). It applies to all five binaries. This is the preferred fix for consumer apps.

A client in Docker also works for inspecting a file: `docker run --rm -v "$PWD":/d postgres:18-alpine pg_restore --list /d/<file>`. The package itself only calls native binaries.

## Workbench

`composer build` / `composer start` build and serve the Testbench workbench (`workbench/config/` contains a `filesystems.php` and `postgres-tools.php`). Nobody used it during 2026. The test suites are the real development loop.
