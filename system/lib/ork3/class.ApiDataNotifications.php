<?php

/**
 * Notification queries for API v2 (orkservice/Api/src/V2/Resources/MeExtrasResource.php). New SQL for the player's
 * own notification list lives here: bound parameters only (gate 5), public methods have an underscore in their name,
 * the constructor does no I/O, and there is no authorization logic (the caller passes the signed-in player's id).
 *
 * The page query never writes, and reading a notification never marks it read (the website does that from its own bell
 * menu; v2 does it only through POST /me/notifications/read). W-25 adds the three write wrappers below: Notification's
 * methods take the actor and return void, so each wrapper returns the standard flat shape (Status 0 ok, -1 not found) and
 * every one acts on the given player's own rows only (the domain filters on mundane_id; nothing takes an owner from input).
 */
class ApiDataNotifications extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of a player's non-dismissed notifications, newest first, keyset-paginated on
     * (created_at DESC, notification_id DESC). Notification::GetForUser has an uncapped LIMIT and no offset (P2-33).
     *
     * The position is the id of the last notification RETURNED to the caller; the sort key is re-read here, so a
     * cursor carries nothing but an id. Every row belongs to the caller, so nothing is dropped after the query.
     * Served by recipient_panel (mundane_id, dismissed_at, created_at), which InnoDB extends with the primary key.
     *
     * @param int|null $after_id id of the last row of the previous page (from the cursor)
     * @return array{rows: list<array<string,mixed>>, next: int|null} at most $limit rows; `next` is the id to continue after
     */
    public function notifications_page(int $player_id, int $limit, ?int $after_id): array
    {
        $limit = max(1, min(200, $limit));
        $anchor = null;
        if ($after_id !== null) {
            $this->db->Clear();
            $this->db->pid = $player_id;
            $this->db->aid = $after_id;
            $rs = $this->db->DataSet('SELECT created_at, notification_id FROM ' . DB_PREFIX . 'notification WHERE notification_id = :aid AND mundane_id = :pid');
            $this->assertOk($rs, 'notifications_page anchor');
            if ($rs && $rs->Next()) {
                $anchor = ['created_at' => (string)$rs->created_at, 'id' => (int)$rs->notification_id];
            }
            if ($anchor === null) {
                return ['rows' => [], 'next' => null]; // the anchor row is gone (cannot happen with a signed cursor)
            }
        }

        $this->db->Clear();
        $this->db->pid = $player_id;
        if ($anchor !== null) {
            $this->db->c1 = $anchor['created_at'];
            $this->db->c2 = $anchor['created_at'];
            $this->db->aid = $anchor['id'];
        }
        $rs = $this->db->DataSet(
            'SELECT notification_id, type, message, link, read_at, created_at FROM ' . DB_PREFIX . 'notification'
            . ' WHERE mundane_id = :pid AND dismissed_at IS NULL'
            . ($anchor !== null ? ' AND (created_at < :c1 OR (created_at = :c2 AND notification_id < :aid))' : '')
            . ' ORDER BY created_at DESC, notification_id DESC'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->assertOk($rs, 'notifications_page');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = (int)$rows[$limit - 1]['notification_id'];
        }
        return ['rows' => $rows, 'next' => $next];
    }

    /** POST /me/notifications/read: every unread, non-dismissed notification of the player gets read_at. @return array{Status:int} */
    public function mark_all_read(int $player_id): array
    {
        (new \Notification())->MarkAllRead($player_id);
        return ['Status' => 0];
    }

    /**
     * DELETE /me/notifications/{id}: dismiss one of the player's notifications. Dismissing an already dismissed one is
     * harmless; a row that is not the player's (or does not exist) is -1, and nothing changes.
     *
     * @return array{Status:int}
     */
    public function dismiss_one(int $player_id, int $notification_id): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->nid = $notification_id;
        $rs = $this->db->DataSet('SELECT notification_id FROM ' . DB_PREFIX . 'notification WHERE notification_id = :nid AND mundane_id = :pid');
        $this->assertOk($rs, 'dismiss_one');
        if (!$rs || !$rs->Next()) {
            return ['Status' => -1];
        }
        (new \Notification())->Dismiss($notification_id, $player_id);
        return ['Status' => 0];
    }

    /** DELETE /me/notifications: dismiss every notification of the player that is not dismissed yet. @return array{Status:int} */
    public function dismiss_all(int $player_id): array
    {
        (new \Notification())->DismissAll($player_id);
        return ['Status' => 0];
    }

    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataNotifications::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
