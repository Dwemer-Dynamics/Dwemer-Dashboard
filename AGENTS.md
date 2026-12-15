# Dwemer-Dashboard Agent Notes

## Ownership: servers versus Dashboard

- Each mod server (CHIM/HerikaServer, STOBE/StobeServer, DIALECTIC/DialecticServer, LORKHAN/LorkhanServer, REIGN/ReignServer) owns its own logs, Playthrough Saves and mod-specific database tools in its Control Panel. Do not add mod log viewers, playthrough views or mod-specific database tools back to the Dashboard.
- The Dashboard owns Distro service logs ([distro_debugger.php](distro_debugger.php)) and Database Manager ([data_manager.php](data_manager.php)): whole-cluster PostgreSQL backup, restore, automatic backups, safe recovery and maintenance, plus generic PostgreSQL admin views and actions on individual databases (size and table details, single-database `pg_dump`, VACUUM, session activity).
- Database Manager treats every database alike. It holds no mod-specific schema, table or playthrough logic, no Playthrough Saves and no mod tools; for a mod database, point users to that mod's Control Panel instead.
- Never run a server's playthrough or database SQL from the Dashboard, and never bootstrap a server (its config, profile or SQL class) for Database Manager work.

## Mixed-version switch

- Servers use the Dashboard's shared storage pages only while `lib/storage_fragment.php` exists. That file is removed, so older CHIM, STOBE and DIALECTIC servers fall back to their own Playthrough Saves pages. Do not add it back.
- Older servers' Control Panel tabs that point at Dashboard pages no longer work as before until the server is updated: `distro_debugger.php?tab=<mod>` shows the Distro page, `data_manager.php?mod=lorkhan` shows Database Manager, and `database_manager.php` returns a 404.
- The Dashboard keeps no redirects or notices for mod pages. `distro_debugger.php` always shows the Distro page, and `data_manager.php` always shows Database Manager, whatever `tab` or `mod` value an older link sends. `view` only picks a Database Manager tab (overview, backups or advanced).

## Database Manager

- Distro database backups are separate from each server's selected-table Playthrough Saves.
- [lib/cluster_backup.php](lib/cluster_backup.php) implements unfiltered `pg_dumpall` for manual and automatic full PostgreSQL exports, including databases and cluster globals. Do not narrow this to the mod databases or a table allowlist.
- [api/storage_action.php](api/storage_action.php) handles actions directly; [lib/storage_manager_actions.php](lib/storage_manager_actions.php) identifies backup scope. Preserve full-cluster versus legacy-backup detection.
- Full-cluster backups require `psql` restoration to a clean PostgreSQL instance or Recover safely. The legacy restore tool must not pretend it can restore the whole cluster.
- [lib/storage_tools.php](lib/storage_tools.php) and [api/storage_tools.php](api/storage_tools.php) resolve backup locations and listings, restore legacy SQL backups, run maintenance across every cluster database except `postgres` (with a lock timeout so a busy table skips that database) and report read-only database sizes. Preserve path validation, backup identity checks and the preview-token restore confirmation.
- Read views in [api/storage_tools.php](api/storage_tools.php) (`backups`, `sizes`, `health`, `tables`, `activity`) are GET-only, read-only, row-bounded and run under a 2.5 s `statement_timeout`. Database Manager does not poll them.
- Every mutation goes through `api/storage_action.php`: `sm_guard()` CSRF and scope checks plus the shared file lock. Call `session_write_close()` before long shell or database work.
- Validate every browser-supplied database name with `sm_require_database()` against the live `pg_database` list. Pass names to `psql`/`pg_dump` through `PGDATABASE` (never `-d`/`--dbname`, which also accept connection strings), quote identifiers with `pg_escape_identifier()` and send values as query parameters.
- `sm_compact_database()` is the single VACUUM FULL ANALYZE path for Compact all and the per-database Compact action. Keep its 30 s `lock_timeout` busy handling.
- Per-database Back up streams a `pg_dump -Fc` custom-format `.dump` through the native download pattern. It restores with `pg_restore`, not the legacy SQL restore tool.
- `sm_dump_database()` is the single `pg_dump` path. It refuses unless the target folder has the database size plus 1 GB free, and passes `--lock-wait-timeout=30s` so a table held by a game fails the dump quickly. pg_dump disables `statement_timeout` in its own session, so do not rely on `PGOPTIONS` for it.
- Activity redacts string and dollar-quoted literals and `password=` values from query text before it leaves the server.
- Protected databases are listed once, in `SM_PROTECTED_DATABASES` in `lib/storage_tools.php` (PostgreSQL's own and every mod database). The server refuses to delete them, and refuses to delete or duplicate any database with open sessions. Add new mod databases to that list; do not add a second list.
- Delete database requires the exact typed name, then writes a `pg_dump -Fc` `predelete_<db>_<timestamp>.dump` to `data/databasebackups/`, checks it with `pg_restore --list`, and only then runs `DROP DATABASE` without `FORCE`. Duplicate uses `CREATE DATABASE ... TEMPLATE`, validates the new name with `^[a-z_][a-z0-9_]{0,62}$`, and needs the source size plus 1 GB of free disk.
- Cancel query and End session signal only a `client backend` that is not the current request. Autovacuum, replication and background workers are refused.
- Pre-delete `.dump` files appear in the backup list for download, verify and delete only. `sm_backup_file()` accepts them only when a caller opts in, so restore and Recover safely stay SQL-only.
- Automatic backups trigger only when the Dashboard home page (`index.php`) loads, and before a restore or Compact all. `interval_hours` sets the minimum gap (never under 10 minutes). Do not add cron, systemd or service triggers.
- Settings JSON also stores `interval_hours`, `max_age_days`, `pinned` filenames and `verified` results. Pinned backups never count toward the keep limit and are never age-deleted; files are never renamed to mark them. New keys default safely, so older settings files migrate without loss.
- Automatic backup settings are Dashboard JSON in `data/databasebackups/automatic_backup_settings.json` ([lib/backup_settings.php](lib/backup_settings.php)). That folder survives the local deploy mirror and DwemerDistro's fast-forward update. Settings in CHIM's `chim_meta.settings` are read once, read-only, as a migration. Never fail a page load when the CHIM database is absent.

## Validation

- For routing changes, check absent-server behaviour.
- For restore or maintenance changes, verify target scope and rejection paths in disposable databases and temporary backup directories.
- Never run destructive backup-restore or maintenance tests against the user's active data. Do not treat an HTTP success as proof of restored content or in-game behaviour.
