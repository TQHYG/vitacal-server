# vitacal-server

PHP 8.2+ protocol bridge server (`https://vitacal.tqhyg.net`) translating PS Vita's native Google Calendar sync (OAuth 2.0 + Google CalDAV v2 + Google Calendar API v3) to CalDAV (read/write) and ICS/Webcal (read-only) upstreams.

## Features

- **Bootstrap 5 WebUI**: Phone/desktop management console powered by Bootstrap 5 CSS & JS, GitHub OAuth sign-in, AES-256-GCM encryption at rest for CalDAV credentials, CalDAV collection auto-discovery (Nextcloud/SabreDAV/iCloud/Radicale), and unified sync status monitoring.
- **PS Vita Pseudo-Bootstrap QR Pairing** (`/o/oauth2/auth`): Simplified Bootstrap-themed CSS tailored for PS Vita's legacy WebKit (left: static PNG QR code, right: 3-state status `未扫码 / 已扫码 / 已授权` + manual refresh button) using ES5 `XMLHttpRequest` polling (`/o/oauth2/status`).
- **Unified Read-Through Cache + Write-Through Sync**: Cron CLI script (`bin/sync-upstreams.php`) periodically refreshes both **CalDAV** (`cached_events`) and **ICS / Webcal** (`upstream_sync_state`) caches every 30 minutes. PS Vita reads are served directly from local cache; PS Vita edits/deletions write through to the upstream CalDAV server immediately and update local cache in place.
- **Google CalDAV v2 & Calendar API v3 Bridge**: Implements `/caldav/v2/...` (`OPTIONS`, `PROPFIND`, `REPORT` `calendar-query`/`calendar-multiget`/`sync-collection`, `GET`, `PUT`, `DELETE`) as well as `/calendar/v3/...`, aggregating all upstreams into color-coded calendars via `sabre/vobject` and WebDAV.
- **Traffic & Upstream Debug Loggers**: `CAPTURE_LOG_ENABLED` records PS Vita ↔ Server traffic (`storage/logs/capture.jsonl`); `UPSTREAM_LOG_ENABLED` records PHP ↔ Upstream CalDAV/ICS HTTP details (`storage/logs/upstream.jsonl`) with credentials redacted.

## Setup

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

Generate a 32-byte AES-256-GCM key and set `APP_ENC_KEY` in `.env`:

```bash
php -r 'echo "base64:" . base64_encode(random_bytes(32)) . PHP_EOL;'
```

Configure GitHub OAuth credentials (`GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`) in `.env`, and deploy with Nginx using [`deploy/nginx.conf.example`](deploy/nginx.conf.example).

Database tables are initialized automatically on first request via **Doctrine DBAL** across SQLite, MySQL, MariaDB, and PostgreSQL (configure `DB_URL` or `DB_DSN` + `DB_USER`/`DB_PASS` in `.env`).

## Scheduled Upstream Cache Sync (Cron)

Add a cron job using [`deploy/crontab.example`](deploy/crontab.example):

```cron
*/30 * * * * /usr/bin/php /var/www/psvcal-server/bin/sync-upstreams.php >> /var/www/psvcal-server/storage/logs/upstream-sync.log 2>&1
```

Manual CLI usage:

```bash
php bin/sync-upstreams.php                  # Sync all enabled CalDAV & ICS upstreams
php bin/sync-upstreams.php --type=caldav    # Sync only CalDAV upstreams
php bin/sync-upstreams.php --upstream-id=1  # Sync a single upstream
php bin/sync-upstreams.php --force          # Ignore CTag / ETag and force refresh
php bin/migrate.php --drop-legacy           # Migrate legacy ics_cache/event_map tables
```
