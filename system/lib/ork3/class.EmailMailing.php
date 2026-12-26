<?php

/**
 * Sends a newsletter or announcement from the Email Designer to a chosen group of
 * players. The design is copied when it is sent, so later edits do not change it.
 *
 * Start() only records the mailing. MailQueue::Run() calls Fill(), which queues it
 * a batch at a time, behind the ORK's other mail.
 *
 * One address gets one copy, however many players share it, and none if any of
 * them has turned this kind of email off.
 */
class EmailMailing
{
    /** Amtgard's registered address, at the foot of every mailing. US law (CAN-SPAM) requires one. */
    public const POSTAL_ADDRESS = 'Amtgard International, Inc., 4907 W 63rd Ave, Arvada, CO 80003-6613';

    /** Months, as offered in the picker. 0 = any. */
    public const MONTHS = [3, 6, 12, 24, 36, 60];

    /** Who can be chosen, besides everyone. */
    public const ROLES = ['' => 'Every player', 'park' => 'Park officers', 'kingdom' => 'Kingdom officers', 'any' => 'Park and kingdom officers'];

    private const MAX_PLACES = 1000;

    /**
     * SES reviews an account at 5% bounces or 0.1% complaints and may pause it, which
     * would stop password resets too. Small numbers prove nothing, hence the minimums.
     */
    private const BRAKES = ['bounce' => [10, 0.05], 'complaint' => [5, 0.002]];

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * What this server still needs before it can send a mailing.
     *
     * @return list<string>
     */
    public static function Missing(): array
    {
        return EmailFeedback::Topic() !== '' ? []
            : ['Bounce reports. Without them, dead addresses could get the ORK\'s email shut off. Set AMAZON_SES_FEEDBACK_TOPIC to the ARN of the topic: see docs/email.md.'];
    }

    /**
     * Every active kingdom and park, for the picker.
     *
     * @return list<array{kind: string, id: int, name: string, in: string}> kind is 'kingdoms' or 'parks'
     */
    public function Places(): array
    {
        $out = [];
        foreach ([
            'kingdoms' => 'SELECT kingdom_id AS id, name, \'\' AS place FROM ' . DB_PREFIX . "kingdom WHERE active = 'Active' ORDER BY name",
            'parks'    => 'SELECT p.park_id AS id, p.name, k.name AS place FROM ' . DB_PREFIX . 'park p JOIN ' . DB_PREFIX . 'kingdom k'
                . " ON k.kingdom_id = p.kingdom_id WHERE p.active = 'Active' AND k.active = 'Active' ORDER BY p.name, k.name",
        ] as $kind => $sql) {
            $this->db->Clear();
            $rows = $this->db->DataSet($sql);
            while ($rows && $rows->Next()) {
                $out[] = ['kind' => $kind, 'id' => (int) $rows->id, 'name' => (string) $rows->name, 'in' => (string) $rows->place];
            }
        }

        return $out;
    }

    /**
     * What the picker sent, reduced to what an audience may hold.
     *
     * @param array<string, mixed> $in
     *
     * @return array{everywhere: bool, kingdoms: list<int>, parks: list<int>, role: string, within: int, away: int}
     */
    public static function Clean(array $in): array
    {
        $ids = static function ($list): array {
            $list = array_filter(is_array($list) ? $list : [], 'is_numeric');
            $list = array_unique(array_filter(array_map('intval', $list), static fn (int $id): bool => $id > 0));
            sort($list);

            return array_slice($list, 0, self::MAX_PLACES);
        };
        $months = static fn ($m): int => is_numeric($m) && in_array((int) $m, self::MONTHS, true) ? (int) $m : 0;
        $role = $in['role'] ?? '';

        return [
            // Only when it was asked for: an empty list must never mean everyone.
            'everywhere' => ($in['everywhere'] ?? null) === true,
            'kingdoms'   => $ids($in['kingdoms'] ?? null),
            'parks'      => $ids($in['parks'] ?? null),
            'role'       => is_string($role) && isset(self::ROLES[$role]) ? $role : '',
            'within'     => $months($in['within'] ?? 0),
            'away'       => $months($in['away'] ?? 0),
        ];
    }

    /** What is wrong with an audience, or ''. */
    public static function Problem(array $audience): string
    {
        return match (true) {
            !$audience['everywhere'] && $audience['kingdoms'] === [] && $audience['parks'] === [] => 'Add a kingdom or park, or choose all of Amtgard.',
            $audience['within'] > 0 && $audience['away'] >= $audience['within'] => 'Nobody fits both sign-in choices. Make the first period longer than the second.',
            default => '',
        };
    }

    /** An audience in words. */
    public function Describe(array $audience): string
    {
        $names = [];
        foreach (['kingdoms' => 'kingdom', 'parks' => 'park'] as $kind => $table) {
            if ($audience['everywhere'] || $audience[$kind] === []) {
                continue;
            }
            $this->db->Clear();
            $rows = $this->db->DataSet(
                'SELECT name FROM ' . DB_PREFIX . $table . ' WHERE ' . $table . '_id IN (' . implode(',', $audience[$kind]) . ') ORDER BY name'
            );
            while ($rows && $rows->Next()) {
                $names[] = (string) $rows->name;
            }
        }
        $more = count($names) - 4;
        $where = $audience['everywhere'] ? 'all of Amtgard' : implode(', ', array_slice($names, 0, 4)) . ($more > 0 ? ' and ' . $more . ' more' : '');

        return self::ROLES[$audience['role']] . ' in ' . $where
            . ($audience['within'] > 0 ? ', signed in within ' . $audience['within'] . ' months' : '')
            . ($audience['away'] > 0 ? ', not signed in for ' . $audience['away'] . ' months' : '');
    }

    /**
     * How many people a mailing would reach, and why the rest would not get it.
     *
     * @param array<string, mixed> $audience Clean()
     * @param bool                 $again    also those who already received this design
     *
     * @return array{players: int, to: int, none: int, kingdom: int, off: int, held: int, had: int, shared: int}|null
     *         players who match and addresses it goes to; null when it cannot be counted
     */
    public function Count(string $type, array $audience, bool $again): ?array
    {
        $kind = $this->kind($type);
        $round = $this->round($type);
        if ($kind === null || $round === null) {
            return null;
        }

        return $this->tally($this->people($audience, $kind, $type, $again ? [$round + 1] : range(1, $round)));
    }

    /**
     * Send the saved draft of a newsletter or announcement.
     *
     * @param int                  $revision the revision the admin was looking at
     * @param array<string, mixed> $input    the audience
     * @param bool                 $again    also to those who already received this design
     *
     * @return string '' when it has started, or what went wrong
     */
    public function Start(string $type, int $revision, array $input, bool $again, int $uid): string
    {
        $email = Ork3::$Lib->emaildesign->Load($type);
        $kind = $this->kind($type);
        $round = $this->round($type);
        if ($email === null || $kind === null || $round === null || $email['revision'] !== $revision) {
            return 'This email has changed since you opened this page. Reload it and check the email before sending.';
        }
        if (self::Missing() !== []) {
            return 'This server is not ready to send mailings yet.';
        }
        if (EmailDesign::Problems($email['draft']) !== []) {
            return 'The email still has something to fix. Open it in the editor.';
        }
        if (!Ork3::$Lib->emailswitch->On($kind)) {
            return 'This kind of email is turned off in the Email Console.';
        }
        $audience = self::Clean($input);
        $problem = self::Problem($audience);
        if ($problem !== '') {
            return $problem;
        }
        $history = $this->History($type);
        if ($history === null) {
            return 'The ORK could not check whether this email is still being sent. Try again.';
        }
        foreach ($history as $before) {
            if ($before['status'] === 'sending') {
                return 'This email is still being sent. Wait for it to finish, or stop it.';
            }
        }
        $count = $this->Count($type, $audience, $again);
        if ($count === null || $count['to'] === 0) {
            return $count === null ? 'The players could not be counted. Try again.' : 'Nobody would get it.';
        }
        $this->db->Clear();
        $this->db->type = $type;
        $this->db->round = $round + (int) $again;
        $this->db->design = json_encode($email['draft']);
        $this->db->audience = json_encode($audience);
        $this->db->expected = $count['to'];
        $this->db->started_by = $uid;
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'email_mailing (type, round, design, audience, expected, queued_at, started_by, started_at)'
            . ' VALUES (:type, :round, :design, :audience, :expected, NOW(), :started_by, NOW())'
        );
        $this->db->Clear();
        if (!$ok) {
            return 'It could not be started. Try again.';
        }
        $this->audit(__FUNCTION__, $type, $uid, ['audience' => $audience, 'expected' => $count['to'], 'design' => $email['draft']]);

        return '';
    }

    /** Stop a mailing. What has not gone out is not sent; those players can still be sent it later. */
    public function Stop(int $mailingId, int $uid): bool
    {
        $mailing = $this->rows('mailing_id = ' . $mailingId . " AND status = 'sending'")[0] ?? null;
        if ($mailing === null || !$this->finish($mailingId, 'stopped', '')) {
            return false;
        }
        $this->audit(__FUNCTION__, $mailing['type'], $uid, ['mailing_id' => $mailingId]);

        return true;
    }

    /** Whether a queued copy of a mailing should still go out. */
    public function Running(int $mailingId): bool
    {
        return $this->rows('mailing_id = ' . $mailingId . " AND status = 'sending'") !== [];
    }

    /**
     * The times a design has been sent, latest first.
     *
     * @return list<array<string, mixed>>|null null when they cannot be read
     */
    public function History(string $type): ?array
    {
        if (!EmailDesign::isCustom($type)) {
            return [];
        }
        $rows = $this->rows("type = '" . $type . "'");

        return $rows === null ? null : $this->told($rows);
    }

    /**
     * The latest mailings of every design.
     *
     * @return list<array<string, mixed>>
     */
    public function Recent(int $limit = 20): array
    {
        $from = '(SELECT MIN(mailing_id) FROM (SELECT mailing_id FROM ' . DB_PREFIX . 'email_mailing ORDER BY mailing_id DESC LIMIT ' . $limit . ') l)';

        return $this->told($this->rows('mailing_id >= ' . $from) ?? []);
    }

    /**
     * Rows with up-to-date totals, and their audience in words.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function told(array $rows): array
    {
        foreach ($rows as &$m) {
            $m = (($m['status'] === 'sending' ? $this->totals($m['id']) : null) ?? []) + $m;
            $m['to'] = $this->Describe(self::Clean($m['audience']));
        }

        return $rows;
    }

    /**
     * The latest mailing of each design.
     *
     * @return array<string, array<string, mixed>>
     */
    public function Latest(): array
    {
        $out = [];
        foreach ($this->rows('mailing_id IN (SELECT MAX(mailing_id) FROM ' . DB_PREFIX . 'email_mailing GROUP BY type)') ?? [] as $m) {
            $out[$m['type']] = $m;
        }

        return $out;
    }

    /**
     * Queue the next batch of what is being sent. Called by MailQueue::Run(), under its lock.
     *
     * @param int $room how many messages to queue at most
     */
    public function Fill(int $room): void
    {
        foreach (array_reverse($this->rows("status = 'sending'") ?? []) as $m) {
            $id = $m['id'];
            $now = $this->totals($id);
            if ($now === null) {
                continue;
            }
            $this->writeTotals($id, $now);
            $why = match (true) {
                Ork3::$Lib->emailswitch->TurnedOff($m['kind']) => 'This kind of email was turned off.',
                $m['all_queued'] => '',
                default => $this->brake($id, $now['sent']),
            };
            if ($why !== '') {
                error_log('Mailing ' . $id . ' stopped: ' . $why);
                $this->finish($id, 'stopped', $why);
            } elseif ($m['all_queued']) {
                if ($now['waiting'] === 0) {
                    $this->finish($id, 'done', '');
                }
            } elseif ($room > 0) {
                $room -= $this->batch($id, $room);
            }
        }
    }

    /** @return int how many players were dealt with */
    private function batch(int $id, int $room): int
    {
        $this->db->Clear();
        $m = $this->db->DataSet(
            'SELECT type, round, design, audience, last_mundane_id, EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_mailing e'
            . ' WHERE e.type = m.type AND e.round = m.round AND e.mailing_id < m.mailing_id) AS joined'
            . ' FROM ' . DB_PREFIX . 'email_mailing m WHERE mailing_id = ' . $id
        );
        if (!$m || !$m->Next()) {
            return 0;
        }
        $type = (string) $m->type;
        $round = (int) $m->round;
        // The first mailing of a round goes to people who had it before, too. Later ones do not.
        $rounds = (int) $m->joined === 1 ? range(1, $round) : [$round];
        $after = (int) $m->last_mundane_id;
        $design = EmailDesign::Clean((array) json_decode((string) $m->design, true));
        $people = $this->people(self::Clean((array) json_decode((string) $m->audience, true)), $design['trigger'], $type, $rounds);

        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT mundane_id, address FROM (' . $people . ") p WHERE why = '' AND mundane_id > " . $after . ' ORDER BY mundane_id LIMIT ' . $room
        );
        $next = [];
        while ($rows && $rows->Next()) {
            $next[(int) $rows->mundane_id] = (string) $rows->address;
        }
        foreach ($next as $mundaneId => $address) {
            try {
                $w = ParkEmail::Data($mundaneId, EmailRender::UsesPark($design));
                if ($w !== null) {
                    $message = EmailRender::Compose($design, $w + ['self' => false]);
                    Ork3::$Lib->mailqueue->Add(
                        $mundaneId,
                        $design['trigger'],
                        $message['subject'],
                        $message['html'],
                        $message['text'],
                        self::key($type, $round) . substr(hash('sha256', $address), 0, 40),
                        $id
                    );
                }
            } catch (\Throwable $e) {
                error_log('Mailing ' . $id . ' for player ' . $mundaneId . ' not queued: ' . $e->getMessage());
            }
            $after = $mundaneId;
        }
        // Asked separately, because a query that failed also returns nobody.
        $left = count($next) < $room ? $this->tally($people, $after) : null;
        if ($next !== [] || $left !== null) {
            $this->write($id, 'last_mundane_id = ' . $after . ', queued_at = NOW(), all_queued = ' . (int) ($left !== null && $left['to'] === 0));
        }

        return count($next);
    }

    /** Why a mailing should not go on, or ''. */
    private function brake(int $id, int $sent): string
    {
        $this->db->Clear();
        // Reports are in UTC, so compare by age.
        $row = $this->db->DataSet(
            'SELECT COUNT(m.mailing_id) AS n, MAX(m.queued_at < NOW() - INTERVAL ' . MailQueue::STALE_DAYS . ' DAY) AS stale,'
            . " COALESCE(SUM(s.reason = 'bounce'), 0) AS bounce, COALESCE(SUM(s.reason = 'complaint'), 0) AS complaint"
            . ' FROM ' . DB_PREFIX . 'email_mailing m LEFT JOIN ' . DB_PREFIX . 'email_suppression s'
            . ' ON s.reported_at >= UTC_TIMESTAMP() - INTERVAL TIMESTAMPDIFF(SECOND, m.started_at, NOW()) SECOND'
            . ' WHERE m.mailing_id = ' . $id
        );
        if (!$row || !$row->Next() || (int) $row->n === 0) {
            return 'Bounce reports could not be read.';
        }
        if ((int) $row->stale === 1) {
            return 'The ORK could not send email for ' . MailQueue::STALE_DAYS . ' days, so the rest was out of date.';
        }
        foreach (self::BRAKES as $reason => [$least, $share]) {
            $n = (int) $row->$reason;
            if ($n >= $least && $n > $sent * $share) {
                return $reason === 'bounce' ? 'Too many addresses bounced (' . $n . '). Choose players who signed in more recently.'
                    : 'Too many people marked email as spam (' . $n . ').';
            }
        }

        return '';
    }

    /** End a mailing: drop what is still waiting, and keep the totals. */
    private function finish(int $id, string $status, string $note): bool
    {
        if (!$this->write($id, "status = '" . $status . "', finished_at = NOW()", $note)) {
            return false;
        }
        $this->db->Clear();
        // Deleted, not skipped, so these addresses do not count as having had it.
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'mail_queue WHERE mailing_id = ' . $id . " AND status = 'queued'");
        $now = $this->totals($id);

        return $now === null || $this->writeTotals($id, $now);
    }

    /** @param array<string, int> $now totals() */
    private function writeTotals(int $id, array $now): bool
    {
        return $this->write($id, 'sent = ' . $now['sent'] . ', skipped = ' . $now['skipped'] . ', failed = ' . $now['failed']);
    }

    /**
     * Every player an audience takes in, their address, and why they would not get
     * the email ('' when they would). Players who get no mail at all are left out.
     *
     * @param array<string, mixed> $audience Clean()
     * @param string               $kind     'newsletter' or 'announcement'
     * @param list<int>            $rounds   a copy from any of these counts as having had it
     */
    private function people(array $audience, string $kind, string $type, array $rounds): string
    {
        // For officers, the place is where they hold office, which may not be their home park.
        $of = $audience['role'] === '' ? 'm' : 'o';
        $places = [];
        foreach (['kingdom_id' => $audience['kingdoms'], 'park_id' => $audience['parks']] as $column => $ids) {
            if ($ids !== []) {
                $places[] = $of . '.' . $column . ' IN (' . implode(',', $ids) . ')';
            }
        }
        $where = $audience['everywhere'] ? '' : ' AND (' . ($places === [] ? '1 = 0' : implode(' OR ', $places)) . ')';
        if ($of === 'o') {
            $seat = ['park' => ' AND o.park_id > 0', 'kingdom' => ' AND o.park_id = 0', 'any' => ''][$audience['role']];
            $where = ' AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'officer o WHERE o.mundane_id = m.mundane_id' . $seat . $where . ')';
        }
        foreach (['within' => ' AND EXISTS', 'away' => ' AND NOT EXISTS'] as $rule => $has) {
            if ($audience[$rule] > 0) {
                $where .= $has . ' (SELECT 1 FROM ' . DB_PREFIX . 'attendance a WHERE a.mundane_id = m.mundane_id'
                    . ' AND a.date > CURDATE() - INTERVAL ' . $audience[$rule] . ' MONTH)';
            }
        }
        $address = 'LOWER(TRIM(m.email))';
        $keys = implode(', ', array_map(
            static fn (int $round): string => "CONCAT('" . self::key($type, $round) . "', LEFT(SHA2(" . $address . ', 256), 40))',
            $rounds
        ));

        return 'SELECT m.mundane_id, ' . $address . ' AS address, CASE'
            . " WHEN TRIM(m.email) NOT REGEXP '^[^@ ]+@[^@ ]+[.][^@ ]+$' THEN 'none'"
            . ' WHEN ' . EmailSwitch::KingdomOffSql('m.kingdom_id', $kind) . " THEN 'kingdom'"
            . ' WHEN EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'mundane s JOIN ' . DB_PREFIX . 'email_optout x ON x.mundane_id = s.mundane_id'
            . " WHERE s.email = m.email AND x.type IN ('" . EmailPreference::ALL . "', '" . $kind . "')) THEN 'off'"
            . ' WHEN EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_suppression b WHERE b.address_hash = SHA2(' . $address . ", 256) AND b.lifted_at IS NULL) THEN 'held'"
            . ' WHEN EXISTS (SELECT 1 FROM ' . DB_PREFIX . "mail_queue q WHERE q.dedupe_key IN (" . $keys . ")) THEN 'had'"
            . " ELSE '' END AS why"
            . ' FROM ' . DB_PREFIX . 'mundane m WHERE m.active = 1 AND m.suspended = 0 AND m.penalty_box = 0 AND m.is_legend = 0' . $where;
    }

    /** @return array{players: int, to: int, none: int, kingdom: int, off: int, held: int, had: int, shared: int}|null */
    private function tally(string $people, int $after = 0): ?array
    {
        $sums = '';
        foreach (['none', 'kingdom', 'off', 'held', 'had'] as $why) {
            $sums .= ", COALESCE(SUM(why = '" . $why . "'), 0) AS n_" . $why;
        }
        $this->db->Clear();
        $row = $this->db->DataSet(
            "SELECT COUNT(*) AS players, COALESCE(SUM(why = ''), 0) AS ok, COUNT(DISTINCT IF(why = '', address, NULL)) AS n_to" . $sums
            . ' FROM (' . $people . ') p WHERE mundane_id > ' . $after
        );
        if (!$row || !$row->Next() || $row->players === null) {
            return null;
        }

        return [
            'players' => (int) $row->players,
            'to'      => (int) $row->n_to,
            'none'    => (int) $row->n_none,
            'kingdom' => (int) $row->n_kingdom,
            'off'     => (int) $row->n_off,
            'held'    => (int) $row->n_held,
            'had'     => (int) $row->n_had,
            'shared'  => (int) $row->ok - (int) $row->n_to,
        ];
    }

    /** The Email Preferences type a design is sent as, or null when it is not one that is sent to a list. */
    private function kind(string $type): ?string
    {
        $trigger = Ork3::$Lib->emaildesign->Load($type)['draft']['trigger'] ?? '';

        return EmailDesign::isCustom($type) && EmailMoment::isMailing($trigger) ? $trigger : null;
    }

    /** The round a design is in, or null when it cannot be read. */
    private function round(string $type): ?int
    {
        $this->db->Clear();
        $this->db->type = $type;
        $row = $this->db->DataSet('SELECT COALESCE(MAX(round), 1) AS round FROM ' . DB_PREFIX . 'email_mailing WHERE type = :type');
        $round = $row && $row->Next() && $row->round !== null ? (int) $row->round : null;
        $this->db->Clear();

        return $round;
    }

    private static function key(string $type, int $round): string
    {
        return $type . ':' . $round . ':';
    }

    /** @return array{sent: int, skipped: int, failed: int, waiting: int}|null */
    private function totals(int $id): ?array
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            "SELECT COUNT(*) AS n, COALESCE(SUM(status = 'sent'), 0) AS sent, COALESCE(SUM(status = 'skipped'), 0) AS skipped,"
            . " COALESCE(SUM(status = 'failed'), 0) AS failed FROM " . DB_PREFIX . 'mail_queue WHERE mailing_id = ' . $id
        );
        if (!$row || !$row->Next() || $row->n === null) {
            return null;
        }
        $t = ['sent' => (int) $row->sent, 'skipped' => (int) $row->skipped, 'failed' => (int) $row->failed];

        return $t + ['waiting' => (int) $row->n - array_sum($t)];
    }

    /** @return list<array<string, mixed>>|null latest first; null when they cannot be read */
    private function rows(string $where): ?array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            // The count is there so that no rows can be told from a query that failed.
            'SELECT c.n, m.mailing_id, m.type, JSON_VALUE(m.design, \'$.trigger\') AS kind, JSON_VALUE(m.design, \'$.name\') AS name,'
            . ' m.audience, m.expected, m.status, m.note, m.all_queued, m.sent, m.skipped, m.failed, m.started_at, u.persona'
            . ' FROM (SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'email_mailing) c LEFT JOIN ' . DB_PREFIX . 'email_mailing m ON ' . $where
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane u ON u.mundane_id = m.started_by ORDER BY m.mailing_id DESC'
        );
        $out = null;
        while ($rows && $rows->Next()) {
            $out ??= [];
            if ($rows->mailing_id === null) {
                continue;
            }
            $out[] = [
                'id'         => (int) $rows->mailing_id,
                'type'       => (string) $rows->type,
                'kind'       => (string) $rows->kind,
                'name'       => (string) $rows->name,
                'audience'   => (array) json_decode((string) $rows->audience, true),
                'expected'   => (int) $rows->expected,
                'status'     => (string) $rows->status,
                'note'       => (string) $rows->note,
                'all_queued' => (int) $rows->all_queued === 1,
                'sent'       => (int) $rows->sent,
                'skipped'    => (int) $rows->skipped,
                'failed'     => (int) $rows->failed,
                'at'         => (string) $rows->started_at,
                'by'         => (string) $rows->persona,
            ];
        }

        return $out;
    }

    private function write(int $id, string $set, ?string $note = null): bool
    {
        $this->db->Clear();
        if ($note !== null) {
            $this->db->note = mb_substr($note, 0, 255);
            $set .= ', note = :note';
        }
        $ok = $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'email_mailing SET ' . $set . ' WHERE mailing_id = ' . $id);
        $this->db->Clear();

        return $ok;
    }

    private function audit(string $call, string $type, int $uid, array $after): void
    {
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . $call, ['type' => $type, 'by_whom_id' => $uid], 'EmailMailing', 0, null, $after);
    }
}
