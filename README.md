# vitacal-server

PHP 8.2+ protocol bridge server (`https://vitacal.tqhyg.net`) translating PS Vita's native Google Calendar sync (OAuth 2.0 + Google CalDAV v2 + Google Calendar API v3) to CalDAV (read/write) and ICS/Webcal (read-only) upstreams.

## Features

- **Bootstrap 5 WebUI**: Phone/desktop management console powered by Bootstrap 5 CSS & JS, GitHub OAuth sign-in, AES-256-GCM encryption at rest for CalDAV credentials, and ICS sync status monitoring.
- **PS Vita Pseudo-Bootstrap QR Pairing** (`/o/oauth2/auth`): Simplified Bootstrap-themed CSS tailored for PS Vita's legacy WebKit (left: static PNG QR code, right: 3-state status `未扫码 / 已扫码 / 已授权` + manual refresh button) using ES5 `XMLHttpRequest` polling (`/o/oauth2/status`).
- **Scheduled ICS / Webcal Subscription Sync**: Cron CLI script (`bin/sync-ics.php`) periodically pulls external ICS feeds with HTTP ETag / Last-Modified caching into `ics_cache` for fast, reliable PS Vita syncing.
- **Google CalDAV v2 & Calendar API v3 Bridge**: Implements `/caldav/v2/...` (`OPTIONS`, `PROPFIND`, `REPORT` `calendar-query`/`calendar-multiget`/`sync-collection`, `GET`, `PUT`, `DELETE`) as well as `/calendar/v3/...`, aggregating all upstreams into color-coded calendars via `sabre/vobject` and WebDAV.
- **Full Traffic Capture Logger**: Records every incoming HTTP request (method, URI, query, headers, raw body) and response summary to `storage/logs/capture.jsonl` for real-hardware debugging.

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

## Scheduled ICS Subscription Sync (Cron)

Add a cron job using [`deploy/crontab.example`](deploy/crontab.example):

```cron
*/30 * * * * /usr/bin/php /var/www/psvcal-server/bin/sync-ics.php >> /var/www/psvcal-server/storage/logs/ics-sync.log 2>&1
```

Manual CLI usage:

```bash
php bin/sync-ics.php                 # Sync all enabled ICS subscriptions
php bin/sync-ics.php --upstream-id=1 # Sync a single ICS upstream
php bin/sync-ics.php --force         # Ignore ETag / Last-Modified and force refresh
```
