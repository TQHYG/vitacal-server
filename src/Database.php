<?php

declare(strict_types=1);

namespace PsvCal;

use PDO;
use RuntimeException;

final class Database
{
    private PDO $pdo;

    public function __construct(Config $config)
    {
        $dsn = $config->get('DB_DSN', 'sqlite:storage/psvcal.sqlite');
        $user = $config->get('DB_USER', '');
        $pass = $config->get('DB_PASS', '');

        $isSqlite = str_starts_with($dsn, 'sqlite:');
        if ($isSqlite) {
            $path = substr($dsn, 7);
            if ($path !== ':memory:') {
                $fullPath = $config->resolvePath($path);
                $dir = dirname($fullPath);
                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException('Failed to create SQLite directory: ' . $dir);
                }
                $dsn = 'sqlite:' . $fullPath;
            }
        }

        $this->pdo = new PDO(
            $dsn,
            $isSqlite ? null : $user,
            $isSqlite ? null : $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        if ($isSqlite) {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->ensureSchema($config->resolvePath('database/schema.sql'));
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function ensureSchema(string $schemaFile): void
    {
        if (!is_file($schemaFile)) {
            return;
        }
        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            return;
        }
        $this->pdo->exec($sql);
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
