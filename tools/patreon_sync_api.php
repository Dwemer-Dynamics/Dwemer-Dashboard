#!/usr/bin/env php
<?php
// Regenerates data/patron_members.generated.json from the Patreon API.
// Run by .github/workflows/patreon-sync.yml; needs PATREON_ACCESS_TOKEN (creator access token).
// Leaves the file untouched when the member list is unchanged.
declare(strict_types=1);

error_reporting(E_ALL);

$outputPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'patron_members.generated.json';
$apiBase = 'https://www.patreon.com/api/oauth2/v2';

$accessToken = trim((string)getenv('PATREON_ACCESS_TOKEN'));
if ($accessToken === '') {
    fwrite(STDERR, "PATREON_ACCESS_TOKEN is not set.\n");
    exit(1);
}

// Fetches one Patreon API URL and returns the decoded JSON body, exiting on any failure.
$getJson = static function (string $url) use ($accessToken): array {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Authorization: Bearer {$accessToken}\r\nUser-Agent: DwemerDashboard Patreon Sync\r\n",
            'timeout' => 30,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    if ($body === false || !preg_match('/\s(\d{3})\s?/', $statusLine, $match)) {
        fwrite(STDERR, "Patreon request failed: no response.\n");
        exit(1);
    }
    if ((int)$match[1] >= 400) {
        fwrite(STDERR, "Patreon request failed: {$statusLine}\n" . substr($body, 0, 500) . "\n");
        exit(1);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "Patreon returned invalid JSON.\n");
        exit(1);
    }
    return $decoded;
};

$campaigns = $getJson($apiBase . '/campaigns')['data'] ?? [];
$campaignId = trim((string)($campaigns[0]['id'] ?? ''));
if ($campaignId === '') {
    fwrite(STDERR, "No Patreon campaign found for this token.\n");
    exit(1);
}

$membersByKey = [];
$cursor = '';
do {
    $query = [
        'include' => 'currently_entitled_tiers',
        'fields[member]' => 'full_name,patron_status,last_charge_status,currently_entitled_amount_cents',
        'fields[tier]' => 'title',
        'page[count]' => 1000,
    ];
    if ($cursor !== '') {
        $query['page[cursor]'] = $cursor;
    }
    $payload = $getJson($apiBase . '/campaigns/' . rawurlencode($campaignId) . '/members?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

    $tierTitles = [];
    foreach ($payload['included'] ?? [] as $included) {
        if (($included['type'] ?? '') === 'tier') {
            $tierTitles[(string)$included['id']] = trim((string)($included['attributes']['title'] ?? ''));
        }
    }

    // Same filters as the monthly CSV export: active, paid, non-free patrons only.
    foreach ($payload['data'] ?? [] as $member) {
        $attributes = $member['attributes'] ?? [];
        $name = trim((string)($attributes['full_name'] ?? ''));
        $chargeStatus = strtolower(trim((string)($attributes['last_charge_status'] ?? '')));
        if ($name === '' || ($attributes['patron_status'] ?? '') !== 'active_patron') {
            continue;
        }
        if ($chargeStatus !== '' && $chargeStatus !== 'paid') {
            continue;
        }
        if ((int)($attributes['currently_entitled_amount_cents'] ?? 0) <= 0) {
            continue;
        }
        foreach ($member['relationships']['currently_entitled_tiers']['data'] ?? [] as $tierRef) {
            $tier = $tierTitles[(string)($tierRef['id'] ?? '')] ?? '';
            if ($tier === '' || strtolower($tier) === 'free') {
                continue;
            }
            $membersByKey[mb_strtolower($name, 'UTF-8') . '|' . mb_strtolower($tier, 'UTF-8')] = ['name' => $name, 'tier' => $tier];
        }
    }

    $cursor = trim((string)($payload['meta']['pagination']['cursors']['next'] ?? ''));
} while ($cursor !== '');

$members = array_values($membersByKey);
if ($members === []) {
    fwrite(STDERR, "Patreon returned no paying members; refusing to overwrite the list.\n");
    exit(1);
}
usort($members, static function (array $left, array $right): int {
    return strcasecmp($left['name'], $right['name']) ?: strcasecmp($left['tier'], $right['tier']);
});

$existing = is_file($outputPath) ? json_decode((string)file_get_contents($outputPath), true) : null;
if (is_array($existing) && ($existing['members'] ?? null) === $members) {
    fwrite(STDOUT, "Patron list unchanged (" . count($members) . " members).\n");
    exit(0);
}

$json = json_encode([
    'generated_at' => gmdate('c'),
    'source' => 'Patreon API',
    'members' => $members,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if (!is_string($json) || file_put_contents($outputPath, $json, LOCK_EX) === false) {
    fwrite(STDERR, "Failed writing {$outputPath}\n");
    exit(1);
}

fwrite(STDOUT, "Wrote " . count($members) . " members to {$outputPath}\n");
exit(0);
