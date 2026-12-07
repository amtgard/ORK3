<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP takedowns. Anyone with a role at a scope that can see a photo may report
 * it; consent, photographer and minor reports hide it at once, pending review.
 * Managers of any scope that can see it may remove it directly. Placement
 * managers (and ORK admins) review open reports: reinstate puts the photo back,
 * remove deletes its files and keeps the row as 'removed'.
 */
class ImpTakedown
{
    use ImpDb;

    public const HIDE_REASONS = ['no_consent', 'photographer', 'minor'];

    public const REASONS = ['no_consent', 'photographer', 'minor', 'inappropriate', 'other'];

    private const DETAILS_MAX = 1000;
    private const NOTE_MAX = 500;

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
        if ($this->photoRow($photoId) === null || !$this->canSee($photoId, false)) {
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
        return $this->ok(['TakedownId' => $id, 'Hidden' => $hides]);
    }

    // -----------------------------------------------------------------------
    // Direct takedown
    // -----------------------------------------------------------------------

    /** Remove a photo outright. Managers of any scope that can see it; ORK admins anywhere. */
    public function direct(int $photoId, string $reason, string $note): array
    {
        if ($this->photoRow($photoId) === null || !$this->canSee($photoId, true)) {
            return $this->denied();
        }
        if (!in_array($reason, self::REASONS, true)) {
            return $this->fail('Choose a reason.');
        }
        $note = $this->clip($note, self::NOTE_MAX);
        if ($reason === 'other' && $note === '') {
            return $this->fail('Say why the photo is coming down.');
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
                 (imp_photo_id, kind, reason, details, filed_by, filed_at, status, decided_by, decided_at, decision_note)
                 VALUES (:photo, 'direct', :reason, '', :actor, NOW(), 'removed', :actor2, NOW(), :note)",
                ['photo' => $photoId, 'reason' => $reason, 'actor' => $this->actor, 'actor2' => $this->actor, 'note' => $note]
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

        // Files can't roll back, so they go only after the commit.
        Ork3::$Lib->impmedia->delete((string) $photo['file_key']);
        $id = (int) $new['imp_takedown_id'];
        $this->audit(
            'takedownDirect',
            ['imp_photo_id' => $photoId, 'reason' => $reason],
            'imp_takedown',
            $id,
            ['photo_status' => $photo['status']],
            ['status' => 'removed', 'photo_status' => 'removed', 'note' => $note]
        );
        return $this->ok(['TakedownId' => $id]);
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
        $px = DB_PREFIX;
        $bind = [];
        if ($k === 0 && $p === 0) {
            $where = '1 = 1';
        } else {
            $where = '(ph.owner_kingdom_id = :k AND ph.owner_park_id = :p)';
            $bind = ['k' => $k, 'p' => $p];
            if ($p === 0) {
                $where .= " OR EXISTS (SELECT 1 FROM {$px}imp_share s
                                        WHERE s.imp_photo_id = ph.imp_photo_id AND s.status = 'approved'
                                          AND s.target_kingdom_id = :sk)";
                $bind['sk'] = $k;
            }
        }
        $rows = $this->rows(
            "SELECT t.imp_takedown_id, t.reason, t.details, t.filed_at, ph.imp_photo_id, ph.title, ph.status AS photo_status,
                    COALESCE(m.persona, '') AS persona
               FROM {$px}imp_takedown t
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = t.imp_photo_id
               LEFT JOIN {$px}mundane m ON m.mundane_id = t.filed_by
              WHERE t.status = 'open' AND t.kind = 'request' AND ph.status <> 'removed' AND ({$where})
              ORDER BY t.filed_at, t.imp_takedown_id",
            $bind
        );
        $base = defined('UIR') ? UIR : '';
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_photo_id'];
            $out[] = [
                'TakedownId' => (int) $r['imp_takedown_id'],
                'PhotoId' => $id,
                'Title' => (string) $r['title'],
                'ThumbUrl' => $base . 'Imp/file/' . $id . '.thumb',
                'Reason' => (string) $r['reason'],
                'Details' => (string) $r['details'],
                'FiledBy' => (string) $r['persona'],
                'FiledAt' => (string) $r['filed_at'],
                'PhotoStatus' => (string) $r['photo_status'],
            ];
        }
        return $this->ok(['Takedowns' => $out]);
    }

    // -----------------------------------------------------------------------
    // Decide
    // -----------------------------------------------------------------------

    /** 'reinstate' or 'remove' an open report. Managers of any placement; ORK admins. */
    public function decide(int $takedownId, string $outcome, string $note): array
    {
        $px = DB_PREFIX;
        $t = $takedownId > 0
            ? $this->row("SELECT imp_takedown_id, imp_photo_id, reason FROM {$px}imp_takedown WHERE imp_takedown_id = :tid", ['tid' => $takedownId])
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

        if ($outcome === 'remove') {
            Ork3::$Lib->impmedia->delete((string) $photo['file_key']);
        }
        $photoAfter = (string) $result['PhotoStatus'];
        $this->audit(
            'takedownDecide',
            ['imp_takedown_id' => $takedownId, 'imp_photo_id' => $photoId, 'outcome' => $outcome],
            'imp_takedown',
            $takedownId,
            ['status' => 'open', 'photo_status' => $photo['status']],
            ['status' => $status, 'photo_status' => $photoAfter, 'note' => $note]
        );
        return $this->ok(['TakedownStatus' => $status, 'PhotoStatus' => $photoAfter]);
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
     * Mark the photo removed and close its open reports as removed. Run inside
     * a transaction holding the photo lock; the files go after the commit.
     */
    private function removeLocked(int $photoId, string $note, int $takedownId): bool
    {
        if (!$this->setPhotoStatus($photoId, 'removed')) {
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
        return $this->row('SELECT imp_photo_id, status FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = :id', ['id' => $photoId]);
    }

    /**
     * True when the actor holds a role (a manager role when $managerOnly) at
     * one of the photo's enabled placements (roles climb from higher scopes,
     * as on the pages), or at one of their own scopes from which the photo is
     * visible, hidden included. ORK admins count as managers everywhere.
     */
    private function canSee(int $photoId, bool $managerOnly): bool
    {
        if ($this->actor <= 0) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        $photos = Ork3::$Lib->impphoto;
        if ($access->isManager($this->actor, 0, 0)) {
            $r = $this->photoRow($photoId);
            return $r !== null && $r['status'] !== 'removed';
        }
        // A role at a placement itself, including one that climbs from a higher
        // scope (the same roleFor() the pages gate on).
        if ($photos->holdsPlacementRole($this->actor, $photoId, $managerOnly)) {
            return true;
        }
        foreach ($access->myScopes($this->actor) as $s) {
            if ($managerOnly && $s['role'] !== 'manager') {
                continue;
            }
            if ($photos->isVisible($photoId, (int) $s['kingdom_id'], (int) $s['park_id'], true)) {
                return true;
            }
        }
        return false;
    }

    private function managesPlacement(int $photoId): bool
    {
        if ($this->actor <= 0) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        if ($access->isManager($this->actor, 0, 0)) {
            return true;
        }
        foreach (Ork3::$Lib->impphoto->placements($photoId) as [$k, $p]) {
            if ($access->isManager($this->actor, (int) $k, (int) $p)) {
                return true;
            }
        }
        return false;
    }

    private function clip(string $s, int $max): string
    {
        return trim(mb_substr(trim($s), 0, $max));
    }
}
