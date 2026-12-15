<?php

// Automatic backup settings are Dashboard-owned JSON. They live beside the automatic archives because
// the Dashboard deploy mirror and DwemerDistro's fast-forward update both keep data/databasebackups.
function dashboardBackupSettingsPath(): string
{
    return dirname(__DIR__) . '/data/databasebackups/automatic_backup_settings.json';
}

function dashboardDefaultBackupSettings(): array
{
    return ['enabled' => false, 'keep' => 5, 'last_backup_at' => null, 'interval_hours' => 0, 'max_age_days' => 0,
        'pinned' => [], 'verified' => []];
}

// Minimum gaps between automatic backups that the settings form offers. 0 means every Dashboard open.
const DASHBOARD_BACKUP_INTERVALS = [0, 6, 12, 24, 168];
const DASHBOARD_MAX_PINNED_BACKUPS = 200;

// Accept only known keys and safe values; anything else falls back to the defaults.
function dashboardNormalizeBackupSettings(array $values): array
{
    $settings = dashboardDefaultBackupSettings();
    if (is_bool($values['enabled'] ?? null)) $settings['enabled'] = $values['enabled'];
    $keep = $values['keep'] ?? null;
    if (is_int($keep) && $keep > 0 && $keep < 100) $settings['keep'] = $keep;
    $last = $values['last_backup_at'] ?? null;
    if (is_string($last) && strtotime($last) !== false) $settings['last_backup_at'] = $last;
    if (in_array($values['interval_hours'] ?? null, DASHBOARD_BACKUP_INTERVALS, true)) $settings['interval_hours'] = $values['interval_hours'];
    $age = $values['max_age_days'] ?? null;
    if (is_int($age) && $age >= 0 && $age <= 3650) $settings['max_age_days'] = $age;
    // Pins and verification results are keyed by backup filename; only well-formed names are kept.
    foreach (is_array($values['pinned'] ?? null) ? $values['pinned'] : [] as $name) {
        if (is_string($name) && preg_match('/^(?:auto_backup_[A-Za-z0-9_.-]+\.sql|predelete_[A-Za-z0-9_.-]+\.dump)$/', $name)) $settings['pinned'][] = $name;
    }
    $settings['pinned'] = array_slice(array_values(array_unique($settings['pinned'])), -DASHBOARD_MAX_PINNED_BACKUPS);
    foreach (is_array($values['verified'] ?? null) ? $values['verified'] : [] as $name => $result) {
        if (is_string($name) && preg_match('/^(?:auto_backup_[A-Za-z0-9_.-]+\.sql|predelete_[A-Za-z0-9_.-]+\.dump)$/', $name)
            && is_array($result) && is_bool($result['ok'] ?? null) && is_int($result['at'] ?? null)) {
            $settings['verified'][$name] = ['ok' => $result['ok'], 'at' => $result['at'], 'detail' => substr((string)($result['detail'] ?? ''), 0, 200)];
        }
    }
    $settings['verified'] = array_slice($settings['verified'], -200, null, true);
    return $settings;
}

// One-time read of the settings older Dashboards kept in CHIM's chim_meta.settings. Read-only and never fatal:
// an absent or unreachable CHIM database returns null and the defaults apply.
function dashboardReadLegacyBackupSettings(): ?array
{
    // Read the old database at most once per request; page loads read the settings several times.
    static $done = false, $values = null;
    if ($done) return $values;
    $done = true;
    if (!function_exists('pg_connect')) return null;
    $conn = @pg_connect('host=localhost port=5432 dbname=dwemer user=dwemer password=dwemer connect_timeout=3', PGSQL_CONNECT_FORCE_NEW);
    if (!$conn) return null;
    try {
        $exists = @pg_query($conn, "SELECT to_regclass('chim_meta.settings') IS NOT NULL AS present");
        if (!$exists) return null;
        $legacy = [];
        if (pg_fetch_result($exists, 0, 0) === 't') {
            $rows = @pg_query($conn, "SELECT key, value FROM chim_meta.settings
                WHERE key IN ('AUTOMATIC_DATABASE_BACKUPS', 'AUTOMATIC_BACKUP_MAX_COUNT', 'AUTOMATIC_BACKUP_LAST_TIMESTAMP')");
            if (!$rows) return null;
            foreach (pg_fetch_all($rows) ?: [] as $row) $legacy[$row['key']] = (string)$row['value'];
        }
        $values = [];
        if (isset($legacy['AUTOMATIC_DATABASE_BACKUPS'])) {
            $values['enabled'] = in_array(strtolower(trim($legacy['AUTOMATIC_DATABASE_BACKUPS'])), ['true', '1', 'yes', 'on'], true);
        }
        if (isset($legacy['AUTOMATIC_BACKUP_MAX_COUNT'])) $values['keep'] = (int)$legacy['AUTOMATIC_BACKUP_MAX_COUNT'];
        if (isset($legacy['AUTOMATIC_BACKUP_LAST_TIMESTAMP'])) $values['last_backup_at'] = trim($legacy['AUTOMATIC_BACKUP_LAST_TIMESTAMP']);
        return $values;
    } finally {
        pg_close($conn);
    }
}

// Current settings. Page loads never fail here: an unreadable file or database gives the defaults.
function dashboardBackupSettings(): array
{
    $path = dashboardBackupSettingsPath();
    if (is_file($path)) {
        $decoded = json_decode((string)@file_get_contents($path, false, null, 0, 65536), true);
        return dashboardNormalizeBackupSettings(is_array($decoded) ? $decoded : []);
    }
    // Migrate at most once per request, so an unwritable file is logged once rather than on every read.
    static $migrated = null;
    if ($migrated !== null) return $migrated;
    $legacy = dashboardReadLegacyBackupSettings();
    if ($legacy === null) return $migrated = dashboardDefaultBackupSettings();
    $migrated = dashboardNormalizeBackupSettings($legacy);
    try {
        dashboardWriteBackupSettings($migrated);
    } catch (RuntimeException $e) {
        error_log('[DashboardBackupSettings] Migrated settings could not be saved (' . $e->getMessage() . ')');
    }
    return $migrated;
}

// Read, change and save the settings under an exclusive lock beside the file, so concurrent writers
// (settings form, pins, verification records) never drop each other's changes.
function dashboardUpdateBackupSettings(callable $change): array
{
    $directory = dirname(dashboardBackupSettingsPath());
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the backup folder.');
    }
    $lock = @fopen($directory . '/.settings.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock backup settings.');
    // Keep the lock writable for both the web account and command-line maintenance, like the settings file.
    @chmod($directory . '/.settings.lock', 0664);
    try {
        $settings = dashboardNormalizeBackupSettings($change(dashboardBackupSettings()));
        dashboardWriteBackupSettings($settings);
        return $settings;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// Merge changes into the current settings and save them.
function dashboardSaveBackupSettings(array $changes): array
{
    return dashboardUpdateBackupSettings(static fn(array $settings): array => array_merge($settings, $changes));
}

// Save one backup's verification result, or forget a deleted backup by passing null.
function dashboardRecordBackupVerification(string $filename, ?array $result): void
{
    dashboardUpdateBackupSettings(static function (array $settings) use ($filename, $result): array {
        unset($settings['verified'][$filename]);
        if ($result === null) $settings['pinned'] = array_values(array_diff($settings['pinned'], [$filename]));
        else $settings['verified'][$filename] = ['ok' => $result['ok'], 'at' => time(), 'detail' => $result['detail']];
        return $settings;
    });
}

// Replace the settings file atomically so a reader never sees a partial file.
function dashboardWriteBackupSettings(array $settings): void
{
    $path = dashboardBackupSettingsPath();
    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the backup folder.');
    }
    $temporary = @tempnam($directory, '.settings-');
    if ($temporary === false) throw new RuntimeException('Could not save backup settings.');
    $json = json_encode(dashboardNormalizeBackupSettings($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($temporary, $json) !== strlen($json) || !@chmod($temporary, 0664) || !@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Could not save backup settings.');
    }
}
