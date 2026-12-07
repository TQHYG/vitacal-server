<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use PDO;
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
        private PDO $pdo,
        private Crypto $crypto,
        private CalDavClient $calDavClient,
        private IcsConverter $icsConverter,
        ?IcsSyncService $icsSyncService = null
    ) {
        $this->icsSyncService = $icsSyncService ?? new IcsSyncService($pdo, $calDavClient);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserUpstreams(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM upstreams WHERE user_id = :uid AND enabled = 1 ORDER BY is_default DESC, id ASC'
        );
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * Resolves a Google calendarId ("primary" or "cal_<id>") to an upstream row.
     *
     * @return array<string, mixed>|null
     */
    public function resolveUpstream(int $userId, string $calendarId): ?array
    {
        if ($calendarId === 'primary') {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM upstreams WHERE user_id = :uid AND enabled = 1 AND type = "caldav" ORDER BY is_default DESC, id ASC LIMIT 1'
            );
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                return $row;
            }
            $stmt = $this->pdo->prepare(
                'SELECT * FROM upstreams WHERE user_id = :uid AND enabled = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
            );
            $stmt->execute([':uid' => $userId]);
            $fallback = $stmt->fetch();
            return is_array($fallback) ? $fallback : null;
        }

        if (preg_match('/^cal_(\d+)$/', $calendarId, $m) === 1) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM upstreams WHERE user_id = :uid AND id = :id AND enabled = 1 LIMIT 1'
            );
            $stmt->execute([':uid' => $userId, ':id' => (int) $m[1]]);
            $row = $stmt->fetch();
            return is_array($row) ? $row : null;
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

        $stmt = $this->pdo->prepare('DELETE FROM event_map WHERE id = :id');
        $stmt->execute([':id' => (int) $map['id']]);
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
        $stmt = $this->pdo->prepare(
            'SELECT * FROM event_map WHERE upstream_id = :uid AND google_event_id = :eid LIMIT 1'
        );
        $stmt->execute([':uid' => $upstreamId, ':eid' => $eventId]);
        $row = $stmt->fetch();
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
            $stmt = $this->pdo->prepare(
                'UPDATE event_map SET ical_uid = :ical, caldav_href = :href, etag = :etag, updated_at = :now WHERE id = :id'
            );
            $stmt->execute([
                ':ical' => $icalUid,
                ':href' => $href,
                ':etag' => $etag,
                ':now' => $now,
                ':id' => (int) $existing['id'],
            ]);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO event_map (upstream_id, google_event_id, ical_uid, caldav_href, etag, updated_at)
             VALUES (:uid, :eid, :ical, :href, :etag, :now)'
        );
        $stmt->execute([
            ':uid' => $upstreamId,
            ':eid' => $googleEventId,
            ':ical' => $icalUid,
            ':href' => $href,
            ':etag' => $etag,
            ':now' => $now,
        ]);
    }
}
