<?php

/**
 * One email to a new player who has gone three weeks without signing in at a
 * park. Each player gets it once ever, however often they come and go.
 *
 * Only players who registered on the site since this was released are watched
 * (ork_new_player_email), so long-time players are never sent it. It is
 * optional: type 'missed_you' in EmailPreference.
 *
 * Run daily by bin/queue-missed-you.php.
 */
class MissedYouEmail
{
    private const AFTER_DAYS = 21;

    /** Not sent later than this, e.g. after cron was off for a month. */
    private const UNTIL_DAYS = 27;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** Start watching a player who has just registered. Never throws. */
    public function Watch(int $mundaneId): void
    {
        try {
            $this->db->Clear();
            $this->db->ExecuteChecked(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'new_player_email (mundane_id, registered_at) VALUES (' . $mundaneId . ', NOW())'
            );
        } catch (\Throwable $e) {
            error_log('Player ' . $mundaneId . ' not watched for the missed-you email: ' . $e->getMessage());
        }
    }

    /** Queue it for everyone who is due. Returns how many were queued. */
    public function Run(): int
    {
        $queued = 0;
        foreach ($this->due() as $mundaneId) {
            // From tomorrow, since today's may be over by the time they read it.
            $data = ParkEmail::Data($mundaneId, date('Y-m-d', strtotime('+1 day')));
            if ($data === null) {
                continue;
            }
            $message = self::Compose($data);
            // Queued first, marked second. If marking fails, the key stops a second copy tomorrow.
            // Not marked when they have it turned off, so it still counts as never sent.
            if (Ork3::$Lib->mailqueue->Add($mundaneId, 'missed_you', $message['subject'], $message['html'], $message['text'], 'missed_you:' . $mundaneId)) {
                $this->db->Clear();
                $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'new_player_email SET missed_you_at = NOW() WHERE mundane_id = ' . $mundaneId);
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Follow a player merge. A record that is not watched stays that way, since it
     * is the older one; between two that are, having had the email wins.
     */
    public function Merge(int $fromId, int $toId): void
    {
        $table = DB_PREFIX . 'new_player_email';
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . $table . ' t JOIN ' . $table . ' f ON f.mundane_id = ' . $fromId
            . ' SET t.missed_you_at = COALESCE(t.missed_you_at, f.missed_you_at) WHERE t.mundane_id = ' . $toId
        );
        $this->db->Execute('DELETE FROM ' . $table . ' WHERE mundane_id = ' . $fromId);
    }

    /**
     * @param array<string, mixed> $w ParkEmail::Data
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function Compose(array $w): array
    {
        $out = [
            'We missed you, ' . $w['persona'] . '!',
            '',
            'It\'s been a few weeks since your last sign-in. Life gets busy, and that\'s fine. There\'s still a place for you at '
                . $w['park']['name'] . ', and we\'d love to see you back.',
            '',
            ...ParkEmail::ScheduleText($w),
            '',
            'COMING BACK IS EASY',
        ];
        foreach (self::Steps() as $i => [$title, $detail]) {
            $out[] = ($i + 1) . '. ' . $title . ' ' . $detail;
        }
        array_push(
            $out,
            ...ParkEmail::PeopleText($w),
            ...[
                '',
                'Been playing? Your sign-ins may not be in the ORK yet. An officer can check, so you get your credit.',
                'Moved, or the schedule doesn\'t fit? Find another park: ' . $w['links']['atlas'],
                'What\'s coming up in ' . $w['kingdom']['in'] . ': ' . $w['kingdom']['url'],
            ]
        );

        return [
            'subject' => 'We missed you at ' . $w['park']['name'] . ', ' . $w['persona'] . '!',
            'html'    => ParkEmail::Render('missed_you', $w),
            'text'    => implode("\n", $out),
        ];
    }

    /** @return list<array{0: string, 1: string}> */
    public static function Steps(): array
    {
        return [
            ['Nothing to catch up on.', 'Your credits are just as you left them.'],
            ['No gear? No problem.', 'Ask to borrow some, same as before.'],
            ['Bring a friend.', 'It\'s more fun with someone you know, and new people are always welcome.'],
            ['Something not working for you?', 'Tell an officer. They\'d much rather hear it than lose you.'],
        ];
    }

    /**
     * Players whose last sign-in, or registration if they never signed in, was
     * three to four weeks ago. Skipped while nobody has signed in at their park
     * for three weeks: it is closed for a while, or its sign-ins are not entered yet.
     *
     * @return list<int>
     */
    private function due(): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT n.mundane_id, GREATEST(DATE(n.registered_at), COALESCE(MAX(a.date), DATE(n.registered_at))) AS last_seen'
            . ' FROM ' . DB_PREFIX . 'new_player_email n'
            . ' JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = n.mundane_id AND m.active = 1 AND m.email <> ''"
            . ' JOIN ' . DB_PREFIX . "park p ON p.park_id = m.park_id AND p.active = 'Active'"
            . ' LEFT JOIN ' . DB_PREFIX . 'attendance a ON a.mundane_id = n.mundane_id'
            . ' WHERE n.missed_you_at IS NULL AND n.registered_at < CURDATE() - INTERVAL ' . (self::AFTER_DAYS - 1) . ' DAY'
            . ' AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance pa WHERE pa.park_id = m.park_id'
            . ' AND pa.date > CURDATE() - INTERVAL ' . self::AFTER_DAYS . ' DAY AND pa.date <= CURDATE())'
            . ' GROUP BY n.mundane_id, n.registered_at'
            . ' HAVING last_seen BETWEEN CURDATE() - INTERVAL ' . self::UNTIL_DAYS . ' DAY AND CURDATE() - INTERVAL ' . self::AFTER_DAYS . ' DAY'
        );
        $ids = [];
        while ($rows && $rows->Next()) {
            $ids[] = (int) $rows->mundane_id;
        }
        $this->db->Clear();

        return $ids;
    }
}
