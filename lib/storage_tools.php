<?php
require_once __DIR__ . '/storage_manager_actions.php';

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

function sm_backup_file(string $source, string $name): string
{
    if ($name === '' || basename($name) !== $name || str_contains($name, '\\') || !preg_match('/\.sql$/i', $name)
        || ($source === 'automatic' && !str_starts_with($name, 'auto_backup_'))) {
        throw new InvalidArgumentException('Choose a valid SQL backup.');
    }
    $directory = realpath(sm_backup_directory($source));
    $file = $directory ? realpath($directory . '/' . $name) : false;
    if (!$file || dirname($file) !== $directory || !is_file($file)) throw new InvalidArgumentException('The backup is no longer available.');
    return $file;
}

// Lists inspect filenames and sizes only, never SQL contents. Render a bounded page.
function sm_backup_list(int $offset, string $search): array
{
    $files = [];
    foreach (['automatic', 'manual'] as $source) {
        $directory = sm_backup_directory($source);
        foreach (is_dir($directory) ? new DirectoryIterator($directory) : [] as $entry) {
            if (!$entry->isFile() || $entry->isLink()) continue;
            $name = $entry->getFilename();
            if (!preg_match('/\.sql$/', $name)
                || ($source === 'automatic' && !str_starts_with($name, 'auto_backup_'))
                || ($search !== '' && stripos($name, $search) === false)) continue;
            $scope = sm_backup_scope('', $name);
            $files[] = ['filename' => $name, 'source' => $source, 'size' => $entry->getSize(), 'modified' => $entry->getMTime(),
                'scope' => $scope['scope_short_label'],
                'can_restore' => empty($scope['cluster']), 'can_recover' => !empty($scope['cluster']),
                'can_download' => $source === 'automatic', 'can_delete' => $source === 'automatic'];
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

// Maintenance covers every connectable database except PostgreSQL's own 'postgres' maintenance database:
// VACUUM FULL ANALYZE, one database at a time. A table another session holds fails that database after
// lock_timeout instead of hanging the request; it is reported as a busy warning, not a failure.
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
    $results = [];
    foreach ($databases as $database) {
        $output = [];
        $exitCode = 0;
        exec('PGPASSWORD=dwemer PGOPTIONS=' . escapeshellarg('-c lock_timeout=30s') . ' psql -h localhost -p 5432 -U dwemer -d '
            . escapeshellarg($database) . ' -v ON_ERROR_STOP=1 -c ' . escapeshellarg('VACUUM FULL ANALYZE;') . ' 2>&1', $output, $exitCode);
        $text = trim(implode(PHP_EOL, $output));
        if ($exitCode !== 0 && stripos($text, 'lock timeout') !== false) {
            $results[] = ['label' => $database, 'ok' => true, 'warning' => true,
                'output' => 'Skipped: a table was in use by a game or mod server. Tables before it were compacted.'
                    . ' Stop every game and mod server, then run maintenance again.'];
            continue;
        }
        $results[] = ['label' => $database, 'ok' => $exitCode === 0, 'output' => $text];
    }
    return $results;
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
