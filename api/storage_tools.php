<?php
require_once dirname(__DIR__) . '/lib/storage_tools.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(405); throw new InvalidArgumentException('This endpoint is read-only.'); }
    $view = $_GET['view'] ?? 'backups'; $search = $_GET['q'] ?? '';
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    if (!is_string($search) || strlen($search) > 480 || $offset === false || $offset < 0 || $offset > 1000000) throw new InvalidArgumentException('Invalid list request.');
    if ($view === 'backups') {
        require_once dirname(__DIR__) . '/lib/backup_settings.php';
        // Settings come from Dashboard JSON, so backup files and recovery stay listed when the database is down.
        $settings = dashboardBackupSettings();
        $data = ['backups' => sm_backup_list($offset, trim($search), $settings),
            'automatic' => ['enabled' => $settings['enabled'], 'keep' => $settings['keep'] <= 10 ? $settings['keep'] : 5,
                'interval_hours' => $settings['interval_hours'], 'max_age_days' => $settings['max_age_days']]];
    } elseif ($view === 'sizes') {
        // Home page storage strip: database names and sizes only.
        $databases = sm_database_sizes();
        $truncated = count($databases) > 50;
        $databases = array_map(static fn(array $database): array => $database + ['protected' => sm_database_protection($database['name'])['reason'] !== null], array_slice($databases, 0, 50));
        $data = ['delete_fail_safe' => sm_database_protection('')['fail_safe'], 'databases' => $databases, 'truncated' => $truncated, 'total' => array_sum(array_map(static fn(array $database): int => $database['bytes'] ?? 0, $databases))];
    } elseif ($view === 'health') {
        require_once dirname(__DIR__) . '/lib/automatic_backup.php';
        $data = ['health' => sm_health()];
    } elseif ($view === 'tables') {
        $data = ['tables' => sm_database_tables(sm_require_database($_GET['db'] ?? ''))];
    } elseif ($view === 'activity') {
        $data = sm_activity();
    } else throw new InvalidArgumentException('These tools are not available in this scope.');
    echo json_encode(['ok' => true] + $data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    if (http_response_code() === 200) http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
    error_log('[StorageTools] ' . get_class($e));
    echo json_encode(['ok' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'These tools are unavailable. Check the server connection and try again.']);
}
