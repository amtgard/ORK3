<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP takedowns. Anyone with a role at a scope that can see a photo may report
 * it, and so may the player who donated it and the players tagged in it; consent, photographer and minor reports hide it at once, pending review.
 * Managers of one of the photo's placements (and ORK admins) may remove it
 * directly, optionally on behalf of someone outside the ORK (the requester's
 * name, contact and when the request arrived are kept). Placement managers
 * (and ORK admins) review open reports: reinstate puts the photo back, remove
 * deletes its files and keeps the row as 'removed'. The photo's uploader and
 * the report's filer may not reinstate a hide-reason report (ORK admins
 * excepted), and such a reinstate needs a note.
 */
class ImpTakedown
{
    use ImpDb;

    public const HIDE_REASONS = ['no_consent', 'photographer', 'minor'];

    public const REASONS = ['no_consent', 'photographer', 'minor', 'inappropriate', 'other'];

    private const DETAILS_MAX = 1000;
    private const NOTE_MAX = 500;
    private const REQUESTER_NAME_MAX = 120;
    private const REQUESTER_CONTACT_MAX = 200;

    private const E_SAVE = "The report couldn't be saved. Please try again.";
    private const E_DECIDE = "The decision couldn't be saved. Please try again.";

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Request
    // -----------------------------------------------------------------------

    /** Report a photo. A HIDE_REASONS report hides it in the same transaction. */
    public function request(int $photoId, string $reason, string $details): array
    {
        if ($this->photoRow($photoId) === null || !$this->canSee($photoId)) {
            return $this->denied();
        }
        if (!in_array($reason, self::REASONS, true)) {
            return $this->fail('Choose a reason.');
        }
        $details = $this->clip($details, self::DETAILS_MAX);
        if ($reason === 'other' && $details === '') {
            return $this->fail("Tell the reviewers what's wrong.");
        }
        $hides = in_array($reason, self::HIDE_REASONS, true);
        $px = DB_PREFIX;

        $this->db->BeginTrans();
        try {
            $photo = $this->lockPhoto($photoId);
            if ($photo === null || $photo['status'] === 'removed') {
                $this->db->RollbackTrans();
                return $this->denied();
            }
            if ($this->row(
                "SELECT imp_takedown_id FROM {$px}imp_takedown
                  WHERE imp_photo_id = :photo AND filed_by = :actor AND reason = :reason
                    AND kind = 'request' AND status = 'open'",
                ['photo' => $photoId, 'actor' => $this->actor, 'reason' => $reason]
            ) !== null) {
                $this->db->RollbackTrans();
                return $this->fail("You've already reported this photo for that reason.");
            }
            $ok = $this->exec(
                "INSERT INTO {$px}imp_takedown (imp_photo_id, kind, reason, details, filed_by, filed_at, status)
                 VALUES (:photo, 'request', :reason, :details, :actor, NOW(), 'open')",
                ['photo' => $photoId, 'reason' => $reason, 'details' => $details, 'actor' => $this->actor]
            );
            // Read back by (photo, filer, reason, open): at most one such row, guarded above under the photo lock.
            $new = $ok ? $this->row(
                "SELECT imp_takedown_id FROM {$px}imp_takedown
                  WHERE imp_photo_id = :photo AND filed_by = :actor AND reason = :reason
                    AND kind = 'request' AND status = 'open'
                  ORDER BY imp_takedown_id DESC LIMIT 1",
                ['photo' => $photoId, 'actor' => $this->actor, 'reason' => $reason]
            ) : null;
            if ($new === null) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
            if ($hides && $photo['status'] === 'active'
                && !$this->setPhotoStatus($photoId, 'hidden')) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpTakedown::request rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }

        $id = (int) $new['imp_takedown_id'];
        $this->audit(
            'takedownRequest',
            ['imp_photo_id' => $photoId, 'reason' => $reason],
            'imp_takedown',
            $id,
            ['photo_status' => $photo['status']],
            ['status' => 'open', 'photo_status' => $hides ? 'hidden' : $photo['status']]
        );
        if ($hides && $photo['status'] === 'active') {
            $this->pushStatus($photoId, 'hidden');
        }
        return $this->ok(['TakedownId' => $id, 'Hidden' => $hides]);
    }

    // -----------------------------------------------------------------------
    // Direct takedown
    // -----------------------------------------------------------------------

    /**
     * Remove a photo outright. Managers of one of its placements where IMP is
     * on, ORK admins, and the uploader of a photo no other group was given
     * (ImpPhoto::canRemove); officers who only see it from below file a report
     * instead.
     *
     * $onBehalf, when someone outside the ORK asked (a photographer, a person
     * shown, a parent): RequesterName (required then), RequesterContact and
     * ReceivedAt ('Y-m-d' or 'Y-m-d H:i', not in the future; '' = unknown).
     *
     * @param array{RequesterName?:string, RequesterContact?:string, ReceivedAt?:string} $onBehalf
     */
    public function direct(int $photoId, string $reason, string $note, array $onBehalf = []): array
    {
        if ($this->photoRow($photoId) === null || !Ork3::$Lib->impphoto->canRemove($this->actor, $photoId)) {
            return $this->denied();
        }
        if (!in_array($reason, self::REASONS, true)) {
            return $this->fail('Choose a reason.');
        }
        $note = $this->clip($note, self::NOTE_MAX);
        if ($reason === 'other' && $note === '') {
            return $this->fail('Say why the photo is coming down.');
        }
        $requester = $this->requester($onBehalf);
        if (isset($requester['Error'])) {
            return $this->fail($requester['Error']);
        }
        $px = DB_PREFIX;

        $this->db->BeginTrans();
        try {
            $photo = $this->lockPhoto($photoId);
            if ($photo === null || $photo['status'] === 'removed') {
                $this->db->RollbackTrans();
                return $this->fail('This photo was already removed.');
            }
            $ok = $this->exec(
                "INSERT INTO {$px}imp_takedown
                 (imp_photo_id, kind, reason, details, filed_by, filed_at, status, decided_by, decided_at, decision_note,
                  requester_name, requester_contact, received_at)
                 VALUES (:photo, 'direct', :reason, '', :actor, NOW(), 'removed', :actor2, NOW(), :note,
                  :rname, :rcontact, IF(:rcv = '', NULL, :rcv2))",
                [
                    'photo' => $photoId, 'reason' => $reason, 'actor' => $this->actor, 'actor2' => $this->actor, 'note' => $note,
                    'rname' => $requester['Name'], 'rcontact' => $requester['Contact'],
                    'rcv' => $requester['ReceivedAt'], 'rcv2' => $requester['ReceivedAt'],
                ]
            );
            // The photo lock serializes direct takedowns, and only one can land per photo.
            $new = $ok ? $this->row(
                "SELECT imp_takedown_id FROM {$px}imp_takedown
                  WHERE imp_photo_id = :photo AND kind = 'direct'
                  ORDER BY imp_takedown_id DESC LIMIT 1",
                ['photo' => $photoId]
            ) : null;
            if ($new === null || !$this->removeLocked($photoId, $note, 0)) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_DECIDE);
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_DECIDE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpTakedown::direct rolled back: ' . $e->getMessage());
            return $this->fail(self::E_DECIDE);
        }

        // Files can't roll back, so they go only after the commit. Leftovers are
        // logged here and caught by bin/imp-sweep-files.php.
        $leftover = Ork3::$Lib->impmedia->delete((string) $photo['file_key'], $photoId);
        $id = (int) $new['imp_takedown_id'];
        $post = ['status' => 'removed', 'photo_status' => 'removed', 'note' => $note];
        if ($requester['Name'] !== '') {
            $post += ['requester_name' => $requester['Name'], 'requester_contact' => $requester['Contact'], 'received_at' => $requester['ReceivedAt']];
        }
        if ($leftover) {
            $post['files_not_deleted'] = count($leftover);
        }
        $this->audit('takedownDirect', ['imp_photo_id' => $photoId, 'reason' => $reason], 'imp_takedown', $id, ['photo_status' => $photo['status']], $post);
        $this->pushStatus($photoId, 'removed');
        return $this->ok(['TakedownId' => $id, 'FilesNotDeleted' => count($leftover)]);
    }

    /**
     * The 'on behalf of' fields, validated: ['Name','Contact','ReceivedAt'],
     * or ['Error' => ...]. All '' when nobody outside was named.
     */
    private function requester(array $in): array
    {
        $name = $this->clip((string) ($in['RequesterName'] ?? ''), self::REQUESTER_NAME_MAX);
        $contact = $this->clip((string) ($in['RequesterContact'] ?? ''), self::REQUESTER_CONTACT_MAX);
        $raw = trim((string) ($in['ReceivedAt'] ?? ''));
        if ($name === '' && ($contact !== '' || $raw !== '')) {
            return ['Error' => 'Enter the name of the person who asked.'];
        }
        $at = '';
        if ($raw !== '') {
            $d = DateTime::createFromFormat('!Y-m-d H:i', $raw) ?: DateTime::createFromFormat('!Y-m-d', $raw);
            $errors = DateTime::getLastErrors();
            if ($d === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return ['Error' => 'Enter the date the request arrived.'];
            }
            if ($d->getTimestamp() > time() + 86400) {
                return ['Error' => "The request can't have arrived in the future."];
            }
            $at = $d->format('Y-m-d H:i:s');
        }
        return ['Name' => $name, 'Contact' => $contact, 'ReceivedAt' => $at];
    }

    // -----------------------------------------------------------------------
    // Queue
    // -----------------------------------------------------------------------

    /**
     * Open reports on photos placed exactly at [k,p], oldest first. Managers of
     * [k,p] only; ORK admins asking for [0,0] see every open report.
     */
    public function queue(int $k, int $p): array
    {
        $access = Ork3::$Lib->impaccess;
        if ($k < 0 || $p < 0 || !$access->isManager($this->actor, $k, $p)) {
            return $this->denied();
        }
        $rows = $this->queueRows($k, $p);
        $officer = $access->isOfficer($this->actor, $k, $p);
        $base = defined('UIR') ? UIR : '';
        $out = [];
        $names = [];
        foreach ($rows as $r) {
            // Where the photo lives: an escalated park photo isn't placed at the kingdom,
            // so the queue links to the owner's library (the kingdom officer's role climbs there).
            $ownerToken = ImpAccess::scopeToken((int) $r['owner_kingdom_id'], (int) $r['owner_park_id']);
            if (!isset($names[$ownerToken])) {
                $scope = $access->resolveScope($ownerToken);
                $names[$ownerToken] = $scope === null ? '' : (string) $scope['name'];
            }
            $id = (int) $r['imp_photo_id'];
            // The uploader reviewing a report about their own photo doesn't learn who filed it.
            $hideFiler = (int) $r['uploader_id'] === $this->actor;
            $out[] = [
                'TakedownId' => (int) $r['imp_takedown_id'],
                'PhotoId' => $id,
                'Title' => (string) $r['title'],
                'ThumbUrl' => $base . 'Imp/file/' . $id . '.thumb',
                'Reason' => (string) $r['reason'],
                'Details' => (string) $r['details'],
                'FiledBy' => $hideFiler ? '' : (string) $r['persona'],
                'FiledByHidden' => $hideFiler,
                'FiledAt' => (string) $r['filed_at'],
                'PhotoStatus' => (string) $r['photo_status'],
                // Sent up from one of the kingdom's parks: the park's officer uploaded the photo and can't reinstate it.
                'Escalated' => !empty($r['escalated']),
                // Bringing back a photo reported for a hide reason is an officer's call; a lead can only remove it.
                'CanReinstate' => $officer || !in_array((string) $r['reason'], self::HIDE_REASONS, true),
                'OwnerToken' => $ownerToken,
                'OwnerName' => $names[$ownerToken],
            ];
        }
        return $this->ok(['Takedowns' => $out]);
    }

    /** Open reports in queue($k, $p), for the pending badge; 0 for anyone who may not see that queue. */
    public function openCount(int $k, int $p): int
    {
        if ($k < 0 || $p < 0 || !Ork3::$Lib->impaccess->isManager($this->actor, $k, $p)) {
            return 0;
        }
        return count($this->queueRows($k, $p));
    }

    /**
     * The rows of queue($k, $p), oldest first: open reports on photos placed
     * exactly at [k,p], plus, at kingdom level, the hide-reason reports on its
     * parks' photos that the park can't settle because the photo's uploader
     * manages that park (and may not reinstate it).
     *
     * @return list<array<string, mixed>>
     */
    private function queueRows(int $k, int $p): array
    {
        $px = DB_PREFIX;
        $select = "SELECT t.imp_takedown_id, t.reason, t.details, t.filed_at, ph.imp_photo_id, ph.title, ph.status AS photo_status,
                          ph.uploader_id, ph.owner_kingdom_id, ph.owner_park_id, COALESCE(m.persona, '') AS persona
                     FROM {$px}imp_takedown t
                     JOIN {$px}imp_photo ph ON ph.imp_photo_id = t.imp_photo_id
                     LEFT JOIN {$px}mundane m ON m.mundane_id = t.filed_by
                    WHERE t.status = 'open' AND t.kind = 'request' AND ph.status <> 'removed'";
        [$where, $bind] = $this->queueWhere($k, $p);
        $rows = [];
        foreach ($this->rows("{$select} AND ({$where})", $bind) as $r) {
            $rows[(int) $r['imp_takedown_id']] = $r;
        }
        // The parks' own reports go up to the kingdom's officers; its leads have no role in the parks.
        if ($k > 0 && $p === 0 && Ork3::$Lib->impaccess->isOfficer($this->actor, $k, 0)) {
            $access = Ork3::$Lib->impaccess;
            $hide = "'" . implode("','", self::HIDE_REASONS) . "'";
            foreach ($this->rows("{$select} AND t.reason IN ({$hide}) AND ph.owner_kingdom_id = :k AND ph.owner_park_id > 0", ['k' => $k]) as $r) {
                $id = (int) $r['imp_takedown_id'];
                if (!isset($rows[$id]) && $access->isOfficer((int) $r['uploader_id'], $k, (int) $r['owner_park_id'])) {
                    $rows[$id] = $r + ['escalated' => true];
                }
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$a['filed_at'], (int) $a['imp_takedown_id']] <=> [$b['filed_at'], (int) $b['imp_takedown_id']]);
        return $rows;
    }

    /**
     * Photos placed exactly at [k,p]: owned there, or (kingdom level) shared
     * in. For an ORK admin [0,0] is every open report; an Amtgard lead there
     * sees only the reports on Amtgard's own library.
     *
     * @return array{0:string, 1:array<string, int>}
     */
    private function queueWhere(int $k, int $p): array
    {
        if ($k === 0 && $p === 0 && Ork3::$Lib->impaccess->isOrkAdmin($this->actor)) {
            return ['1 = 1', []];
        }
        $where = '(ph.owner_kingdom_id = :k AND ph.owner_park_id = :p)';
        $bind = ['k' => $k, 'p' => $p];
        if ($p === 0) {
            $where .= ' OR EXISTS (SELECT 1 FROM ' . DB_PREFIX . "imp_share s
                                    WHERE s.imp_photo_id = ph.imp_photo_id AND s.status = 'approved'
                                      AND s.target_kingdom_id = :sk)";
            $bind['sk'] = $k;
        }
        return [$where, $bind];
    }

    // -----------------------------------------------------------------------
    // Decide
    // -----------------------------------------------------------------------

    /**
     * 'reinstate' or 'remove' an open report. Managers of any placement; ORK
     * admins. A hide-reason report (minor, no consent, photographer) can't be
     * reinstated by the photo's uploader or the report's filer unless they are
     * an ORK admin, nor by a Marketing lead who is not an officer (refusals are
     * audited), and its reinstate needs a note.
     */
    public function decide(int $takedownId, string $outcome, string $note): array
    {
        $px = DB_PREFIX;
        $t = $takedownId > 0
            ? $this->row(
                "SELECT t.imp_takedown_id, t.imp_photo_id, t.reason, t.filed_by, COALESCE(ph.uploader_id, 0) AS uploader_id,
                        COALESCE(ph.owner_kingdom_id, 0) AS owner_kingdom_id, COALESCE(ph.owner_park_id, 0) AS owner_park_id
                   FROM {$px}imp_takedown t
                   LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = t.imp_photo_id
                  WHERE t.imp_takedown_id = :tid",
                ['tid' => $takedownId]
            )
            : null;
        if ($t === null) {
            return $this->fail('Unknown report.');
        }
        $photoId = (int) $t['imp_photo_id'];
        if (!$this->managesPlacement($photoId)) {
            return $this->denied();
        }
        if ($outcome !== 'reinstate' && $outcome !== 'remove') {
            return $this->fail('Choose reinstate or remove.');
        }
        $note = $this->clip($note, self::NOTE_MAX);
        if ($outcome === 'reinstate' && in_array((string) $t['reason'], self::HIDE_REASONS, true)) {
            if (!$this->managesPlacement($photoId, true)) {
                $this->audit(
                    'takedownReinstateRefused',
                    ['imp_takedown_id' => $takedownId, 'imp_photo_id' => $photoId, 'reason' => (string) $t['reason'], 'actor_is' => 'lead'],
                    'imp_takedown',
                    $takedownId
                );
                return $this->denied('Only an officer can put this photo back. You can remove it, or leave the report for an officer.');
            }
            $self = $this->actor === (int) $t['uploader_id'] ? 'uploader' : ($this->actor === (int) $t['filed_by'] ? 'filer' : '');
            if ($self !== '' && !Ork3::$Lib->impaccess->isOrkAdmin($this->actor)) {
                $this->audit(
                    'takedownReinstateRefused',
                    ['imp_takedown_id' => $takedownId, 'imp_photo_id' => $photoId, 'reason' => (string) $t['reason'], 'actor_is' => $self],
                    'imp_takedown',
                    $takedownId
                );
                return $this->denied(($self === 'uploader'
                    ? 'You uploaded this photo, so another officer has to decide whether it comes back.'
                    : 'You filed this report, so another officer has to decide whether the photo comes back.')
                    . ' ' . $this->waitsAt($self, (int) $t['owner_kingdom_id'], (int) $t['owner_park_id']));
            }
            if ($note === '') {
                return $this->fail('Add a note saying why the photo can come back.');
            }
        }
        $status = $outcome === 'reinstate' ? 'reinstated' : 'removed';

        $this->db->BeginTrans();
        try {
            // Same lock order as request() and direct(): photo row, then report row.
            $photo = $this->lockPhoto($photoId);
            $cur = $this->row("SELECT status FROM {$px}imp_takedown WHERE imp_takedown_id = :tid FOR UPDATE", ['tid' => $takedownId]);
            if ($photo === null || $cur === null || $cur['status'] !== 'open') {
                $this->db->RollbackTrans();
                return $this->fail('This report was already decided.');
            }
            if ($outcome === 'reinstate') {
                $result = $this->reinstateLocked($takedownId, $photoId, $photo, $note);
            } else {
                $result = $this->removeLocked($photoId, $note, $takedownId)
                    ? $this->ok(['PhotoStatus' => 'removed']) : $this->fail(self::E_DECIDE);
            }
            if ((int) $result['Status'] !== 0) {
                $this->db->RollbackTrans();
                return $result;
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_DECIDE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpTakedown::decide rolled back: ' . $e->getMessage());
            return $this->fail(self::E_DECIDE);
        }

        // Files can't roll back, so a removal deletes them only after the commit. Leftovers are
        // logged, recorded on the audit row and caught by bin/imp-sweep-files.php.
        $leftover = $outcome === 'remove' ? Ork3::$Lib->impmedia->delete((string) $photo['file_key'], $photoId) : [];
        $photoAfter = (string) $result['PhotoStatus'];
        $post = ['status' => $status, 'photo_status' => $photoAfter, 'note' => $note];
        if ($leftover) {
            $post['files_not_deleted'] = count($leftover);
        }
        $this->audit(
            'takedownDecide',
            ['imp_takedown_id' => $takedownId, 'imp_photo_id' => $photoId, 'outcome' => $outcome],
            'imp_takedown',
            $takedownId,
            ['status' => 'open', 'photo_status' => $photo['status']],
            $post
        );
        $this->pushStatus($photoId, $photoAfter);
        return $this->ok(['TakedownStatus' => $status, 'PhotoStatus' => $photoAfter, 'FilesNotDeleted' => count($leftover)]);
    }

    /**
     * The push half of takedown propagation (spec 7.8): after the commit, tell
     * every shipped Marketing module the photo's new status. A module failure
     * is logged and never blocks the takedown.
     */
    private function pushStatus(int $photoId, string $status): void
    {
        try {
            $suite = Ork3::$Lib->impsuite;
            $prev = $suite->actor();
            $suite->setActor($this->actor);
            try {
                $suite->photoStatusChanged($photoId, $status);
            } finally {
                $suite->setActor($prev);
            }
        } catch (\Throwable $e) {
            error_log('ImpTakedown: photoStatusChanged(' . $photoId . ', ' . $status . ') failed: ' . $e->getMessage());
        }
    }

    /**
     * Close this report as reinstated. A hidden photo goes back to active only
     * when no other open hide-reason report remains; otherwise it stays hidden.
     */
    private function reinstateLocked(int $takedownId, int $photoId, array $photo, string $note): array
    {
        $px = DB_PREFIX;
        $hide = "'" . implode("','", self::HIDE_REASONS) . "'";
        if (!$this->closeReport($takedownId, 'reinstated', $note)) {
            return $this->fail(self::E_DECIDE);
        }
        $other = $this->row(
            "SELECT imp_takedown_id FROM {$px}imp_takedown
              WHERE imp_photo_id = :photo AND imp_takedown_id <> :tid
                AND status = 'open' AND reason IN ({$hide}) LIMIT 1",
            ['photo' => $photoId, 'tid' => $takedownId]
        );
        $after = (string) $photo['status'];
        if ($after === 'hidden' && $other === null) {
            if (!$this->setPhotoStatus($photoId, 'active')) {
                return $this->fail(self::E_DECIDE);
            }
            $after = 'active';
        }
        return $this->ok(['PhotoStatus' => $after]);
    }

    // -----------------------------------------------------------------------
    // Mine
    // -----------------------------------------------------------------------

    /** The actor's own reports with their outcomes, newest first. */
    public function mine(): array
    {
        if ($this->actor <= 0) {
            return $this->ok(['Reports' => []]);
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT t.imp_takedown_id, t.imp_photo_id, t.reason, t.status, t.decision_note, t.filed_at, t.decided_at,
                    COALESCE(ph.title, '') AS title
               FROM {$px}imp_takedown t
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = t.imp_photo_id
              WHERE t.filed_by = :actor AND t.kind = 'request'
              ORDER BY t.filed_at DESC, t.imp_takedown_id DESC",
            ['actor' => $this->actor]
        );
        return $this->ok(['Reports' => array_map(static fn (array $r): array => [
            'TakedownId' => (int) $r['imp_takedown_id'],
            'PhotoId' => (int) $r['imp_photo_id'],
            'Title' => (string) $r['title'],
            'Reason' => (string) $r['reason'],
            'Status' => (string) $r['status'],
            'DecisionNote' => (string) $r['decision_note'],
            'FiledAt' => (string) $r['filed_at'],
            'DecidedAt' => (string) ($r['decided_at'] ?? ''),
        ], $rows)]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Mark the photo removed, reject its pending share requests and close its
     * open reports as removed. Run inside a transaction holding the photo
     * lock; the files go after the commit.
     */
    private function removeLocked(int $photoId, string $note, int $takedownId): bool
    {
        if (!$this->setPhotoStatus($photoId, 'removed')) {
            return false;
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . "imp_share
                SET status = 'rejected', decided_by = :actor, decided_at = NOW(), reason = 'Photo removed'
              WHERE imp_photo_id = :photo AND status = 'pending'",
            ['actor' => $this->actor, 'photo' => $photoId]
        )) {
            return false;
        }
        return $this->exec(
            'UPDATE ' . DB_PREFIX . "imp_takedown
                SET status = 'removed', decided_by = :actor, decided_at = NOW(),
                    decision_note = IF(imp_takedown_id = :tid, :note, decision_note)
              WHERE imp_photo_id = :photo AND status = 'open'",
            ['actor' => $this->actor, 'tid' => $takedownId, 'note' => $note, 'photo' => $photoId]
        );
    }

    private function closeReport(int $takedownId, string $status, string $note): bool
    {
        return $this->exec(
            'UPDATE ' . DB_PREFIX . "imp_takedown
                SET status = :status, decided_by = :actor, decided_at = NOW(), decision_note = :note
              WHERE imp_takedown_id = :tid AND status = 'open'",
            ['status' => $status, 'actor' => $this->actor, 'note' => $note, 'tid' => $takedownId]
        );
    }

    private function setPhotoStatus(int $photoId, string $status): bool
    {
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_photo SET status = :status, updated_at = NOW() WHERE imp_photo_id = :photo',
            ['status' => $status, 'photo' => $photoId]
        );
    }

    /** Lock the photo row and return its current status and file key. */
    private function lockPhoto(int $photoId): ?array
    {
        return $this->row(
            'SELECT imp_photo_id, status, file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = :id FOR UPDATE',
            ['id' => $photoId]
        );
    }

    /** @return array<string, mixed>|null */
    private function photoRow(int $photoId): ?array
    {
        if ($photoId <= 0) {
            return null;
        }
        return $this->row('SELECT imp_photo_id, status FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = :id AND status <> \'pending\'', ['id' => $photoId]);
    }

    /**
     * True when the actor holds a role at one of the photo's enabled
     * placements (roles climb from higher scopes, as on the pages), or at one
     * of their own scopes from which the photo is visible, hidden included.
     * ORK admins count as managers everywhere.
     */
    private function canSee(int $photoId): bool
    {
        if ($this->actor <= 0) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        $photos = Ork3::$Lib->impphoto;
        if ($access->isOrkAdmin($this->actor)) {
            $r = $this->photoRow($photoId);
            return $r !== null && $r['status'] !== 'removed';
        }
        // No role needed for one's own: the photo's donor, and a player tagged in it.
        if (($this->photoRow($photoId)['status'] ?? '') === 'active' && $photos->canServeOwn($this->actor, $photoId)) {
            return true;
        }
        // A role at a placement itself, including one that climbs from a higher
        // scope (the same roleFor() the pages gate on).
        if ($photos->holdsPlacementRole($this->actor, $photoId, false)) {
            return true;
        }
        foreach ($access->myScopes($this->actor) as $s) {
            if ($photos->isVisible($photoId, (int) $s['kingdom_id'], (int) $s['park_id'], true)) {
                return true;
            }
        }
        return false;
    }

    /** The actor runs Marketing at one of the photo's placements; with $officer, holds office at one. */
    private function managesPlacement(int $photoId, bool $officer = false): bool
    {
        if ($this->actor <= 0) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        if ($access->isOrkAdmin($this->actor)) {
            return true;
        }
        foreach (Ork3::$Lib->impphoto->placements($photoId) as [$k, $p]) {
            if ($officer ? $access->isOfficer($this->actor, (int) $k, (int) $p) : $access->isManager($this->actor, (int) $k, (int) $p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Where a hide-reason report the actor may not reinstate waits: a park
     * photo uploaded by its park's officer goes up to the kingdom's queue
     * (queueRows), anything else stays in the owner scope's queue for its
     * other officers; ORK admins see every open report.
     */
    private function waitsAt(string $self, int $k, int $p): string
    {
        $access = Ork3::$Lib->impaccess;
        if ($self === 'uploader' && $p > 0) {
            $p = 0;
        }
        if ($k === 0 && $p === 0) {
            return 'It waits for the ORK administrators.';
        }
        $scope = $access->resolveScope(ImpAccess::scopeToken($k, $p));
        $name = $scope === null ? 'the group that owns the photo' : (string) $scope['name'];
        return 'It waits on the Approvals page for ' . $name . ', where another officer or an ORK administrator can decide it.';
    }

    private function clip(string $s, int $max): string
    {
        return trim(mb_substr(trim($s), 0, $max));
    }
}
