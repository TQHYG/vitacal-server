<?php

declare(strict_types=1);

namespace PsvCal\Support;

use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Toggleable JSONL debug logger recording PHP <-> Upstream (CalDAV / ICS) HTTP exchanges.
 * Controlled via UPSTREAM_LOG_ENABLED and UPSTREAM_LOG_PATH in .env.
 */
final class UpstreamHttpLogger
{
    private const MAX_BODY_BYTES = 65536;

    private bool $enabled;
    private string $logPath;
    private string $requestId;

    public function __construct(bool $enabled, string $logPath, ?string $requestId = null)
    {
        $this->enabled = $enabled;
        $this->logPath = $logPath;
        $this->requestId = ($requestId !== null && $requestId !== '')
            ? $requestId
            : bin2hex(random_bytes(8));
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Logs a completed upstream HTTP request/response exchange (including redirects & error responses).
     *
     * @param array<string, mixed> $options
     */
    public function logExchange(
        string $operation,
        string $method,
        string $url,
        array $options,
        ?ResponseInterface $response,
        ?Throwable $exception,
        float $durationMs,
        ?string $responseBody = null
    ): void {
        if (!$this->enabled) {
            return;
        }

        $reqHeaders = $this->sanitizeRequestHeaders($options['headers'] ?? []);
        $authMeta = $this->extractAuthMeta($options['auth'] ?? null);
        $reqBody = isset($options['body']) && is_string($options['body']) ? $options['body'] : '';

        $record = [
            'type' => 'upstream_http',
            'request_id' => $this->requestId,
            'timestamp' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'operation' => $operation,
            'duration_ms' => round($durationMs, 2),
            'request' => [
                'method' => strtoupper($method),
                'url' => $url,
                'headers' => $reqHeaders,
                'auth' => $authMeta,
                'body_length' => strlen($reqBody),
                'body' => $this->truncate($reqBody),
            ],
        ];

        if ($response !== null) {
            $bodyStr = $responseBody ?? (string) $response->getBody();
            $respHeaders = [];
            foreach ($response->getHeaders() as $name => $values) {
                $respHeaders[$name] = count($values) === 1 ? $values[0] : $values;
            }

            $redirects = [];
            $histUrls = $response->getHeader('X-Guzzle-Redirect-History');
            $histStatuses = $response->getHeader('X-Guzzle-Redirect-Status-History');
            foreach ($histUrls as $idx => $redirectUrl) {
                $redirects[] = [
                    'status' => isset($histStatuses[$idx]) ? (int) $histStatuses[$idx] : null,
                    'url' => $redirectUrl,
                ];
            }

            $record['response'] = [
                'status' => $response->getStatusCode(),
                'reason' => $response->getReasonPhrase(),
                'headers' => $respHeaders,
                'redirects' => $redirects,
                'body_length' => strlen($bodyStr),
                'body' => $this->truncate($bodyStr),
            ];
        } else {
            $record['response'] = null;
        }

        if ($exception !== null) {
            $record['error'] = [
                'class' => $exception::class,
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
            ];
        }

        $this->appendJsonLine($record);
    }

    /**
     * Logs a higher-level bridge/controller exception associated with an upstream call.
     *
     * @param array<string, mixed> $context
     */
    public function logError(string $operation, Throwable $exception, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->appendJsonLine([
            'type' => 'upstream_error',
            'request_id' => $this->requestId,
            'timestamp' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'operation' => $operation,
            'context' => $context,
            'error' => [
                'class' => $exception::class,
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
            ],
        ]);
    }

    /**
     * @param mixed $headers
     * @return array<string, string>
     */
    private function sanitizeRequestHeaders(mixed $headers): array
    {
        if (!is_array($headers)) {
            return [];
        }

        $clean = [];
        foreach ($headers as $name => $val) {
            $key = (string) $name;
            $strVal = is_array($val) ? implode(', ', $val) : (string) $val;
            if (in_array(strtolower($key), ['authorization', 'proxy-authorization', 'cookie'], true)) {
                $scheme = explode(' ', trim($strVal), 2)[0] ?? '';
                $clean[$key] = ($scheme !== '' ? ($scheme . ' ') : '') . '<redacted>';
            } else {
                $clean[$key] = $strVal;
            }
        }
        return $clean;
    }

    /**
     * @param mixed $auth
     * @return array<string, mixed>|null
     */
    private function extractAuthMeta(mixed $auth): ?array
    {
        if (!is_array($auth) || $auth === []) {
            return null;
        }

        $username = isset($auth[0]) ? (string) $auth[0] : '';
        $password = isset($auth[1]) ? (string) $auth[1] : '';
        $scheme = isset($auth[2]) ? (string) $auth[2] : 'basic';

        return [
            'scheme' => $scheme,
            'username' => $username,
            'has_password' => $password !== '',
            'password_length' => strlen($password),
        ];
    }

    private function truncate(string $value): string
    {
        if (strlen($value) <= self::MAX_BODY_BYTES) {
            return $value;
        }
        $cut = function_exists('mb_strcut')
            ? mb_strcut($value, 0, self::MAX_BODY_BYTES, 'UTF-8')
            : substr($value, 0, self::MAX_BODY_BYTES);
        return $cut . "\n...<truncated " . (strlen($value) - strlen($cut)) . ' bytes>';
    }

    /**
     * @param array<string, mixed> $record
     */
    private function appendJsonLine(array $record): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $line = json_encode(
            $record,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($line === false) {
            return;
        }

        @file_put_contents($this->logPath, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
