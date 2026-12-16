<?php
// Identify PostgreSQL's full-cluster format without reading database contents into memory.
function dashboardIsClusterBackup(string $path): bool
{
    $header = @file_get_contents($path, false, null, 0, 2048);
    return is_string($header) && preg_match('/^-- PostgreSQL database cluster dump\r?$/m', $header) === 1;
}

// Check a finished backup without restoring it: pg_dumpall SQL needs its cluster header and completion trailer;
// a pg_dump custom-format file must be readable by pg_restore --list.
function dashboardVerifyBackupFile(string $path): array
{
    clearstatcache(true, $path);
    if (!is_file($path) || !filesize($path)) return ['ok' => false, 'detail' => 'The file is missing or empty.'];
    if (str_ends_with(strtolower($path), '.dump')) {
        $output = [];
        $exitCode = 0;
        exec('pg_restore --list ' . escapeshellarg($path) . ' 2>&1', $output, $exitCode);
        return $exitCode === 0 ? ['ok' => true, 'detail' => 'pg_restore can read the archive.']
            : ['ok' => false, 'detail' => 'pg_restore cannot read the archive.'];
    }
    $tail = @file_get_contents($path, false, null, max(0, filesize($path) - 4096));
    if (!dashboardIsClusterBackup($path)) return ['ok' => false, 'detail' => 'The full PostgreSQL backup header is missing.'];
    if (!is_string($tail) || !str_contains($tail, '-- PostgreSQL database cluster dump complete')) {
        return ['ok' => false, 'detail' => 'The backup is incomplete: the completion line is missing.'];
    }
    return ['ok' => true, 'detail' => 'Header and completion line found.'];
}

// Manual and automatic Distro backups share an unfiltered pg_dumpall export.
function dashboardCreateClusterBackup(string $path, string $host, string $port, string $user, string $password, string &$error = '', $automaticLock = null): bool
{
    $error = '';
    $prefix = $automaticLock === null ? '.cluster-' : '.cluster-auto-';
    $temporary = @tempnam(dirname($path), $prefix);
    $errors = @tempnam(dirname($path), $prefix . 'errors-');
    try {
        if ($temporary === false || $errors === false) throw new RuntimeException('Could not prepare the export file.');
        if ($automaticLock !== null && (dirname($temporary) !== dirname($path) || dirname($errors) !== dirname($path))) {
            throw new RuntimeException('Could not prepare the export in the automatic backup directory.');
        }
        @chmod($temporary, 0600);
        @chmod($errors, 0600);
        set_time_limit(0);
        $environment = getenv();
        $environment['PGPASSWORD'] = $password;
        $environment['PGCONNECT_TIMEOUT'] = '5';
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $temporary, 'w'], 2 => ['file', $errors, 'w']];
        // Keep the automatic backup lock alive in the dump process even if the web worker is killed.
        if ($automaticLock !== null) $descriptors[3] = $automaticLock;
        $process = @proc_open(
            ['pg_dumpall', '--host', $host, '--port', $port, '--username', $user, '--no-password'],
            $descriptors,
            $pipes, null, $environment
        );
        if (!is_resource($process)) throw new RuntimeException('Could not start pg_dumpall.');
        $exitCode = proc_close($process);
        clearstatcache(true, $temporary);
        if ($exitCode !== 0 || !dashboardIsClusterBackup($temporary)) {
            throw new RuntimeException('Full PostgreSQL export failed. Check that the backup account can read every database and server role. No partial backup was saved.');
        }
        if (!@rename($temporary, $path)) throw new RuntimeException('Could not save the completed export.');
        return true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        return false;
    } finally {
        foreach ([$temporary, $errors] as $file) {
            if (is_string($file) && is_file($file)) @unlink($file);
        }
    }
}
