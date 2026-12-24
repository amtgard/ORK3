<?php

/**
 * The email a new player gets once, when they register or an officer registers
 * them. Most have just had their first day, so it is about coming back: when
 * the park next meets, what to try, who to ask, and how to sign in.
 *
 * Sent for registrations made on the site (Model_Player), not for players
 * created through the public API or an import.
 */
class WelcomeEmail
{
    private const TEMPLATE = DIR_TEMPLATE . 'revised-frontend/email/welcome.tpl';

    private const MAX_DAYS = 4;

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
     * Queue the welcome for a new player. Never throws: they are registered
     * whether or not it can be sent.
     *
     * @param bool $selfRegistered they filled in the form and chose their own password
     */
    public function Queue(int $mundaneId, bool $selfRegistered): bool
    {
        try {
            $data = defined('UIR') ? $this->data($mundaneId, $selfRegistered) : null;
            if ($data === null) {
                return false;
            }
            $message = self::Compose($data);

            return Ork3::$Lib->mailqueue->Add(
                $mundaneId,
                'welcome',
                $message['subject'],
                $message['html'],
                $message['text'],
                'welcome:' . $mundaneId
            );
        } catch (\Throwable $e) {
            error_log('Welcome email for player ' . $mundaneId . ' not queued: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, mixed> $w what data() returns
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function Compose(array $w): array
    {
        ob_start();
        try {
            include self::TEMPLATE;
        } finally {
            $html = (string) ob_get_clean();
        }

        return ['subject' => 'Welcome to Amtgard, ' . $w['persona'] . '! Here\'s what\'s next', 'html' => $html, 'text' => self::text($w)];
    }

    /**
     * One park day as shown in the email.
     *
     * @param array<string, mixed>                $day  a row from Park::GetParkDays
     * @param array{address: string, map: string} $park used when the day has no place of its own
     *
     * @return array{when: string, what: string, note: string, next: list<string>, where: string, map: string, online: bool}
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
            ['address' => $address, 'map' => $map] = $park;
        }

        return [
            'when'   => $when . ($time === false ? '' : ' at ' . date('g:i A', $time)),
            'what'   => self::PURPOSES[$day['Purpose']] ?? 'Park Day',
            'note'   => self::plain((string) $day['Description'], 80),
            'next'   => ork_parkday_next_occurrences($day, $from),
            'where'  => $online ? '' : $address,
            'map'    => $online ? '' : $map,
            'online' => $online,
        ];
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

    /** @return array<string, mixed>|null null when the player or their park cannot be read */
    private function data(int $mundaneId, bool $selfRegistered): ?array
    {
        global $DB;
        $DB->Clear();
        $row = $DB->DataSet(
            'SELECT m.persona, m.username, m.waivered, m.park_id, k.kingdom_id, k.name AS kingdom_name'
            . ' FROM ' . DB_PREFIX . 'mundane m JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE m.mundane_id = ' . $mundaneId
        );
        if (!$row || !$row->Next()) {
            return null;
        }
        $player = [
            'persona'  => trim((string) $row->persona),
            'username' => (string) $row->username,
            'waivered' => (int) $row->waivered === 1,
        ];
        $parkId = (int) $row->park_id;
        $name = (string) $row->kingdom_name;
        $kingdom = ['name' => $name, 'in' => preg_match('/^(Kingdom|Principality|Empire) of /', $name) === 1 ? 'the ' . $name : $name, 'url' => UIR . 'Kingdom/profile/' . (int) $row->kingdom_id];
        $DB->Clear();

        $park = Ork3::$Lib->park->GetParkDetails(['ParkId' => $parkId]);
        if (empty($park['ParkId'])) {
            return null;
        }
        $address = self::address($park);
        $map = self::mapUrl($park, $address);
        $days = [];
        // From tomorrow: today's park day is probably the one they registered at.
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        foreach (Ork3::$Lib->park->GetParkDays(['ParkId' => $parkId])['ParkDays'] as $day) {
            $days[] = self::Day($day, ['address' => $address, 'map' => $map], $tomorrow);
        }
        // Soonest first; a day with no date coming up goes last.
        usort($days, static fn (array $a, array $b): int => ($a['next'][0] ?? '9999') <=> ($b['next'][0] ?? '9999'));

        $officers = [];
        foreach (Ork3::$Lib->park->GetOfficers(['ParkId' => $parkId, 'Token' => ''])['Officers'] as $o) {
            $persona = trim((string) $o['Persona']);
            if ($persona !== '' && isset(self::OFFICERS[$o['OfficerRole']]) && (int) $o['MundaneId'] !== $mundaneId) {
                $officers[] = ['role' => $o['OfficerRole'], 'persona' => $persona, 'does' => self::OFFICERS[$o['OfficerRole']]];
            }
        }

        return $player + [
            'self'     => $selfRegistered,
            'park'     => [
                'name'       => (string) $park['ParkName'],
                'url'        => UIR . 'Park/profile/' . $parkId,
                'place'      => implode(', ', array_filter([trim((string) $park['City']), trim((string) $park['Province'])])),
                'address'    => $address,
                'map'        => $map,
                'website'    => self::webUrl((string) $park['Url']),
                'directions' => self::plain((string) $park['Directions'], 280),
                'heraldry'   => empty($park['HasHeraldry']) ? '' : Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => 'Park', 'Id' => $parkId])['Url'],
            ],
            'kingdom'  => $kingdom,
            'days'     => array_slice($days, 0, self::MAX_DAYS),
            'officers' => $officers,
            'links'    => [
                'logo'     => HTTP_ASSETS . 'images/favicon-192x192.png',
                'profile'  => UIR . 'Player/profile/' . $mundaneId,
                'prefs'    => UIR . 'Player/profile/' . $mundaneId . '&email_preferences=1',
                'password' => UIR . 'Login/forgotpassword',
                'basics'   => 'https://www.amtgard.com/learn-the-basics',
                'rules'    => 'https://www.amtgard.com/documents',
                'wiki'     => 'https://wiki.amtgard.com/',
            ],
        ];
    }

    /** @param array<string, mixed> $w */
    private static function text(array $w): string
    {
        $park = $w['park'];
        $out = ['Welcome to Amtgard, ' . $w['persona'] . '!', ''];
        $out[] = 'We\'re glad you found ' . $park['name'] . ' in ' . $w['kingdom']['in'] . '. You\'re one of us now. Here\'s when we play next, and a few ways to make the game your own.';
        $out[] = '';
        $out[] = 'NEXT AT ' . mb_strtoupper($park['name']);
        foreach ($w['days'] as $day) {
            $out[] = '* ' . $day['what'] . ($day['note'] === '' ? '' : ' (' . $day['note'] . ')') . ': ' . $day['when'];
            if ($day['next'] !== []) {
                $out[] = '  Next: ' . implode(' and ', array_map(self::shortDate(...), $day['next']));
            }
            $out[] = $day['online'] ? '  Online' : '  ' . trim($day['where'] . ' ' . $day['map']);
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
        $out[] = '';
        $out[] = 'WHERE TO GO FROM HERE';
        foreach (self::Steps($w) as $i => [$title, $detail]) {
            $out[] = ($i + 1) . '. ' . $title . ' ' . $detail;
        }
        if ($w['officers'] !== []) {
            $out[] = '';
            $out[] = 'PEOPLE TO KNOW (ask them anything)';
            foreach ($w['officers'] as $o) {
                $out[] = '* ' . $o['persona'] . ', ' . $o['role'] . ': ' . $o['does'];
            }
        }
        $out[] = '';
        $out[] = 'THE BASICS, ONE MORE TIME';
        foreach (self::Rules() as [$title, $detail]) {
            $out[] = '* ' . $title . ' ' . $detail;
        }
        $out[] = '';
        $out[] = 'YOUR ORK ACCOUNT';
        $out[] = 'Username: ' . $w['username'];
        if (!$w['self']) {
            $out[] = 'Choose your password: ' . $w['links']['password'];
        }
        $out[] = 'Your profile: ' . $w['links']['profile'];
        $out[] = 'Email preferences: ' . $w['links']['prefs'];
        $out[] = '';
        $out[] = 'LEARN MORE';
        $out[] = 'Learn the basics: ' . $w['links']['basics'];
        $out[] = 'Rules of Play: ' . $w['links']['rules'];
        $out[] = 'AmtWiki: ' . $w['links']['wiki'];
        $out[] = $w['kingdom']['name'] . ' and its events: ' . $w['kingdom']['url'];

        return implode("\n", $out);
    }

    /**
     * Reasons to come back, for someone who has probably just had their first day.
     *
     * @param array<string, mixed> $w
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function Steps(array $w): array
    {
        $steps = [
            ['Come back soon.', 'The second visit is easier than the first. You\'ll know some faces, and the rules start to click.'],
            ['Try another class.', 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit toward leveling up the class you played.'
                . ($w['self'] ? ' You already have your first credit.' : '')],
            ['Keep borrowing gear.', 'Nobody expects you to have your own yet. When you want some, ask people how they made theirs.'],
            ['Find your thing.', 'There\'s more here than fighting: quests, crafts, costumes, campouts. Ask what\'s coming up.'],
        ];
        if (!$w['waivered']) {
            $steps[] = ['Check your waiver.', 'If you haven\'t signed one yet, do it before you next play. If you\'re under 18, a parent or guardian needs to sign.'];
        }

        return $steps;
    }

    /** @return list<array{0: string, 1: string}> */
    public static function Rules(): array
    {
        return [
            ['Torso hit?', 'You\'re dead. Shoulders, chest, stomach and back all count.'],
            ['Arm or leg hit?', 'You lose it. Arm behind your back, or knee on the ground.'],
            ['Second limb gone?', 'You\'re dead.'],
            ['Head and neck:', 'never a target.'],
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
