<?php
declare(strict_types=1);

// Reads a server's installed release version from its plain-text metadata; never includes server code.
// $files are trusted constant names. Returns null when no candidate holds a release-style version
// (missing, unreadable, oversized, build stamp or hash).
function dashboard_server_version(string $root, array $files): ?string
{
    if ($root === '') {
        return null;
    }
    foreach ($files as $file) {
        $path = $root . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        // One byte past the limit: an oversized file is rejected rather than read as a prefix.
        $raw = @file_get_contents($path, false, null, 0, 65);
        if (!is_string($raw) || strlen($raw) > 64) {
            continue;
        }
        $version = trim($raw);
        if (preg_match('/^v?\d+(?:\.\d+){1,3}(?:[-+.]?[A-Za-z][A-Za-z0-9.-]{0,23})?$/D', $version)) {
            return $version;
        }
    }
    return null;
}

// Reads Mirthwood: Echoes' installed release label from its bundle manifest, mirroring the
// channel checks in Echoes' Update-Server.ps1. version is numeric X.Y.Z; channel "main" carries
// release X.Y.Z and channel "beta" carries X.Y.Z-beta.N (N >= 1). Packages from before release
// channels carry neither field and are Main releases of their version. Returns the release label
// (so Beta stays visible), or null for any other product or malformed/inconsistent metadata.
function dashboard_echoes_version(string $manifest): ?string
{
    if (!is_file($manifest) || !is_readable($manifest)) {
        return null;
    }
    $size = @filesize($manifest);
    if (!is_int($size) || $size > 4 * 1024 * 1024) {
        return null;
    }
    $raw = @file_get_contents($manifest);
    $data = is_string($raw) ? json_decode($raw, true, 16) : null;
    if (!is_array($data) || ($data['id'] ?? null) !== 'mirthwood-echoes' || ($data['name'] ?? null) !== 'Mirthwood: Echoes') {
        return null;
    }
    $version = $data['version'] ?? null;
    if (!is_string($version) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) !== 1) {
        return null;
    }
    // A field that is present, including JSON null, must be a string.
    $channel = array_key_exists('channel', $data) ? $data['channel'] : 'main';
    $release = array_key_exists('release', $data) ? $data['release'] : $version;
    if (!is_string($channel) || !is_string($release)) {
        return null;
    }
    if ($channel === 'main') {
        return $release === $version ? $release : null;
    }
    if ($channel === 'beta') {
        return preg_match('/^' . preg_quote($version, '/') . '-beta\.[1-9][0-9]*$/D', $release) === 1 ? $release : null;
    }
    return null;
}

// Installed mod server root beside the Dashboard, or null. Detection only: never includes server code.
function dm_server_root(string $directory): ?string
{
    foreach ([dirname(__DIR__, 2) . '/' . $directory, '/var/www/html/' . $directory] as $candidate) {
        if (is_file($candidate . '/debug/db_updates.php')) return realpath($candidate) ?: null;
    }
    return null;
}

/** URL prefix in front of /Dwemer-Dashboard, so links work under a sub-path install. */
function dm_url_prefix(): string
{
    $script = str_replace('\\', '/',(string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#^((?:/[A-Za-z0-9_-]+)*)/Dwemer-Dashboard/#', $script, $match) === 1) {
        return $match[1];
    }
    return '';
}

// This request's scheme and host on another port. LORKHAN and REIGN serve their pages on their own ports.
function dm_origin_with_port(int $port): string
{
    $host = parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost'), PHP_URL_HOST);
    if (!is_string($host) || preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])$/D', $host) !== 1) $host = 'localhost';
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host . ':' . $port;
}

// LORKHAN keeps an existing launcher route (7514); otherwise it uses its native server port.
function dm_lorkhan_origin(): string
{
    $port = parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT);
    return dm_origin_with_port($port === 7514 ? 7514 : 8090);
}
