<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP share-up: a photo climbs the scope ladder one rung at a time (park ->
 * kingdom or principality -> parent kingdom -> Amtgard). Each request targets
 * the rung above the photo's highest current placement and is approved by a
 * manager of the scope it enters; ORK admins approve Amtgard-wide. Shares
 * always target a kingdom-level scope: [target_kingdom_id, 0], 0 = Amtgard.
 */
class ImpShare
{
    use ImpDb;

    private const REASON_MAX = 500;

    private const E_DECIDED = 'This request was already decided.';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Request
    // -----------------------------------------------------------------------

    /**
     * Ask to share the photo one rung up. Uploader or a manager of its highest
     * placement. The highest placement and the target are computed under the
     * photo-row lock, so a request can never target a stale rung.
     */
    public function request(int $photoId): array
    {
        if ($this->photoRow($photoId) === null) {
            return $this->denied();
        }
        $this->db->BeginTrans();
        try {
            $result = $this->requestLocked($photoId);
            if ((int) $result['Status'] !== 0) {
                $this->db->RollbackTrans();
                return $result;
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail("The request couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpShare::request rolled back: ' . $e->getMessage());
            return $this->fail("The request couldn't be saved. Please try again.");
        }

        $shareId = (int) $result['ShareId'];
        $targetK = (int) $result['TargetKingdomId'];
        $this->audit('shareRequest', ['imp_photo_id' => $photoId, 'target_kingdom_id' => $targetK], 'imp_share', $shareId, null, ['status' => 'pending']);
        return $this->ok(['ShareId' => $shareId, 'Target' => ImpAccess::scopeToken($targetK, 0)]);
    }

    /** The checks and insert of request(), run inside its transaction. */
    private function requestLocked(int $photoId): array
    {
        $px = DB_PREFIX;
        $access = Ork3::$Lib->impaccess;
        // Lock the photo row first: requests and decisions on one photo serialize here.
        $this->row("SELECT imp_photo_id FROM {$px}imp_photo WHERE imp_photo_id = :id FOR UPDATE", ['id' => $photoId]);
        $photo = $this->photoRow($photoId);
        if ($photo === null || $photo['status'] === 'removed') {
            return $this->denied();
        }
        $highest = $this->highestPlacement($photo);
        if (!$this->mayRequest($this->actor, $photo, $highest)) {
            return $this->denied();
        }
        if ($photo['status'] !== 'active') {
            return $this->fail('Only active photos can be shared.');
        }
        $target = $access->parentRung($highest[0], $highest[1]);
        if ($target === null) {
            return $this->fail('Already shared Amtgard-wide.');
        }
        $targetK = (int) $target[0];
        if (!$access->isEnabled($targetK, 0)) {
            return $this->fail("The photo library isn't turned on for " . $this->scopeName([$targetK, 0])
                . " yet, so the photo can't be shared there.");
        }
        if ($this->pendingId($photoId) > 0) {
            return $this->fail('A share request is already waiting.');
        }
        $ok = $this->exec(
            "INSERT INTO {$px}imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at)
             VALUES (:photo, :target, 'pending', :actor, NOW())",
            ['photo' => $photoId, 'target' => $targetK, 'actor' => $this->actor]
        );
        $shareId = $ok ? $this->pendingId($photoId) : 0;
        if ($shareId <= 0) {
            return $this->fail("The request couldn't be saved. Please try again.");
        }
        return $this->ok(['ShareId' => $shareId, 'TargetKingdomId' => $targetK]);
    }

    /**
     * May $uid ask to share the photo up? The uploader while they still hold a
     * role at one of its enabled placements, or a manager of its highest
     * placement. The library's "Request share up" button follows this.
     */
    public function canRequest(int $uid, int $photoId): bool
    {
        $photo = $this->photoRow($photoId);
        if ($photo === null || $photo['status'] === 'removed') {
            return false;
        }
        return $this->mayRequest($uid, $photo, $this->highestPlacement($photo));
    }

    /** @param array{0:int, 1:int} $highest */
    private function mayRequest(int $uid, array $photo, array $highest): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if (Ork3::$Lib->impaccess->isManager($uid, $highest[0], $highest[1])) {
            return true;
        }
        return (int) $photo['uploader_id'] === $uid
            && Ork3::$Lib->impphoto->holdsPlacementRole($uid, (int) $photo['imp_photo_id'], false);
    }

    // -----------------------------------------------------------------------
    // Queue
    // -----------------------------------------------------------------------

    /**
     * Pending shares into [k,0] (0 = Amtgard), oldest first. Managers of [k,0]
     * only. Only active photos: a hidden one waits on its takedown review, and
     * approving it is refused anyway.
     */
    public function queue(int $k): array
    {
        if ($k < 0 || !Ork3::$Lib->impaccess->isManager($this->actor, $k, 0)) {
            return $this->denied();
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT s.imp_share_id, s.requested_at, p.imp_photo_id, p.owner_kingdom_id, p.owner_park_id, p.title,
                    p.credit_required, p.photographer_credit, COALESCE(m.persona, '') AS persona
               FROM {$px}imp_share s
               JOIN {$px}imp_photo p ON p.imp_photo_id = s.imp_photo_id
               LEFT JOIN {$px}mundane m ON m.mundane_id = s.requested_by
              WHERE s.target_kingdom_id = {$k} AND s.status = 'pending' AND p.status = 'active'
              ORDER BY s.requested_at, s.imp_share_id"
        );
        $base = defined('UIR') ? UIR : '';
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_photo_id'];
            $out[] = [
                'ShareId' => (int) $r['imp_share_id'],
                'PhotoId' => $id,
                'Title' => (string) $r['title'],
                'ThumbUrl' => $base . 'Imp/file/' . $id . '.thumb',
                'From' => $this->scopeName($this->highestPlacement($r)),
                'RequestedBy' => (string) $r['persona'],
                'RequestedAt' => (string) $r['requested_at'],
                'CreditRequired' => (int) $r['credit_required'] === 1,
                'Credit' => (string) $r['photographer_credit'],
            ];
        }
        return $this->ok(['Shares' => $out]);
    }

    /** Pending shares in queue($k), for the pending badge; 0 for anyone who may not see that queue. */
    public function pendingCount(int $k): int
    {
        if ($k < 0 || !Ork3::$Lib->impaccess->isManager($this->actor, $k, 0)) {
            return 0;
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT COUNT(*) AS n FROM {$px}imp_share s
               JOIN {$px}imp_photo p ON p.imp_photo_id = s.imp_photo_id
              WHERE s.target_kingdom_id = {$k} AND s.status = 'pending' AND p.status = 'active'"
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    // -----------------------------------------------------------------------
    // Decide
    // -----------------------------------------------------------------------

    /** Approve or reject a pending share. Managers of the target while IMP is on there; a rejection needs a reason. */
    public function decide(int $shareId, bool $approve, string $reason): array
    {
        $px = DB_PREFIX;
        $share = $shareId > 0
            ? $this->row("SELECT imp_share_id, imp_photo_id, target_kingdom_id FROM {$px}imp_share WHERE imp_share_id = {$shareId}")
            : null;
        if ($share === null) {
            return $this->fail('Unknown request.');
        }
        $targetK = (int) $share['target_kingdom_id'];
        $photoId = (int) $share['imp_photo_id'];
        $access = Ork3::$Lib->impaccess;
        if (!$access->isManager($this->actor, $targetK, 0)) {
            return $this->denied();
        }
        if (!$access->isEnabled($targetK, 0)) {
            return $this->denied('The photo library is not turned on for ' . $this->scopeName([$targetK, 0]) . '.');
        }
        $reason = trim(mb_substr(trim($reason), 0, self::REASON_MAX));
        if (!$approve && $reason === '') {
            return $this->fail('Give the uploader a reason.');
        }
        $status = $approve ? 'approved' : 'rejected';

        $this->db->BeginTrans();
        try {
            // Same lock order as request(): photo row, then share row.
            $this->row("SELECT imp_photo_id FROM {$px}imp_photo WHERE imp_photo_id = {$photoId} FOR UPDATE");
            $cur = $this->row("SELECT status FROM {$px}imp_share WHERE imp_share_id = {$shareId} FOR UPDATE");
            if ($cur === null || $cur['status'] !== 'pending') {
                $this->db->RollbackTrans();
                return $this->fail(self::E_DECIDED);
            }
            // Approving a rung the photo already holds would be a no-op; rejecting such a
            // stale request stays allowed, since a pending row blocks new requests.
            if ($approve && in_array([$targetK, 0], Ork3::$Lib->impphoto->placements($photoId), true)) {
                $this->db->RollbackTrans();
                return $this->fail('This request is out of date.');
            }
            if ($approve) {
                $photo = $this->row("SELECT status FROM {$px}imp_photo WHERE imp_photo_id = {$photoId}");
                if ($photo === null || $photo['status'] !== 'active') {
                    $this->db->RollbackTrans();
                    return $this->fail('Only active photos can be shared.');
                }
            }
            $ok = $this->exec(
                "UPDATE {$px}imp_share
                    SET status = :status, decided_by = {$this->actor}, decided_at = NOW(), reason = :reason
                  WHERE imp_share_id = {$shareId} AND status = 'pending'",
                ['status' => $status, 'reason' => $reason]
            );
            if (!$ok) {
                $this->db->RollbackTrans();
                return $this->fail("The decision couldn't be saved. Please try again.");
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail("The decision couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpShare::decide rolled back: ' . $e->getMessage());
            return $this->fail("The decision couldn't be saved. Please try again.");
        }

        $this->audit(
            'shareDecide',
            ['imp_share_id' => $shareId, 'imp_photo_id' => $photoId, 'target_kingdom_id' => $targetK, 'approve' => $approve],
            'imp_share',
            $shareId,
            ['status' => 'pending'],
            ['status' => $status, 'reason' => $reason]
        );
        return $this->ok(['ShareStatus' => $status]);
    }

    // -----------------------------------------------------------------------
    // History
    // -----------------------------------------------------------------------

    /**
     * Every share row for the photo, oldest first, so the uploader sees
     * rejection reasons. Visible to the uploader while they still hold a role
     * at one of its placements, and to managers of any placement or of any
     * scope a request targeted who may still see the photo (ImpPhoto::
     * canServe); [] for anyone else.
     *
     * @return list<array<string, mixed>>
     */
    public function historyFor(int $photoId): array
    {
        $photo = $this->photoRow($photoId);
        if ($photo === null || $this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT s.imp_share_id, s.target_kingdom_id, s.status, s.requested_at, s.decided_at, s.reason,
                    COALESCE(rq.persona, '') AS requested_by, COALESCE(dc.persona, '') AS decided_by
               FROM {$px}imp_share s
               LEFT JOIN {$px}mundane rq ON rq.mundane_id = s.requested_by
               LEFT JOIN {$px}mundane dc ON dc.mundane_id = s.decided_by AND s.decided_by > 0
              WHERE s.imp_photo_id = {$photoId}
              ORDER BY s.imp_share_id"
        );
        if (!$this->mayReadHistory($photo, $rows)) {
            return [];
        }
        return array_map(fn (array $r): array => [
            'ShareId' => (int) $r['imp_share_id'],
            'Target' => ImpAccess::scopeToken((int) $r['target_kingdom_id'], 0),
            'TargetName' => $this->scopeName([(int) $r['target_kingdom_id'], 0]),
            'Status' => (string) $r['status'],
            'RequestedBy' => (string) $r['requested_by'],
            'RequestedAt' => (string) $r['requested_at'],
            'DecidedBy' => (string) $r['decided_by'],
            'DecidedAt' => (string) ($r['decided_at'] ?? ''),
            'Reason' => (string) $r['reason'],
        ], $rows);
    }

    private function mayReadHistory(array $photo, array $rows): bool
    {
        $photos = Ork3::$Lib->impphoto;
        $photoId = (int) $photo['imp_photo_id'];
        if ((int) $photo['uploader_id'] === $this->actor) {
            return $photos->holdsPlacementRole($this->actor, $photoId, false) || $photos->canServe($this->actor, $photoId);
        }
        if (!$photos->canServe($this->actor, $photoId)) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        $scopes = $this->placementsOf($photo);
        foreach ($rows as $r) {
            $scopes[] = [(int) $r['target_kingdom_id'], 0];
        }
        foreach (array_unique(array_map(static fn (array $s): string => $s[0] . ':' . $s[1], $scopes)) as $key) {
            [$k, $p] = array_map('intval', explode(':', $key));
            if ($access->isManager($this->actor, $k, $p)) {
                return true;
            }
        }
        return false;
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function photoRow(int $photoId): ?array
    {
        if ($photoId <= 0) {
            return null;
        }
        return $this->row(
            'SELECT imp_photo_id, owner_kingdom_id, owner_park_id, uploader_id, status
               FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId
        );
    }

    /** The owner scope first, then each approved share target as [k,0]. */
    private function placementsOf(array $photo): array
    {
        $placements = Ork3::$Lib->impphoto->placements((int) $photo['imp_photo_id']);
        return $placements ?: [[(int) $photo['owner_kingdom_id'], (int) $photo['owner_park_id']]];
    }

    /**
     * The placement furthest along the owner's ancestor ladder. Placements off
     * that ladder (none arise through request()) are ignored.
     *
     * @return array{0:int, 1:int}
     */
    private function highestPlacement(array $photo): array
    {
        $owner = [(int) $photo['owner_kingdom_id'], (int) $photo['owner_park_id']];
        $placements = $this->placementsOf($photo);
        $highest = $owner;
        foreach (Ork3::$Lib->impaccess->ancestors($owner[0], $owner[1]) as $rung) {
            $pair = [(int) $rung[0], (int) $rung[1]];
            if (in_array($pair, $placements, true)) {
                $highest = $pair;
            }
        }
        return $highest;
    }

    private function pendingId(int $photoId): int
    {
        $r = $this->row(
            'SELECT imp_share_id FROM ' . DB_PREFIX . "imp_share
              WHERE imp_photo_id = {$photoId} AND status = 'pending'
              ORDER BY imp_share_id DESC LIMIT 1"
        );
        return $r === null ? 0 : (int) $r['imp_share_id'];
    }

    /** @param array{0:int, 1:int} $scope */
    private function scopeName(array $scope): string
    {
        $s = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($scope[0], $scope[1]));
        return $s === null ? '' : (string) $s['name'];
    }
}
