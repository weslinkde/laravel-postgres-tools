# Known issues, gaps and how the package is used

State as of v2.0.0, December 2026. Each item says how sure we are. Re-check against the code before you act on one.

## Open bugs

1. **Temp directory leaks when `pg_dump` fails** (verified in code). `SnapshotFactory::createSnapshotFile()` calls `$directory->delete()` at the end without `finally`. If `dumpToFile()` or `$disk->put()` throws, the temp directory under `temporary_directory_path` stays behind with a partial dump. On one production server, abandoned temp directories of up to 140 MB each had piled up over a year of manual `snapshot:create` runs. Fix: wrap the body in `try { … } finally { $directory->delete(); }` and add a test that forces a dump failure.
2. **Return value of `$disk->put()` is not checked** (verified in code, same method). With a disk configured `'throw' => false` (the Laravel default), a failed upload to S3 returns `false` and the command still reports success. Check the return value and throw.
3. **`--disk` in the `snapshot:load` signature does nothing** (verified). The signature contains a bare `--disk` outside braces, which artisan ignores. There is no way to choose the disk per call; it always comes from `postgres-tools.disk`. Either remove the token or implement `{--disk=}`.
4. **`snapshot:create --compress` does nothing** (verified). `SnapshotFactory` documents the flag as "not used for PostgreSQL custom format"; compression comes from `-Z` in `PG_DUMP_OPTIONS`. Candidate for removal in the next major.
5. **`weslink:snapshot:list` still has `handle(): void`** (verified). It is the only command that does not return `int`. The behaviour is right (an empty list is exit 0), but it breaks the rule in `CLAUDE.md`; change it to return `self::SUCCESS`.
6. **Snapshot files are named `.sql` but are custom-format archives** (verified, `SnapshotFactory` line ~45). Users open them in an editor or try `psql < file` and get binary output. Renaming to `.dump` is a breaking change for anyone who looks snapshots up by file name; if you do it, keep `findByName()` able to find old `.sql` files.

## Behaviour to watch

- **Newer client against an older target server fails the restore** (reproduced). PG 17+ `pg_restore` sends `SET transaction_timeout`, a PG ≤ 16 server rejects it, and `pg_restore` exits 1 although the data is mostly restored. Since 2.0.0 the command reports a failure. At least one consumer project is exposed: its production dumps come from a newer server (archive format 1.16), while its local database runs PG 16. The right fix is on the consumer side: run the local database on the production major version. Only if that is impossible for a real consumer, consider an explicit opt-in to tolerate *named* restore errors. Never a blanket "ignore errors" (see [03-safety-invariants.md](03-safety-invariants.md)).

## Gaps reported by consumer projects

- **Pulling a production snapshot to a developer machine** is manual: `ssh` to the server, `weslink:snapshot:create`, `scp` the file into the local snapshot disk, compare the byte size, `weslink:snapshot:load`. Consumers that use a remote disk (S3) can skip the copy, because `snapshot:load` streams from there.
- **Snapshot disk inside a release directory.** A consumer configured the disk as `database_path('snapshots')` on a deploy setup with `releases/<id>/` directories. Snapshots created on the server landed in the current release and disappeared when old releases were pruned. Recommend a disk outside the release tree (`storage/` is usually shared) or a remote disk.
- **Data-only restore with a table-of-contents filter** (skip the `migrations` table, fix sequences afterwards). One consumer wrote its own `pg_restore --data-only --disable-triggers --use-list` wrapper for demo data. Not in the package.
- **Search indexes and other side effects.** A restore bypasses Eloquent, so Laravel Scout indexes and caches are stale afterwards. That is expected; consumers rebuild indexes themselves.

## How consumers use the package

Several internal Weslink Laravel apps depend on it. Usage seen in 2026:

- Almost all use is **manual**, from a developer's shell: load a production snapshot into the local database (`weslink:snapshot:load <name> --force`), occasionally create one on a server. No cron, scheduler or deploy script calling `weslink:*` was found. Production backups are done with separate tooling, not with this package.
- Constraints in the wild ranged from `^0.5.0` to `^1.4` at the time 2.0.0 shipped. A consumer on `^0.5` does not have the data-loss fix; see "Upgrading consumers" in [04-release.md](04-release.md).
- Database sizes from about 35 MB to 750 MB compressed (custom format, `-Z 3`). The package is designed for 16 GB+, but no consumer of that size was observed in 2026.
- PostgreSQL versions in play: 16 locally and in CI, production servers on 16, 17 and 18. The client-version trap from [01-local-setup.md](01-local-setup.md) will keep coming up as servers get upgraded faster than developer machines.
- A habit worth recommending to consumers: after a load, verify with `php artisan db:show` and a row count of a known table instead of trusting the success message.

## Repository housekeeping

- The repo is public on GitHub (`weslinkde/laravel-postgres-tools`) and published on Packagist. An internal GitLab instance mirrors it read-only; GitHub is the source of truth and the only place CI runs.
- Stale branches: `feat/laravel-13-support` (merged as #23), `fix/silent-data-loss-on-failed-restore` (merged as #27), `christoferw-patch-1` (external, never merged). They can be deleted.
- `PLAN-REMOVE-SPATIE.md` is a completed plan from the 1.0.0 work. Keep it as history or delete it.
- `docker-compose.yml` still has the obsolete `version: '3.8'` key, which only causes a warning.
