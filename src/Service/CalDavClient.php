<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use PsvCal\Support\UpstreamHttpLogger;
use RuntimeException;

/**
 * WebDAV / CalDAV (PROPFIND, REPORT, PUT, DELETE) and ICS/Webcal HTTP client.
 */
final class CalDavClient
{
    private Client $http;
    private ?UpstreamHttpLogger $logger;

    public function __construct(?Client $client = null, ?UpstreamHttpLogger $logger = null)
    {
        $this->http = $client ?? new Client([
            'timeout' => 20.0,
            'connect_timeout' => 10.0,
            'http_errors' => false,
            'allow_redirects' => [
                'max' => 5,
                'strict' => true,
                'track_redirects' => true,
            ],
            'headers' => [
                'User-Agent' => 'VitaCal/1.0 (+https://vitacal.tqhyg.net)',
            ],
        ]);
        $this->logger = $logger;
    }

    /**
     * Fetches a read-only ICS / Webcal feed over HTTPS with optional conditional headers.
     *
     * @return array{status: int, body: string, etag: ?string, last_modified: ?string}
     */
    public function fetchIcsFeedDetailed(
        string $url,
        ?string $ifNoneMatch = null,
        ?string $ifModifiedSince = null
    ): array {
        $normalized = preg_replace('#^webcals?://#i', 'https://', trim($url)) ?? $url;

        $headers = [
            'Accept' => 'text/calendar, text/plain;q=0.9, */*;q=0.8',
        ];
        if ($ifNoneMatch !== null && $ifNoneMatch !== '') {
            $headers['If-None-Match'] = $ifNoneMatch;
        }
        if ($ifModifiedSince !== null && $ifModifiedSince !== '') {
            $headers['If-Modified-Since'] = $ifModifiedSince;
        }

        [$resp, $body] = $this->sendRequest('ics.fetch', 'GET', $normalized, ['headers' => $headers], 'Failed to fetch ICS feed');

        $status = $resp->getStatusCode();
        if ($status >= 400) {
            throw new RuntimeException('ICS feed returned HTTP ' . $status);
        }

        $etag = trim($resp->getHeaderLine('ETag'));
        $lastModified = trim($resp->getHeaderLine('Last-Modified'));

        return [
            'status' => $status,
            'body' => $body,
            'etag' => $etag !== '' ? $etag : null,
            'last_modified' => $lastModified !== '' ? $lastModified : null,
        ];
    }

    /**
     * Fetches a read-only ICS / Webcal feed over HTTPS.
     */
    public function fetchIcsFeed(string $url): string
    {
        return $this->fetchIcsFeedDetailed($url)['body'];
    }

    /**
     * Fetches the upstream CalDAV collection's cs:getctag property via PROPFIND Depth: 0.
     */
    public function propfindCollectionCtag(
        string $collectionUrl,
        ?string $username,
        ?string $password
    ): ?string {
        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/">
  <d:prop>
    <cs:getctag/>
  </d:prop>
</d:propfind>
XML;

        $options = [
            'headers' => [
                'Depth' => '0',
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'body' => $xmlBody,
            'timeout' => 8.0,
            'connect_timeout' => 5.0,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        try {
            [$resp, $body] = $this->sendRequest('caldav.propfind_ctag', 'PROPFIND', $collectionUrl, $options, 'CalDAV PROPFIND failed');
        } catch (RuntimeException) {
            return null;
        }

        if ($resp->getStatusCode() >= 400) {
            return null;
        }

        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return null;
        }

        $nodes = $xml->xpath("//*[local-name()='getctag']");
        if (!is_array($nodes) || $nodes === []) {
            return null;
        }

        $ctag = trim((string) $nodes[0]);
        return $ctag !== '' ? $ctag : null;
    }

    /**
     * Executes a CalDAV REPORT calendar-query and returns raw ICS objects with href + etag.
     *
     * @return array<int, array{href: string, etag: string, ics: string}>
     */
    public function reportCalendarEvents(
        string $collectionUrl,
        ?string $username,
        ?string $password,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null,
        bool $includeCalendarData = true
    ): array {
        $timeRangeXml = '';
        if ($timeMin !== null || $timeMax !== null) {
            $attrs = '';
            if ($timeMin !== null) {
                $attrs .= ' start="' . $timeMin->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z') . '"';
            }
            if ($timeMax !== null) {
                $attrs .= ' end="' . $timeMax->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z') . '"';
            }
            $timeRangeXml = '<c:time-range' . $attrs . '/>';
        }

        $calDataProp = $includeCalendarData ? "\n    <c:calendar-data/>" : '';

        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:prop>
    <d:getetag/>{$calDataProp}
  </d:prop>
  <c:filter>
    <c:comp-filter name="VCALENDAR">
      <c:comp-filter name="VEVENT">
        {$timeRangeXml}
      </c:comp-filter>
    </c:comp-filter>
  </c:filter>
</c:calendar-query>
XML;

        $options = [
            'headers' => [
                'Depth' => '1',
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'body' => $xmlBody,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        [$resp, $body] = $this->sendRequest('caldav.report_query', 'REPORT', $collectionUrl, $options, 'CalDAV REPORT failed');

        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('CalDAV REPORT returned HTTP ' . $resp->getStatusCode());
        }

        return $this->parseMultiStatusCalendarData($body, $collectionUrl, $includeCalendarData);
    }

    /**
     * Executes a CalDAV REPORT calendar-multiget for a list of upstream resource hrefs.
     *
     * @param array<int, string> $hrefs
     * @return array<int, array{href: string, etag: string, ics: string}>
     */
    public function multigetCalendarEvents(
        string $collectionUrl,
        array $hrefs,
        ?string $username,
        ?string $password
    ): array {
        if ($hrefs === []) {
            return [];
        }

        $hrefXml = '';
        foreach ($hrefs as $href) {
            $pathOnly = parse_url($href, PHP_URL_PATH);
            $target = is_string($pathOnly) && $pathOnly !== '' ? $pathOnly : $href;
            $hrefXml .= '  <d:href>' . htmlspecialchars($target, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</d:href>\n";
        }

        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:prop>
    <d:getetag/>
    <c:calendar-data/>
  </d:prop>
{$hrefXml}</c:calendar-multiget>
XML;

        $options = [
            'headers' => [
                'Depth' => '1',
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'body' => $xmlBody,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        [$resp, $body] = $this->sendRequest('caldav.report_multiget', 'REPORT', $collectionUrl, $options, 'CalDAV multiget failed');

        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('CalDAV multiget returned HTTP ' . $resp->getStatusCode());
        }

        return $this->parseMultiStatusCalendarData($body, $collectionUrl, true);
    }

    /**
     * Fetches a single VEVENT resource via CalDAV GET.
     *
     * @return array{href: string, etag: string, ics: string}|null
     */
    public function getEvent(
        string $resourceUrl,
        ?string $username,
        ?string $password
    ): ?array {
        $options = [
            'headers' => [
                'Accept' => 'text/calendar, */*;q=0.8',
            ],
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        [$resp, $body] = $this->sendRequest('caldav.get', 'GET', $resourceUrl, $options, 'CalDAV GET failed');

        if ($resp->getStatusCode() === 404) {
            return null;
        }
        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('CalDAV GET returned HTTP ' . $resp->getStatusCode());
        }

        return [
            'href' => $resourceUrl,
            'etag' => trim($resp->getHeaderLine('ETag')),
            'ics' => $body,
        ];
    }

    /**
     * Creates or updates a VEVENT resource via CalDAV PUT.
     *
     * @return array{href: string, etag: string, status: int}
     */
    public function putEvent(
        string $resourceUrl,
        string $icsContent,
        ?string $username,
        ?string $password,
        ?string $ifMatchEtag = null
    ): array {
        $headers = [
            'Content-Type' => 'text/calendar; charset=utf-8',
        ];
        if ($ifMatchEtag !== null && $ifMatchEtag !== '') {
            $headers['If-Match'] = $ifMatchEtag;
        }

        $options = [
            'headers' => $headers,
            'body' => $icsContent,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        [$resp] = $this->sendRequest('caldav.put', 'PUT', $resourceUrl, $options, 'CalDAV PUT failed');

        $status = $resp->getStatusCode();
        if ($status >= 400) {
            throw new RuntimeException('CalDAV PUT returned HTTP ' . $status);
        }

        return [
            'href' => $resourceUrl,
            'etag' => trim($resp->getHeaderLine('ETag')),
            'status' => $status,
        ];
    }

    /**
     * Deletes a VEVENT resource via CalDAV DELETE.
     */
    public function deleteEvent(
        string $resourceUrl,
        ?string $username,
        ?string $password
    ): void {
        $options = [];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        [$resp] = $this->sendRequest('caldav.delete', 'DELETE', $resourceUrl, $options, 'CalDAV DELETE failed');

        if ($resp->getStatusCode() >= 400 && $resp->getStatusCode() !== 404) {
            throw new RuntimeException('CalDAV DELETE returned HTTP ' . $resp->getStatusCode());
        }
    }

    /**
     * Executes an upstream HTTP request via Guzzle and records full details when UpstreamHttpLogger is enabled.
     *
     * @param array<string, mixed> $options
     * @return array{0: ResponseInterface, 1: string}
     */
    private function sendRequest(
        string $operation,
        string $method,
        string $url,
        array $options,
        string $errorPrefix
    ): array {
        if (!isset($options['allow_redirects'])) {
            $options['allow_redirects'] = [
                'max' => 5,
                'strict' => true,
                'track_redirects' => true,
            ];
        }

        $startNs = hrtime(true);
        try {
            $resp = $this->http->request($method, $url, $options);
            $body = (string) $resp->getBody();
            $durationMs = (hrtime(true) - $startNs) / 1_000_000.0;

            $this->logger?->logExchange($operation, $method, $url, $options, $resp, null, $durationMs, $body);

            return [$resp, $body];
        } catch (GuzzleException $e) {
            $durationMs = (hrtime(true) - $startNs) / 1_000_000.0;
            $this->logger?->logExchange($operation, $method, $url, $options, null, $e, $durationMs, null);
            throw new RuntimeException($errorPrefix . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<int, array{href: string, etag: string, ics: string}>
     */
    private function parseMultiStatusCalendarData(
        string $xmlString,
        string $baseUrl,
        bool $requireCalendarData = true
    ): array {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [];
        }

        $responses = $xml->xpath("//*[local-name()='response']");
        if (!is_array($responses)) {
            return [];
        }

        $items = [];
        foreach ($responses as $node) {
            $hrefNodes = $node->xpath("./*[local-name()='href']");
            $etagNodes = $node->xpath(".//*[local-name()='getetag']");
            $dataNodes = $node->xpath(".//*[local-name()='calendar-data']");

            $rawHref = is_array($hrefNodes) && $hrefNodes !== [] ? trim((string) $hrefNodes[0]) : '';
            $etag = is_array($etagNodes) && $etagNodes !== [] ? trim((string) $etagNodes[0]) : '';
            $ics = is_array($dataNodes) && $dataNodes !== [] ? trim((string) $dataNodes[0]) : '';

            if ($requireCalendarData && $ics === '') {
                continue;
            }
            if (!$requireCalendarData && ($rawHref === '' || $etag === '')) {
                continue;
            }

            $items[] = [
                'href' => $this->resolveHref($baseUrl, $rawHref),
                'etag' => $etag,
                'ics' => $ics,
            ];
        }

        return $items;
    }

    private function resolveHref(string $baseUrl, string $href): string
    {
        if ($href === '') {
            return $baseUrl;
        }
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $href;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        return rtrim($baseUrl, '/') . '/' . ltrim($href, '/');
    }
}
