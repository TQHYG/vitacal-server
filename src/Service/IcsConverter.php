<?php

declare(strict_types=1);

namespace PsvCal\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Bidirectional converter between iCalendar (.ics via sabre/vobject)
 * and Google Calendar API v3 Event objects.
 */
final class IcsConverter
{
    /**
     * Parses an ICS payload into Google Calendar API v3 Event arrays.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseIcsToGoogleEvents(
        string $icsData,
        string $calendarId,
        bool $singleEvents = false,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null,
        ?string $etag = null
    ): array {
        $vcal = Reader::read($icsData, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        if (!$vcal instanceof VCalendar) {
            return [];
        }

        if ($singleEvents) {
            $expandStart = $timeMin ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 month');
            $expandEnd = $timeMax ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+6 months');
            try {
                $vcal = $vcal->expand($expandStart, $expandEnd);
            } catch (\Throwable) {
                // Fall back to unexpanded VCalendar if malformed RRULE is encountered
            }
        }

        $events = [];
        if (!isset($vcal->VEVENT)) {
            return [];
        }

        foreach ($vcal->VEVENT as $vevent) {
            if (!$vevent instanceof VEvent) {
                continue;
            }
            $mapped = $this->veventToGoogle($vevent, $calendarId, $etag);
            if ($mapped === null) {
                continue;
            }
            if (!$this->matchesTimeWindow($vevent, $timeMin, $timeMax)) {
                continue;
            }
            $events[] = $mapped;
        }

        return $events;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function veventToGoogle(VEvent $vevent, string $calendarId, ?string $etag = null): ?array
    {
        if (!isset($vevent->DTSTART)) {
            return null;
        }

        $uid = isset($vevent->UID) ? (string) $vevent->UID : sha1($vevent->serialize());
        $recurrenceId = isset($vevent->{'RECURRENCE-ID'}) ? (string) $vevent->{'RECURRENCE-ID'} : '';
        $eventId = self::encodeEventId($uid, $recurrenceId);

        $isAllDay = !$vevent->DTSTART->hasTime();
        $startDt = $vevent->DTSTART->getDateTime();

        if (isset($vevent->DTEND)) {
            $endDt = $vevent->DTEND->getDateTime();
        } elseif (isset($vevent->DURATION)) {
            $interval = Reader::parseDuration((string) $vevent->DURATION);
            $endDt = $startDt->add($interval);
        } else {
            $endDt = $isAllDay ? $startDt->modify('+1 day') : $startDt->modify('+1 hour');
        }

        $start = $isAllDay
            ? ['date' => $startDt->format('Y-m-d')]
            : ['dateTime' => $startDt->format(DateTimeInterface::RFC3339)];

        $end = $isAllDay
            ? ['date' => $endDt->format('Y-m-d')]
            : ['dateTime' => $endDt->format(DateTimeInterface::RFC3339)];

        $statusRaw = strtoupper(isset($vevent->STATUS) ? (string) $vevent->STATUS : 'CONFIRMED');
        $status = match ($statusRaw) {
            'TENTATIVE' => 'tentative',
            'CANCELLED' => 'cancelled',
            default => 'confirmed',
        };

        $nowIso = gmdate('Y-m-d\TH:i:s.000\Z');
        $created = isset($vevent->CREATED)
            ? $vevent->CREATED->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z')
            : $nowIso;
        $updated = isset($vevent->{'LAST-MODIFIED'})
            ? $vevent->{'LAST-MODIFIED'}->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z')
            : (isset($vevent->DTSTAMP)
                ? $vevent->DTSTAMP->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z')
                : $nowIso);

        $item = [
            'kind' => 'calendar#event',
            'etag' => $etag !== null && $etag !== '' ? $etag : '"' . sha1($uid . '|' . $updated) . '"',
            'id' => $eventId,
            'status' => $status,
            'created' => $created,
            'updated' => $updated,
            'summary' => isset($vevent->SUMMARY) ? (string) $vevent->SUMMARY : '(No title)',
            'description' => isset($vevent->DESCRIPTION) ? (string) $vevent->DESCRIPTION : '',
            'location' => isset($vevent->LOCATION) ? (string) $vevent->LOCATION : '',
            'creator' => ['email' => $calendarId . '@vitacal.tqhyg.net'],
            'organizer' => ['email' => $calendarId . '@vitacal.tqhyg.net', 'self' => true],
            'start' => $start,
            'end' => $end,
            'iCalUID' => $uid,
            'sequence' => isset($vevent->SEQUENCE) ? (int) (string) $vevent->SEQUENCE : 0,
        ];

        if (isset($vevent->RRULE)) {
            $item['recurrence'] = ['RRULE:' . (string) $vevent->RRULE];
        }

        return $item;
    }

    /**
     * Builds an iCalendar (.ics) string from a Google Calendar API v3 Event payload.
     *
     * @param array<string, mixed> $googleEvent
     * @return array{uid: string, ics: string}
     */
    public function googleEventToIcs(array $googleEvent, ?string $forcedUid = null): array
    {
        $uid = $forcedUid
            ?? (is_string($googleEvent['iCalUID'] ?? null) && $googleEvent['iCalUID'] !== ''
                ? $googleEvent['iCalUID']
                : bin2hex(random_bytes(16)) . '@vitacal.tqhyg.net');

        $vcal = new VCalendar([
            'PRODID' => '-//PSVCal//PS Vita Calendar Bridge//EN',
            'VERSION' => '2.0',
        ]);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $props = [
            'UID' => $uid,
            'DTSTAMP' => $now,
            'LAST-MODIFIED' => $now,
            'SUMMARY' => (string) ($googleEvent['summary'] ?? ''),
            'STATUS' => match (strtolower((string) ($googleEvent['status'] ?? 'confirmed'))) {
                'tentative' => 'TENTATIVE',
                'cancelled' => 'CANCELLED',
                default => 'CONFIRMED',
            },
        ];

        if (!empty($googleEvent['description'])) {
            $props['DESCRIPTION'] = (string) $googleEvent['description'];
        }
        if (!empty($googleEvent['location'])) {
            $props['LOCATION'] = (string) $googleEvent['location'];
        }

        $vevent = $vcal->add('VEVENT', $props);

        $this->applyGoogleDate($vevent, 'DTSTART', $googleEvent['start'] ?? []);
        $this->applyGoogleDate($vevent, 'DTEND', $googleEvent['end'] ?? []);

        if (isset($googleEvent['recurrence']) && is_array($googleEvent['recurrence'])) {
            foreach ($googleEvent['recurrence'] as $rule) {
                if (is_string($rule) && str_starts_with(strtoupper($rule), 'RRULE:')) {
                    $vevent->add('RRULE', substr($rule, 6));
                }
            }
        }

        return [
            'uid' => $uid,
            'ics' => $vcal->serialize(),
        ];
    }

    /**
     * @param mixed $dateSpec
     */
    private function applyGoogleDate(VEvent $vevent, string $propName, mixed $dateSpec): void
    {
        if (!is_array($dateSpec)) {
            return;
        }
        if (!empty($dateSpec['date']) && is_string($dateSpec['date'])) {
            $dt = new DateTimeImmutable($dateSpec['date'], new DateTimeZone('UTC'));
            $vevent->add($propName, $dt->format('Ymd'), ['VALUE' => 'DATE']);
            return;
        }
        if (!empty($dateSpec['dateTime']) && is_string($dateSpec['dateTime'])) {
            $dt = (new DateTimeImmutable($dateSpec['dateTime']))->setTimezone(new DateTimeZone('UTC'));
            $vevent->add($propName, $dt);
        }
    }

    private function matchesTimeWindow(
        VEvent $vevent,
        ?DateTimeImmutable $timeMin,
        ?DateTimeImmutable $timeMax
    ): bool {
        if ($timeMin === null && $timeMax === null) {
            return true;
        }
        $start = $vevent->DTSTART->getDateTime();
        $end = isset($vevent->DTEND) ? $vevent->DTEND->getDateTime() : $start;

        // Recurring master events may start before timeMin yet still recur into the window
        if (isset($vevent->RRULE)) {
            if ($timeMax !== null && $start > $timeMax) {
                return false;
            }
            $rrule = (string) $vevent->RRULE;
            if ($timeMin !== null && preg_match('/(?:^|;)UNTIL=([0-9T]+Z?)/i', $rrule, $m) === 1) {
                try {
                    $until = new DateTimeImmutable($m[1], new DateTimeZone('UTC'));
                    if ($until < $timeMin) {
                        return false;
                    }
                } catch (\Throwable) {
                    // Keep recurring event if UNTIL cannot be parsed
                }
            }
            return true;
        }

        if ($timeMin !== null && $end < $timeMin) {
            return false;
        }
        if ($timeMax !== null && $start > $timeMax) {
            return false;
        }
        return true;
    }

    /**
     * Splits a multi-event VCALENDAR (such as an ICS subscription) into individual
     * RFC 4791 CalDAV object resources grouped by UID (including referenced VTIMEZONEs).
     *
     * @return array<int, array{uid: string, resource_id: string, etag: string, ics: string}>
     */
    public function splitIcsByUid(
        string $icsData,
        ?DateTimeImmutable $timeMin = null,
        ?DateTimeImmutable $timeMax = null
    ): array {
        if (trim($icsData) === '') {
            return [];
        }

        try {
            $vcal = Reader::read($icsData, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (\Throwable) {
            return [];
        }

        if (!$vcal instanceof VCalendar || !isset($vcal->VEVENT)) {
            return [];
        }

        $timezones = [];
        if (isset($vcal->VTIMEZONE)) {
            foreach ($vcal->VTIMEZONE as $vtz) {
                $tzid = isset($vtz->TZID) ? (string) $vtz->TZID : '';
                if ($tzid !== '') {
                    $timezones[$tzid] = $vtz;
                }
            }
        }

        /** @var array<string, array<int, VEvent>> $groups */
        $groups = [];
        foreach ($vcal->VEVENT as $vevent) {
            if (!$vevent instanceof VEvent || !isset($vevent->DTSTART)) {
                continue;
            }
            $uid = isset($vevent->UID) && trim((string) $vevent->UID) !== ''
                ? trim((string) $vevent->UID)
                : sha1($vevent->serialize());
            $groups[$uid][] = $vevent;
        }

        $resources = [];
        foreach ($groups as $uid => $vevents) {
            if ($timeMin !== null || $timeMax !== null) {
                $matched = false;
                foreach ($vevents as $ve) {
                    if ($this->matchesTimeWindow($ve, $timeMin, $timeMax)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            }

            $singleCal = new VCalendar([
                'PRODID' => '-//VitaCal//PS Vita Calendar Bridge//EN',
                'VERSION' => '2.0',
                'CALSCALE' => 'GREGORIAN',
            ]);

            $referencedTzids = [];
            foreach ($vevents as $ve) {
                foreach (['DTSTART', 'DTEND', 'RECURRENCE-ID', 'EXDATE', 'RDATE'] as $propName) {
                    if (isset($ve->$propName)) {
                        foreach ($ve->select($propName) as $prop) {
                            $tzParam = $prop['TZID'] ?? null;
                            if ($tzParam !== null) {
                                $referencedTzids[(string) $tzParam] = true;
                            }
                        }
                    }
                }
            }

            foreach (array_keys($referencedTzids) as $tzid) {
                if (isset($timezones[$tzid])) {
                    $singleCal->add(clone $timezones[$tzid]);
                }
            }

            foreach ($vevents as $ve) {
                $singleCal->add(clone $ve);
            }

            $serialized = $singleCal->serialize();
            $resources[] = [
                'uid' => $uid,
                'resource_id' => self::safeResourceId($uid),
                'etag' => '"' . sha1($serialized) . '"',
                'ics' => $serialized,
            ];
        }

        return $resources;
    }

    /**
     * Extracts the primary VEVENT UID from a raw iCalendar payload.
     */
    public function extractPrimaryUid(string $icsData, string $fallbackUid): string
    {
        try {
            $vcal = Reader::read($icsData, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
            if ($vcal instanceof VCalendar && isset($vcal->VEVENT)) {
                foreach ($vcal->VEVENT as $vevent) {
                    if ($vevent instanceof VEvent && isset($vevent->UID)) {
                        $uid = trim((string) $vevent->UID);
                        if ($uid !== '') {
                            return $uid;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to regex extraction
        }

        if (preg_match('/^UID(?:;[^:]*)?:([^\r\n]+)/mi', $icsData, $m) === 1) {
            $uid = trim($m[1]);
            if ($uid !== '') {
                return $uid;
            }
        }

        return $fallbackUid;
    }

    /**
     * Extracts indexed metadata (UID, UTC start/end bounds, recurring flag) from a single CalDAV ICS resource.
     *
     * @return array{uid: string, dtstart_utc: ?string, dtend_utc: ?string, is_recurring: bool}
     */
    public function extractCalDavResourceMeta(string $icsData, string $fallbackUid): array
    {
        $uid = $fallbackUid;
        $minStart = null;
        $maxEnd = null;
        $isRecurring = false;

        try {
            $vcal = Reader::read($icsData, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
            if ($vcal instanceof VCalendar && isset($vcal->VEVENT)) {
                foreach ($vcal->VEVENT as $vevent) {
                    if (!$vevent instanceof VEvent) {
                        continue;
                    }
                    if (isset($vevent->UID) && trim((string) $vevent->UID) !== '') {
                        $uid = trim((string) $vevent->UID);
                    }
                    if (isset($vevent->RRULE) || isset($vevent->RDATE)) {
                        $isRecurring = true;
                    }
                    if (!isset($vevent->DTSTART)) {
                        continue;
                    }
                    $start = $vevent->DTSTART->getDateTime()->setTimezone(new DateTimeZone('UTC'));
                    if (isset($vevent->DTEND)) {
                        $end = $vevent->DTEND->getDateTime()->setTimezone(new DateTimeZone('UTC'));
                    } elseif (isset($vevent->DURATION)) {
                        $end = $start->add(Reader::parseDuration((string) $vevent->DURATION));
                    } else {
                        $end = !$vevent->DTSTART->hasTime() ? $start->modify('+1 day') : $start->modify('+1 hour');
                    }

                    if ($minStart === null || $start < $minStart) {
                        $minStart = $start;
                    }
                    if ($maxEnd === null || $end > $maxEnd) {
                        $maxEnd = $end;
                    }
                }
            }
        } catch (\Throwable) {
            $uid = $this->extractPrimaryUid($icsData, $fallbackUid);
        }

        return [
            'uid' => $uid,
            'dtstart_utc' => $minStart?->format('Y-m-d\TH:i:s\Z'),
            'dtend_utc' => $maxEnd?->format('Y-m-d\TH:i:s\Z'),
            'is_recurring' => $isRecurring,
        ];
    }

    /**
     * Checks whether a cached single-event ICS resource intersects an optional [timeMin, timeMax] window.
     */
    public function matchesRawIcsTimeWindow(
        string $icsData,
        ?DateTimeImmutable $timeMin,
        ?DateTimeImmutable $timeMax
    ): bool {
        if ($timeMin === null && $timeMax === null) {
            return true;
        }

        try {
            $vcal = Reader::read($icsData, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (\Throwable) {
            return true;
        }

        if (!$vcal instanceof VCalendar || !isset($vcal->VEVENT)) {
            return false;
        }

        foreach ($vcal->VEVENT as $vevent) {
            if ($vevent instanceof VEvent && isset($vevent->DTSTART) && $this->matchesTimeWindow($vevent, $timeMin, $timeMax)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Produces a URL-path-safe CalDAV resource stem (without .ics) from a UID.
     */
    public static function safeResourceId(string $uid): string
    {
        $trimmed = trim($uid);
        if (
            $trimmed !== ''
            && strlen($trimmed) <= 180
            && !str_contains($trimmed, '..')
            && preg_match('/^[A-Za-z0-9._@-]+$/', $trimmed) === 1
        ) {
            return $trimmed;
        }

        return self::encodeEventId($trimmed !== '' ? $trimmed : sha1(random_bytes(8)));
    }

    /**
     * Google event IDs allow base32hex / [a-v0-9] cleanly; encode UID safely.
     */
    public static function encodeEventId(string $uid, string $recurrenceId = ''): string
    {
        $raw = $recurrenceId !== '' ? $uid . '|' . $recurrenceId : $uid;
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
