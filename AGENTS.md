# Dwemer-Dashboard Agent Notes

## Ownership: servers versus Dashboard

- Each mod server (CHIM/HerikaServer, STOBE/StobeServer, DIALECTIC/DialecticServer, LORKHAN/LorkhanServer, REIGN/ReignServer) owns its own logs, Playthrough Saves and mod database tools in its Control Panel. Do not add mod log viewers, playthrough views or per-mod database operations back to the Dashboard.
- The Dashboard owns only Distro service logs and the Kagrenac MCP panel ([distro_debugger.php](distro_debugger.php)), and whole-PostgreSQL backup, restore, automatic backups, safe recovery and maintenance ([data_manager.php](data_manager.php), titled Database Manager).
- Never run a server's playthrough or database SQL from the Dashboard, and never bootstrap a server (its config, profile or SQL class) for Database Manager work. The Kagrenac MCP panel is the one exception: it reads the CHIM and STOBE OpenRouter keys and CHIM's MCP settings.

## Mixed-version switch and compatibility

- Servers use the Dashboard's shared storage pages only while `lib/storage_fragment.php` exists. That file is removed, so current and older servers keep their own pages. Do not add it back.
- Keep these compatibility URLs. They must never redirect a request back to the page that linked to them:
  - `database_manager.php`: GET redirects to Database Manager (keeps `embed=1`); any other method returns 409 and changes nothing.
  - `data_manager.php?mod=chim|stobe|dialectic|lorkhan`: GET redirects to that server's `ui/playthrough_manager.php` (keeps `embed=1`, and a valid LORKHAN `installation_id`); any other method returns 409. `mod=all`, `mod=shared` or no mod opens Database Manager.
  - `distro_debugger.php?tab=chim|stobe|dialectic|reign|lorkhan` (also with `embed=1`): shows a notice linking to that server's Control Panel. Never redirect automatically; older LORKHAN servers redirect their log page here.

## Database Manager

- Distro database backups are separate from each server's selected-table Playthrough Saves.
- [lib/cluster_backup.php](lib/cluster_backup.php) implements unfiltered `pg_dumpall` for manual and automatic full PostgreSQL exports, including databases and cluster globals. Do not narrow this to the mod databases or a table allowlist.
- [api/storage_action.php](api/storage_action.php) handles actions directly; [lib/storage_manager_actions.php](lib/storage_manager_actions.php) identifies backup scope. Preserve full-cluster versus legacy-backup detection.
- Full-cluster backups require `psql` restoration to a clean PostgreSQL instance or Recover safely. The legacy restore tool must not pretend it can restore the whole cluster.
- [lib/storage_tools.php](lib/storage_tools.php) and [api/storage_tools.php](api/storage_tools.php) resolve backup locations and listings, restore legacy SQL backups, run maintenance across every cluster database except `postgres` (with a lock timeout so a busy table skips that database) and report read-only database sizes. Preserve path validation, backup identity checks and the preview-token restore confirmation.
- Automatic backup settings are Dashboard JSON in `data/databasebackups/automatic_backup_settings.json` ([lib/backup_settings.php](lib/backup_settings.php)). That folder survives the local deploy mirror and DwemerDistro's fast-forward update. Settings in CHIM's `chim_meta.settings` are read once, read-only, as a migration. Never fail a page load when the CHIM database is absent.

## Validation

- For routing changes, check every compatibility URL and absent-server behaviour.
- For restore or maintenance changes, verify target scope and rejection paths in disposable databases and temporary backup directories.
- Never run destructive backup-restore or maintenance tests against the user's active data. Do not treat an HTTP success as proof of restored content or in-game behaviour.
