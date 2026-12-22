<?php

require_once __DIR__ . '/verified_writes.php';

/**
 * What parks owe their kingdom, and the kingdom confirming the payments it received. Owed is computed from
 * the ledgers each time; ork_treasury_transfer only links a park's payment to the kingdom's receipt.
 * Treasury writes the entries. Methods take $token first, so the JSON gateway can't reach them.
 */
class TreasuryTransfer extends Ork3
{
    use VerifiedWrites;

    private const NOT_CONFIRMED = 'The payment could not be confirmed. Nothing was recorded.';
    private const NOT_READ = 'What is owed could not be read. Please try again.';
    private const NOT_FOUND = 'That payment was not found.';

    private $transfer;

    public function __construct()
    {
        parent::__construct();
        $this->transfer = new yapo($this->db, DB_PREFIX . 'treasury_transfer');
    }

    /** What one park owes its kingdom, and the payments it has sent. */
    public function GetParkOwed($token, $park_id)
    {
        $park_id = (int)$park_id;
        if (!$this->officer($token, AUTH_PARK, $park_id)) {
            return NoAuthorization();
        }
        // The kingdom and its dues settings, as the Record dues dialog reads them.
        $context = Ork3::$Lib->duespayment->GetLedgerContext($token, 'park', $park_id);
        if ($context['Status'] != 0) {
            return $context;
        }
        $context = $context['Detail'];
        $kingdom = $this->kingdom($context['KingdomId']);
        $owed = array('Share' => 0.0, 'Sent' => 0.0, 'Owed' => 0.0);
        $payments = array();
        if ($context['InUse']) {
            $parks = $this->owedByPark("k.park_id = $park_id");
            // A park with an opening balance always has a row, so none means the query failed.
            if (!$parks) {
                return ProcessingError(self::NOT_READ);
            }
            $owed = array_intersect_key($parks[0], $owed);
            $payments = $this->payments("e.owner_id = $park_id");
        }
        return $this->ifRead(Success(array(
            'InUse'        => $context['InUse'],
            'KingdomId'    => $context['KingdomId'],
            'KingdomName'  => $kingdom['Name'],
            'KingdomInUse' => $kingdom['InUse'],
            'SharePercent' => $context['SharePercent'],
            'ShareEnabled' => $kingdom['ShareEnabled'],
            'Period'       => $context['Period'],
            'PeriodType'   => $context['PeriodType'],
        ) + $owed + array('Payments' => $payments)), self::NOT_READ);
    }

    /** What each of a kingdom's parks owes it, and the payments they have sent. */
    public function GetKingdomOwed($token, $kingdom_id)
    {
        $kingdom_id = (int)$kingdom_id;
        if (!$this->officer($token, AUTH_KINGDOM, $kingdom_id)) {
            return NoAuthorization();
        }
        $kingdom = $this->kingdom($kingdom_id);
        return $this->ifRead(Success(array(
            'InUse'    => $kingdom['InUse'],
            'ShareEnabled' => $kingdom['ShareEnabled'],
            'Parks'    => $this->owedByPark("k.kingdom_id = $kingdom_id"),
            'Payments' => $this->payments("k.kingdom_id = $kingdom_id"),
        )), self::NOT_READ);
    }

    /**
     * Record a park's payment as money the kingdom received.
     * $data: EntryId (the park's), Amount, ReceivedOn (from the park's payment date to today), Method,
     * ReferenceNo.
     * Detail: EntryId (the kingdom's), Difference (received less sent).
     */
    public function ConfirmReceipt($token, $kingdom_id, $data)
    {
        $kingdom_id = (int)$kingdom_id;
        $uid = $this->officer($token, AUTH_KINGDOM, $kingdom_id);
        if (!$uid) {
            return NoAuthorization();
        }
        $opening = Ork3::$Lib->treasury->HasOpeningBalance($token, 'kingdom', $kingdom_id);
        if ($opening['Status'] != 0) {
            return $opening;
        }
        if (!$opening['Detail']['HasOpening']) {
            return InvalidParameter('Set your opening balance before confirming payments.');
        }
        $opening = substr($opening['Detail']['OpeningDate'], 0, 10);
        $amount = $this->text($data, 'Amount');
        // SaveEntry refuses zero; anything that isn't a number is passed on as that.
        $amount = is_numeric($amount) ? round((float)$amount, 2) : 0.0;

        $received = $this->text($data, 'ReceivedOn');

        $this->beginTx();
        // Locking reads first: the park entry serialises two officers confirming the same payment.
        $payment = $this->readRowFrom('treasury_entry', (int)$this->text($data, 'EntryId'), true);
        if (!$payment || $payment['deleted_at'] !== null || $payment['owner_type'] !== 'park'
            || $payment['direction'] !== 'debit' || $payment['category'] !== 'kingdom_dues') {
            return $this->abortTx(self::NOT_FOUND);
        }
        $rs = $this->read("SELECT * FROM " . DB_PREFIX . "treasury_transfer WHERE park_entry_id = "
            . (int)$payment['id'] . " LIMIT 1 FOR UPDATE");
        $transfer = ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
        $receipt = $transfer ? $this->readRowFrom('treasury_entry', $transfer['kingdom_entry_id'], true) : null;

        // A payment from before the park's opening balance is not part of what it owes, so it isn't listed.
        $rs = $this->read("SELECT k.name FROM " . DB_PREFIX . "park k
			JOIN " . DB_PREFIX . "treasury_reconciliation o ON o.owner_type = 'park' AND o.owner_id = k.park_id
				AND o.is_opening = 1 AND o.deleted_at IS NULL
			JOIN " . DB_PREFIX . "treasury_entry e ON e.id = " . (int)$payment['id'] . " AND e.entry_date >= o.as_of_date
			WHERE k.park_id = " . (int)$payment['owner_id'] . " AND k.kingdom_id = $kingdom_id LIMIT 1");
        if ($this->readFailed) {
            return $this->failTx(self::NOT_CONFIRMED);
        }
        if (!$rs || !$rs->Next()) {
            return $this->abortTx(self::NOT_FOUND);
        }
        $park = (string)$rs->name;
        if ($receipt && $receipt['deleted_at'] === null) {
            return $this->abortTx('This payment was already confirmed.');
        }
        // Treasury refuses what isn't a date or is before the kingdom's opening balance.
        $sent = substr((string)$payment['entry_date'], 0, 10);
        if ($received > date('Y-m-d') || ($received >= $opening && $received < $sent)) {
            return $this->abortTx('Enter the date you received it, from ' . date('M j, Y', strtotime($sent)) . ' to today.');
        }

        $entry = array(
            'owner_type' => 'kingdom', 'owner_id' => $kingdom_id, 'entry_date' => $received,
            'direction' => 'credit', 'amount' => $amount, 'category' => 'park_dues',
            'payment_method' => $this->text($data, 'Method'), 'description' => "Dues from $park",
            'counterparty' => $park, 'reference_no' => $this->text($data, 'ReferenceNo'),
        );
        // A voided receipt is used again, unless it can never be restored here: it is from before the
        // opening balance, or it belongs to the kingdom the park was in before.
        if ($receipt && $receipt['owner_type'] === 'kingdom' && (int)$receipt['owner_id'] === $kingdom_id
            && substr((string)$receipt['entry_date'], 0, 10) >= $opening) {
            $restored = Ork3::$Lib->treasury->RestoreEntry($token, 'kingdom', $kingdom_id, (int)$receipt['id']);
            if ($restored['Status'] != 0) {
                return $this->refusedBy($restored);
            }
            $current = Ork3::$Lib->treasury->GetEntry($token, 'kingdom', $kingdom_id, (int)$receipt['id']);
            if ($current['Status'] != 0) {
                return $this->refusedBy($current);
            }
            $entry += array('id' => (int)$receipt['id'], 'expected_version' => $current['Detail']['version']);
        }
        $saved = Ork3::$Lib->treasury->SaveEntry($token, $entry);
        if ($saved['Status'] != 0) {
            return $this->refusedBy($saved);
        }
        $entry_id = (int)$saved['Detail']['Id'];

        $now = date('Y-m-d H:i:s');
        if (!$transfer) {
            $linked = $this->insertRow($this->transfer, 'treasury_transfer', array(
                'park_entry_id' => (int)$payment['id'], 'kingdom_entry_id' => $entry_id,
                'created_by' => $uid, 'created_at' => $now,
            ));
        } else {
            $linked = (int)$transfer['kingdom_entry_id'] === $entry_id || $this->updateRow(
                'treasury_transfer',
                $transfer['id'],
                array('kingdom_entry_id' => $entry_id, 'updated_at' => $now)
            );
        }
        if (!$linked || !$this->commitTx()) {
            return $this->failTx(self::NOT_CONFIRMED);
        }
        return Success(array('EntryId' => $entry_id, 'Difference' => round($amount - (float)$payment['amount'], 2)));
    }

    /** Share, Sent and Owed for each park in $scope that uses Treasury, counted from its opening date.
     *  $scope is built from (int) ids only. */
    private function owedByPark($scope): array
    {
        $p = DB_PREFIX;
        $share = DuesPayment::share_sql('p', 'e.amount');
        $rs = $this->read("SELECT k.park_id, k.name,
			(SELECT COALESCE(SUM($share), 0) FROM {$p}dues_payment p
				JOIN {$p}treasury_entry e ON e.id = p.entry_id
				LEFT JOIN {$p}treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
				WHERE e.owner_type = 'park' AND e.owner_id = k.park_id AND e.deleted_at IS NULL AND r.id IS NULL
				AND e.entry_date >= o.as_of_date) AS share,
			(SELECT COALESCE(SUM(e.amount), 0) FROM {$p}treasury_entry e
				WHERE e.owner_type = 'park' AND e.owner_id = k.park_id AND e.deleted_at IS NULL
				AND e.direction = 'debit' AND e.category = 'kingdom_dues' AND e.entry_date >= o.as_of_date) AS sent
			FROM {$p}park k JOIN {$p}treasury_reconciliation o ON o.owner_type = 'park' AND o.owner_id = k.park_id
				AND o.is_opening = 1 AND o.deleted_at IS NULL
			WHERE $scope ORDER BY k.name");
        $parks = array();
        while ($rs && $rs->Next()) {
            $parks[] = array(
                'ParkId' => (int)$rs->park_id,
                'Name'   => (string)$rs->name,
                'Share'  => round((float)$rs->share, 2),
                'Sent'   => round((float)$rs->sent, 2),
                'Owed'   => round((float)$rs->share - (float)$rs->sent, 2),
            );
        }
        return $parks;
    }

    /** Parks' payments to the kingdom, newest first. Waiting until a live kingdom entry is linked.
     *  $scope is built from (int) ids only. */
    private function payments($scope): array
    {
        $p = DB_PREFIX;
        $rs = $this->read("SELECT e.id AS entry_id, e.owner_id AS park_id, k.name AS park_name, e.entry_date,
			e.amount, e.payment_method, e.reference_no,
			ke.id AS kingdom_entry_id, ke.amount AS received_amount, ke.entry_date AS received_on
			FROM {$p}treasury_entry e JOIN {$p}park k ON k.park_id = e.owner_id
			JOIN {$p}treasury_reconciliation o ON o.owner_type = 'park' AND o.owner_id = e.owner_id
				AND o.is_opening = 1 AND o.deleted_at IS NULL
			LEFT JOIN {$p}treasury_transfer t ON t.park_entry_id = e.id
			LEFT JOIN {$p}treasury_entry ke ON ke.id = t.kingdom_entry_id AND ke.deleted_at IS NULL
			WHERE e.owner_type = 'park' AND $scope AND e.deleted_at IS NULL AND e.direction = 'debit'
			AND e.category = 'kingdom_dues' AND e.entry_date >= o.as_of_date
			ORDER BY e.entry_date DESC, e.id DESC");
        $payments = array();
        while ($rs && $rs->Next()) {
            $received = (int)$rs->kingdom_entry_id > 0;
            $payments[] = array(
                'EntryId'        => (int)$rs->entry_id,
                'ParkId'         => (int)$rs->park_id,
                'ParkName'       => (string)$rs->park_name,
                'Date'           => (string)$rs->entry_date,
                'Amount'         => (float)$rs->amount,
                'Method'         => (string)$rs->payment_method,
                'MethodLabel'    => Treasury::$METHODS[$rs->payment_method] ?? (string)$rs->payment_method,
                'ReferenceNo'    => (string)$rs->reference_no,
                'State'          => $received ? 'received' : 'waiting',
                'ReceivedAmount' => $received ? (float)$rs->received_amount : null,
                'ReceivedOn'     => $received ? (string)$rs->received_on : '',
            );
        }
        return $payments;
    }

    /** A kingdom's (or principality's) name, whether it has an opening balance, and whether its Dues Share
     *  is on. */
    private function kingdom($kingdom_id): array
    {
        $p = DB_PREFIX;
        $rs = $this->read("SELECT k.name, (SELECT COUNT(*) FROM {$p}treasury_reconciliation o
				WHERE o.owner_type = 'kingdom' AND o.owner_id = k.kingdom_id AND o.is_opening = 1
				AND o.deleted_at IS NULL) AS openings,
				(SELECT s.enabled FROM {$p}dues_share s WHERE s.kingdom_id = k.kingdom_id) AS share_on
			FROM {$p}kingdom k WHERE k.kingdom_id = " . (int)$kingdom_id . " LIMIT 1");
        $found = $rs && $rs->Next();
        return array('Name' => $found ? (string)$rs->name : '', 'InUse' => $found && (int)$rs->openings > 0,
            'ShareEnabled' => $found && (int)$rs->share_on === 1);
    }

    /** The logged-in user's id when they have EDIT on this org, or 0. Every public method starts here. */
    private function officer($token, $auth_type, $id): int
    {
        $this->readFailed = false;
        $uid = (int)Ork3::$Lib->authorization->IsAuthorized($token);
        return $uid > 0 && $id > 0 && Ork3::$Lib->authorization->HasAuthority($uid, $auth_type, $id, AUTH_EDIT)
            ? $uid : 0;
    }

    /** Roll back and hand on what Treasury said when it refused a write inside the transaction. */
    private function refusedBy(array $response): array
    {
        $this->rollbackTx();
        return $response;
    }

    /** $from[$key] as a string; '' when it is missing or not a single value. */
    private function text($from, $key): string
    {
        $value = is_array($from) ? ($from[$key] ?? '') : '';
        return is_scalar($value) ? (string)$value : '';
    }
}
