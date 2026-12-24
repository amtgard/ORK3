<?php

/**
 * "Add to calendar" for a park day: a Google Calendar link and an .ics file.
 *
 * Times carry no time zone, so a calendar shows them as local time, which is
 * how the park lists them. The ORK has no end time, so one is assumed.
 */
class ParkDayCalendar
{
    private const HOURS = 3;

    /**
     * @param array<string, mixed> $day   a row from Park::GetParkDays
     * @param string               $where its address, when it has one
     *
     * @return array{google: string, ics: string}|null null when it has no date coming up
     */
    public static function Links(array $day, string $title, string $where, string $parkUrl, ?string $from = null): ?array
    {
        $event = self::event($day, $from);
        if ($event === null || !defined('UIR')) {
            return null;
        }

        return [
            'google' => 'https://calendar.google.com/calendar/render?' . http_build_query([
                'action'   => 'TEMPLATE',
                'text'     => $title,
                'dates'    => $event['start'] . '/' . $event['end'],
                'recur'    => 'RRULE:' . $event['rule'],
                'location' => $where,
                'details'  => self::notes($parkUrl),
            ]),
            'ics' => UIR . 'ParkDay/ics/' . (int) $day['ParkDayId'],
        ];
    }

    /** The .ics file for one park day, or null when there is none to give. */
    public function Ics(int $parkDayId, ?string $from = null): ?string
    {
        global $DB;
        $DB->Clear();
        $row = $DB->DataSet(
            'SELECT d.park_id FROM ' . DB_PREFIX . 'parkday d JOIN ' . DB_PREFIX . "park p ON p.park_id = d.park_id AND p.active = 'Active'"
            . ' WHERE d.parkday_id = ' . $parkDayId
        );
        $parkId = $row && $row->Next() ? (int) $row->park_id : 0;
        $DB->Clear();
        if ($parkId === 0 || !defined('UIR')) {
            return null;
        }
        $park = ParkEmail::Park($parkId);
        foreach (Ork3::$Lib->park->GetParkDays(['ParkId' => $parkId])['ParkDays'] as $day) {
            $event = (int) $day['ParkDayId'] === $parkDayId ? self::event($day, $from) : null;
            if ($park === null || $event === null) {
                continue;
            }
            $shown = ParkEmail::Day($day, $park, $from);

            return implode("\r\n", array_map(KingdomProfile::icsFold(...), array_filter([
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'PRODID:-//ORK3//Amtgard ORK//EN',
                'CALSCALE:GREGORIAN',
                'METHOD:PUBLISH',
                'BEGIN:VEVENT',
                'UID:parkday-' . $parkDayId . '@ork3',
                'DTSTAMP:' . gmdate('Ymd\THis\Z'),
                'DTSTART:' . $event['start'],
                'DTEND:' . $event['end'],
                'RRULE:' . $event['rule'],
                'SUMMARY:' . KingdomProfile::icsEscape($shown['title']),
                $shown['where'] === '' ? '' : 'LOCATION:' . KingdomProfile::icsEscape($shown['where']),
                'DESCRIPTION:' . KingdomProfile::icsEscape(self::notes($park['url'])),
                'END:VEVENT',
                'END:VCALENDAR',
            ]))) . "\r\n";
        }

        return null;
    }

    /**
     * @param array<string, mixed> $day
     *
     * @return array{start: string, end: string, rule: string}|null
     */
    private static function event(array $day, ?string $from): ?array
    {
        $date = ork_parkday_next_occurrences($day, $from, 1)[0] ?? null;
        $start = $date === null ? false : strtotime($date . ' ' . $day['Time']);
        if ($start === false) {
            return null;
        }
        $on = strtoupper(substr((string) $day['WeekDay'], 0, 2));
        $rule = match ((string) $day['Recurrence']) {
            'weekly'        => 'FREQ=WEEKLY;BYDAY=' . $on,
            'week-of-month' => 'FREQ=MONTHLY;BYDAY=' . (int) $day['WeekOfMonth'] . $on,
            'every-x-weeks' => 'FREQ=WEEKLY;INTERVAL=' . (int) $day['WeekInterval'] . ';BYDAY=' . $on,
            'monthly'       => 'FREQ=MONTHLY;BYMONTHDAY=' . (int) $day['MonthDay'],
            default         => '',
        };

        return $rule === '' ? null : [
            'start' => date('Ymd\THis', $start),
            'end'   => date('Ymd\THis', (int) strtotime('+' . self::HOURS . ' hours', $start)),
            'rule'  => $rule,
        ];
    }

    private static function notes(string $parkUrl): string
    {
        return 'The end time is a guess. Times and places can change, so check the park page: ' . $parkUrl;
    }
}
