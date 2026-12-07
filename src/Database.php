<?php

declare(strict_types=1);

namespace PsvCal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use RuntimeException;

/**
 * Cross-database connection and schema bootstrap powered by Doctrine DBAL.
 * Supports SQLite, MySQL, MariaDB, and PostgreSQL seamlessly.
 */
final class Database
{
    private Connection $connection;

    public function __construct(Config $config)
    {
        $params = $this->buildConnectionParams($config);
        $this->connection = DriverManager::getConnection($params);

        if (($params['driver'] ?? '') === 'pdo_sqlite') {
            $this->connection->executeStatement('PRAGMA foreign_keys = ON');
            $this->connection->executeStatement('PRAGMA journal_mode = WAL');
        }

        $this->ensureSchema();
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    /**
     * Parses either Doctrine DBAL DB_URL or legacy PDO-style DB_DSN + DB_USER + DB_PASS.
     *
     * @return array<string, mixed>
     */
    private function buildConnectionParams(Config $config): array
    {
        $dbUrl = trim($config->get('DB_URL', ''));
        if ($dbUrl !== '') {
            $parser = new DsnParser([
                'mysql' => 'pdo_mysql',
                'mariadb' => 'pdo_mysql',
                'mysqli' => 'mysqli',
                'sqlite' => 'pdo_sqlite',
                'sqlite3' => 'pdo_sqlite',
                'pgsql' => 'pdo_pgsql',
                'postgres' => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
            ]);
            $params = $parser->parse($dbUrl);
            if (($params['driver'] ?? '') === 'pdo_sqlite' && isset($params['path']) && is_string($params['path'])) {
                $params['path'] = $this->prepareSqlitePath($config, $params['path']);
            }
            return $params;
        }

        $dsn = trim($config->get('DB_DSN', 'sqlite:storage/psvcal.sqlite'));
        $user = $config->get('DB_USER', '');
        $pass = $config->get('DB_PASS', '');

        if (str_starts_with($dsn, 'sqlite:')) {
            $path = substr($dsn, 7);
            if ($path === ':memory:' || $path === '') {
                return [
                    'driver' => 'pdo_sqlite',
                    'memory' => true,
                ];
            }

            return [
                'driver' => 'pdo_sqlite',
                'path' => $this->prepareSqlitePath($config, $path),
            ];
        }

        if (str_starts_with($dsn, 'mysql:') || str_starts_with($dsn, 'mariadb:')) {
            $colonPos = strpos($dsn, ':');
            $kv = $this->parsePdoDsnAttributes($colonPos !== false ? substr($dsn, $colonPos + 1) : '');

            $params = [
                'driver' => 'pdo_mysql',
                'user' => $user,
                'password' => $pass,
                'charset' => $kv['charset'] ?? 'utf8mb4',
            ];
            if (isset($kv['host'])) {
                $params['host'] = $kv['host'];
            }
            if (isset($kv['port']) && is_numeric($kv['port'])) {
                $params['port'] = (int) $kv['port'];
            }
            if (isset($kv['dbname'])) {
                $params['dbname'] = $kv['dbname'];
            }
            if (isset($kv['unix_socket'])) {
                $params['unix_socket'] = $kv['unix_socket'];
            }
            return $params;
        }

        if (str_starts_with($dsn, 'pgsql:')) {
            $kv = $this->parsePdoDsnAttributes(substr($dsn, 6));
            $params = [
                'driver' => 'pdo_pgsql',
                'user' => $user,
                'password' => $pass,
            ];
            if (isset($kv['host'])) {
                $params['host'] = $kv['host'];
            }
            if (isset($kv['port']) && is_numeric($kv['port'])) {
                $params['port'] = (int) $kv['port'];
            }
            if (isset($kv['dbname'])) {
                $params['dbname'] = $kv['dbname'];
            }
            return $params;
        }

        throw new RuntimeException('Unsupported DB_DSN scheme: ' . $dsn);
    }

    private function prepareSqlitePath(Config $config, string $path): string
    {
        $fullPath = $config->resolvePath($path);
        $dir = dirname($fullPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create SQLite directory: ' . $dir);
        }
        return $fullPath;
    }

    /**
     * @return array<string, string>
     */
    private function parsePdoDsnAttributes(string $raw): array
    {
        $out = [];
        foreach (explode(';', $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($part, 0, $eq)));
            $v = trim(substr($part, $eq + 1));
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * Builds the canonical cross-database Doctrine DBAL schema definition.
     */
    public static function buildSchema(): Schema
    {
        $schema = new Schema();

        $users = $schema->createTable('users');
        $users->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $users->addColumn('github_id', Types::STRING, ['length' => 64]);
        $users->addColumn('github_login', Types::STRING, ['length' => 128]);
        $users->addColumn('email', Types::STRING, ['length' => 255, 'notnull' => false]);
        $users->addColumn('display_name', Types::STRING, ['length' => 255, 'notnull' => false]);
        $users->addColumn('created_at', Types::STRING, ['length' => 32]);
        $users->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $users->setPrimaryKey(['id']);
        $users->addUniqueIndex(['github_id'], 'uniq_users_github_id');

        $upstreams = $schema->createTable('upstreams');
        $upstreams->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $upstreams->addColumn('user_id', Types::INTEGER);
        $upstreams->addColumn('type', Types::STRING, ['length' => 16]);
        $upstreams->addColumn('name', Types::STRING, ['length' => 255]);
        $upstreams->addColumn('url', Types::TEXT);
        $upstreams->addColumn('username', Types::STRING, ['length' => 255, 'notnull' => false]);
        $upstreams->addColumn('password_enc', Types::TEXT, ['notnull' => false]);
        $upstreams->addColumn('color_id', Types::STRING, ['length' => 8, 'default' => '1']);
        $upstreams->addColumn('background_color', Types::STRING, ['length' => 16, 'default' => '#4986e7']);
        $upstreams->addColumn('is_default', Types::INTEGER, ['default' => 0]);
        $upstreams->addColumn('enabled', Types::INTEGER, ['default' => 1]);
        $upstreams->addColumn('created_at', Types::STRING, ['length' => 32]);
        $upstreams->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $upstreams->setPrimaryKey(['id']);
        $upstreams->addIndex(['user_id'], 'idx_upstreams_user_id');

        $pairing = $schema->createTable('pairing_sessions');
        $pairing->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $pairing->addColumn('pairing_token', Types::STRING, ['length' => 64]);
        $pairing->addColumn('user_code', Types::STRING, ['length' => 16]);
        $pairing->addColumn('client_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $pairing->addColumn('redirect_uri', Types::TEXT, ['notnull' => false]);
        $pairing->addColumn('scope', Types::TEXT, ['notnull' => false]);
        $pairing->addColumn('state', Types::TEXT, ['notnull' => false]);
        $pairing->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'pending']);
        $pairing->addColumn('user_id', Types::INTEGER, ['notnull' => false]);
        $pairing->addColumn('auth_code', Types::STRING, ['length' => 128, 'notnull' => false]);
        $pairing->addColumn('expires_at', Types::STRING, ['length' => 32]);
        $pairing->addColumn('created_at', Types::STRING, ['length' => 32]);
        $pairing->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $pairing->setPrimaryKey(['id']);
        $pairing->addUniqueIndex(['pairing_token'], 'uniq_pairing_token');
        $pairing->addUniqueIndex(['auth_code'], 'uniq_pairing_auth_code');

        $tokens = $schema->createTable('oauth_tokens');
        $tokens->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $tokens->addColumn('user_id', Types::INTEGER);
        $tokens->addColumn('client_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $tokens->addColumn('access_token', Types::STRING, ['length' => 128]);
        $tokens->addColumn('refresh_token', Types::STRING, ['length' => 128]);
        $tokens->addColumn('scope', Types::TEXT, ['notnull' => false]);
        $tokens->addColumn('expires_at', Types::STRING, ['length' => 32]);
        $tokens->addColumn('revoked', Types::INTEGER, ['default' => 0]);
        $tokens->addColumn('created_at', Types::STRING, ['length' => 32]);
        $tokens->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $tokens->setPrimaryKey(['id']);
        $tokens->addUniqueIndex(['access_token'], 'uniq_oauth_access_token');
        $tokens->addUniqueIndex(['refresh_token'], 'uniq_oauth_refresh_token');
        $tokens->addIndex(['user_id'], 'idx_oauth_tokens_user_id');

        $cachedEvents = $schema->createTable('cached_events');
        $cachedEvents->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $cachedEvents->addColumn('upstream_id', Types::INTEGER);
        $cachedEvents->addColumn('resource_id', Types::STRING, ['length' => 191]);
        $cachedEvents->addColumn('google_event_id', Types::STRING, ['length' => 191]);
        $cachedEvents->addColumn('ical_uid', Types::STRING, ['length' => 255]);
        $cachedEvents->addColumn('caldav_href', Types::TEXT);
        $cachedEvents->addColumn('etag', Types::STRING, ['length' => 255, 'notnull' => false]);
        $cachedEvents->addColumn('raw_ics', Types::TEXT, ['length' => 16777215]);
        $cachedEvents->addColumn('dtstart_utc', Types::STRING, ['length' => 32, 'notnull' => false]);
        $cachedEvents->addColumn('dtend_utc', Types::STRING, ['length' => 32, 'notnull' => false]);
        $cachedEvents->addColumn('is_recurring', Types::INTEGER, ['default' => 0]);
        $cachedEvents->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $cachedEvents->setPrimaryKey(['id']);
        $cachedEvents->addUniqueIndex(['upstream_id', 'resource_id'], 'uniq_cached_events_up_res');
        $cachedEvents->addIndex(['upstream_id', 'google_event_id'], 'idx_cached_events_up_gid');
        $cachedEvents->addIndex(['upstream_id', 'ical_uid'], 'idx_cached_events_up_uid');

        $syncState = $schema->createTable('upstream_sync_state');
        $syncState->addColumn('upstream_id', Types::INTEGER);
        $syncState->addColumn('raw_ics', Types::TEXT, ['length' => 16777215, 'notnull' => false]);
        $syncState->addColumn('ctag', Types::STRING, ['length' => 255, 'notnull' => false]);
        $syncState->addColumn('etag', Types::STRING, ['length' => 255, 'notnull' => false]);
        $syncState->addColumn('last_modified', Types::STRING, ['length' => 255, 'notnull' => false]);
        $syncState->addColumn('content_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
        $syncState->addColumn('event_count', Types::INTEGER, ['default' => 0]);
        $syncState->addColumn('last_fetched_at', Types::STRING, ['length' => 32, 'notnull' => false]);
        $syncState->addColumn('last_status', Types::STRING, ['length' => 32, 'default' => 'pending']);
        $syncState->addColumn('last_error', Types::TEXT, ['notnull' => false]);
        $syncState->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $syncState->setPrimaryKey(['upstream_id']);

        return $schema;
    }

    /**
     * Automatically creates any missing tables across SQLite / MySQL / MariaDB / PostgreSQL,
     * and migrates legacy ics_cache rows into upstream_sync_state if newly initialized.
     */
    private function ensureSchema(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $platform = $this->connection->getDatabasePlatform();
        $schema = self::buildSchema();
        $createdSyncState = false;

        foreach ($schema->getTables() as $table) {
            if ($schemaManager->tablesExist([$table->getName()])) {
                continue;
            }
            foreach ($platform->getCreateTableSQL($table) as $sql) {
                $this->connection->executeStatement($sql);
            }
            if ($table->getName() === 'upstream_sync_state') {
                $createdSyncState = true;
            }
        }

        if ($createdSyncState && $schemaManager->tablesExist(['ics_cache'])) {
            $this->copyLegacyIcsCache();
        }
    }

    /**
     * Copies legacy ics_cache entries into upstream_sync_state without overwriting existing rows.
     */
    public function copyLegacyIcsCache(): int
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['ics_cache']) || !$schemaManager->tablesExist(['upstream_sync_state'])) {
            return 0;
        }

        $rows = $this->connection->createQueryBuilder()
            ->select('*')
            ->from('ics_cache')
            ->executeQuery()
            ->fetchAllAssociative();

        $migrated = 0;
        foreach ($rows as $row) {
            $uid = (int) $row['upstream_id'];
            $exists = $this->connection->createQueryBuilder()
                ->select('upstream_id')
                ->from('upstream_sync_state')
                ->where('upstream_id = :uid')
                ->setParameter('uid', $uid)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();

            if ($exists !== false) {
                continue;
            }

            $this->connection->insert('upstream_sync_state', [
                'upstream_id' => $uid,
                'raw_ics' => $row['raw_ics'] ?? null,
                'ctag' => null,
                'etag' => $row['etag'] ?? null,
                'last_modified' => $row['last_modified'] ?? null,
                'content_hash' => $row['content_hash'] ?? null,
                'event_count' => (int) ($row['event_count'] ?? 0),
                'last_fetched_at' => $row['last_fetched_at'] ?? null,
                'last_status' => (string) ($row['last_status'] ?? 'pending'),
                'last_error' => $row['last_error'] ?? null,
                'updated_at' => (string) ($row['updated_at'] ?? self::nowUtc()),
            ]);
            $migrated++;
        }

        return $migrated;
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
