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
     * Discovers VEVENT-capable calendar collections starting from any CalDAV URL
     * (direct calendar URL, calendar-home URL, principal URL, DAV root like /remote.php/dav, or bare host).
     *
     * @return array<int, array{url: string, display_name: string, ctag: ?string, color: ?string, is_birthday: bool}>
     */
    public function discoverCalendarCollections(
        string $inputUrl,
        ?string $username,
        ?string $password
    ): array {
        return $this->discoverCalendarCollectionsDetailed($inputUrl, $username, $password)['collections'];
    }

    /**
     * Discovers VEVENT-capable calendar collections and returns explicit validation diagnostics
     * (authentication failures, network errors, invalid endpoints, or discovered collections).
     *
     * @return array{
     *     ok: bool,
     *     status: ?int,
     *     error: ?string,
     *     collections: array<int, array{url: string, display_name: string, ctag: ?string, color: ?string, is_birthday: bool}>
     * }
     */
    public function discoverCalendarCollectionsDetailed(
        string $inputUrl,
        ?string $username,
        ?string $password
    ): array {
        $probe = $this->probeDavEndpoint($inputUrl, $username, $password);

        if ($probe['status'] === 401 || $probe['status'] === 403) {
            return [
                'ok' => false,
                'status' => $probe['status'],
                'error' => $probe['error'] ?? ('认证失败（HTTP ' . $probe['status'] . '）：请检查 CalDAV 用户名或应用专用密码。'),
                'collections' => [],
            ];
        }

        if ($probe['status'] === null && $probe['error'] !== null) {
            return [
                'ok' => false,
                'status' => null,
                'error' => $probe['error'],
                'collections' => [],
            ];
        }

        if ($probe['is_calendar']) {
            $eff = $probe['effective_url'];
            if (!str_ends_with($eff, '/')) {
                $eff .= '/';
            }
            return [
                'ok' => true,
                'status' => $probe['status'] ?? 207,
                'error' => null,
                'collections' => [[
                    'url' => $eff,
                    'display_name' => $probe['display_name'] ?: rawurldecode(basename(rtrim((string) parse_url($eff, PHP_URL_PATH), '/'))),
                    'ctag' => $probe['ctag'],
                    'color' => $probe['color'],
                    'is_birthday' => $this->isBirthdayCollectionUrl($eff),
                ]],
            ];
        }

        $homeUrl = $probe['calendar_home_url'];
        $principalUrl = $probe['principal_url'];
        $lastStatus = $probe['status'];
        $lastError = $probe['error'];

        // RFC 6764 fallback to /.well-known/caldav if initial URL didn't advertise principal or home
        if ($homeUrl === null && $principalUrl === null) {
            $parts = parse_url($inputUrl);
            if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                $wellKnown = $origin . '/.well-known/caldav';
                if (rtrim($wellKnown, '/') !== rtrim($inputUrl, '/')) {
                    $wkProbe = $this->probeDavEndpoint($wellKnown, $username, $password);
                    if ($wkProbe['status'] === 401 || $wkProbe['status'] === 403) {
                        return [
                            'ok' => false,
                            'status' => $wkProbe['status'],
                            'error' => $wkProbe['error'] ?? ('认证失败（HTTP ' . $wkProbe['status'] . '）：请检查 CalDAV 用户名或应用专用密码。'),
                            'collections' => [],
                        ];
                    }
                    if ($wkProbe['is_calendar']) {
                        $eff = $wkProbe['effective_url'];
                        if (!str_ends_with($eff, '/')) {
                            $eff .= '/';
                        }
                        return [
                            'ok' => true,
                            'status' => $wkProbe['status'] ?? 207,
                            'error' => null,
                            'collections' => [[
                                'url' => $eff,
                                'display_name' => $wkProbe['display_name'] ?: 'Calendar',
                                'ctag' => $wkProbe['ctag'],
                                'color' => $wkProbe['color'],
                                'is_birthday' => $this->isBirthdayCollectionUrl($eff),
                            ]],
                        ];
                    }
                    $homeUrl = $wkProbe['calendar_home_url'];
                    $principalUrl = $wkProbe['principal_url'];
                    if ($wkProbe['status'] !== null && $lastStatus === null) {
                        $lastStatus = $wkProbe['status'];
                    }
                }
            }
        }

        // Step 2: Principal -> calendar-home-set
        if ($homeUrl === null && $principalUrl !== null) {
            $pProbe = $this->probeDavEndpoint($principalUrl, $username, $password);
            if ($pProbe['status'] === 401 || $pProbe['status'] === 403) {
                return [
                    'ok' => false,
                    'status' => $pProbe['status'],
                    'error' => $pProbe['error'] ?? ('认证失败（HTTP ' . $pProbe['status'] . '）：请检查 CalDAV 用户名或应用专用密码。'),
                    'collections' => [],
                ];
            }
            $homeUrl = $pProbe['calendar_home_url'];
            if ($pProbe['error'] !== null) {
                $lastStatus = $pProbe['status'];
                $lastError = $pProbe['error'];
            }
        }

        if ($homeUrl === null) {
            $msg = $lastError !== null
                ? $lastError
                : '未在该地址发现可用的 CalDAV 服务（未返回日历集合或 calendar-home-set），请确认 URL 是否为正确的 CalDAV 地址（例如 Nextcloud 的 /remote.php/dav）。';
            return [
                'ok' => false,
                'status' => $lastStatus,
                'error' => $msg,
                'collections' => [],
            ];
        }

        // Step 3: Enumerate calendar collections under calendar-home-set (Depth: 1)
        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/" xmlns:ical="http://apple.com/ns/ical/">
  <d:prop>
    <d:resourcetype/>
    <d:displayname/>
    <c:supported-calendar-component-set/>
    <cs:getctag/>
    <ical:calendar-color/>
  </d:prop>
</d:propfind>
XML;

        $options = [
            'headers' => [
                'Depth' => '1',
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'body' => $xmlBody,
            'timeout' => 12.0,
            'connect_timeout' => 6.0,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        try {
            [$resp, $body] = $this->sendRequest('caldav.discover_home', 'PROPFIND', $homeUrl, $options, 'CalDAV home discovery failed');
        } catch (RuntimeException $e) {
            return [
                'ok' => false,
                'status' => null,
                'error' => '枚举 CalDAV 日历列表失败：' . $e->getMessage(),
                'collections' => [],
            ];
        }

        $status = $resp->getStatusCode();
        if ($status === 401 || $status === 403) {
            return [
                'ok' => false,
                'status' => $status,
                'error' => '认证失败（HTTP ' . $status . '）：请检查 CalDAV 用户名或应用专用密码。',
                'collections' => [],
            ];
        }
        if ($status >= 400) {
            return [
                'ok' => false,
                'status' => $status,
                'error' => '读取 CalDAV 日历目录失败（HTTP ' . $status . '）。',
                'collections' => [],
            ];
        }

        $effectiveHome = $this->effectiveUrl($homeUrl, $resp);
        $xml = $this->loadXml($body);
        if ($xml === null) {
            return [
                'ok' => false,
                'status' => $status,
                'error' => '服务器返回的 CalDAV 响应不是有效的 XML，请检查 URL 是否指向 CalDAV 接口。',
                'collections' => [],
            ];
        }

        $responses = $xml->xpath("//*[local-name()='response']");
        if (!is_array($responses)) {
            return [
                'ok' => false,
                'status' => $status,
                'error' => '连接成功，但服务器未返回任何日历项。',
                'collections' => [],
            ];
        }

        $found = [];
        foreach ($responses as $node) {
            $hrefNodes = $node->xpath("./*[local-name()='href']");
            $rawHref = is_array($hrefNodes) && $hrefNodes !== [] ? trim((string) $hrefNodes[0]) : '';
            if ($rawHref === '') {
                continue;
            }

            $okProps = $this->extractOkPropNodes($node);
            if ($okProps === []) {
                continue;
            }

            $isCalendar = false;
            $isScheduleBox = false;
            $hasCompSet = false;
            $supportsVevent = false;
            $displayName = '';
            $ctag = null;
            $color = null;

            foreach ($okProps as $propContainer) {
                $rtCal = $propContainer->xpath("./*[local-name()='resourcetype']/*[local-name()='calendar']");
                if (is_array($rtCal) && $rtCal !== []) {
                    $isCalendar = true;
                }
                $rtBox = $propContainer->xpath("./*[local-name()='resourcetype']/*[local-name()='schedule-inbox' or local-name()='schedule-outbox']");
                if (is_array($rtBox) && $rtBox !== []) {
                    $isScheduleBox = true;
                }

                $compSet = $propContainer->xpath("./*[local-name()='supported-calendar-component-set']/*[local-name()='comp']");
                if (is_array($compSet) && $compSet !== []) {
                    $hasCompSet = true;
                    foreach ($compSet as $comp) {
                        $attrs = $comp->attributes();
                        $nameAttr = $attrs !== null && isset($attrs['name']) ? strtoupper(trim((string) $attrs['name'])) : '';
                        if ($nameAttr === 'VEVENT') {
                            $supportsVevent = true;
                        }
                    }
                }

                $dn = $propContainer->xpath("./*[local-name()='displayname']");
                if (is_array($dn) && $dn !== [] && trim((string) $dn[0]) !== '') {
                    $displayName = trim((string) $dn[0]);
                }

                $ct = $propContainer->xpath("./*[local-name()='getctag']");
                if (is_array($ct) && $ct !== [] && trim((string) $ct[0]) !== '') {
                    $ctag = trim((string) $ct[0]);
                }

                $col = $propContainer->xpath("./*[local-name()='calendar-color']");
                if (is_array($col) && $col !== [] && trim((string) $col[0]) !== '') {
                    $color = trim((string) $col[0]);
                }
            }

            if (!$isCalendar || $isScheduleBox) {
                continue;
            }
            if ($hasCompSet && !$supportsVevent) {
                continue;
            }

            $resolvedUrl = $this->resolveHref($effectiveHome, $rawHref);
            if (!str_ends_with($resolvedUrl, '/')) {
                $resolvedUrl .= '/';
            }
            if ($displayName === '') {
                $displayName = rawurldecode(basename(rtrim((string) parse_url($resolvedUrl, PHP_URL_PATH), '/')));
            }

            $found[] = [
                'url' => $resolvedUrl,
                'display_name' => $displayName,
                'ctag' => $ctag,
                'color' => $color,
                'is_birthday' => $this->isBirthdayCollectionUrl($resolvedUrl),
            ];
        }

        // Prioritize non-birthday calendars, and personal/default calendar slugs first
        usort($found, static function (array $a, array $b): int {
            $score = static function (array $item): int {
                if ($item['is_birthday']) {
                    return 100;
                }
                $slug = strtolower(basename(rtrim((string) parse_url($item['url'], PHP_URL_PATH), '/')));
                if (in_array($slug, ['personal', 'default', 'calendar', 'home'], true)) {
                    return 0;
                }
                return 10;
            };
            return $score($a) <=> $score($b);
        });

        if ($found === []) {
            return [
                'ok' => false,
                'status' => $status,
                'error' => '连接和认证成功，但该账号下未找到支持日程（VEVENT）的日历。',
                'collections' => [],
            ];
        }

        return [
            'ok' => true,
            'status' => $status,
            'error' => null,
            'collections' => $found,
        ];
    }

    /**
     * Resolves any CalDAV URL to its primary VEVENT calendar collection descriptor.
     *
     * @return array{url: string, display_name: string, ctag: ?string, color: ?string, is_birthday: bool}|null
     */
    public function resolvePrimaryCalendarUrl(
        string $inputUrl,
        ?string $username,
        ?string $password
    ): ?array {
        $collections = $this->discoverCalendarCollections($inputUrl, $username, $password);
        return $collections[0] ?? null;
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

        $xml = $this->loadXml($body);
        if ($xml === null) {
            return null;
        }

        $responses = $xml->xpath("//*[local-name()='response']");
        if (!is_array($responses)) {
            return null;
        }

        foreach ($responses as $respNode) {
            foreach ($this->extractOkPropNodes($respNode) as $propContainer) {
                $nodes = $propContainer->xpath("./*[local-name()='getctag']");
                if (is_array($nodes) && $nodes !== []) {
                    $ctag = trim((string) $nodes[0]);
                    if ($ctag !== '') {
                        return $ctag;
                    }
                }
            }
        }

        return null;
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
        $veventFilterXml = '<c:comp-filter name="VEVENT"/>';
        if ($timeMin !== null || $timeMax !== null) {
            $attrs = '';
            if ($timeMin !== null) {
                $attrs .= ' start="' . $timeMin->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z') . '"';
            }
            if ($timeMax !== null) {
                $attrs .= ' end="' . $timeMax->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z') . '"';
            }
            $veventFilterXml = "<c:comp-filter name=\"VEVENT\">\n        <c:time-range{$attrs}/>\n      </c:comp-filter>";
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
      {$veventFilterXml}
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

        return $this->parseMultiStatusCalendarData($body, $this->effectiveUrl($collectionUrl, $resp), $includeCalendarData);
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

        $etag = trim($resp->getHeaderLine('ETag'));
        if ($etag === '') {
            $etag = $this->fetchResourceEtag($resourceUrl, $username, $password) ?? '';
        }

        return [
            'href' => $resourceUrl,
            'etag' => $etag,
            'status' => $status,
        ];
    }

    /**
     * Fetches the real upstream ETag for a single CalDAV resource (HEAD first, then PROPFIND Depth: 0 fallback).
     * Used when a server (e.g. Nextcloud/SabreDAV) omits the ETag header on PUT 201 Created.
     */
    public function fetchResourceEtag(
        string $resourceUrl,
        ?string $username,
        ?string $password
    ): ?string {
        $baseOptions = [
            'timeout' => 8.0,
            'connect_timeout' => 5.0,
        ];
        if ($username !== null && $username !== '') {
            $baseOptions['auth'] = [$username, $password ?? ''];
        }

        // 1. Lightweight HEAD request
        try {
            [$headResp] = $this->sendRequest('caldav.head_etag', 'HEAD', $resourceUrl, $baseOptions, 'CalDAV HEAD ETag failed');
            if ($headResp->getStatusCode() >= 200 && $headResp->getStatusCode() < 300) {
                $etag = trim($headResp->getHeaderLine('ETag'));
                if ($etag !== '') {
                    return $etag;
                }
            }
        } catch (RuntimeException) {
            // Fall through to PROPFIND
        }

        // 2. Fallback: PROPFIND Depth: 0 requesting only <d:getetag/>
        $propfindOptions = $baseOptions;
        $propfindOptions['headers'] = [
            'Depth' => '0',
            'Content-Type' => 'application/xml; charset=utf-8',
        ];
        $propfindOptions['body'] = '<?xml version="1.0" encoding="utf-8" ?>'
            . '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>';

        try {
            [$pfResp, $pfBody] = $this->sendRequest('caldav.propfind_etag', 'PROPFIND', $resourceUrl, $propfindOptions, 'CalDAV PROPFIND ETag failed');
            if ($pfResp->getStatusCode() >= 200 && $pfResp->getStatusCode() < 300) {
                $xml = $this->loadXml($pfBody);
                if ($xml !== null) {
                    $responses = $xml->xpath("//*[local-name()='response']");
                    if (is_array($responses)) {
                        foreach ($responses as $respNode) {
                            foreach ($this->extractOkPropNodes($respNode) as $propContainer) {
                                $et = $propContainer->xpath("./*[local-name()='getetag']");
                                if (is_array($et) && $et !== [] && trim((string) $et[0]) !== '') {
                                    return trim((string) $et[0]);
                                }
                            }
                        }
                    }
                }
            }
        } catch (RuntimeException) {
            // Non-fatal; caller will fall back to hash ETag if needed
        }

        return null;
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

    /**
     * Probes a single DAV URL with PROPFIND Depth: 0 to detect calendar collection,
     * calendar-home-set, or current-user-principal.
     *
     * @return array{
     *     effective_url: string,
     *     is_calendar: bool,
     *     principal_url: ?string,
     *     calendar_home_url: ?string,
     *     display_name: string,
     *     ctag: ?string,
     *     color: ?string,
     *     status: ?int,
     *     error: ?string
     * }
     */
    private function probeDavEndpoint(string $url, ?string $username, ?string $password): array
    {
        $empty = [
            'effective_url' => $url,
            'is_calendar' => false,
            'principal_url' => null,
            'calendar_home_url' => null,
            'display_name' => '',
            'ctag' => null,
            'color' => null,
            'status' => null,
            'error' => null,
        ];

        $xmlBody = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/" xmlns:ical="http://apple.com/ns/ical/">
  <d:prop>
    <d:resourcetype/>
    <d:displayname/>
    <d:current-user-principal/>
    <c:calendar-home-set/>
    <cs:getctag/>
    <ical:calendar-color/>
  </d:prop>
</d:propfind>
XML;

        $options = [
            'headers' => [
                'Depth' => '0',
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'body' => $xmlBody,
            'timeout' => 10.0,
            'connect_timeout' => 6.0,
        ];
        if ($username !== null && $username !== '') {
            $options['auth'] = [$username, $password ?? ''];
        }

        try {
            [$resp, $body] = $this->sendRequest('caldav.discover_probe', 'PROPFIND', $url, $options, 'CalDAV probe failed');
        } catch (RuntimeException $e) {
            $empty['error'] = '无法连接 CalDAV 服务器：' . $e->getMessage();
            return $empty;
        }

        $status = $resp->getStatusCode();
        $empty['status'] = $status;
        if ($status >= 400) {
            $empty['error'] = ($status === 401 || $status === 403)
                ? '认证失败（HTTP ' . $status . '）：请检查 CalDAV 用户名或应用专用密码。'
                : 'CalDAV 服务器返回 HTTP ' . $status . '。';
            return $empty;
        }

        $effective = $this->effectiveUrl($url, $resp);
        $result = $empty;
        $result['effective_url'] = $effective;

        $xml = $this->loadXml($body);
        if ($xml === null) {
            return $result;
        }

        $responses = $xml->xpath("//*[local-name()='response']");
        if (!is_array($responses)) {
            return $result;
        }

        foreach ($responses as $respNode) {
            foreach ($this->extractOkPropNodes($respNode) as $propContainer) {
                $rtCal = $propContainer->xpath("./*[local-name()='resourcetype']/*[local-name()='calendar']");
                if (is_array($rtCal) && $rtCal !== []) {
                    $result['is_calendar'] = true;
                }

                $dn = $propContainer->xpath("./*[local-name()='displayname']");
                if (is_array($dn) && $dn !== [] && trim((string) $dn[0]) !== '') {
                    $result['display_name'] = trim((string) $dn[0]);
                }

                $ct = $propContainer->xpath("./*[local-name()='getctag']");
                if (is_array($ct) && $ct !== [] && trim((string) $ct[0]) !== '') {
                    $result['ctag'] = trim((string) $ct[0]);
                }

                $col = $propContainer->xpath("./*[local-name()='calendar-color']");
                if (is_array($col) && $col !== [] && trim((string) $col[0]) !== '') {
                    $result['color'] = trim((string) $col[0]);
                }

                $cup = $propContainer->xpath("./*[local-name()='current-user-principal']/*[local-name()='href']");
                if (is_array($cup) && $cup !== [] && trim((string) $cup[0]) !== '') {
                    $result['principal_url'] = $this->resolveHref($effective, trim((string) $cup[0]));
                }

                $chs = $propContainer->xpath("./*[local-name()='calendar-home-set']/*[local-name()='href']");
                if (is_array($chs) && $chs !== [] && trim((string) $chs[0]) !== '') {
                    $result['calendar_home_url'] = $this->resolveHref($effective, trim((string) $chs[0]));
                }
            }
        }

        return $result;
    }

    /**
     * Returns only <prop> containers inside <propstat> blocks whose <status> is HTTP 2xx.
     *
     * @return array<int, \SimpleXMLElement>
     */
    private function extractOkPropNodes(\SimpleXMLElement $responseNode): array
    {
        $propstats = $responseNode->xpath("./*[local-name()='propstat']");
        if (!is_array($propstats)) {
            return [];
        }

        $okProps = [];
        foreach ($propstats as $ps) {
            $statusNodes = $ps->xpath("./*[local-name()='status']");
            if (is_array($statusNodes) && $statusNodes !== []) {
                $statusLine = trim((string) $statusNodes[0]);
                if (preg_match('/\s2\d\d\b/', $statusLine) !== 1) {
                    continue;
                }
            }
            $propNodes = $ps->xpath("./*[local-name()='prop']");
            if (is_array($propNodes)) {
                foreach ($propNodes as $p) {
                    $okProps[] = $p;
                }
            }
        }

        return $okProps;
    }

    private function effectiveUrl(string $originalUrl, ResponseInterface $response): string
    {
        $hist = $response->getHeader('X-Guzzle-Redirect-History');
        if ($hist !== []) {
            $last = end($hist);
            if (is_string($last) && $last !== '') {
                return $last;
            }
        }
        return $originalUrl;
    }

    private function loadXml(string $xmlString): ?\SimpleXMLElement
    {
        if (trim($xmlString) === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $xml instanceof \SimpleXMLElement ? $xml : null;
    }

    private function isBirthdayCollectionUrl(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return str_contains($path, 'contact_birthdays') || str_contains($path, '/birthdays');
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
