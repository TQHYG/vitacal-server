<?php

declare(strict_types=1);

namespace PsvCal\Support;

use PsvCal\Http\Request;
use PsvCal\Http\Response;

/**
 * Full incoming HTTP traffic capture logger (JSONL) for PS Vita real-hardware debugging.
 */
final class RequestCaptureLogger
{
    private bool $enabled;
    private string $logPath;
    private string $requestId;

    public function __construct(bool $enabled, string $logPath)
    {
        $this->enabled = $enabled;
        $this->logPath = $logPath;
        $this->requestId = bin2hex(random_bytes(8));
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function logRequest(Request $request): void
    {
        if (!$this->enabled) {
            return;
        }

        $entry = [
            'type' => 'request',
            'request_id' => $this->requestId,
            'timestamp' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'remote_addr' => $request->remoteAddr(),
            'method' => $request->method(),
            'scheme' => $request->scheme(),
            'host' => $request->host(),
            'uri' => $request->rawUri(),
            'path' => $request->path(),
            'query_string' => $request->queryString(),
            'query' => $request->queryParams(),
            'headers' => $request->headers(),
            'body_raw' => $request->rawBody(),
            'post' => $request->postParams(),
        ];

        $this->appendJsonLine($entry);
    }

    public function logResponse(Response $response): void
    {
        if (!$this->enabled) {
            return;
        }

        $contentType = $response->headers()['Content-Type'] ?? '';
        $isBinary = str_starts_with($contentType, 'image/');

        $body = $response->body();
        $preview = $isBinary
            ? '<binary:' . strlen($body) . ' bytes>'
            : (function_exists('mb_strcut') ? mb_strcut($body, 0, 2048, 'UTF-8') : substr($body, 0, 2048));

        $entry = [
            'type' => 'response',
            'request_id' => $this->requestId,
            'timestamp' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'status' => $response->status(),
            'headers' => $response->headers(),
            'body_length' => strlen($body),
            'body_preview' => $preview,
        ];

        $this->appendJsonLine($entry);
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
