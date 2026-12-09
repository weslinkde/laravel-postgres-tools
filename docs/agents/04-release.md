# Releases

Releases are fully automatic. Never tag, bump a version or edit `CHANGELOG.md` by hand.

## How it works

- `.github/workflows/release.yml` runs `semantic-release` on every push to `master` (config: `.releaserc.json`).
- It reads the Conventional Commit messages since the last tag, picks the version, writes `CHANGELOG.md`, commits it as `chore(release): X.Y.Z [skip ci]`, tags `vX.Y.Z` and creates a GitHub release. Packagist picks up the tag on its own.
- The workflow skips commits that start with `chore(release)`, so the release commit does not trigger another release.
- It runs with the default `GITHUB_TOKEN` and `contents: write`. `master` has no branch protection (checked 2026-12-09); if someone adds protection, the release commit push will fail until the bot is allowed to push.

| Commit type | Release |
|-------------|---------|
| `feat` | minor |
| `fix`, `perf`, `refactor`, `docs`, `style`, `test`, `build`, `ci` | patch |
| `chore` | none |
| `!` after the type, or a `BREAKING CHANGE:` footer | **major** |

Note that `docs:` produces a patch release too. Feature PRs are squash-merged, so **the PR title becomes the commit message** and decides the version. Check it before merging.

## History you should know

| Version | Date | What |
|---------|------|------|
| 0.5.x | 2025-10 | Built on `spatie/laravel-db-snapshots`. Restore failures were silent. Some consumers still pin `^0.5` |
| 1.0.0 | 2025-12-15 | Spatie dependencies removed, own `Snapshot`, `SnapshotFactory`, dumper and events (`PLAN-REMOVE-SPATIE.md` is the historical plan for this, in German, and fully done). Config key moved from `db-snapshots.temporary_directory_path` to `postgres-tools.temporary_directory_path` |
| 1.1.0 – 1.3.1 | 2026-01 – 03 | `--exclude-table-data`, Laravel 10/11 support, auto-create the target database on `snapshot:load --database`, `--database` honoured by `snapshot:create` |
| 1.4.0 | 2026-03-31 | Laravel 13, Laravel 10 dropped |
| **2.0.0** | 2026-08-28 | Fail loudly (see [03-safety-invariants.md](03-safety-invariants.md)). Breaking: non-zero exit codes for "already exists", "does not exist", "no snapshots", "snapshot not found" and a declined confirmation; `PostgresDumper::getDumpCommand()` returns an array; the protected helpers `echoToFile`, `determineQuote` and `isWindows` are gone; `bin_path` / `PG_BIN_PATH` added |

## Upgrading consumers to 2.x

Consumers on `^0.5` or `^1.x` do not get the data-loss fix until they change the constraint. When you help a consumer upgrade:

1. `composer require weslinkde/laravel-postgres-tools:^2.0`
2. If they published the config, add the `bin_path` key from this repo's `config/postgres-tools.php` (and on 0.5.x, rename the old `db-snapshots` config).
3. Set `PG_BIN_PATH` if the client on their machines is older than their production server.
4. Check deploy scripts or cron jobs that call `weslink:*` commands and relied on exit code 0 for "not found" cases.
