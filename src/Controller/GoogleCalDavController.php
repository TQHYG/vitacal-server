<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use PsvCal\Config;
use PsvCal\Http\Request;
use PsvCal\Http\Response;
use PsvCal\Service\CalendarBridgeService;
use PsvCal\Support\UpstreamHttpLogger;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * Google CalDAV v2 protocol bridge (/caldav/v2/...) consumed by the PS Vita Calendar app.
 *
 * Bridges PROPFIND, REPORT (calendar-query / calendar-multiget / sync-collection),
 * OPTIONS, GET, PUT, and DELETE onto the user's configured CalDAV & ICS upstreams.
 */
final class GoogleCalDavController
{
    private const DAV_HEADER = '1, 2, calendar-access, calendar-schedule, calendar-auto-schedule, calendar-proxy';
    private const ALLOW_HEADER = 'DELETE, GET, HEAD, OPTIONS, PROPFIND, PROPPATCH, PUT, REPORT';

    public function __construct(
        private Config $config,
        private Connection $db,
        private CalendarBridgeService $bridge,
        private ?UpstreamHttpLogger $upstreamLogger = null
    ) {
    }

    public function options(Request $request): Response
    {
        return new Response(200, '', [
            'Allow' => self::ALLOW_HEADER,
            'DAV' => self::DAV_HEADER,
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * PROPFIND /caldav/v2 or /caldav/v2/ — root discovery returning current-user-principal.
     */
    public function propfindRoot(Request $request): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $email = $this->resolveUserEmail($user);
        $encodedEmail = rawurlencode($email);
        $requested = $this->parseRequestedProps($request->rawBody());

        $props = [
            'resourcetype' => '<D:resourcetype><D:collection/></D:resourcetype>',
            'current-user-principal' => '<D:current-user-principal><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/user/</D:href></D:current-user-principal>',
            'principal-collection-set' => '<D:principal-collection-set><D:href>/caldav/v2/</D:href></D:principal-collection-set>',
            'displayname' => '<D:displayname>VitaCal CalDAV</D:displayname>',
        ];

        $responseXml = $this->renderPropfindResponse('/caldav/v2/', $props, $requested);
        return $this->multiStatus($responseXml);
    }

    /**
     * PROPFIND /caldav/v2/{calId}/user — principal resource returning calendar-home-set.
     *
     * @param array<string, string> $params
     */
    public function propfindPrincipal(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $email = $this->resolveUserEmail($user);
        $encodedEmail = rawurlencode($email);
        $displayName = (string) ($user['display_name'] ?: $user['github_login'] ?: $email);
        $requested = $this->parseRequestedProps($request->rawBody());

        $principalHref = '/caldav/v2/' . $encodedEmail . '/user/';
        $homeHref = '/caldav/v2/' . $encodedEmail . '/';

        $props = [
            'resourcetype' => '<D:resourcetype><D:principal/></D:resourcetype>',
            'displayname' => '<D:displayname>' . $this->x($displayName) . '</D:displayname>',
            'current-user-principal' => '<D:current-user-principal><D:href>' . $this->x($principalHref) . '</D:href></D:current-user-principal>',
            'principal-url' => '<D:principal-URL><D:href>' . $this->x($principalHref) . '</D:href></D:principal-URL>',
            'calendar-home-set' => '<caldav:calendar-home-set><D:href>' . $this->x($homeHref) . '</D:href></caldav:calendar-home-set>',
            'calendar-user-address-set' => '<caldav:calendar-user-address-set><D:href>mailto:' . $this->x($email) . '</D:href></caldav:calendar-user-address-set>',
            'schedule-inbox-url' => '<caldav:schedule-inbox-URL><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/inbox/</D:href></caldav:schedule-inbox-URL>',
            'schedule-outbox-url' => '<caldav:schedule-outbox-URL><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/outbox/</D:href></caldav:schedule-outbox-URL>',
            'supported-report-set' => $this->renderSupportedReportSet(),
        ];

        $responseXml = $this->renderPropfindResponse($principalHref, $props, $requested);
        return $this->multiStatus($responseXml);
    }

    /**
     * PROPFIND /caldav/v2/{calId} or /caldav/v2/{calId}/
     *
     * When {calId} is the user's email (or primary/default) with Depth: 1, enumerates all
     * calendar collections visible to the user (primary + any additional upstreams).
     *
     * @param array<string, string> $params
     */
    public function propfindCalendarHome(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $calId = trim($params['calId'] ?? '');
        $email = $this->resolveUserEmail($user);
        $depth = $this->parseDepth($request->header('depth', '1'));
        $requested = $this->parseRequestedProps($request->rawBody());

        $isHome = $this->isPrimaryCalendarId($calId, $email);
        if (!$isHome) {
            $single = $this->resolveCollection($user, $calId);
            if ($single === null) {
                return Response::davError(404);
            }

            $containerHref = '/caldav/v2/' . rawurlencode($single['cal_key']) . '/';
            $homeProps = $this->buildHomeContainerProps($email);
            $xml = $this->renderPropfindResponse($containerHref, $homeProps, $requested);

            if ($depth !== 0) {
                $xml .= $this->renderCalendarCollectionResponse($single, $email, $requested);
            }

            return $this->multiStatus($xml);
        }

        $encodedEmail = rawurlencode($email);
        $homeHref = '/caldav/v2/' . $encodedEmail . '/';
        $homeProps = $this->buildHomeContainerProps($email);

        $responsesXml = $this->renderPropfindResponse($homeHref, $homeProps, $requested);

        if ($depth !== 0) {
            $collections = $this->listUserCollections($user);
            foreach ($collections as $col) {
                $responsesXml .= $this->renderCalendarCollectionResponse($col, $email, $requested);
            }
        }

        return $this->multiStatus($responsesXml);
    }

    /**
     * PROPFIND /caldav/v2/{calId}/events or /caldav/v2/{calId}/events/
     *
     * Depth: 0 returns collection metadata (including cs:getctag).
     * Depth: 1 also lists all event resources with their hrefs and getetag.
     *
     * @param array<string, string> $params
     */
    public function propfindEvents(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null) {
            return Response::davError(404);
        }

        $email = $this->resolveUserEmail($user);
        $depth = $this->parseDepth($request->header('depth', '0'));
        $requested = $this->parseRequestedProps($request->rawBody());

        $responsesXml = $this->renderCalendarCollectionResponse($collection, $email, $requested);

        if ($depth !== 0 && is_array($collection['upstream'])) {
            $wantsData = $requested === null || in_array('calendar-data', $requested, true);
            try {
                $resources = $this->bridge->fetchCalDavResources($collection['upstream'], null, null, $wantsData);
            } catch (Throwable $e) {
                return $this->upstreamFailure('caldav.propfind_events', $e, $collection);
            }

            foreach ($resources as $res) {
                $eventHref = $collection['href'] . rawurlencode($res['resource_id']) . '.ics';
                $itemProps = $this->buildEventResourceProps($res, $wantsData);
                $responsesXml .= $this->renderPropfindResponse($eventHref, $itemProps, $requested);
            }
        }

        return $this->multiStatus($responsesXml);
    }

    /**
     * REPORT /caldav/v2/{calId}/events (and /caldav/v2/{calId})
     *
     * Supports RFC 4791 calendar-query, calendar-multiget, and RFC 6578 sync-collection.
     *
     * @param array<string, string> $params
     */
    public function reportEvents(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null) {
            return Response::davError(404);
        }

        $rawBody = $request->rawBody();
        $xml = $this->loadXml($rawBody);
        $reportType = $xml !== null ? strtolower($xml->getName()) : 'calendar-query';

        return match ($reportType) {
            'calendar-multiget' => $this->handleCalendarMultiget($collection, $xml),
            'sync-collection' => $this->handleSyncCollection($collection, $xml),
            default => $this->handleCalendarQuery($collection, $xml),
        };
    }

    /**
     * GET /caldav/v2/{calId}/events/{eventFile}
     *
     * @param array<string, string> $params
     */
    public function getEvent(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null || !is_array($collection['upstream'])) {
            return Response::davError(404);
        }

        $resourceId = $this->stripIcsSuffix(trim($params['eventFile'] ?? ''));
        if ($resourceId === '') {
            return Response::davError(404);
        }

        try {
            $resource = $this->bridge->getSingleCalDavResource($collection['upstream'], $resourceId);
        } catch (Throwable $e) {
            return $this->upstreamFailure('caldav.get_event', $e, $collection);
        }

        if ($resource === null) {
            return Response::davError(404);
        }

        return Response::ical($resource['ics'], 200, [
            'ETag' => CalendarBridgeService::toVitaNumericEtag($resource['etag'], $resource['ics']),
        ]);
    }

    /**
     * PUT /caldav/v2/{calId}/events/{eventFile}
     *
     * @param array<string, string> $params
     */
    public function putEvent(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null) {
            return Response::davError(404);
        }

        if (!is_array($collection['upstream']) || ($collection['upstream']['type'] ?? '') !== 'caldav') {
            return Response::davError(403, '<D:need-privileges/>');
        }

        $resourceId = $this->stripIcsSuffix(trim($params['eventFile'] ?? ''));
        $rawIcs = $request->rawBody();
        if ($resourceId === '' || trim($rawIcs) === '' || stripos($rawIcs, 'BEGIN:VCALENDAR') === false) {
            return Response::davError(400, '<caldav:valid-calendar-data/>');
        }

        $ifMatch = trim($request->header('if-match'));
        $ifMatchArg = ($ifMatch !== '' && $ifMatch !== '*') ? $ifMatch : null;

        try {
            $result = $this->bridge->putRawCalDavEvent($collection['upstream'], $resourceId, $rawIcs, $ifMatchArg);
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === 'READ_ONLY_UPSTREAM') {
                return Response::davError(403, '<D:need-privileges/>');
            }
            if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'HTTP 412')) {
                return Response::davError(412);
            }
            return $this->upstreamFailure('caldav.put_event', $e, $collection);
        }

        $headers = [
            'ETag' => CalendarBridgeService::toVitaNumericEtag($result['etag'], $result['resource_id']),
        ];
        if ($result['created']) {
            $headers['Location'] = $collection['href'] . rawurlencode($result['resource_id']) . '.ics';
            return new Response(201, '', $headers);
        }

        return Response::noContent($headers);
    }

    /**
     * DELETE /caldav/v2/{calId}/events/{eventFile}
     *
     * @param array<string, string> $params
     */
    public function deleteEvent(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null) {
            return Response::davError(404);
        }

        if (!is_array($collection['upstream']) || ($collection['upstream']['type'] ?? '') !== 'caldav') {
            return Response::davError(403, '<D:need-privileges/>');
        }

        $resourceId = $this->stripIcsSuffix(trim($params['eventFile'] ?? ''));
        if ($resourceId === '') {
            return Response::davError(404);
        }

        try {
            $this->bridge->deleteRawCalDavEvent($collection['upstream'], $resourceId);
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === 'READ_ONLY_UPSTREAM') {
                return Response::davError(403, '<D:need-privileges/>');
            }
            return $this->upstreamFailure('caldav.delete_event', $e, $collection);
        }

        return Response::noContent();
    }

    /**
     * PROPPATCH /caldav/v2/{calId}/events — gracefully acknowledge or deny property updates.
     *
     * @param array<string, string> $params
     */
    public function proppatchCalendar(Request $request, array $params): Response
    {
        $user = $this->authenticate($request);
        if ($user === null) {
            return $this->unauthorized();
        }

        $collection = $this->resolveCollection($user, trim($params['calId'] ?? ''));
        if ($collection === null) {
            return Response::davError(404);
        }

        $xml = '<D:response>'
            . '<D:href>' . $this->x($collection['href']) . '</D:href>'
            . '<D:propstat><D:prop/><D:status>HTTP/1.1 200 OK</D:status></D:propstat>'
            . '</D:response>';

        return $this->multiStatus($xml);
    }

    /**
     * @param array<string, mixed> $collection
     */
    private function handleCalendarQuery(array $collection, ?SimpleXMLElement $xml): Response
    {
        if (!is_array($collection['upstream'])) {
            return $this->multiStatus('');
        }

        $requested = $xml !== null ? $this->parseRequestedPropsFromXml($xml) : ['getetag'];
        $wantsData = $requested === null || in_array('calendar-data', $requested, true);
        [$timeMin, $timeMax] = $this->extractTimeRange($xml);

        try {
            $resources = $this->bridge->fetchCalDavResources(
                $collection['upstream'],
                $timeMin,
                $timeMax,
                $wantsData
            );
        } catch (Throwable $e) {
            return $this->upstreamFailure('caldav.report_query', $e, $collection);
        }

        $responsesXml = '';
        foreach ($resources as $res) {
            $eventHref = $collection['href'] . rawurlencode($res['resource_id']) . '.ics';
            $itemProps = $this->buildEventResourceProps($res, $wantsData);
            $responsesXml .= $this->renderPropfindResponse($eventHref, $itemProps, $requested);
        }

        return $this->multiStatus($responsesXml);
    }

    /**
     * @param array<string, mixed> $collection
     */
    private function handleCalendarMultiget(array $collection, ?SimpleXMLElement $xml): Response
    {
        if ($xml === null) {
            return Response::davError(400);
        }

        $requested = $this->parseRequestedPropsFromXml($xml);
        if ($requested === []) {
            $requested = ['getetag', 'calendar-data'];
        }
        $wantsData = $requested === null || in_array('calendar-data', $requested, true);

        $hrefNodes = $xml->xpath("//*[local-name()='href']");
        $requestedHrefs = [];
        $resourceIds = [];
        if (is_array($hrefNodes)) {
            foreach ($hrefNodes as $node) {
                $href = trim((string) $node);
                if ($href === '') {
                    continue;
                }
                $stem = $this->extractEventStemFromHref($href);
                if ($stem === '') {
                    continue;
                }
                $requestedHrefs[] = ['href' => $href, 'resource_id' => $stem];
                $resourceIds[$stem] = $stem;
            }
        }

        if ($requestedHrefs === [] || !is_array($collection['upstream'])) {
            $notFoundXml = '';
            foreach ($requestedHrefs as $req) {
                $notFoundXml .= '<D:response>'
                    . '<D:href>' . $this->x($req['href']) . '</D:href>'
                    . '<D:status>HTTP/1.1 404 Not Found</D:status>'
                    . '</D:response>';
            }
            return $this->multiStatus($notFoundXml);
        }

        try {
            $foundMap = $this->bridge->multigetCalDavResources($collection['upstream'], array_values($resourceIds));
        } catch (Throwable $e) {
            return $this->upstreamFailure('caldav.report_multiget', $e, $collection);
        }

        $responsesXml = '';
        foreach ($requestedHrefs as $req) {
            $res = $foundMap[$req['resource_id']] ?? null;
            if ($res === null) {
                $responsesXml .= '<D:response>'
                    . '<D:href>' . $this->x($req['href']) . '</D:href>'
                    . '<D:status>HTTP/1.1 404 Not Found</D:status>'
                    . '</D:response>';
                continue;
            }

            // Echo client-requested href verbatim so PS Vita edit multiget (literal '@') matches 1:1
            $echoHref = $req['href'] !== '' ? $req['href'] : ($collection['href'] . rawurlencode($res['resource_id']) . '.ics');
            $itemProps = $this->buildEventResourceProps($res, $wantsData);
            $responsesXml .= $this->renderPropfindResponse($echoHref, $itemProps, $requested);
        }

        return $this->multiStatus($responsesXml);
    }

    /**
     * @param array<string, mixed> $collection
     */
    private function handleSyncCollection(array $collection, ?SimpleXMLElement $xml): Response
    {
        $requested = $xml !== null ? $this->parseRequestedPropsFromXml($xml) : ['getetag'];
        $wantsData = $requested === null || in_array('calendar-data', $requested, true);
        $ctag = $this->resolveCollectionCtag($collection);
        $currentToken = $collection['href'] . 'sync/' . $ctag;

        $incomingToken = '';
        if ($xml !== null) {
            $tokenNodes = $xml->xpath("//*[local-name()='sync-token']");
            if (is_array($tokenNodes) && $tokenNodes !== []) {
                $incomingToken = trim((string) $tokenNodes[0]);
            }
        }

        $responsesXml = '';
        if (is_array($collection['upstream']) && $incomingToken !== $currentToken) {
            try {
                $resources = $this->bridge->fetchCalDavResources($collection['upstream'], null, null, $wantsData);
            } catch (Throwable $e) {
                return $this->upstreamFailure('caldav.sync_collection', $e, $collection);
            }

            foreach ($resources as $res) {
                $eventHref = $collection['href'] . rawurlencode($res['resource_id']) . '.ics';
                $itemProps = $this->buildEventResourceProps($res, $wantsData);
                $responsesXml .= $this->renderPropfindResponse($eventHref, $itemProps, $requested);
            }
        }

        $responsesXml .= '<D:sync-token>' . $this->x($currentToken) . '</D:sync-token>';
        return $this->multiStatus($responsesXml);
    }

    /**
     * Lists all CalDAV calendar collections for the authenticated user.
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    private function listUserCollections(array $user): array
    {
        $userId = (int) $user['id'];
        $email = $this->resolveUserEmail($user);
        $displayName = (string) ($user['display_name'] ?: $user['github_login'] ?: $email);
        $upstreams = $this->bridge->listUserUpstreams($userId);

        if ($upstreams === []) {
            return [[
                'cal_key' => $email,
                'href' => '/caldav/v2/' . rawurlencode($email) . '/events/',
                'display_name' => $displayName,
                'description' => 'VitaCal Default Calendar',
                'ctag' => '1',
                'color' => '#4986E7FF',
                'read_only' => true,
                'upstream' => null,
            ]];
        }

        $collections = [];
        foreach ($upstreams as $index => $up) {
            $calKey = $index === 0 ? $email : ('cal_' . (int) $up['id']);
            $name = (string) ($up['name'] ?: $calKey);
            $collections[] = [
                'cal_key' => $calKey,
                'href' => '/caldav/v2/' . rawurlencode($calKey) . '/events/',
                'display_name' => $name,
                'description' => $name,
                'ctag' => null,
                'color' => $this->normalizeAppleColor((string) ($up['background_color'] ?? '#4986e7')),
                'read_only' => ($up['type'] ?? 'ics') !== 'caldav',
                'upstream' => $up,
            ];
        }

        return $collections;
    }

    /**
     * Resolves a {calId} URL segment to a calendar collection descriptor.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private function resolveCollection(array $user, string $calId): ?array
    {
        if ($calId === '') {
            return null;
        }

        $userId = (int) $user['id'];
        $email = $this->resolveUserEmail($user);
        $displayName = (string) ($user['display_name'] ?: $user['github_login'] ?: $email);

        if ($this->isPrimaryCalendarId($calId, $email)) {
            $upstream = $this->bridge->resolveUpstream($userId, 'primary', $email);
            if ($upstream === null) {
                return [
                    'cal_key' => $email,
                    'href' => '/caldav/v2/' . rawurlencode($email) . '/events/',
                    'display_name' => $displayName,
                    'description' => 'VitaCal Default Calendar',
                    'ctag' => '1',
                    'color' => '#4986E7FF',
                    'read_only' => true,
                    'upstream' => null,
                ];
            }

            $name = (string) ($upstream['name'] ?: $displayName);
            return [
                'cal_key' => $email,
                'href' => '/caldav/v2/' . rawurlencode($email) . '/events/',
                'display_name' => $name,
                'description' => $name,
                'ctag' => null,
                'color' => $this->normalizeAppleColor((string) ($upstream['background_color'] ?? '#4986e7')),
                'read_only' => ($upstream['type'] ?? 'ics') !== 'caldav',
                'upstream' => $upstream,
            ];
        }

        $upstream = $this->bridge->resolveUpstream($userId, $calId, $email);
        if ($upstream === null) {
            return null;
        }

        $calKey = 'cal_' . (int) $upstream['id'];
        $name = (string) ($upstream['name'] ?: $calKey);
        return [
            'cal_key' => $calKey,
            'href' => '/caldav/v2/' . rawurlencode($calKey) . '/events/',
            'display_name' => $name,
            'description' => $name,
            'ctag' => null,
            'color' => $this->normalizeAppleColor((string) ($upstream['background_color'] ?? '#4986e7')),
            'read_only' => ($upstream['type'] ?? 'ics') !== 'caldav',
            'upstream' => $upstream,
        ];
    }

    /**
     * @param array<string, mixed> $col
     */
    private function resolveCollectionCtag(array $col): string
    {
        if (is_string($col['ctag'] ?? null) && $col['ctag'] !== '') {
            return $col['ctag'];
        }
        if (is_array($col['upstream'] ?? null)) {
            return $this->bridge->computeCollectionCtag($col['upstream']);
        }
        return '1';
    }

    /**
     * @return array<string, string>
     */
    private function buildHomeContainerProps(string $email): array
    {
        $encodedEmail = rawurlencode($email);
        return [
            'resourcetype' => '<D:resourcetype><D:collection/></D:resourcetype>',
            'current-user-principal' => '<D:current-user-principal><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/user/</D:href></D:current-user-principal>',
            'owner' => '<D:owner><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/user/</D:href></D:owner>',
            'calendar-home-set' => '<caldav:calendar-home-set><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/</D:href></caldav:calendar-home-set>',
        ];
    }

    /**
     * @param array<string, mixed>    $col
     * @param array<int, string>|null $requested
     */
    private function renderCalendarCollectionResponse(array $col, string $email, ?array $requested): string
    {
        $encodedEmail = rawurlencode($email);
        $needsCtag = $requested === null
            || in_array('getctag', $requested, true)
            || in_array('sync-token', $requested, true);
        $ctag = $needsCtag ? $this->resolveCollectionCtag($col) : '1';

        $privileges = $col['read_only']
            ? '<D:privilege><D:read/></D:privilege>'
            : '<D:privilege><D:read/></D:privilege><D:privilege><D:write/></D:privilege><D:privilege><D:write-content/></D:privilege><D:privilege><D:bind/></D:privilege><D:privilege><D:unbind/></D:privilege>';

        $props = [
            'resourcetype' => '<D:resourcetype><D:collection/><caldav:calendar/></D:resourcetype>',
            'displayname' => '<D:displayname>' . $this->x((string) $col['display_name']) . '</D:displayname>',
            'calendar-description' => '<caldav:calendar-description>' . $this->x((string) $col['description']) . '</caldav:calendar-description>',
            'getctag' => '<cs:getctag>' . $this->x($ctag) . '</cs:getctag>',
            'calendar-color' => '<ical:calendar-color>' . $this->x((string) $col['color']) . '</ical:calendar-color>',
            'getcontenttype' => '<D:getcontenttype>text/calendar; component=vevent</D:getcontenttype>',
            'supported-calendar-component-set' => '<caldav:supported-calendar-component-set><caldav:comp name="VEVENT"/></caldav:supported-calendar-component-set>',
            'supported-calendar-data' => '<caldav:supported-calendar-data><caldav:calendar-data content-type="text/calendar" version="2.0"/></caldav:supported-calendar-data>',
            'current-user-privilege-set' => '<D:current-user-privilege-set>' . $privileges . '</D:current-user-privilege-set>',
            'sync-token' => '<D:sync-token>' . $this->x((string) $col['href'] . 'sync/' . $ctag) . '</D:sync-token>',
            'owner' => '<D:owner><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/user/</D:href></D:owner>',
            'current-user-principal' => '<D:current-user-principal><D:href>/caldav/v2/' . $this->x($encodedEmail) . '/user/</D:href></D:current-user-principal>',
            'supported-report-set' => $this->renderSupportedReportSet(),
        ];

        return $this->renderPropfindResponse((string) $col['href'], $props, $requested);
    }

    /**
     * @param array{resource_id: string, uid: string, etag: string, ics: string} $res
     * @return array<string, string>
     */
    private function buildEventResourceProps(array $res, bool $includeData): array
    {
        $props = [
            'resourcetype' => '<D:resourcetype/>',
            'getetag' => '<D:getetag>' . $this->x(CalendarBridgeService::toVitaNumericEtag($res['etag'], $res['ics'])) . '</D:getetag>',
            'getcontenttype' => '<D:getcontenttype>text/calendar; charset=utf-8; component=VEVENT</D:getcontenttype>',
        ];

        if ($includeData) {
            // Normalize embedded iCalendar XML text to LF-only without trailing newline (XML 1.0 §2.11);
            // prevents PS Vita Calendar edit-merge parser from crashing on CRLF/trailing newlines.
            $xmlSafeIcs = trim(str_replace(["\r\n", "\r"], "\n", $res['ics']));
            $props['calendar-data'] = '<caldav:calendar-data>' . $this->x($xmlSafeIcs) . '</caldav:calendar-data>';
        }

        return $props;
    }

    /**
     * Renders a single <D:response> block splitting found (200) and missing (404) properties.
     *
     * @param array<string, string>   $availableProps map of lowercase local-name => serialized XML element
     * @param array<int, string>|null $requested      null means allprop
     */
    private function renderPropfindResponse(string $href, array $availableProps, ?array $requested): string
    {
        $foundXml = '';
        $missingXml = '';

        if ($requested === null) {
            foreach ($availableProps as $xmlElem) {
                $foundXml .= $xmlElem;
            }
        } else {
            foreach ($requested as $propName) {
                if (isset($availableProps[$propName])) {
                    $foundXml .= $availableProps[$propName];
                } else {
                    $missingXml .= $this->renderMissingPropTag($propName);
                }
            }
        }

        $out = '<D:response>';
        $out .= '<D:href>' . $this->x($href) . '</D:href>';

        if ($foundXml !== '') {
            $out .= '<D:propstat>';
            $out .= '<D:status>HTTP/1.1 200 OK</D:status>';
            $out .= '<D:prop>' . $foundXml . '</D:prop>';
            $out .= '</D:propstat>';
        }

        if ($missingXml !== '') {
            $out .= '<D:propstat>';
            $out .= '<D:status>HTTP/1.1 404 Not Found</D:status>';
            $out .= '<D:prop>' . $missingXml . '</D:prop>';
            $out .= '</D:propstat>';
        }

        $out .= '</D:response>';
        return $out;
    }

    private function renderMissingPropTag(string $localName): string
    {
        return match ($localName) {
            'calendar-description',
            'calendar-home-set',
            'calendar-user-address-set',
            'supported-calendar-component-set',
            'supported-calendar-data',
            'calendar-data',
            'schedule-inbox-url',
            'schedule-outbox-url' => '<caldav:' . $localName . '/>',
            'getctag' => '<cs:getctag/>',
            'calendar-color',
            'calendar-order' => '<ical:' . $localName . '/>',
            default => '<D:' . preg_replace('/[^A-Za-z0-9._-]/', '', $localName) . '/>',
        };
    }

    private function renderSupportedReportSet(): string
    {
        return '<D:supported-report-set>'
            . '<D:supported-report><D:report><caldav:calendar-query/></D:report></D:supported-report>'
            . '<D:supported-report><D:report><caldav:calendar-multiget/></D:report></D:supported-report>'
            . '<D:supported-report><D:report><D:sync-collection/></D:report></D:supported-report>'
            . '</D:supported-report-set>';
    }

    private function multiStatus(string $innerResponses): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<D:multistatus'
            . ' xmlns:D="DAV:"'
            . ' xmlns:caldav="urn:ietf:params:xml:ns:caldav"'
            . ' xmlns:cs="http://calendarserver.org/ns/"'
            . ' xmlns:ical="http://apple.com/ns/ical/">'
            . $innerResponses
            . '</D:multistatus>';

        return Response::xml($xml, 207, [
            'DAV' => self::DAV_HEADER,
        ]);
    }

    private function unauthorized(): Response
    {
        return Response::davError(401, '', [
            'WWW-Authenticate' => 'Bearer realm="VitaCal"',
        ]);
    }

    /**
     * Parses requested property local names from a PROPFIND/REPORT XML body.
     * Returns null for <allprop/> or empty body.
     *
     * @return array<int, string>|null
     */
    private function parseRequestedProps(string $rawBody): ?array
    {
        if (trim($rawBody) === '') {
            return null;
        }
        $xml = $this->loadXml($rawBody);
        if ($xml === null) {
            return null;
        }
        return $this->parseRequestedPropsFromXml($xml);
    }

    /**
     * @return array<int, string>|null
     */
    private function parseRequestedPropsFromXml(SimpleXMLElement $xml): ?array
    {
        $allProp = $xml->xpath(".//*[local-name()='allprop']");
        if (is_array($allProp) && $allProp !== []) {
            return null;
        }

        $propContainers = $xml->xpath(".//*[local-name()='prop']");
        if (!is_array($propContainers) || $propContainers === []) {
            return null;
        }

        $names = [];
        foreach ($propContainers as $propContainer) {
            $children = $propContainer->xpath('./*');
            if (!is_array($children)) {
                continue;
            }
            foreach ($children as $child) {
                $local = strtolower($child->getName());
                if ($local !== '' && !in_array($local, $names, true)) {
                    $names[] = $local;
                }
            }
        }

        return $names !== [] ? $names : null;
    }

    /**
     * Extracts optional <time-range start="..." end="..."/> from a calendar-query REPORT.
     *
     * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}
     */
    private function extractTimeRange(?SimpleXMLElement $xml): array
    {
        if ($xml === null) {
            return [null, null];
        }

        $nodes = $xml->xpath(".//*[local-name()='time-range']");
        if (!is_array($nodes) || $nodes === []) {
            return [null, null];
        }

        $attrs = $nodes[0]->attributes();
        if ($attrs === null) {
            return [null, null];
        }

        $startRaw = isset($attrs['start']) ? trim((string) $attrs['start']) : '';
        $endRaw = isset($attrs['end']) ? trim((string) $attrs['end']) : '';

        return [
            $this->parseCalDavDateTime($startRaw),
            $this->parseCalDavDateTime($endRaw),
        ];
    }

    private function parseCalDavDateTime(string $raw): ?DateTimeImmutable
    {
        if ($raw === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseDepth(string $rawDepth): int
    {
        $v = strtolower(trim($rawDepth));
        if ($v === '0') {
            return 0;
        }
        return 1;
    }

    private function loadXml(string $rawBody): ?SimpleXMLElement
    {
        if (trim($rawBody) === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($rawBody);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $xml instanceof SimpleXMLElement ? $xml : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function authenticate(Request $request): ?array
    {
        $token = $request->bearerToken();
        if ($token === null) {
            return null;
        }

        $row = $this->db->createQueryBuilder()
            ->select('t.expires_at', 'u.id', 'u.github_login', 'u.email', 'u.display_name')
            ->from('oauth_tokens', 't')
            ->innerJoin('t', 'users', 'u', 'u.id = t.user_id')
            ->where('t.access_token = :tok')
            ->andWhere('t.revoked = :revoked')
            ->setParameter('tok', $token)
            ->setParameter('revoked', 0)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($row)) {
            return null;
        }

        $expTs = strtotime((string) $row['expires_at']);
        if ($expTs !== false && $expTs < time()) {
            return null;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function resolveUserEmail(array $user): string
    {
        if (!empty($user['email'])) {
            return (string) $user['email'];
        }
        $appHost = parse_url($this->config->get('APP_URL', 'https://vitacal.tqhyg.net'), PHP_URL_HOST);
        $domain = is_string($appHost) && $appHost !== '' ? $appHost : 'vitacal.tqhyg.net';
        return (string) $user['github_login'] . '@users.' . $domain;
    }

    private function isPrimaryCalendarId(string $calId, string $email): bool
    {
        $lower = strtolower(trim($calId));
        return $lower === 'primary'
            || $lower === 'default'
            || strcasecmp(trim($calId), $email) === 0;
    }

    private function normalizeAppleColor(string $hex): string
    {
        $clean = strtoupper(trim($hex));
        if (preg_match('/^#[0-9A-F]{6}$/', $clean) === 1) {
            return $clean . 'FF';
        }
        if (preg_match('/^#[0-9A-F]{8}$/', $clean) === 1) {
            return $clean;
        }
        return '#4986E7FF';
    }

    private function extractEventStemFromHref(string $href): string
    {
        $path = parse_url($href, PHP_URL_PATH);
        $base = basename(is_string($path) && $path !== '' ? $path : $href);
        return $this->stripIcsSuffix(rawurldecode($base));
    }

    private function stripIcsSuffix(string $file): string
    {
        $trimmed = trim($file);
        if (str_ends_with(strtolower($trimmed), '.ics')) {
            $trimmed = substr($trimmed, 0, -4);
        }
        return $trimmed;
    }

    /**
     * @param array<string, mixed> $collection
     */
    private function upstreamFailure(string $operation, Throwable $e, array $collection): Response
    {
        $up = is_array($collection['upstream'] ?? null) ? $collection['upstream'] : null;
        $this->upstreamLogger?->logError($operation, $e, [
            'cal_key' => (string) ($collection['cal_key'] ?? ''),
            'upstream_id' => $up !== null ? (int) ($up['id'] ?? 0) : null,
            'upstream_type' => $up !== null ? (string) ($up['type'] ?? '') : null,
            'upstream_url' => $up !== null ? (string) ($up['url'] ?? '') : null,
        ]);

        $extraHeaders = [];
        if ($this->config->getBool('APP_DEBUG', false)) {
            $sanitized = preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? 'Upstream error';
            $extraHeaders['X-VitaCal-Upstream-Error'] = substr($sanitized, 0, 512);
        }

        return Response::davError(502, '', $extraHeaders);
    }

    private function x(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    }
}
