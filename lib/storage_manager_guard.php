<?php
class StorageManagerRequestException extends RuntimeException {}
// Database Manager boundary: session CSRF, confirmed whole-server scope and one action at a time.
function sm_guard(): array
{
    if (session_status() === PHP_SESSION_NONE) session_start();
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (empty($_SESSION['storage_csrf'])) $_SESSION['storage_csrf'] = bin2hex(random_bytes(32));
    $scope = 'Distro PostgreSQL server';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        throw new StorageManagerRequestException('Use GET to view data or POST to change it.');
    }
    if ($method === 'POST') {
        $token = $_POST['_sm_csrf'] ?? null;
        $confirmedScope = $_POST['_sm_scope'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['storage_csrf'], $token)
            || !is_string($confirmedScope) || !hash_equals($scope, $confirmedScope)) {
            http_response_code(403);
            throw new StorageManagerRequestException('Security check failed. Reload Database Manager and try again. Nothing was changed.');
        }
        // Serialize admin operations across browser sessions without holding a database transaction.
        $lock = fopen(sys_get_temp_dir() . '/dwemer-storage-manager.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            http_response_code(409);
            throw new StorageManagerRequestException('Another storage action is running. Wait for it to finish, then try again.');
        }
        register_shutdown_function(static function () use ($lock): void { flock($lock, LOCK_UN); fclose($lock); });
    }
    return ['csrf' => $_SESSION['storage_csrf'], 'scope' => $scope];
}
