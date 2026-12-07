# psvcal-server

PHP 8.2+ protocol bridge server (`https://psvcal.tqhyg.net`) translating PS Vita's native Google Calendar sync (OAuth 2.0 + Google Calendar API v3) to CalDAV (read/write) and ICS/Webcal (read-only) upstreams.

## Features

- **PS Vita WebKit-compatible QR Pairing** (`/o/oauth2/auth`): Zero modern JS, server-rendered static PNG QR code, `<meta http-equiv="refresh" content="3">` auto-polling, and plain HTML form fallback.
- **GitHub OAuth WebUI**: Manage multiple CalDAV and ICS/Webcal upstreams from phone or desktop, with AES-256-GCM encryption at rest for CalDAV credentials.
- **Google Calendar API v3 Bridge**: Aggregates all upstreams into color-coded calendars (`calendarList.list`) and bridges events (`events.list`, `insert`, `update`, `patch`, `delete`) via `sabre/vobject` and WebDAV.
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

SQLite (`storage/psvcal.sqlite`) initializes automatically on first request; for MySQL, update `DB_DSN` and import `database/schema.sql`.
