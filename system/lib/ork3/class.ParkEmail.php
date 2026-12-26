<?php

/**
 * A player's details for a designed email (EmailRender): their park, its
 * schedule and officers, and the links they may need.
 *
 * Everything here is already public on the park page.
 */
class ParkEmail
{
    private const MAX_DAYS = 4;
    private const MAX_EVENTS = 20;

    private const PURPOSES = [
        'park-day'         => 'Park Day',
        'fighter-practice' => 'Fighter Practice',
        'arts-day'         => 'Arts & Sciences Day',
        'other'            => 'Gathering',
    ];

    /** What each officer can help a new player with. */
    private const OFFICERS = [
        'Monarch'        => 'leads the park',
        'Regent'         => 'looks after arts, crafts and culture',
        'Prime Minister' => 'keeps the records and sign-ins',
        'Champion'       => 'runs the battlefield',
        'GMR'            => 'knows the rules inside out',
    ];

    /**
     * A player and their park, for a design. What the ORK does not have is left blank.
     * Park days and events start tomorrow: today's park day may be the one they registered at, or over by the time they read it.
     *
     * @param bool $park whether to read the park's days, officers and events (EmailRender::UsesPark)
     *
     * @return array<string, mixed>|null null when the player cannot be read
     */
    public static function Data(int $mundaneId, bool $park = true): ?array
    {
        global $DB;
        $from = date('Y-m-d', strtotime('+1 day'));
        $DB->Clear();
        $row = $DB->DataSet(
            'SELECT m.persona, m.username, m.waivered, m.park_id, k.kingdom_id, k.name AS kingdom_name, k.has_heraldry'
            . ' FROM ' . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE m.mundane_id = ' . $mundaneId
        );
        if (!defined('UIR') || !$row || !$row->Next()) {
            return null;
        }
        $parkId = (int) $row->park_id;
        $kingdomId = (int) $row->kingdom_id;
        $name = (string) $row->kingdom_name;
        $data = [
            'persona'  => trim((string) $row->persona),
            'username' => (string) $row->username,
            'waivered' => (int) $row->waivered === 1,
            'links'    => self::links($mundaneId),
        ];
        if ($kingdomId > 0) {
            $data['kingdom'] = [
                'name'     => $name,
                'in'       => preg_match('/^(Kingdom|Principality|Empire) of /', $name) === 1 ? 'the ' . $name : $name,
                'url'      => UIR . 'Kingdom/profile/' . $kingdomId,
                'heraldry' => (int) $row->has_heraldry === 1 ? Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => 'Kingdom', 'Id' => $kingdomId])['Url'] : '',
            ];
        }
        $DB->Clear();
        $where = $parkId > 0 ? self::Park($parkId) : null;
        if ($where !== null) {
            $data['park'] = $where;
            if ($park) {
                $data['days'] = self::days($parkId, $where, $from);
                $data['officers'] = self::officers($parkId, $mundaneId);
            }
        }
        if ($park && $kingdomId > 0) {
            $data['events'] = self::events($kingdomId, $from);
        }

        return $data + self::Blank();
    }

    /**
     * Nobody in particular: every detail is there, and empty.
     *
     * @return array<string, mixed>
     */
    public static function Blank(): array
    {
        return [
            'persona'  => '',
            'username' => '',
            'waivered' => false,
            'kingdom'  => ['name' => '', 'in' => '', 'url' => '', 'heraldry' => ''],
            'links'    => self::links(0),
            'park'     => ['name' => '', 'url' => '', 'place' => '', 'address' => '', 'map' => '', 'website' => '', 'directions' => '', 'heraldry' => ''],
            'days'     => [],
            'officers' => [],
            'events'   => [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function days(int $parkId, array $park, string $from): array
    {
        $days = [];
        foreach (Ork3::$Lib->park->GetParkDays(['ParkId' => $parkId])['ParkDays'] as $day) {
            $days[] = self::Day($day, $park, $from);
        }
        // Soonest first; a day with no date coming up goes last.
        usort($days, static fn (array $a, array $b): int => ($a['next'][0] ?? '9999') <=> ($b['next'][0] ?? '9999'));

        return array_slice($days, 0, self::MAX_DAYS);
    }

    /** @return list<array{role: string, persona: string, does: string}> without the player themselves */
    private static function officers(int $parkId, int $mundaneId): array
    {
        $officers = [];
        foreach (Ork3::$Lib->park->GetOfficers(['ParkId' => $parkId, 'Token' => ''])['Officers'] as $o) {
            $persona = trim((string) $o['Persona']);
            if ($persona !== '' && isset(self::OFFICERS[$o['OfficerRole']]) && (int) $o['MundaneId'] !== $mundaneId) {
                $officers[] = ['role' => $o['OfficerRole'], 'persona' => $persona, 'does' => self::OFFICERS[$o['OfficerRole']]];
            }
        }

        return $officers;
    }

    /** @return list<array{name: string, date: string, host: string, link: string}> published events only */
    private static function events(int $kingdomId, string $from): array
    {
        global $DB;
        $DB->Clear();
        $DB->from_date = $from;
        $rows = $DB->DataSet(
            'SELECT e.event_id, e.name, p.name AS park_name, cd.event_calendardetail_id, cd.event_start, cd.event_end'
            . ' FROM ' . DB_PREFIX . 'event e'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id'
            . ' WHERE e.kingdom_id = ' . $kingdomId . " AND e.status = 'published' AND cd.event_start >= :from_date"
            . ' AND cd.event_start < CURDATE() + INTERVAL 6 MONTH ORDER BY cd.event_start, e.name LIMIT ' . self::MAX_EVENTS
        );
        $events = [];
        while ($rows && $rows->Next()) {
            $start = substr((string) $rows->event_start, 0, 10);
            $end = substr((string) $rows->event_end, 0, 10);
            $events[] = [
                'name' => (string) $rows->name,
                'date' => self::shortDate($start) . ($end > $start ? ' to ' . self::shortDate($end) : ''),
                'host' => (string) $rows->park_name,
                'link' => UIR . 'Event/detail/' . (int) $rows->event_id . '/' . (int) $rows->event_calendardetail_id,
            ];
        }
        $DB->Clear();

        return $events;
    }

    /**
     * A made-up player and park, to preview a design with.
     *
     * @return array<string, mixed>
     */
    public static function Sample(): array
    {
        $park = [
            'name' => 'Ravenmoor', 'url' => UIR . 'Atlas', 'place' => 'Springfield, IL', 'address' => '1200 Lakeview Dr, Springfield, IL, 62704',
            'map' => 'https://maps.google.com/maps?q=Springfield%2C%20IL', 'website' => 'https://www.amtgard.com/', 'heraldry' => HTTP_ASSETS . 'images/favicon-192x192.png',
            'directions' => 'Park in the north lot and walk past the playground. We set up under the big oaks, look for the banners.',
        ];
        $day = ['ParkDayId' => 0, 'Recurrence' => 'weekly', 'WeekDay' => 'Saturday', 'WeekOfMonth' => 0, 'MonthDay' => 0, 'StartDate' => '', 'WeekInterval' => 0,
            'Time' => '13:00:00', 'Purpose' => 'park-day', 'Description' => '', 'Address' => '', 'City' => '', 'Province' => '', 'PostalCode' => '',
            'Location' => '', 'MapUrl' => '', 'Online' => 0];
        $practice = ['WeekDay' => 'Wednesday', 'Time' => '18:00:00', 'Purpose' => 'fighter-practice', 'Description' => 'Ditching and drills',
            'Address' => '400 Main St', 'City' => 'Springfield', 'Province' => 'IL'] + $day;
        $from = date('Y-m-d', strtotime('+1 day'));
        $days = [self::Day($day, $park, $from), self::Day($practice, $park, $from)];
        usort($days, static fn (array $a, array $b): int => $a['next'][0] <=> $b['next'][0]);
        $officers = [];
        foreach (['Monarch' => 'Aldric Stormcrow', 'Regent' => 'Mira of the Fens', 'Prime Minister' => 'Tobin Quill'] as $role => $persona) {
            $officers[] = ['role' => $role, 'persona' => $persona, 'does' => self::OFFICERS[$role]];
        }

        return [
            'persona'  => 'Rowan Ashfall',
            'username' => 'rowan@example.com',
            'waivered' => false,
            'kingdom'  => ['name' => 'Kingdom of the Silver Vale', 'in' => 'the Kingdom of the Silver Vale', 'url' => UIR . 'Atlas',
                'heraldry' => HTTP_ASSETS . 'images/favicon-192x192.png'],
            'links'    => self::links(0),
            'park'     => $park,
            'days'     => $days,
            'officers' => $officers,
            'events'   => array_map(static fn (array $e): array => [
                'name' => $e[0], 'date' => self::shortDate(date('Y-m-d', strtotime($e[1]))), 'host' => $e[2], 'link' => UIR . 'Atlas',
            ], [['Winter Feast', '+3 weeks', 'Ravenmoor'], ['Kingdom Coronation', '+6 weeks', ''], ['Banner Wars', '+10 weeks', 'Oakhold']]),
        ];
    }

    /** @return array<string, string>|null */
    public static function Park(int $parkId): ?array
    {
        $park = Ork3::$Lib->park->GetParkDetails(['ParkId' => $parkId]);
        if (empty($park['ParkId'])) {
            return null;
        }
        $address = self::address($park);

        return [
            'name'       => (string) $park['ParkName'],
            'url'        => UIR . 'Park/profile/' . $parkId,
            'place'      => implode(', ', array_filter([trim((string) $park['City']), trim((string) $park['Province'])])),
            'address'    => $address,
            'map'        => self::mapUrl($park, $address),
            'website'    => self::webUrl((string) $park['Url']),
            'directions' => self::plain((string) $park['Directions'], 280),
            'heraldry'   => empty($park['HasHeraldry']) ? '' : Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => 'Park', 'Id' => $parkId])['Url'],
        ];
    }

    /**
     * One park day as shown in the email.
     *
     * @param array<string, mixed> $day  a row from Park::GetParkDays
     * @param array<string, mixed> $park Park(); its place is used when the day has none of its own
     *
     * @return array{title: string, calendar: array{google: string, ics: string}|null, when: string, what: string, note: string, next: list<string>, where: string, map: string, online: bool}
     */
    public static function Day(array $day, array $park, ?string $from = null): array
    {
        $weekDay = (string) $day['WeekDay'];
        $weeks = (int) $day['WeekInterval'];
        $when = match ((string) $day['Recurrence']) {
            'weekly'        => 'Every ' . $weekDay,
            'week-of-month' => 'Every ' . self::ordinal((int) $day['WeekOfMonth']) . ' ' . $weekDay,
            'every-x-weeks' => $weeks === 2 ? 'Every other ' . $weekDay : 'Every ' . $weeks . ' weeks on ' . $weekDay,
            'monthly'       => 'Monthly on the ' . self::ordinal((int) $day['MonthDay']),
            default         => '',
        };
        $time = strtotime((string) $day['Time']);
        $online = !empty($day['Online']);
        $address = self::address($day);
        $map = self::mapUrl($day, $address);
        if ($address === '' && $map === '') {
            $address = $park['address'];
            $map = $park['map'];
        }

        $what = self::PURPOSES[$day['Purpose']] ?? 'Park Day';
        $title = $park['name'] . ' ' . $what;
        $where = $online ? '' : $address;

        return [
            'title'  => $title,
            'calendar' => ParkDayCalendar::Links($day, $title, $where, $park['url'], $from),
            'when'   => $when . ($time === false ? '' : ' at ' . date('g:i A', $time)),
            'what'   => $what,
            'note'   => self::plain((string) $day['Description'], 80),
            'next'   => ork_parkday_next_occurrences($day, $from),
            'where'  => $where,
            'map'    => $online ? '' : $map,
            'online' => $online,
        ];
    }

    /**
     * @param array<string, mixed> $w
     *
     * @return list<string>
     */
    public static function ScheduleText(array $w): array
    {
        $park = $w['park'];
        $out = [];
        foreach ($w['days'] as $day) {
            $out[] = '* ' . $day['what'] . ($day['note'] === '' ? '' : ' (' . $day['note'] . ')') . ': ' . $day['when'];
            if ($day['next'] !== []) {
                $out[] = '  Next: ' . implode(' and ', array_map(self::shortDate(...), $day['next']));
            }
            $out[] = $day['online'] ? '  Online' : '  ' . trim($day['where'] . ' ' . $day['map']);
            if ($day['calendar'] !== null) {
                $out[] = '  Add to calendar: ' . $day['calendar']['ics'];
            }
        }
        if ($w['days'] === []) {
            $out[] = 'No regular park day is listed yet. Check the park page, or ask an officer when they next meet.';
            $out[] = trim($park['address'] . ' ' . $park['map']);
        }
        if ($park['directions'] !== '') {
            $out[] = 'Finding us: ' . $park['directions'];
        }
        $out[] = 'Park page: ' . $park['url'];
        if ($park['website'] !== '') {
            $out[] = 'Park website: ' . $park['website'];
        }

        return $out;
    }

    /** Officer-written text (Markdown, sometimes HTML) as one plain paragraph. */
    public static function plain(string $text, int $max): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/^\s*(#{1,6}|>|[-*+])\s+/mu', '', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(['**', '__', '`'], '', $text)));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);

        return rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max), ' ,.;:') . '...';
    }

    /** @return array<string, string> */
    private static function links(int $mundaneId): array
    {
        return [
            'logo'     => HTTP_ASSETS . 'images/favicon-192x192.png',
            'profile'  => UIR . 'Player/profile/' . $mundaneId,
            'prefs'    => UIR . 'Player/profile/' . $mundaneId . '&email_preferences=1',
            'password' => UIR . 'Login/forgotpassword',
            'atlas'    => UIR . 'Atlas',
            'basics'   => 'https://www.amtgard.com/learn-the-basics',
            'rules'    => 'https://www.amtgard.com/documents',
            'wiki'     => 'https://wiki.amtgard.com/',
        ];
    }

    public static function shortDate(string $date): string
    {
        return date('D, M j', (int) strtotime($date));
    }

    /** @param array<string, mixed> $place a park or park day */
    private static function address(array $place): string
    {
        $street = trim((string) $place['Address']);
        $city = trim((string) $place['City']);
        if ($city !== '' && stripos($street, $city) !== false) {
            return $street;
        }

        return implode(', ', array_filter([$street, $city, trim((string) $place['Province']), trim((string) $place['PostalCode'])]));
    }

    /** @param array<string, mixed> $place a park or park day */
    private static function mapUrl(array $place, string $address): string
    {
        $location = json_decode(stripslashes((string) $place['Location']));
        $point = $location->location ?? $location->bounds->northeast ?? null;
        if (is_numeric($point->lat ?? null) && is_numeric($point->lng ?? null)) {
            return 'https://maps.google.com/maps?q=' . (float) $point->lat . ',' . (float) $point->lng;
        }

        return self::webUrl((string) $place['MapUrl'])
            ?: ($address === '' ? '' : 'https://maps.google.com/maps?q=' . rawurlencode($address));
    }

    /** An officer-entered link, or '' unless it is a web address. */
    private static function webUrl(string $url): string
    {
        $url = trim($url);

        return preg_match('#^https?://#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
    }

    private static function ordinal(int $n): string
    {
        return date('jS', (int) mktime(0, 0, 0, 1, max(1, min(31, $n)), 2000));
    }
}
