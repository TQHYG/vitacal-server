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

        $eventMap = $schema->createTable('event_map');
        $eventMap->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $eventMap->addColumn('upstream_id', Types::INTEGER);
        $eventMap->addColumn('google_event_id', Types::STRING, ['length' => 128]);
        $eventMap->addColumn('ical_uid', Types::STRING, ['length' => 255]);
        $eventMap->addColumn('caldav_href', Types::TEXT);
        $eventMap->addColumn('etag', Types::STRING, ['length' => 255, 'notnull' => false]);
        $eventMap->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $eventMap->setPrimaryKey(['id']);
        $eventMap->addUniqueIndex(['upstream_id', 'google_event_id'], 'uniq_event_map_up_gid');
        $eventMap->addIndex(['upstream_id', 'ical_uid'], 'idx_event_map_ical_uid');

        $icsCache = $schema->createTable('ics_cache');
        $icsCache->addColumn('upstream_id', Types::INTEGER);
        $icsCache->addColumn('raw_ics', Types::TEXT, ['length' => 16777215]);
        $icsCache->addColumn('etag', Types::STRING, ['length' => 255, 'notnull' => false]);
        $icsCache->addColumn('last_modified', Types::STRING, ['length' => 255, 'notnull' => false]);
        $icsCache->addColumn('content_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
        $icsCache->addColumn('event_count', Types::INTEGER, ['default' => 0]);
        $icsCache->addColumn('last_fetched_at', Types::STRING, ['length' => 32, 'notnull' => false]);
        $icsCache->addColumn('last_status', Types::STRING, ['length' => 32, 'default' => 'pending']);
        $icsCache->addColumn('last_error', Types::TEXT, ['notnull' => false]);
        $icsCache->addColumn('updated_at', Types::STRING, ['length' => 32]);
        $icsCache->setPrimaryKey(['upstream_id']);

        return $schema;
    }

    /**
     * Automatically creates any missing tables across SQLite / MySQL / MariaDB / PostgreSQL.
     */
    private function ensureSchema(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $platform = $this->connection->getDatabasePlatform();
        $schema = self::buildSchema();

        foreach ($schema->getTables() as $table) {
            if ($schemaManager->tablesExist([$table->getName()])) {
                continue;
            }
            foreach ($platform->getCreateTableSQL($table) as $sql) {
                $this->connection->executeStatement($sql);
            }
        }
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
