<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PsvCal\Database;
use PsvCal\Support\Crypto;
use RuntimeException;

/**
 * Routes Google Calendar API v3 operations to the user's configured CalDAV & ICS upstreams.
 */
final class CalendarBridgeService
{
    private IcsSyncService $icsSyncService;

    public function __construct(
        private Connection $db,
        private Crypto $crypto,
        private CalDavClient $calDavClient,
        private IcsConverter $icsConverter,
        ?IcsSyncService $icsSyncService = null
    ) {
        $this->icsSyncService = $icsSyncService ?? new IcsSyncService($db, $calDavClient);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserUpstreams(int $userId): array
    {
        return $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstreams')
            ->where('user_id = :uid')
            ->andWhere('enabled = :enabled')
            ->orderBy('is_default', 'DESC')
            ->addOrderBy('id', 'ASC')
            ->setParameter('uid', $userId)
            ->setParameter('enabled', 1)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Resolves a Google calendarId ("primary", "default", user email, or "cal_<id>") to an upstream row.
     *
     * @return array<string, mixed>|null
     */
    public function resolveUpstream(int $userId, string $calendarId, ?string $userEmail = null): ?array
    {
        $normalized = trim($calendarId);
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^cal_(\d+)$/', $normalized, $m) === 1) {
            $row = $this->db->createQueryBuilder()
                ->select('*')
                ->from('upstreams')
                ->where('user_id = :uid')
                ->andWhere('id = :id')
                ->andWhere('enabled = :enabled')
                ->setParameter('uid', $userId)
                ->setParameter('id', (int) $m[1])
                ->setParameter('enabled', 1)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            return is_array($row) ? $row : null;
        }

        $isPrimaryAlias = in_array(strtolower($normalized), ['primary', 'default'], true);
        if (!$isPrimaryAlias) {
            $resolvedEmail = $userEmail;
            if ($resolvedEmail === null) {
                $userRow = $this->db->createQueryBuilder()
                    ->select('email', 'github_login')
                    ->from('users')
                    ->where('id = :uid')
                    ->setParameter('uid', $userId)
                    ->setMaxResults(1)
                    ->executeQuery()
                    ->fetchAssociative();
                if (is_array($userRow)) {
                    $resolvedEmail = !empty($userRow['email']) ? (string) $userRow['email'] : null;
                }
            }
            if (
                $resolvedEmail !== null
                && $resolvedEmail !== ''
                && strcasecmp($normalized, $resolvedEmail) === 0
            ) {
                $isPrimaryAlias = true;
            }
        }

        if ($isPrimaryAlias) {
            // Prefer the user's default upstream (or first CalDAV, then first enabled upstream)
            $defaultRow = $this->db->createQueryBuilder()
                ->select('*')
                ->from('upstreams')
                ->where('user_id = :uid')
                ->andWhere('enabled = :enabled')
                ->andWhere('is_default = :is_default')
                ->orderBy('id', 'ASC')
                ->setParameter('uid', $userId)
                ->setParameter('enabled', 1)
                ->setParameter('is_default', 1)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if (is_array($defaultRow)) {
                return $defaultRow;
            }

            $caldavRow = $this->db->createQueryBuilder()
                ->select('*')
                ->from('upstreams')
                ->where('user_id = :uid')
                ->andWhere('enabled = :enabled')
                ->andWhere('type = :type')
                ->orderBy('id', 'ASC')
                ->setParameter('uid', $userId)
                ->setParameter('enabled', 1)
                ->setParameter('type', 'caldav')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if (is_array($caldavRow)) {
                return $caldavRow;
            }

            $fallback = $this->db->createQueryBuilder()
                ->select('*')
                ->from('upstreams')
                ->where('user_id = :uid')
                ->andWhere('enabled = :enabled')
                ->orderBy('is_default', 'DESC')
                ->addOrderBy('id', 'ASC')
                ->setParameter('uid', $userId)
                ->setParameter('enabled', 1)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            return is_array($fallback) ? $fallback : null;
        }

        return null;
    }

    /**
     * Converts an upstream DB row into a Google CalendarListEntry JSON object.
     *
     * @param array<string, mixed> $upstream
     * @return array<string, mixed>
     */
    public function formatCalendarListEntry(array $upstream): array
    {
        $id = 'cal_' . (int) $upstream['id'];
        $isReadOnly = ($upstream['type'] ?? 'ics') !== 'caldav';
        $isPrimary = ((int) ($upstream['is_default'] ?? 0)) === 1 && !$isReadOnly;

        return [
            'kind' => 'calendar#calendarListEntry',
            'etag' => '"' . sha1($id . '|' . (string) $upstream['updated_at']) . '"',
            'id' => $id,
            'summary' => (string) $upstream['name'],
            'timeZone' => 'UTC',
            'colorId' => (string) ($upstream['color_id'] ?? '1'),
            'backgroundColor' => (string) ($upstream['background_color'] ?? '#4986e7'),
            'foregroundColor' => '#ffffff',
            'selected' => true,
            'accessRole' => $isReadOnly ? 'reader' : 'owner',
            'primary' => $isPrimary,
            'defaultReminders' => [],
        ];
    }

    /**
     * Fetches events for a given upstream, storing CalDAV href mappings for later updates/deletes.
     *
     * @param array<string, mixed> $upstream
     * @return array<int, array<string, mixed>>
     */
    public function fetchEvents(
        array $upstream,
        bool $singleEvents = false,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null
    ): array {
        $calendarId = 'cal_' . (int) $upstream['id'];
        $type = (string) $upstream['type'];

        if ($type === 'ics') {
            $icsData = $this->icsSyncService->getOrFetchRawIcs($upstream);
            return $this->icsConverter->parseIcsToGoogleEvents(
                $icsData,
                $calendarId,
                $singleEvents,
                $timeMin,
                $timeMax
            );
        }

        $password = $this->decryptUpstreamPassword($upstream);
        $resources = $this->calDavClient->reportCalendarEvents(
            (string) $upstream['url'],
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password,
            $timeMin,
            $timeMax
        );

        $allEvents = [];
        foreach ($resources as $res) {
            $parsed = $this->icsConverter->parseIcsToGoogleEvents(
                $res['ics'],
                $calendarId,
                $singleEvents,
                $timeMin,
                $timeMax,
                $res['etag']
            );
            foreach ($parsed as $ev) {
                $this->upsertEventMap(
                    (int) $upstream['id'],
                    (string) $ev['id'],
                    (string) ($ev['iCalUID'] ?? $ev['id']),
                    $res['href'],
                    $res['etag']
                );
                $allEvents[] = $ev;
            }
        }

        return $allEvents;
    }

    /**
     * Creates a new event on a writable CalDAV upstream.
     *
     * @param array<string, mixed> $upstream
     * @param array<string, mixed> $googleEvent
     * @return array<string, mixed>
     */
    public function createEvent(array $upstream, array $googleEvent): array
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $built = $this->icsConverter->googleEventToIcs($googleEvent);
        $resourceUrl = rtrim((string) $upstream['url'], '/') . '/' . rawurlencode($built['uid']) . '.ics';
        $password = $this->decryptUpstreamPassword($upstream);

        $putResult = $this->calDavClient->putEvent(
            $resourceUrl,
            $built['ics'],
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password
        );

        $calendarId = 'cal_' . (int) $upstream['id'];
        $events = $this->icsConverter->parseIcsToGoogleEvents(
            $built['ics'],
            $calendarId,
            false,
            null,
            null,
            $putResult['etag']
        );

        $created = $events[0] ?? array_merge($googleEvent, [
            'kind' => 'calendar#event',
            'id' => IcsConverter::encodeEventId($built['uid']),
            'iCalUID' => $built['uid'],
            'etag' => $putResult['etag'] ?: '"' . sha1($built['uid']) . '"',
        ]);

        $this->upsertEventMap(
            (int) $upstream['id'],
            (string) $created['id'],
            $built['uid'],
            $putResult['href'],
            $putResult['etag']
        );

        return $created;
    }

    /**
     * Updates or patches an event on a writable CalDAV upstream.
     *
     * @param array<string, mixed> $upstream
     * @param array<string, mixed> $googleEvent
     * @return array<string, mixed>
     */
    public function updateEvent(array $upstream, string $eventId, array $googleEvent): array
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $map = $this->findEventMap((int) $upstream['id'], $eventId);
        $uid = $map['ical_uid'] ?? ($googleEvent['iCalUID'] ?? $eventId);
        $resourceUrl = $map['caldav_href']
            ?? (rtrim((string) $upstream['url'], '/') . '/' . rawurlencode((string) $uid) . '.ics');

        $built = $this->icsConverter->googleEventToIcs($googleEvent, (string) $uid);
        $password = $this->decryptUpstreamPassword($upstream);

        $putResult = $this->calDavClient->putEvent(
            $resourceUrl,
            $built['ics'],
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password
        );

        $calendarId = 'cal_' . (int) $upstream['id'];
        $events = $this->icsConverter->parseIcsToGoogleEvents(
            $built['ics'],
            $calendarId,
            false,
            null,
            null,
            $putResult['etag']
        );

        $updated = $events[0] ?? array_merge($googleEvent, [
            'kind' => 'calendar#event',
            'id' => $eventId,
            'iCalUID' => $built['uid'],
        ]);

        $this->upsertEventMap(
            (int) $upstream['id'],
            (string) $updated['id'],
            $built['uid'],
            $putResult['href'],
            $putResult['etag']
        );

        return $updated;
    }

    /**
     * Deletes an event on a writable CalDAV upstream.
     *
     * @param array<string, mixed> $upstream
     */
    public function deleteEvent(array $upstream, string $eventId): void
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $map = $this->findEventMap((int) $upstream['id'], $eventId);
        if ($map === null) {
            return;
        }

        $password = $this->decryptUpstreamPassword($upstream);
        $this->calDavClient->deleteEvent(
            (string) $map['caldav_href'],
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password
        );

        $this->db->delete('event_map', ['id' => (int) $map['id']]);
    }

    /**
     * Computes a CalDAV cs:getctag token for an upstream calendar collection.
     *
     * @param array<string, mixed> $upstream
     */
    public function computeCollectionCtag(array $upstream): string
    {
        $upstreamId = (int) $upstream['id'];
        $type = (string) ($upstream['type'] ?? 'ics');

        if ($type === 'caldav') {
            try {
                $password = $this->decryptUpstreamPassword($upstream);
                $remoteCtag = $this->calDavClient->propfindCollectionCtag(
                    (string) $upstream['url'],
                    isset($upstream['username']) ? (string) $upstream['username'] : null,
                    $password
                );
                if ($remoteCtag !== null && $remoteCtag !== '') {
                    return trim($remoteCtag, "\" \t\r\n");
                }
            } catch (\Throwable) {
                // Fall back to local timestamp-based ctag
            }

            $ts = strtotime((string) ($upstream['updated_at'] ?? ''));
            return (string) ($ts !== false && $ts > 0 ? $ts : time());
        }

        // ICS upstream: reflect cached feed content hash + timestamp
        $cache = $this->icsSyncService->getCache($upstreamId);
        if (is_array($cache) && !empty($cache['content_hash'])) {
            return (string) sprintf('%u', crc32((string) $cache['content_hash'] . '|' . (string) ($upstream['updated_at'] ?? '')));
        }

        $ts = strtotime((string) ($upstream['updated_at'] ?? ''));
        return (string) ($ts !== false && $ts > 0 ? $ts : time());
    }

    /**
     * Fetches CalDAV event resources (resource_id, uid, etag, optional raw ics) for a calendar collection.
     *
     * @param array<string, mixed> $upstream
     * @return array<int, array{resource_id: string, uid: string, etag: string, ics: string}>
     */
    public function fetchCalDavResources(
        array $upstream,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null,
        bool $includeCalendarData = true
    ): array {
        $type = (string) ($upstream['type'] ?? 'ics');

        if ($type === 'ics') {
            $rawIcs = $this->icsSyncService->getOrFetchRawIcs($upstream);
            $split = $this->icsConverter->splitIcsByUid($rawIcs, $timeMin, $timeMax);
            if (!$includeCalendarData) {
                foreach ($split as &$item) {
                    $item['ics'] = '';
                }
                unset($item);
            }
            return $split;
        }

        $password = $this->decryptUpstreamPassword($upstream);
        $rawItems = $this->calDavClient->reportCalendarEvents(
            (string) $upstream['url'],
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password,
            $timeMin,
            $timeMax,
            $includeCalendarData
        );

        $resources = [];
        $upstreamId = (int) $upstream['id'];
        foreach ($rawItems as $item) {
            $href = (string) ($item['href'] ?? '');
            $etag = $this->normalizeQuotedEtag((string) ($item['etag'] ?? ''), $href . '|' . ($item['ics'] ?? ''));
            $ics = (string) ($item['ics'] ?? '');

            $hrefStem = $this->extractResourceStemFromHref($href);
            $uid = $ics !== ''
                ? $this->icsConverter->extractPrimaryUid($ics, $hrefStem)
                : $hrefStem;
            $resourceId = IcsConverter::safeResourceId($hrefStem !== '' ? $hrefStem : $uid);

            if ($href !== '') {
                $this->upsertEventMap($upstreamId, $resourceId, $uid, $href, $etag);
            }

            $resources[] = [
                'resource_id' => $resourceId,
                'uid' => $uid,
                'etag' => $etag,
                'ics' => $includeCalendarData ? $ics : '',
            ];
        }

        return $resources;
    }

    /**
     * Fetches specific CalDAV resources by requested resource IDs (for REPORT calendar-multiget).
     *
     * @param array<string, mixed> $upstream
     * @param array<int, string>   $resourceIds
     * @return array<string, array{resource_id: string, uid: string, etag: string, ics: string}>
     */
    public function multigetCalDavResources(array $upstream, array $resourceIds): array
    {
        if ($resourceIds === []) {
            return [];
        }

        $type = (string) ($upstream['type'] ?? 'ics');
        if ($type === 'ics') {
            $all = $this->fetchCalDavResources($upstream, null, null, true);
            $byKey = [];
            foreach ($all as $res) {
                $byKey[$res['resource_id']] = $res;
                $byKey[$res['uid']] = $res;
            }

            $matched = [];
            foreach ($resourceIds as $reqId) {
                if (isset($byKey[$reqId])) {
                    $matched[$reqId] = $byKey[$reqId];
                }
            }
            return $matched;
        }

        $upstreamId = (int) $upstream['id'];
        $password = $this->decryptUpstreamPassword($upstream);
        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $collectionUrl = (string) $upstream['url'];

        $hrefToReqIds = [];
        $upstreamHrefs = [];
        foreach ($resourceIds as $reqId) {
            $map = $this->findEventMapByResourceOrUid($upstreamId, $reqId);
            $href = ($map !== null && !empty($map['caldav_href']))
                ? (string) $map['caldav_href']
                : (rtrim($collectionUrl, '/') . '/' . rawurlencode($reqId) . '.ics');
            $upstreamHrefs[$href] = $href;
            $hrefToReqIds[$this->normalizePathKey($href)][] = $reqId;
        }

        $fetched = [];
        try {
            $fetched = $this->calDavClient->multigetCalendarEvents(
                $collectionUrl,
                array_values($upstreamHrefs),
                $username,
                $password
            );
        } catch (\Throwable) {
            // Some minimal CalDAV servers reject multiget; fall back to full report
            $fetched = $this->calDavClient->reportCalendarEvents(
                $collectionUrl,
                $username,
                $password,
                null,
                null,
                true
            );
        }

        $matched = [];
        foreach ($fetched as $item) {
            $href = (string) ($item['href'] ?? '');
            $ics = (string) ($item['ics'] ?? '');
            if ($ics === '') {
                continue;
            }
            $etag = $this->normalizeQuotedEtag((string) ($item['etag'] ?? ''), $ics);
            $hrefStem = $this->extractResourceStemFromHref($href);
            $uid = $this->icsConverter->extractPrimaryUid($ics, $hrefStem);
            $resourceId = IcsConverter::safeResourceId($hrefStem !== '' ? $hrefStem : $uid);

            $record = [
                'resource_id' => $resourceId,
                'uid' => $uid,
                'etag' => $etag,
                'ics' => $ics,
            ];

            $pathKey = $this->normalizePathKey($href);
            if (isset($hrefToReqIds[$pathKey])) {
                foreach ($hrefToReqIds[$pathKey] as $reqId) {
                    $matched[$reqId] = $record;
                }
            }
            if (in_array($resourceId, $resourceIds, true)) {
                $matched[$resourceId] = $record;
            }
            if (in_array($uid, $resourceIds, true)) {
                $matched[$uid] = $record;
            }
        }

        return $matched;
    }

    /**
     * Fetches a single CalDAV resource by resource ID (for HTTP GET /caldav/v2/.../events/{file}).
     *
     * @param array<string, mixed> $upstream
     * @return array{resource_id: string, uid: string, etag: string, ics: string}|null
     */
    public function getSingleCalDavResource(array $upstream, string $resourceId): ?array
    {
        $type = (string) ($upstream['type'] ?? 'ics');
        if ($type === 'ics') {
            $found = $this->multigetCalDavResources($upstream, [$resourceId]);
            return $found[$resourceId] ?? null;
        }

        $upstreamId = (int) $upstream['id'];
        $map = $this->findEventMapByResourceOrUid($upstreamId, $resourceId);
        $resourceUrl = ($map !== null && !empty($map['caldav_href']))
            ? (string) $map['caldav_href']
            : (rtrim((string) $upstream['url'], '/') . '/' . rawurlencode($resourceId) . '.ics');

        $password = $this->decryptUpstreamPassword($upstream);
        $item = $this->calDavClient->getEvent(
            $resourceUrl,
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password
        );

        if ($item === null || trim($item['ics']) === '') {
            return null;
        }

        $uid = $this->icsConverter->extractPrimaryUid($item['ics'], $resourceId);
        $etag = $this->normalizeQuotedEtag($item['etag'], $item['ics']);

        return [
            'resource_id' => $resourceId,
            'uid' => $uid,
            'etag' => $etag,
            'ics' => $item['ics'],
        ];
    }

    /**
     * Creates or updates a raw iCalendar (.ics) event resource on a writable CalDAV upstream.
     *
     * @param array<string, mixed> $upstream
     * @return array{created: bool, etag: string, uid: string, resource_id: string}
     */
    public function putRawCalDavEvent(
        array $upstream,
        string $resourceId,
        string $rawIcs,
        ?string $ifMatch = null
    ): array {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $upstreamId = (int) $upstream['id'];
        $uid = $this->icsConverter->extractPrimaryUid($rawIcs, $resourceId);
        $map = $this->findEventMapByResourceOrUid($upstreamId, $resourceId, $uid);
        $existed = $map !== null;

        $resourceUrl = ($map !== null && !empty($map['caldav_href']))
            ? (string) $map['caldav_href']
            : (rtrim((string) $upstream['url'], '/') . '/' . rawurlencode($resourceId) . '.ics');

        $password = $this->decryptUpstreamPassword($upstream);
        $putResult = $this->calDavClient->putEvent(
            $resourceUrl,
            $rawIcs,
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password,
            $ifMatch
        );

        $etag = $this->normalizeQuotedEtag($putResult['etag'], $rawIcs);
        $this->upsertEventMap($upstreamId, $resourceId, $uid, $putResult['href'], $etag);
        $this->touchUpstreamUpdatedAt($upstreamId);

        return [
            'created' => !$existed || ($putResult['status'] ?? 200) === 201,
            'etag' => $etag,
            'uid' => $uid,
            'resource_id' => $resourceId,
        ];
    }

    /**
     * Deletes a CalDAV event resource on a writable CalDAV upstream.
     *
     * @param array<string, mixed> $upstream
     */
    public function deleteRawCalDavEvent(array $upstream, string $resourceId): void
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $upstreamId = (int) $upstream['id'];
        $map = $this->findEventMapByResourceOrUid($upstreamId, $resourceId);
        $resourceUrl = ($map !== null && !empty($map['caldav_href']))
            ? (string) $map['caldav_href']
            : (rtrim((string) $upstream['url'], '/') . '/' . rawurlencode($resourceId) . '.ics');

        $password = $this->decryptUpstreamPassword($upstream);
        $this->calDavClient->deleteEvent(
            $resourceUrl,
            isset($upstream['username']) ? (string) $upstream['username'] : null,
            $password
        );

        if ($map !== null) {
            $this->db->delete('event_map', ['id' => (int) $map['id']]);
        }
        $this->touchUpstreamUpdatedAt($upstreamId);
    }

    private function touchUpstreamUpdatedAt(int $upstreamId): void
    {
        $this->db->update('upstreams', ['updated_at' => Database::nowUtc()], ['id' => $upstreamId]);
    }

    private function normalizeQuotedEtag(string $etag, string $fallbackSeed): string
    {
        $trimmed = trim($etag);
        if ($trimmed === '') {
            return '"' . sha1($fallbackSeed) . '"';
        }
        if (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"')) {
            return $trimmed;
        }
        if (str_starts_with($trimmed, 'W/"') && str_ends_with($trimmed, '"')) {
            return $trimmed;
        }
        return '"' . trim($trimmed, '"') . '"';
    }

    private function extractResourceStemFromHref(string $href): string
    {
        $path = parse_url($href, PHP_URL_PATH);
        $base = basename(is_string($path) && $path !== '' ? $path : $href);
        $decoded = rawurldecode($base);
        if (str_ends_with(strtolower($decoded), '.ics')) {
            $decoded = substr($decoded, 0, -4);
        }
        return trim($decoded);
    }

    private function normalizePathKey(string $href): string
    {
        $path = parse_url($href, PHP_URL_PATH);
        $raw = is_string($path) && $path !== '' ? $path : $href;
        return rtrim(rawurldecode($raw), '/');
    }

    /**
     * @param array<string, mixed> $upstream
     */
    private function decryptUpstreamPassword(array $upstream): ?string
    {
        $enc = $upstream['password_enc'] ?? null;
        if (!is_string($enc) || $enc === '') {
            return null;
        }
        return $this->crypto->decrypt($enc);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEventMap(int $upstreamId, string $eventId): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('event_map')
            ->where('upstream_id = :uid')
            ->andWhere('google_event_id = :eid')
            ->setParameter('uid', $upstreamId)
            ->setParameter('eid', $eventId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEventMapByResourceOrUid(int $upstreamId, string $resourceId, ?string $uid = null): ?array
    {
        $byRes = $this->findEventMap($upstreamId, $resourceId);
        if ($byRes !== null) {
            return $byRes;
        }

        $lookupUid = $uid ?? $resourceId;
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('event_map')
            ->where('upstream_id = :uid')
            ->andWhere('ical_uid = :ical_uid')
            ->setParameter('uid', $upstreamId)
            ->setParameter('ical_uid', $lookupUid)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    private function upsertEventMap(
        int $upstreamId,
        string $googleEventId,
        string $icalUid,
        string $href,
        string $etag
    ): void {
        $existing = $this->findEventMap($upstreamId, $googleEventId);
        $now = Database::nowUtc();

        if ($existing !== null) {
            $this->db->update('event_map', [
                'ical_uid' => $icalUid,
                'caldav_href' => $href,
                'etag' => $etag,
                'updated_at' => $now,
            ], [
                'id' => (int) $existing['id'],
            ]);
            return;
        }

        $this->db->insert('event_map', [
            'upstream_id' => $upstreamId,
            'google_event_id' => $googleEventId,
            'ical_uid' => $icalUid,
            'caldav_href' => $href,
            'etag' => $etag,
            'updated_at' => $now,
        ]);
    }
}
