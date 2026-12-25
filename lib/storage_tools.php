<?php
require_once __DIR__ . '/storage_manager_actions.php';
require_once __DIR__ . '/backup_settings.php';

// Browser restore uploads must fit PHP's request and file limits. 0 means no configured limit.
function sm_ini_bytes(string $value): int
{
    $value = trim($value);
    if (!preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $match)) return 0;
    return (int)$match[1] * (1024 ** ['' => 0, 'k' => 1, 'm' => 2, 'g' => 3][strtolower($match[2])]);
}

function sm_upload_limit(): int
{
    $limits = array_filter([sm_ini_bytes((string)ini_get('post_max_size')), sm_ini_bytes((string)ini_get('upload_max_filesize'))]);
    return $limits ? min($limits) : 0;
}

function sm_upload_limit_message(): string
{
    $limit = sm_upload_limit();
    $size = $limit >= 1024 ** 3 ? round($limit / 1024 ** 3, 1) . ' GB' : round($limit / 1024 ** 2, 1) . ' MB';
    return 'This file is larger than the server upload limit' . ($limit ? ' (' . $size . ')' : '') . '. Nothing was restored.'
        . ' Place the file in a server backup folder and find it in the backup list; its row shows the supported restore method.'
        . ' Full-server (cluster) backups use Recover safely in that list instead of this tool.';
}

// Resolve only the established backup directories; never accept paths from a browser.
function sm_backup_directory(string $source): string
{
    return match ($source) {
        'manual' => dirname(__DIR__) . '/data/manualbackup',
        'automatic' => dirname(__DIR__) . '/data/databasebackups',
        default => throw new InvalidArgumentException('Unknown backup location.'),
    };
}

// PostgreSQL's own databases, every Dwemer product database and the shared API key database.
const SM_PROTECTED_DATABASES = ['postgres', 'template0', 'template1', 'chim', 'dwemer', 'stobe', 'dialectic', 'lorkhan', 'reign',
    'almsivi', 'synth', 'synth_unstable', 'mirthwood_echoes', 'chim_controller', 'soulkiller', 'yeoman', 'dwemerdistro_keys'];

// The single protection check for Delete and for Duplicate's new name. A database is protected when it is in
// SM_PROTECTED_DATABASES, starts with custom_ (custom mods), or is named by the distro product list or the
// custom-mod registry. If either registry cannot be read, only Duplicate copies (copy_ or _copy_) and dd_ test
// databases may be deleted. Returns the reason a name is protected (null when it is not) and whether the
// registries were unreadable.
function sm_database_protection(string $database): array
{
    static $registered = null;
    if ($registered === null) {
        $products = json_decode((string)@file_get_contents('/usr/local/lib/dwemerdistro/products.json'), true);
        $entries = is_array($products['products'] ?? null) ? $products['products'] : null;
        // No registry folder means no custom mods were ever installed; an unreadable one fails safe.
        $registry = '/var/lib/dwemerdistro-custom-mods/registry';
        $files = !file_exists($registry) ? [] : (is_readable($registry) ? glob($registry . '/*.json') : false);
        foreach ($entries === null || $files === false ? [] : $files as $file) {
            $entry = json_decode((string)@file_get_contents($file), true);
            if (!is_array($entry)) { $files = false; break; }
            $entries[] = $entry;
        }
        $registered = $entries === null || $files === false ? false
            : array_map('strtolower', array_filter(array_column($entries, 'database'), 'is_string'));
    }
    $name = strtolower($database);
    if (in_array($name, SM_PROTECTED_DATABASES, true) || str_starts_with($name, 'custom_')
        || ($registered !== false && in_array($name, $registered, true))) {
        return ['reason' => 'is a Distro, mod or system database', 'fail_safe' => $registered === false];
    }
    if ($registered === false && !str_starts_with($name, 'dd_') && !str_starts_with($name, 'copy_') && !str_contains($name, '_copy_')) {
        return ['reason' => 'cannot be checked against the Distro product and custom-mod lists', 'fail_safe' => true];
    }
    return ['reason' => null, 'fail_safe' => $registered === false];
}

// Pre-delete pg_dump archives live in the automatic folder. Only download, delete, verify and pin accept them;
// restore and recovery stay SQL-only.
function sm_backup_file(string $source, string $name, bool $allowDump = false): string
{
    $dump = $allowDump && $source === 'automatic' && preg_match('/^predelete_[A-Za-z0-9_.-]+\.dump$/', $name);
    if ($name === '' || basename($name) !== $name || str_contains($name, '\\')
        || (!$dump && (!preg_match('/\.sql$/i', $name) || ($source === 'automatic' && !str_starts_with($name, 'auto_backup_'))))) {
        throw new InvalidArgumentException('Choose a valid SQL backup.');
    }
    $directory = realpath(sm_backup_directory($source));
    $file = $directory ? realpath($directory . '/' . $name) : false;
    if (!$file || dirname($file) !== $directory || !is_file($file)) throw new InvalidArgumentException('The backup is no longer available.');
    return $file;
}

// Lists inspect filenames and sizes only, never SQL contents. Render a bounded page.
function sm_backup_list(int $offset, string $search, array $settings): array
{
    $files = [];
    foreach (['automatic', 'manual'] as $source) {
        $directory = sm_backup_directory($source);
        foreach (is_dir($directory) ? new DirectoryIterator($directory) : [] as $entry) {
            if (!$entry->isFile() || $entry->isLink()) continue;
            $name = $entry->getFilename();
            $dump = $source === 'automatic' && preg_match('/^predelete_[A-Za-z0-9_.-]+\.dump$/', $name);
            if ((!$dump && !preg_match('/\.sql$/', $name))
                || ($source === 'automatic' && !$dump && !str_starts_with($name, 'auto_backup_'))
                || ($search !== '' && stripos($name, $search) === false)) continue;
            $scope = $dump ? ['scope_short_label' => 'One database (pre-delete, pg_restore)', 'cluster' => false] : sm_backup_scope('', $name);
            // A backup that failed verification offers no restore or recovery.
            $usable = ($settings['verified'][$name]['ok'] ?? true) === true;
            $files[] = ['filename' => $name, 'source' => $source, 'size' => $entry->getSize(), 'modified' => $entry->getMTime(),
                'scope' => $scope['scope_short_label'],
                'can_restore' => $usable && !$dump && empty($scope['cluster']), 'can_recover' => $usable && !empty($scope['cluster']),
                'can_download' => $source === 'automatic', 'can_delete' => $source === 'automatic',
                'can_verify' => $source === 'automatic', 'can_pin' => $source === 'automatic',
                'pinned' => in_array($name, $settings['pinned'], true), 'verification' => $settings['verified'][$name] ?? null];
        }
    }
    usort($files, static fn($a, $b) => $b['modified'] <=> $a['modified']);
    return ['items' => array_slice($files, $offset, 50), 'total' => count($files), 'offset' => $offset, 'limit' => 50];
}

// Connect to the local cluster as the Distro account through a database that always exists.
function sm_cluster_connect()
{
    foreach (['postgres', 'template1'] as $database) {
        $conn = @pg_connect("host=localhost port=5432 dbname={$database} user=dwemer password=dwemer connect_timeout=3", PGSQL_CONNECT_FORCE_NEW);
        if ($conn) return $conn;
    }
    throw new RuntimeException('The PostgreSQL server is not responding.');
}

// Every database in the cluster with its size, largest first. Bounded to 51 rows so callers can tell when more
// than 50 exist; read-only; sizes the account cannot read are null.
function sm_database_sizes(): array
{
    $conn = sm_cluster_connect();
    try {
        if (!@pg_query($conn, 'BEGIN READ ONLY') || !@pg_query($conn, "SET LOCAL statement_timeout='2500ms'")) {
            throw new RuntimeException('Database sizes could not be read.');
        }
        $result = @pg_query($conn, "SELECT datname AS name,
                CASE WHEN has_database_privilege(oid, 'CONNECT') THEN pg_database_size(oid) END AS bytes
            FROM pg_database WHERE NOT datistemplate ORDER BY bytes DESC NULLS LAST, name LIMIT 51");
        if (!$result) throw new RuntimeException('Database sizes could not be read.');
        $databases = array_map(static fn(array $row): array => ['name' => $row['name'],
            'bytes' => $row['bytes'] === null ? null : (int)$row['bytes']], pg_fetch_all($result) ?: []);
        @pg_query($conn, 'COMMIT');
        return $databases;
    } finally {
        pg_close($conn);
    }
}

// Open a read-only transaction with a short statement timeout for the read views.
function sm_begin_read($conn): void
{
    if (!@pg_query($conn, 'BEGIN READ ONLY') || !@pg_query($conn, "SET LOCAL statement_timeout='2500ms'")) {
        throw new RuntimeException('Database details could not be read.');
    }
}

// A browser-supplied database name is only used after it matches a live, connectable, non-template database.
function sm_require_database(mixed $name): string
{
    if (!is_string($name) || $name === '' || strlen($name) > 63) throw new InvalidArgumentException('Choose a database from the list.');
    $conn = sm_cluster_connect();
    try {
        $result = @pg_query_params($conn, "SELECT datname FROM pg_database
            WHERE datname = $1 AND datallowconn AND NOT datistemplate AND has_database_privilege(oid, 'CONNECT')", [$name]);
        if (!$result) throw new RuntimeException('The database list could not be read.');
        if (pg_num_rows($result) !== 1) throw new InvalidArgumentException('That database no longer exists. Refresh the list.');
        return (string)pg_fetch_result($result, 0, 0);
    } finally {
        pg_close($conn);
    }
}

// Connect to one validated database. Quoting the value keeps unusual names inside the dbname keyword.
function sm_database_connect(string $database)
{
    $conn = @pg_connect("host=localhost port=5432 dbname='" . addcslashes($database, "'\\") . "' user=dwemer password=dwemer connect_timeout=3", PGSQL_CONNECT_FORCE_NEW);
    if (!$conn) throw new RuntimeException('The database is not responding.');
    return $conn;
}

// Free and total bytes on the filesystem holding a path PHP can see, or null.
function sm_disk_space(string $path): ?array
{
    $free = $path !== '' ? @disk_free_space($path) : false;
    $total = $free === false ? false : @disk_total_space($path);
    return $free === false || $total === false ? null : ['free' => (int)$free, 'total' => (int)$total];
}

// Read-only server health for the Overview strip. Disk figures come from the paths PHP can see.
function sm_health(): array
{
    $conn = sm_cluster_connect();
    try {
        sm_begin_read($conn);
        $result = @pg_query($conn, "SELECT current_setting('server_version') AS version,
                extract(epoch FROM pg_postmaster_start_time())::bigint AS started,
                (SELECT count(*) FROM pg_stat_activity WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()) AS connections,
                current_setting('max_connections')::int AS max_connections,
                (SELECT sum(pg_database_size(oid)) FROM pg_database WHERE NOT datistemplate AND has_database_privilege(oid, 'CONNECT')) AS total_bytes,
                (SELECT setting FROM pg_settings WHERE name = 'data_directory') AS data_directory");
        if (!$result) throw new RuntimeException('Server health could not be read.');
        $row = pg_fetch_assoc($result);
        @pg_query($conn, 'COMMIT');
    } finally {
        pg_close($conn);
    }
    $backupDirectory = sm_backup_directory('automatic');
    $dataDisk = sm_disk_space((string)($row['data_directory'] ?? ''));
    $dataDiskLabel = 'PostgreSQL data folder';
    if ($dataDisk === null) {
        $dataDisk = sm_disk_space(is_dir($backupDirectory) ? $backupDirectory : dirname(__DIR__));
        $dataDiskLabel = 'Dashboard folder drive (data folder not readable)';
    }
    $backupDisk = sm_disk_space(is_dir($backupDirectory) ? $backupDirectory : dirname(__DIR__));
    $folderBytes = 0;
    foreach (is_dir($backupDirectory) ? new DirectoryIterator($backupDirectory) : [] as $entry) {
        if ($entry->isFile() && !$entry->isLink()) $folderBytes += $entry->getSize();
    }
    $settings = dashboardBackupSettings();
    $latest = (new DashboardAutomaticBackup())->getBackups()[0] ?? null;
    $connections = (int)$row['connections'];
    $maxConnections = (int)$row['max_connections'];
    $warnings = [];
    if (!$settings['enabled']) $warnings[] = 'Automatic backups are off.';
    foreach ([[$dataDiskLabel, $dataDisk], ['Backup folder drive', $backupDisk]] as [$label, $space]) {
        if ($space !== null && ($space['free'] < 10 * 1024 ** 3 || $space['free'] < $space['total'] * 0.1)) {
            $warnings[] = $label . ' is low on free space.';
        }
    }
    if ($maxConnections > 0 && $connections > $maxConnections * 0.8) $warnings[] = 'Over 80% of PostgreSQL connections are in use.';
    return ['version' => $row['version'], 'started' => (int)$row['started'],
        'connections' => $connections, 'max_connections' => $maxConnections,
        'total_bytes' => $row['total_bytes'] === null ? null : (int)$row['total_bytes'],
        'data_disk' => $dataDisk, 'data_disk_label' => $dataDiskLabel, 'backup_disk' => $backupDisk,
        'backup_folder_bytes' => $folderBytes, 'automatic_enabled' => $settings['enabled'],
        'last_automatic' => $latest === null ? null : ['modified' => $latest['date'], 'size' => $latest['size']],
        'warnings' => array_values(array_unique($warnings))];
}

// The 20 largest tables in one validated database with their vacuum state. Read-only and time-limited.
function sm_database_tables(string $database): array
{
    $conn = sm_database_connect($database);
    try {
        sm_begin_read($conn);
        $result = @pg_query($conn, "SELECT s.schemaname AS schema, s.relname AS table,
                pg_total_relation_size(s.relid) AS total_bytes, pg_table_size(s.relid) AS table_bytes,
                pg_indexes_size(s.relid) AS index_bytes, c.reltuples::bigint AS estimated_rows,
                s.n_live_tup AS live_rows, s.n_dead_tup AS dead_rows,
                extract(epoch FROM greatest(s.last_autovacuum, s.last_vacuum))::bigint AS last_vacuum
            FROM pg_stat_user_tables s JOIN pg_class c ON c.oid = s.relid
            ORDER BY pg_total_relation_size(s.relid) DESC LIMIT 20");
        if (!$result) throw new RuntimeException('Database details could not be read.');
        $tables = array_map(static function (array $row): array {
            $live = (int)$row['live_rows'];
            $dead = (int)$row['dead_rows'];
            return ['name' => $row['schema'] . '.' . $row['table'], 'total_bytes' => (int)$row['total_bytes'],
                'table_bytes' => (int)$row['table_bytes'], 'index_bytes' => (int)$row['index_bytes'],
                'rows' => (int)$row['estimated_rows'] >= 0 ? (int)$row['estimated_rows'] : $live,
                'dead_rows' => $dead, 'dead_percent' => $live + $dead > 0 ? round($dead * 100 / ($live + $dead), 1) : 0,
                'last_vacuum' => $row['last_vacuum'] === null ? null : (int)$row['last_vacuum']];
        }, pg_fetch_all($result) ?: []);
        @pg_query($conn, 'COMMIT');
        return $tables;
    } finally {
        pg_close($conn);
    }
}

// Client sessions on the server, excluding this request. Bounded to 101 rows so callers can tell when more exist.
// Query text is shown without its string and dollar-quoted literals or password= values, so passwords,
// API keys and tokens in SQL never reach the browser.
function sm_activity(): array
{
    $redact = static function (?string $query): string {
        // Dollar-quoted bodies first match their own closing tag; an unterminated literal runs to the end.
        $query = (string)preg_replace_callback('/(\$(?:[A-Za-z_]\w*)?\$).*?(?:\1|\z)|\'(?:[^\'\\\\]|\'\'|\\\\.)*(?:\'|\z)/s',
            static fn(array $match): string => $match[0][0] === '$' ? '$$…$$' : "'…'", (string)$query);
        $query = (string)preg_replace('/\b(password|passwd|pwd)\s*=\s*[^\s\'";]+/i', '$1=…', $query);
        return mb_substr($query, 0, 300);
    };
    $conn = sm_cluster_connect();
    try {
        sm_begin_read($conn);
        $result = @pg_query($conn, "SELECT pid, backend_start::text AS backend_start, datname AS database, usename AS user, application_name AS application,
                coalesce(host(client_addr), 'local') AS client, state,
                extract(epoch FROM now() - state_change)::bigint AS state_seconds,
                extract(epoch FROM now() - query_start)::bigint AS query_seconds,
                left(query, 2000) AS query
            FROM pg_stat_activity WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()
            ORDER BY state = 'idle', query_start NULLS LAST LIMIT 101");
        if (!$result) throw new RuntimeException('Server activity could not be read.');
        $sessions = array_map(static function (array $row) use ($redact): array {
            $stateSeconds = $row['state_seconds'] === null ? null : (int)$row['state_seconds'];
            return ['pid' => (int)$row['pid'], 'backend_start' => $row['backend_start'], 'database' => $row['database'], 'user' => $row['user'],
                'application' => $row['application'], 'client' => $row['client'], 'state' => $row['state'],
                'state_seconds' => $stateSeconds, 'query_seconds' => $row['query_seconds'] === null ? null : (int)$row['query_seconds'],
                'query' => $redact($row['query']),
                'long_running' => $row['state'] === 'active' && $stateSeconds > 60,
                'idle_in_transaction' => str_starts_with((string)$row['state'], 'idle in transaction') && $stateSeconds > 60];
        }, pg_fetch_all($result) ?: []);
        @pg_query($conn, 'COMMIT');
        return ['sessions' => array_slice($sessions, 0, 100), 'truncated' => count($sessions) > 100];
    } finally {
        pg_close($conn);
    }
}

// Cancel a query or end a session in one statement. The pid and backend_start shown in the activity list must
// both still match, so a reused pid is never signalled. Only a client backend that is not this request
// qualifies; autovacuum, replication and background workers never match.
function sm_signal_backend(int $pid, string $backendStart, bool $terminate): bool
{
    $conn = sm_cluster_connect();
    try {
        $signal = @pg_query_params($conn, 'SELECT ' . ($terminate ? 'pg_terminate_backend(pid)' : 'pg_cancel_backend(pid)')
            . " FROM pg_stat_activity WHERE pid = $1 AND backend_start = $2::timestamptz
                AND backend_type = 'client backend' AND pid <> pg_backend_pid()", [$pid, $backendStart]);
        if (!$signal) throw new RuntimeException('The session could not be signalled.');
        if (pg_num_rows($signal) !== 1) throw new InvalidArgumentException('That session already ended. Refresh the activity list.');
        return pg_fetch_result($signal, 0, 0) === 't';
    } finally {
        pg_close($conn);
    }
}

// Size and other sessions of one validated database, read on an open cluster connection.
function sm_database_state($conn, string $database): array
{
    $result = @pg_query_params($conn, "SELECT pg_database_size(d.oid) AS bytes,
            (SELECT count(*) FROM pg_stat_activity a WHERE a.datname = d.datname AND a.pid <> pg_backend_pid()) AS connections,
            (SELECT setting FROM pg_settings WHERE name = 'data_directory') AS data_directory
        FROM pg_database d WHERE d.datname = $1", [$database]);
    if (!$result || pg_num_rows($result) !== 1) throw new RuntimeException('The database could not be read.');
    $row = pg_fetch_assoc($result);
    return ['bytes' => (int)$row['bytes'], 'connections' => (int)$row['connections'], 'data_directory' => (string)$row['data_directory']];
}

// Delete one unprotected database. Renaming it first fails while anyone is connected and stops new
// connections under the old name, so nothing can write to it during the backup. The renamed database is
// dumped, the archive is checked with pg_restore --list, and only then dropped. Any failure after the
// rename renames it back.
function sm_delete_database(string $database): array
{
    $reason = sm_database_protection($database)['reason'];
    if ($reason !== null) throw new InvalidArgumentException($database . ' ' . $reason . ', so it cannot be deleted here.');
    $directory = sm_backup_directory('automatic');
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) throw new StorageBackupException('Could not create the backup folder. Nothing was deleted.');
    $filename = 'predelete_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $database) . '_' . date('Y-m-d_H-i-s') . '.dump';
    $parked = substr($database, 0, 42) . '__deleting_' . time();
    $conn = sm_cluster_connect();
    try {
        if (!@pg_query($conn, 'ALTER DATABASE ' . pg_escape_identifier($conn, $database) . ' RENAME TO ' . pg_escape_identifier($conn, $parked))) {
            $renameError = pg_last_error($conn);
            error_log('[StorageTools] Rename before delete failed: ' . $renameError);
            if (str_contains($renameError, 'being accessed by other users')) {
                throw new InvalidArgumentException($database . ' is in use by a server, game or tool. Close it, then try again. Nothing was deleted.');
            }
            throw new StorageBackupException($database . ' could not be prepared for deletion. Nothing was deleted.');
        }
        // Renames the database back unless it was dropped; also runs at shutdown if the request dies mid-way.
        $settled = false;
        $renameBack = static function () use (&$settled, $database, $parked): ?string {
            if ($settled) return null;
            $settled = true;
            $back = sm_cluster_connect();
            try {
                if (@pg_query($back, 'ALTER DATABASE ' . pg_escape_identifier($back, $parked) . ' RENAME TO ' . pg_escape_identifier($back, $database))) return null;
                error_log('[StorageTools] Rename back failed: ' . pg_last_error($back));
                return ' It could not be renamed back and is now named ' . $parked . '. Close whatever is using it, then rename it in pgAdmin.';
            } finally {
                pg_close($back);
            }
        };
        register_shutdown_function($renameBack);
        ignore_user_abort(true);
        try {
            $error = '';
            if (!sm_dump_database($parked, $directory . '/' . $filename, $error)) throw new StorageBackupException($error . ' Nothing was deleted.');
            $verification = dashboardVerifyBackupFile($directory . '/' . $filename);
            dashboardRecordBackupVerification($filename, $verification);
            if (!$verification['ok']) throw new StorageBackupException('The pre-delete backup could not be verified, so nothing was deleted. ' . $verification['detail']);
            if (!@pg_query($conn, 'DROP DATABASE ' . pg_escape_identifier($conn, $parked))) {
                error_log('[StorageTools] DROP DATABASE failed: ' . pg_last_error($conn));
                throw new StorageBackupException($database . ' could not be deleted. It may have been opened by a server or game. The pre-delete backup ' . $filename . ' was kept.');
            }
            $settled = true;
        } catch (Throwable $e) {
            $problem = $renameBack();
            if ($problem === null) throw $e;
            throw new StorageBackupException($e->getMessage() . $problem);
        }
        return ['backup' => $filename];
    } finally {
        pg_close($conn);
    }
}

// Copy an idle database into a new one with CREATE DATABASE ... TEMPLATE. The new name must be valid,
// unused and not protected, so a copy never takes a Distro, mod or custom_ name.
function sm_duplicate_database(string $source, string $target): string
{
    if ($target === '') $target = 'copy_' . substr(strtolower(preg_replace('/[^A-Za-z0-9_]/', '_', $source)), 0, 42) . '_' . date('Ymd_His');
    if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $target)) {
        throw new InvalidArgumentException('Use a new name of up to 63 lowercase letters, digits and underscores, not starting with a digit.');
    }
    $reason = sm_database_protection($target)['reason'];
    if ($reason !== null) throw new InvalidArgumentException($target . ' ' . $reason . ', so it cannot be used for a copy. Choose another name.');
    $conn = sm_cluster_connect();
    try {
        $exists = @pg_query_params($conn, 'SELECT 1 FROM pg_database WHERE datname = $1', [$target]);
        if (!$exists) throw new RuntimeException('The database list could not be read.');
        if (pg_num_rows($exists) > 0) throw new InvalidArgumentException('A database named ' . $target . ' already exists. Choose another name.');
        $state = sm_database_state($conn, $source);
        if ($state['connections'] > 0) throw new InvalidArgumentException($source . ' is in use. Stop the server or game that uses it, then try again. Nothing was copied.');
        $free = sm_disk_space($state['data_directory']);
        if ($free === null) {
            throw new InvalidArgumentException('Free space on the PostgreSQL data folder cannot be checked from the Dashboard, so the copy was not started.');
        }
        if ($free['free'] < $state['bytes'] + 1024 ** 3) {
            throw new InvalidArgumentException('Not enough free disk space. A copy needs the database size plus 1 GB. Nothing was copied.');
        }
        if (!@pg_query($conn, 'CREATE DATABASE ' . pg_escape_identifier($conn, $target) . ' TEMPLATE ' . pg_escape_identifier($conn, $source))) {
            error_log('[StorageTools] CREATE DATABASE failed: ' . pg_last_error($conn));
            throw new StorageBackupException('The copy failed. ' . $source . ' may have been opened by a server or game. Nothing was copied.');
        }
        return $target;
    } finally {
        pg_close($conn);
    }
}

// Write a custom-format pg_dump of one validated database. The file only appears once the dump succeeds.
// The target folder must have the database size plus 1 GB free. A table another session holds fails the
// dump after --lock-wait-timeout. pg_dump turns statement_timeout off in its own session, so PGOPTIONS
// cannot bound it; the lock wait is the part that can hang behind a game or mod server.
function sm_dump_database(string $database, string $path, string &$error = ''): bool
{
    $error = '';
    $temporary = false;
    try {
        $conn = sm_cluster_connect();
        try {
            $size = @pg_query_params($conn, 'SELECT pg_database_size($1)', [$database]);
            if (!$size) throw new RuntimeException('The database size could not be read.');
            $bytes = (int)pg_fetch_result($size, 0, 0);
        } finally {
            pg_close($conn);
        }
        $free = @disk_free_space(dirname($path));
        if ($free === false || $free < $bytes + 1024 ** 3) {
            throw new RuntimeException('Not enough free disk space for the backup. It needs the database size plus 1 GB.');
        }
        $temporary = @tempnam(dirname($path), '.dump-');
        if ($temporary === false) throw new RuntimeException('Could not prepare the backup file.');
        @chmod($temporary, 0600);
        set_time_limit(0);
        $environment = getenv();
        // PGDATABASE is never parsed as a connection string, unlike --dbname.
        $environment['PGPASSWORD'] = 'dwemer';
        $environment['PGCONNECT_TIMEOUT'] = '5';
        $environment['PGDATABASE'] = $database;
        $process = @proc_open(['pg_dump', '--host', 'localhost', '--port', '5432', '--username', 'dwemer', '--no-password',
                '--format=custom', '--lock-wait-timeout=30s', '--file', $temporary],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($process)) throw new RuntimeException('Could not start pg_dump.');
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            error_log('[StorageTools] pg_dump failed: ' . trim($stderr));
            if (preg_match('/lock timeout|statement timeout|could not obtain lock/i', $stderr)) {
                throw new RuntimeException('A table in ' . $database . ' was in use by a game or mod server for over 30 seconds, so the backup stopped.'
                    . ' Close your games and stop the mod servers, then try again. No partial backup was saved.');
            }
            throw new RuntimeException('The database backup failed. No partial backup was saved.');
        }
        clearstatcache(true, $temporary);
        if (!filesize($temporary) || !@rename($temporary, $path)) throw new RuntimeException('Could not save the completed backup.');
        return true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        return false;
    } finally {
        if (is_string($temporary) && is_file($temporary)) @unlink($temporary);
    }
}

// VACUUM FULL ANALYZE one database. A table another session holds fails the run after lock_timeout instead
// of hanging the request; it is reported as a busy warning, not a failure.
function sm_compact_database(string $database): array
{
    $output = [];
    $exitCode = 0;
    exec('PGPASSWORD=dwemer PGDATABASE=' . escapeshellarg($database) . ' PGOPTIONS=' . escapeshellarg('-c lock_timeout=30s')
        . ' psql -h localhost -p 5432 -U dwemer -v ON_ERROR_STOP=1 -c ' . escapeshellarg('VACUUM FULL ANALYZE;') . ' 2>&1', $output, $exitCode);
    $text = trim(implode(PHP_EOL, $output));
    if ($exitCode !== 0 && stripos($text, 'lock timeout') !== false) {
        return ['label' => $database, 'ok' => true, 'warning' => true,
            'output' => 'Skipped: a table was in use by a game or mod server. Tables before it were compacted.'
                . ' Stop every game and mod server, then try again.'];
    }
    return ['label' => $database, 'ok' => $exitCode === 0, 'output' => $text];
}

// Maintenance covers every connectable database except PostgreSQL's own 'postgres' maintenance database,
// one database at a time.
function sm_run_maintenance(): array
{
    $conn = sm_cluster_connect();
    try {
        $result = @pg_query($conn, "SELECT datname FROM pg_database
            WHERE datallowconn AND NOT datistemplate AND datname <> 'postgres'
                AND has_database_privilege(oid, 'CONNECT') ORDER BY datname");
        if (!$result) throw new RuntimeException('The database list could not be read.');
        $databases = pg_fetch_all_columns($result, 0);
    } finally {
        pg_close($conn);
    }
    return array_map('sm_compact_database', $databases);
}

// Replace the databases an older mod-only SQL backup names, then run it with psql. Full-cluster
// backups never come here: they use safe recovery into a private PostgreSQL copy.
function sm_restore_backup_file(string $path, string $destination, string &$error = ''): bool
{
    $scope = sm_backup_scope($path, null, true, $destination);
    if (!empty($scope['cluster'])) throw new StorageBackupException('Full PostgreSQL backups must be restored with psql to a clean PostgreSQL instance.');
    $targets = array_keys(array_filter(['dwemer' => !empty($scope['includes_dwemer']), 'stobe' => !empty($scope['includes_stobe']),
        'dialectic' => !empty($scope['includes_dialectic'])])) ?: ['dwemer'];
    foreach ($targets as $database) {
        $conn = @pg_connect("host=localhost port=5432 dbname={$database} user=dwemer password=dwemer connect_timeout=3", PGSQL_CONNECT_FORCE_NEW);
        if (!$conn) {
            $error = "Failed to connect to {$database} database.";
            return false;
        }
        try {
            $schemas = @pg_query($conn, "SELECT schema_name FROM information_schema.schemata
                WHERE schema_name <> 'information_schema' AND schema_name NOT LIKE 'pg_%'
                ORDER BY CASE WHEN schema_name = 'public' THEN 1 ELSE 0 END, schema_name");
            if (!$schemas) {
                $error = "Failed to enumerate schemas for {$database}: " . trim((string)pg_last_error($conn));
                return false;
            }
            foreach (pg_fetch_all_columns($schemas, 0) as $schema) {
                if (!@pg_query($conn, 'DROP SCHEMA IF EXISTS ' . pg_escape_identifier($conn, $schema) . ' CASCADE')) {
                    $error = "Failed to drop schema {$schema} in {$database}: " . trim((string)pg_last_error($conn));
                    return false;
                }
            }
            if (!@pg_query($conn, 'CREATE SCHEMA public')) {
                $error = "Failed to recreate public schema in {$database}: " . trim((string)pg_last_error($conn));
                return false;
            }
        } finally {
            pg_close($conn);
        }
    }
    $output = [];
    $exitCode = 0;
    exec('PGPASSWORD=dwemer psql -h localhost -p 5432 -U dwemer -d ' . escapeshellarg($targets[0])
        . ' -v ON_ERROR_STOP=1 -f ' . escapeshellarg($path), $output, $exitCode);
    if ($exitCode !== 0) {
        $error = implode("\n", $output);
        return false;
    }
    return true;
}
