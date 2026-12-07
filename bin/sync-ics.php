#!/usr/bin/env php
<?php

declare(strict_types=1);

// Backward-compatible wrapper: bin/sync-ics.php has been superseded by bin/sync-upstreams.php
// (which refreshes BOTH CalDAV and ICS caches). Please update your crontab to bin/sync-upstreams.php.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

fwrite(STDERR, "[NOTICE] bin/sync-ics.php is deprecated; forwarding to bin/sync-upstreams.php (syncs both CalDAV & ICS).\n");
require __DIR__ . '/sync-upstreams.php';
