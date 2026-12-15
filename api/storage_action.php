<?php
require_once dirname(__DIR__) . '/lib/storage_manager_guard.php';
require_once dirname(__DIR__) . '/lib/storage_tools.php';
require_once dirname(__DIR__) . '/lib/automatic_backup.php';

// Actions finish by throwing their JSON result so every path shares one response writer.
class StorageActionResult extends RuntimeException
{
    public function __construct(public array $result) { parent::__construct('Storage action finished.'); }
}
function sm_action_finish(bool $ok, string $message, array $details = []): never
{
    throw new StorageActionResult(['ok' => $ok, 'message' => $message, 'details' => $details]);
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
$bufferLevel = ob_get_level();
$nativeDownload = false;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        throw new InvalidArgumentException('Use an action button in Database Manager.');
    }
    // PHP discards every field when a request exceeds post_max_size, so check before reading the scope.
    $postLimit = sm_ini_bytes((string)ini_get('post_max_size'));
    if (!$_POST && !$_FILES && $postLimit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $postLimit) {
        http_response_code(413);
        throw new InvalidArgumentException(sm_upload_limit_message());
    }
    $input = $_POST;
    $mod = $input['mod'] ?? ''; $operation = $input['operation'] ?? '';
    // Mod databases, playthroughs and their tools belong to each server's own Control Panel.
    if ($mod !== 'all' || !is_string($operation)) throw new InvalidArgumentException('These tools moved to the mod server\'s Control Panel. Nothing was changed.');
    $nativeDownload = ($input['native_download'] ?? '') === '1' && in_array($operation, ['download_backup','export_backup','backup_database'], true);
    sm_guard();
    $scalar = static function (string $key, int $max = 240) use ($input): string {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max) throw new InvalidArgumentException('Invalid ' . $key . '.');
        return trim($value);
    };
    $destination = $scalar('destination') ?: 'chim';
    if (!in_array($destination, ['chim','dialectic'], true)) throw new InvalidArgumentException('Choose a destination for an unlabeled backup.');
    $upload = $_FILES['backup'] ?? null;
    $_FILES = [];
    if ($operation === 'export_backup') {
        $path = tempnam(sys_get_temp_dir(), 'distro-cluster-');
        if ($path === false) throw new StorageBackupException('Could not prepare the export file.');
        register_shutdown_function(static function () use ($path): void { if (is_file($path)) unlink($path); });
        $error = '';
        if (!dashboardCreateClusterBackup($path, 'localhost', '5432', 'dwemer', 'dwemer', $error)) throw new StorageBackupException($error);
        $filename = 'manual_backup_cluster_' . date('Y-m-d_H-i-s') . '.sql';
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    if ($operation === 'backup_database') {
        $database = sm_require_database($input['database'] ?? '');
        // Nothing below writes the session; release it so other Dashboard pages stay usable during the dump.
        session_write_close();
        $path = tempnam(sys_get_temp_dir(), 'distro-database-');
        if ($path === false) throw new StorageBackupException('Could not prepare the backup file.');
        register_shutdown_function(static function () use ($path): void { if (is_file($path)) unlink($path); });
        $error = '';
        if (!sm_dump_database($database, $path, $error)) throw new StorageBackupException($error);
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($database . '_' . date('Y-m-d_H-i-s') . '.dump'));
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    if ($operation === 'compact_database') {
        $database = sm_require_database($input['database'] ?? '');
        session_write_close();
        // As with Compact all, a due automatic backup runs first when automatic backups are on.
        deferredDashboardAutomaticBackupInit();
        $result = sm_compact_database($database);
        sm_action_finish($result['ok'], !$result['ok'] ? 'Compacting ' . $database . ' failed.'
            : (!empty($result['warning']) ? $database . ' was busy and was skipped.' : $database . ' was compacted.'), [$result]);
    }
    if (in_array($operation, ['cancel_backend','terminate_backend'], true)) {
        $pid = filter_var($input['pid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($pid === false) throw new InvalidArgumentException('Choose a session from the activity list.');
        $terminate = $operation === 'terminate_backend';
        $backendStart = $scalar('backend_start', 64);
        if (strtotime($backendStart) === false) throw new InvalidArgumentException('Choose a session from the activity list.');
        $signalled = sm_signal_backend($pid, $backendStart, $terminate);
        sm_action_finish($signalled, $signalled ? ($terminate ? 'Session ' . $pid . ' was ended.' : 'Cancel was sent to session ' . $pid . '.')
            : 'Session ' . $pid . ' could not be signalled. It may have just finished.');
    }
    if ($operation === 'delete_database') {
        $database = sm_require_database($input['database'] ?? '');
        if (!hash_equals($database, $scalar('confirm_name', 63))) throw new InvalidArgumentException('Type the exact database name to confirm. Nothing was deleted.');
        session_write_close();
        $deleted = sm_delete_database($database);
        sm_action_finish(true, $database . ' was deleted. Its pre-delete backup ' . $deleted['backup'] . ' is in the backup list.');
    }
    if ($operation === 'duplicate_database') {
        $database = sm_require_database($input['database'] ?? '');
        $target = $scalar('new_name', 63);
        session_write_close();
        $created = sm_duplicate_database($database, $target);
        sm_action_finish(true, $database . ' was copied to ' . $created . '.');
    }
    if (in_array($operation, ['verify_backup','pin_backup'], true)) {
        if ($scalar('source') !== 'automatic') throw new InvalidArgumentException('Only automatic and pre-delete backups can be verified or pinned.');
        $filename = $scalar('filename');
        $path = sm_backup_file('automatic', $filename, true);
        session_write_close();
        $verification = $operation === 'verify_backup' ? dashboardVerifyBackupFile($path) : null;
        $pinned = $scalar('pinned') === '1';
        try {
            if ($verification !== null) dashboardRecordBackupVerification($filename, $verification);
            else dashboardUpdateBackupSettings(static function (array $settings) use ($filename, $pinned): array {
                $settings['pinned'] = array_values(array_diff($settings['pinned'], [$filename]));
                if ($pinned && count($settings['pinned']) >= DASHBOARD_MAX_PINNED_BACKUPS) {
                    throw new InvalidArgumentException('You can pin up to ' . DASHBOARD_MAX_PINNED_BACKUPS . ' backups. Unpin one first. Nothing was changed.');
                }
                if ($pinned) $settings['pinned'][] = $filename;
                return $settings;
            });
        } catch (RuntimeException $e) {
            throw new StorageBackupException('The backup record could not be saved. Check that the Dashboard data folder is writable.');
        }
        if ($verification !== null) sm_action_finish($verification['ok'], ($verification['ok'] ? 'Verified: ' : 'Verification failed: ') . $filename . '. ' . $verification['detail']);
        sm_action_finish(true, ($pinned ? 'Pinned: ' : 'Unpinned: ') . $filename . '.');
    }
    if (in_array($operation, ['preview_restore','restore_backup','download_backup','delete_backup'], true)) {
        $source = $scalar('source'); $filename = $scalar('filename');
        if ($source === 'upload') {
            if (is_array($upload) && in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                http_response_code(413);
                throw new InvalidArgumentException(sm_upload_limit_message());
            }
            if (!in_array($operation, ['preview_restore','restore_backup'], true) || !is_array($upload)
                || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')) throw new InvalidArgumentException('Choose a complete backup file. Check the server upload limit if the file is too large.');
            $filename = basename($upload['name']); $path = $upload['tmp_name'];
            if (!preg_match('/\.sql$/i', $filename)) throw new InvalidArgumentException('Choose a supported SQL backup.');
        } else $path = sm_backup_file($source, $filename, in_array($operation, ['download_backup','delete_backup'], true));
        if ($operation === 'download_backup') {
            if ($source !== 'automatic') throw new InvalidArgumentException('This backup is restore-only.');
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($filename));
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }
        if ($operation === 'delete_backup') {
            if ($source !== 'automatic') throw new InvalidArgumentException('This backup is restore-only.');
            $deleted = (new DashboardAutomaticBackup())->deleteBackup($filename);
            sm_action_finish($deleted, $deleted ? 'Automatic backup deleted: ' . $filename : 'Failed to delete backup file.');
        }
        $backupScope = sm_backup_scope($path, $filename, true, $destination);
        if (!empty($backupScope['cluster'])) throw new InvalidArgumentException('This is a full PostgreSQL backup. Place it in a server backup folder and use Recover safely in the backup list; the mod restore tool cannot restore the entire server.');
        $scope = $backupScope['scope_label'];
        $identity = hash_file('sha256', $path);
        if ($identity === false || filesize($path) === 0) throw new InvalidArgumentException('The backup is empty or unreadable.');
        if ($operation === 'preview_restore') {
            $token = bin2hex(random_bytes(24));
            $_SESSION['storage_restore_preview'] = compact('token','mod','source','filename','identity','scope','destination') + ['expires' => time() + 300];
            throw new StorageActionResult(['ok' => true, 'preview' => ['token' => $token, 'scope' => $scope, 'filename' => $filename, 'bytes' => filesize($path), 'expires' => time() + 300, 'combined' => true]]);
        }
        $saved = $_SESSION['storage_restore_preview'] ?? [];
        unset($_SESSION['storage_restore_preview']);
        if (($saved['expires'] ?? 0) < time() || !hash_equals($saved['token'] ?? '', $scalar('preview_token'))
            || array_diff_assoc(compact('mod','source','filename','identity','scope','destination'), $saved)) throw new InvalidArgumentException('The backup or preview changed. Preview it again. Nothing was restored.');
        // Restore exactly the confirmed bytes, even if a server archive changes afterward.
        $stageDirectory = sys_get_temp_dir() . '/storage-restore-' . bin2hex(random_bytes(16));
        if (!mkdir($stageDirectory, 0700)) throw new RuntimeException('Could not prepare the restore.');
        $prepared = $stageDirectory . '/' . basename($filename);
        register_shutdown_function(static function () use ($prepared, $stageDirectory): void {
            if (is_file($prepared)) unlink($prepared);
            rmdir($stageDirectory);
        });
        if (!copy($path, $prepared) || !hash_equals($identity, hash_file('sha256', $prepared) ?: '')) {
            throw new InvalidArgumentException('The backup changed while preparing the restore. Preview it again. Nothing was restored.');
        }
        // As before, a due automatic backup runs first when automatic backups are on.
        deferredDashboardAutomaticBackupInit();
        $restoreError = '';
        $restored = sm_restore_backup_file($prepared, $destination, $restoreError);
        sm_action_finish($restored, $restored ? $backupScope['scope_short_label'] . ' database restore completed. Restart the affected servers and games.'
            : 'Restore failed. Some databases may already have changed. Check the details before trying again.',
            $restored ? [] : [['label' => $scope, 'ok' => false, 'output' => $restoreError]]);
    }
    if ($operation === 'save_backup_settings') {
        $keep = filter_var($input['keep'] ?? null, FILTER_VALIDATE_INT);
        $enabled = $scalar('enabled');
        if ($keep === false || $keep < 1 || $keep > 10 || !in_array($enabled, ['0','1'], true)) throw new InvalidArgumentException('Choose 1–10 backups to keep.');
        $interval = filter_var($input['interval_hours'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($interval, DASHBOARD_BACKUP_INTERVALS, true)) throw new InvalidArgumentException('Choose how often automatic backups run.');
        $maxAge = filter_var($input['max_age_days'] ?? null, FILTER_VALIDATE_INT);
        if ($maxAge === false || $maxAge < 0 || $maxAge > 3650) throw new InvalidArgumentException('Choose 0–3650 days for the age limit.');
        try {
            dashboardSaveBackupSettings(['enabled' => $enabled === '1', 'keep' => $keep, 'interval_hours' => $interval, 'max_age_days' => $maxAge]);
        } catch (RuntimeException $e) {
            throw new StorageBackupException('Automatic backup settings could not be saved. Check that the Dashboard data folder is writable.');
        }
        sm_action_finish(true, 'Automatic backup settings saved.');
    }
    if ($operation === 'maintenance') {
        // Nothing below writes the session; release it so other Dashboard pages stay usable during the long run.
        // The storage action lock is a file lock and stays held until this request ends.
        session_write_close();
        // As before, a due automatic backup runs first when automatic backups are on.
        deferredDashboardAutomaticBackupInit();
        $results = sm_run_maintenance();
        $ok = !in_array(false, array_column($results, 'ok'), true);
        $busy = in_array(true, array_column($results, 'warning'), true);
        sm_action_finish($ok, !$ok ? 'One or more maintenance operations failed.'
            : ($busy ? 'Database maintenance finished. Some databases were busy and were skipped.' : 'Database maintenance finished.'), $results);
    }
    throw new InvalidArgumentException('That operation is not available here.');
} catch (StorageActionResult $finished) {
    $response = $finished->result;
    if (!$response['ok']) http_response_code(409);
} catch (Throwable $e) {
    if (http_response_code() < 400) http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
    error_log('[StorageAction] ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ' - ' . $e->getMessage());
    $response = ['ok'=>false,'error'=>($e instanceof InvalidArgumentException || $e instanceof StorageManagerRequestException || $e instanceof StorageBackupException)
        ? $e->getMessage() : 'The operation could not finish. Check the server log before trying again; it may have made partial changes.'];
    if (http_response_code() === 413) $response += ['code' => 'upload_too_large', 'upload_limit' => sm_upload_limit()];
}
while (ob_get_level() > $bufferLevel) ob_end_clean();
if ($nativeDownload) {
    // Native form submissions let the browser stream large files directly. If
    // preparation fails, show an escaped error in the download tab instead.
    header('Content-Type: text/html; charset=utf-8');
    $message = htmlspecialchars($response['error'] ?? $response['message'] ?? 'The download could not start.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Backup download</title><h1>Backup download</h1><p>' . $message . '</p><p>Return to Database Manager to try again.</p></html>';
    exit;
}
header('Content-Type: application/json');
echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
