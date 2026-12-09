# Safety invariants and why they exist

## The incident (August 2026)

A consumer app ran `php artisan weslink:snapshot:load <name> --force` to load a production snapshot locally. The command:

1. dropped all 69 tables of the target database,
2. started `pg_restore`, which failed immediately with `pg_restore: error: unsupported version (1.15) in file header` (a PG 14 client and a PG 16 dump),
3. printed `Snapshot loaded!` and exited with 0.

The result was an empty database and no error. Root causes:

- `PostgresHelper::restoreSnapshot()` ran the process and returned it without checking `isSuccessful()`; the caller threw the result away. The same pattern was in `createDatabase`, `dropDatabase`, `listDatabases`, `getDatabaseSize`, `vacuumAnalyze`, `dumpSchema` and `dumpData`.
- Tables were dropped **before** anything checked that the archive was readable.
- `checkIfDatabaseExists()` searched stdout with `str_contains`, so a failing `psql` looked like "database does not exist".
- 8 of 12 commands had `handle(): void`, so even printed errors ended with exit code 0.

The fix shipped as PR #27 and release **2.0.0** (major because exit codes and a public method signature changed). The review that followed also found the issues listed under "Other bugs fixed in 2.0.0".

## The invariants

Keep all of them. Each one exists because its absence caused or nearly caused data loss.

1. **Every process result is checked.** A failed `pg_dump`, `pg_restore`, `psql`, `createdb` or `dropdb` throws `RestoreFailed` or `DatabaseOperationFailed`. Both extend `ProcessFailed`, which puts exit code, stdout and stderr into the message. Never return an unchecked `Process` to a caller, and never add an "ignore errors" switch: it is the direct way back to silent failure.

2. **Verify before you destroy.** `Snapshot::load()` runs in this order and must stay in it:
   1. resolve the file; for non-local disks stream it to `temporary_directory_path`, compare the written byte count with `$disk->size()`, and fail on any short write;
   2. `PostgresHelper::assertSnapshotIsRestorable()`: runs `pg_restore --list`, which reads only the header and table of contents and never connects to a server;
   3. only then create the database (`--database`) or drop the tables;
   4. restore;
   5. delete the streamed temp file in `finally`.

   Use the full `pg_restore --list`, not a header check alone: empty and truncated files have no `PGDMP` header to inspect. `readArchiveVersion()` parses the header only to produce a useful message ("archive format version 1.15, client: pg_restore (PostgreSQL) 14.24"), and returns `null` for files that are not custom-format archives.

3. **Drop on the connection you restore to.** `dropAllCurrentTables()` once used the default connection while restoring into `--connection=X`, so it emptied the wrong database. Pass the resolved connection name through.

4. **No shell, ever.** Every process is an argument array. `PostgresDumper::getDumpCommand()` returns an array. Table names, hosts and extra options come from config, env vars and CLI options (`--table`, `PG_INCLUDE_TABLES`); in 1.x they were concatenated into a shell string and could inject commands.

5. **Write dumps with `--file`, never redirect stdout.** `pg_dump > file` writes to an unseekable target, so pg_dump leaves out the data offsets, and `pg_restore --jobs` then cannot restore in parallel. Before 2.0.0, `PG_RESTORE_JOBS` silently had no effect for that reason.

6. **SQL values go through psql variables.** Database names are passed with `--set dbname=...` and used as `:'dbname'`, with the SQL sent on stdin (`--file -`) and `ON_ERROR_STOP=1` (see `checkIfDatabaseExists()`). `psql -c` does **not** interpolate variables, so do not "simplify" it into `-c`.

7. **Passwords never go on the command line.** `PostgresHelper` sets `PGPASSWORD` in the process environment; `PostgresDumper` writes a temporary pgpass file and sets `PGPASSFILE`.

8. **Exit codes mean something.** Every `handle()` returns `int`. Anything that did not do what was asked returns `self::FAILURE`: already exists, does not exist, snapshot not found, confirmation declined, process failed. An empty listing is a success (0). Scripts and CI depend on this.

## Other bugs fixed in 2.0.0

- `streamToLocalFile()` ignored `fwrite` results and never compared sizes. A truncated 16 GB download from S3 passed the preflight, because the table of contents sits at the start of the file, and failed only after the drop.
- `weslink:database:clone` used the fixed temporary snapshot name `temp-snapshot`. Parallel clones collided, and a user's own snapshot with that name could be deleted. It now uses `clone-<db>-<8 random chars>` and deletes it in `finally`.
- `weslink:snapshot:create --database` was ignored by the dumper (fixed in 1.3.1).

## Decisions and their trade-offs

- **No escape hatch for `pg_restore` warnings.** `pg_restore` exits non-zero with "errors ignored on restore: N" for problems such as missing roles or extensions that some users consider harmless. The package treats that as a failure. The default dump options (`--no-owner --no-acl --no-privileges`) avoid the common causes. If a real consumer needs tolerance, add an explicit, opt-in, per-call option that still reports the errors. Do not change the default.
- **The breaking release was deliberate.** Reverting the "not found" exit codes to 0 would have allowed a patch release, but it would also have kept scripts blind to failures.
- **Only custom-format (or directory/tar) archives can be loaded.** The preflight runs `pg_restore --list` on every file, so a plain-text SQL dump is rejected before anything is dropped. That is correct: `pg_restore` cannot restore plain SQL anyway. `readArchiveVersion()` returns `null` for such files only so that the error message stays accurate. If you change `PG_DUMP_OPTIONS`, keep `-Fc`.

## Before you change restore code

- Read `Snapshot::load()` and `PostgresHelper::restoreSnapshot()` / `assertSnapshotIsRestorable()` in full.
- Run `tests/Integration/SnapshotLoadTest.php` against the container; it proves that a broken archive leaves the data intact.
- Ask: "If this step fails, which tables have already been dropped?" If the answer is not "none", move the step before the drop.
