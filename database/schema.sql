-- PSVCal database schema (compatible with SQLite 3 and MySQL 8 / MariaDB)
-- Note: For MySQL, replace AUTOINCREMENT with AUTO_INCREMENT if running manually.

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    github_id VARCHAR(64) NOT NULL UNIQUE,
    github_login VARCHAR(128) NOT NULL,
    email VARCHAR(255) DEFAULT NULL,
    display_name VARCHAR(255) DEFAULT NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE TABLE IF NOT EXISTS upstreams (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    type VARCHAR(16) NOT NULL,               -- 'caldav' | 'ics'
    name VARCHAR(255) NOT NULL,
    url TEXT NOT NULL,
    username VARCHAR(255) DEFAULT NULL,
    password_enc TEXT DEFAULT NULL,          -- AES-256-GCM encrypted
    color_id VARCHAR(8) NOT NULL DEFAULT '1',
    background_color VARCHAR(16) NOT NULL DEFAULT '#4986e7',
    is_default INTEGER NOT NULL DEFAULT 0,   -- 1 = primary writable CalDAV calendar
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_upstreams_user_id ON upstreams (user_id);

CREATE TABLE IF NOT EXISTS pairing_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    pairing_token VARCHAR(64) NOT NULL UNIQUE,
    user_code VARCHAR(16) NOT NULL,
    client_id VARCHAR(255) DEFAULT NULL,
    redirect_uri TEXT DEFAULT NULL,
    scope TEXT DEFAULT NULL,
    state TEXT DEFAULT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending', -- 'pending' | 'scanned' | 'approved' | 'consumed' | 'expired'
    user_id INTEGER DEFAULT NULL,
    auth_code VARCHAR(128) DEFAULT NULL UNIQUE,
    expires_at VARCHAR(32) NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_pairing_auth_code ON pairing_sessions (auth_code);

CREATE TABLE IF NOT EXISTS oauth_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    client_id VARCHAR(255) DEFAULT NULL,
    access_token VARCHAR(128) NOT NULL UNIQUE,
    refresh_token VARCHAR(128) NOT NULL UNIQUE,
    scope TEXT DEFAULT NULL,
    expires_at VARCHAR(32) NOT NULL,
    revoked INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_oauth_tokens_user_id ON oauth_tokens (user_id);

-- Cached CalDAV individual event resources (read-through cache + write-through href/etag map).
CREATE TABLE IF NOT EXISTS cached_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    upstream_id INTEGER NOT NULL,
    resource_id VARCHAR(191) NOT NULL,
    google_event_id VARCHAR(191) NOT NULL,
    ical_uid VARCHAR(255) NOT NULL,
    caldav_href TEXT NOT NULL,
    etag VARCHAR(255) DEFAULT NULL,
    raw_ics TEXT NOT NULL,
    dtstart_utc VARCHAR(32) DEFAULT NULL,
    dtend_utc VARCHAR(32) DEFAULT NULL,
    is_recurring INTEGER NOT NULL DEFAULT 0,
    updated_at VARCHAR(32) NOT NULL,
    UNIQUE (upstream_id, resource_id)
);

CREATE INDEX IF NOT EXISTS idx_cached_events_up_gid ON cached_events (upstream_id, google_event_id);
CREATE INDEX IF NOT EXISTS idx_cached_events_up_uid ON cached_events (upstream_id, ical_uid);

-- Unified sync metadata & ICS payload cache for both CalDAV and ICS/Webcal upstreams.
-- Populated by bin/sync-upstreams.php (cron), WebUI manual sync, or write-through updates.
-- Note: On MySQL/MariaDB, Doctrine DBAL automatically uses MEDIUMTEXT for raw_ics.
CREATE TABLE IF NOT EXISTS upstream_sync_state (
    upstream_id INTEGER PRIMARY KEY,
    raw_ics TEXT DEFAULT NULL,
    ctag VARCHAR(255) DEFAULT NULL,
    etag VARCHAR(255) DEFAULT NULL,
    last_modified VARCHAR(255) DEFAULT NULL,
    content_hash VARCHAR(64) DEFAULT NULL,
    event_count INTEGER NOT NULL DEFAULT 0,
    last_fetched_at VARCHAR(32) DEFAULT NULL,
    last_status VARCHAR(32) NOT NULL DEFAULT 'pending', -- 'ok' | 'not_modified' | 'error' | 'pending'
    last_error TEXT DEFAULT NULL,
    updated_at VARCHAR(32) NOT NULL
);
