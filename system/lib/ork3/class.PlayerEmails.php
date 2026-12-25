<?php

/**
 * Sends the emails written in the Email Designer:
 *
 *  - Registered() and Run(), to new players: when they register, and some days
 *    after that or after their last park sign-in. A player gets each of them once
 *    ever, however often they come and go. Only players who registered on the
 *    site since this was released are watched (ork_new_player_email), so
 *    long-time players are never sent one, and neither are players created
 *    through the public API or an import.
 *  - Notify(), when something happens that concerns one player.
 *  - Account(), for mail someone is waiting for, which the caller sends at once.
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

    /** Queue what is due to new players today. Returns how many. Run daily by bin/queue-player-emails.php. */
    public function Run(): int
    {
        $queued = 0;
        $error = '';
        foreach (['after', 'lapsed'] as $moment) {
            foreach (Ork3::$Lib->emaildesign->Live($moment) as $type => $design) {
                foreach ($this->due($type, $moment, $design['days']) as $mundaneId => $self) {
                    try {
                        $queued += (int) $this->queue($mundaneId, $self, $type, $design);
                    } catch (\Throwable $e) {
                        $error = 'Email ' . $type . ' for player ' . $mundaneId . ' not queued: ' . $e->getMessage();
                        error_log($error);
                    }
                }
            }
        }
        Ork3::$Lib->emailstatus->Note('daily', $error);

        return $queued;
    }

    /**
     * Something happened that a player should hear about. Never throws, since it
     * already happened whether or not the email can be sent.
     *
     * @param string                                            $moment an entry of EmailMoment::ALL
     * @param array<string, string>                             $tags   the entry's tags and links
     * @param string                                            $key    names what happened, so it is told once
     * @param array<string, list<array<string, string>>>        $lists  the entry's lists
     */
    public function Notify(string $moment, int $mundaneId, array $tags, string $key, array $lists = []): bool
    {
        $queued = false;
        try {
            foreach (Ork3::$Lib->emaildesign->Live($moment) as $type => $design) {
                // Asked first, to save the work: MailQueue asks again.
                $w = Ork3::$Lib->emailpreference->Allows($mundaneId, $type) ? $this->details($mundaneId, $design) : null;
                if ($w === null) {
                    continue;
                }
                $message = EmailRender::Compose($design, ['tags' => $tags, 'lists' => $lists] + $w);
                $queued = Ork3::$Lib->mailqueue->Add($mundaneId, $type, $message['subject'], $message['html'], $message['text'], $type . ':' . $key . ':' . $mundaneId)
                    || $queued;
            }
        } catch (\Throwable $e) {
            error_log('Email ' . $moment . ' for player ' . $mundaneId . ' not queued: ' . $e->getMessage());
        }

        return $queued;
    }

    /**
     * A password reset or sign-in code, ready to send, footer included. Whatever has
     * been done to its design, the message carries what the player needs.
     *
     * @param string                $type      a built-in essential type; also its moment
     * @param int                   $mundaneId 0 when it is not known who it is for
     * @param array<string, string> $tags      the moment's tags and links
     *
     * @return array{subject: string, html: string, text: string}
     */
    public function Account(string $type, int $mundaneId, array $tags): array
    {
        $moment = EmailMoment::Get($type);
        $message = null;
        foreach (['published', 'original'] as $version) {
            try {
                $design = Ork3::$Lib->emaildesign->Load($type)[$version];
                $w = ($mundaneId > 0 ? $this->details($mundaneId, $design) : null) ?? ParkEmail::Blank();
                $try = EmailRender::Compose($design, ['tags' => $tags] + $w);
                if ($try['subject'] !== '' && EmailDesign::Carries($try, $moment, $tags)) {
                    $message = $try;
                    break;
                }
                error_log('Email ' . $type . ': the ' . $version . ' design leaves out what the player needs');
            } catch (\Throwable $e) {
                error_log('Email ' . $type . ': the ' . $version . ' design failed: ' . $e->getMessage());
            }
        }
        if ($message === null) {
            $lines = [];
            foreach ($tags as $tag => $value) {
                $lines[] = ($moment['tags'][$tag] ?? $moment['links'][$tag])[0] . ': ' . $value;
            }
            $message = ['subject' => 'Your ORK account', 'text' => implode("\n", $lines), 'html' => '<p>' . nl2br(htmlspecialchars(implode("\n", $lines))) . '</p>' . MailQueue::FOOTER];
        }
        $message['html'] = str_replace(MailQueue::FOOTER, EmailPreference::EssentialHtml(), $message['html']);
        $message['text'] .= EmailPreference::EssentialText();

        return $message;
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
        $data = $this->details($mundaneId, $design);
        if ($data === null || $data['park']['name'] === '') {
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

    /** @return array<string, mixed>|null */
    private function details(int $mundaneId, array $design): ?array
    {
        // From tomorrow: today's park day may be the one they registered at, or over by the time they read it.
        return ParkEmail::Data($mundaneId, date('Y-m-d', strtotime('+1 day')), EmailRender::UsesPark($design));
    }

    /**
     * Players for whom it is $days, or up to GRACE_DAYS more, since they registered
     * ('after') or since their last sign-in, or registration if they never signed in
     * ('lapsed'). A lapsed player is skipped while nobody has signed in at their
     * park for a while.
     *
     * @return array<int, bool> mundane_id => whether they registered themselves
     */
    private function due(string $type, string $moment, int $days): array
    {
        $lapsed = $moment === 'lapsed';
        $this->db->Clear();
        $this->db->type = $type;
        $rows = $this->db->DataSet(
            'SELECT n.mundane_id, n.self_registered, '
            . ($lapsed ? 'GREATEST(DATE(n.registered_at), COALESCE(MAX(a.date), DATE(n.registered_at)))' : 'DATE(n.registered_at)') . ' AS since'
            . ' FROM ' . DB_PREFIX . 'new_player_email n'
            . ' JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = n.mundane_id AND m.active = 1 AND m.email <> ''"
            . ' JOIN ' . DB_PREFIX . "park p ON p.park_id = m.park_id AND p.active = 'Active'"
            . ($lapsed ? ' LEFT JOIN ' . DB_PREFIX . 'attendance a ON a.mundane_id = n.mundane_id' : '')
            . ' WHERE n.registered_at < CURDATE() - INTERVAL ' . ($days - 1) . ' DAY'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_once o WHERE o.mundane_id = n.mundane_id AND o.type = :type)'
            . ($lapsed ? ' AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance pa WHERE pa.park_id = m.park_id'
            . ' AND pa.date > CURDATE() - INTERVAL ' . self::PARK_QUIET_DAYS . ' DAY AND pa.date <= CURDATE())' : '')
            . ' GROUP BY n.mundane_id, n.registered_at, n.self_registered'
            . ' HAVING since BETWEEN CURDATE() - INTERVAL ' . ($days + self::GRACE_DAYS) . ' DAY AND CURDATE() - INTERVAL ' . $days . ' DAY'
        );
        $due = [];
        while ($rows && $rows->Next()) {
            $due[(int) $rows->mundane_id] = (int) $rows->self_registered === 1;
        }
        $this->db->Clear();

        return $due;
    }
}
