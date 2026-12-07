<?php

declare(strict_types=1);

namespace PsvCal\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PsvCal\Database;
use PsvCal\Support\Crypto;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Unified scheduled & on-demand sync + local cache manager for BOTH CalDAV and ICS/Webcal upstreams.
 *
 * - Read path (PS Vita): reads from local cache (cached_events / upstream_sync_state),
 *   warming the cache automatically on first access if not yet synced.
 * - Background cron (bin/sync-upstreams.php): refreshes both CalDAV and ICS caches every 30 minutes.
 * - Write path (PS Vita PUT/POST/DELETE on CalDAV): writes through to upstream immediately,
 *   then updates cached_events & upstream_sync_state locally in the same request.
 */
final class UpstreamSyncService
{
    public function __construct(
        private Connection $db,
        private Crypto $crypto,
        private CalDavClient $calDavClient,
        private IcsConverter $icsConverter
    ) {
    }

    /**
     * Synchronizes all enabled upstreams (both CalDAV & ICS), optionally filtered by ID or type.
     *
     * @return array<int, array{
     *     upstream_id: int,
     *     type: string,
     *     name: string,
     *     status: string,
     *     event_count: int,
     *     resolved_url: ?string,
     *     error: ?string
     * }>
     */
    public function syncAllEnabled(
        ?int $onlyUpstreamId = null,
        bool $force = false,
        ?string $onlyType = null
    ): array {
        $qb = $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstreams')
            ->where('enabled = :enabled')
            ->setParameter('enabled', 1);

        if ($onlyType !== null && in_array($onlyType, ['caldav', 'ics'], true)) {
            $qb->andWhere('type = :type')
                ->setParameter('type', $onlyType);
        }

        if ($onlyUpstreamId !== null) {
            $qb->andWhere('id = :id')
                ->setParameter('id', $onlyUpstreamId)
                ->setMaxResults(1);
        } else {
            $qb->orderBy('id', 'ASC');
        }

        $upstreams = $qb->executeQuery()->fetchAllAssociative();
        $results = [];

        foreach ($upstreams as $upstream) {
            $results[] = $this->syncUpstream($upstream, $force);
        }

        return $results;
    }

    /**
     * Synchronizes a single upstream (CalDAV or ICS) into local cache tables.
     * Preserves previously cached events if the upstream temporarily fails.
     *
     * @param array<string, mixed> $upstream
     * @return array{
     *     upstream_id: int,
     *     type: string,
     *     name: string,
     *     status: string,
     *     event_count: int,
     *     resolved_url: ?string,
     *     error: ?string
     * }
     */
    public function syncUpstream(array $upstream, bool $force = false): array
    {
        $type = (string) ($upstream['type'] ?? 'ics');
        if ($type === 'caldav') {
            return $this->syncCalDavUpstream($upstream, $force);
        }

        return $this->syncIcsUpstream($upstream, $force);
    }

    /**
     * Discovers all VEVENT calendar collections available under a CalDAV URL (for WebUI & auto-resolution).
     *
     * @return array<int, array{url: string, display_name: string, ctag: ?string, color: ?string, is_birthday: bool}>
     */
    public function discoverCalDavCollections(string $url, ?string $username, ?string $password): array
    {
        return $this->calDavClient->discoverCalendarCollections($url, $username, $password);
    }

    /**
     * Discovers CalDAV calendar collections with explicit credential/network error diagnostics for WebUI.
     *
     * @return array{
     *     ok: bool,
     *     status: ?int,
     *     error: ?string,
     *     collections: array<int, array{url: string, display_name: string, ctag: ?string, color: ?string, is_birthday: bool}>
     * }
     */
    public function discoverCalDavCollectionsDetailed(string $url, ?string $username, ?string $password): array
    {
        return $this->calDavClient->discoverCalendarCollectionsDetailed($url, $username, $password);
    }

    /**
     * Ensures a CalDAV upstream's stored URL points to an actual calendar collection
     * (running RFC 4791 discovery and persisting the resolved URL if it was a DAV root/home/principal).
     *
     * @param array<string, mixed> $upstream
     * @return array{url: string, ctag: ?string, changed: bool}
     */
    public function ensureResolvedCalDavCollection(array $upstream, ?string $username, ?string $password): array
    {
        $upstreamId = (int) $upstream['id'];
        $currentUrl = trim((string) ($upstream['url'] ?? ''));

        // Fast path: if PROPFIND Depth: 0 already returns a valid 200 OK getctag, it's already a calendar collection
        $directCtag = $this->calDavClient->propfindCollectionCtag($currentUrl, $username, $password);
        if ($directCtag !== null) {
            return [
                'url' => $currentUrl,
                'ctag' => $directCtag,
                'changed' => false,
            ];
        }

        // Otherwise run full RFC 4791/5397/6764 discovery (handles DAV root like /remote.php/dav, principal, or home)
        $discovered = $this->calDavClient->resolvePrimaryCalendarUrl($currentUrl, $username, $password);
        if ($discovered === null) {
            return [
                'url' => $currentUrl,
                'ctag' => null,
                'changed' => false,
            ];
        }

        $resolvedUrl = $discovered['url'];
        $changed = rtrim($resolvedUrl, '/') !== rtrim($currentUrl, '/');
        if ($changed) {
            $this->db->update('upstreams', [
                'url' => $resolvedUrl,
                'updated_at' => Database::nowUtc(),
            ], [
                'id' => $upstreamId,
            ]);
        }

        return [
            'url' => $resolvedUrl,
            'ctag' => $discovered['ctag'],
            'changed' => $changed,
        ];
    }

    /**
     * Returns cached raw ICS for an ICS upstream, falling back to an on-demand sync if uncached.
     *
     * @param array<string, mixed> $upstream
     */
    public function getOrFetchRawIcs(array $upstream): string
    {
        $upstreamId = (int) $upstream['id'];
        $state = $this->getSyncState($upstreamId);

        if ($state !== null && is_string($state['raw_ics']) && trim($state['raw_ics']) !== '') {
            return $state['raw_ics'];
        }

        $result = $this->syncIcsUpstream($upstream, true);
        if ($result['status'] === 'error') {
            throw new RuntimeException($result['error'] ?? 'Failed to fetch ICS subscription.');
        }

        $fresh = $this->getSyncState($upstreamId);
        return is_array($fresh) && is_string($fresh['raw_ics']) ? $fresh['raw_ics'] : '';
    }

    /**
     * Returns cached CalDAV event rows for a CalDAV upstream (read-through cache).
     * Automatically warms the cache once on demand if never synced yet.
     *
     * @param array<string, mixed> $upstream
     * @return array<int, array<string, mixed>>
     */
    public function getOrFetchCalDavEvents(array $upstream): array
    {
        $upstreamId = (int) $upstream['id'];
        $state = $this->getSyncState($upstreamId);

        $hasSyncedCache = $state !== null
            && in_array((string) ($state['last_status'] ?? ''), ['ok', 'not_modified'], true);

        if (!$hasSyncedCache) {
            $cachedRows = $this->listCachedEvents($upstreamId);
            if ($cachedRows !== []) {
                return $cachedRows;
            }

            $result = $this->syncCalDavUpstream($upstream, true);
            if ($result['status'] === 'error') {
                throw new RuntimeException($result['error'] ?? 'Failed to sync CalDAV upstream.');
            }
        }

        return $this->listCachedEvents($upstreamId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCachedEvents(int $upstreamId): array
    {
        return $this->db->createQueryBuilder()
            ->select('*')
            ->from('cached_events')
            ->where('upstream_id = :uid')
            ->orderBy('id', 'ASC')
            ->setParameter('uid', $upstreamId)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Finds a cached CalDAV event by resource_id, google_event_id, or ical_uid.
     *
     * @return array<string, mixed>|null
     */
    public function findCachedEvent(int $upstreamId, string $resourceOrEventId, ?string $uid = null): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('cached_events')
            ->where('upstream_id = :up')
            ->andWhere('(resource_id = :key OR google_event_id = :gid)')
            ->setParameter('up', $upstreamId)
            ->setParameter('key', $resourceOrEventId)
            ->setParameter('gid', $resourceOrEventId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (is_array($row)) {
            return $row;
        }

        $lookupUid = $uid ?? $resourceOrEventId;
        $byUid = $this->db->createQueryBuilder()
            ->select('*')
            ->from('cached_events')
            ->where('upstream_id = :up')
            ->andWhere('ical_uid = :uid')
            ->setParameter('up', $upstreamId)
            ->setParameter('uid', $lookupUid)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($byUid) ? $byUid : null;
    }

    /**
     * Write-through local cache update immediately after an upstream CalDAV PUT succeeds.
     */
    public function upsertCachedCalDavEvent(
        int $upstreamId,
        string $resourceId,
        string $googleEventId,
        string $uid,
        string $caldavHref,
        string $etag,
        string $rawIcs
    ): void {
        $meta = $this->icsConverter->extractCalDavResourceMeta($rawIcs, $uid);
        $now = Database::nowUtc();
        $existing = $this->findCachedEvent($upstreamId, $resourceId, $meta['uid']);

        $payload = [
            'resource_id' => $resourceId,
            'google_event_id' => $googleEventId,
            'ical_uid' => $meta['uid'],
            'caldav_href' => $caldavHref,
            'etag' => $etag,
            'raw_ics' => $rawIcs,
            'dtstart_utc' => $meta['dtstart_utc'],
            'dtend_utc' => $meta['dtend_utc'],
            'is_recurring' => $meta['is_recurring'] ? 1 : 0,
            'updated_at' => $now,
        ];

        if ($existing !== null) {
            $this->db->update('cached_events', $payload, ['id' => (int) $existing['id']]);
        } else {
            $payload['upstream_id'] = $upstreamId;
            $this->db->insert('cached_events', $payload);
        }

        $this->refreshCalDavSyncStateFromCache($upstreamId);
    }

    /**
     * Write-through local cache removal immediately after an upstream CalDAV DELETE succeeds.
     */
    public function deleteCachedCalDavEvent(int $upstreamId, string $resourceId, ?string $uid = null): void
    {
        $existing = $this->findCachedEvent($upstreamId, $resourceId, $uid);
        if ($existing !== null) {
            $this->db->delete('cached_events', ['id' => (int) $existing['id']]);
        }

        $this->refreshCalDavSyncStateFromCache($upstreamId);
    }

    /**
     * Recomputes upstream_sync_state (event_count, content_hash, updated_at) from cached_events
     * after a write-through mutation so PS Vita immediately sees the updated collection ctag.
     */
    public function refreshCalDavSyncStateFromCache(int $upstreamId): void
    {
        $rows = $this->db->createQueryBuilder()
            ->select('resource_id', 'etag')
            ->from('cached_events')
            ->where('upstream_id = :up')
            ->orderBy('resource_id', 'ASC')
            ->setParameter('up', $upstreamId)
            ->executeQuery()
            ->fetchAllAssociative();

        $hash = $this->computeEventsHash($rows);
        $now = Database::nowUtc();
        $existing = $this->getSyncState($upstreamId);

        // Clear stored remote ctag so the next scheduled sync reconciles with upstream cleanly
        $this->saveSyncState(
            $upstreamId,
            null,
            null,
            null,
            null,
            $hash,
            count($rows),
            $existing['last_fetched_at'] ?? $now,
            'ok',
            null,
            $now
        );

        $this->db->update('upstreams', ['updated_at' => $now], ['id' => $upstreamId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSyncState(int $upstreamId): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstream_sync_state')
            ->where('upstream_id = :uid')
            ->setParameter('uid', $upstreamId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * Returns a map of upstream_id => sync metadata (excluding large raw_ics) for WebUI display.
     *
     * @param array<int, int> $upstreamIds
     * @return array<int, array<string, mixed>>
     */
    public function getSyncStateMap(array $upstreamIds): array
    {
        if ($upstreamIds === []) {
            return [];
        }

        $rows = $this->db->createQueryBuilder()
            ->select('upstream_id', 'ctag', 'event_count', 'last_fetched_at', 'last_status', 'last_error', 'updated_at')
            ->from('upstream_sync_state')
            ->where('upstream_id IN (:ids)')
            ->setParameter('ids', array_values($upstreamIds), ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['upstream_id']] = $row;
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $upstream
     * @return array{
     *     upstream_id: int,
     *     type: string,
     *     name: string,
     *     status: string,
     *     event_count: int,
     *     resolved_url: ?string,
     *     error: ?string
     * }
     */
    private function syncCalDavUpstream(array $upstream, bool $force): array
    {
        $upstreamId = (int) $upstream['id'];
        $name = (string) ($upstream['name'] ?? ('cal_' . $upstreamId));
        $existing = $this->getSyncState($upstreamId);
        $now = Database::nowUtc();
        $resolvedUrl = null;

        try {
            $username = isset($upstream['username']) ? (string) $upstream['username'] : null;
            $password = $this->decryptUpstreamPassword($upstream);

            $resolved = $this->ensureResolvedCalDavCollection($upstream, $username, $password);
            $collectionUrl = $resolved['url'];
            $remoteCtag = $resolved['ctag'];
            $resolvedUrl = $resolved['changed'] ? $collectionUrl : null;

            $hasExistingOk = $existing !== null
                && in_array((string) ($existing['last_status'] ?? ''), ['ok', 'not_modified'], true);

            if (
                !$force
                && $hasExistingOk
                && $remoteCtag !== null
                && $remoteCtag !== ''
                && ($existing['ctag'] ?? null) === $remoteCtag
            ) {
                $this->db->update('upstream_sync_state', [
                    'last_fetched_at' => $now,
                    'last_status' => 'not_modified',
                    'last_error' => null,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);

                return [
                    'upstream_id' => $upstreamId,
                    'type' => 'caldav',
                    'name' => $name,
                    'status' => 'not_modified',
                    'event_count' => (int) ($existing['event_count'] ?? 0),
                    'resolved_url' => $resolvedUrl,
                    'error' => null,
                ];
            }

            $rawItems = $this->calDavClient->reportCalendarEvents(
                $collectionUrl,
                $username,
                $password,
                null,
                null,
                true
            );

            $prepared = [];
            $seenResourceIds = [];
            foreach ($rawItems as $item) {
                $href = (string) ($item['href'] ?? '');
                $ics = (string) ($item['ics'] ?? '');
                if (trim($ics) === '') {
                    continue;
                }

                $hrefStem = $this->extractResourceStemFromHref($href);
                $meta = $this->icsConverter->extractCalDavResourceMeta($ics, $hrefStem !== '' ? $hrefStem : sha1($ics));
                $uid = $meta['uid'];
                $resourceId = IcsConverter::safeResourceId($hrefStem !== '' ? $hrefStem : $uid);

                if (isset($seenResourceIds[$resourceId])) {
                    $resourceId = IcsConverter::safeResourceId($uid . '-' . substr(sha1($href), 0, 8));
                }
                $seenResourceIds[$resourceId] = true;

                $etag = $this->normalizeQuotedEtag((string) ($item['etag'] ?? ''), $ics);

                $prepared[] = [
                    'upstream_id' => $upstreamId,
                    'resource_id' => $resourceId,
                    'google_event_id' => IcsConverter::encodeEventId($uid),
                    'ical_uid' => $uid,
                    'caldav_href' => $href !== '' ? $href : (rtrim($collectionUrl, '/') . '/' . rawurlencode($resourceId) . '.ics'),
                    'etag' => $etag,
                    'raw_ics' => $ics,
                    'dtstart_utc' => $meta['dtstart_utc'],
                    'dtend_utc' => $meta['dtend_utc'],
                    'is_recurring' => $meta['is_recurring'] ? 1 : 0,
                    'updated_at' => $now,
                ];
            }

            $hash = $this->computeEventsHash($prepared);
            $eventCount = count($prepared);

            $this->db->transactional(function (Connection $conn) use ($upstreamId, $prepared): void {
                $conn->delete('cached_events', ['upstream_id' => $upstreamId]);
                foreach ($prepared as $row) {
                    $conn->insert('cached_events', $row);
                }
            });

            $this->saveSyncState(
                $upstreamId,
                null,
                $remoteCtag,
                null,
                null,
                $hash,
                $eventCount,
                $now,
                'ok',
                null,
                $now
            );

            if ($existing === null || ($existing['content_hash'] ?? '') !== $hash) {
                $this->db->update('upstreams', ['updated_at' => $now], ['id' => $upstreamId]);
            }

            return [
                'upstream_id' => $upstreamId,
                'type' => 'caldav',
                'name' => $name,
                'status' => 'ok',
                'event_count' => $eventCount,
                'resolved_url' => $resolvedUrl,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            if ($existing !== null) {
                $this->db->update('upstream_sync_state', [
                    'last_fetched_at' => $now,
                    'last_status' => 'error',
                    'last_error' => $errMsg,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);
            } else {
                $this->saveSyncState($upstreamId, null, null, null, null, null, 0, $now, 'error', $errMsg, $now);
            }

            return [
                'upstream_id' => $upstreamId,
                'type' => 'caldav',
                'name' => $name,
                'status' => 'error',
                'event_count' => (int) ($existing['event_count'] ?? 0),
                'resolved_url' => $resolvedUrl,
                'error' => $errMsg,
            ];
        }
    }

    /**
     * @param array<string, mixed> $upstream
     * @return array{
     *     upstream_id: int,
     *     type: string,
     *     name: string,
     *     status: string,
     *     event_count: int,
     *     resolved_url: ?string,
     *     error: ?string
     * }
     */
    private function syncIcsUpstream(array $upstream, bool $force): array
    {
        $upstreamId = (int) $upstream['id'];
        $name = (string) ($upstream['name'] ?? ('cal_' . $upstreamId));
        $url = (string) ($upstream['url'] ?? '');
        $existing = $this->getSyncState($upstreamId);
        $now = Database::nowUtc();

        try {
            $ifNoneMatch = (!$force && $existing !== null) ? ($existing['etag'] ?? null) : null;
            $ifModifiedSince = (!$force && $existing !== null) ? ($existing['last_modified'] ?? null) : null;

            $resp = $this->calDavClient->fetchIcsFeedDetailed(
                $url,
                is_string($ifNoneMatch) ? $ifNoneMatch : null,
                is_string($ifModifiedSince) ? $ifModifiedSince : null
            );

            if ($resp['status'] === 304 && $existing !== null) {
                $this->db->update('upstream_sync_state', [
                    'last_fetched_at' => $now,
                    'last_status' => 'not_modified',
                    'last_error' => null,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);

                return [
                    'upstream_id' => $upstreamId,
                    'type' => 'ics',
                    'name' => $name,
                    'status' => 'not_modified',
                    'event_count' => (int) ($existing['event_count'] ?? 0),
                    'resolved_url' => null,
                    'error' => null,
                ];
            }

            $rawIcs = $resp['body'];
            if (trim($rawIcs) === '') {
                throw new RuntimeException('Empty ICS response body.');
            }

            $eventCount = $this->validateAndCountEvents($rawIcs);
            $hash = hash('sha256', $rawIcs);
            $etag = $resp['etag'] ?? ($existing['etag'] ?? null);
            $lastMod = $resp['last_modified'] ?? ($existing['last_modified'] ?? null);

            $this->saveSyncState(
                $upstreamId,
                $rawIcs,
                null,
                is_string($etag) ? $etag : null,
                is_string($lastMod) ? $lastMod : null,
                $hash,
                $eventCount,
                $now,
                'ok',
                null,
                $now
            );

            if ($existing === null || ($existing['content_hash'] ?? '') !== $hash) {
                $this->db->update('upstreams', ['updated_at' => $now], ['id' => $upstreamId]);
            }

            return [
                'upstream_id' => $upstreamId,
                'type' => 'ics',
                'name' => $name,
                'status' => 'ok',
                'event_count' => $eventCount,
                'resolved_url' => null,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            if ($existing !== null) {
                $this->db->update('upstream_sync_state', [
                    'last_fetched_at' => $now,
                    'last_status' => 'error',
                    'last_error' => $errMsg,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);
            } else {
                $this->saveSyncState($upstreamId, '', null, null, null, null, 0, $now, 'error', $errMsg, $now);
            }

            return [
                'upstream_id' => $upstreamId,
                'type' => 'ics',
                'name' => $name,
                'status' => 'error',
                'event_count' => (int) ($existing['event_count'] ?? 0),
                'resolved_url' => null,
                'error' => $errMsg,
            ];
        }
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
     * @param array<int, array<string, mixed>> $rows
     */
    private function computeEventsHash(array $rows): string
    {
        $parts = [];
        foreach ($rows as $row) {
            $parts[] = (string) ($row['resource_id'] ?? '') . ':' . (string) ($row['etag'] ?? '');
        }
        sort($parts, SORT_STRING);
        return hash('sha256', implode("\n", $parts));
    }

    private function validateAndCountEvents(string $rawIcs): int
    {
        $vcal = Reader::read($rawIcs, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        if (!$vcal instanceof VCalendar) {
            throw new RuntimeException('Downloaded payload is not a valid VCALENDAR.');
        }
        return isset($vcal->VEVENT) ? count($vcal->VEVENT) : 0;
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

    private function saveSyncState(
        int $upstreamId,
        ?string $rawIcs,
        ?string $ctag,
        ?string $etag,
        ?string $lastModified,
        ?string $contentHash,
        int $eventCount,
        ?string $lastFetchedAt,
        string $status,
        ?string $error,
        string $now
    ): void {
        $data = [
            'raw_ics' => $rawIcs,
            'ctag' => $ctag,
            'etag' => $etag,
            'last_modified' => $lastModified,
            'content_hash' => $contentHash,
            'event_count' => $eventCount,
            'last_fetched_at' => $lastFetchedAt,
            'last_status' => $status,
            'last_error' => $error,
            'updated_at' => $now,
        ];

        $existing = $this->getSyncState($upstreamId);
        if ($existing !== null) {
            $this->db->update('upstream_sync_state', $data, ['upstream_id' => $upstreamId]);
            return;
        }

        $data['upstream_id'] = $upstreamId;
        $this->db->insert('upstream_sync_state', $data);
    }
}
