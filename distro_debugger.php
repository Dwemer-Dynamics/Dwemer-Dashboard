<?php
declare(strict_types=1);

error_reporting(E_ERROR);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function sanitizeId(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? $value;
    $value = trim($value, '_');
    return $value === '' ? 'log' : $value;
}

function candidateVariants(string $path): array
{
    $variants = [trim($path)];
    if (DIRECTORY_SEPARATOR === '\\') {
        $variants[] = str_replace('/', '\\', $path);
    } else {
        $variants[] = str_replace('\\', '/', $path);
    }
    $variants = array_values(array_unique(array_filter($variants, static fn($item) => trim((string)$item) !== '')));
    return $variants;
}

function resolveExistingPath(array $candidates): string
{
    foreach ($candidates as $candidate) {
        foreach (candidateVariants((string)$candidate) as $variant) {
            if (is_file($variant)) {
                return $variant;
            }
        }
    }
    return '';
}

function buildFileCandidates(array $directories, array $filenames): array
{
    $candidates = [];
    foreach ($directories as $dir) {
        $dirValue = trim((string)$dir);
        if ($dirValue === '') {
            continue;
        }
        $normalizedDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dirValue), DIRECTORY_SEPARATOR);
        foreach ($filenames as $filename) {
            $fileValue = trim((string)$filename);
            if ($fileValue === '') {
                continue;
            }
            $normalizedFile = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $fileValue), DIRECTORY_SEPARATOR);
            $candidates[] = $normalizedDir . DIRECTORY_SEPARATOR . $normalizedFile;
        }
    }

    return array_values(array_unique(array_filter($candidates, static fn($item) => trim((string)$item) !== '')));
}

function tailFile(string $filepath, int $lines = 6000): array
{
    if (!is_file($filepath) || !is_readable($filepath)) {
        return [];
    }

    $file = @fopen($filepath, 'r');
    if (!$file) {
        return [];
    }

    $bufferSize = 4096;
    $output = [];
    $chunk = '';

    fseek($file, 0, SEEK_END);
    $position = ftell($file);
    if ($position === false) {
        fclose($file);
        return [];
    }

    while ($position > 0 && count($output) < $lines) {
        $readLength = min($position, $bufferSize);
        $position -= $readLength;
        fseek($file, $position);
        $chunk = fread($file, $readLength) . $chunk;

        while (($newlinePos = strrpos($chunk, "\n")) !== false && count($output) < $lines) {
            $line = rtrim(substr($chunk, $newlinePos + 1), "\r\n");
            array_unshift($output, $line);
            $chunk = substr($chunk, 0, $newlinePos);
        }
    }

    $chunk = rtrim($chunk, "\r\n");
    if ($chunk !== '' && count($output) < $lines) {
        array_unshift($output, $chunk);
    }

    fclose($file);
    return $output;
}

function normalizeLogLevel(string $value): string
{
    $level = strtolower(trim($value));
    if ($level === '') {
        return '';
    }

    $map = [
        'warning' => 'warn',
        'warn' => 'warn',
        'notice' => 'info',
        'information' => 'info',
        'info' => 'info',
        'debug' => 'debug',
        'trace' => 'trace',
        'critical' => 'error',
        'crit' => 'error',
        'fatal' => 'error',
        'alert' => 'error',
        'emerg' => 'error',
        'emergency' => 'error',
        'error' => 'error',
    ];

    return $map[$level] ?? '';
}

function isStandaloneLevelToken(string $value): bool
{
    return preg_match('/^(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)$/i', trim($value)) === 1;
}

function normalizePhpSeverity(string $value): string
{
    $severity = strtolower(trim($value));
    if ($severity === '') {
        return '';
    }
    if (str_contains($severity, 'fatal') || str_contains($severity, 'parse') || str_contains($severity, 'error')) {
        return 'error';
    }
    if (str_contains($severity, 'warning') || str_contains($severity, 'deprecated')) {
        return 'warn';
    }
    if (str_contains($severity, 'notice') || str_contains($severity, 'strict')) {
        return 'info';
    }
    return normalizeLogLevel($severity);
}

function parseStructuredStartLine(string $line): ?array
{
    $timestamp = '';
    $level = '';
    $message = $line;

    if (preg_match('/^\[(.*?)\]\s+\[(TRACE|DEBUG|INFO|WARN|WARNING|ERROR)\]\s*(.*)$/i', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^\[(\d{2}-[A-Za-z]{3}-\d{4}\s+\d{2}:\d{2}:\d{2}(?:\s+(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\]\s+PHP\s+([^:]+):\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $phpSeverity = trim($matches[2]);
        $level = normalizePhpSeverity($phpSeverity);
        $phpMessage = trim($matches[3]);
        $message = 'PHP ' . $phpSeverity . ':';
        if ($phpMessage !== '') {
            $message .= ' ' . $phpMessage;
        }
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message,
        ];
    }

    if (preg_match('/^\[([^\]]+)\]\s+\[([^\]]+)\](?:\s+\[[^\]]+\])?\s*(.*)$/', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $token = trim($matches[2]);
        $parts = explode(':', strtolower($token));
        $levelToken = trim(end($parts) ?: $token);
        $level = normalizeLogLevel($levelToken);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (preg_match('/^\[([A-Za-z][^\]]*)\]\s*(.*)$/', $line, $matches) === 1) {
        $token = trim($matches[1]);
        $message = trim($matches[2]);
        $level = normalizeLogLevel($token);

        if ($level === '') {
            $message = '[' . $token . ']' . ($message !== '' ? ' ' . $message : '');
        }

        return [
            'timestamp' => '',
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\s+(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)$/i',
            $line,
            $matches
        ) === 1
    ) {
        return [
            'timestamp' => trim($matches[1]),
            'level' => '',
            'message' => '',
        ];
    }

    return null;
}

function parseStructuredLogEntries(array $lines): array
{
    $entries = [];

    foreach ($lines as $line) {
        $line = trim(strval($line));
        if ($line === '') {
            continue;
        }

        $startEntry = parseStructuredStartLine($line);
        if ($startEntry !== null) {
            $entries[] = $startEntry;
            continue;
        }

        $lastIndex = count($entries) - 1;
        if ($lastIndex >= 0) {
            if ($entries[$lastIndex]['level'] === '' && isStandaloneLevelToken($line)) {
                $entries[$lastIndex]['level'] = normalizeLogLevel($line);
                continue;
            }

            if ($entries[$lastIndex]['timestamp'] !== '' || $entries[$lastIndex]['level'] !== '') {
                $entries[$lastIndex]['message'] = $entries[$lastIndex]['message'] === ''
                    ? $line
                    : ($entries[$lastIndex]['message'] . "\n" . $line);
                continue;
            }
        }

        $level = '';
        if (preg_match('/\b(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b/i', $line, $matches) === 1) {
            $level = normalizeLogLevel($matches[1]);
        }

        $entries[] = [
            'timestamp' => '',
            'level' => $level,
            'message' => $line,
        ];
    }

    return $entries;
}

function timestampToIso8601(string $timestamp): ?string
{
    $value = trim($timestamp);
    if ($value === '') {
        return null;
    }

    $timezoneName = date_default_timezone_get();
    $tz = new DateTimeZone($timezoneName !== '' ? $timezoneName : 'UTC');
    $formats = [
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:s',
        'd-M-Y H:i:s T',
        'd-M-Y H:i:s',
        'Y-m-d\TH:i:s.uP',
        'Y-m-d\TH:i:sP',
        'D M d H:i:s.u Y',
        'D M d H:i:s Y',
        DateTime::RFC3339,
        DateTime::ATOM,
    ];

    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value, $tz);
        if ($dt instanceof DateTime) {
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format(DateTime::ATOM);
        }
    }

    $parsed = strtotime($value);
    if ($parsed !== false) {
        $dt = new DateTime('@' . strval($parsed));
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format(DateTime::ATOM);
    }

    return null;
}

function renderLogSection(array $source): void
{
    $id = sanitizeId(strval($source['id'] ?? 'log'));
    $title = strval($source['title'] ?? 'Log');
    $candidates = array_values(array_filter(array_map('strval', $source['candidates'] ?? []), static fn($item) => $item !== ''));
    $rawMode = !empty($source['raw']);

    $resolvedPath = resolveExistingPath($candidates);
    $displayPath = $resolvedPath !== '' ? $resolvedPath : ($candidates[0] ?? '');
    $exists = $resolvedPath !== '' && is_file($resolvedPath);
    $readable = $exists && is_readable($resolvedPath);
    $fileSize = $exists ? intval(@filesize($resolvedPath)) : 0;
    $rawLines = [];
    $entries = [];

    if ($exists && $readable) {
        $rawLines = tailFile($resolvedPath, 6000);
        if ($rawMode) {
            $rawLines = array_reverse($rawLines);
        } else {
            $entries = array_reverse(parseStructuredLogEntries($rawLines));
        }
    }

    echo '<section class="log-section">';
    echo '<div class="section-header">';
    echo '<h2>' . h($title) . '</h2>';
    echo '<button class="expand-button" type="button" data-source="' . h($id) . '_container" data-modal="' . h($id) . '_modal" title="Expand">';
    echo '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '<div class="source-meta">Source: <code>' . h($displayPath !== '' ? $displayPath : 'Path unresolved') . '</code></div>';
    echo '<div class="search-container">';
    echo '<input class="search-input" type="text" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_container">';
    echo '</div>';

    if (!$rawMode) {
        echo '<div class="log-filter-container" id="' . h($id) . '_filters">';
        echo '<div class="filter-header">Filter by Level:</div>';
        echo '<div class="filter-controls">';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="all" data-container="' . h($id) . '">All</button>';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="none" data-container="' . h($id) . '">None</button>';
        echo '</div>';
        foreach (['error', 'warn', 'info', 'debug', 'trace'] as $level) {
            $checked = in_array($level, ['error', 'warn'], true) ? 'checked' : '';
            echo '<label class="filter-checkbox">';
            echo '<input type="checkbox" class="level-filter" data-container="' . h($id) . '" data-level="' . h($level) . '" ' . $checked . '>';
            echo '<span class="filter-badge ' . h($level) . '-badge">' . strtoupper($level) . ' <span class="level-count" id="' . h($id . '_' . $level . '_count') . '">0</span></span>';
            echo '</label>';
        }
        echo '</div>';
    }

    echo '<div class="log-container" id="' . h($id) . '_container" data-level-filter="' . ($rawMode ? '0' : '1') . '">';
    if (!$exists) {
        echo '<div class="info-message">Log file does not exist yet.';
        if (count($candidates) > 0) {
            echo '<div class="checked-paths">';
            echo '<span>Checked paths:</span>';
            foreach ($candidates as $path) {
                echo '<code>' . h($path) . '</code>';
            }
            echo '</div>';
        }
        echo '</div>';
    } elseif (!$readable) {
        echo '<div class="error-message">Log file is not readable: <code>' . h($resolvedPath) . '</code></div>';
    } elseif (($rawMode ? count($rawLines) : count($entries)) === 0) {
        echo '<div class="info-message">Log is empty (' . h(strval($fileSize)) . ' bytes).</div>';
    } elseif ($rawMode) {
        foreach ($rawLines as $line) {
            $text = strval($line);
            if ($text === '') {
                $text = ' ';
            }
            echo '<div class="log-entry raw-entry">';
            echo '<div class="log-message raw-line">' . h($text) . '</div>';
            echo '</div>';
        }
    } else {
        foreach ($entries as $entry) {
            $timestamp = trim(strval($entry['timestamp'] ?? ''));
            $level = trim(strval($entry['level'] ?? ''));
            $message = strval($entry['message'] ?? '');

            $classes = 'log-entry';
            $levelAttr = '';
            if ($level !== '') {
                $classes .= ' ' . $level . '-level';
                $levelAttr = ' data-level="' . h($level) . '"';
            }

            echo '<div class="' . h($classes) . '"' . $levelAttr . '>';
            if ($timestamp !== '') {
                $iso = timestampToIso8601($timestamp);
                if ($iso !== null) {
                    echo '<div class="timestamp" data-utc="' . h($iso) . '" data-timezone-label="UTC">' . h($timestamp) . ' UTC</div>';
                } else {
                    echo '<div class="timestamp">' . h($timestamp) . '</div>';
                }
            }
            if ($level !== '') {
                echo '<div class="log-level">' . h(strtoupper($level)) . '</div>';
            }
            echo '<div class="log-message">' . h($message) . '</div>';
            echo '</div>';
        }
    }
    echo '</div>';
    echo '</section>';

    echo '<div id="' . h($id) . '_modal" class="log-modal">';
    echo '<div class="log-modal-content">';
    echo '<div class="log-modal-header">';
    echo '<h2 class="log-modal-title">' . h($title) . '</h2>';
    echo '<button class="close-modal" type="button" data-close-modal="' . h($id) . '_modal">&times;</button>';
    echo '</div>';
    echo '<div class="modal-search-container">';
    echo '<input type="text" class="modal-search-input" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_modal_content">';
    echo '</div>';
    echo '<div class="log-modal-body"><div id="' . h($id) . '_modal_content"></div></div>';
    echo '</div>';
    echo '</div>';
}

$title = 'Distro Debugger';
$hasCustomBackground = file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'background.jpg');
$embedParam = strtolower(trim(strval($_GET['embed'] ?? '')));
$isEmbeddedView = in_array($embedParam, ['1', 'true', 'yes', 'on'], true);

$distroLogSources = [
    [
        'id' => 'apache_error',
        'title' => 'Apache Errors (error.log)',
        'candidates' => [
            '/var/log/apache2/error.log',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\var\\log\\apache2\\error.log',
        ],
    ],
    [
        'id' => 'xtts',
        'title' => 'Dwemer Distro XTTS (xtts-api-server/log.txt)',
        'raw' => true,
        'candidates' => [
            '/home/dwemer/xtts-api-server/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\xtts-api-server\\log.txt',
        ],
    ],
    [
        'id' => 'chatterbox',
        'title' => 'Chatterbox (chatterbox/log.txt)',
        'candidates' => [
            '/home/dwemer/chatterbox/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\chatterbox\\log.txt',
        ],
    ],
    [
        'id' => 'pockettts',
        'title' => 'PocketTTS (pocket-tts/log.txt)',
        'candidates' => [
            '/home/dwemer/pocket-tts/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\pocket-tts\\log.txt',
        ],
    ],
    [
        'id' => 'omnivoice',
        'title' => 'OmniVoice TTS (omnivoice-tts/logs/server.log)',
        'candidates' => [
            '/home/dwemer/omnivoice-tts/logs/server.log',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\omnivoice-tts\\logs\\server.log',
        ],
    ],
    [
        'id' => 'piper',
        'title' => 'Piper-TTS (piper/log.txt)',
        'candidates' => [
            '/home/dwemer/piper/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\piper\\log.txt',
        ],
    ],
    [
        'id' => 'localwhisper',
        'title' => 'LocalWhisper STT (remote-faster-whisper/log.txt)',
        'raw' => true,
        'candidates' => [
            '/home/dwemer/remote-faster-whisper/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\remote-faster-whisper\\log.txt',
        ],
    ],
    [
        'id' => 'parakeet',
        'title' => 'Parakeet STT (parakeet-api-server/log.txt)',
        'raw' => true,
        'candidates' => [
            '/home/dwemer/parakeet-api-server/log.txt',
            '\\\\wsl.localhost\\DwemerAI4Skyrim3\\home\\dwemer\\parakeet-api-server\\log.txt',
        ],
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?></title>
    <link rel="icon" type="image/x-icon" href="images/favicon.ico">
    <link rel="stylesheet" href="css/main.css">
    <link rel="stylesheet" href="css/distro-debugger.css?v=<?= (int) filemtime(__DIR__ . '/css/distro-debugger.css') ?>">
    <style>
        <?php if ($hasCustomBackground): ?>
        body {
            background:
                linear-gradient(180deg, rgba(24, 28, 35, 0.55) 0%, rgba(15, 17, 22, 0.82) 100%),
                url('images/background.jpg') center center / cover no-repeat fixed;
        }
        <?php endif; ?>

        .toolbar-actions .refresh-button:focus-visible {
            outline: 2px solid rgba(230, 183, 108, 0.75);
            outline-offset: 2px;
        }

        .diagnostics-button[aria-busy="true"] {
            cursor: wait;
            pointer-events: none;
        }

        .diagnostics-button[aria-busy="true"] > svg {
            display: none;
        }

        .diagnostics-button[aria-busy="true"]::before {
            width: 12px;
            height: 12px;
            box-sizing: border-box;
            border: 2px solid currentColor;
            border-right-color: transparent;
            border-radius: 50%;
            content: '';
            animation: spin 0.8s linear infinite;
        }

        @media (prefers-reduced-motion: reduce) {
            .diagnostics-button[aria-busy="true"]::before {
                animation: none;
            }
        }

        .toolbar-menu {
            position: relative;
            display: inline-flex;
        }

        .toolbar-menu-caret {
            width: 12px;
            height: 12px;
            transition: transform 0.2s ease-in-out;
        }

        .toolbar-menu.open .toolbar-menu-caret {
            transform: rotate(180deg);
        }

        .toolbar-menu.open .toolbar-menu-toggle {
            border-color: rgba(230, 183, 108, 0.5);
            color: #e6b76c;
        }

        .toolbar-menu-panel {
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            z-index: 55;
            min-width: 232px;
            padding: 6px;
            background: linear-gradient(135deg, rgba(42, 42, 42, 0.98), rgba(28, 28, 28, 0.99));
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            box-shadow: 0 12px 26px rgba(0, 0, 0, 0.45);
        }

        .toolbar-menu-panel[hidden] {
            display: none;
        }

        .toolbar-menu-item {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 9px 10px;
            background: transparent;
            border: 0;
            border-radius: 6px;
            color: #d4d4d4;
            font-size: 0.86rem;
            text-align: left;
            cursor: pointer;
            transition: all 0.2s ease-in-out;
        }

        .toolbar-menu-item svg {
            width: 15px;
            height: 15px;
            flex: 0 0 auto;
        }

        .toolbar-menu-item:hover {
            background: rgba(230, 183, 108, 0.12);
            color: #e6b76c;
        }

        .toolbar-menu-item:focus-visible {
            outline: 2px solid rgba(230, 183, 108, 0.75);
            outline-offset: -2px;
            color: #e6b76c;
        }

        @media (max-width: 900px) {
            .toolbar-menu {
                width: 100%;
            }

            .toolbar-menu-panel {
                left: 0;
                right: 0;
                min-width: 0;
            }
        }
    </style>
</head>
<body>
<div class="loading-overlay active" id="loadingOverlay">
    <div class="loading-content">
        <div class="loading-spinner"></div>
        <p class="loading-text">Loading debugger...</p>
    </div>
</div>

<div class="debugger-page-layout">
<main class="debugger-shell">
    <header class="page-header">
        <div>
            <h1>Distro Debugger</h1>
        </div>
        <?php if (!$isEmbeddedView): ?>
        <a class="back-link" href="index.php">Back to Dashboard</a>
        <?php endif; ?>
    </header>

    <section class="tab-panel active" id="tab-distro">
        <div class="title-container">
            <h2>Distro Service Logs</h2>
            <div class="toolbar-actions">
                <a class="refresh-button diagnostics-button" href="http://127.0.0.1:7135/download-diagnostics" target="diagnosticsDownloadFrame" title="Generate the DwemerDistro Launcher diagnostic report and download it through your browser">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M4 0h5.086A1.5 1.5 0 0 1 10.146.44l3.414 3.414A1.5 1.5 0 0 1 14 4.914V14a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V2a2 2 0 0 1 2-2zm5 1.5V4a.5.5 0 0 0 .5.5h2.5L9 1.5zM5 7.5h6V9H5V7.5zm0 3h6V12H5v-1.5z"/></svg>
                    <span>Download Logs</span>
                </a>
                <button class="refresh-button tab-refresh-button" type="button" data-panel="tab-distro" title="Reload Distro logs">
                    <svg viewBox="0 0 16 16" fill="currentColor"><path d="M8 3a5 5 0 0 0-5 5H1l3.5 3.5L8 8H6a2 2 0 1 1 2 2v2a4 4 0 1 0-4-4H2a6 6 0 1 1 6 6v-2a4 4 0 0 0 0-8z"/></svg>
                    <span>Refresh Logs</span>
                </button>
                <button class="refresh-button tab-timezone-button" type="button" title="Toggle UTC/local browser time">
                    <svg viewBox="0 0 16 16" fill="currentColor"><path d="M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z"/><path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16zm7-8A7 7 0 1 1 1 8a7 7 0 0 1 14 0z"/></svg>
                    <span>Timezone: UTC</span>
                </button>
                <div class="toolbar-menu" data-toolbar-menu>
                    <button class="refresh-button toolbar-menu-toggle" type="button" id="toolbarMenuButton-distro" aria-haspopup="menu" aria-expanded="false" aria-controls="toolbarMenu-distro" title="More Distro log options">
                        <span>Other Logs</span>
                        <svg class="toolbar-menu-caret" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3.5 5.5h9L8 11z"/></svg>
                    </button>
                    <div class="toolbar-menu-panel" id="toolbarMenu-distro" role="menu" aria-labelledby="toolbarMenuButton-distro" hidden>
                        <button class="toolbar-menu-item tab-download-button" type="button" role="menuitem" data-panel="tab-distro" data-download-prefix="distro">
                            <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0a1 1 0 0 1 1 1v6h2.586l-2.293 2.293a1 1 0 0 1-1.414 0L5.586 7H8V1a1 1 0 0 1 1-1zM4 11h8a2 2 0 0 1 2 2v1a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-1a2 2 0 0 1 2-2z"/></svg>
                            <span>Download visible logs (.txt)</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="title-helper">
        </div>

        <div class="file-log-grid">
            <?php foreach ($distroLogSources as $source): ?>
                <?php renderLogSection($source); ?>
            <?php endforeach; ?>
        </div>
    </section>

</main>
</div>

<!-- Receives the launcher diagnostic report download so the debugger page never navigates away. -->
<iframe name="diagnosticsDownloadFrame" title="Launcher diagnostics download target" tabindex="-1" aria-hidden="true" hidden></iframe>

<script>
(function() {
    const TIMEZONE_KEY = 'distro_debugger_timezone';
    const UTC_MODE = 'utc';
    const LOCAL_MODE = 'local';
    const diagnosticsDownloadOrigin = 'http://127.0.0.1:7135';
    const diagnosticsDownloadFrame = document.querySelector('iframe[name="diagnosticsDownloadFrame"]');
    const diagnosticsButtons = Array.from(document.querySelectorAll('.diagnostics-button'));

    let useLocalTime = (localStorage.getItem(TIMEZONE_KEY) || UTC_MODE) === LOCAL_MODE;
    let diagnosticsLoadingButton = null;
    let diagnosticsLoadingTimeout = null;

    function setDiagnosticsLoading(button) {
        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = button;
        button.setAttribute('aria-busy', 'true');
        button.setAttribute('aria-disabled', 'true');
        diagnosticsLoadingTimeout = window.setTimeout(clearDiagnosticsLoading, 120000);
    }

    function clearDiagnosticsLoading() {
        if (diagnosticsLoadingButton) {
            diagnosticsLoadingButton.removeAttribute('aria-busy');
            diagnosticsLoadingButton.removeAttribute('aria-disabled');
        }

        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = null;
        diagnosticsLoadingTimeout = null;
    }

    diagnosticsButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            if (button.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            setDiagnosticsLoading(button);
        });
    });

    window.addEventListener('message', (event) => {
        if (event.origin !== diagnosticsDownloadOrigin
            || !diagnosticsDownloadFrame
            || event.source !== diagnosticsDownloadFrame.contentWindow
            || !event.data
            || (event.data.type !== 'dwemerdistro-diagnostics-ready'
                && event.data.type !== 'dwemerdistro-diagnostics-error')) {
            return;
        }

        clearDiagnosticsLoading();
    });

    function setTimezoneMode(mode) {
        localStorage.setItem(TIMEZONE_KEY, mode);
    }

    function formatUtc(date) {
        const pad = (value) => String(value).padStart(2, '0');
        return date.getUTCFullYear() + '-' +
            pad(date.getUTCMonth() + 1) + '-' +
            pad(date.getUTCDate()) + ' ' +
            pad(date.getUTCHours()) + ':' +
            pad(date.getUTCMinutes()) + ':' +
            pad(date.getUTCSeconds()) + ' UTC';
    }

    function formatLocal(date) {
        return date.toLocaleString() + ' Local';
    }

    function convertTimestampElements(scope) {
        const root = scope || document;
        root.querySelectorAll('.timestamp[data-utc]').forEach((element) => {
            const iso = element.getAttribute('data-utc');
            if (!iso) {
                return;
            }
            const date = new Date(iso);
            if (Number.isNaN(date.getTime())) {
                return;
            }
            element.textContent = useLocalTime ? formatLocal(date) : formatUtc(date);
        });
    }

    function updateTimezoneToggleText() {
        const label = useLocalTime ? 'Timezone: Local' : 'Timezone: UTC';
        document.querySelectorAll('.tab-timezone-button').forEach((toggle) => {
            const span = toggle.querySelector('span');
            if (span) {
                span.textContent = label;
            } else {
                toggle.textContent = label;
            }
        });
    }

    function applySearchToContainer(container, query) {
        const q = query.trim().toLowerCase();
        container.querySelectorAll('.log-entry, tr').forEach((row) => {
            if (!q) {
                row.style.display = '';
                return;
            }
            const text = (row.textContent || '').toLowerCase();
            row.style.display = text.includes(q) ? '' : 'none';
        });
    }

    function updateLevelCounts(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }
        ['error', 'warn', 'info', 'debug', 'trace'].forEach((level) => {
            const countEl = document.getElementById(containerId + '_' + level + '_count');
            if (!countEl) {
                return;
            }
            const count = container.querySelectorAll('.log-entry[data-level="' + level + '"]').length;
            countEl.textContent = String(count);
        });
    }

    function applyLevelFilters(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }

        const queryInput = document.querySelector('.search-input[data-target="' + containerId + '_container"]');
        const query = queryInput ? (queryInput.value || '').trim().toLowerCase() : '';

        const levelEnabled = {};
        document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
            levelEnabled[checkbox.dataset.level] = checkbox.checked;
        });

        container.querySelectorAll('.log-entry').forEach((entry) => {
            const level = entry.dataset.level || '';
            const levelPass = !level || !!levelEnabled[level];
            const searchPass = !query || ((entry.textContent || '').toLowerCase().includes(query));
            entry.style.display = levelPass && searchPass ? '' : 'none';
        });
    }

    function downloadPanelLogs(panelId, prefix) {
        const panel = document.getElementById(panelId);
        if (!panel) {
            return;
        }

        const chunks = [];
        panel.querySelectorAll('.log-section').forEach((section) => {
            const titleNode = section.querySelector('.section-header h2');
            const title = titleNode ? titleNode.textContent.trim() : 'Log';
            chunks.push('==== ' + title + ' ====');
            section.querySelectorAll('.log-entry').forEach((row) => {
                if (row instanceof HTMLElement) {
                    const display = window.getComputedStyle(row).display;
                    if (display === 'none') {
                        return;
                    }
                }
                const line = String(row.textContent || '').replace(/\r?\n$/, '');
                if (line !== '') {
                    chunks.push(line);
                }
            });
            chunks.push('');
        });

        const blob = new Blob([chunks.join('\n')], { type: 'text/plain;charset=utf-8' });
        const now = new Date();
        const stamp = [
            now.getUTCFullYear(),
            String(now.getUTCMonth() + 1).padStart(2, '0'),
            String(now.getUTCDate()).padStart(2, '0'),
            String(now.getUTCHours()).padStart(2, '0'),
            String(now.getUTCMinutes()).padStart(2, '0'),
            String(now.getUTCSeconds()).padStart(2, '0')
        ].join('');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = prefix + '_logs_' + stamp + '.txt';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    }

    function closeToolbarMenu(menu, returnFocus) {
        if (!menu || !menu.classList.contains('open')) {
            return;
        }
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        menu.classList.remove('open');
        if (panel) {
            panel.hidden = true;
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
            if (returnFocus) {
                toggle.focus();
            }
        }
    }

    function closeAllToolbarMenus(except) {
        document.querySelectorAll('[data-toolbar-menu].open').forEach((menu) => {
            if (menu !== except) {
                closeToolbarMenu(menu, false);
            }
        });
    }

    function openToolbarMenu(menu) {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !panel) {
            return;
        }
        closeAllToolbarMenus(menu);
        menu.classList.add('open');
        panel.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        const firstItem = panel.querySelector('.toolbar-menu-item');
        if (firstItem) {
            firstItem.focus();
        }
    }

    function initializeLogControls(scope) {
        const root = scope || document;

        root.querySelectorAll('.search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const containerId = targetId.replace('_container', '');
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.modal-search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const target = document.getElementById(targetId);
                if (!target) {
                    return;
                }
                applySearchToContainer(target, input.value || '');
            });
        });

        root.querySelectorAll('.level-filter').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const containerId = checkbox.dataset.container || '';
                if (!containerId) {
                    return;
                }
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.filter-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const containerId = button.dataset.container || '';
                const action = button.dataset.action || '';
                if (!containerId) {
                    return;
                }
                document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
                    checkbox.checked = action === 'all';
                });
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.log-container[data-level-filter="1"]').forEach((container) => {
            const containerId = (container.id || '').replace('_container', '');
            if (containerId === '') {
                return;
            }
            updateLevelCounts(containerId);
            applyLevelFilters(containerId);
        });

        root.querySelectorAll('.expand-button').forEach((button) => {
            button.addEventListener('click', () => {
                const sourceId = button.getAttribute('data-source') || '';
                const modalId = button.getAttribute('data-modal') || '';
                if (!sourceId || !modalId) {
                    return;
                }

                const source = document.getElementById(sourceId);
                const modal = document.getElementById(modalId);
                const modalContent = document.getElementById(modalId + '_content');
                if (!source || !modal || !modalContent) {
                    return;
                }

                modalContent.innerHTML = '<div class="log-container">' + source.innerHTML + '</div>';
                modal.style.display = 'block';
                convertTimestampElements(modal);
            });
        });

        convertTimestampElements(root);
    }

    document.body.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const closeButton = target ? target.closest('.close-modal') : null;
        if (closeButton instanceof HTMLElement) {
            const modalId = closeButton.getAttribute('data-close-modal');
            const modal = modalId ? document.getElementById(modalId) : null;
            if (modal) {
                modal.style.display = 'none';
            }
        }

    });

    window.addEventListener('click', (event) => {
        if (event.target && event.target.classList && event.target.classList.contains('log-modal')) {
            event.target.style.display = 'none';
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('.log-modal').forEach((modal) => {
            modal.style.display = 'none';
        });
    });

    document.querySelectorAll('.tab-refresh-button').forEach((refreshBtn) => {
        refreshBtn.addEventListener('click', () => {
            window.location.reload();
        });
    });

    document.querySelectorAll('.tab-download-button').forEach((downloadBtn) => {
        downloadBtn.addEventListener('click', () => {
            const panelId = downloadBtn.getAttribute('data-panel') || 'tab-distro';
            const prefix = downloadBtn.getAttribute('data-download-prefix') || 'distro_debugger';
            downloadPanelLogs(panelId, prefix);
        });
    });

    document.querySelectorAll('[data-toolbar-menu]').forEach((menu) => {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !panel) {
            return;
        }

        toggle.addEventListener('click', () => {
            if (menu.classList.contains('open')) {
                closeToolbarMenu(menu, false);
            } else {
                openToolbarMenu(menu);
            }
        });

        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                openToolbarMenu(menu);
            }
        });

        panel.addEventListener('keydown', (event) => {
            const items = Array.from(panel.querySelectorAll('.toolbar-menu-item'));
            if (items.length === 0) {
                return;
            }
            const current = items.indexOf(document.activeElement);
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                items[(current + 1 + items.length) % items.length].focus();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                items[(current - 1 + items.length) % items.length].focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                items[0].focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                items[items.length - 1].focus();
            } else if (event.key === 'Tab') {
                closeToolbarMenu(menu, false);
            }
        });

        panel.addEventListener('click', (event) => {
            if (event.target && event.target.closest('.toolbar-menu-item')) {
                closeToolbarMenu(menu, true);
            }
        });
    });

    document.addEventListener('click', (event) => {
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu && !openMenu.contains(event.target)) {
            closeToolbarMenu(openMenu, false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu) {
            closeToolbarMenu(openMenu, true);
        }
    });

    document.querySelectorAll('.tab-timezone-button').forEach((timezoneBtn) => {
        timezoneBtn.addEventListener('click', () => {
            useLocalTime = !useLocalTime;
            setTimezoneMode(useLocalTime ? LOCAL_MODE : UTC_MODE);
            updateTimezoneToggleText();
            convertTimestampElements(document);
        });
    });

    initializeLogControls(document.getElementById('tab-distro'));

    updateTimezoneToggleText();

    const loadingOverlay = document.getElementById('loadingOverlay');
    if (loadingOverlay) {
        window.setTimeout(() => {
            loadingOverlay.classList.remove('active');
        }, 180);
    }
})();
</script>
</body>
</html>
