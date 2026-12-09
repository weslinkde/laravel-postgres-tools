# Maintainer handbook

Written for the AI agents and developers who maintain this package after the original author left (December 2026). `CLAUDE.md` in the repo root describes the architecture. These pages hold what the code does not tell you: how to get a working setup, how to trust a test run, why the code is shaped the way it is, and what is still open.

| Page | Read it when |
|------|--------------|
| [01-local-setup.md](01-local-setup.md) | You are setting up the repo or a test fails with a connection or `pg_restore` version error |
| [02-testing.md](02-testing.md) | You run, write or debug tests, or touch CI |
| [03-safety-invariants.md](03-safety-invariants.md) | You change anything in `PostgresHelper`, `Snapshot`, `SnapshotFactory`, `PostgresDumper` or a command's exit code. **Read before editing restore code.** |
| [04-release.md](04-release.md) | You merge to `master` or need to know what version a change produces |
| [05-known-issues.md](05-known-issues.md) | You look for work, or a consumer reports a problem |

## Five-minute start

```bash
composer install
composer docker:up            # Postgres 16 on 127.0.0.1:5433
composer test:unit            # 33 tests, no database needed
composer test:integration     # 69 tests, needs the container
composer analyse              # PHPStan level 5, must stay at 0 errors
vendor/bin/pint --test        # code style
composer docker:down
```

Verified on 2026-12-09 at v2.0.0: all of the above green with PHP 8.4 and a PostgreSQL 16 client.

## The one thing to remember

This package drops tables and then restores into them. A restore that fails after the drop and reports success empties a database without anyone noticing. That happened in production in August 2026 and is the reason for 2.0.0. Every change has to keep the rules in [03-safety-invariants.md](03-safety-invariants.md).
