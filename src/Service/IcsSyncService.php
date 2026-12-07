<?php

declare(strict_types=1);

namespace PsvCal\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PsvCal\Database;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Pulls and caches external ICS / Webcal subscriptions (invoked via cron bin/sync-ics.php
 * or on-demand from WebUI / Calendar API fallback).
 */
final class IcsSyncService
{
    public function __construct(
        private Connection $db,
        private CalDavClient $calDavClient
    ) {
    }

    /**
     * Synchronizes all enabled ICS upstreams (or a single upstream if $onlyUpstreamId is given).
     *
     * @return array<int, array{upstream_id: int, name: string, status: string, event_count: int, error: ?string}>
     */
    public function syncAllEnabled(?int $onlyUpstreamId = null, bool $force = false): array
    {
        $qb = $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstreams')
            ->where('type = :type')
            ->andWhere('enabled = :enabled')
            ->setParameter('type', 'ics')
            ->setParameter('enabled', 1);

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
     * Synchronizes a single ICS upstream row into ics_cache.
     * Preserves previously cached raw_ics if the upstream temporarily fails.
     *
     * @param array<string, mixed> $upstream
     * @return array{upstream_id: int, name: string, status: string, event_count: int, error: ?string}
     */
    public function syncUpstream(array $upstream, bool $force = false): array
    {
        $upstreamId = (int) $upstream['id'];
        $name = (string) ($upstream['name'] ?? ('cal_' . $upstreamId));
        $url = (string) ($upstream['url'] ?? '');
        $existing = $this->getCache($upstreamId);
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
                $this->db->update('ics_cache', [
                    'last_fetched_at' => $now,
                    'last_status' => 'not_modified',
                    'last_error' => null,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);

                return [
                    'upstream_id' => $upstreamId,
                    'name' => $name,
                    'status' => 'not_modified',
                    'event_count' => (int) ($existing['event_count'] ?? 0),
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

            $this->saveCache(
                $upstreamId,
                $rawIcs,
                is_string($etag) ? $etag : null,
                is_string($lastMod) ? $lastMod : null,
                $hash,
                $eventCount,
                $now,
                'ok',
                null
            );

            // Touch upstream.updated_at if content hash changed so calendarList ETag updates
            if ($existing === null || ($existing['content_hash'] ?? '') !== $hash) {
                $this->db->update('upstreams', ['updated_at' => $now], ['id' => $upstreamId]);
            }

            return [
                'upstream_id' => $upstreamId,
                'name' => $name,
                'status' => 'ok',
                'event_count' => $eventCount,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            if ($existing !== null) {
                $this->db->update('ics_cache', [
                    'last_fetched_at' => $now,
                    'last_status' => 'error',
                    'last_error' => $errMsg,
                    'updated_at' => $now,
                ], [
                    'upstream_id' => $upstreamId,
                ]);
            } else {
                $this->saveCache($upstreamId, '', null, null, null, 0, $now, 'error', $errMsg);
            }

            return [
                'upstream_id' => $upstreamId,
                'name' => $name,
                'status' => 'error',
                'event_count' => (int) ($existing['event_count'] ?? 0),
                'error' => $errMsg,
            ];
        }
    }

    /**
     * Returns cached raw ICS for an upstream, falling back to an on-demand sync if uncached.
     *
     * @param array<string, mixed> $upstream
     */
    public function getOrFetchRawIcs(array $upstream): string
    {
        $upstreamId = (int) $upstream['id'];
        $cache = $this->getCache($upstreamId);

        if ($cache !== null && is_string($cache['raw_ics']) && trim($cache['raw_ics']) !== '') {
            return $cache['raw_ics'];
        }

        $result = $this->syncUpstream($upstream, true);
        if ($result['status'] === 'error') {
            throw new RuntimeException($result['error'] ?? 'Failed to fetch ICS subscription.');
        }

        $fresh = $this->getCache($upstreamId);
        return is_array($fresh) && is_string($fresh['raw_ics']) ? $fresh['raw_ics'] : '';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCache(int $upstreamId): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('ics_cache')
            ->where('upstream_id = :uid')
            ->setParameter('uid', $upstreamId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * Returns a map of upstream_id => cache metadata (excluding raw_ics body) for WebUI display.
     *
     * @param array<int, int> $upstreamIds
     * @return array<int, array<string, mixed>>
     */
    public function getCacheMetaMap(array $upstreamIds): array
    {
        if ($upstreamIds === []) {
            return [];
        }

        $rows = $this->db->createQueryBuilder()
            ->select('upstream_id', 'event_count', 'last_fetched_at', 'last_status', 'last_error', 'updated_at')
            ->from('ics_cache')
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

    private function validateAndCountEvents(string $rawIcs): int
    {
        $vcal = Reader::read($rawIcs, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        if (!$vcal instanceof VCalendar) {
            throw new RuntimeException('Downloaded payload is not a valid VCALENDAR.');
        }
        return isset($vcal->VEVENT) ? count($vcal->VEVENT) : 0;
    }

    private function saveCache(
        int $upstreamId,
        string $rawIcs,
        ?string $etag,
        ?string $lastModified,
        ?string $contentHash,
        int $eventCount,
        string $now,
        string $status,
        ?string $error
    ): void {
        $data = [
            'raw_ics' => $rawIcs,
            'etag' => $etag,
            'last_modified' => $lastModified,
            'content_hash' => $contentHash,
            'event_count' => $eventCount,
            'last_fetched_at' => $now,
            'last_status' => $status,
            'last_error' => $error,
            'updated_at' => $now,
        ];

        $existing = $this->getCache($upstreamId);
        if ($existing !== null) {
            $this->db->update('ics_cache', $data, ['upstream_id' => $upstreamId]);
            return;
        }

        $data['upstream_id'] = $upstreamId;
        $this->db->insert('ics_cache', $data);
    }
}
