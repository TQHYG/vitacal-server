#!/usr/bin/env php
<?php

declare(strict_types=1);

use PsvCal\Config;
use PsvCal\Database;
use PsvCal\Service\CalDavClient;
use PsvCal\Service\IcsConverter;
use PsvCal\Service\UpstreamSyncService;
use PsvCal\Support\Crypto;
use PsvCal\Support\UpstreamHttpLogger;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$baseDir = dirname(__DIR__);
require_once $baseDir . '/vendor/autoload.php';

$options = getopt('', ['upstream-id::', 'type::', 'force']);
$onlyId = isset($options['upstream-id']) && is_numeric($options['upstream-id'])
    ? (int) $options['upstream-id']
    : null;
$onlyType = isset($options['type']) && is_string($options['type']) && in_array($options['type'], ['caldav', 'ics'], true)
    ? $options['type']
    : null;
$force = array_key_exists('force', $options);

$config = new Config($baseDir);
$database = new Database($config);
$crypto = new Crypto($config->get('APP_ENC_KEY', ''));
$upstreamLogger = new UpstreamHttpLogger(
    $config->getBool('UPSTREAM_LOG_ENABLED', false),
    $config->resolvePath($config->get('UPSTREAM_LOG_PATH', 'storage/logs/upstream.jsonl')),
    'cli-' . bin2hex(random_bytes(6))
);

$syncService = new UpstreamSyncService(
    $database->connection(),
    $crypto,
    new CalDavClient(null, $upstreamLogger),
    new IcsConverter()
);

$startedAt = Database::nowUtc();
fwrite(STDOUT, sprintf(
    "[%s] Starting upstream cache sync%s%s%s\n",
    $startedAt,
    $onlyId !== null ? " (upstream_id={$onlyId})" : ' (all enabled)',
    $onlyType !== null ? " [type={$onlyType}]" : ' [caldav+ics]',
    $force ? ' [force]' : ''
));

$results = $syncService->syncAllEnabled($onlyId, $force, $onlyType);

if ($results === []) {
    fwrite(STDOUT, sprintf("[%s] No enabled upstreams found.\n", Database::nowUtc()));
    exit(0);
}

$hadError = false;
foreach ($results as $r) {
    if ($r['status'] === 'error') {
        $hadError = true;
        fwrite(STDERR, sprintf(
            "[%s] ERROR [%s] upstream#%d (%s): %s\n",
            Database::nowUtc(),
            strtoupper($r['type']),
            $r['upstream_id'],
            $r['name'],
            $r['error'] ?? 'unknown error'
        ));
    } else {
        $resolvedNote = !empty($r['resolved_url']) ? ' [resolved: ' . $r['resolved_url'] . ']' : '';
        fwrite(STDOUT, sprintf(
            "[%s] %s [%s] upstream#%d (%s): %d events cached%s\n",
            Database::nowUtc(),
            strtoupper($r['status']),
            strtoupper($r['type']),
            $r['upstream_id'],
            $r['name'],
            $r['event_count'],
            $resolvedNote
        ));
    }
}

exit($hadError ? 1 : 0);
