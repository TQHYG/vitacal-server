<?php

declare(strict_types=1);

namespace PsvCal\Http;

final class Request
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $queryParams
     * @param array<string, mixed>  $postParams
     */
    public function __construct(
        private string $method,
        private string $scheme,
        private string $host,
        private string $rawUri,
        private string $path,
        private string $queryString,
        private array $headers,
        private array $queryParams,
        private array $postParams,
        private string $rawBody,
        private string $remoteAddr
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $headers = self::extractHeaders();

        // Support legacy Google API clients using X-HTTP-Method-Override
        $override = $headers['x-http-method-override'] ?? '';
        if ($method === 'POST' && $override !== '') {
            $method = strtoupper(trim($override));
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);

        $scheme = $isHttps ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $parsedPath = parse_url($rawUri, PHP_URL_PATH);
        $path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
        $queryString = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $rawBody = file_get_contents('php://input');
        $rawBody = is_string($rawBody) ? $rawBody : '';
        $remoteAddr = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');

        $postParams = $_POST;
        if ($postParams === [] && $rawBody !== '') {
            $contentType = strtolower($headers['content-type'] ?? '');
            $trimmedBody = ltrim($rawBody);
            $looksLikeJsonOrXml = $trimmedBody !== '' && in_array($trimmedBody[0], ['{', '[', '<'], true);
            if (
                str_contains($contentType, 'application/x-www-form-urlencoded')
                || ($contentType === '' && !$looksLikeJsonOrXml && str_contains($rawBody, '='))
            ) {
                parse_str($rawBody, $parsed);
                if (is_array($parsed)) {
                    $postParams = $parsed;
                }
            }
        }

        return new self(
            $method,
            $scheme,
            $host,
            $rawUri,
            $path,
            $queryString,
            $headers,
            $_GET,
            $postParams,
            $rawBody,
            $remoteAddr
        );
    }

    /**
     * @return array<string, string>
     */
    private static function extractHeaders(): array
    {
        $headers = [];
        if (function_exists('getallheaders')) {
            $raw = getallheaders();
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    $headers[strtolower((string) $k)] = (string) $v;
                }
            }
        }

        foreach ($_SERVER as $key => $val) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $val;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = (string) $val;
            }
        }

        return $headers;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function rawUri(): string
    {
        return $this->rawUri;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function queryString(): string
    {
        return $this->queryString;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name, string $default = ''): string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function queryParams(): array
    {
        return $this->queryParams;
    }

    public function query(string $key, string $default = ''): string
    {
        $val = $this->queryParams[$key] ?? null;
        return is_scalar($val) ? (string) $val : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function postParams(): array
    {
        return $this->postParams;
    }

    public function post(string $key, string $default = ''): string
    {
        $val = $this->postParams[$key] ?? null;
        return is_scalar($val) ? (string) $val : $default;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function jsonBody(): ?array
    {
        if ($this->rawBody === '') {
            return null;
        }
        $decoded = json_decode($this->rawBody, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function remoteAddr(): string
    {
        return $this->remoteAddr;
    }

    /**
     * Extracts OAuth access token from Authorization header (Bearer / OAuth) or query param.
     */
    public function bearerToken(): ?string
    {
        $auth = trim($this->header('authorization'));
        if ($auth !== '') {
            if (preg_match('/^(?:Bearer|OAuth)\s+(.+)$/i', $auth, $m) === 1) {
                return trim($m[1]);
            }
        }

        $queryToken = trim($this->query('access_token'));
        return $queryToken !== '' ? $queryToken : null;
    }
}
