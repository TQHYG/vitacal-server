#!/usr/bin/env php
<?php

declare(strict_types=1);

use PsvCal\Config;
use PsvCal\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$baseDir = dirname(__DIR__);
require_once $baseDir . '/vendor/autoload.php';

$options = getopt('', ['drop-legacy']);
$dropLegacy = array_key_exists('drop-legacy', $options);

$config = new Config($baseDir);
$database = new Database($config);
$conn = $database->connection();
$schemaManager = $conn->createSchemaManager();

fwrite(STDOUT, sprintf("[%s] Schema ensured (cached_events & upstream_sync_state ready).\n", Database::nowUtc()));

$migrated = $database->copyLegacyIcsCache();
fwrite(STDOUT, sprintf("[%s] Migrated %d row(s) from legacy ics_cache -> upstream_sync_state.\n", Database::nowUtc(), $migrated));

if ($dropLegacy) {
    foreach (['ics_cache', 'event_map'] as $legacyTable) {
        if ($schemaManager->tablesExist([$legacyTable])) {
            $schemaManager->dropTable($legacyTable);
            fwrite(STDOUT, sprintf("[%s] Dropped legacy table: %s\n", Database::nowUtc(), $legacyTable));
        } else {
            fwrite(STDOUT, sprintf("[%s] Legacy table already absent: %s\n", Database::nowUtc(), $legacyTable));
        }
    }
} else {
    $legacyPresent = [];
    foreach (['ics_cache', 'event_map'] as $t) {
        if ($schemaManager->tablesExist([$t])) {
            $legacyPresent[] = $t;
        }
    }
    if ($legacyPresent !== []) {
        fwrite(
            STDOUT,
            sprintf(
                "[%s] Legacy table(s) still present (%s). Re-run with --drop-legacy once verified to drop them.\n",
                Database::nowUtc(),
                implode(', ', $legacyPresent)
            )
        );
    }
}

fwrite(STDOUT, sprintf("[%s] Migration complete.\n", Database::nowUtc()));
exit(0);
