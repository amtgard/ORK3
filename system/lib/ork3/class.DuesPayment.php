<?php

require_once __DIR__ . '/verified_writes.php';

/**
 * Actions that touch both dues (ork_dues) and money (ork_treasury_entry), joined by ork_dues_payment.
 * Player and Treasury do each side's writes with the officer's own token, inside one transaction.
 * Methods take $token first, so the JSON gateway can't reach them.
 */
class DuesPayment extends Ork3
{
    use VerifiedWrites;

    private const MAX_ROWS = 50;
    private const MAX_MONTHS = 520;
    /** Largest value a decimal(12,2) column holds. */
    private const MAX_AMOUNT = 9999999999.99;
    /** How far an unlinked Dues entry may be from the payment date and still look like the same money. */
    private const DUPLICATE_DAYS = 14;

    private const NOT_SAVED = 'The dues could not be saved. Nothing was recorded.';
    private const CANT_LINK = "That entry can't be linked to these dues.";
    private const NOT_REVOKED = 'The dues could not be revoked. Nothing was changed.';
    private const NOT_VOIDED = 'The entry could not be voided. Nothing was changed.';
    private const NOT_RESTORED = 'The entry could not be restored. Nothing was changed.';
    private const NOT_DUES_ENTRY = "This entry isn't linked to dues.";

    private $link;

    public function __construct()
    {
        parent::__construct();
        $this->link = new yapo($this->db, DB_PREFIX . 'dues_payment');
    }

    /** What the Add Dues form on a player's profile needs. */
    public function GetPlayerContext($token, $mundane_id)
    {
        $uid = $this->actor($token);
        if (!$uid) {
            return NoAuthorization();
        }
        $player = (int)$mundane_id > 0 ? Ork3::$Lib->player->player_info((int)$mundane_id) : false;
        if (!$player) {
            return InvalidParameter('Player not found.');
        }
        $park_id = (int)$player['ParkId'];
        $kingdom_id = (int)$player['KingdomId'];
        if (!$this->mayEdit($uid, 'park', $park_id)) {
            return NoAuthorization();
        }
        $ledgers = array();
        foreach (array('park' => $park_id, 'kingdom' => $kingdom_id) as $type => $id) {
            if (!$this->mayEdit($uid, $type, $id)) {
                continue;
            }
            $opening = $this->opening($type, $id);
            if ($opening !== null) {
                $ledgers[] = array('Type' => $type, 'Id' => $id, 'Name' => $this->orgName($type, $id), 'OpeningDate' => $opening);
            }
        }
        $cfg = $this->duesConfig($kingdom_id);
        $standing = Ork3::$Lib->player->GetDuesStanding((int)$mundane_id);
        return Success(array(
            'Persona'     => (string)$player['Persona'],
            'ParkId'      => $park_id,
            'KingdomId'   => $kingdom_id,
            'PeriodType'  => $cfg['Type'],
            'Period'      => $cfg['Period'],
            'DuesAmount'  => $cfg['Amount'],
            'KingdomTake' => $cfg['Take'],
            'DuesUntil'   => $standing['DuesUntil'],
            'DuesForLife' => $standing['DuesForLife'],
            'Ledgers'     => $ledgers,
        ));
    }

    /** What the Record dues dialog needs for one treasury. */
    public function GetLedgerContext($token, $ledger_type, $ledger_id)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        $kingdom_id = (int)$ledger_id;
        if ($ledger_type === 'park') {
            global $DB;
            $DB->Clear();
            $rs = $DB->DataSet("SELECT kingdom_id FROM " . DB_PREFIX . "park WHERE park_id = " . (int)$ledger_id . " LIMIT 1");
            if (!$rs || !$rs->Next()) {
                return InvalidParameter('Park not found.');
            }
            $kingdom_id = (int)$rs->kingdom_id;
        }
        $opening = $this->opening($ledger_type, $ledger_id);
        $cfg = $this->duesConfig($kingdom_id);
        return Success(array(
            'InUse'       => $opening !== null,
            'OpeningDate' => (string)$opening,
            'KingdomId'   => $kingdom_id,
            'PeriodType'  => $cfg['Type'],
            'Period'      => $cfg['Period'],
            'DuesAmount'  => $cfg['Amount'],
            'KingdomTake' => $cfg['Take'],
        ));
    }

    /**
     * Record dues for up to 50 players, with their money, all or nothing.
     * $data: LedgerType ''|park|kingdom, LedgerId, RequestKey, Confirm, Rows of [MundaneId, DuesFrom, Months,
     * DuesForLife, Payment ''|received|none, Amount, PaidOn, Method, ReferenceNo, LinkEntryId].
     * With no LedgerType only the dues are saved and the payment fields are ignored.
     */
    public function RecordDues($token, $data)
    {
        $uid = $this->actor($token);
        if (!$uid) {
            return NoAuthorization();
        }
        $rows = is_array($data['Rows'] ?? null) ? array_values($data['Rows']) : array();
        if (!$rows || count($rows) > self::MAX_ROWS) {
            return InvalidParameter('Record dues for 1 to ' . self::MAX_ROWS . ' players at a time.');
        }
        $players = array();
        foreach ($rows as $row) {
            $players[] = (int)$this->text($row, 'MundaneId');
        }
        if (count(array_unique($players)) !== count($players)) {
            return InvalidParameter('A player is listed more than once.');
        }
        $key = $this->text($data, 'RequestKey');
        if (!preg_match('/^[A-Za-z0-9-]{8,48}$/D', $key)) {
            return InvalidParameter('Reload the page and try again.');
        }

        $type = $this->text($data, 'LedgerType');
        $ledger_id = (int)$this->text($data, 'LedgerId');
        $opening = null;
        if ($type !== '') {
            if (!$this->mayEdit($uid, $type, $ledger_id)) {
                return NoAuthorization("You can't record money in that treasury.");
            }
            $opening = $this->opening($type, $ledger_id);
            if ($opening === null) {
                return InvalidParameter('That treasury has no opening balance yet.');
            }
        }

        $repeat = $this->repeatOf($uid, $key, $players);
        if ($repeat !== null) {
            return $repeat;
        }

        $plan = array();
        $errors = array();
        foreach ($rows as $i => $row) {
            $checked = $this->checkRow($uid, $row, $type, $ledger_id, $opening);
            if (is_string($checked)) {
                $errors[$i] = $checked;
            } else {
                $plan[$i] = $checked;
            }
        }
        if ($errors) {
            return InvalidParameter(array('Rows' => $errors), reset($errors));
        }

        $found = $this->possibleDuplicates($plan, $type, $ledger_id, $opening);
        if ($found) {
            $confirmKey = sha1((string)json_encode($found, JSON_INVALID_UTF8_SUBSTITUTE));
            if ($this->text($data, 'Confirm') !== $confirmKey) {
                return InvalidParameter(
                    array('NeedsConfirm' => true, 'ConfirmKey' => $confirmKey, 'Items' => $found),
                    'Some of these may already be recorded.'
                );
            }
        }

        return $this->saveRows($token, $uid, $plan, $type, $ledger_id, $key);
    }

    /** What there is to undo for one dues record: the dues, and the money if any. */
    public function GetPayment($token, $dues_id)
    {
        $uid = $this->actor($token);
        if (!$uid) {
            return NoAuthorization();
        }
        $dues = $this->duesRow($dues_id);
        if (!$dues) {
            return InvalidParameter('Dues not found.');
        }
        $link = $this->linkFor($dues_id);
        $entry = $link && $link['entry_id'] ? $this->entryRow($link['entry_id']) : null;
        $canEdit = $entry && $this->mayEdit($uid, $entry['owner_type'], $entry['owner_id']);
        if (!$canEdit && !$this->mayEditPlayer($uid, $dues['mundane_id'])) {
            return NoAuthorization();
        }
        $refund = $link && $link['refund_entry_id'] ? $this->entryRow($link['refund_entry_id']) : null;
        $out = array(
            'MundaneId'     => (int)$dues['mundane_id'],
            'Linked'        => (bool)$entry,
            'EntryId'       => $entry ? (int)$entry['id'] : 0,
            'Voided'        => $entry && $entry['deleted_at'] !== null,
            'Refunded'      => $refund && $refund['deleted_at'] === null,
            'LedgerType'    => $entry ? (string)$entry['owner_type'] : '',
            'LedgerId'      => $entry ? (int)$entry['owner_id'] : 0,
            'LedgerName'    => $entry ? $this->orgName($entry['owner_type'], $entry['owner_id']) : '',
            'CanEditLedger' => (bool)$canEdit,
            'DuesRevoked'   => (bool)(int)$dues['revoked'],
        );
        // Amounts are for the treasury's own officers.
        if ($canEdit) {
            $out += array('Amount' => (float)$entry['amount'], 'EntryDate' => (string)$entry['entry_date'],
                'Method' => (string)$entry['payment_method']);
        }
        return Success($out);
    }

    /**
     * Revoke dues and deal with their money, or deal with the money of dues already revoked.
     * $data: DuesId, Money ''|void|refund|keep, RefundDate and RefundMethod (for refund).
     */
    public function RevokeDues($token, $data)
    {
        $uid = $this->actor($token);
        if (!$uid) {
            return NoAuthorization();
        }
        $money = $this->text($data, 'Money');
        if (!in_array($money, array('', 'void', 'refund', 'keep'), true)) {
            return InvalidParameter('Choose what happened to the money.');
        }
        $this->beginTx();
        $done = $this->revokeInTx($token, $uid, (int)$this->text($data, 'DuesId'), $money, $data);
        if ($done['Status'] != 0) {
            return $done;
        }
        return $this->commitTx() ? $done : $this->failTx(self::NOT_REVOKED);
    }

    /** Void a dues entry, and either revoke the dues with it or keep them. */
    public function VoidEntry($token, $ledger_type, $ledger_id, $entry_id, $also_revoke)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        $dues_id = $this->duesOfEntry($ledger_type, $ledger_id, $entry_id);
        if (!$dues_id) {
            return InvalidParameter(self::NOT_DUES_ENTRY);
        }

        $this->beginTx();
        // Locking reads only until the writes start, so nothing is read from an old snapshot.
        $this->duesRow($dues_id, true);
        $link = $this->linkFor($dues_id, true);
        if (!$link || (int)$link['entry_id'] !== (int)$entry_id) {
            return $this->abortTx(self::NOT_DUES_ENTRY);
        }
        $entry = $this->entryRow($entry_id, true);
        if (!$entry || $entry['deleted_at'] !== null) {
            return $this->abortTx('Entry not found.');
        }
        $refund = $link['refund_entry_id'] ? $this->entryRow($link['refund_entry_id'], true) : null;
        if ($refund && $refund['deleted_at'] === null) {
            return $this->abortTx('These dues were refunded. Void the refund first.');
        }

        if (!empty($also_revoke)) {
            $done = $this->revokeInTx($token, $uid, $dues_id, 'void', array());
            if ($done['Status'] != 0) {
                return $done;
            }
        } else {
            $voided = Ork3::$Lib->treasury->DeleteEntry($token, $ledger_type, (int)$ledger_id, (int)$entry_id);
            if ($voided['Status'] != 0) {
                $this->rollbackTx();
                return $voided;
            }
            if (!$this->updateLink($link, array('accepted' => 'dues_only'))) {
                return $this->failTx(self::NOT_VOIDED);
            }
            $done = Success(array('DuesId' => $dues_id, 'EntryId' => (int)$entry_id, 'RefundEntryId' => 0,
                'Money' => 'void'));
        }
        return $this->commitTx() ? $done : $this->failTx(self::NOT_VOIDED);
    }

    /** Restore a voided dues entry, and the dues too when the same action had revoked them. */
    public function RestoreEntry($token, $ledger_type, $ledger_id, $entry_id)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        $dues_id = $this->duesOfEntry($ledger_type, $ledger_id, $entry_id);
        if (!$dues_id) {
            return InvalidParameter(self::NOT_DUES_ENTRY);
        }

        $this->beginTx();
        $dues = $this->duesRow($dues_id, true);
        $link = $this->linkFor($dues_id, true);
        if (!$link || (int)$link['entry_id'] !== (int)$entry_id) {
            return $this->abortTx(self::NOT_DUES_ENTRY);
        }
        $restored = Ork3::$Lib->treasury->RestoreEntry($token, $ledger_type, (int)$ledger_id, (int)$entry_id);
        if ($restored['Status'] != 0) {
            $this->rollbackTx();
            return $restored;
        }

        $unrevoke = $dues && (int)$dues['revoked'] === 1 && (int)$link['revoked_with_void'] === 1
            && $this->mayEditPlayer($uid, $dues['mundane_id'])
            && !Legend::blocksEdit($uid, (int)$dues['mundane_id']);
        if ($unrevoke && !$this->unrevoke($uid, $dues)) {
            return $this->failTx(self::NOT_RESTORED);
        }
        if (!$this->updateLink($link, array('accepted' => '', 'revoked_with_void' => 0)) || !$this->commitTx()) {
            return $this->failTx(self::NOT_RESTORED);
        }
        return Success(array('DuesRestored' => $unrevoke));
    }

    /** Accept that only one side of a dues record was undone, so it stops asking for attention. */
    public function KeepAsIs($token, $ledger_type, $ledger_id, $dues_id)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        $this->beginTx();
        $dues = $this->duesRow($dues_id, true);
        $link = $this->linkFor($dues_id, true);
        $entry = $link && $link['entry_id'] ? $this->entryRow($link['entry_id'], true) : null;
        $refund = $link && $link['refund_entry_id'] ? $this->entryRow($link['refund_entry_id'], true) : null;
        $accepted = '';
        if ($dues && $entry && $entry['owner_type'] === $ledger_type && (int)$entry['owner_id'] === (int)$ledger_id) {
            $revoked = (int)$dues['revoked'] === 1;
            $live = $entry['deleted_at'] === null;
            if (!$live && !$revoked) {
                $accepted = 'dues_only';
            } elseif ($live && $revoked && !($refund && $refund['deleted_at'] === null)) {
                $accepted = 'money_only';
            }
        }
        if ($accepted === '') {
            return $this->abortTx('There is nothing to settle here.');
        }
        if (!$this->updateLink($link, array('accepted' => $accepted)) || !$this->commitTx()) {
            return $this->failTx();
        }
        return Success(array('DuesId' => (int)$dues_id));
    }

    /* ---- Undoing ---- */

    /**
     * RevokeDues() inside the caller's transaction. An error response means it was already rolled back;
     * on success the caller commits.
     */
    private function revokeInTx($token, $uid, $dues_id, $money, $data)
    {
        // Every row is locked before the first plain read.
        $dues = $this->duesRow($dues_id, true);
        if (!$dues) {
            return $this->abortTx('Dues not found.');
        }
        $link = $this->linkFor($dues_id, true);
        $entry = $link && $link['entry_id'] ? $this->entryRow($link['entry_id'], true) : null;
        $refund = $link && $link['refund_entry_id'] ? $this->entryRow($link['refund_entry_id'], true) : null;
        $mayLedger = $entry && $this->mayEdit($uid, $entry['owner_type'], $entry['owner_id']);
        // Money can only be dealt with while the entry is on the books and hasn't been refunded.
        $open = $entry && $entry['deleted_at'] === null && !($refund && $refund['deleted_at'] === null);
        $revoke = (int)$dues['revoked'] !== 1;

        if (!$revoke) {
            $nothing = !$open || $money === '';
            if (!$mayLedger && !($nothing && $this->mayEditPlayer($uid, $dues['mundane_id']))) {
                $this->rollbackTx();
                return NoAuthorization();
            }
            if ($nothing) {
                return $this->abortTx('These dues are already revoked.');
            }
        }
        if ($open && ($money === 'void' || $money === 'refund') && !$mayLedger) {
            $this->rollbackTx();
            return NoAuthorization("You can't change that treasury. Choose to leave the money as it is.");
        }
        if ($open && $money === 'refund' && $link['refund_entry_id']) {
            return $this->abortTx('An earlier refund was voided. Restore it in the ledger instead.');
        }

        if ($revoke) {
            $revoked = Ork3::$Lib->player->RevokeDues(array('Token' => $token, 'DuesId' => (int)$dues_id));
            if ($revoked['Status'] != 0) {
                $this->rollbackTx();
                return $revoked;
            }
            // RevokeDues doesn't check its own save.
            $after = $this->duesRow($dues_id);
            if (!$after || (int)$after['revoked'] !== 1) {
                return $this->failTx(self::NOT_REVOKED);
            }
        }

        $out = array('DuesId' => (int)$dues_id, 'EntryId' => $entry ? (int)$entry['id'] : 0, 'RefundEntryId' => 0,
            'Money' => '');
        // keep without authority over the treasury changes nothing, so its officers still see it.
        if (!$open || $money === '' || !$mayLedger) {
            return Success($out);
        }
        $set = array('accepted' => 'money_only');
        if ($money === 'void') {
            $voided = Ork3::$Lib->treasury->DeleteEntry(
                $token,
                $entry['owner_type'],
                (int)$entry['owner_id'],
                (int)$entry['id']
            );
            if ($voided['Status'] != 0) {
                $this->rollbackTx();
                return $voided;
            }
            $set = array('accepted' => '', 'revoked_with_void' => $revoke ? 1 : 0);
        } elseif ($money === 'refund') {
            $saved = Ork3::$Lib->treasury->SaveEntry($token, array(
                'owner_type' => $entry['owner_type'], 'owner_id' => (int)$entry['owner_id'],
                'entry_date' => $this->text($data, 'RefundDate'), 'direction' => 'debit', 'amount' => $entry['amount'],
                'category' => 'dues_refund', 'payment_method' => $this->text($data, 'RefundMethod'),
                'description' => 'Dues refund', 'counterparty' => $entry['counterparty'],
                'counterparty_player_id' => (int)$entry['counterparty_player_id'],
            ));
            if ($saved['Status'] != 0) {
                $this->rollbackTx();
                return $saved;
            }
            $out['RefundEntryId'] = (int)$saved['Detail']['Id'];
            $set = array('accepted' => '', 'refund_entry_id' => $out['RefundEntryId']);
        }
        if (!$this->updateLink($link, $set)) {
            return $this->failTx(self::NOT_REVOKED);
        }
        $out['Money'] = $money;
        return Success($out);
    }

    /** Make revoked dues active again, with its own audit row. Player has no call for this. */
    private function unrevoke($uid, array $before): bool
    {
        global $DB;
        $id = (int)$before['dues_id'];
        $DB->Clear();
        $DB->id = $id;
        $DB->Execute("UPDATE " . DB_PREFIX . "dues SET revoked = 0, revoked_on = NULL, revoked_by = NULL WHERE dues_id = :id");
        $after = $this->duesRow($id);
        if (!$after || (int)$after['revoked'] !== 0) {
            return false;
        }
        Ork3::$Lib->dangeraudit->audit(
            'DuesPayment::RestoreEntry',
            array('DuesId' => $id, 'by_whom_id' => (int)$uid),
            'Player',
            (int)$before['mundane_id'],
            $before,
            $after
        );
        return true;
    }

    /** The dues record whose money is this entry of this ledger, or 0. Call before the transaction. */
    private function duesOfEntry($ledger_type, $ledger_id, $entry_id): int
    {
        global $DB;
        $entry = $this->entryRow($entry_id);
        if (!$entry || $entry['owner_type'] !== $ledger_type || (int)$entry['owner_id'] !== (int)$ledger_id) {
            return 0;
        }
        $DB->Clear();
        $rs = $DB->DataSet("SELECT dues_id FROM " . DB_PREFIX . "dues_payment WHERE entry_id = " . (int)$entry_id . " LIMIT 1");
        return ($rs && $rs->Next()) ? (int)$rs->dues_id : 0;
    }

    /** Change a link row and check that it took. */
    private function updateLink(array $link, array $set): bool
    {
        return (bool)$this->updateRow('dues_payment', $link['id'], $set + array('updated_at' => date('Y-m-d H:i:s')));
    }

    /* ---- Recording: the checks before anything is written ---- */

    /** The recorded result when this form was already saved, an error when its key was used for something
     *  else, or null when the key is new. */
    private function repeatOf($uid, $key, array $players): ?array
    {
        global $DB;
        // $key matched the RequestKey pattern, so it is safe to inline.
        $keys = array();
        foreach (array_keys($players) as $i) {
            $keys[] = "'$key:$i'";
        }
        $DB->Clear();
        $rs = $DB->DataSet("SELECT p.request_key, p.dues_id, COALESCE(p.entry_id, 0) AS entry_id, p.kingdom_share,
			p.no_entry_reason, p.created_by, COALESCE(d.mundane_id, 0) AS mundane_id, d.dues_until,
			COALESCE(m.persona, '') AS persona
			FROM " . DB_PREFIX . "dues_payment p
			LEFT JOIN " . DB_PREFIX . "dues d ON d.dues_id = p.dues_id
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = d.mundane_id
			WHERE p.request_key IN (" . implode(',', $keys) . ")");
        $found = array();
        $same = true;
        while ($rs && $rs->Next()) {
            $i = (int)substr((string)$rs->request_key, strlen($key) + 1);
            $same = $same && (int)$rs->created_by === $uid && (int)$rs->mundane_id === ($players[$i] ?? 0);
            $found[$i] = array(
                'DuesId'       => (int)$rs->dues_id,
                'EntryId'      => (int)$rs->entry_id,
                'MundaneId'    => (int)$rs->mundane_id,
                'Persona'      => (string)$rs->persona,
                'DuesUntil'    => (string)$rs->dues_until,
                'KingdomShare' => (float)$rs->kingdom_share,
                'Reason'       => (string)$rs->no_entry_reason,
            );
        }
        if (!$found) {
            return null;
        }
        if (!$same || count($found) !== count($players)) {
            return InvalidParameter('This form was already used. Reload the page and try again.');
        }
        ksort($found);
        return Success(array('Recorded' => array_values($found), 'Repeated' => true));
    }

    /** The row ready to save, or the message to show beside it. */
    private function checkRow($uid, $row, $type, $ledger_id, $opening)
    {
        $mundane_id = (int)$this->text($row, 'MundaneId');
        $player = $mundane_id > 0 ? Ork3::$Lib->player->player_info($mundane_id) : false;
        if (!$player) {
            return 'Player not found.';
        }
        $persona = (string)$player['Persona'] !== '' ? (string)$player['Persona'] : "Player #$mundane_id";
        $park_id = (int)$player['ParkId'];
        if ($park_id <= 0) {
            return "$persona has no home park, so their dues can't be recorded.";
        }
        if (Legend::isLegend($mundane_id)) {
            return Legend::REFUSED;
        }
        // Before the authority check: this is the message that tells the officer what is wrong.
        if ($type !== '' && $ledger_id !== (int)$player[$type === 'park' ? 'ParkId' : 'KingdomId']) {
            return "$persona belongs to another park, so their dues can't be recorded here.";
        }
        if (!$this->mayEdit($uid, 'park', $park_id)) {
            return "You can't record dues for $persona.";
        }

        $from = $this->cleanDate($this->text($row, 'DuesFrom'));
        if ($from === null) {
            return 'Enter the date the dues start.';
        }
        $life = !empty($row['DuesForLife']);
        $months = filter_var(
            $this->text($row, 'Months'),
            FILTER_VALIDATE_INT,
            array('options' => array('min_range' => 1, 'max_range' => self::MAX_MONTHS))
        );
        if (!$life && $months === false) {
            return 'The length must be a whole number from 1 to ' . self::MAX_MONTHS . '.';
        }
        $cfg = $this->duesConfig((int)$player['KingdomId']);
        $checked = array(
            'MundaneId' => $mundane_id, 'Persona' => $persona, 'Config' => $cfg, 'DuesFrom' => $from,
            // AddDues always needs a length: without one a lifetime record fails in strict mode.
            'Months' => $life ? $cfg['Period'] : (int)$months, 'Life' => $life ? 1 : 0,
            'Entry' => false, 'Reason' => '', 'Link' => 0, 'Amount' => 0.0, 'PaidOn' => null, 'Method' => '',
            'ReferenceNo' => $this->text($row, 'ReferenceNo'),
        );
        if ($type === '') {
            return $checked;
        }

        $payment = $this->text($row, 'Payment');
        if ($payment === 'none') {
            return array_merge($checked, array('Reason' => 'free'));
        }
        if ($payment !== 'received') {
            return 'Choose whether a payment was received.';
        }
        // A linked entry already says how much was paid, how and when.
        $link = (int)$this->text($row, 'LinkEntryId');
        if ($link > 0) {
            return array_merge($checked, array('Link' => $link));
        }
        $paidOn = $this->cleanDate($this->text($row, 'PaidOn'));
        if ($paidOn === null || $paidOn > date('Y-m-d')) {
            return 'Enter the date it was paid. It can\'t be in the future.';
        }
        // Money from before the opening balance is already part of that balance.
        if ($paidOn < $opening) {
            return array_merge($checked, array('Reason' => 'counted'));
        }
        $amount = $this->text($row, 'Amount');
        if (!is_numeric($amount) || round((float)$amount, 2) <= 0 || (float)$amount > self::MAX_AMOUNT) {
            return 'Enter an amount greater than zero.';
        }
        $method = $this->text($row, 'Method');
        if (!isset(Treasury::$METHODS[$method])) {
            return 'Choose a payment method.';
        }
        return array_merge($checked, array('Entry' => true, 'Amount' => round((float)$amount, 2), 'PaidOn' => $paidOn,
            'Method' => $method));
    }

    /** Money or dues that look like what is about to be recorded: [{Row, Kind, ...}]. */
    private function possibleDuplicates(array $plan, $type, $ledger_id, $opening): array
    {
        global $DB;
        $found = array();
        $today = date('Y-m-d');
        foreach ($plan as $i => $row) {
            $item = array('Row' => $i, 'Kind' => '', 'MundaneId' => $row['MundaneId'], 'Persona' => $row['Persona']);
            if ($row['Entry']) {
                // $type passed mayEdit and every date passed cleanDate, so they are safe to inline.
                $paid = strtotime($row['PaidOn']);
                $first = max($opening, date('Y-m-d', strtotime('-' . self::DUPLICATE_DAYS . ' days', $paid)));
                $last = date('Y-m-d', strtotime('+' . self::DUPLICATE_DAYS . ' days', $paid));
                $DB->Clear();
                $rs = $DB->DataSet("SELECT e.id, e.amount, e.entry_date FROM " . DB_PREFIX . "treasury_entry e
					LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.entry_id = e.id
					WHERE e.owner_type = '$type' AND e.owner_id = " . (int)$ledger_id . " AND e.deleted_at IS NULL
					AND e.direction = 'credit' AND e.category = 'dues' AND e.counterparty_player_id = " . $row['MundaneId'] . "
					AND e.entry_date BETWEEN '$first' AND '$last' AND p.id IS NULL ORDER BY e.id");
                while ($rs && $rs->Next()) {
                    $found[] = array_merge($item, array('Kind' => 'entry_exists', 'EntryId' => (int)$rs->id,
                        'Amount' => (float)$rs->amount, 'Date' => (string)$rs->entry_date));
                }
            }
            $DB->Clear();
            $rs = $DB->DataSet("SELECT dues_id FROM " . DB_PREFIX . "dues WHERE mundane_id = " . $row['MundaneId'] . "
				AND revoked = 0 AND dues_from = '{$row['DuesFrom']}' AND created_on = '$today' ORDER BY dues_id LIMIT 1");
            if ($rs && $rs->Next()) {
                $found[] = array_merge($item, array('Kind' => 'dues_exist', 'EntryId' => 0, 'Amount' => 0.0,
                    'Date' => $row['DuesFrom']));
            }
        }
        return $found;
    }

    /* ---- Recording: the writes ---- */

    /** Save every checked row in one transaction. */
    private function saveRows($token, $uid, array $plan, $type, $ledger_id, $key)
    {
        $this->beginTx();

        // Lock the entries being linked before any plain read: the first one fixes what this
        // transaction can see, and a link or void made after that would be missed.
        $linked = array();
        foreach ($plan as $i => $row) {
            if ($row['Link'] > 0) {
                $linked[$i] = $this->linkableEntry($row, $type, $ledger_id);
                if ($linked[$i] === null) {
                    return $this->rowFailed($i, self::CANT_LINK);
                }
            }
        }

        $recorded = array();
        foreach ($plan as $i => $row) {
            global $DB;
            $DB->Clear();
            $rs = $DB->DataSet("SELECT COALESCE(MAX(dues_id), 0) AS n FROM " . DB_PREFIX . "dues");
            if (!$rs || !$rs->Next()) {
                return $this->rowFailed($i, self::NOT_SAVED);
            }
            $last = (int)$rs->n;

            $added = Ork3::$Lib->player->AddDues(array(
                'Token' => $token, 'MundaneId' => $row['MundaneId'], 'DuesFrom' => $row['DuesFrom'],
                'Months' => $row['Months'], 'DuesPeriodType' => $row['Config']['Type'], 'DuesForLife' => $row['Life'],
            ));
            if ($added['Status'] != 0) {
                return $this->rowRefused($i, $added);
            }
            // AddDues reports success even when its insert failed, so look for the row itself.
            $dues_id = (int)$added['Detail'];
            $dues = $dues_id > $last ? $this->duesRow($dues_id) : null;
            if (!$this->rowMatches($dues, array('mundane_id' => $row['MundaneId'], 'dues_from' => $row['DuesFrom'],
                'dues_for_life' => $row['Life'], 'created_by' => $uid, 'revoked' => 0))) {
                return $this->rowFailed($i, self::NOT_SAVED);
            }
            $done = array(
                'DuesId' => $dues_id, 'EntryId' => 0, 'MundaneId' => $row['MundaneId'], 'Persona' => $row['Persona'],
                'DuesUntil' => (string)$dues['dues_until'], 'KingdomShare' => 0.0, 'Reason' => $row['Reason'],
            );
            if ($type === '') {
                $recorded[] = $done;
                continue;
            }

            $amount = $row['Amount'];
            if (isset($linked[$i])) {
                $done['EntryId'] = (int)$linked[$i]['id'];
                $amount = (float)$linked[$i]['amount'];
            } elseif ($row['Entry']) {
                $saved = Ork3::$Lib->treasury->SaveEntry($token, array(
                    'owner_type' => $type, 'owner_id' => $ledger_id, 'entry_date' => $row['PaidOn'],
                    'direction' => 'credit', 'amount' => $amount, 'category' => 'dues', 'payment_method' => $row['Method'],
                    'description' => $this->describe($row['Life'], $row['Months'], $row['Config']['Type'], $done['DuesUntil']),
                    'counterparty' => $row['Persona'], 'counterparty_player_id' => $row['MundaneId'],
                    'reference_no' => $row['ReferenceNo'],
                ));
                if ($saved['Status'] != 0) {
                    return $this->rowRefused($i, $saved);
                }
                $done['EntryId'] = (int)$saved['Detail']['Id'];
            }

            $link = array(
                'dues_id' => $dues_id, 'request_key' => "$key:$i", 'created_by' => $uid,
                'created_at' => date('Y-m-d H:i:s'),
            );
            if ($done['EntryId'] > 0) {
                $done['KingdomShare'] = $this->share($type, $amount, $row['Months'], $row['Life'], $row['Config']);
                $link += array('entry_id' => $done['EntryId'], 'kingdom_share' => $done['KingdomShare']);
            } else {
                $link += array('no_entry_reason' => $row['Reason']);
            }
            if (!$this->insertRow($this->link, 'dues_payment', $link)) {
                return $this->rowFailed($i, self::NOT_SAVED);
            }
            $recorded[] = $done;
        }

        if (!$this->commitTx()) {
            return $this->failTx(self::NOT_SAVED);
        }
        return Success(array('Recorded' => $recorded, 'Repeated' => false));
    }

    /** The entry this row links to, locked, or null when it isn't this player's unlinked Dues money. */
    private function linkableEntry(array $row, $type, $ledger_id): ?array
    {
        global $DB;
        $entry = $this->entryRow($row['Link'], true);
        if (!$entry || $entry['owner_type'] !== $type || (int)$entry['owner_id'] !== (int)$ledger_id
            || $entry['deleted_at'] !== null || $entry['direction'] !== 'credit' || $entry['category'] !== 'dues'
            || (int)$entry['counterparty_player_id'] !== $row['MundaneId']) {
            return null;
        }
        $id = (int)$entry['id'];
        $DB->Clear();
        $rs = $DB->DataSet("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "dues_payment
			WHERE entry_id = $id OR refund_entry_id = $id FOR UPDATE");
        return ($rs && $rs->Next() && (int)$rs->n === 0) ? $entry : null;
    }

    /** Roll everything back and say which row stopped it. */
    private function rowFailed($i, $message)
    {
        $this->rollbackTx();
        return InvalidParameter(array('Rows' => array($i => $message)), $message);
    }

    /** rowFailed() for an error another class returned; a refusal of authority is passed on as it is. */
    private function rowRefused($i, array $response)
    {
        if ($response['Status'] == ServiceErrorIds::NoAuthorization) {
            $this->rollbackTx();
            return $response;
        }
        $detail = $response['Detail'] ?? null;
        return $this->rowFailed($i, is_string($detail) && $detail !== '' ? $detail : self::NOT_SAVED);
    }

    /* ---- Helpers ---- */

    /** The logged-in user's id, or 0. */
    private function actor($token): int
    {
        return max(0, (int)Ork3::$Lib->authorization->IsAuthorized($token));
    }

    private function mayEdit($uid, $ledger_type, $ledger_id): bool
    {
        if (($ledger_type !== 'park' && $ledger_type !== 'kingdom') || (int)$ledger_id <= 0) {
            return false;
        }
        return (bool)Ork3::$Lib->authorization->HasAuthority(
            (int)$uid,
            $ledger_type === 'park' ? AUTH_PARK : AUTH_KINGDOM,
            (int)$ledger_id,
            AUTH_EDIT
        );
    }

    /** EDIT on the park the player is in now. */
    private function mayEditPlayer($uid, $mundane_id): bool
    {
        $player = Ork3::$Lib->player->player_info((int)$mundane_id);
        return $player && $this->mayEdit($uid, 'park', (int)$player['ParkId']);
    }

    /** The opening balance date (Y-m-d), or null when this treasury is not in use. */
    private function opening($ledger_type, $ledger_id): ?string
    {
        global $DB;
        $ledger_type = $ledger_type === 'park' ? 'park' : 'kingdom';
        $DB->Clear();
        $rs = $DB->DataSet("SELECT as_of_date FROM " . DB_PREFIX . "treasury_reconciliation
			WHERE owner_type = '$ledger_type' AND owner_id = " . (int)$ledger_id . "
			AND is_opening = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1");
        return ($rs && $rs->Next()) ? substr((string)$rs->as_of_date, 0, 10) : null;
    }

    /** The kingdom's dues settings: Type 'month'|'week', Period, Amount (null when unset), Take. */
    private function duesConfig($kingdom_id): array
    {
        $config = Common::get_configs((int)$kingdom_id);
        $period = (array)($config['DuesPeriod']['Value'] ?? array());
        $amount = $config['DuesAmount']['Value'] ?? null;
        $take = $config['KingdomDuesTake']['Value'] ?? null;
        $length = (int)($period['Period'] ?? 0);
        return array(
            'Type'   => ($period['Type'] ?? '') === 'week' ? 'week' : 'month',
            'Period' => $length >= 1 ? $length : 6,
            'Amount' => is_numeric($amount) && $amount > 0 ? (float)$amount : null,
            'Take'   => is_numeric($take) && $take > 0 ? (float)$take : 0.0,
        );
    }

    private function orgName($ledger_type, $ledger_id): string
    {
        global $DB;
        $table = $ledger_type === 'park' ? 'park' : 'kingdom';
        $DB->Clear();
        $rs = $DB->DataSet("SELECT name FROM " . DB_PREFIX . "$table WHERE {$table}_id = " . (int)$ledger_id . " LIMIT 1");
        return ($rs && $rs->Next()) ? (string)$rs->name : '';
    }

    /** One ork_dues row, or null. $lock (inside a transaction) = FOR UPDATE. */
    private function duesRow($dues_id, $lock = false): ?array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT * FROM " . DB_PREFIX . "dues WHERE dues_id = " . (int)$dues_id . " LIMIT 1"
            . ($lock ? ' FOR UPDATE' : ''));
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /** The link row for a dues record, or null. $lock (inside a transaction) = FOR UPDATE. */
    private function linkFor($dues_id, $lock = false): ?array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT * FROM " . DB_PREFIX . "dues_payment WHERE dues_id = " . (int)$dues_id . " LIMIT 1"
            . ($lock ? ' FOR UPDATE' : ''));
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /** A Treasury entry of any ledger (voided ones included), or null. */
    private function entryRow($entry_id, $lock = false): ?array
    {
        return $this->readRowFrom('treasury_entry', $entry_id, $lock);
    }

    /** The kingdom's share of a park payment, fixed at the time it is recorded. */
    private function share($ledger_type, $amount, $months, $life, $cfg): float
    {
        if ($ledger_type !== 'park' || $life) {
            return 0.0;
        }
        return (float)min((float)$amount, round($cfg['Take'] * $months / $cfg['Period'], 2));
    }

    /** The entry's description. It names no one (the printed statement is shown to the populace). */
    private function describe($life, $months, $type, $until): string
    {
        if ($life) {
            return 'Lifetime dues';
        }
        $unit = ($type === 'week' ? 'week' : 'month') . ((int)$months === 1 ? '' : 's');
        return "Dues, $months $unit through " . date('M j, Y', strtotime($until));
    }

    /** A real YYYY-MM-DD date, or null. Its result is safe to put in SQL. */
    private function cleanDate($d): ?string
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m)) {
            return null;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $d : null;
    }

    /** $from[$key] as a string; '' when it is missing or not a single value. */
    private function text($from, $key): string
    {
        $value = is_array($from) ? ($from[$key] ?? '') : '';
        return is_scalar($value) ? (string)$value : '';
    }
}
