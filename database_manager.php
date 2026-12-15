<?php
// Compatibility URL only. Whole-server backups, restore and maintenance live in Database Manager;
// each mod server's Control Panel owns its own database tools.
// Older CHIM Control Panels iframe this URL without embed=1, so an iframe request also keeps embedded mode.
$embedded = ($_GET['embed'] ?? '') === '1' || strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'iframe';
$url = 'data_manager.php' . ($embedded ? '?embed=1' : '');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(409);
    header('Content-Type: text/html; charset=utf-8');
    echo 'These tools have moved. Nothing was changed. <a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Open Database Manager</a>.';
    exit;
}
header('Location: ' . $url, true, 302);
