<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Photos donated by players who hold no Marketing role. ImpPhoto::donate()
 * stores one as 'pending'; here the managers of the group it was given to
 * accept it into their library or decline it with a reason, and the donor
 * follows it or takes it back while it waits.
 *
 * Declining and withdrawing delete the files and the player tags at once; the
 * photo's row stays as 'removed', like a takedown.
 */
class ImpDonation
{
    use ImpDb;

    /** Decline reason => what the donor reads. */
    public const REASONS = [
        'minor' => 'Someone in it is, or may be, under 18',
        'consent' => 'Someone in it may not have agreed to its use',
        'quality' => 'It’s too dark, blurry or small to use',
        'enough' => 'We already have enough like it',
        'fit' => 'It doesn’t fit what we need',
        'other' => 'Another reason',
    ];

    private const NOTE_MAX = 500;
    private const E_SAVE = "That couldn't be saved. Please try again.";
    private const E_DECIDED = 'This photo was already decided or taken back.';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** May $uid donate to [k,p]? Signed in, not suspended, and Marketing on there. */
    public function gate(int $uid, int $k, int $p): array
    {
        $access = Ork3::$Lib->impaccess;
        $scope = $k >= 0 && $p >= 0 ? $access->resolveScope(ImpAccess::scopeToken($k, $p)) : null;
        if ($scope === null || (int) $scope['kingdom_id'] !== $k) {
            return $this->fail('Unknown group.');
        }
        if (!$access->isEnabled($k, $p)) {
            return $this->denied($scope['name'] . " isn't taking photos through the ORK yet.");
        }
        $m = $uid > 0 ? $this->row('SELECT suspended, penalty_box FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $uid) : null;
        if ($m === null || (int) $m['suspended'] !== 0 || (int) $m['penalty_box'] !== 0) {
            return $this->denied("You can't donate photos right now.");
        }
        return $this->ok(['Scope' => $scope]);
    }

    /** Page route to donate photos of an event, for the actor; '' unless one of its days has begun recently and gate() passes. */
    public function eventRoute(int $eventId): string
    {
        $e = $eventId <= 0 || $this->actor <= 0 ? null : $this->row(
            'SELECT e.park_id, COALESCE(p.kingdom_id, e.kingdom_id) AS kingdom_id FROM ' . DB_PREFIX . 'event e
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id AND e.park_id > 0 WHERE e.event_id = ' . $eventId
        );
        if ($e === null || (int) $e['kingdom_id'] <= 0) {
            return '';
        }
        $k = (int) $e['kingdom_id'];
        $p = (int) $e['park_id'];
        if ((int) $this->gate($this->actor, $k, $p)['Status'] !== 0
            || !in_array($eventId, array_column(Ork3::$Lib->impalbum->donorEvents($k, $p), 'EventId'), true)) {
            return '';
        }
        return 'Imp/donate/' . ImpAccess::scopeToken($k, $p) . '&event=' . $eventId;
    }

    /**
     * The groups $uid can donate to from their own page: their park, their
     * kingdom and Amtgard, where Marketing is on. Own park first.
     *
     * @return list<array{Token:string, Name:string, KingdomId:int, ParkId:int}>
     */
    public function groupsFor(int $uid): array
    {
        $m = $uid > 0 ? $this->row('SELECT park_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $uid) : null;
        if ($m === null) {
            return [];
        }
        $access = Ork3::$Lib->impaccess;
        $park = (int) $m['park_id'] > 0 ? $access->resolveScope('p' . (int) $m['park_id']) : null;
        $out = [];
        foreach ($park === null ? [[0, 0]] : $access->ancestors((int) $park['kingdom_id'], (int) $park['park_id']) as [$k, $p]) {
            $gate = $this->gate($uid, $k, $p);
            if ((int) $gate['Status'] === 0) {
                $out[] = ['Token' => (string) $gate['Scope']['token'], 'Name' => (string) $gate['Scope']['name'], 'KingdomId' => $k, 'ParkId' => $p];
            }
        }
        return $out;
    }

    /** May $uid decide this pending photo? A manager of the group it was given to, where IMP is on. */
    public function mayDecide(int $uid, int $photoId): bool
    {
        $r = $uid > 0 ? $this->pending($photoId) : null;
        if ($r === null) {
            return false;
        }
        $k = (int) $r['owner_kingdom_id'];
        $p = (int) $r['owner_park_id'];
        $access = Ork3::$Lib->impaccess;
        return $access->isManager($uid, 0, 0) || ($access->isEnabled($k, $p) && $access->isManager($uid, $k, $p));
    }

    // -----------------------------------------------------------------------
    // The team's side
    // -----------------------------------------------------------------------

    /** Donations waiting at [k,p], oldest first. Managers only. */
    public function queue(int $k, int $p): array
    {
        if ($k < 0 || $p < 0 || !Ork3::$Lib->impaccess->isManager($this->actor, $k, $p)) {
            return $this->denied();
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT ph.imp_photo_id, ph.title, ph.description, ph.credit_required, ph.photographer_credit, ph.photographer_is_uploader,
                    ph.uploader_id, dn.submitted_at, COALESCE(m.persona, '') AS persona, COALESCE(e.name, '') AS event_name
               FROM {$px}imp_photo ph
               JOIN {$px}imp_donation dn ON dn.imp_photo_id = ph.imp_photo_id AND dn.status = 'pending'
               LEFT JOIN {$px}mundane m ON m.mundane_id = ph.uploader_id
               LEFT JOIN {$px}event e ON e.event_id = dn.event_id AND dn.event_id > 0
              WHERE ph.status = 'pending' AND ph.owner_kingdom_id = :k AND ph.owner_park_id = :p
              ORDER BY dn.submitted_at, ph.imp_photo_id",
            ['k' => $k, 'p' => $p]
        );
        $players = Ork3::$Lib->impphotoplayer->playersFor(array_column($rows, 'imp_photo_id'));
        $base = (defined('UIR') ? UIR : '') . 'Imp/file/';
        return $this->ok(['Donations' => array_map(static function (array $r) use ($players, $base): array {
            $id = (int) $r['imp_photo_id'];
            return [
                'PhotoId' => $id,
                'Title' => (string) $r['title'],
                'Description' => (string) $r['description'],
                'ThumbUrl' => $base . $id . '.thumb',
                'DisplayUrl' => $base . $id . '.display',
                'DonorId' => (int) $r['uploader_id'],
                'Donor' => (string) $r['persona'],
                'DonatedAt' => (string) $r['submitted_at'],
                'Event' => (string) $r['event_name'],
                'Players' => array_column($players[$id] ?? [], 'Name'),
                'Credit' => (string) $r['photographer_credit'],
                'CreditRequired' => (int) $r['credit_required'] === 1,
                'TookIt' => (int) $r['photographer_is_uploader'] === 1,
            ];
        }, $rows)]);
    }

    /** Photos waiting in queue($k, $p); 0 for anyone who may not see it. */
    public function pendingCount(int $k, int $p): int
    {
        if ($k < 0 || $p < 0 || !Ork3::$Lib->impaccess->isManager($this->actor, $k, $p)) {
            return 0;
        }
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_photo ph JOIN ' . DB_PREFIX . "imp_donation dn ON dn.imp_photo_id = ph.imp_photo_id AND dn.status = 'pending'
              WHERE ph.status = 'pending' AND ph.owner_kingdom_id = :k AND ph.owner_park_id = :p",
            ['k' => $k, 'p' => $p]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /** Accept a donated photo into the group's library, or decline it with a reason (REASONS; 'other' needs a note). */
    public function decide(int $photoId, bool $accept, string $reason = '', string $note = ''): array
    {
        $r = $this->pending($photoId);
        if ($r === null) {
            return $this->fail(self::E_DECIDED);
        }
        if (!$this->mayDecide($this->actor, $photoId)) {
            return $this->denied();
        }
        $note = trim(mb_substr(trim($note), 0, self::NOTE_MAX));
        if ($accept) {
            [$reason, $note] = ['', ''];
        } elseif (!isset(self::REASONS[$reason])) {
            return $this->fail('Choose a reason.');
        } elseif ($reason === 'other' && $note === '') {
            return $this->fail('Tell the donor why.');
        }
        if (!$this->close($photoId, $accept ? 'active' : 'removed', $accept ? 'accepted' : 'declined', $reason, $note)) {
            return $this->fail($this->pending($photoId) === null ? self::E_DECIDED : self::E_SAVE);
        }
        $k = (int) $r['owner_kingdom_id'];
        $p = (int) $r['owner_park_id'];
        $people = Ork3::$Lib->impphotoplayer;
        $group = ImpPhotoPlayer::group($k, $p);
        if ($accept) {
            if ((int) $r['event_calendardetail_id'] > 0) {
                // A photo that can't be filed is still in the library.
                $albums = Ork3::$Lib->impalbum;
                $albums->setActor($this->actor);
                $album = $albums->forOccurrence($k, $p, (int) $r['event_id'], (int) $r['event_calendardetail_id']);
                if ($album > 0) {
                    $albums->place($photoId, $album);
                }
            }
            $people->notifyTagged(array_column($people->playersFor([$photoId])[$photoId] ?? [], 'Id'), $k, $p, (int) $r['uploader_id']);
            $message = $group . ' added photos you donated to its library. Thank you!';
        } else {
            $this->discard($photoId, (string) $r['file_key']);
            $message = $group . ' didn’t keep some photos you donated. See why.';
        }
        if ((int) $r['uploader_id'] !== $this->actor) {
            $people->notifyOnce((int) $r['uploader_id'], $message);
        }
        return $this->ok(['PhotoId' => $photoId, 'Accepted' => $accept]);
    }

    // -----------------------------------------------------------------------
    // The donor's side
    // -----------------------------------------------------------------------

    /** The donor takes back a photo nobody has decided yet; its files are deleted. */
    public function withdraw(int $photoId): array
    {
        $r = $this->pending($photoId);
        if ($r === null || $this->actor <= 0 || (int) $r['uploader_id'] !== $this->actor) {
            return $this->fail('That photo isn’t waiting any more. Reload the page to see what happened to it.');
        }
        if (!$this->close($photoId, 'removed', 'withdrawn', '', '')) {
            return $this->fail(self::E_SAVE);
        }
        $this->discard($photoId, (string) $r['file_key']);
        return $this->ok(['PhotoId' => $photoId]);
    }

    /**
     * What the actor donated, newest first. State: 'waiting', 'library',
     * 'review' (hidden while a report on it is open), 'declined', 'down' (taken
     * down later). Photos they took back themselves are left out.
     */
    public function mine(int $limit = 200): array
    {
        if ($this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT ph.imp_photo_id, ph.title, ph.status AS photo_status, ph.owner_kingdom_id, ph.owner_park_id,
                    dn.status, dn.submitted_at, dn.reason, dn.note, COALESCE(pp.granted, 0) AS press
               FROM {$px}imp_donation dn
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = dn.imp_photo_id
               LEFT JOIN {$px}imp_photo_press pp ON pp.imp_photo_id = ph.imp_photo_id
              WHERE ph.uploader_id = :uid AND dn.status <> 'withdrawn'
              ORDER BY dn.submitted_at DESC, ph.imp_photo_id DESC LIMIT " . max(1, $limit),
            ['uid' => $this->actor]
        );
        return array_map(static function (array $r): array {
            $state = match (true) {
                $r['status'] === 'declined' => 'declined',
                $r['photo_status'] === 'pending' => 'waiting',
                $r['photo_status'] === 'active' => 'library',
                $r['photo_status'] === 'hidden' => 'review',
                default => 'down',
            };
            return [
                'PhotoId' => (int) $r['imp_photo_id'],
                'Title' => (string) $r['title'],
                'Group' => ImpPhotoPlayer::group((int) $r['owner_kingdom_id'], (int) $r['owner_park_id']),
                'State' => $state,
                'DonatedAt' => (string) $r['submitted_at'],
                'Reason' => $state === 'declined' ? (self::REASONS[(string) $r['reason']] ?? '') : '',
                'Note' => $state === 'declined' ? (string) $r['note'] : '',
                'PressUse' => (int) $r['press'] === 1,
            ];
        }, $rows);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** @return array<string, mixed>|null the photo and its donation while it waits */
    private function pending(int $photoId): ?array
    {
        return $photoId <= 0 ? null : $this->row(
            'SELECT ph.imp_photo_id, ph.uploader_id, ph.owner_kingdom_id, ph.owner_park_id, ph.file_key, dn.event_id, dn.event_calendardetail_id
               FROM ' . DB_PREFIX . 'imp_photo ph JOIN ' . DB_PREFIX . "imp_donation dn ON dn.imp_photo_id = ph.imp_photo_id AND dn.status = 'pending'
              WHERE ph.status = 'pending' AND ph.imp_photo_id = :id",
            ['id' => $photoId]
        );
    }

    /** Close a waiting donation: both rows change, or neither, and only one closer wins. */
    private function close(int $photoId, string $photoStatus, string $status, string $reason, string $note): bool
    {
        $px = DB_PREFIX;
        $this->db->BeginTrans();
        try {
            $cur = $this->row("SELECT status FROM {$px}imp_photo WHERE imp_photo_id = :id FOR UPDATE", ['id' => $photoId]);
            $ok = $cur !== null && $cur['status'] === 'pending'
                && $this->exec("UPDATE {$px}imp_photo SET status = :s, updated_at = NOW() WHERE imp_photo_id = :id", ['s' => $photoStatus, 'id' => $photoId])
                && $this->exec(
                    "UPDATE {$px}imp_donation SET status = :s, decided_by = :uid, decided_at = NOW(), reason = :reason, note = :note WHERE imp_photo_id = :id",
                    ['s' => $status, 'uid' => $this->actor, 'reason' => $reason, 'note' => $note, 'id' => $photoId]
                );
            if (!$ok) {
                $this->db->RollbackTrans();
                return false;
            }
            if (!$this->db->CommitTrans()) {
                return false;
            }
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpDonation::close rolled back: ' . $e->getMessage());
            return false;
        }
        $this->audit('donation' . ucfirst($status), ['imp_photo_id' => $photoId], 'imp_photo', $photoId, ['status' => 'pending'], ['status' => $status, 'reason' => $reason, 'note' => $note]);
        return true;
    }

    /** The files and the player tags of a photo that was not kept. Leftover files are caught by bin/imp-sweep-files.php. */
    private function discard(int $photoId, string $fileKey): void
    {
        $this->exec('DELETE FROM ' . DB_PREFIX . 'imp_photo_player WHERE imp_photo_id = ' . $photoId);
        Ork3::$Lib->impmedia->delete($fileKey, $photoId);
    }
}
