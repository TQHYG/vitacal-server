<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * WebDAV / CalDAV (PROPFIND, REPORT, PUT, DELETE) and ICS/Webcal HTTP client.
 */
final class CalDavClient
{
    private Client $http;

    public function __construct(?Client $client = null)
    {
        $this->http = $client ?? new Client([
            'timeout' => 20.0,
            'connect_timeout' => 10.0,
            'http_errors' => false,
            'headers' => [
                'User-Agent' => 'VitaCal/1.0 (+https://vitacal.tqhyg.net)',
            ],
        ]);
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

        try {
            $resp = $this->http->request('GET', $normalized, ['headers' => $headers]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Failed to fetch ICS feed: ' . $e->getMessage(), 0, $e);
        }

        $status = $resp->getStatusCode();
        if ($status >= 400) {
            throw new RuntimeException('ICS feed returned HTTP ' . $status);
        }

        $etag = trim($resp->getHeaderLine('ETag'));
        $lastModified = trim($resp->getHeaderLine('Last-Modified'));

        return [
            'status' => $status,
            'body' => (string) $resp->getBody(),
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
     * Executes a CalDAV REPORT calendar-query and returns raw ICS objects with href + etag.
     *
     * @return array<int, array{href: string, etag: string, ics: string}>
     */
    public function reportCalendarEvents(
        string $collectionUrl,
        ?string $username,
        ?string $password,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null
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

        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:prop>
    <d:getetag/>
    <c:calendar-data/>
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

        try {
            $resp = $this->http->request('REPORT', $collectionUrl, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('CalDAV REPORT failed: ' . $e->getMessage(), 0, $e);
        }

        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('CalDAV REPORT returned HTTP ' . $resp->getStatusCode());
        }

        return $this->parseMultiStatusCalendarData((string) $resp->getBody(), $collectionUrl);
    }

    /**
     * Creates or updates a VEVENT resource via CalDAV PUT.
     *
     * @return array{href: string, etag: string}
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

        try {
            $resp = $this->http->request('PUT', $resourceUrl, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('CalDAV PUT failed: ' . $e->getMessage(), 0, $e);
        }

        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('CalDAV PUT returned HTTP ' . $resp->getStatusCode());
        }

        return [
            'href' => $resourceUrl,
            'etag' => $resp->getHeaderLine('ETag'),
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

        try {
            $resp = $this->http->request('DELETE', $resourceUrl, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('CalDAV DELETE failed: ' . $e->getMessage(), 0, $e);
        }

        if ($resp->getStatusCode() >= 400 && $resp->getStatusCode() !== 404) {
            throw new RuntimeException('CalDAV DELETE returned HTTP ' . $resp->getStatusCode());
        }
    }

    /**
     * @return array<int, array{href: string, etag: string, ics: string}>
     */
    private function parseMultiStatusCalendarData(string $xmlString, string $baseUrl): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [];
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $xml->registerXPathNamespace('c', 'urn:ietf:params:xml:ns:caldav');

        $responses = $xml->xpath('//d:response');
        if (!is_array($responses)) {
            return [];
        }

        $items = [];
        foreach ($responses as $node) {
            $node->registerXPathNamespace('d', 'DAV:');
            $node->registerXPathNamespace('c', 'urn:ietf:params:xml:ns:caldav');

            $hrefNodes = $node->xpath('./d:href');
            $etagNodes = $node->xpath('.//d:getetag');
            $dataNodes = $node->xpath('.//c:calendar-data');

            if (!is_array($dataNodes) || $dataNodes === []) {
                continue;
            }

            $ics = trim((string) $dataNodes[0]);
            if ($ics === '') {
                continue;
            }

            $rawHref = is_array($hrefNodes) && $hrefNodes !== [] ? trim((string) $hrefNodes[0]) : '';
            $etag = is_array($etagNodes) && $etagNodes !== [] ? trim((string) $etagNodes[0]) : '';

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
