<?php
// Compatibility URL only. Whole-server backups, restore and maintenance live in Database Manager;
// each mod server's Control Panel owns its own database tools.
$url = 'data_manager.php' . (($_GET['embed'] ?? '') === '1' ? '?embed=1' : '');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(409);
    header('Content-Type: text/html; charset=utf-8');
    echo 'These tools have moved. Nothing was changed. <a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Open Database Manager</a>.';
    exit;
}
header('Location: ' . $url, true, 302);
