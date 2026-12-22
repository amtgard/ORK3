<?php

require_once __DIR__ . '/verified_writes.php';

class Treasury extends Ork3
{
    use VerifiedWrites;

    /** Largest value a decimal(12,2) column holds; anything larger would be clamped or refused. */
    private const MAX_AMOUNT = 9999999999.99;

    /** The columns an officer can edit on an entry: what `version` covers. */
    private const ENTRY_EDITABLE = array('entry_date', 'direction', 'amount', 'category', 'payment_method',
        'description', 'counterparty', 'counterparty_player_id', 'reference_no');

    public function __construct()
    {
        parent::__construct();
        $this->split = new yapo($this->db, DB_PREFIX . 'split');
        $this->account = new yapo($this->db, DB_PREFIX . 'account');
        $this->transaction = new yapo($this->db, DB_PREFIX . 'transaction');
        // Treasury module (per-org ledger) yapo objects
        $this->entry = new yapo($this->db, DB_PREFIX . 'treasury_entry');
        $this->recon = new yapo($this->db, DB_PREFIX . 'treasury_reconciliation');
        $this->audit = new yapo($this->db, DB_PREFIX . 'treasury_audit');
    }

    /* =========================================================================
     * Treasury module: per-org (Kingdom/Park) financial ledger.
     * Officer-only; running balance is always computed from the opening anchor.
     * (Coexists with the legacy double-entry methods above on the same class so
     *  startup.php's autoloader keeps Ork3::$Lib->treasury / APIModel('Treasury').)
     * ========================================================================= */

    public static $CATEGORIES = array(
        'income' => array(
            'dues'          => 'Dues',
            'fundraiser'    => 'Fundraiser',
            'donation'      => 'Donation',
            'event_revenue' => 'Event Revenue',
            'park_dues'     => 'Dues from parks',
            'income_other'  => 'Other Income',
        ),
        'expense' => array(
            'supplies'       => 'Supplies',
            'equipment'      => 'Equipment',
            'site_rental'    => 'Site / Rental',
            'awards_regalia' => 'Awards / Regalia',
            'reimbursement'  => 'Reimbursement',
            'kingdom_dues'   => 'Dues sent to kingdom',
            'dues_refund'    => 'Dues refund',
            'expense_other'  => 'Other Expense',
        ),
    );

    /** Categories that only make sense in one kind of ledger. */
    private const OWNER_ONLY = array('park_dues' => 'kingdom', 'kingdom_dues' => 'park');

    /** $CATEGORIES without the ones this kind of ledger can't use. */
    public static function categoriesFor($owner_type): array
    {
        $owner_type = ($owner_type === 'park') ? 'park' : 'kingdom';
        $out = self::$CATEGORIES;
        foreach (self::OWNER_ONLY as $category => $only) {
            if ($only !== $owner_type) {
                unset($out['income'][$category], $out['expense'][$category]);
            }
        }
        return $out;
    }

    /** Resolve auth; returns mundane_id (>0) or 0 if unauthorized for this org. */
    private function authFor($token, $owner_type, $owner_id)
    {
        $owner_type = ($owner_type === 'park') ? 'park' : 'kingdom';
        $authType   = ($owner_type === 'park') ? AUTH_PARK : AUTH_KINGDOM;
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($token);
        if ($mundane_id > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, $authType, (int)$owner_id, AUTH_EDIT)) {
            return (int)$mundane_id;
        }
        return 0;
    }

    private function normType($t)
    {
        return ($t === 'park') ? 'park' : 'kingdom';
    }

    /** A real YYYY-MM-DD date, or null. Its result is safe to put in SQL. */
    private function cleanDate($d)
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m)) {
            return null;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $d : null;
    }

    private function categoryLabel($key)
    {
        return self::$CATEGORIES['income'][$key] ?? self::$CATEGORIES['expense'][$key] ?? (string)$key;
    }

    /** Opening baseline: array(id, as_of_date, actual_balance) or null if none. The balance is the one at the
     *  START of as_of_date: that day's entries count on top of it, earlier entries don't count at all.
     *  $lock (inside a transaction) = FOR UPDATE, so two officers can't set or change it at once. */
    private function openingRecon($owner_type, $owner_id, $lock = false)
    {
        global $DB;
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT id, as_of_date, actual_balance FROM " . DB_PREFIX . "treasury_reconciliation
			WHERE owner_type='$owner_type' AND owner_id=$owner_id AND is_opening=1 AND deleted_at IS NULL
			ORDER BY id ASC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
        // $DB is YapoMysql, whose DataSet() returns the result un-advanced; Next() fetches
        // the (only) row and populates the column properties.
        if ($rs && $rs->Next()) {
            return array('id' => (int)$rs->id, 'as_of_date' => $rs->as_of_date, 'actual_balance' => (float)$rs->actual_balance);
        }
        return null;
    }

    /** Running balance over non-deleted entries up to (and including) $upToDate (null = all). */
    private function ComputeBalanceAsOf($owner_type, $owner_id, $upToDate = null)
    {
        global $DB;
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $open       = $this->openingRecon($owner_type, $owner_id);
        $base       = $open ? $open['actual_balance'] : 0.0;
        $fromDate   = $open ? $open['as_of_date'] : null;

        $where = "owner_type='$owner_type' AND owner_id=$owner_id AND deleted_at IS NULL";
        if ($fromDate) {
            $where .= " AND entry_date >= '" . addslashes($fromDate) . "'";
        }
        if ($upToDate) {
            $where .= " AND entry_date <= '" . addslashes($upToDate) . "'";
        }

        $DB->Clear();
        $rs = $DB->DataSet("SELECT
			COALESCE(SUM(CASE WHEN direction='credit' THEN amount ELSE 0 END),0) AS credits,
			COALESCE(SUM(CASE WHEN direction='debit'  THEN amount ELSE 0 END),0) AS debits
			FROM " . DB_PREFIX . "treasury_entry WHERE $where");
        $credits = 0.0;
        $debits = 0.0;
        // $DB is YapoMysql: DataSet() returns un-advanced; Next() fetches the single aggregate row.
        if ($rs && $rs->Next()) {
            $credits = (float)$rs->credits;
            $debits = (float)$rs->debits;
        }
        // round to cents to avoid float drift
        return round($base + $credits - $debits, 2);
    }

    /** Book balance through a date: the figure SaveReconciliation compares against. */
    public function GetBalanceAsOf($token, $owner_type, $owner_id, $date)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $date = $this->cleanDate($date);
        if ($date === null) {
            return InvalidParameter('Invalid date.');
        }
        return Success(array('Balance' => $this->ComputeBalanceAsOf($owner_type, $owner_id, $date)));
    }

    public function HasOpeningBalance($token, $owner_type, $owner_id)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $open = $this->openingRecon($owner_type, $owner_id);
        return Success(array('HasOpening' => $open !== null, 'OpeningDate' => $open ? (string)$open['as_of_date'] : ''));
    }

    /** Cheap change-signal for polling: a small token that changes on any insert/edit/delete
     *  (entries) or insert/delete (reconciliations). Two indexed COUNT/MAX queries, no full scan. */
    public function GetRevision($token, $owner_type, $owner_id)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        global $DB;
        $owner_type = $this->normType($owner_type);
        $owner_id = (int)$owner_id;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT COUNT(*) n, COALESCE(MAX(id),0) mx,
			COALESCE(UNIX_TIMESTAMP(MAX(GREATEST(created_at, COALESCE(updated_at, created_at), COALESCE(deleted_at, created_at)))),0) ts
			FROM " . DB_PREFIX . "treasury_entry WHERE owner_type='$owner_type' AND owner_id=$owner_id");
        $en = 0;
        $emx = 0;
        $ets = 0;
        if ($rs && $rs->Next()) {
            $en = (int)$rs->n;
            $emx = (int)$rs->mx;
            $ets = (int)$rs->ts;
        }
        $DB->Clear();
        $rs2 = $DB->DataSet("SELECT COUNT(*) n, COALESCE(MAX(id),0) mx
			FROM " . DB_PREFIX . "treasury_reconciliation WHERE owner_type='$owner_type' AND owner_id=$owner_id");
        $rn = 0;
        $rmx = 0;
        if ($rs2 && $rs2->Next()) {
            $rn = (int)$rs2->n;
            $rmx = (int)$rs2->mx;
        }
        return Success(array('Rev' => $en . '-' . $emx . '-' . $ets . '.' . $rn . '-' . $rmx));
    }

    /** Display name of the org (park/kingdom) by id; page is already auth-gated. */
    public function GetOwnerName($token, $owner_type, $owner_id)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        global $DB;
        $owner_type = $this->normType($owner_type);
        $owner_id = (int)$owner_id;
        $DB->Clear();
        $name = '';
        $kingdom_id = $owner_id;
        if ($owner_type === 'park') {
            $rs = $DB->DataSet("SELECT name, kingdom_id FROM " . DB_PREFIX . "park WHERE park_id=$owner_id LIMIT 1");
            if ($rs && $rs->Next()) {
                $name = $rs->name;
                $kingdom_id = (int)$rs->kingdom_id;
            }
        } else {
            $rs = $DB->DataSet("SELECT name FROM " . DB_PREFIX . "kingdom WHERE kingdom_id=$owner_id LIMIT 1");
            if ($rs && $rs->Next()) {
                $name = $rs->name;
            }
        }
        return Success(array('Name' => $name, 'KingdomId' => (int)$kingdom_id));
    }

    /* ---- Treasury module: entry CRUD + audit ---- */

    public static $METHODS = array('cash' => 'Cash', 'check' => 'Check', 'digital' => 'Digital');

    private function validCategory($cat)
    {
        return isset(self::$CATEGORIES['income'][$cat]) || isset(self::$CATEGORIES['expense'][$cat]);
    }

    private function writeAudit($entry_id, $action, $mundane_id, $before, $after)
    {
        return $this->insertAudit('treasury_audit', 'entry_id', $entry_id, $action, $mundane_id, $before, $after);
    }

    /** The part of an entry row that GetEntry returns and the audit trail stores. */
    private function entryToArray($row)
    {
        return array_intersect_key($row, array_flip(array_merge(
            array('id', 'owner_type', 'owner_id', 'deleted_at'),
            self::ENTRY_EDITABLE
        )));
    }

    /** This org's entry row (voided ones included), or null. $lock (inside a transaction) = FOR UPDATE. */
    private function ownedEntry($id, $owner_type, $owner_id, $lock = false)
    {
        $row = $this->readRowFrom('treasury_entry', $id, $lock);
        return $row && $row['owner_type'] === $this->normType($owner_type) && (int)$row['owner_id'] === (int)$owner_id ? $row : null;
    }

    /** What points at this entry (dues record, refund, kingdom receipt), every value an int; null when
     *  the lookup failed. The live_* ids are 0 when that entry is missing or voided. Call inside the
     *  transaction with this entry locked: the entry at the other end is locked too, so that two officers
     *  can't each change one end while still seeing the other as it was. A plain read passes $lock = false. */
    private function links($id, $lock = true): ?array
    {
        $id = (int)$id;
        $rs = $this->read("SELECT COALESCE(p.id, 0) AS link_id, COALESCE(p.dues_id, 0) AS dues_id,
			COALESCE(p.refund_entry_id = x.id, 0) AS is_refund, COALESCE(t.kingdom_entry_id = x.id, 0) AS is_receipt,
			COALESCE(p.entry_id, 0) AS entry_id, COALESCE(p.refund_entry_id, 0) AS refund_entry_id,
			COALESCE(t.park_entry_id, 0) AS park_entry_id, COALESCE(t.kingdom_entry_id, 0) AS kingdom_entry_id
			FROM (SELECT $id AS id) x
			LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.entry_id = x.id OR p.refund_entry_id = x.id
			LEFT JOIN " . DB_PREFIX . "treasury_transfer t ON t.park_entry_id = x.id OR t.kingdom_entry_id = x.id
			LIMIT 1");
        // This query always yields a row, so no row means it failed, not that nothing is linked.
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $row = array_map('intval', $rs->CurrentFieldSet());
        $links = array('link_id' => $row['link_id'], 'dues_id' => $row['dues_id'], 'is_refund' => $row['is_refund'],
            'is_receipt' => $row['is_receipt'], 'live_original_id' => 0, 'live_refund_id' => 0,
            'live_payment_id' => 0, 'live_receipt_id' => 0);
        foreach (array(
            $row['is_refund'] ? 'live_original_id' : 'live_refund_id' => $row[$row['is_refund'] ? 'entry_id' : 'refund_entry_id'],
            $row['is_receipt'] ? 'live_payment_id' : 'live_receipt_id' => $row[$row['is_receipt'] ? 'park_entry_id' : 'kingdom_entry_id'],
        ) as $key => $other_id) {
            if ($other_id <= 0) {
                continue;
            }
            $other = $this->readRowFrom('treasury_entry', $other_id, $lock);
            if (!$other) {
                return null;
            }
            // Once its receipt is voided, the park may turn a payment into some other expense.
            $counts = $other['deleted_at'] === null && ($key !== 'live_payment_id'
                || ($other['direction'] === 'debit' && $other['category'] === 'kingdom_dues'));
            $links[$key] = $counts ? $other_id : 0;
        }
        return $links;
    }

    /** The fields of an entry that its links fix, and why. */
    private function linkLocks(array $links): array
    {
        if ($links['dues_id'] > 0) {
            return array('Fields' => array('direction', 'category', 'counterparty_player_id'),
                'Reason' => "This entry is linked to a dues record, so its type, category and player can't change.");
        }
        if ($links['is_receipt']) {
            return array('Fields' => array('direction', 'category'),
                'Reason' => "This entry is linked to a park's payment, so its type and category can't change.");
        }
        if ($links['live_receipt_id'] > 0) {
            return array('Fields' => array('direction', 'category', 'entry_date', 'amount'),
                'Reason' => 'The kingdom confirmed this payment, so only its description, method and reference can change.');
        }
        return array('Fields' => array(), 'Reason' => '');
    }

    /** Why an edit of a linked entry is refused, or null when the change is allowed. */
    private function lockedChange(array $links, array $before, array $fields): ?string
    {
        $locks = $this->linkLocks($links);
        foreach ($locks['Fields'] as $field) {
            $changed = match ($field) {
                'counterparty_player_id' => (int)$before[$field] !== $fields[$field],
                'entry_date' => substr((string)$before[$field], 0, 10) !== $fields[$field],
                'amount' => abs((float)$before[$field] - $fields[$field]) > 0.001,
                default => $before[$field] !== $fields[$field],
            };
            if ($changed) {
                return $locks['Reason'];
            }
        }
        return null;
    }

    /** Create or edit. $data: owner_type, owner_id, [id], entry_date, direction, amount,
     *  category, payment_method, description, counterparty, counterparty_player_id, reference_no;
     *  an edit also needs expected_version: the `version` GetEntry returned when the form was opened. */
    public function SaveEntry($token, $data)
    {
        $mundane_id = $this->authFor($token, $data['owner_type'] ?? '', $data['owner_id'] ?? 0);
        if (!$mundane_id) {
            return NoAuthorization();
        }

        $direction = ($data['direction'] ?? '') === 'debit' ? 'debit' : 'credit';
        $amount    = round((float)($data['amount'] ?? 0), 2);
        $cat       = (string)($data['category'] ?? '');
        $method    = (string)($data['payment_method'] ?? '');
        $entryDate = (string)($data['entry_date'] ?? '');

        if ($amount <= 0) {
            return InvalidParameter('Amount must be greater than zero.');
        }
        if ($amount > self::MAX_AMOUNT) {
            return InvalidParameter('Amount is too large.');
        }
        if (!$this->validCategory($cat)) {
            return InvalidParameter('Unknown category.');
        }
        if (isset(self::OWNER_ONLY[$cat]) && self::OWNER_ONLY[$cat] !== $this->normType($data['owner_type'] ?? '')) {
            return InvalidParameter("That category isn't used in this ledger.");
        }
        if (!isset(self::$METHODS[$method])) {
            return InvalidParameter('Payment method is required.');
        }
        if ($this->cleanDate($entryDate) === null) {
            return InvalidParameter('Invalid date.');
        }
        // Every ledger/summary/series query anchors at entry_date >= opening date, so an entry
        // dated before it would be saved yet never counted anywhere. Reject it (add and edit).
        $open = $this->openingRecon($data['owner_type'] ?? '', $data['owner_id'] ?? 0);
        if ($open && $entryDate < substr((string)$open['as_of_date'], 0, 10)) {
            return InvalidParameter('This is before your opening balance (' . date('M j, Y', strtotime($open['as_of_date']))
                . "). Entries before that date aren't counted.");
        }

        $isEdit = !empty($data['id']);
        $now    = date('Y-m-d H:i:s');
        // Text is cut to its column width so the read-back compares what can be stored.
        // Optional columns are cleared with '' (yapo drops null fields).
        $fields = array(
            'entry_date'             => $entryDate,
            'direction'              => $direction,
            'amount'                 => $amount,
            'category'               => $cat,
            'payment_method'         => $method,
            'description'            => mb_substr((string)($data['description'] ?? ''), 0, 255),
            'counterparty'           => mb_substr((string)($data['counterparty'] ?? ''), 0, 255),
            'counterparty_player_id' => max(0, (int)($data['counterparty_player_id'] ?? 0)),
            'reference_no'           => mb_substr((string)($data['reference_no'] ?? ''), 0, 64),
        );

        $before = null;
        $this->beginTx();
        if ($isEdit) {
            $before = $this->ownedEntry($data['id'], $data['owner_type'], $data['owner_id'], true);
            if (!$before || $before['deleted_at'] !== null) {
                return $this->abortTx('Entry not found.');
            }
            if ((string)($data['expected_version'] ?? '') !== $this->rowVersion($before, self::ENTRY_EDITABLE)) {
                // A repeat of a save whose answer was lost: the entry already says exactly this.
                if ($this->rowMatches($before, $fields)) {
                    $this->rollbackTx();
                    return Success(array('Id' => (int)$before['id']));
                }
                return $this->abortTx('This entry was changed after you opened it, so your changes were not saved. Reload the page and edit it again.');
            }
            $links = $this->links($before['id']);
            if ($links === null) {
                return $this->failTx('The Treasury entry could not be saved.');
            }
            $locked = $this->lockedChange($links, $before, $fields);
            if ($locked !== null) {
                return $this->abortTx($locked);
            }
            $row = $this->updateRow('treasury_entry', $before['id'], $fields + array('updated_at' => $now));
        } else {
            $fields += array('owner_type' => $this->normType($data['owner_type']), 'owner_id' => (int)$data['owner_id'],
                'created_by' => $mundane_id, 'created_at' => $now);
            $row = $this->insertRow($this->entry, 'treasury_entry', $fields);
        }
        if (!$row || !$this->writeAudit(
            $row['id'],
            $isEdit ? 'edit' : 'create',
            $mundane_id,
            $before ? $this->entryToArray($before) : null,
            $this->entryToArray($row)
        ) || !$this->commitTx()) {
            return $this->failTx('The Treasury entry could not be saved.');
        }
        return Success(array('Id' => (int)$row['id']));
    }

    /** Void (soft-delete) an entry. */
    public function DeleteEntry($token, $owner_type, $owner_id, $id)
    {
        $mundane_id = $this->authFor($token, $owner_type, $owner_id);
        if (!$mundane_id) {
            return NoAuthorization();
        }
        $this->beginTx();
        $before = $this->ownedEntry($id, $owner_type, $owner_id, true);
        if (!$before || $before['deleted_at'] !== null) {
            return $this->abortTx('Entry not found.');
        }
        $links = $this->links($id);
        if ($links === null) {
            return $this->failTx('The entry could not be voided. Please try again.');
        }
        if (!$links['is_receipt'] && $links['live_receipt_id'] > 0) {
            return $this->abortTx('The kingdom confirmed this payment. It has to void its entry first.');
        }
        if (!$links['is_refund'] && $links['live_refund_id'] > 0) {
            return $this->abortTx('These dues were refunded. Void the refund first.');
        }
        if (!$this->updateRow('treasury_entry', $id, array('deleted_at' => date('Y-m-d H:i:s')))
            || !$this->writeAudit($id, 'delete', $mundane_id, $this->entryToArray($before), null)
            || !$this->commitTx()) {
            return $this->failTx('The entry could not be voided. Please try again.');
        }
        return Success();
    }

    /** Put a voided (soft-deleted) entry back on the ledger. The audit `action` column has no
     *  restore value, so this is logged as an edit whose only change is deleted_at -> null. */
    public function RestoreEntry($token, $owner_type, $owner_id, $id)
    {
        $mundane_id = $this->authFor($token, $owner_type, $owner_id);
        if (!$mundane_id) {
            return NoAuthorization();
        }
        $this->beginTx();
        $before = $this->ownedEntry($id, $owner_type, $owner_id, true);
        if (!$before) {
            return $this->abortTx('Entry not found.');
        }
        if ($before['deleted_at'] === null) {
            return $this->abortTx('Entry is not voided.');
        }
        $open = $this->openingRecon($owner_type, $owner_id);
        if ($open && $before['entry_date'] < $open['as_of_date']) {
            return $this->abortTx('This entry is dated before your opening balance (' . date('M j, Y', strtotime($open['as_of_date']))
                . "), so it can't be counted.");
        }
        $links = $this->links($id);
        if ($links === null) {
            return $this->failTx('The entry could not be restored. Please try again.');
        }
        if ($links['is_refund'] && !$links['live_original_id']) {
            return $this->abortTx('The dues entry this refunded is voided. Restore that one first.');
        }
        if ($links['is_receipt'] && !$links['live_payment_id']) {
            return $this->abortTx("The park voided or changed this payment, so it can't be restored here.");
        }
        $now = date('Y-m-d H:i:s');
        $after = $this->updateRow('treasury_entry', $id, array('deleted_at' => null, 'updated_at' => $now));
        // How it was voided no longer applies, or the next void would look already settled.
        $cleared = !$links['link_id'] || $this->updateRow('dues_payment', $links['link_id'], array('accepted' => '',
            'revoked_with_void' => 0, 'updated_at' => $now));
        if (!$after || !$cleared || !$this->writeAudit($id, 'edit', $mundane_id, $this->entryToArray($before), $this->entryToArray($after))
            || !$this->commitTx()) {
            return $this->failTx('The entry could not be restored. Please try again.');
        }
        return Success(array('Id' => (int)$id));
    }

    private function decodeAuditJson($j)
    {
        if ($j === null || $j === '') {
            return null;
        }
        $d = json_decode($j, true);
        return is_array($d) ? $d : null;
    }

    /** Audit trail for one entry of this org (voided entries included), oldest first. */
    public function GetEntryHistory($token, $owner_type, $owner_id, $entry_id)
    {
        global $DB;
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $entry_id   = (int)$entry_id;
        $DB->Clear();
        $chk = $DB->DataSet("SELECT id FROM " . DB_PREFIX . "treasury_entry
			WHERE id=$entry_id AND owner_type='$owner_type' AND owner_id=$owner_id LIMIT 1");
        if (!$chk || !$chk->Next()) {
            return InvalidParameter('Entry not found.');
        }

        $DB->Clear();
        $rs = $DB->DataSet("SELECT a.id, a.action, a.changed_at, a.changed_by, a.before_json, a.after_json,
			COALESCE(m.persona, '') AS persona
			FROM " . DB_PREFIX . "treasury_audit a
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = a.changed_by
			WHERE a.entry_id=$entry_id ORDER BY a.changed_at ASC, a.id ASC");
        $rows = array();
        while ($rs && $rs->Next()) {
            $before = $this->decodeAuditJson($rs->before_json);
            $after  = $this->decodeAuditJson($rs->after_json);
            $action = $rs->action;
            // See RestoreEntry: a restore is stored as an edit that clears deleted_at.
            if ($action === 'edit' && !empty($before['deleted_at']) && $after !== null && empty($after['deleted_at'])) {
                $action = 'restore';
            }
            $rows[] = array(
                'Id'            => (int)$rs->id,
                'Action'        => $action,
                'ChangedAt'     => $rs->changed_at,
                'ChangedBy'     => (int)$rs->changed_by,
                'ChangedByName' => (string)$rs->persona,
                'Before'        => $before,
                'After'         => $after,
            );
        }
        return Success(array('Rows' => $rows));
    }

    /* ---- Treasury module: ledger read, reconciliation, summary, series ---- */

    /** Paged ledger with running balance. $filters: from, to, category, direction, q (text search),
     *  include_deleted (also return voided rows; they never move a balance or total), page, per.
     *  TotalIn / TotalOut / VoidedCount cover every row matching the filters, not just the page.
     *  OpeningBalance (null when none is set) and CurrentBalance ignore the filters, so unfiltered:
     *  OpeningBalance + TotalIn - TotalOut = CurrentBalance. */
    public function GetLedger($token, $owner_type, $owner_id, $filters = array())
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;

        // Opening anchor for running balance. The running balance must always be
        // computed from the opening across the full chronological set; date/category/
        // direction filters only change which rows are *displayed*, never each row's
        // true running balance.
        $open     = $this->openingRecon($owner_type, $owner_id);
        $base     = $open ? $open['actual_balance'] : 0.0;
        $openDate = $open ? $open['as_of_date'] : null;

        // Fetch ALL entries (anchored at the opening date) in chronological order so each
        // row's running balance is correct, then apply display filters. Voided rows are
        // read too, but skipped by the balance below.
        $balWhere = "e.owner_type='$owner_type' AND e.owner_id=$owner_id";
        if ($openDate) {
            $balWhere .= " AND e.entry_date >= '" . addslashes($openDate) . "'";
        }
        // Each link table has a unique key on the column joined, so no entry repeats.
        $this->readFailed = false;
        $rs = $this->read("SELECT e.id, e.entry_date, e.direction, e.amount, e.category, e.payment_method,
			e.description, e.counterparty, e.counterparty_player_id, e.reference_no, e.deleted_at,
			COALESCE(p.dues_id, 0) AS dues_id, COALESCE(d.revoked, 0) AS dues_revoked,
			COALESCE(f.dues_id, 0) AS refund_of, COALESCE(r.id, 0) AS refund_id, COALESCE(ke.id, 0) AS receipt_id,
			COALESCE(kt.id, 0) AS confirms_id
			FROM " . DB_PREFIX . "treasury_entry e
			LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.entry_id = e.id
			LEFT JOIN " . DB_PREFIX . "dues d ON d.dues_id = p.dues_id
			LEFT JOIN " . DB_PREFIX . "treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
			LEFT JOIN " . DB_PREFIX . "dues_payment f ON f.refund_entry_id = e.id
			LEFT JOIN " . DB_PREFIX . "treasury_transfer t ON t.park_entry_id = e.id
			LEFT JOIN " . DB_PREFIX . "treasury_entry ke ON ke.id = t.kingdom_entry_id AND ke.deleted_at IS NULL
			LEFT JOIN " . DB_PREFIX . "treasury_transfer kt ON kt.kingdom_entry_id = e.id
			WHERE $balWhere
			ORDER BY e.entry_date ASC, e.id ASC");
        if ($this->readFailed) {
            return ProcessingError('The ledger could not be read. Please try again.');
        }

        $from = !empty($filters['from']) ? (string)$filters['from'] : null;
        $to   = !empty($filters['to']) ? (string)$filters['to'] : null;
        $cat  = !empty($filters['category']) ? (string)$filters['category'] : null;
        $dir  = !empty($filters['direction']) ? (string)$filters['direction'] : null;
        $q    = trim((string)($filters['q'] ?? ''));
        $includeDeleted = !empty($filters['include_deleted']);

        $rows = array();
        $totalIn = 0.0;
        $totalOut = 0.0;
        $voidedCount = 0;
        $bal  = $base;
        // $DB is YapoMysql: DataSet() returns un-advanced; Next() fetches each row.
        while ($rs && $rs->Next()) {
            $voided = $rs->deleted_at !== null;
            if (!$voided) {
                $delta = ($rs->direction === 'credit') ? (float)$rs->amount : -(float)$rs->amount;
                $bal   = round($bal + $delta, 2);
            }
            // Apply display filters AFTER updating the running balance so it stays correct.
            if ($from !== null && $rs->entry_date < $from) {
                continue;
            }
            if ($to   !== null && $rs->entry_date > $to) {
                continue;
            }
            if ($cat  !== null && $rs->category  !== $cat) {
                continue;
            }
            if ($dir  !== null && $rs->direction !== $dir) {
                continue;
            }
            if ($q !== '') {
                $hay = implode("\n", array($rs->description, $rs->counterparty, $rs->reference_no,
                    $this->categoryLabel($rs->category), number_format((float)$rs->amount, 2, '.', ''), number_format((float)$rs->amount, 2)));
                if (mb_stripos($hay, $q) === false) {
                    continue;
                }
            }
            if ($voided) {
                $voidedCount++;
                if (!$includeDeleted) {
                    continue;
                }
            } elseif ($rs->direction === 'credit') {
                $totalIn += (float)$rs->amount;
            } else {
                $totalOut += (float)$rs->amount;
            }
            $rows[] = array(
                'Id'             => (int)$rs->id,
                'Date'           => $rs->entry_date,
                'Direction'      => $rs->direction,
                'Amount'         => (float)$rs->amount,
                'DirectionLabel' => $rs->direction === 'debit' ? 'Money out' : 'Money in',
                'Category'       => $rs->category,
                'CategoryLabel'  => $this->categoryLabel($rs->category),
                'PaymentMethod'  => $rs->payment_method,
                'PaymentMethodLabel' => self::$METHODS[$rs->payment_method] ?? (string)$rs->payment_method,
                'Description'    => $rs->description,
                'Counterparty'   => $rs->counterparty,
                'CounterpartyPlayerId' => (int)$rs->counterparty_player_id,
                'ReferenceNo'    => $rs->reference_no,
                'RunningBalance' => $voided ? null : $bal,
                'Voided'         => $voided,
                'VoidedAt'       => $voided ? $rs->deleted_at : null,
                'DuesId'         => (int)$rs->dues_id,
                'DuesRevoked'    => (bool)(int)$rs->dues_revoked,
                'RefundOf'       => (int)$rs->refund_of,
                'Refunded'       => (int)$rs->refund_id > 0,
                'Received'       => (int)$rs->receipt_id > 0,
                'ConfirmsPayment' => (int)$rs->confirms_id > 0,
            );
        }
        // Newest first for display, then page.
        $rows  = array_reverse($rows);
        $per   = max(1, (int)($filters['per'] ?? 25));
        $page  = max(1, (int)($filters['page'] ?? 1));
        $total = count($rows);
        $paged = array_slice($rows, ($page - 1) * $per, $per);
        return Success(array(
            'Rows'           => $paged,
            'Total'          => $total,
            'Page'           => $page,
            'Per'            => $per,
            'TotalIn'        => round($totalIn, 2),
            'TotalOut'       => round($totalOut, 2),
            'VoidedCount'    => $voidedCount,
            'OpeningBalance' => $open ? round($base, 2) : null,
            'OpeningDate'    => $openDate,
            'CurrentBalance' => $this->ComputeBalanceAsOf($owner_type, $owner_id),
        ));
    }

    /** One live entry, plus `version`: send it back as expected_version when saving an edit. */
    public function GetEntry($token, $owner_type, $owner_id, $id)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $row = $this->ownedEntry($id, $owner_type, $owner_id);
        if (!$row || $row['deleted_at'] !== null) {
            return InvalidParameter('Entry not found.');
        }
        $links = $this->links($row['id'], false);
        if ($links === null) {
            return ProcessingError('This entry could not be opened. Please try again.');
        }
        return Success($this->entryToArray($row) + array('version' => $this->rowVersion($row, self::ENTRY_EDITABLE),
            'locked' => $this->linkLocks($links)));
    }

    /** In/out totals by category over [$from, $to] (clean dates or null), anchored to the opening
     *  baseline so they agree with the running balance. In/Out lists are ranked, largest first. */
    private function categoryTotals($owner_type, $owner_id, $from, $to)
    {
        global $DB;
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $where = "owner_type='$owner_type' AND owner_id=$owner_id AND deleted_at IS NULL";
        if ($from) {
            $where .= " AND entry_date >= '$from'";
        }
        if ($to) {
            $where .= " AND entry_date <= '$to'";
        }
        $open = $this->openingRecon($owner_type, $owner_id);
        if ($open) {
            $where .= " AND entry_date >= '" . addslashes($open['as_of_date']) . "'";
        }
        $DB->Clear();
        $rs = $DB->DataSet("SELECT direction, category, COUNT(*) AS n,
			COALESCE(SUM(amount),0) AS total
			FROM " . DB_PREFIX . "treasury_entry WHERE $where
			GROUP BY direction, category ORDER BY total DESC, category ASC");
        $out = array('In' => array(), 'Out' => array(), 'TotalIn' => 0.0, 'TotalOut' => 0.0, 'Count' => 0);
        while ($rs && $rs->Next()) {
            $side = ($rs->direction === 'credit') ? 'In' : 'Out';
            $out[$side][] = array(
                'Category' => $rs->category,
                'Label'    => $this->categoryLabel($rs->category),
                'Total'    => round((float)$rs->total, 2),
                'Count'    => (int)$rs->n,
            );
            $out['Total' . $side] = round($out['Total' . $side] + (float)$rs->total, 2);
            $out['Count'] += (int)$rs->n;
        }
        return $out;
    }

    /** Summary for a date range: current balance, period in/out, by-category totals. */
    public function GetSummary($token, $owner_type, $owner_id, $from = null, $to = null)
    {
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $tot = $this->categoryTotals($owner_type, $owner_id, $this->cleanDate($from), $this->cleanDate($to));
        $byCat = array();
        foreach (array_merge($tot['In'], $tot['Out']) as $c) {
            $byCat[$c['Category']] = round(($byCat[$c['Category']] ?? 0) + $c['Total'], 2);
        }
        return Success(array(
            'CurrentBalance' => $this->ComputeBalanceAsOf($owner_type, $owner_id),
            'TotalIn'        => $tot['TotalIn'],
            'TotalOut'       => $tot['TotalOut'],
            'ByCategory'     => $byCat,
            'InByCategory'   => $tot['In'],
            'OutByCategory'  => $tot['Out'],
        ));
    }

    /** Term-end statement for [$from, $to]: opening and closing balance, in/out by category,
     *  reconciliations dated in the period, and entries voided in (or dated in) the period. */
    public function GetStatement($token, $owner_type, $owner_id, $from = null, $to = null)
    {
        global $DB;
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $from = $this->cleanDate($from);
        $to   = $this->cleanDate($to);
        if ($from === null || $to === null) {
            return InvalidParameter('Choose a start and an end date.');
        }
        if ($from > $to) {
            return InvalidParameter('The start date is after the end date.');
        }

        $open     = $this->openingRecon($owner_type, $owner_id);
        $openDate = $open ? substr((string)$open['as_of_date'], 0, 10) : null;
        if ($openDate && $to < $openDate) {
            return InvalidParameter('This period ends before your opening balance (' . date('M j, Y', strtotime($openDate)) . ').');
        }
        if ($openDate && $from <= $openDate) {
            // Nothing is tracked before the opening balance, so the period starts there.
            $from = $openDate;
            $openingBalance = round($open['actual_balance'], 2);
        } else {
            $openingBalance = $this->ComputeBalanceAsOf($owner_type, $owner_id, date('Y-m-d', strtotime($from . ' -1 day')));
        }
        $tot = $this->categoryTotals($owner_type, $owner_id, $from, $to);

        $DB->Clear();
        $rs = $DB->DataSet("SELECT r.as_of_date, r.actual_balance, r.computed_balance, r.variance, r.explanation,
			r.is_opening, COALESCE(m.persona, '') AS persona
			FROM " . DB_PREFIX . "treasury_reconciliation r
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = r.created_by
			WHERE r.owner_type='$owner_type' AND r.owner_id=$owner_id AND r.deleted_at IS NULL
			AND r.as_of_date >= '$from' AND r.as_of_date <= '$to'
			ORDER BY r.as_of_date ASC, r.is_opening DESC, r.id ASC");
        $recons = array();
        while ($rs && $rs->Next()) {
            $recons[] = array(
                'AsOfDate'        => $rs->as_of_date,
                'ActualBalance'   => (float)$rs->actual_balance,
                'ComputedBalance' => (float)$rs->computed_balance,
                'Variance'        => (float)$rs->variance,
                'Explanation'     => (string)$rs->explanation,
                'IsOpening'       => (int)$rs->is_opening,
                'RecordedBy'      => (string)$rs->persona,
            );
        }

        // An entry from an earlier period that was voided during this one changes this period's
        // opening balance after the fact, so it is listed as well.
        $voidWhere = "e.owner_type='$owner_type' AND e.owner_id=$owner_id AND e.deleted_at IS NOT NULL
			AND e.entry_date <= '$to'
			AND (e.entry_date >= '$from' OR (e.deleted_at >= '$from 00:00:00' AND e.deleted_at <= '$to 23:59:59'))";
        if ($openDate) {
            $voidWhere .= " AND e.entry_date >= '$openDate'";
        }
        $DB->Clear();
        $rs = $DB->DataSet("SELECT e.id, e.entry_date, e.direction, e.amount, e.category, e.description,
			e.counterparty, e.counterparty_player_id, e.reference_no, e.deleted_at, COALESCE(m.persona, '') AS persona
			FROM " . DB_PREFIX . "treasury_entry e
			LEFT JOIN " . DB_PREFIX . "treasury_audit a ON a.id = (SELECT MAX(a2.id)
				FROM " . DB_PREFIX . "treasury_audit a2 WHERE a2.entry_id = e.id AND a2.action = 'delete')
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = a.changed_by
			WHERE $voidWhere ORDER BY e.entry_date ASC, e.id ASC");
        $voided = array();
        while ($rs && $rs->Next()) {
            // The statement is shown to the populace: it doesn't say whose dues were voided.
            $namesPlayer = in_array($rs->category, array('dues', 'dues_refund'), true) && (int)$rs->counterparty_player_id > 0;
            $voided[] = array(
                'Id'           => (int)$rs->id,
                'Date'         => $rs->entry_date,
                'Direction'    => $rs->direction,
                'Amount'       => (float)$rs->amount,
                'Category'     => $this->categoryLabel($rs->category),
                'Description'  => (string)$rs->description,
                'Counterparty' => $namesPlayer ? 'A player' : (string)$rs->counterparty,
                'ReferenceNo'  => (string)$rs->reference_no,
                'VoidedAt'     => $rs->deleted_at,
                'VoidedBy'     => (string)$rs->persona,
            );
        }

        return Success(array(
            'From'            => $from,
            'To'              => $to,
            'OpeningBalance'  => $openingBalance,
            'ClosingBalance'  => round($openingBalance + $tot['TotalIn'] - $tot['TotalOut'], 2),
            'TotalIn'         => $tot['TotalIn'],
            'TotalOut'        => $tot['TotalOut'],
            'EntryCount'      => $tot['Count'],
            'InByCategory'    => $tot['In'],
            'OutByCategory'   => $tot['Out'],
            'Reconciliations' => $recons,
            'Voided'          => $voided,
        ));
    }

    /** Monthly cumulative balance points for the line chart. */
    public function GetBalanceSeries($token, $owner_type, $owner_id)
    {
        global $DB;
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $open = $this->openingRecon($owner_type, $owner_id);
        $base = $open ? $open['actual_balance'] : 0.0;
        $where = "owner_type='$owner_type' AND owner_id=$owner_id AND deleted_at IS NULL";
        if ($open) {
            $where .= " AND entry_date >= '" . addslashes($open['as_of_date']) . "'";
        }
        $DB->Clear();
        $rs = $DB->DataSet("SELECT DATE_FORMAT(entry_date,'%Y-%m') AS ym,
			SUM(CASE WHEN direction='credit' THEN amount ELSE -amount END) AS net
			FROM " . DB_PREFIX . "treasury_entry WHERE $where GROUP BY ym ORDER BY ym ASC");
        $points = array();
        $bal = $base;
        while ($rs && $rs->Next()) {
            $bal = round($bal + (float)$rs->net, 2);
            $points[] = array('Month' => $rs->ym, 'Balance' => $bal);
        }
        return Success(array('Points' => $points));
    }

    public function GetReconciliations($token, $owner_type, $owner_id)
    {
        global $DB;
        if (!$this->authFor($token, $owner_type, $owner_id)) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($owner_type);
        $owner_id   = (int)$owner_id;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT id, as_of_date, actual_balance, computed_balance, variance,
			explanation, is_opening, created_at
			FROM " . DB_PREFIX . "treasury_reconciliation
			WHERE owner_type='$owner_type' AND owner_id=$owner_id AND deleted_at IS NULL
			ORDER BY as_of_date DESC, is_opening ASC, id DESC");
        $rows = array();
        while ($rs && $rs->Next()) {
            $rows[] = array(
                'Id'              => (int)$rs->id,
                'AsOfDate'        => $rs->as_of_date,
                'ActualBalance'   => (float)$rs->actual_balance,
                'ComputedBalance' => (float)$rs->computed_balance,
                'Variance'        => (float)$rs->variance,
                'Explanation'     => $rs->explanation,
                'IsOpening'       => (int)$rs->is_opening,
                'CreatedAt'       => $rs->created_at,
            );
        }
        return Success(array('Rows' => $rows));
    }

    /** Shared checks for a real-world balance and its date; an InvalidParameter response, or null if fine. */
    private function checkCountedBalance($date, $amount)
    {
        if ($this->cleanDate($date) === null) {
            return InvalidParameter('Invalid date.');
        }
        if ($date > date('Y-m-d')) {
            return InvalidParameter("The date can't be in the future.");
        }
        if (!is_numeric($amount)) {
            return InvalidParameter('Enter the balance as a number.');
        }
        if (abs((float)$amount) > self::MAX_AMOUNT) {
            return InvalidParameter('The balance is too large.');
        }
        return null;
    }

    /** Inside a transaction: insert a reconciliation row; the verified row, or null. */
    private function insertRecon($owner_type, $owner_id, $mundane_id, $asOf, $actual, $computed, $variance, $explanation, $isOpening)
    {
        return $this->insertRow($this->recon, 'treasury_reconciliation', array(
            'owner_type' => $owner_type, 'owner_id' => $owner_id, 'as_of_date' => $asOf,
            'actual_balance' => (float)$actual, 'computed_balance' => (float)$computed, 'variance' => (float)$variance,
            // yapo drops null fields; '' clears the optional column.
            'explanation' => $explanation, 'is_opening' => $isOpening ? 1 : 0,
            'created_by' => $mundane_id, 'created_at' => date('Y-m-d H:i:s'),
        ));
    }

    /** Inside a transaction: does opening on $newDate change which live entries count? Entries dated before
     *  $newDate stop counting; when the opening moves back from $oldDate, the ones in between start again.
     *  Returns null when nothing changes or $confirm acknowledges exactly these numbers. Otherwise rolls
     *  back and returns the response asking for it: Detail NeedsConfirm, Dropped, Returned, Message, and
     *  the ConfirmKey to send back as `confirm`. */
    private function openingNeedsConfirm($owner_type, $owner_id, $newDate, $oldDate, $confirm)
    {
        global $DB;
        $counted = $oldDate === null ? '1' : "entry_date >= '$oldDate'";
        $DB->Clear();
        $rs = $DB->DataSet("SELECT
			COALESCE(SUM(CASE WHEN entry_date < '$newDate' AND $counted THEN 1 ELSE 0 END),0) AS dropped,
			COALESCE(SUM(CASE WHEN entry_date >= '$newDate' AND NOT ($counted) THEN 1 ELSE 0 END),0) AS returned
			FROM " . DB_PREFIX . "treasury_entry
			WHERE owner_type='$owner_type' AND owner_id=$owner_id AND deleted_at IS NULL");
        // An aggregate always returns a row, so none means the query failed: never read that as "no entries".
        if (!$rs || !$rs->Next()) {
            return $this->failTx('Your earlier entries could not be checked. Please try again.');
        }
        $dropped  = (int)$rs->dropped;
        $returned = (int)$rs->returned;
        $key      = "$dropped:$returned:$newDate";
        if (($dropped === 0 && $returned === 0) || (string)$confirm === $key) {
            return null;
        }
        $this->rollbackTx();
        $day = date('M j, Y', strtotime($newDate));
        $msg = array();
        if ($dropped > 0) {
            $msg[] = ($dropped === 1 ? "1 entry dated before $day stops" : "$dropped entries dated before $day stop")
                . ' being counted. ' . ($dropped === 1 ? 'It leaves' : 'They leave') . ' the ledger, balance, summary and statements.';
        }
        if ($returned > 0) {
            $msg[] = $returned === 1 ? "1 earlier entry dated $day or later is counted again."
                : "$returned earlier entries dated $day or later are counted again.";
        }
        $msg = implode(' ', $msg);
        return InvalidParameter(array('NeedsConfirm' => true, 'Dropped' => $dropped, 'Returned' => $returned,
            'ConfirmKey' => $key, 'Message' => $msg), $msg);
    }

    /** Add a reconciliation. If no opening exists yet, the first one is the opening (is_opening=1): the
     *  balance at the start of that day, before that day's entries. An opening that would stop existing
     *  entries counting is refused until `confirm` is sent (see openingNeedsConfirm). `set_opening` says
     *  the officer meant to set the opening, so it is refused rather than reconciled if one exists. */
    public function SaveReconciliation($token, $data)
    {
        $mundane_id = $this->authFor($token, $data['owner_type'] ?? '', $data['owner_id'] ?? 0);
        if (!$mundane_id) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($data['owner_type'] ?? '');
        $owner_id   = (int)($data['owner_id'] ?? 0);
        $asOf       = (string)($data['as_of_date'] ?? '');
        $bad = $this->checkCountedBalance($asOf, $data['actual_balance'] ?? '');
        if ($bad) {
            return $bad;
        }
        $actual      = round((float)$data['actual_balance'], 2);
        $explanation = trim((string)($data['explanation'] ?? ''));
        if (mb_strlen($explanation) > 500) {
            return InvalidParameter('Explanation must be 500 characters or fewer.');
        }

        $this->beginTx();
        $open      = $this->openingRecon($owner_type, $owner_id, true);
        $isOpening = $open === null;
        if ($isOpening) {
            $ask = $this->openingNeedsConfirm($owner_type, $owner_id, $asOf, null, $data['confirm'] ?? '');
            if ($ask) {
                return $ask;
            }
            // Store the seeded actual as computed so history reads cleanly.
            $computed = $actual;
            $variance = 0.0;
        } else {
            if (!empty($data['set_opening'])) {
                return $this->abortTx('An opening balance has already been set. Reload the page to see it.');
            }
            // The ledger holds nothing before the opening balance, so there is nothing to compare against.
            if ($asOf < $open['as_of_date']) {
                return $this->abortTx('This is before your opening balance (' . date('M j, Y', strtotime($open['as_of_date'])) . ').');
            }
            $computed = $this->ComputeBalanceAsOf($owner_type, $owner_id, $asOf);
            $variance = round($actual - $computed, 2);
            if (abs($variance) >= 0.01 && $explanation === '') {
                return $this->abortTx('Explanation required when the balance does not match.');
            }
        }
        $row = $this->insertRecon($owner_type, $owner_id, $mundane_id, $asOf, $actual, $computed, $variance, $explanation, $isOpening);
        if (!$row || !$this->commitTx()) {
            return $this->failTx($isOpening ? 'The opening balance could not be saved. Please try again.'
                : 'The reconciliation could not be saved. Please try again.');
        }
        return Success(array(
            'Id'        => (int)$row['id'],
            'IsOpening' => $isOpening,
            'Variance'  => $variance,
            'Computed'  => $computed,
        ));
    }

    /** Correct the opening balance or its date. The old row is retired (deleted_at), never overwritten, and
     *  the new one records who, when, the reason, and what it replaced. $data: owner_type, owner_id,
     *  as_of_date, actual_balance, explanation (the reason, required), expected_id (the opening row the
     *  officer was looking at), [confirm] (see openingNeedsConfirm). Reconciliations already recorded keep
     *  the figures they were recorded with. */
    public function EditOpeningBalance($token, $data)
    {
        $mundane_id = $this->authFor($token, $data['owner_type'] ?? '', $data['owner_id'] ?? 0);
        if (!$mundane_id) {
            return NoAuthorization();
        }
        $owner_type = $this->normType($data['owner_type'] ?? '');
        $owner_id   = (int)($data['owner_id'] ?? 0);
        $asOf       = (string)($data['as_of_date'] ?? '');
        $bad = $this->checkCountedBalance($asOf, $data['actual_balance'] ?? '');
        if ($bad) {
            return $bad;
        }
        $actual = round((float)$data['actual_balance'], 2);
        $reason = trim((string)($data['explanation'] ?? ''));
        if ($reason === '') {
            return InvalidParameter('Explain why the opening balance is changing.');
        }
        // Leaves room in the 500-character column for the "Changed from" text below.
        if (mb_strlen($reason) > 400) {
            return InvalidParameter('The reason must be 400 characters or fewer.');
        }

        $this->beginTx();
        $open = $this->openingRecon($owner_type, $owner_id, true);
        if ($open === null) {
            return $this->abortTx('No opening balance has been set yet.');
        }
        if ($open['id'] !== (int)($data['expected_id'] ?? 0)) {
            return $this->abortTx('The opening balance was changed after you opened it, so your change was not saved. Reload the page and try again.');
        }
        if ($open['as_of_date'] === $asOf && abs($open['actual_balance'] - $actual) < 0.005) {
            return $this->abortTx('This is already the opening balance and date.');
        }
        $ask = $this->openingNeedsConfirm($owner_type, $owner_id, $asOf, $open['as_of_date'], $data['confirm'] ?? '');
        if ($ask) {
            return $ask;
        }
        $note = 'Changed from ' . ($open['actual_balance'] < 0 ? '-' : '') . '$' . number_format(abs($open['actual_balance']), 2)
            . ' on ' . date('M j, Y', strtotime($open['as_of_date'])) . '. ' . $reason;
        $row = $this->updateRow('treasury_reconciliation', $open['id'], array('deleted_at' => date('Y-m-d H:i:s')))
            ? $this->insertRecon($owner_type, $owner_id, $mundane_id, $asOf, $actual, $actual, 0.0, $note, true) : null;
        if (!$row || !$this->commitTx()) {
            return $this->failTx('The opening balance could not be changed. Please try again.');
        }
        return Success(array('Id' => (int)$row['id']));
    }

    public function RecordTransaction($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0) {
            $request['SplitOne']['MundaneId'] = $mundane_id;
            $request['SplitTwo']['MundaneId'] = $mundane_id;
            $this->record_split($request['SplitOne'], $request['SplitTwo']);
            return Success();
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveTransaction($request)
    {

    }

    public function dues_through($mundane_id, $kingdom_id, $park_id, $startdate)
    {
        $sql = "
			SELECT split.dues_through
				FROM 
					`" . DB_PREFIX . "split` split 
						left join " . DB_PREFIX . "account account on split.account_id = account.account_id
				where (kingdom_id = '" . mysql_real_escape_string($kingdom_id) . "' or park_id = '" . mysql_real_escape_string($park_id) . "') and src_mundane_id = '" . mysql_real_escape_string($mundane_id) . "' and is_dues = 1
				order by dues_through desc 
				limit 1
		";
        $lastdues = $this->db->query($sql);
        if ($lastdues != false && $lastdues->size() == 1) {
            if (strtotime($lastdues->dues_through) > strtotime($startdate)) {
                return $lastdues->dues_through;
            }
        }
        return $startdate;
    }

    public function RemoveLastDuesPaid($request)
    {
        logtrace('RemoveLastDuesPaid', $request);
        if (($player = Ork3::$Lib->player->player_info($request['MundaneId'])) === false) {
            return InvalidParameter('Player could not be found.');
        }
        logtrace('Found Player', $request);

        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $player['ParkId'], AUTH_EDIT)) {
            $sql = "select 
			                s.transaction_id 
			            from " . DB_PREFIX . "split s 
			                left join " . DB_PREFIX . "transaction t on s.transaction_id = t.transaction_id
			            where 
			                src_mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "' and is_dues = 1 order by t.date_created desc limit 1";
            logtrace('Passed Security', $sql);
            $lastdues = $this->db->query($sql);
            if ($lastdues != false && $lastdues->size() == 1) {
                $this->remove_transaction($lastdues->transaction_id);
                return Success('Transaction ' . $lastdues->transaction_id . ' removed.');
            }
        }
        return NoAuthorization('You lack authoratah.');
    }

    public function DuesPaidToPark($request)
    {
        logtrace('DuesPaidToPark', $request);
        if (($player = Ork3::$Lib->player->player_info($request['MundaneId'])) === false) {
            return InvalidParameter('Player could not be found.');
        }

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $player['ParkId'], AUTH_EDIT)) {

            if (Legend::isLegend((int)$request['MundaneId'])) {
                return NoAuthorization(Legend::REFUSED);
            }
            $park_info = Ork3::$Lib->park->GetParkShortInfo(array('ParkId' => $player['ParkId']));
            if ($park_info['Status']['Status'] > 0) {
                return InvalidParameter('Park information could not be fetched.');
            }

            $configuration = Common::get_configs($park_info['ParkInfo']['KingdomId']);
            if (!isset($configuration['DuesAmount']) || !isset($configuration['KingdomDuesTake'])) {
                return ProcessingError('Kingdom is missing DuesAmount or KingdomDuesTake configuration.');
            }

            $full_name = $player['GivenName'] . ' ' . $player['Surname'];

            if (false !== ($pointers = $this->fetch_account_pointers(AUTH_PARK, $player['ParkId']))) {
                logtrace('record_transaction is free to enter dues', null);
                $duestart = $this->dues_through($request['MundaneId'], $player['KingdomId'], $player['ParkId'], $request['TransactionDate']);
                $throughdate = date("Y-m-d H:i:s", strtotime('+' . (6 * ceil($request['Semesters'])) . ' months', strtotime($duestart)));
                $r = $this->record_transaction(
                    array(
                        'RecordedBy' => $mundane_id,
                        'Description' => 'Dues Paid for ' . $full_name,
                        'Memo' => 'Dues Paid for ' . $full_name
                        ),
                    array(
                        array(
                            'AccountId' => $pointers['DuesPaid'],
                            'IsDues' =>  1,
                            'SrcMundaneId' => $request['MundaneId'],
                            'DrCr' => TreasuryDrCr::Cr,
                            'Amount' => $configuration['DuesAmount']['Value'] * $request['Semesters'],
                            'DuesThrough' =>  $throughdate
                            ),
                        array(
                            'AccountId' => $pointers['Cash'],
                            'IsDues' =>  0,
                            'SrcMundaneId' => $request['MundaneId'],
                            'DrCr' => TreasuryDrCr::Dr,
                            'Amount' => $configuration['DuesAmount']['Value'] * $request['Semesters'],
                            ),
                        array(
                            'AccountId' => $pointers['DuesOwed'],
                            'IsDues' =>  0,
                            'SrcMundaneId' => $request['MundaneId'],
                            'DrCr' => TreasuryDrCr::Cr,
                            'Amount' => $configuration['KingdomDuesTake']['Value'] * $request['Semesters']
                            ),
                        array(
                            'AccountId' => $pointers['KingdomTake'],
                            'IsDues' =>  0,
                            'SrcMundaneId' => $request['MundaneId'],
                            'DrCr' => TreasuryDrCr::Dr,
                            'Amount' => $configuration['KingdomDuesTake']['Value'] * $request['Semesters']
                            )),
                    $request['TransactionDate']
                );
                logtrace('Recording info: ', $r);
                return $r;
            } else {
                logtrace('Dues not paid: -EINVAL');
                return InvalidParameter();
            }
        } else {
            logtrace('Dues not paid: no authority; ', 0);
            return NoAuthorization('You lack authoratah.');
        }
    }

    public function DuesPaidToKingdom($request)
    {

    }

    public function KingdomTithe($request)
    {

    }

    public function KingdomLevy($request)
    {

    }

    public function Donation($request)
    {

    }

    public function EventFee($request)
    {

    }

    public function PurchaseSupplies($request)
    {

    }

    public function EventExpense($request)
    {
    }

    public function CreateAccount($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0) {
            $this->create_account($mundane_id, $request['ParentId'], $request['AccountName'], $request['AccountType'], $request['OpeningBalance'], $request['OwnerType'], $request['Id'], $request['KingdomId']);
        } else {
            return NoAuthorization();
        }
    }

    public function CreateAccounts($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0) {
            $this->create_accounts($mundane_id, $request['Type'], $request['Id'], $request['KingdomId']);
        } else {
            return NoAuthorization();
        }
    }

    public function fetch_kingdom_details($id)
    {
        $config = new yapo($this->db, DB_PREFIX . 'configuration');
        $config->clear();
        $config->type = 'Kingdom';
        $config->id = $id;
        $config->in('key', "'DuesPeriod','DuesAmount','KingdomDuesTake'");
        if ($config->find()) {
            return json_decode($config->value);
        } else {
            return false;
        }
    }

    public function fetch_account_pointers($type, $id)
    {
        $config = new yapo($this->db, DB_PREFIX . 'configuration');
        $config->clear();
        $config->type = ucfirst($type);
        $config->id = $id;
        $config->key = 'AccountPointers';
        if ($config->find()) {
            return json_decode($config->value, true);
        } else {
            return false;
        }
    }

    public function create_accounts($mundane_id, $type, $id, $kingdom_id = 0)
    {
        if ('park' == $type && $kingdom_id == 0) {
            return false;
        } elseif ('park' == $type) {
            $pointers = $this->fetch_account_pointers('kingdom', $kingdom_id);
            if (false === $pointers) {
                return false;
            }
            $kingdom_parkdues = $pointers['ParkDues'];
        }

        $imbalance = $this->create_account($mundane_id, 0, 'Imbalance', TreasuryAccountType::Imbalance, 0.0, $type, $id, $kingdom_id);

        $equity = $this->create_account($mundane_id, 0, 'Equity', TreasuryAccountType::Equity, 0.0, $type, $id, $kingdom_id);

        $asset = $this->create_account($mundane_id, 0, 'Assets', TreasuryAccountType::Asset, 0.0, $type, $id, $kingdom_id);
        $cash = $this->create_account($mundane_id, $asset, 'Cash', TreasuryAccountType::Asset, 0.0, $type, $id, $kingdom_id);
        $checking = $this->create_account($mundane_id, $asset, 'Checking', TreasuryAccountType::Asset, 0.0, $type, $id, $kingdom_id);
        if ('kingdom' == $type) {
            $kingdom_parkdues = $this->create_account($mundane_id, $asset, 'Park Dues', TreasuryAccountType::Asset, 0.0, $type, $id, $kingdom_id);
        }

        $income = $this->create_account($mundane_id, 0, 'Income', TreasuryAccountType::Income, 0.0, $type, $id, $kingdom_id);
        $duespaid = $this->create_account($mundane_id, $income, 'Dues Paid', TreasuryAccountType::Income, 0.0, $type, $id, $kingdom_id);
        $donations = $this->create_account($mundane_id, $income, 'Donations', TreasuryAccountType::Income, 0.0, $type, $id, $kingdom_id);

        $expense = $this->create_account($mundane_id, 0, 'Expenses', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        $supplies = $this->create_account($mundane_id, $expense, 'Supplies', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        if ('kingdom' == $type) {
            $kingdomtake = $this->create_account($mundane_id, $expense, 'Kingdom Take', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        }
        $events = $this->create_account($mundane_id, $expense, 'Events', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        $food = $this->create_account($mundane_id, $events, 'Food', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        $site = $this->create_account($mundane_id, $events, 'Site', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);
        $misc = $this->create_account($mundane_id, $events, 'Miscellaneous', TreasuryAccountType::Expense, 0.0, $type, $id, $kingdom_id);

        $liability = $this->create_account($mundane_id, 0, 'Liability', TreasuryAccountType::Liability, 0.0, $type, $id, $kingdom_id);
        $duesowed = $this->create_account($mundane_id, $liability, 'Dues Owed', TreasuryAccountType::Liability, 0.0, $type, $id, $kingdom_id);

        $c = new Common();
        $c->add_config($mundane_id, ucfirst($type), 'mixed', $id, 'AccountPointers', array(
                                                                            'Imbalance' => $imbalance,
                                                                            'Equity' => $equity,
                                                                            'Asset' => $asset,
                                                                            'Cash' => $cash,
                                                                            'Checking' => $checking,
                                                                            'ParkDues' => $parkdues,
                                                                            'Income' => $income,
                                                                            'DuesPaid' => $duespaid,
                                                                            'Donations' => $donations,
                                                                            'Expense' => $expense,
                                                                            'Supplies' => $supplies,
                                                                            'KingdomTake' => $kingdomtake,
                                                                            'Events' => $events,
                                                                            'Food' => $food,
                                                                            'Site' => $site,
                                                                            'Miscellaneous' => $misc,
                                                                            'Liability' => $liability,
                                                                            'DuesOwed' => $duesowed,
                                                                            'Kingdom_ParkDues' => $kingdom_parkdues
                                                                        ), 0);
    }

    public function has_account_authority($mundane_id, $account_id)
    {
        $this->account->clear();
        $this->account->account_id = $account_id;
        $this->account->find();
        list($type, $id) = $this->DetermineAuthType();
        logtrace('has_account_authority', array($mundane_id, $account_id, $type, $id));
        return Ork3::$Lib->authorization->HasAuthority($mundane_id, $type, $id, AUTH_EDIT);
    }

    private function DetermineAuthType()
    {
        $type = 'None';
        $id = 0;
        if ($this->account->park_id > 0) {
            $type = AUTH_PARK;
            $id = $this->account->park_id;
        };
        if ($this->account->event_id > 0) {
            $type = AUTH_EVENT;
            $id = $this->account->event_id;
        };
        if ($this->account->unit_id > 0) {
            $type = AUTH_UNIT;
            $id = $this->account->unit_id;
        };
        if ($type == 'None') {
            if ($this->account->kingdom_id > 0) {
                $type = AUTH_KINGDOM;
                $id = $this->account->kingdom_id;
            }
        };
        return array( $type, $id );
    }

    public function remove_transaction($trx_id)
    {
        $this->split->clear();
        $this->split->transaction_id = $trx_id;
        $this->split->delete();
        $this->transaction->clear();
        $this->transaction->transaction_id = $trx_id;
        $this->transaction->delete();
    }

    public function record_transaction($trn, $splits, $trx_date = null)
    {
        logtrace('record_transaction', array($trn, $splits, $trx_date));
        $trx_date = is_null($trx_date) ? date('Y-m-d') : date('Y-m-d', strtotime($trx_date));
        $authority = false;
        foreach ($splits as $s => $split) {
            $authority |= $this->has_account_authority($trn['RecordedBy'], $split['AccountId']);
            $this->account->clear();
            $this->account->account_id = $split['AccountId'];
            if (!$this->account->find()) {
                return InvalidParameter(print_r(array($split['AccountId'],true)));
            } else {
                $splits[$s]['AccountType'] = $this->account->type;
            }
        }
        if (!$authority) {
            return NoAuthorization(print_r(array($trn['RecordedBy'], $split['AccountId']), true));
        }

        $this->transaction->clear();
        $this->transaction->recorded_by = $trn['RecordedBy'];
        $this->transaction->date_created = date("Y-m-d H:i:s");
        $this->transaction->description = $trn['Description'];
        $this->transaction->memo = $trn['Memo'];
        $this->transaction->transaction_date = $trx_date;
        $this->transaction->save();

        $debit = 0.0;
        $credit = 0.0;

        foreach ($splits as $s => $split) {
            $this->split->clear();
            $this->split->transaction_id = $this->transaction->transaction_id;
            $this->split->account_id = $split['AccountId'];
            $this->split->is_dues = $split['IsDues'];
            $this->split->src_mundane_id = $split['SrcMundaneId'];
            $this->split->dues_through = strlen($split['DuesThrough']) > 0 ? $split['DuesThrough'] : null;
            $this->split->amount = round($split['DrCr'] == $this->dr_cr_sign_convention($split['AccountType'], $split['Amount']) ? $split['Amount'] : -$split['Amount'], 3);

            $this->split->save();

            if ($this->dr_cr_sign_convention($split['AccountType'], $split['Amount']) == TreasuryDrCr::Dr) {
                $debit += $this->split->amount;
            } else {
                $credit += $this->split->amount;
            }
        }

        if (abs($debit - $credit) > 0.005) {
            $this->account->clear();
            $this->account->account_id = $this->split->account_id;
            $this->account->find();
            $k = $this->account->kingdom_id;
            $idt = $this->DetermineAuthType().'_id';
            $id = $this->account->$idt;
            $this->account->clear();
            $this->account->kingdom_id = $k;
            $this->account->$idt = $id;
            $this->account->type = TreasuryAccountType::Imbalance;
            if ($this->account->find()) {
                $this->split->clear();
                $this->split->transaction_id = $this->transaction->transaction_id;
                $this->split->account_id = $split['AccountId'];
                $this->split->is_dues = 0;
                $this->split->src_mundane_id = $split['SrcMundaneId'];
                $this->split->amount = $credit - $debit;

                $this->split->save();
            } else {
                // crap
                return InvalidParameter('Canno record split.');
            }
        }
    }

    public function create_account($mundane_id, $parent_id, $account_name, $account_type, $opening_balance, $owner_type, $owner_id, $kingdom_id = 0)
    {
        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, ucfirst($owner_type), $owner_id, AUTH_CREATE)) {
            return false;
        }
        $owner = $owner_type . '_id';
        $this->account->clear();
        $this->account->kingdom_id = $kingdom_id;
        $this->account->$owner = $owner_id;
        $this->account->name = $account_name;
        $this->account->parent_id = $parent_id;
        $this->account->type = $account_type;
        if ($this->account->find()) {
            // fuck off, seriously?
            $new_account = $this->account->account_id;
            //			return false;
        } else {
            $this->account->clear();
            $this->account->kingdom_id = $kingdom_id;
            $this->account->$owner = $owner_id;
            $this->account->name = $account_name;
            $this->account->parent_id = $parent_id;
            $this->account->type = $account_type;
            $this->account->save();
            $new_account = $this->account->account_id;
        }
        $this->account->clear();
        $this->account->kingdom_id = $kingdom_id;
        $this->account->$owner = $owner_id;
        $this->account->name = 'Equity';
        $this->account->parent_id = 0;
        $this->account->type = 'equity';
        if (!$this->account->find()) {
            // Needs an equity account
            $this->account->clear();
            $this->account->kingdom_id = $kingdom_id;
            $this->account->$owner = $owner_id;
            $this->account->name = 'Equity';
            $this->account->parent_id = 0;
            $this->account->type = 'equity';
            $this->account->save();
        }
        return $new_account;
    }

    /*********************************************

    Account Type	Normal Balance	Increase	Decrease
    Asset			Dr				Dr			Cr
    Expense			Dr				Dr			Cr
    Draws			Dr				Dr			Cr* For completeness
    Liability		Cr				Cr			Dr
    Equity			Cr				Cr			Dr
    Revenue			Cr				Cr			Dr
    Imbalance		Cr				Cr			Dr* Treated as an equity account

    Dr/Cr

    *********************************************/


    public function normalize_sign($t, $amt)
    {
        switch ($t) {
            case TreasuryAccountType::Asset:
            case TreasuryAccountType::Expense:
            case TreasuryAccountType::Draw:
                return $amt >= 0 ? array(TreasuryDrCr::Dr,$amt) : array(TreasuryDrCr::Cr,-$amt);
            case TreasuryAccountType::Liability:
            case TreasuryAccountType::Income:
            case TreasuryAccountType::Equity:
            case TreasuryAccountType::Imbalance:
                return $amt >= 0 ? array(TreasuryDrCr::Cr,$amt) : array(TreasuryDrCr::Dr,-$amt);
        }
    }

    public function sign_convention($t1, $amt, $t2)
    {
        if (0.0 == $amt) {
            return 0.0;
        }
        $drcr = $this->dr_cr_sign_convention($t1, $amt);
        if ($drcr == TreasuryDrCr::Dr) {
            $drcr = TreasuryDrCr::Cr;
        } else {
            $drcr = TreasuryDrCr::Dr;
        }
        switch ($t2) {
            case TreasuryAccountType::Asset:
            case TreasuryAccountType::Expense:
            case TreasuryAccountType::Draw:
                return $drcr == TreasuryDrCr::Dr ? $amt : -$amt;
            case TreasuryAccountType::Liability:
            case TreasuryAccountType::Income:
            case TreasuryAccountType::Equity:
            case TreasuryAccountType::Imbalance:
                return $drcr == TreasuryDrCr::Dr ? -$amt : $amt;
        }
    }

    public function dr_cr_sign_convention($t, $sign)
    {
        switch ($t) {
            case TreasuryAccountType::Asset:
            case TreasuryAccountType::Expense:
            case TreasuryAccountType::Draw:
                return $sign >= 0 ? TreasuryDrCr::Dr : TreasuryDrCr::Cr;
            case TreasuryAccountType::Liability:
            case TreasuryAccountType::Income:
            case TreasuryAccountType::Equity:
            case TreasuryAccountType::Imbalance:
                return $sign >= 0 ? TreasuryDrCr::Cr : TreasuryDrCr::Dr;
        }
    }
}

class TreasuryDrCr
{
    public const Dr = "Dr";
    public const Cr = "Cr";
}

class TreasuryAccountType
{
    public const Income = 'Income';
    public const Expense = 'Expense';
    public const Draw = 'Draw';
    public const Liability = 'Liability';
    public const Asset = 'Asset';
    public const Equity = 'Equity';
    public const Imbalance = 'Imbalance';
}
