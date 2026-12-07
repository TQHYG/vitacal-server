<?php

declare(strict_types=1);

namespace PsvCal\Service;

use PDO;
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
        private PDO $pdo,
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
        if ($onlyUpstreamId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM upstreams WHERE id = :id AND type = "ics" AND enabled = 1 LIMIT 1'
            );
            $stmt->execute([':id' => $onlyUpstreamId]);
        } else {
            $stmt = $this->pdo->query(
                'SELECT * FROM upstreams WHERE type = "ics" AND enabled = 1 ORDER BY id ASC'
            );
        }

        $upstreams = $stmt !== false ? $stmt->fetchAll() : [];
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
                $upd = $this->pdo->prepare(
                    'UPDATE ics_cache
                     SET last_fetched_at = :now, last_status = "not_modified", last_error = NULL, updated_at = :now
                     WHERE upstream_id = :uid'
                );
                $upd->execute([':now' => $now, ':uid' => $upstreamId]);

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
                $touch = $this->pdo->prepare('UPDATE upstreams SET updated_at = :now WHERE id = :id');
                $touch->execute([':now' => $now, ':id' => $upstreamId]);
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
                $upd = $this->pdo->prepare(
                    'UPDATE ics_cache
                     SET last_fetched_at = :now, last_status = "error", last_error = :err, updated_at = :now
                     WHERE upstream_id = :uid'
                );
                $upd->execute([':now' => $now, ':err' => $errMsg, ':uid' => $upstreamId]);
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
        $stmt = $this->pdo->prepare('SELECT * FROM ics_cache WHERE upstream_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $upstreamId]);
        $row = $stmt->fetch();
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
        $placeholders = implode(',', array_fill(0, count($upstreamIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT upstream_id, event_count, last_fetched_at, last_status, last_error, updated_at
             FROM ics_cache WHERE upstream_id IN ($placeholders)"
        );
        $stmt->execute(array_values($upstreamIds));
        $rows = $stmt->fetchAll();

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
        $existing = $this->getCache($upstreamId);
        if ($existing !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE ics_cache
                 SET raw_ics = :ics, etag = :etag, last_modified = :lm, content_hash = :hash,
                     event_count = :cnt, last_fetched_at = :now, last_status = :st,
                     last_error = :err, updated_at = :now
                 WHERE upstream_id = :uid'
            );
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO ics_cache
                    (upstream_id, raw_ics, etag, last_modified, content_hash, event_count, last_fetched_at, last_status, last_error, updated_at)
                 VALUES
                    (:uid, :ics, :etag, :lm, :hash, :cnt, :now, :st, :err, :now)'
            );
        }

        $stmt->execute([
            ':uid' => $upstreamId,
            ':ics' => $rawIcs,
            ':etag' => $etag,
            ':lm' => $lastModified,
            ':hash' => $contentHash,
            ':cnt' => $eventCount,
            ':now' => $now,
            ':st' => $status,
            ':err' => $error,
        ]);
    }
}
