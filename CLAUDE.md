# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a Laravel package that provides PostgreSQL-specific database management tools. It handles large databases (16GB+) with custom snapshot/restore operations and provides utilities for creating, dropping, and cloning PostgreSQL databases.

**Read `docs/agents/README.md` first.** It is the maintainer handbook: local setup and the PostgreSQL client version trap, how to read a test run, the safety invariants behind 2.0.0, the release process, and known open issues. Read `docs/agents/03-safety-invariants.md` before you change any restore, dump or exit-code logic.

## Development Commands

### Testing
```bash
# Run all tests
composer test

# Run tests with coverage
composer test-coverage

# Run PHPStan static analysis
composer analyse
```

### Code Quality
```bash
# Fix code style issues (Laravel Pint - PSR-12)
composer format
```

### Development Environment
```bash
# Build the workbench environment
composer build

# Start the test server
composer start

# Docker-based integration tests
composer docker:up    # Start PostgreSQL container
composer docker:down  # Stop container
composer docker:test  # Run integration tests with Docker
```

## Architecture

### Core Components

**PostgresHelper** (`src/Support/PostgresHelper.php`)
- Central service class for all PostgreSQL operations
- Uses Symfony Process to execute native PostgreSQL commands (`pg_dump`, `pg_restore`, `createdb`, `dropdb`, `psql`)
- Factory method: `PostgresHelper::createForConnection(string $connectionName)` validates driver is `pgsql` and extracts connection config
- Handles database credentials via `PGPASSWORD` environment variable for secure authentication
- All Process calls use `setTimeout(0)` for large database operations
- `binary(string $name)` resolves every client binary through `config('postgres-tools.bin_path')`, so a project can pin a client version instead of relying on `PATH`
- Every process result is checked. Failures throw `RestoreFailed` / `DatabaseOperationFailed` (both extend `ProcessFailed`, which formats exit code, stdout and stderr into the message) — never return a failed Process to the caller
- `assertSnapshotIsRestorable()` runs `pg_restore --list` as a preflight. It only reads the archive header and TOC and never connects, so it can run before any table is dropped

**Snapshot** (`src/Snapshot.php`)
- Core snapshot class for database dumps
- `load()` resolves (and, for remote disks, streams) the dump file and preflights it **before** dropping tables — dropping first and discovering an unreadable archive afterwards is what turns an error into data loss
- Implements streaming for non-local disks to handle large files without loading into memory
- Dispatches custom events (LoadingSnapshot, LoadedSnapshot, etc.)
- Uses Laravel Prompts for visual feedback during long-running operations

**SnapshotFactory** (`src/SnapshotFactory.php`)
- Creates snapshots using PostgresDumper
- Handles disk configuration and snapshot file naming
- Dispatches CreatingSnapshot and CreatedSnapshot events
- Dumps into a temporary directory that is removed in `finally`, then copies the dump to the disk and compares the stored size with the local file. A failed or truncated upload throws `CannotStoreSnapshot` and is deleted, unless a snapshot of the same name existed before - never delete a file this run did not create

**PostgresSnapshotRepository** (`src/PostgresSnapshotRepository.php`)
- Repository for managing snapshot files on configured disk
- Methods: `getAll()`, `findByName()`
- Bound to container using disk configuration from `config/postgres-tools.disk`

**PostgresDumper** (`src/Dumper/PostgresDumper.php`)
- PostgreSQL-specific pg_dump wrapper
- Supports table filtering (include/exclude)
- Uses PGPASSFILE for secure password handling
- Configurable extra options for pg_dump
- `getDumpCommand()` returns an argument array and writes via `--file`; never build a shell string here, and never go back to redirecting stdout — an unseekable target makes pg_dump omit the data offsets that `pg_restore --jobs` needs

**DbDumperFactory** (`src/DbDumperFactory.php`)
- Factory to create PostgresDumper instances from Laravel database connections
- Injects configuration from `config/postgres-tools.addExtraOption`

### Support Classes

**TemporaryDirectory** (`src/Support/TemporaryDirectory.php`)
- Manages temporary directory creation and cleanup
- Used for streaming non-local disk files

**Format** (`src/Support/Format.php`)
- Utility for human-readable file size formatting

### Events

All events are in `src/Events/`:
- `CreatingSnapshot`, `CreatedSnapshot`
- `LoadingSnapshot`, `LoadedSnapshot`
- `DeletingSnapshot`, `DeletedSnapshot`

### Commands

All commands use the `weslink:` namespace:

1. **weslink:snapshot:create** - Creates database dumps using `pg_dump` (custom format, `-Z 3 -Fc`, file name ends in `.sql`)
2. **weslink:snapshot:load** - Preflights, then restores dumps using `pg_restore` with parallel jobs support
3. **weslink:snapshot:list** - Lists snapshots on the configured disk
4. **weslink:snapshot:delete** - Removes snapshot files from configured disk
5. **weslink:database:create** - Creates new PostgreSQL databases via `createdb`
6. **weslink:database:drop** - Drops databases via `dropdb --force` (confirms in production)
7. **weslink:database:clone** - Clones databases by creating a temporary snapshot and restoring it into a new database
8. **weslink:database:list** - Lists databases with owner and size
9. **weslink:database:size** - Shows database and table sizes
10. **weslink:database:vacuum** - Runs `VACUUM ANALYZE`
11. **weslink:schema:dump** - Dumps the schema only
12. **weslink:data:dump** - Dumps the data only

Commands use `AsksForSnapshotName` trait for consistent snapshot name handling.

All `handle()` methods return `int`. Anything that failed to do what was asked returns `self::FAILURE`; an empty listing is a success.

### Configuration Flow

1. Package config published to `config/postgres-tools.php`
2. Key settings:
   - `disk`: Laravel filesystem disk for snapshot storage (default: 'snapshots')
   - `default_connection`: Database connection (default: 'pgsql')
   - `temporary_directory_path`: For streaming non-local disk files
   - `bin_path`: Directory holding the PostgreSQL client binaries (env `PG_BIN_PATH`, empty = resolve from `PATH`)
   - `tables`/`exclude`: Filter tables in snapshots (supports env vars `PG_INCLUDE_TABLES`, `PG_EXCLUDE_TABLES`)
   - `addExtraOption`: pg_dump flags (includes `--no-owner --no-acl --no-privileges -Z 3 -Fc`)
   - `jobs`: Parallel restore jobs via `PG_RESTORE_JOBS` env var

### Service Provider Bindings

`PostgresToolsServiceProvider` extends standard Laravel `ServiceProvider`:
- Merges package config
- Registers PostgresSnapshotRepository binding
- Registers all commands
- Publishes config file

## Key Technical Details

**Large Database Optimization**
- Uses native PostgreSQL tools directly (not Laravel's database layer) for maximum performance
- Supports custom format dumps (`-Fc`) which are smaller and allow parallel restore
- Streaming implementation prevents memory exhaustion on non-local storage

**Connection Handling**
- Validates `pgsql` driver requirement in `PostgresHelper::createForConnection()`
- Handles read replicas by checking `read.host.0` and falling back to `read.host` or `host`
- Supports `connect_via_database` config for special connection scenarios

**Security**
- Uses `PGPASSFILE` environment variable for secure password handling
- Production confirmation required for destructive operations (drop database)
- Command injection protection: every process is built as an argument array, never a shell string. `PostgresDumper::getDumpCommand()` returns an array and writes via `--file` instead of redirecting stdout — table names and hosts come from config and CLI options and must never reach a shell
- Database names are passed to `psql` as variables (`:'dbname'`) rather than interpolated into SQL

## Testing

Uses Pest PHP for testing with Orchestra Testbench for Laravel package testing environment:

- **Unit Tests** (`tests/Unit/`) - Test individual components with mocks
- **Integration Tests** (`tests/Integration/`) - Require running PostgreSQL database
- **Architecture Tests** (`tests/ArchTest.php`) - Enforce package structure

Integration tests need the Docker database (`composer docker:up`, port 5433) and PostgreSQL client binaries of version 16 or newer. Without the database the integration suite fails and skips en masse with 0 assertions: that means "start the container", not "the code is broken". Baseline at 2.1.1: 43 unit and 69 integration tests, 0 skipped. Details in `docs/agents/02-testing.md`.

Integration tests extend `IntegrationTestCase` which provides:
- PostgreSQL availability checks
- Test database/snapshot lifecycle management
- Docker Compose configuration for CI/CD

## Dependencies

- `symfony/process` - For executing PostgreSQL CLI tools
- `laravel/prompts` - For CLI interactions
- `illuminate/contracts`, `illuminate/filesystem`, `illuminate/support` - Laravel core
- Supports Laravel 12 and 13
- PHP 8.2+ required
