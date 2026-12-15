<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/server_version.php';
require_once __DIR__ . '/lib/storage_tools.php';
// Old links to a mod's Playthrough Saves go to that server's own page. Never follow a browser-supplied address.
$modServers = ['chim' => ['CHIM', 'HerikaServer'], 'stobe' => ['STOBE', 'StobeServer'],
    'dialectic' => ['DIALECTIC', 'DialecticServer'], 'lorkhan' => ['LORKHAN', 'LorkhanServer']];
$mod = is_string($_GET['mod'] ?? null) ? $_GET['mod'] : '';
$isGet = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
header('Cache-Control: no-store');
if (isset($modServers[$mod])) {
    [$label, $directory] = $modServers[$mod];
    $query = ($_GET['embed'] ?? '') === '1' ? ['embed' => '1'] : [];
    if ($mod === 'lorkhan' && is_string($_GET['installation_id'] ?? null) && preg_match('/^[a-f0-9-]{36}$/Di', $_GET['installation_id'])) {
        $query['installation_id'] = $_GET['installation_id'];
    }
    // Older LORKHAN Control Panels open their Database tab as view=advanced; it maps to LORKHAN's own Database Manager.
    $page = ($mod === 'lorkhan' && ($_GET['view'] ?? '') === 'advanced') ? 'database_manager.php' : 'playthrough_manager.php';
    $url = ($mod === 'lorkhan' ? dm_lorkhan_origin() : dm_url_prefix()) . '/' . $directory . '/ui/' . $page
        . ($query ? '?' . http_build_query($query) : '');
    if (!$isGet) {
        http_response_code(409);
        header('Content-Type: text/html; charset=utf-8');
        exit($label . ' Playthrough Saves now live in the ' . $label . ' server\'s Control Panel. Nothing was changed.');
    }
    header('Location: ' . $url, true, 302);
    exit;
}
if (!$isGet) {
    http_response_code(409);
    exit('These controls have been updated. Reload Database Manager. Nothing was changed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['storage_csrf'])) $_SESSION['storage_csrf'] = bin2hex(random_bytes(32));
$isEmbed = ($_GET['embed'] ?? '') === '1';
$config = ['csrf' => $_SESSION['storage_csrf'], 'prefix' => dm_url_prefix(), 'uploadLimit' => sm_upload_limit()];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Database Manager · Dwemer Dashboard</title>
    <link rel="icon" href="images/favicon.ico"><link rel="stylesheet" href="css/data_manager.css?v=<?= filemtime(__DIR__ . '/css/data_manager.css') ?>">
    <script id="sm-config" type="application/json"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <script src="js/data_manager.js?v=<?= filemtime(__DIR__ . '/js/data_manager.js') ?>" defer></script>
</head>
<body class="sm-app">
<a class="sm-skip" href="#sm-content">Skip to database tools</a>
<main class="sm-shell">
    <header class="sm-header">
        <div><h1>Database Manager</h1><p class="sm-muted">Back up, restore and maintain the whole Distro PostgreSQL server.</p></div>
        <div class="sm-actions"><?php if (!$isEmbed): ?><a class="sm-button" href="index.php" target="_top">Back to Dashboard</a><?php endif; ?><button id="sm-refresh" type="button">Refresh</button></div>
    </header>
    <nav class="sm-task-tabs" id="sm-tasks" aria-label="Database task"></nav>
    <div id="sm-status" class="sm-status" role="status" aria-live="polite"></div>
    <section id="sm-content" tabindex="-1" aria-busy="true"><p class="sm-empty">Loading database tools…</p></section>
    <noscript><p class="sm-error">Enable JavaScript to use these tools. No data is changed by opening this page.</p></noscript>
    <footer class="sm-footer">Playthrough Saves and each mod's database tools are in that mod server's Control Panel.</footer>
</main>
<dialog class="sm-dialog" id="sm-dialog" aria-labelledby="sm-dialog-title">
    <div class="sm-dialog-head"><h2 id="sm-dialog-title"></h2><button type="button" id="sm-dialog-close" aria-label="Close dialog">×</button></div>
    <div class="sm-dialog-body" id="sm-dialog-body"></div>
    <div class="sm-dialog-actions" id="sm-dialog-actions"></div>
</dialog>
</body>
</html>
