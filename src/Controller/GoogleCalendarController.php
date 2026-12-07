<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PsvCal\Http\Request;
use PsvCal\Http\Response;
use PsvCal\Service\CalendarBridgeService;
use RuntimeException;

/**
 * Google Calendar API v3 bridge endpoints consumed by the PS Vita Calendar app.
 */
final class GoogleCalendarController
{
    public function __construct(
        private Connection $db,
        private CalendarBridgeService $bridge
    ) {
    }

    public function calendarList(Request $request): Response
    {
        $userId = $this->authenticate($request);
        if ($userId === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $upstreams = $this->bridge->listUserUpstreams($userId);
        $items = [];
        foreach ($upstreams as $up) {
            $items[] = $this->bridge->formatCalendarListEntry($up);
        }

        return Response::json([
            'kind' => 'calendar#calendarList',
            'etag' => '"' . sha1(json_encode($items) ?: '') . '"',
            'nextSyncToken' => 'psvcal_cl_' . time(),
            'items' => $items,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function calendarListGet(Request $request, array $params): Response
    {
        $user = $this->authenticateUser($request);
        if ($user === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $calendarId = trim($params['calendarId'] ?? '');
        $upstream = $this->bridge->resolveUpstream((int) $user['id'], $calendarId, $user['resolved_email']);
        if ($upstream === null) {
            if ($this->isPrimaryAlias($calendarId, $user['resolved_email'])) {
                return Response::json([
                    'kind' => 'calendar#calendarListEntry',
                    'etag' => '"vitacal-empty-primary"',
                    'id' => $user['resolved_email'],
                    'summary' => $user['display_name'],
                    'timeZone' => 'UTC',
                    'colorId' => '16',
                    'backgroundColor' => '#4986e7',
                    'foregroundColor' => '#ffffff',
                    'selected' => true,
                    'accessRole' => 'reader',
                    'primary' => true,
                    'defaultReminders' => [],
                ]);
            }
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        return Response::json($this->bridge->formatCalendarListEntry($upstream));
    }

    /**
     * @param array<string, string> $params
     */
    public function calendarGet(Request $request, array $params): Response
    {
        $user = $this->authenticateUser($request);
        if ($user === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $calendarId = trim($params['calendarId'] ?? '');
        $upstream = $this->bridge->resolveUpstream((int) $user['id'], $calendarId, $user['resolved_email']);
        if ($upstream === null) {
            if ($this->isPrimaryAlias($calendarId, $user['resolved_email'])) {
                return Response::json([
                    'kind' => 'calendar#calendar',
                    'etag' => '"vitacal-empty-primary"',
                    'id' => $user['resolved_email'],
                    'summary' => $user['display_name'],
                    'timeZone' => 'UTC',
                ]);
            }
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        $id = 'cal_' . (int) $upstream['id'];
        return Response::json([
            'kind' => 'calendar#calendar',
            'etag' => '"' . sha1($id . '|' . (string) $upstream['updated_at']) . '"',
            'id' => $id,
            'summary' => (string) $upstream['name'],
            'timeZone' => 'UTC',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function eventsList(Request $request, array $params): Response
    {
        $user = $this->authenticateUser($request);
        if ($user === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $calendarId = trim($params['calendarId'] ?? '');
        $upstream = $this->bridge->resolveUpstream((int) $user['id'], $calendarId, $user['resolved_email']);
        if ($upstream === null) {
            if ($this->isPrimaryAlias($calendarId, $user['resolved_email'])) {
                return Response::json([
                    'kind' => 'calendar#events',
                    'etag' => '"vitacal-empty-events"',
                    'summary' => $user['display_name'],
                    'updated' => gmdate('Y-m-d\TH:i:s.000\Z'),
                    'timeZone' => 'UTC',
                    'accessRole' => 'reader',
                    'defaultReminders' => [],
                    'nextSyncToken' => 'psvcal_ev_empty_' . time(),
                    'items' => [],
                ]);
            }
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        $singleEvents = strtolower($request->query('singleEvents', 'false')) === 'true';
        $timeMin = $this->parseOptionalDateTime($request->query('timeMin'));
        $timeMax = $this->parseOptionalDateTime($request->query('timeMax'));

        try {
            $events = $this->bridge->fetchEvents($upstream, $singleEvents, $timeMin, $timeMax);
        } catch (\Throwable $e) {
            return Response::googleError(502, 'Upstream sync failed: ' . $e->getMessage(), 'backendError');
        }

        $isReadOnly = ($upstream['type'] ?? 'ics') !== 'caldav';

        return Response::json([
            'kind' => 'calendar#events',
            'etag' => '"' . sha1(json_encode($events) ?: '') . '"',
            'summary' => (string) $upstream['name'],
            'updated' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'timeZone' => 'UTC',
            'accessRole' => $isReadOnly ? 'reader' : 'owner',
            'defaultReminders' => [],
            'nextSyncToken' => 'psvcal_ev_' . (int) $upstream['id'] . '_' . time(),
            'items' => $events,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function eventGet(Request $request, array $params): Response
    {
        $userId = $this->authenticate($request);
        if ($userId === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $upstream = $this->bridge->resolveUpstream($userId, $params['calendarId'] ?? '');
        if ($upstream === null) {
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        $targetId = $params['eventId'] ?? '';
        try {
            $events = $this->bridge->fetchEvents($upstream, false, null, null);
        } catch (\Throwable $e) {
            return Response::googleError(502, 'Upstream fetch failed: ' . $e->getMessage(), 'backendError');
        }

        foreach ($events as $ev) {
            if (($ev['id'] ?? '') === $targetId) {
                return Response::json($ev);
            }
        }

        return Response::googleError(404, 'Event not found.', 'notFound');
    }

    /**
     * @param array<string, string> $params
     */
    public function eventInsert(Request $request, array $params): Response
    {
        $userId = $this->authenticate($request);
        if ($userId === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $upstream = $this->bridge->resolveUpstream($userId, $params['calendarId'] ?? '');
        if ($upstream === null) {
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        $payload = $request->jsonBody();
        if ($payload === null) {
            return Response::googleError(400, 'Invalid JSON body.', 'invalid');
        }

        try {
            $created = $this->bridge->createEvent($upstream, $payload);
            return Response::json($created, 200);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'READ_ONLY_UPSTREAM') {
                return Response::googleError(403, 'This calendar is read-only (ICS subscription).', 'forbidden');
            }
            return Response::googleError(502, 'Upstream write failed: ' . $e->getMessage(), 'backendError');
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function eventUpdate(Request $request, array $params): Response
    {
        $userId = $this->authenticate($request);
        if ($userId === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $upstream = $this->bridge->resolveUpstream($userId, $params['calendarId'] ?? '');
        if ($upstream === null) {
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        $payload = $request->jsonBody();
        if ($payload === null) {
            return Response::googleError(400, 'Invalid JSON body.', 'invalid');
        }

        try {
            $updated = $this->bridge->updateEvent($upstream, $params['eventId'] ?? '', $payload);
            return Response::json($updated, 200);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'READ_ONLY_UPSTREAM') {
                return Response::googleError(403, 'This calendar is read-only (ICS subscription).', 'forbidden');
            }
            return Response::googleError(502, 'Upstream update failed: ' . $e->getMessage(), 'backendError');
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function eventDelete(Request $request, array $params): Response
    {
        $userId = $this->authenticate($request);
        if ($userId === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        $upstream = $this->bridge->resolveUpstream($userId, $params['calendarId'] ?? '');
        if ($upstream === null) {
            return Response::googleError(404, 'Calendar not found.', 'notFound');
        }

        try {
            $this->bridge->deleteEvent($upstream, $params['eventId'] ?? '');
            return Response::noContent();
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'READ_ONLY_UPSTREAM') {
                return Response::googleError(403, 'This calendar is read-only (ICS subscription).', 'forbidden');
            }
            return Response::googleError(502, 'Upstream delete failed: ' . $e->getMessage(), 'backendError');
        }
    }

    public function colors(Request $request): Response
    {
        if ($this->authenticate($request) === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        return Response::json([
            'kind' => 'calendar#colors',
            'updated' => '2012-02-14T00:00:00.000Z',
            'calendar' => [
                '1' => ['background' => '#ac725e', 'foreground' => '#1d1d1d'],
                '2' => ['background' => '#d06b64', 'foreground' => '#1d1d1d'],
                '3' => ['background' => '#f83a22', 'foreground' => '#1d1d1d'],
                '4' => ['background' => '#fa573c', 'foreground' => '#1d1d1d'],
                '5' => ['background' => '#ff7537', 'foreground' => '#1d1d1d'],
                '6' => ['background' => '#ffad46', 'foreground' => '#1d1d1d'],
                '7' => ['background' => '#42d692', 'foreground' => '#1d1d1d'],
                '8' => ['background' => '#16a765', 'foreground' => '#1d1d1d'],
                '9' => ['background' => '#7bd148', 'foreground' => '#1d1d1d'],
                '10' => ['background' => '#b3dc6c', 'foreground' => '#1d1d1d'],
                '11' => ['background' => '#fbe983', 'foreground' => '#1d1d1d'],
                '12' => ['background' => '#fad165', 'foreground' => '#1d1d1d'],
                '13' => ['background' => '#92e1c0', 'foreground' => '#1d1d1d'],
                '14' => ['background' => '#9fe1e7', 'foreground' => '#1d1d1d'],
                '15' => ['background' => '#9fc6e7', 'foreground' => '#1d1d1d'],
                '16' => ['background' => '#4986e7', 'foreground' => '#1d1d1d'],
                '17' => ['background' => '#9a9cff', 'foreground' => '#1d1d1d'],
                '18' => ['background' => '#b99aff', 'foreground' => '#1d1d1d'],
                '19' => ['background' => '#c2c2c2', 'foreground' => '#1d1d1d'],
                '20' => ['background' => '#cabdbf', 'foreground' => '#1d1d1d'],
                '21' => ['background' => '#cca6ac', 'foreground' => '#1d1d1d'],
                '22' => ['background' => '#f691b2', 'foreground' => '#1d1d1d'],
                '23' => ['background' => '#cd74e6', 'foreground' => '#1d1d1d'],
                '24' => ['background' => '#a47ae2', 'foreground' => '#1d1d1d'],
            ],
            'event' => [
                '1' => ['background' => '#a4bdfc', 'foreground' => '#1d1d1d'],
                '2' => ['background' => '#7ae7bf', 'foreground' => '#1d1d1d'],
                '3' => ['background' => '#dbadff', 'foreground' => '#1d1d1d'],
                '4' => ['background' => '#ff887c', 'foreground' => '#1d1d1d'],
                '5' => ['background' => '#fbd75b', 'foreground' => '#1d1d1d'],
                '6' => ['background' => '#ffb878', 'foreground' => '#1d1d1d'],
                '7' => ['background' => '#46d6db', 'foreground' => '#1d1d1d'],
                '8' => ['background' => '#e1e1e1', 'foreground' => '#1d1d1d'],
                '9' => ['background' => '#5484ed', 'foreground' => '#1d1d1d'],
                '10' => ['background' => '#51b749', 'foreground' => '#1d1d1d'],
                '11' => ['background' => '#dc2127', 'foreground' => '#1d1d1d'],
            ],
        ]);
    }

    public function settings(Request $request): Response
    {
        if ($this->authenticate($request) === null) {
            return Response::googleError(401, 'Invalid Credentials', 'authError');
        }

        return Response::json([
            'kind' => 'calendar#settings',
            'etag' => '"psvcal-settings-v1"',
            'items' => [
                ['kind' => 'calendar#setting', 'etag' => '"1"', 'id' => 'timezone', 'value' => 'UTC'],
                ['kind' => 'calendar#setting', 'etag' => '"2"', 'id' => 'format24HourTime', 'value' => 'true'],
                ['kind' => 'calendar#setting', 'etag' => '"3"', 'id' => 'weekStart', 'value' => '1'],
            ],
        ]);
    }

    private function authenticate(Request $request): ?int
    {
        $user = $this->authenticateUser($request);
        return $user !== null ? (int) $user['id'] : null;
    }

    /**
     * @return array{id: int, github_login: string, display_name: string, resolved_email: string}|null
     */
    private function authenticateUser(Request $request): ?array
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

        $login = (string) ($row['github_login'] ?? 'user');
        $email = !empty($row['email'])
            ? (string) $row['email']
            : ($login . '@users.' . $request->host());

        return [
            'id' => (int) $row['id'],
            'github_login' => $login,
            'display_name' => (string) ($row['display_name'] ?: $login),
            'resolved_email' => $email,
        ];
    }

    private function isPrimaryAlias(string $calendarId, string $userEmail): bool
    {
        $lower = strtolower(trim($calendarId));
        return $lower === 'primary'
            || $lower === 'default'
            || strcasecmp(trim($calendarId), $userEmail) === 0;
    }

    private function parseOptionalDateTime(string $raw): ?DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
