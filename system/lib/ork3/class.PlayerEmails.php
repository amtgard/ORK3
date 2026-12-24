<?php

/**
 * Sends the emails written in the Email Designer: when a player registers, and
 * when a new player has gone some days without signing in at a park. A player
 * gets each of them once ever, however often they come and go.
 *
 * Only players who registered on the site since this was released are watched
 * (ork_new_player_email), so long-time players are never sent one, and neither
 * are players created through the public API or an import.
 */
class PlayerEmails
{
    /** How many days late one may still be sent, e.g. after cron was off for a month. */
    private const GRACE_DAYS = 6;

    /** A park where nobody has signed in for this long is on a break, or behind on its records. */
    private const PARK_QUIET_DAYS = 21;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * A player has just registered. Never throws: they are registered whether or
     * not anything can be sent.
     *
     * @param bool $self they filled in the form and chose their own password
     */
    public function Registered(int $mundaneId, bool $self): void
    {
        try {
            $this->db->Clear();
            $this->db->ExecuteChecked(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'new_player_email (mundane_id, registered_at, self_registered)'
                . ' VALUES (' . $mundaneId . ', NOW(), ' . (int) $self . ')'
            );
            foreach (Ork3::$Lib->emaildesign->Live('registered') as $type => $design) {
                $this->queue($mundaneId, $self, $type, $design);
            }
        } catch (\Throwable $e) {
            error_log('Email for new player ' . $mundaneId . ' not queued: ' . $e->getMessage());
        }
    }

    /** Queue what is due to players who have stopped signing in. Returns how many. Run daily by bin/queue-player-emails.php. */
    public function Run(): int
    {
        $queued = 0;
        foreach (Ork3::$Lib->emaildesign->Live('lapsed') as $type => $design) {
            foreach ($this->due($type, $design['days']) as $mundaneId => $self) {
                $queued += (int) $this->queue($mundaneId, $self, $type, $design);
            }
        }

        return $queued;
    }

    /**
     * Follow a player merge. A record that is not watched stays that way, since it
     * is the older one. What either has been sent counts for both.
     */
    public function Merge(int $fromId, int $toId): void
    {
        foreach ([
            'DELETE FROM ' . DB_PREFIX . 'new_player_email WHERE mundane_id = ' . $fromId,
            'UPDATE IGNORE ' . DB_PREFIX . 'email_once SET mundane_id = ' . $toId . ' WHERE mundane_id = ' . $fromId,
            'DELETE FROM ' . DB_PREFIX . 'email_once WHERE mundane_id = ' . $fromId,
        ] as $sql) {
            $this->db->Clear();
            $this->db->Execute($sql);
        }
    }

    /** @param array<string, mixed> $design */
    private function queue(int $mundaneId, bool $self, string $type, array $design): bool
    {
        // From tomorrow: today's park day may be the one they registered at, or over by the time they read it.
        $data = ParkEmail::Data($mundaneId, date('Y-m-d', strtotime('+1 day')));
        if ($data === null) {
            return false;
        }
        $message = EmailRender::Compose($design, $data + ['self' => $self]);
        if (!Ork3::$Lib->mailqueue->Add($mundaneId, $type, $message['subject'], $message['html'], $message['text'], $type . ':' . $mundaneId)) {
            // Not recorded when they have it turned off, so it still counts as never sent.
            return false;
        }
        // Queued first, recorded second. If recording fails, the key stops a second copy tomorrow.
        $this->db->Clear();
        $this->db->type = $type;
        $this->db->ExecuteChecked('INSERT IGNORE INTO ' . DB_PREFIX . 'email_once (mundane_id, type, queued_at) VALUES (' . $mundaneId . ', :type, NOW())');
        $this->db->Clear();

        return true;
    }

    /**
     * Players whose last sign-in, or registration if they never signed in, was
     * $days ago or up to GRACE_DAYS more. Skipped while nobody has signed in at
     * their park for a while.
     *
     * @return array<int, bool> mundane_id => whether they registered themselves
     */
    private function due(string $type, int $days): array
    {
        $this->db->Clear();
        $this->db->type = $type;
        $rows = $this->db->DataSet(
            'SELECT n.mundane_id, n.self_registered, GREATEST(DATE(n.registered_at), COALESCE(MAX(a.date), DATE(n.registered_at))) AS last_seen'
            . ' FROM ' . DB_PREFIX . 'new_player_email n'
            . ' JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = n.mundane_id AND m.active = 1 AND m.email <> ''"
            . ' JOIN ' . DB_PREFIX . "park p ON p.park_id = m.park_id AND p.active = 'Active'"
            . ' LEFT JOIN ' . DB_PREFIX . 'attendance a ON a.mundane_id = n.mundane_id'
            . ' WHERE n.registered_at < CURDATE() - INTERVAL ' . ($days - 1) . ' DAY'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_once o WHERE o.mundane_id = n.mundane_id AND o.type = :type)'
            . ' AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance pa WHERE pa.park_id = m.park_id'
            . ' AND pa.date > CURDATE() - INTERVAL ' . self::PARK_QUIET_DAYS . ' DAY AND pa.date <= CURDATE())'
            . ' GROUP BY n.mundane_id, n.registered_at, n.self_registered'
            . ' HAVING last_seen BETWEEN CURDATE() - INTERVAL ' . ($days + self::GRACE_DAYS) . ' DAY AND CURDATE() - INTERVAL ' . $days . ' DAY'
        );
        $due = [];
        while ($rows && $rows->Next()) {
            $due[(int) $rows->mundane_id] = (int) $rows->self_registered === 1;
        }
        $this->db->Clear();

        return $due;
    }
}
