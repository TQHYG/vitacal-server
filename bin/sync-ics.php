#!/usr/bin/env php
<?php

declare(strict_types=1);

use PsvCal\Config;
use PsvCal\Database;
use PsvCal\Service\CalDavClient;
use PsvCal\Service\IcsSyncService;
use PsvCal\Support\UpstreamHttpLogger;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$baseDir = dirname(__DIR__);
require_once $baseDir . '/vendor/autoload.php';

$options = getopt('', ['upstream-id::', 'force']);
$onlyId = isset($options['upstream-id']) && is_numeric($options['upstream-id'])
    ? (int) $options['upstream-id']
    : null;
$force = array_key_exists('force', $options);

$config = new Config($baseDir);
$database = new Database($config);
$upstreamLogger = new UpstreamHttpLogger(
    $config->getBool('UPSTREAM_LOG_ENABLED', false),
    $config->resolvePath($config->get('UPSTREAM_LOG_PATH', 'storage/logs/upstream.jsonl')),
    'cli-' . bin2hex(random_bytes(6))
);
$syncService = new IcsSyncService($database->connection(), new CalDavClient(null, $upstreamLogger));

$startedAt = Database::nowUtc();
fwrite(STDOUT, sprintf("[%s] Starting ICS subscription sync%s%s\n",
    $startedAt,
    $onlyId !== null ? " (upstream_id={$onlyId})" : ' (all enabled)',
    $force ? ' [force]' : ''
));

$results = $syncService->syncAllEnabled($onlyId, $force);

if ($results === []) {
    fwrite(STDOUT, sprintf("[%s] No enabled ICS upstreams found.\n", Database::nowUtc()));
    exit(0);
}

$hadError = false;
foreach ($results as $r) {
    if ($r['status'] === 'error') {
        $hadError = true;
        fwrite(STDERR, sprintf(
            "[%s] ERROR upstream#%d (%s): %s\n",
            Database::nowUtc(),
            $r['upstream_id'],
            $r['name'],
            $r['error'] ?? 'unknown error'
        ));
    } else {
        fwrite(STDOUT, sprintf(
            "[%s] %s upstream#%d (%s): %d events cached\n",
            Database::nowUtc(),
            strtoupper($r['status']),
            $r['upstream_id'],
            $r['name'],
            $r['event_count']
        ));
    }
}

exit($hadError ? 1 : 0);
