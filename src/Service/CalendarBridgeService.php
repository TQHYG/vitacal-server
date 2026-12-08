<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PsvCal\Support\Crypto;
use RuntimeException;

/**
 * Routes Google CalDAV v2 and Google Calendar API v3 operations to the user's configured
 * CalDAV & ICS upstreams using a read-through local cache and immediate write-through updates.
 */
final class CalendarBridgeService
{
    private UpstreamSyncService $syncService;

    public function __construct(
        private Connection $db,
        private Crypto $crypto,
        private CalDavClient $calDavClient,
        private IcsConverter $icsConverter,
        ?UpstreamSyncService $syncService = null
    ) {
        $this->syncService = $syncService ?? new UpstreamSyncService($db, $crypto, $calDavClient, $icsConverter);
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
     * Fetches Google Calendar API v3 events from local cache (warming cache on first access).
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
            $icsData = $this->syncService->getOrFetchRawIcs($upstream);
            return $this->icsConverter->parseIcsToGoogleEvents(
                $icsData,
                $calendarId,
                $singleEvents,
                $timeMin,
                $timeMax
            );
        }

        $cachedRows = $this->syncService->getOrFetchCalDavEvents($upstream);
        $allEvents = [];
        foreach ($cachedRows as $row) {
            $parsed = $this->icsConverter->parseIcsToGoogleEvents(
                (string) $row['raw_ics'],
                $calendarId,
                $singleEvents,
                $timeMin,
                $timeMax,
                is_string($row['etag'] ?? null) ? $row['etag'] : null
            );
            foreach ($parsed as $ev) {
                $allEvents[] = $ev;
            }
        }

        return $allEvents;
    }

    /**
     * Creates a new event on a writable CalDAV upstream (write-through to upstream + local cache).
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

        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $password = $this->decryptUpstreamPassword($upstream);
        $collectionUrl = $this->resolveWritableCollectionUrl($upstream, $username, $password);

        $built = $this->icsConverter->googleEventToIcs($googleEvent);
        $resourceId = IcsConverter::safeResourceId($built['uid']);
        $resourceUrl = rtrim($collectionUrl, '/') . '/' . rawurlencode($resourceId) . '.ics';

        $putResult = $this->calDavClient->putEvent($resourceUrl, $built['ics'], $username, $password);
        $etag = $this->normalizeQuotedEtag($putResult['etag'], $built['ics']);

        $calendarId = 'cal_' . (int) $upstream['id'];
        $events = $this->icsConverter->parseIcsToGoogleEvents($built['ics'], $calendarId, false, null, null, $etag);

        $created = $events[0] ?? array_merge($googleEvent, [
            'kind' => 'calendar#event',
            'id' => IcsConverter::encodeEventId($built['uid']),
            'iCalUID' => $built['uid'],
            'etag' => $etag,
        ]);

        $this->syncService->upsertCachedCalDavEvent(
            (int) $upstream['id'],
            $resourceId,
            (string) $created['id'],
            $built['uid'],
            $putResult['href'],
            $etag,
            $built['ics']
        );

        return $created;
    }

    /**
     * Updates or patches an event on a writable CalDAV upstream (write-through to upstream + local cache).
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

        $upstreamId = (int) $upstream['id'];
        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $password = $this->decryptUpstreamPassword($upstream);
        $collectionUrl = $this->resolveWritableCollectionUrl($upstream, $username, $password);

        $cached = $this->syncService->findCachedEvent($upstreamId, $eventId);
        $uid = $cached['ical_uid'] ?? ($googleEvent['iCalUID'] ?? $eventId);
        $resourceId = $cached['resource_id'] ?? IcsConverter::safeResourceId((string) $uid);
        $resourceUrl = ($cached !== null && !empty($cached['caldav_href']))
            ? (string) $cached['caldav_href']
            : (rtrim($collectionUrl, '/') . '/' . rawurlencode((string) $resourceId) . '.ics');

        $built = $this->icsConverter->googleEventToIcs($googleEvent, (string) $uid);
        $putResult = $this->calDavClient->putEvent($resourceUrl, $built['ics'], $username, $password);
        $etag = $this->normalizeQuotedEtag($putResult['etag'], $built['ics']);

        $calendarId = 'cal_' . $upstreamId;
        $events = $this->icsConverter->parseIcsToGoogleEvents($built['ics'], $calendarId, false, null, null, $etag);

        $updated = $events[0] ?? array_merge($googleEvent, [
            'kind' => 'calendar#event',
            'id' => $eventId,
            'iCalUID' => $built['uid'],
            'etag' => $etag,
        ]);

        $this->syncService->upsertCachedCalDavEvent(
            $upstreamId,
            (string) $resourceId,
            (string) $updated['id'],
            $built['uid'],
            $putResult['href'],
            $etag,
            $built['ics']
        );

        return $updated;
    }

    /**
     * Deletes an event on a writable CalDAV upstream (write-through to upstream + local cache).
     *
     * @param array<string, mixed> $upstream
     */
    public function deleteEvent(array $upstream, string $eventId): void
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $upstreamId = (int) $upstream['id'];
        $cached = $this->syncService->findCachedEvent($upstreamId, $eventId);
        if ($cached === null) {
            return;
        }

        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $password = $this->decryptUpstreamPassword($upstream);
        $this->calDavClient->deleteEvent((string) $cached['caldav_href'], $username, $password);
        $this->syncService->deleteCachedCalDavEvent($upstreamId, (string) $cached['resource_id'], (string) $cached['ical_uid']);
    }

    /**
     * Computes a CalDAV cs:getctag token from local upstream_sync_state (read-through, zero live upstream calls).
     *
     * @param array<string, mixed> $upstream
     */
    public function computeCollectionCtag(array $upstream): string
    {
        $upstreamId = (int) $upstream['id'];
        $state = $this->syncService->getSyncState($upstreamId);

        if ($state === null || ($state['last_status'] ?? 'pending') === 'pending') {
            // Warm cache once on initial access; fall back cleanly if upstream is temporarily unavailable
            try {
                $this->syncService->syncUpstream($upstream, true);
                $state = $this->syncService->getSyncState($upstreamId);
            } catch (\Throwable) {
                $state = null;
            }
        }

        if (is_array($state) && !empty($state['content_hash'])) {
            return (string) sprintf(
                '%u',
                crc32((string) $state['content_hash'] . '|' . (string) ($upstream['updated_at'] ?? ''))
            );
        }

        $ts = strtotime((string) ($upstream['updated_at'] ?? ''));
        return (string) ($ts !== false && $ts > 0 ? $ts : time());
    }

    /**
     * Fetches CalDAV event resources from local cache (both CalDAV and ICS).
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
            $rawIcs = $this->syncService->getOrFetchRawIcs($upstream);
            $split = $this->icsConverter->splitIcsByUid($rawIcs, $timeMin, $timeMax);
            if (!$includeCalendarData) {
                foreach ($split as &$item) {
                    $item['ics'] = '';
                }
                unset($item);
            }
            return $split;
        }

        $cachedRows = $this->syncService->getOrFetchCalDavEvents($upstream);
        $resources = [];
        foreach ($cachedRows as $row) {
            if (!$this->cachedRowMatchesWindow($row, $timeMin, $timeMax)) {
                continue;
            }

            $ics = (string) ($row['raw_ics'] ?? '');
            $resources[] = [
                'resource_id' => (string) $row['resource_id'],
                'uid' => (string) $row['ical_uid'],
                'etag' => $this->normalizeQuotedEtag((string) ($row['etag'] ?? ''), $ics),
                'ics' => $includeCalendarData ? $ics : '',
            ];
        }

        return $resources;
    }

    /**
     * Fetches specific CalDAV resources by requested resource IDs directly from local cache.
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

    /**
     * Fetches a single CalDAV resource by resource ID from local cache.
     *
     * @param array<string, mixed> $upstream
     * @return array{resource_id: string, uid: string, etag: string, ics: string}|null
     */
    public function getSingleCalDavResource(array $upstream, string $resourceId): ?array
    {
        $found = $this->multigetCalDavResources($upstream, [$resourceId]);
        return $found[$resourceId] ?? null;
    }

    /**
     * Creates or updates a raw iCalendar (.ics) event resource on a writable CalDAV upstream
     * (immediate write-through to upstream + instant local cache update).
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
        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $password = $this->decryptUpstreamPassword($upstream);
        $collectionUrl = $this->resolveWritableCollectionUrl($upstream, $username, $password);

        $sanitizedIcs = $this->icsConverter->sanitizeVitaIcsForUpstream($rawIcs);
        $uid = $this->icsConverter->extractPrimaryUid($sanitizedIcs, $resourceId);
        $cached = $this->syncService->findCachedEvent($upstreamId, $resourceId, $uid);
        $existed = $cached !== null;

        $resourceUrl = ($cached !== null && !empty($cached['caldav_href']))
            ? (string) $cached['caldav_href']
            : (rtrim($collectionUrl, '/') . '/' . rawurlencode($resourceId) . '.ics');

        $upstreamIfMatch = null;
        if ($ifMatch !== null && $ifMatch !== '') {
            $normalizedIncoming = $this->normalizeQuotedEtag($ifMatch, $ifMatch);
            if ($cached !== null) {
                $cachedRawEtag = $this->normalizeQuotedEtag((string) ($cached['etag'] ?? ''), (string) ($cached['raw_ics'] ?? ''));
                $expectedVitaEtag = self::toVitaNumericEtag($cachedRawEtag, (string) ($cached['raw_ics'] ?? ''));
                if ($normalizedIncoming === $expectedVitaEtag || $normalizedIncoming === $cachedRawEtag) {
                    $upstreamIfMatch = !empty($cached['etag']) ? (string) $cached['etag'] : null;
                } else {
                    throw new RuntimeException('CalDAV PUT returned HTTP 412');
                }
            }
        }

        $putResult = $this->calDavClient->putEvent($resourceUrl, $sanitizedIcs, $username, $password, $upstreamIfMatch);
        $etag = $this->normalizeQuotedEtag($putResult['etag'], $sanitizedIcs);

        $this->syncService->upsertCachedCalDavEvent(
            $upstreamId,
            $resourceId,
            IcsConverter::encodeEventId($uid),
            $uid,
            $putResult['href'],
            $etag,
            $sanitizedIcs
        );

        return [
            'created' => !$existed || ($putResult['status'] ?? 200) === 201,
            'etag' => $etag,
            'uid' => $uid,
            'resource_id' => $resourceId,
        ];
    }

    /**
     * Deletes a CalDAV event resource on a writable CalDAV upstream
     * (immediate write-through to upstream + instant local cache removal).
     *
     * @param array<string, mixed> $upstream
     */
    public function deleteRawCalDavEvent(array $upstream, string $resourceId): void
    {
        if (($upstream['type'] ?? '') !== 'caldav') {
            throw new RuntimeException('READ_ONLY_UPSTREAM');
        }

        $upstreamId = (int) $upstream['id'];
        $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
        $password = $this->decryptUpstreamPassword($upstream);

        $cached = $this->syncService->findCachedEvent($upstreamId, $resourceId);
        if ($cached !== null && !empty($cached['caldav_href'])) {
            $resourceUrl = (string) $cached['caldav_href'];
        } else {
            $collectionUrl = $this->resolveWritableCollectionUrl($upstream, $username, $password);
            $resourceUrl = rtrim($collectionUrl, '/') . '/' . rawurlencode($resourceId) . '.ics';
        }

        $this->calDavClient->deleteEvent($resourceUrl, $username, $password);
        $this->syncService->deleteCachedCalDavEvent(
            $upstreamId,
            $cached !== null ? (string) $cached['resource_id'] : $resourceId,
            $cached !== null ? (string) $cached['ical_uid'] : $resourceId
        );
    }

    /**
     * Returns the CalDAV collection URL for writes, skipping extra discovery PROPFIND
     * once the upstream has already been verified and synced cleanly.
     *
     * @param array<string, mixed> $upstream
     */
    private function resolveWritableCollectionUrl(array $upstream, ?string $username, ?string $password): string
    {
        $state = $this->syncService->getSyncState((int) $upstream['id']);
        if (
            is_array($state)
            && in_array((string) ($state['last_status'] ?? ''), ['ok', 'not_modified'], true)
        ) {
            return trim((string) ($upstream['url'] ?? ''));
        }

        return $this->syncService->ensureResolvedCalDavCollection($upstream, $username, $password)['url'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function cachedRowMatchesWindow(
        array $row,
        ?DateTimeImmutable $timeMin,
        ?DateTimeImmutable $timeMax
    ): bool {
        if ($timeMin === null && $timeMax === null) {
            return true;
        }

        $isRecurring = ((int) ($row['is_recurring'] ?? 0)) === 1;
        if ($isRecurring) {
            return $this->icsConverter->matchesRawIcsTimeWindow((string) ($row['raw_ics'] ?? ''), $timeMin, $timeMax);
        }

        $startRaw = is_string($row['dtstart_utc'] ?? null) ? $row['dtstart_utc'] : '';
        $endRaw = is_string($row['dtend_utc'] ?? null) ? $row['dtend_utc'] : '';
        if ($startRaw === '') {
            return $this->icsConverter->matchesRawIcsTimeWindow((string) ($row['raw_ics'] ?? ''), $timeMin, $timeMax);
        }

        try {
            $start = new DateTimeImmutable($startRaw);
            $end = $endRaw !== '' ? new DateTimeImmutable($endRaw) : $start;
            if ($timeMin !== null && $end < $timeMin) {
                return false;
            }
            if ($timeMax !== null && $start > $timeMax) {
                return false;
            }
            return true;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Converts any upstream CalDAV/ICS ETag (e.g. 32/40-char hex MD5/SHA-1) into a
     * deterministic Google CalDAV v2 style 11-digit decimal ETag (e.g. "63796946538").
     *
     * PS Vita Calendar (SceCalendar) expects numeric Google ETags: hex ETags starting
     * with 1-9 trigger endless multiget re-fetches / event drops, and long hex strings
     * do not match Google's 11-digit format.
     */
    public static function toVitaNumericEtag(string $etag, string $fallbackSeed = ''): string
    {
        $trimmed = trim($etag);
        if (str_starts_with($trimmed, 'W/')) {
            $trimmed = substr($trimmed, 2);
        }
        $inner = trim($trimmed, "\" \t\r\n");

        if ($inner !== '' && preg_match('/^[1-9]\d{0,17}$/', $inner) === 1) {
            return '"' . $inner . '"';
        }

        $seed = $inner !== '' ? $inner : $fallbackSeed;
        $hashSlice = hexdec(substr(sha1($seed), 0, 10));
        $num = 63000000001 + ((int) $hashSlice % 999999999);
        return '"' . $num . '"';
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
}
