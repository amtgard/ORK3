<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner reminders: the in-app bell only (ork_notification, type
 * 'imp_plan'). No email, ever.
 *
 * Every notice is claimed in the ledger (ork_imp_plan_notice, unique on item,
 * kind, ref and person) before it is sent: the row is inserted with a random
 * claim, read back by its unique key, and the bell row is written only when
 * the stored claim is ours (planner design Ruling A12; LAST_INSERT_ID() after
 * INSERT IGNORE is not trusted). Two page loads racing on one notice send it
 * once.
 *
 * Bell links are stored for other people, so they are built with
 * ImpSuite::publicUrl(), never with UIR: a crafted Host header cannot put a
 * foreign address in someone else's bell.
 *
 * This is the first pass (ledger, assignment notice, clearDue); the sweep,
 * upNext, badge, week and needsYou arrive with the items.
 */
class ImpPlanReminder
{
    use ImpPlanBase;

    /** Nothing is sent for an item more than this many days past overdue (Ruling A18). */
    public const LOOKBACK_DAYS = 14;

    /** More than this many due notices on one local date in one scope become one bundle. */
    public const BUNDLE_OVER = 3;

    /** Ledger kinds tied to an item's dates; clearDue() drops these after a move. */
    public const DUE_KINDS = ['due_soon', 'due_now', 'overdue', 'overdue_creator', 'followup_soon', 'followup_overdue'];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * Claim the ledger row for (item, kind, ref, person) and send the bell
     * notice only when this call made the claim. Returns whether it sent.
     * $itemId 0 is a bundle (no single item).
     */
    public function notifyOnce(int $itemId, string $kind, int $ref, int $mundaneId, string $message, string $link): bool
    {
        if ($itemId < 0 || $mundaneId <= 0 || $kind === '' || strlen($kind) > 32) {
            return false;
        }
        $key = ['item' => $itemId, 'kind' => $kind, 'ref' => $ref, 'uid' => $mundaneId];
        $claim = bin2hex(random_bytes(8));
        $this->exec(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_notice
                (imp_plan_item_id, kind, ref, mundane_id, claim, sent_at)
             VALUES (:item, :kind, :ref, :uid, :claim, :at)',
            $key + ['claim' => $claim, 'at' => gmdate('Y-m-d H:i:s')]
        );
        $row = $this->row(
            'SELECT claim FROM ' . DB_PREFIX . 'imp_plan_notice
              WHERE imp_plan_item_id = :item AND kind = :kind AND ref = :ref AND mundane_id = :uid',
            $key
        );
        if ($row === null || (string) $row['claim'] !== $claim) {
            return false;
        }
        return (int) Ork3::$Lib->notification->Add($mundaneId, 'imp_plan', $message, $link) > 0;
    }

    /**
     * The 'assigned' notice to a new assignee: "You're down for: {title} ·
     * {date} ({group})". Never sent to the actor themself, nor for an unknown
     * item. Once per (item, assignee).
     */
    public function notifyAssigned(int $itemId, int $assigneeId): bool
    {
        if ($itemId <= 0 || $assigneeId <= 0 || $assigneeId === $this->actor) {
            return false;
        }
        $item = $this->row(
            'SELECT imp_plan_item_id, kingdom_id, park_id, title, plan_date
               FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id',
            ['id' => $itemId]
        );
        if ($item === null) {
            return false;
        }
        $k = (int) $item['kingdom_id'];
        $p = (int) $item['park_id'];
        $ts = strtotime((string) $item['plan_date'] . ' 00:00:00 UTC');
        $date = $ts === false ? (string) $item['plan_date'] : gmdate('D j M', $ts);
        $message = "You're down for: " . (string) $item['title'] . ' · ' . $date . ' (' . $this->scopeName($k, $p) . ')';
        return $this->notifyOnce($itemId, 'assigned', 0, $assigneeId, $message, $this->itemLink($k, $p, $itemId));
    }

    /**
     * Drop the item's date-bound ledger rows (due_*, overdue*, followup_*) so
     * a moved item can be reminded again. 'assigned', 'takedown' and
     * 'sent_back' rows are kept.
     */
    public function clearDue(int $itemId): void
    {
        if ($itemId <= 0) {
            return;
        }
        $this->exec(
            'DELETE FROM ' . DB_PREFIX . "imp_plan_notice
              WHERE imp_plan_item_id = :id
                AND kind IN ('" . implode("', '", self::DUE_KINDS) . "')",
            ['id' => $itemId]
        );
    }

    /** The absolute, Host-independent link to an item card; $kit adds &kit=1 (the post-now kit). */
    private function itemLink(int $k, int $p, int $itemId, bool $kit = false): string
    {
        return ImpSuite::publicUrl('ImpPlan/item/' . ImpAccess::scopeToken($k, $p) . '&id=' . $itemId . ($kit ? '&kit=1' : ''));
    }
}
