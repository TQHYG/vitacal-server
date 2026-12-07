<?php

declare(strict_types=1);

namespace PsvCal;

final class Config
{
    private string $baseDir;
    /** @var array<string, string> */
    private array $values = [];

    public function __construct(string $baseDir)
    {
        $this->baseDir = rtrim($baseDir, '/');
        $this->loadDotEnv($this->baseDir . '/.env');
    }

    private function loadDotEnv(string $envFile): void
    {
        if (!is_file($envFile) || !is_readable($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if ($key === '') {
                continue;
            }
            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            $this->values[$key] = $val;
        }
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }

    public function get(string $key, string $default = ''): string
    {
        $envVal = getenv($key);
        if ($envVal !== false) {
            return (string) $envVal;
        }
        return $this->values[$key] ?? $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $val = strtolower(trim($this->get($key, $default ? 'true' : 'false')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->get($key, (string) $default);
        return is_numeric($val) ? (int) $val : $default;
    }

    public function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        return $this->baseDir . '/' . ltrim($path, '/');
    }
}
