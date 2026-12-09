# Testing

## Suites

Defined in `phpunit.xml.dist`. Pest, Orchestra Testbench, random execution order.

| Suite | Contents | Needs Postgres | Command |
|-------|----------|----------------|---------|
| Unit | `tests/Unit/`, `tests/ArchTest.php`, `tests/ExampleTest.php` | no | `composer test:unit` |
| Integration | `tests/Integration/` (extends `IntegrationTestCase`) | yes, plus client binaries on `PATH` | `composer test:integration` |
| both | | yes | `composer test` |

`composer docker:test` runs `docker:up`, the integration suite and `docker:down` in one go.

Baseline at 2.1.1 (2026-12-09): **43 unit, 69 integration, 0 skipped**. If you see skips, something is wrong.

Also required before a PR: `composer analyse` (PHPStan level 5, `phpstan-baseline.neon` is empty, keep it that way) and `vendor/bin/pint --test`.

## Reading a red integration run

Without a reachable database the integration suite does **not** pass. Expect roughly *41 failed, 28 skipped, 0 assertions*. `IntegrationTestCase::setUp()` marks a test skipped when `DB::connection('pgsql')->getPdo()` throws, but many tests fail first in setup code that already touches the database or the client binaries.

Before you debug a failure, check:

1. `0 assertions` or many failures in every file → the container is not running. `composer docker:up`.
2. `unsupported version (x.y) in file header` or `server version mismatch` → wrong client on `PATH`, see [01-local-setup.md](01-local-setup.md).
3. One test fails and others pass → a real bug. Re-run with the printed `Random Order Seed` (`vendor/bin/pest --order-by=random --random-order-seed=<seed>`) to reproduce ordering effects.

Integration tests create databases and snapshot files with random names (`<prefix>_<time>_<rand>`) and remove them in `tearDown()`. A killed run can leave databases behind in the test container. `composer docker:down` followed by `docker volume rm laravel-postgres-tools_postgres_data` resets everything.

## What the safety tests cover

These tests protect the invariants in [03-safety-invariants.md](03-safety-invariants.md). Do not weaken or delete them to get a change through.

| Test | Guards against |
|------|----------------|
| `tests/Integration/SnapshotLoadTest.php`: unreadable archive, empty file | Dropping tables before discovering the archive cannot be restored. Asserts exit code 1 **and** that a row in the target table survives |
| `tests/Unit/Support/PostgresHelperTest.php` (`archiveHeader(1, 99)`) | Version detection. Builds a synthetic `PGDMP` header with an impossible version, so the "client too old" path is tested without installing two Postgres versions |
| `tests/Unit/SnapshotTest.php` | Truncated streams from remote disks being accepted |
| `tests/Unit/SnapshotFactoryTest.php` | Temporary dumps left behind on failure; failed or truncated uploads reported as success; an existing same-name snapshot deleted after a failed upload |
| `tests/Unit/Dumper/PostgresDumperTest.php` | Shell injection: a table name like `users; touch /tmp/pwned` must stay a single argv element |
| `tests/Unit/Commands/ListDatabasesTest.php` | An unreachable server reported as an empty list instead of a failure |
| `tests/Unit/Commands/LoadSnapshotTest.php`, `ListSnapshotsTest.php` | Option handling of `snapshot:load` and the "no snapshots" / "not found" paths |

Not covered by an automated test: a real dump from a newer server restored with an older client. It was verified by hand once (PG 16 dump, PG 14 client via `bin_path`: exit 1, data intact) but needs two installed Postgres versions, so it is not in CI.

## Writing tests

- Integration tests use `generateTestDatabaseName()` / `generateTestSnapshotName()` so cleanup is automatic. Do not hard-code names.
- When a test proves something does *not* happen (no data loss, no drop), assert on the database state, not only on the exit code or the output.
- A static factory (`PostgresHelper::createForConnection()`) is hard to mock. Prefer an integration test against the container over mocking it.

## CI

`.github/workflows/run-tests.yml`, on every push that touches PHP, composer or phpunit files:

- Matrix PHP 8.3, 8.4 × Laravel 12 (Testbench 10), 13 (Testbench 11). Four jobs, `fail-fast`, 5 minute timeout. Laravel 11 was dropped in December 2026 (#30): Packagist lists advisories against every 11.x release and Composer refuses to install them.
- Runner pinned to `ubuntu-26.04`, service container `postgres:${{ matrix.postgres }}` (currently 18) on port 5432. The client binaries come preinstalled with the runner image (PG 18.7 on Ubuntu 26.04), and **client and server must have the same major version**, see the client rules in [01-local-setup.md](01-local-setup.md). A guard step ("Check that the PostgreSQL client matches the server") fails the job with a clear message when they differ.
- History: in December 2026, `ubuntu-latest` moved to 26.04 without notice. The PG 18 client then failed every restore against the old `postgres:16` service with `transaction_timeout` errors. When you move to a newer runner image, update `matrix.postgres` in the same commit.
- Locally, `docker-compose.yml` still runs `postgres:16`, so use a PG 16 client locally. You can raise both to 18 together if you like.
- PHP 8.2 is allowed by `composer.json` but only covered by the PHPStan workflow, not by tests.

Other workflows:

- `phpstan.yml`: PHPStan on PHP 8.2.
- `fix-php-code-style-issues.yml`: runs Pint and **auto-commits** style fixes to your branch. Pull before you push again, or you will get a rejected push.
- `dependabot-auto-merge.yml`: merges Dependabot updates for GitHub Actions automatically.
- `release.yml`: see [04-release.md](04-release.md).

## Agent tooling trap

Some Claude Code setups have a pre-tool hook that blocks Bash commands containing strings like `DROP TABLE` or `drop database`, even inside a heredoc for a PR body or a test fixture. That is a false positive, not a failure of your change. Write such text with the file edit tool or into a file instead.
