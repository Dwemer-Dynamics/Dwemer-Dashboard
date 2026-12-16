<?php
require_once __DIR__ . '/backup_settings.php';
require_once __DIR__ . '/cluster_backup.php';
/**
 * Dashboard-owned automatic backup management.
 * This is the source of truth for automatic database backups.
 */

if (!function_exists('dashboardAutomaticBackupLogInfo')) {
    function dashboardAutomaticBackupLogInfo(string $message): void
    {
        error_log('[DashboardAutomaticBackup] ' . $message);
    }
}

if (!function_exists('dashboardAutomaticBackupLogWarn')) {
    function dashboardAutomaticBackupLogWarn(string $message): void
    {
        error_log('[DashboardAutomaticBackup] ' . $message);
    }
}

class DashboardAutomaticBackup {


    private $backupDir;
    private $maxBackups = 5;

    public function __construct() {
        $this->backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'databasebackups' . DIRECTORY_SEPARATOR;
        $this->maxBackups = dashboardBackupSettings()['keep'];
    }

    public function isEnabled() {
        return dashboardBackupSettings()['enabled'];
    }

    // Only the automatic export holds the directory lock. Older writers never took it, so
    // their files are safe to reclaim only if they predate this boot.
    private function cleanupInterruptedExports(): void {
        $boot = null;
        if (!function_exists('posix_geteuid')) {
            dashboardAutomaticBackupLogWarn('Skipped interrupted export cleanup: cannot verify file ownership.');
            return;
        }
        $owner = posix_geteuid();
        $removed = 0;
        $bytes = 0;
        foreach (new DirectoryIterator($this->backupDir) as $entry) {
            // tempnam uses a six- or nineteen-character suffix across supported installations.
            if (!preg_match('/\A\.cluster-(auto-)?(?:errors-)?(?:[A-Za-z0-9]{6}|[A-Za-z0-9]{19})\z/', $entry->getFilename(), $match)) continue;
            $path = $entry->getPathname();
            $stat = @lstat($path);
            if (!$stat) {
                dashboardAutomaticBackupLogWarn('Could not inspect interrupted export: ' . $entry->getFilename());
                continue;
            }
            if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
                || $stat['uid'] !== $owner || ($stat['mode'] & 07777) !== 0600) continue;
            if (empty($match[1])) {
                if ($boot === null) {
                    $boot = preg_match('/^btime (\d+)$/m', (string)@file_get_contents('/proc/stat'), $time) ? (int)$time[1] : 0;
                    if (!$boot) dashboardAutomaticBackupLogWarn('Skipped legacy export cleanup: boot time unavailable.');
                }
                if (!$boot || $stat['mtime'] >= $boot) continue;
            }
            if (!@unlink($path)) {
                dashboardAutomaticBackupLogWarn('Could not remove an interrupted export: ' . $entry->getFilename());
                continue;
            }
            $removed++;
            $bytes += $stat['size'];
        }
        if ($removed) dashboardAutomaticBackupLogInfo("Removed $removed interrupted export files (" . self::formatFileSize($bytes) . ")");
    }

    public function createBackup(bool $useInterval = false) {
        if (!$this->isEnabled()) {
            dashboardAutomaticBackupLogInfo("Automatic backup skipped - feature is disabled");
            return false;
        }
        if (!is_dir($this->backupDir) && !mkdir($this->backupDir, 0755, true) && !is_dir($this->backupDir)) {
            return false;
        }

        // Lock the directory itself so web and CLI triggers use the same inode without a lock file.
        if (realpath($this->backupDir) !== rtrim($this->backupDir, DIRECTORY_SEPARATOR)) {
            dashboardAutomaticBackupLogWarn('Automatic backup skipped: unexpected backup directory.');
            return false;
        }
        $lock = @fopen($this->backupDir, 'r');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            if (!empty($busy)) dashboardAutomaticBackupLogInfo('Automatic backup already running.');
            else dashboardAutomaticBackupLogWarn('Could not lock the automatic backup directory.');
            return false;
        }

        try {
            if (!$this->shouldCreateBackup($useInterval)) return false;
            $this->cleanupInterruptedExports();
            $timestamp = date('Y-m-d_H-i-s');
            $filename = "auto_backup_cluster_{$timestamp}.sql";
            $filepath = $this->backupDir . $filename;

            dashboardAutomaticBackupLogInfo("Creating backup file: " . $filename);

            $host = 'localhost';
            $port = '5432';
            $username = 'dwemer';

            $backupError = '';
            $backupCreated = dashboardCreateClusterBackup($filepath, $host, $port, $username, 'dwemer', $backupError, $lock);

            if ($backupCreated && file_exists($filepath) && filesize($filepath) > 0) {
                $fileSize = filesize($filepath);
                dashboardAutomaticBackupLogInfo("Automatic database backup created successfully: " . $filename . " (Size: " . self::formatFileSize($fileSize) . ")");
                $verification = dashboardVerifyBackupFile($filepath);
                try {
                    dashboardRecordBackupVerification($filename, $verification);
                } catch (RuntimeException $e) {
                    dashboardAutomaticBackupLogWarn("Could not record backup verification: " . $e->getMessage());
                }
                // A backup that failed verification never triggers retention, so older good backups stay.
                if (!$verification['ok']) {
                    dashboardAutomaticBackupLogWarn("Automatic backup verification failed: " . $filename . " - " . $verification['detail']);
                    return false;
                }
                $this->cleanupOldBackups();
                $this->updateBackupCheckDate();
                return true;
            }

            dashboardAutomaticBackupLogWarn("Automatic database backup failed: " . ($backupError !== '' ? $backupError : 'file not created or empty'));
            return false;
        } catch (Exception $e) {
            dashboardAutomaticBackupLogWarn("Automatic database backup error: " . $e->getMessage());
            return false;
        } finally {
            // Close only our descriptor. An export that outlives PHP must retain the lock.
            fclose($lock);
        }
    }

    public function getBackups() {
        $backups = [];

        if (!is_dir($this->backupDir)) {
            return $backups;
        }

        $files = scandir($this->backupDir);
        foreach ($files as $file) {
            if (strpos($file, 'auto_backup_') === 0 && substr($file, -4) === '.sql') {
                $filepath = $this->backupDir . $file;
                $backups[] = [
                    'filename' => $file,
                    'filepath' => $filepath,
                    'size' => filesize($filepath),
                    'date' => filemtime($filepath),
                    'formatted_date' => date('Y-m-d H:i:s', filemtime($filepath))
                ];
            }
        }

        usort($backups, function($a, $b) {
            return $b['date'] - $a['date'];
        });

        return $backups;
    }

    // Pinned backups and backups that failed verification never count toward the keep limit. Pinned
    // backups are never removed. Of the failed ones only the newest is kept, for diagnosis. Other backups
    // beyond the keep limit, or older than the age limit when one is set, are deleted, newest kept first.
    private function cleanupOldBackups() {
        $settings = dashboardBackupSettings();
        $this->maxBackups = $settings['keep'];
        $unpinned = array_filter($this->getBackups(), static fn(array $backup): bool => !in_array($backup['filename'], $settings['pinned'], true));
        $failed = static fn(array $backup): bool => ($settings['verified'][$backup['filename']]['ok'] ?? true) === false;
        $backups = array_values(array_filter($unpinned, static fn(array $backup): bool => !$failed($backup)));
        $oldest = $settings['max_age_days'] > 0 ? time() - $settings['max_age_days'] * 86400 : null;
        foreach (array_slice(array_values(array_filter($unpinned, $failed)), 1) as $backup) $backups[] = $backup + ['failed' => true];
        foreach ($backups as $index => $backup) {
            if (empty($backup['failed']) && $index < $this->maxBackups && ($oldest === null || $backup['date'] >= $oldest || $index === 0)) continue;
            if (unlink($backup['filepath'])) {
                dashboardAutomaticBackupLogInfo("Deleted old automatic backup: " . $backup['filename']);
                try {
                    dashboardRecordBackupVerification($backup['filename'], null);
                } catch (RuntimeException $e) {
                    dashboardAutomaticBackupLogWarn("Could not update backup records: " . $e->getMessage());
                }
            } else {
                dashboardAutomaticBackupLogWarn("Failed to delete old automatic backup: " . $backup['filename']);
            }
        }
    }

    public static function formatFileSize($bytes) {
        if ($bytes == 0) return '0 Bytes';
        $k = 1024;
        $sizes = ['Bytes', 'KB', 'MB', 'GB'];
        $i = floor(log($bytes) / log($k));
        return round($bytes / pow($k, $i), 2) . ' ' . $sizes[$i];
    }

    public function deleteBackup($filename) {
        $filepath = $this->backupDir . $filename;
        if (strpos($filename, 'auto_backup_') !== 0 && strpos($filename, 'predelete_') !== 0) {
            dashboardAutomaticBackupLogWarn("Attempted to delete non-automatic backup file: " . $filename);
            return false;
        }

        if (file_exists($filepath) && unlink($filepath)) {
            dashboardAutomaticBackupLogInfo("Manual deletion of automatic backup: " . $filename);
            try {
                dashboardRecordBackupVerification($filename, null);
            } catch (RuntimeException $e) {
                dashboardAutomaticBackupLogWarn("Could not update backup records: " . $e->getMessage());
            }
            return true;
        }

        return false;
    }

    // Any backup attempt waits 10 minutes after the last one. Only the Dashboard home page trigger also
    // waits the chosen interval, counted from the newest backup that did not fail verification; the backup
    // taken before a restore or Compact keeps the 10-minute gap only.
    public function shouldCreateBackup(bool $useInterval = false) {
        $settings = dashboardBackupSettings();
        $cooldownSeconds = 600;
        $intervalSeconds = $useInterval ? max(600, $settings['interval_hours'] * 3600) : 600;

        try {
            $backups = $this->getBackups();
            $latest = $backups[0] ?? null;
            $latestGood = array_values(array_filter($backups, static fn(array $backup): bool => ($settings['verified'][$backup['filename']]['ok'] ?? true) !== false))[0] ?? null;
            if (($latest !== null && time() - (int)$latest['date'] < $cooldownSeconds)
                || ($latestGood !== null && time() - (int)$latestGood['date'] < $intervalSeconds)) {
                dashboardAutomaticBackupLogInfo("Skipping automatic backup: recent backup exists within cooldown window");
                return false;
            }

            $lastBackupAt = $settings['last_backup_at'];
            $last = $lastBackupAt === null ? false : strtotime($lastBackupAt);
            if ($last !== false && (time() - $last) < $intervalSeconds) {
                dashboardAutomaticBackupLogInfo("Skipping automatic backup: last backup timestamp within cooldown window");
                return false;
            }

            return true;
        } catch (Exception $e) {
            dashboardAutomaticBackupLogWarn("Error checking backup requirement: " . $e->getMessage());
            return true;
        }
    }

    public function updateBackupCheckDate() {
        try {
            $timestamp = date('Y-m-d H:i:s');
            dashboardSaveBackupSettings(['last_backup_at' => $timestamp]);

            dashboardAutomaticBackupLogInfo("Updated last backup timestamp to: {$timestamp}");
        } catch (Exception $e) {
            dashboardAutomaticBackupLogWarn("Error updating backup timestamp: " . $e->getMessage());
        }
    }
}

function initializeDashboardAutomaticBackup(bool $useInterval = false) {
    try {
        $backup = new DashboardAutomaticBackup();
        $backup->createBackup($useInterval);
    } catch (Exception $e) {
        dashboardAutomaticBackupLogWarn("Failed to initialize automatic backup system: " . $e->getMessage());
    }
}

// $useInterval is true only for the Dashboard home page trigger.
function deferredDashboardAutomaticBackupInit(bool $useInterval = false) {
    static $hasRun = false;
    if ($hasRun) {
        return;
    }
    $hasRun = true;
    initializeDashboardAutomaticBackup($useInterval);
}
