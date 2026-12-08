<?php

declare(strict_types=1);

namespace PsvCal\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private int $status = 200,
        private string $body = '',
        private array $headers = []
    ) {
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $extraHeaders
     */
    public static function json(array $data, int $status = 200, array $extraHeaders = []): self
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $headers = array_merge([
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);

        return new self($status, $json === false ? '{}' : $json, $headers);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function html(string $html, int $status = 200, array $extraHeaders = []): self
    {
        $headers = array_merge([
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ], $extraHeaders);

        return new self($status, $html, $headers);
    }

    public static function binary(string $data, string $contentType, int $status = 200): self
    {
        return new self($status, $data, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function redirect(string $location, int $status = 302, string $fallbackHtml = ''): self
    {
        return new self($status, $fallbackHtml, [
            'Location' => $location,
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function xml(string $xml, int $status = 200, array $extraHeaders = []): self
    {
        $headers = array_merge([
            'Content-Type' => 'text/xml; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);

        return new self($status, $xml, $headers);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function ical(string $ics, int $status = 200, array $extraHeaders = []): self
    {
        $headers = array_merge([
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);

        return new self($status, $ics, $headers);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function davError(int $status, string $innerXml = '', array $extraHeaders = []): self
    {
        $body = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<D:error xmlns:D="DAV:" xmlns:caldav="urn:ietf:params:xml:ns:caldav">'
            . $innerXml
            . '</D:error>';

        return self::xml($body, $status, $extraHeaders);
    }

    public static function noContent(array $extraHeaders = []): self
    {
        return new self(204, '', $extraHeaders);
    }

    public static function googleError(int $status, string $message, string $reason = 'invalid'): self
    {
        return self::json([
            'error' => [
                'errors' => [[
                    'domain' => 'global',
                    'reason' => $reason,
                    'message' => $message,
                ]],
                'code' => $status,
                'message' => $message,
            ],
        ], $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        http_response_code($this->status);
        $hasContentLength = false;
        foreach ($this->headers as $name => $value) {
            if (strcasecmp($name, 'Content-Length') === 0) {
                $hasContentLength = true;
            }
            header($name . ': ' . $value);
        }
        if (!$hasContentLength && $this->status !== 204 && $this->status !== 304) {
            header('Content-Length: ' . strlen($this->body));
        }
        echo $this->body;
    }
}
