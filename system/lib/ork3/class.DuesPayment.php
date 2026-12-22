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
    private const PLAYER_ELSEWHERE = "This player now belongs to a park you can't edit, so their new park has to revoke "
        . "these dues. You can still void the entry and keep the dues.";
    /** The most unbooked dues one list shows, and the most that can be marked at once. */
    private const MAX_LISTED = 500;
    private const NOT_BOOKED = 'That could not be saved. Nothing was changed.';
    private const CANT_BOOK = "These dues can't be booked here.";
    private const DEALT_WITH = 'These dues already have a payment recorded or marked.';
    private const DUES_REVOKED = 'These dues are revoked.';
    private const BEFORE_OPENING = 'These dues are from before your opening balance, so they need no entry.';
    private const SHARE_NOT_READ = 'The Dues Share settings could not be read. Please try again.';
    private const SHARE_NOT_SAVED = 'The Dues Share settings could not be saved. Nothing was changed.';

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
            // A park that doesn't use Treasury gets no ledger at all. Otherwise a kingdom officer's save would
            // put the park's money in the kingdom treasury, the only one left to offer.
            if (!$this->mayEdit($uid, $type, $id) || ($type === 'kingdom' && !$ledgers)) {
                continue;
            }
            $opening = $this->opening($type, $id);
            if ($opening !== null) {
                $ledgers[] = array('Type' => $type, 'Id' => $id, 'Name' => $this->orgName($type, $id), 'OpeningDate' => $opening);
            }
        }
        $cfg = $this->duesConfig($kingdom_id);
        $standing = Ork3::$Lib->player->GetDuesStanding((int)$mundane_id);
        return $this->ifRead(Success(array(
            'Persona'     => (string)$player['Persona'],
            'ParkId'      => $park_id,
            'KingdomId'   => $kingdom_id,
            'PeriodType'  => $cfg['Type'],
            'Period'      => $cfg['Period'],
            'DuesAmount'  => $cfg['Amount'],
            'SharePercent' => $park_id > 0 ? $this->parkRate($park_id) : 0.0,
            'DuesUntil'   => $standing['DuesUntil'],
            'DuesForLife' => $standing['DuesForLife'],
            'Ledgers'     => $ledgers,
            'MaxMonths'   => self::MAX_MONTHS,
        )));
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
            $rs = $this->read("SELECT kingdom_id FROM " . DB_PREFIX . "park WHERE park_id = " . (int)$ledger_id . " LIMIT 1");
            if (!$rs || !$rs->Next()) {
                return InvalidParameter('Park not found.');
            }
            $kingdom_id = (int)$rs->kingdom_id;
        }
        $opening = $this->opening($ledger_type, $ledger_id);
        $cfg = $this->duesConfig($kingdom_id);
        $rate = $ledger_type === 'park' ? $this->parkRate($ledger_id) : 0.0;
        return $this->ifRead(Success(array(
            'InUse'       => $opening !== null,
            'OpeningDate' => (string)$opening,
            'KingdomId'   => $kingdom_id,
            'PeriodType'  => $cfg['Type'],
            'Period'      => $cfg['Period'],
            'DuesAmount'  => $cfg['Amount'],
            'SharePercent' => $rate,
            'MaxRows'     => self::MAX_ROWS,
            'MaxMonths'   => self::MAX_MONTHS,
        )));
    }

    /**
     * A kingdom's (or principality's) Dues Share settings, for its own officers. Levels has one row per park
     * level; a null Percent uses the default. SuggestedPercent is offered until the settings are first saved.
     */
    public function GetShareSettings($token, $kingdom_id)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, 'kingdom', $kingdom_id)) {
            return NoAuthorization();
        }
        $kingdom_id = (int)$kingdom_id;
        $rs = $this->read("SELECT s.kingdom_id AS configured, s.enabled, s.percent, s.level_percents
			FROM " . DB_PREFIX . "kingdom k LEFT JOIN " . DB_PREFIX . "dues_share s ON s.kingdom_id = k.kingdom_id
			WHERE k.kingdom_id = $kingdom_id LIMIT 1");
        if (!$rs || !$rs->Next()) {
            return ProcessingError(self::SHARE_NOT_READ);
        }
        $configured = (int)$rs->configured > 0;
        $enabled = (int)$rs->enabled === 1;
        $percent = (float)$rs->percent;
        $overrides = $this->levelPercents($rs->level_percents);

        $levels = array();
        foreach ($this->parkLevels($kingdom_id) as $id => $title) {
            $levels[] = array('ParkTitleId' => $id, 'Title' => $title,
                'Percent' => isset($overrides[$id]) ? (float)$overrides[$id] : null);
        }

        // KingdomDuesTake only feeds the suggestion now.
        $cfg = $this->duesConfig($kingdom_id);
        $suggested = !$configured && $cfg['Take'] > 0 && $cfg['Amount'] !== null
            ? round($cfg['Take'] / $cfg['Amount'] * 100, 2) : null;
        return $this->ifRead(Success(array(
            'Enabled'          => $enabled,
            'Percent'          => $percent,
            'Levels'           => $levels,
            'Configured'       => $configured,
            'SuggestedPercent' => $suggested !== null && $suggested <= 100 ? $suggested : null,
            'DuesAmount'       => $cfg['Amount'],
        )), self::SHARE_NOT_READ);
    }

    /**
     * Save a kingdom's Dues Share settings. $data: Enabled, Percent, Levels ([ParkTitleId => percent] as an
     * array or JSON; blank uses the default, 0 exempts). Amounts already recorded don't change.
     */
    public function SaveShareSettings($token, $kingdom_id, $data)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, 'kingdom', $kingdom_id)) {
            return NoAuthorization();
        }
        $kingdom_id = (int)$kingdom_id;
        // An empty value would otherwise read as "off".
        $switch = ($data['Enabled'] ?? null) === false ? '0' : $this->text($data, 'Enabled');
        $enabled = filter_var($switch, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($switch === '' || $enabled === null) {
            return InvalidParameter('Choose whether Dues Share is on or off.');
        }
        $text = is_array($data['Percent'] ?? '') ? 'x' : trim($this->text($data, 'Percent'));
        $percent = $text === '' && !$enabled ? 0.0 : $this->percentage($text);
        if ($percent === null) {
            return InvalidParameter('Enter a default percentage from 0 to 100, with up to 2 decimals.');
        }
        $given = $data['Levels'] ?? array();
        if (is_string($given)) {
            $given = trim($given) === '' ? array() : json_decode($given, true);
        }
        if (!is_array($given)) {
            return InvalidParameter('The park level rates could not be read. Reload the page and try again.');
        }
        $known = $this->parkLevels($kingdom_id);
        if ($this->readFailed) {
            return ProcessingError(self::SHARE_NOT_SAVED);
        }
        $levels = array();
        foreach ($given as $id => $value) {
            if (!ctype_digit((string)$id) || !isset($known[(int)$id])) {
                return InvalidParameter("That park level isn't one of this kingdom's. Reload the page and try again.");
            }
            if (is_scalar($value ?? '') && trim((string)$value) === '') {
                continue;
            }
            $rate = is_scalar($value) ? $this->percentage(trim((string)$value)) : null;
            if ($rate === null) {
                return InvalidParameter('Enter a percentage from 0 to 100, with up to 2 decimals, for '
                    . $known[(int)$id] . '.');
            }
            $levels[(int)$id] = $rate;
        }
        return $this->storeShare($uid, $kingdom_id, $enabled, $percent, (string)json_encode((object)$levels));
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

        $this->beginTx();
        // One save at a time per player, locked before the first plain read, so that a second click or
        // another officer sees what the first one saved. The entries being linked are locked here too.
        $this->lockRows('mundane', 'mundane_id', $players);
        $this->lockRows('treasury_entry', 'id', array_map(fn ($row) => (int)$this->text($row, 'LinkEntryId'), $rows));

        $plan = array();
        $stop = $this->repeatOf($uid, $key, $players);
        if ($stop === null) {
            $errors = array();
            foreach ($rows as $i => $row) {
                $checked = $this->checkRow($uid, $row, $type, $ledger_id, $opening);
                if (is_string($checked)) {
                    $errors[$i] = $checked;
                } else {
                    $plan[$i] = $checked;
                }
            }
            $stop = $errors ? InvalidParameter(array('Rows' => $errors), reset($errors))
                : $this->askFirst($this->possibleDuplicates($plan, $type, $ledger_id, $opening), $this->text($data, 'Confirm'));
        }
        if ($this->readFailed) {
            return $this->failTx(self::NOT_SAVED);
        }
        if ($stop !== null) {
            $this->rollbackTx();
            return $stop;
        }
        return $this->saveRows($token, $uid, $plan, $type, $ledger_id, $opening, $key);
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
        if ($this->readFailed) {
            return $this->ifRead(array());
        }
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
        return $this->ifRead(Success($out));
    }

    /**
     * Revoke dues and deal with their money, or deal with the money of dues already revoked.
     * $data: DuesId, Money ''|void|refund|keep, RefundDate (from the payment to today) and
     * RefundMethod (for refund).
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
        if ($this->readFailed) {
            return $this->failTx(self::NOT_VOIDED);
        }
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
        if ($this->readFailed) {
            return $this->failTx(self::NOT_RESTORED);
        }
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
        if ($this->readFailed) {
            return $this->failTx();
        }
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

    /** Dues and money that are out of step for one treasury. Computed each time, never stored. */
    public function GetAttention($token, $ledger_type, $ledger_id)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        // mayEdit allows only 'park' or 'kingdom', and opening() returns a date column, so both inline safely.
        $opening = $this->opening($ledger_type, $ledger_id);
        if ($opening === null) {
            return $this->ifRead(Success(array('InUse' => false, 'Items' => array(), 'Count' => 0, 'Truncated' => false)));
        }
        $where = "e.owner_type = '$ledger_type' AND e.owner_id = " . (int)$ledger_id;
        $unbooked = $ledger_type === 'park' ? $this->unbookedDues((int)$ledger_id, $opening, $where) : array();
        $matched = array();
        foreach ($unbooked as $item) {
            $matched[$item['MatchEntryId']] = true;
        }
        $items = array_merge($unbooked, $this->halfUndone($opening, $where));
        foreach ($this->entriesWithoutDues($opening, $where) as $item) {
            if (!isset($matched[$item['EntryId']])) {
                $items[] = $item;
            }
        }
        $detail = array('InUse' => true, 'Items' => $items, 'Count' => count($items),
            'Truncated' => count($unbooked) >= self::MAX_LISTED);
        if ($ledger_type === 'park') {
            $detail['SharePercent'] = $this->parkRate($ledger_id);
        }
        return $this->ifRead(Success($detail));
    }

    /**
     * Record the money for dues that have none. $data: DuesId, then LinkEntryId, or Amount, PaidOn,
     * Method, ReferenceNo and Confirm (asked for as RecordDues does, when the money may already be there).
     */
    public function BookDues($token, $ledger_type, $ledger_id, $data)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        if ($ledger_type !== 'park') {
            return InvalidParameter(self::CANT_BOOK);
        }
        $opening = $this->opening($ledger_type, $ledger_id);
        if ($opening === null) {
            return InvalidParameter('That treasury has no opening balance yet.');
        }
        $link = max(0, (int)$this->text($data, 'LinkEntryId'));
        $row = array('Entry' => false, 'Reason' => '', 'Link' => $link, 'Amount' => 0.0, 'PaidOn' => null,
            'Method' => '', 'ReferenceNo' => $this->text($data, 'ReferenceNo'));
        if (!$link) {
            $paidOn = $this->cleanDate($this->text($data, 'PaidOn'));
            if ($paidOn === null || $paidOn < $opening || $paidOn > date('Y-m-d')) {
                return InvalidParameter('Enter the date it was paid, from your opening balance to today.');
            }
            $money = $this->amountAndMethod($data);
            if (is_string($money)) {
                return InvalidParameter($money);
            }
            $row = array_merge($row, $money, array('Entry' => true, 'PaidOn' => $paidOn));
        }

        $dues_id = (int)$this->text($data, 'DuesId');
        $this->beginTx();
        // Locking reads only until the entry is checked, so nothing is read from an old snapshot.
        $dues = $this->duesRow($dues_id, true);
        if (!$dues || (int)$dues['park_id'] !== (int)$ledger_id) {
            return $this->abortTx(self::CANT_BOOK);
        }
        if ($this->linkFor($dues_id, true)) {
            return $this->abortTx(self::DEALT_WITH);
        }
        if ((int)$dues['revoked'] === 1) {
            return $this->abortTx(self::DUES_REVOKED);
        }
        if ($this->beforeOpening($dues, $opening)) {
            return $this->abortTx(self::BEFORE_OPENING);
        }
        $row['MundaneId'] = (int)$dues['mundane_id'];
        $linked = null;
        if ($link) {
            $linked = $this->linkableEntry($row, $ledger_type, $ledger_id, $opening);
            if ($linked === null) {
                return $this->abortTx(self::CANT_LINK);
            }
        }
        $player = Ork3::$Lib->player->player_info($row['MundaneId']);
        $cfg = $this->duesConfig((int)$dues['kingdom_id']);
        $row['Persona'] = $player && (string)$player['Persona'] !== ''
            ? (string)$player['Persona'] : "Player #{$row['MundaneId']}";
        $row['Config'] = $cfg;
        $row['Life'] = (int)$dues['dues_for_life'];
        $row['Months'] = $this->duesLength($dues['dues_from'], $dues['dues_until'], $cfg['Type']);

        $ask = $this->askFirst($this->similarEntries(0, $row, $ledger_type, $ledger_id, $opening), $this->text($data, 'Confirm'));
        if ($this->readFailed) {
            return $this->failTx(self::NOT_BOOKED);
        }
        if ($ask) {
            $this->rollbackTx();
            return $ask;
        }

        $money = $this->attachMoney(
            $token,
            $uid,
            $row,
            $ledger_type,
            $ledger_id,
            $dues_id,
            (string)$dues['dues_until'],
            $linked,
            null
        );
        if (isset($money['Refused'])) {
            $this->rollbackTx();
            return $money['Refused'];
        }
        if (!$money || !$this->commitTx()) {
            return $this->failTx(self::NOT_BOOKED);
        }
        return Success(array('DuesId' => $dues_id, 'EntryId' => $money['EntryId']));
    }

    /** Mark dues as needing no entry: reason free, counted or other. All or nothing. */
    public function SettleWithoutEntry($token, $ledger_type, $ledger_id, $dues_ids, $reason)
    {
        $uid = $this->actor($token);
        if (!$uid || !$this->mayEdit($uid, $ledger_type, $ledger_id)) {
            return NoAuthorization();
        }
        if ($ledger_type !== 'park') {
            return InvalidParameter(self::CANT_BOOK);
        }
        $opening = $this->opening($ledger_type, $ledger_id);
        if ($opening === null) {
            return InvalidParameter('That treasury has no opening balance yet.');
        }
        $ids = array();
        foreach (is_array($dues_ids) ? $dues_ids : array() as $id) {
            $ids[] = is_scalar($id) ? (int)$id : 0;
        }
        $ids = array_unique($ids);
        sort($ids);
        if (!$ids || count($ids) > self::MAX_LISTED) {
            return InvalidParameter('Choose 1 to ' . self::MAX_LISTED . ' dues records.');
        }
        if (!in_array($reason, array('free', 'counted', 'other'), true)) {
            return InvalidParameter('Choose why there is no entry.');
        }

        $this->beginTx();
        $settled = 0;
        foreach ($ids as $id) {
            $dues = $this->duesRow($id, true);
            if (!$dues || (int)$dues['park_id'] !== (int)$ledger_id) {
                return $this->abortTx(self::CANT_BOOK);
            }
            if ($this->linkFor($id, true)) {
                continue;
            }
            if ($this->readFailed) {
                return $this->failTx(self::NOT_BOOKED);
            }
            if ((int)$dues['revoked'] === 1) {
                return $this->abortTx(self::DUES_REVOKED);
            }
            if ($this->beforeOpening($dues, $opening)) {
                return $this->abortTx(self::BEFORE_OPENING);
            }
            $link = array('dues_id' => $id, 'no_entry_reason' => $reason, 'created_by' => $uid,
                'created_at' => date('Y-m-d H:i:s'));
            if (!$this->insertRow($this->link, 'dues_payment', $link)) {
                return $this->failTx(self::NOT_BOOKED);
            }
            $settled++;
        }
        if (!$this->commitTx()) {
            return $this->failTx(self::NOT_BOOKED);
        }
        return Success(array('Settled' => $settled, 'Skipped' => count($ids) - $settled));
    }

    /* ---- Needs attention ---- */

    /** Active dues of this park with no money decision, each with the loose Dues entry that looks like it. */
    private function unbookedDues($park_id, $opening, $where): array
    {
        $days = self::DUPLICATE_DAYS;
        $rs = $this->read("SELECT d.dues_id, d.mundane_id, d.kingdom_id, d.created_on, d.dues_from, d.dues_until,
			d.dues_for_life, m.persona,
			(SELECT MIN(e.id) FROM " . DB_PREFIX . "treasury_entry e
				LEFT JOIN " . DB_PREFIX . "dues_payment q ON q.entry_id = e.id
				WHERE $where AND e.deleted_at IS NULL AND e.direction = 'credit' AND e.category = 'dues'
				AND e.counterparty_player_id = d.mundane_id AND q.id IS NULL
				AND e.entry_date >= '$opening' AND ABS(DATEDIFF(e.entry_date, d.created_on)) <= $days) AS match_entry_id
			FROM " . DB_PREFIX . "dues d JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = d.mundane_id
			LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.dues_id = d.dues_id
			WHERE d.park_id = " . (int)$park_id . " AND d.revoked = 0 AND d.created_on >= '$opening'
			AND d.dues_from >= '$opening' AND p.id IS NULL
			ORDER BY d.created_on DESC, d.dues_id DESC LIMIT " . self::MAX_LISTED);
        $rows = array();
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $dates = array();
        $ids = array_filter(array_map('intval', array_column($rows, 'match_entry_id')));
        if ($ids) {
            $rs = $this->read("SELECT id, entry_date FROM " . DB_PREFIX . "treasury_entry WHERE id IN ("
                . implode(',', $ids) . ")");
            while ($rs && $rs->Next()) {
                $dates[(int)$rs->id] = (string)$rs->entry_date;
            }
        }

        $items = array();
        $offered = array();
        $configs = array();
        foreach ($rows as $r) {
            $match = (int)$r['match_entry_id'];
            // One entry can pay for one dues record only.
            if (isset($offered[$match])) {
                $match = 0;
            } elseif ($match) {
                $offered[$match] = true;
            }
            $life = (bool)(int)$r['dues_for_life'];
            $suggested = null;
            if (!$life) {
                $kingdom_id = (int)$r['kingdom_id'];
                $cfg = $configs[$kingdom_id] ??= $this->duesConfig($kingdom_id);
                if ($cfg['Amount'] !== null) {
                    $length = $this->duesLength($r['dues_from'], $r['dues_until'], $cfg['Type']);
                    $suggested = round($cfg['Amount'] * $length / $cfg['Period'], 2);
                }
            }
            $items[] = $this->attentionItem('dues_unbooked', array(
                'DuesId' => (int)$r['dues_id'], 'MatchEntryId' => $match, 'MundaneId' => (int)$r['mundane_id'],
                'Persona' => (string)$r['persona'], 'DuesFrom' => (string)$r['dues_from'],
                'DuesUntil' => (string)$r['dues_until'], 'Lifetime' => $life,
                'RecordedOn' => (string)$r['created_on'], 'SuggestedAmount' => $suggested,
                'MatchEntryDate' => $match ? ($dates[$match] ?? '') : '',
            ));
        }
        return $items;
    }

    /** Linked dues where only one side was undone, and nobody has said that is fine. */
    private function halfUndone($opening, $where): array
    {
        $rs = $this->read("SELECT p.dues_id, e.id AS entry_id, e.amount, e.entry_date, d.mundane_id, m.persona,
			d.dues_from, d.dues_until, d.dues_for_life, (e.deleted_at IS NOT NULL) AS voided,
			(p.refund_entry_id IS NOT NULL AND r.id IS NULL) AS refund_voided
			FROM " . DB_PREFIX . "dues_payment p
			JOIN " . DB_PREFIX . "treasury_entry e ON e.id = p.entry_id
			JOIN " . DB_PREFIX . "dues d ON d.dues_id = p.dues_id
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = d.mundane_id
			LEFT JOIN " . DB_PREFIX . "treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
			WHERE $where AND e.entry_date >= '$opening' AND (
				(e.deleted_at IS NOT NULL AND d.revoked = 0 AND p.accepted <> 'dues_only')
				OR (e.deleted_at IS NULL AND d.revoked = 1 AND r.id IS NULL AND p.accepted <> 'money_only'))
			ORDER BY e.entry_date DESC, e.id DESC");
        $items = array();
        while ($rs && $rs->Next()) {
            $items[] = $this->attentionItem((int)$rs->voided ? 'entry_voided' : 'dues_revoked', array(
                'DuesId' => (int)$rs->dues_id, 'EntryId' => (int)$rs->entry_id, 'MundaneId' => (int)$rs->mundane_id,
                'Persona' => (string)$rs->persona, 'DuesFrom' => (string)$rs->dues_from,
                'DuesUntil' => (string)$rs->dues_until, 'Lifetime' => (bool)(int)$rs->dues_for_life,
                'Amount' => (float)$rs->amount, 'EntryDate' => (string)$rs->entry_date,
                'RefundVoided' => (bool)(int)$rs->refund_voided,
            ));
        }
        return $items;
    }

    /** Dues money for a named player that no dues record points at. */
    private function entriesWithoutDues($opening, $where): array
    {
        $rs = $this->read("SELECT e.id AS entry_id, e.amount, e.entry_date, e.counterparty_player_id AS mundane_id,
			e.payment_method, m.persona
			FROM " . DB_PREFIX . "treasury_entry e
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = e.counterparty_player_id
			LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.entry_id = e.id
			WHERE $where AND e.entry_date >= '$opening' AND e.deleted_at IS NULL AND e.direction = 'credit'
			AND e.category = 'dues' AND e.counterparty_player_id > 0 AND p.id IS NULL
			ORDER BY e.entry_date DESC, e.id DESC");
        $items = array();
        while ($rs && $rs->Next()) {
            $items[] = $this->attentionItem('entry_no_dues', array(
                'EntryId' => (int)$rs->entry_id, 'MundaneId' => (int)$rs->mundane_id,
                'Persona' => (string)$rs->persona, 'Amount' => (float)$rs->amount,
                'EntryDate' => (string)$rs->entry_date, 'Method' => (string)$rs->payment_method,
            ));
        }
        return $items;
    }

    /** Every item has every key, whatever its kind. */
    private function attentionItem($kind, array $values): array
    {
        return array_merge(array(
            'Kind' => $kind, 'DuesId' => 0, 'EntryId' => 0, 'MatchEntryId' => 0, 'MundaneId' => 0, 'Persona' => '',
            'DuesFrom' => '', 'DuesUntil' => '', 'Lifetime' => false, 'RecordedOn' => '', 'Amount' => null,
            'EntryDate' => '', 'SuggestedAmount' => null, 'RefundVoided' => false, 'MatchEntryDate' => '', 'Method' => '',
        ), $values);
    }

    /** How long dues run, in months or weeks. ork_dues.terms can't say: it holds months or periods. */
    private function duesLength($from, $until, $type): int
    {
        $days = (strtotime((string)$until) - strtotime((string)$from)) / 86400;
        return max(1, (int)round($days / ($type === 'week' ? 7 : 365.25 / 12)));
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
        // Money that couldn't be read is not "no money".
        if ($this->readFailed) {
            return $this->failTx(self::NOT_REVOKED);
        }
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
        // The treasury's officers may not be the player's any more.
        if ($revoke && $mayLedger && !$this->mayEditPlayer($uid, $dues['mundane_id'])) {
            return $this->abortTx(self::PLAYER_ELSEWHERE);
        }
        if ($open && $money === 'refund' && $link['refund_entry_id']) {
            return $this->abortTx('An earlier refund was voided. Restore it in the ledger instead.');
        }
        if ($open && $money === 'refund') {
            $paid = substr((string)$entry['entry_date'], 0, 10);
            $refunded = $this->cleanDate($this->text($data, 'RefundDate'));
            if ($refunded === null || $refunded < $paid || $refunded > date('Y-m-d')) {
                return $this->abortTx('Enter the date it was refunded, from ' . date('M j, Y', strtotime($paid)) . ' to today.');
            }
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
        $entry = $this->entryRow($entry_id);
        if (!$entry || $entry['owner_type'] !== $ledger_type || (int)$entry['owner_id'] !== (int)$ledger_id) {
            return 0;
        }
        $rs = $this->read("SELECT dues_id FROM " . DB_PREFIX . "dues_payment WHERE entry_id = " . (int)$entry_id . " LIMIT 1");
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
        // $key matched the RequestKey pattern, so it is safe to inline.
        $keys = array();
        foreach (array_keys($players) as $i) {
            $keys[] = "'$key:$i'";
        }
        $rs = $this->read("SELECT p.request_key, p.dues_id, COALESCE(p.entry_id, 0) AS entry_id,
			" . self::share_sql('p', 'COALESCE(e.amount, 0)') . " AS kingdom_share,
			p.no_entry_reason, p.created_by, COALESCE(d.mundane_id, 0) AS mundane_id, d.dues_until,
			COALESCE(m.persona, '') AS persona
			FROM " . DB_PREFIX . "dues_payment p
			LEFT JOIN " . DB_PREFIX . "dues d ON d.dues_id = p.dues_id
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = d.mundane_id
			LEFT JOIN " . DB_PREFIX . "treasury_entry e ON e.id = p.entry_id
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
            return "$persona belongs to another " . ($type === 'park' ? 'park' : 'kingdom')
                . ", so their dues can't be recorded here.";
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
        $money = $this->amountAndMethod($row);
        if (is_string($money)) {
            return $money;
        }
        return array_merge($checked, $money, array('Entry' => true, 'PaidOn' => $paidOn));
    }

    /** [Amount, Method] of a payment, or the message saying what is wrong with them. */
    private function amountAndMethod($from)
    {
        $amount = $this->text($from, 'Amount');
        if (!is_numeric($amount) || round((float)$amount, 2) <= 0 || (float)$amount > self::MAX_AMOUNT) {
            return 'Enter an amount greater than zero.';
        }
        $method = $this->text($from, 'Method');
        if (!isset(Treasury::$METHODS[$method])) {
            return 'Choose a payment method.';
        }
        return array('Amount' => round((float)$amount, 2), 'Method' => $method);
    }

    /** The response asking the officer to confirm $found, or null when there is nothing (left) to ask. */
    private function askFirst(array $found, $confirm): ?array
    {
        $key = sha1((string)json_encode($found, JSON_INVALID_UTF8_SUBSTITUTE));
        if (!$found || $confirm === $key) {
            return null;
        }
        return InvalidParameter(
            array('NeedsConfirm' => true, 'ConfirmKey' => $key, 'Items' => $found),
            'Some of these may already be recorded.'
        );
    }

    /** Money or dues that look like what is about to be recorded: [{Row, Kind, ...}]. */
    private function possibleDuplicates(array $plan, $type, $ledger_id, $opening): array
    {
        $found = array();
        $today = date('Y-m-d');
        foreach ($plan as $i => $row) {
            $found = array_merge($found, $this->similarEntries($i, $row, $type, $ledger_id, $opening));
            // The newest one's id makes the confirm key new once a confirmed form is saved.
            $rs = $this->read("SELECT COALESCE(MAX(dues_id), 0) AS dues_id FROM " . DB_PREFIX . "dues WHERE mundane_id = " . $row['MundaneId'] . "
				AND revoked = 0 AND dues_from = '{$row['DuesFrom']}' AND created_on = '$today'");
            if ($rs && $rs->Next() && (int)$rs->dues_id > 0) {
                $found[] = array('Row' => $i, 'Kind' => 'dues_exist', 'MundaneId' => $row['MundaneId'],
                    'Persona' => $row['Persona'], 'EntryId' => 0, 'DuesId' => (int)$rs->dues_id, 'Amount' => 0.0,
                    'Date' => $row['DuesFrom']);
            }
        }
        return $found;
    }

    /** Loose Dues entries of this player that may be the money $row is about to add. */
    private function similarEntries($i, array $row, $type, $ledger_id, $opening): array
    {
        if (!$row['Entry']) {
            return array();
        }
        // $type passed mayEdit and every date passed cleanDate, so they are safe to inline.
        $paid = strtotime($row['PaidOn']);
        $first = max($opening, date('Y-m-d', strtotime('-' . self::DUPLICATE_DAYS . ' days', $paid)));
        $last = date('Y-m-d', strtotime('+' . self::DUPLICATE_DAYS . ' days', $paid));
        $rs = $this->read("SELECT e.id, e.amount, e.entry_date FROM " . DB_PREFIX . "treasury_entry e
			LEFT JOIN " . DB_PREFIX . "dues_payment p ON p.entry_id = e.id
			WHERE e.owner_type = '$type' AND e.owner_id = " . (int)$ledger_id . " AND e.deleted_at IS NULL
			AND e.direction = 'credit' AND e.category = 'dues' AND e.counterparty_player_id = " . $row['MundaneId'] . "
			AND e.entry_date BETWEEN '$first' AND '$last' AND p.id IS NULL ORDER BY e.id");
        $found = array();
        while ($rs && $rs->Next()) {
            $found[] = array('Row' => $i, 'Kind' => 'entry_exists', 'MundaneId' => $row['MundaneId'],
                'Persona' => $row['Persona'], 'EntryId' => (int)$rs->id, 'DuesId' => 0, 'Amount' => (float)$rs->amount,
                'Date' => (string)$rs->entry_date);
        }
        return $found;
    }

    /* ---- Recording: the writes ---- */

    /** Save every checked row in the transaction RecordDues opened, and commit it. */
    private function saveRows($token, $uid, array $plan, $type, $ledger_id, $opening, $key)
    {
        $linked = array();
        foreach ($plan as $i => $row) {
            if ($row['Link'] > 0) {
                $linked[$i] = $this->linkableEntry($row, $type, $ledger_id, $opening);
                if ($linked[$i] === null) {
                    return $this->rowFailed($i, self::CANT_LINK);
                }
            }
        }

        $recorded = array();
        foreach ($plan as $i => $row) {
            $rs = $this->read("SELECT COALESCE(MAX(dues_id), 0) AS n FROM " . DB_PREFIX . "dues");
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

            $money = $this->attachMoney(
                $token,
                $uid,
                $row,
                $type,
                $ledger_id,
                $dues_id,
                $done['DuesUntil'],
                $linked[$i] ?? null,
                "$key:$i"
            );
            if (isset($money['Refused'])) {
                return $this->rowRefused($i, $money['Refused']);
            }
            if (!$money) {
                return $this->rowFailed($i, self::NOT_SAVED);
            }
            $done = array_merge($done, $money);
            $recorded[] = $done;
        }

        if (!$this->commitTx()) {
            return $this->failTx(self::NOT_SAVED);
        }
        return Success(array('Recorded' => $recorded, 'Repeated' => false));
    }

    /**
     * The money side of one dues record, inside the caller's transaction: link the $linked entry, write a
     * new one, or note why there is none. Returns [EntryId, KingdomShare]; [Refused => response] when
     * Treasury refused the entry; [] when the link did not save.
     */
    private function attachMoney($token, $uid, array $row, $type, $ledger_id, $dues_id, $until, $linked, $request_key): array
    {
        $done = array('EntryId' => 0, 'KingdomShare' => 0.0);
        $amount = $row['Amount'];
        // Read before anything is written: a rate that can't be read must not be saved as 0.
        $rate = 0.0;
        if ($type === 'park' && ($linked || $row['Entry'])) {
            $rate = $this->parkRate($ledger_id);
            if ($this->readFailed) {
                return array();
            }
        }
        if ($linked) {
            $done['EntryId'] = (int)$linked['id'];
            $amount = (float)$linked['amount'];
        } elseif ($row['Entry']) {
            $saved = Ork3::$Lib->treasury->SaveEntry($token, array(
                'owner_type' => $type, 'owner_id' => (int)$ledger_id, 'entry_date' => $row['PaidOn'],
                'direction' => 'credit', 'amount' => $amount, 'category' => 'dues', 'payment_method' => $row['Method'],
                'description' => $this->describe($row['Life'], $row['Months'], $row['Config']['Type'], $until),
                'counterparty' => $row['Persona'], 'counterparty_player_id' => $row['MundaneId'],
                'reference_no' => $row['ReferenceNo'],
            ));
            if ($saved['Status'] != 0) {
                return array('Refused' => $saved);
            }
            $done['EntryId'] = (int)$saved['Detail']['Id'];
        }

        $link = array('dues_id' => (int)$dues_id, 'created_by' => (int)$uid, 'created_at' => date('Y-m-d H:i:s'));
        // yapo drops null, so a column that stays empty is left out.
        if ($request_key !== null) {
            $link['request_key'] = $request_key;
        }
        if ($done['EntryId'] > 0) {
            // The rate is stored, not the amount: the entry can be corrected later, and the share follows it.
            $done['KingdomShare'] = $this->shareOf($amount, $rate);
            $link += array('entry_id' => $done['EntryId'], 'share_percent' => $rate);
        } else {
            $link += array('no_entry_reason' => $row['Reason']);
        }
        return $this->insertRow($this->link, 'dues_payment', $link) ? $done : array();
    }

    /** The entry this row links to, locked, or null when it isn't this player's unlinked Dues money, or
     *  is from before the opening balance. */
    private function linkableEntry(array $row, $type, $ledger_id, $opening): ?array
    {
        $entry = $this->entryRow($row['Link'], true);
        if (!$entry || $entry['owner_type'] !== $type || (int)$entry['owner_id'] !== (int)$ledger_id
            || $entry['deleted_at'] !== null || $entry['direction'] !== 'credit' || $entry['category'] !== 'dues'
            || (int)$entry['counterparty_player_id'] !== $row['MundaneId']
            || substr((string)$entry['entry_date'], 0, 10) < $opening) {
            return null;
        }
        $id = (int)$entry['id'];
        $rs = $this->read("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "dues_payment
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

    /** The logged-in user's id, or 0. Every public method starts here. */
    private function actor($token): int
    {
        $this->readFailed = false;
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
        $ledger_type = $ledger_type === 'park' ? 'park' : 'kingdom';
        $rs = $this->read("SELECT as_of_date FROM " . DB_PREFIX . "treasury_reconciliation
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
        $table = $ledger_type === 'park' ? 'park' : 'kingdom';
        $rs = $this->read("SELECT name FROM " . DB_PREFIX . "$table WHERE {$table}_id = " . (int)$ledger_id . " LIMIT 1");
        return ($rs && $rs->Next()) ? (string)$rs->name : '';
    }

    /** Dues that GetAttention leaves out: recorded, or starting, before the opening balance. */
    private function beforeOpening(array $dues, $opening): bool
    {
        return substr((string)$dues['created_on'], 0, 10) < $opening || substr((string)$dues['dues_from'], 0, 10) < $opening;
    }

    /** Lock rows for this transaction, in id order. $table and $pk are code constants. */
    private function lockRows($table, $pk, array $ids): void
    {
        $ids = array_filter(array_map('intval', $ids), fn ($id) => $id > 0);
        if ($ids) {
            $this->read("SELECT $pk FROM " . DB_PREFIX . "$table WHERE $pk IN (" . implode(',', $ids) . ") ORDER BY $pk FOR UPDATE");
        }
    }

    /** One ork_dues row, or null. $lock (inside a transaction) = FOR UPDATE. */
    private function duesRow($dues_id, $lock = false): ?array
    {
        $rs = $this->read("SELECT * FROM " . DB_PREFIX . "dues WHERE dues_id = " . (int)$dues_id . " LIMIT 1"
            . ($lock ? ' FOR UPDATE' : ''));
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /** The link row for a dues record, or null. $lock (inside a transaction) = FOR UPDATE. */
    private function linkFor($dues_id, $lock = false): ?array
    {
        $rs = $this->read("SELECT * FROM " . DB_PREFIX . "dues_payment WHERE dues_id = " . (int)$dues_id . " LIMIT 1"
            . ($lock ? ' FOR UPDATE' : ''));
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /** A Treasury entry of any ledger (voided ones included), or null. */
    private function entryRow($entry_id, $lock = false): ?array
    {
        return $this->readRowFrom('treasury_entry', $entry_id, $lock);
    }

    /* ---- Dues Share ---- */

    /**
     * SQL for one payment's share, wherever it is read. $link is the ork_dues_payment alias and $amount the
     * entry's amount; both are code constants. A NULL rate is a payment from before rates were stored.
     */
    public static function share_sql(string $link, string $amount): string
    {
        return "CASE WHEN $link.share_percent IS NULL THEN LEAST($link.kingdom_share, $amount)
			ELSE ROUND($amount * $link.share_percent / 100, 2) END";
    }

    /** share_sql() for one payment being saved, in whole numbers so it rounds as the database does. */
    private function shareOf($amount, float $percent): float
    {
        return intdiv((int)round($amount * 100) * (int)round($percent * 100) + 5000, 10000) / 100;
    }

    /**
     * The percentage of a payment into this park that its kingdom is owed now: 0 when the share is off.
     * A park with no level, or one its kingdom no longer has, uses the default. Sets readFailed when it
     * can't tell.
     */
    private function parkRate($park_id): float
    {
        $p = DB_PREFIX;
        $rs = $this->read("SELECT s.enabled, s.percent, s.level_percents, t.parktitle_id AS level_id
			FROM {$p}park k
			LEFT JOIN {$p}dues_share s ON s.kingdom_id = k.kingdom_id
			LEFT JOIN {$p}parktitle t ON t.parktitle_id = k.parktitle_id AND t.kingdom_id = k.kingdom_id
			WHERE k.park_id = " . (int)$park_id . " LIMIT 1");
        if (!$rs || !$rs->Next()) {
            $this->readFailed = true;
            return 0.0;
        }
        if ((int)$rs->enabled !== 1) {
            return 0.0;
        }
        $default = (float)$rs->percent;
        $level = (int)$rs->level_id;
        $levels = $this->levelPercents($rs->level_percents);
        return $level > 0 && isset($levels[$level]) ? (float)$levels[$level] : $default;
    }

    /** The stored [parktitle_id => percent]. Text that isn't that is a failed read, not "no overrides". */
    private function levelPercents($json): array
    {
        if ($json === null) {
            return array();
        }
        $levels = json_decode((string)$json, true);
        if (!is_array($levels)) {
            $this->readFailed = true;
            return array();
        }
        return $levels;
    }

    /** A kingdom's park levels, [parktitle_id => title]. */
    private function parkLevels($kingdom_id): array
    {
        $rs = $this->read("SELECT parktitle_id, title FROM " . DB_PREFIX . "parktitle
			WHERE kingdom_id = " . (int)$kingdom_id . " ORDER BY class DESC, parktitle_id");
        $levels = array();
        while ($rs && $rs->Next()) {
            $levels[(int)$rs->parktitle_id] = (string)$rs->title;
        }
        return $levels;
    }

    /** 0 to 100 with at most 2 decimals, or null. */
    private function percentage(string $value): ?float
    {
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $value) || (float)$value > 100) {
            return null;
        }
        return (float)$value;
    }

    /** Write the one settings row and check that it took. */
    private function storeShare($uid, $kingdom_id, $enabled, $percent, $levels)
    {
        global $DB;
        $set = array('enabled' => $enabled ? 1 : 0, 'percent' => $percent, 'level_percents' => $levels,
            'updated_by' => (int)$uid, 'updated_at' => date('Y-m-d H:i:s'));
        $DB->Clear();
        foreach ($set as $k => $v) {
            $DB->$k = $v;
        }
        $columns = implode(', ', array_keys($set));
        $update = implode(', ', array_map(fn ($k) => "$k = VALUES($k)", array_keys($set)));
        $ok = $DB->ExecuteChecked("INSERT INTO " . DB_PREFIX . "dues_share (kingdom_id, $columns)
			VALUES (" . (int)$kingdom_id . ", :" . implode(', :', array_keys($set)) . ")
			ON DUPLICATE KEY UPDATE $update");
        $rs = $this->read("SELECT * FROM " . DB_PREFIX . "dues_share WHERE kingdom_id = " . (int)$kingdom_id . " LIMIT 1");
        if (!$ok || !$rs || !$rs->Next() || !$this->rowMatches($rs->CurrentFieldSet(), $set)) {
            return ProcessingError(self::SHARE_NOT_SAVED);
        }
        return Success(array('KingdomId' => (int)$kingdom_id));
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
