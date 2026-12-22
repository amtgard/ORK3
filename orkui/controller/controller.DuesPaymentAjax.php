<?php

/**
 * Dues with their money. player/{mundaneId}/... is the player profile; handle/{type}/{id}/... is Treasury.
 * Answers {status, error, detail} like TreasuryAjax.
 */
class Controller_DuesPaymentAjax extends Controller
{
    private const MAX_ROWS = 50;

    /** Post field => library key, for one dues row. */
    private const ROW_FIELDS = [
        'mundane_id' => 'MundaneId', 'dues_from' => 'DuesFrom', 'months' => 'Months',
        'dues_for_life' => 'DuesForLife', 'payment' => 'Payment', 'amount' => 'Amount', 'paid_on' => 'PaidOn',
        'method' => 'Method', 'reference_no' => 'ReferenceNo', 'link_entry_id' => 'LinkEntryId',
    ];

    private const PLAYER_READS = ['context', 'payment'];
    private const PLAYER_WRITES = ['record', 'revoke'];
    private const LEDGER_READS = ['context', 'attention', 'owed', 'share'];
    private const LEDGER_WRITES = ['record', 'book', 'settle', 'keep', 'revoke', 'voidentry', 'restoreentry',
        'confirmreceipt', 'saveshare'];
    /** Actions only a kingdom (or principality) ledger has. */
    private const KINGDOM_ONLY = [
        'confirmreceipt' => 'Only a kingdom can confirm a payment.',
        'share' => 'Only a kingdom has Dues Share settings.',
        'saveshare' => 'Only a kingdom has Dues Share settings.',
    ];

    public function player($p = null)
    {
        $parts      = explode('/', $p ?? '');
        $mundane_id = (int)preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action     = $parts[1] ?? '';
        $this->guard($mundane_id, 'Invalid player', $action, self::PLAYER_READS, self::PLAYER_WRITES);

        $this->load_model('DuesPayment');
        $tok = $this->session->token;

        switch ($action) {
            case 'context':
                return $this->out($this->DuesPayment->get_player_context($tok, $mundane_id));
            case 'payment':
                return $this->out($this->DuesPayment->get_payment($tok, (int)$this->field($_GET, 'dues_id')));
            case 'record':
                $row = $this->row($_POST);
                // The player is the one in the route, whatever the form says.
                $row = ['MundaneId' => $mundane_id] + $row;
                return $this->out($this->DuesPayment->record_dues($tok, $this->recordData(
                    $this->field($_POST, 'ledger_type'),
                    $this->field($_POST, 'ledger_id'),
                    [$row]
                )));
            case 'revoke':
                $payment = $this->DuesPayment->get_payment($tok, (int)$this->field($_POST, 'dues_id'));
                if (($payment['Status'] ?? 4) != 0) {
                    return $this->out($payment);
                }
                if ((int)($payment['Detail']['MundaneId'] ?? 0) !== $mundane_id) {
                    $this->refuse(4, "Those dues aren't this player's.");
                }
                return $this->out($this->DuesPayment->revoke_dues($tok, $this->revokeData()));
        }
    }

    public function handle($p = null)
    {
        $parts  = explode('/', $p ?? '');
        $type   = $parts[0] ?? '';
        // A mistyped ledger type must not fall through to a kingdom with the same id.
        $known  = $type === 'park' || $type === 'kingdom';
        $id     = $known ? (int)preg_replace('/[^0-9]/', '', $parts[1] ?? '') : 0;
        $action = $parts[2] ?? '';
        $this->guard($id, 'Invalid org', $action, self::LEDGER_READS, self::LEDGER_WRITES);
        if (isset(self::KINGDOM_ONLY[$action]) && $type !== 'kingdom') {
            $this->refuse(4, self::KINGDOM_ONLY[$action]);
        }

        $this->load_model('DuesPayment');
        $this->load_model('TreasuryTransfer');
        $tok = $this->session->token;

        switch ($action) {
            case 'context':
                return $this->out($this->DuesPayment->get_ledger_context($tok, $type, $id));
            case 'attention':
                return $this->out($this->DuesPayment->get_attention($tok, $type, $id));
            case 'owed':
                return $this->out($type === 'park'
                    ? $this->TreasuryTransfer->get_park_owed($tok, $id)
                    : $this->TreasuryTransfer->get_kingdom_owed($tok, $id));
            case 'share':
                return $this->out($this->DuesPayment->get_share_settings($tok, $id));
            case 'saveshare':
                return $this->out($this->DuesPayment->save_share_settings($tok, $id, $this->fields([
                    'enabled' => 'Enabled', 'percent' => 'Percent', 'levels' => 'Levels',
                ])));
            case 'record':
                return $this->out($this->DuesPayment->record_dues($tok, $this->recordData($type, $id, $this->rows())));
            case 'book':
                return $this->out($this->DuesPayment->book_dues($tok, $type, $id, $this->fields([
                    'dues_id' => 'DuesId', 'link_entry_id' => 'LinkEntryId', 'amount' => 'Amount',
                    'paid_on' => 'PaidOn', 'method' => 'Method', 'reference_no' => 'ReferenceNo',
                    'confirm' => 'Confirm',
                ])));
            case 'settle':
                $ids = array_values(array_filter(explode(',', $this->field($_POST, 'dues_ids')), 'strlen'));
                return $this->out($this->DuesPayment->settle_without_entry(
                    $tok,
                    $type,
                    $id,
                    $ids,
                    $this->field($_POST, 'reason')
                ));
            case 'keep':
                return $this->out($this->DuesPayment->keep_as_is($tok, $type, $id, (int)$this->field($_POST, 'dues_id')));
            case 'revoke':
                return $this->out($this->DuesPayment->revoke_dues($tok, $this->revokeData()));
            case 'voidentry':
                return $this->out($this->DuesPayment->void_entry(
                    $tok,
                    $type,
                    $id,
                    (int)$this->field($_POST, 'id'),
                    $this->flag($this->field($_POST, 'also_revoke'))
                ));
            case 'restoreentry':
                return $this->out($this->DuesPayment->restore_entry($tok, $type, $id, (int)$this->field($_POST, 'id')));
            case 'confirmreceipt':
                return $this->out($this->TreasuryTransfer->confirm_receipt($tok, $id, $this->fields([
                    'entry_id' => 'EntryId', 'amount' => 'Amount', 'received_on' => 'ReceivedOn',
                    'method' => 'Method', 'reference_no' => 'ReferenceNo',
                ])));
        }
    }

    /** The checks every route makes first; answers and exits when one fails. */
    private function guard($id, $badId, $action, array $reads, array $writes)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            $this->refuse(5, 'Not logged in');
        }
        if (!valid_id($id)) {
            $this->refuse(4, $badId);
        }
        if (!in_array($action, $reads, true) && !in_array($action, $writes, true)) {
            $this->refuse(4, 'Unknown action');
        }
        if (in_array($action, $writes, true) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->refuse(4, 'Use POST');
        }
    }

    private function refuse($status, $error)
    {
        echo json_encode(['status' => $status, 'error' => $error]);
        exit;
    }

    /** $from[$key] as a string; '' when it is missing or not a single value. */
    private function field(array $from, $key): string
    {
        $value = $from[$key] ?? '';
        return is_scalar($value) ? (string)$value : '';
    }

    /** A posted yes/no. The string "false" is not a yes. */
    private function flag($value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    /** Post fields renamed to library keys, every key present. */
    private function fields(array $map): array
    {
        $data = [];
        foreach ($map as $post => $key) {
            $data[$key] = $this->field($_POST, $post);
        }
        return $data;
    }

    private function revokeData(): array
    {
        return $this->fields(['dues_id' => 'DuesId', 'money' => 'Money', 'refund_date' => 'RefundDate',
            'refund_method' => 'RefundMethod']);
    }

    /** The known single-value fields of one row, under their library keys. */
    private function row(array $from): array
    {
        $row = [];
        foreach (self::ROW_FIELDS as $post => $key) {
            if (isset($from[$post]) && is_scalar($from[$post])) {
                $row[$key] = $post === 'dues_for_life' ? (int)$this->flag($from[$post]) : $from[$post];
            }
        }
        return $row;
    }

    /** The dialog's `rows` field: a JSON list of at most 50 rows. */
    private function rows(): array
    {
        $rows = json_decode($this->field($_POST, 'rows'), true);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS
            || count(array_filter($rows, 'is_array')) !== count($rows)) {
            $this->refuse(4, 'Record dues for 1 to ' . self::MAX_ROWS . ' players at a time.');
        }
        return array_map([$this, 'row'], $rows);
    }

    private function recordData($ledger_type, $ledger_id, array $rows): array
    {
        return ['LedgerType' => $ledger_type, 'LedgerId' => $ledger_id]
            + $this->fields(['request_key' => 'RequestKey', 'confirm' => 'Confirm'])
            + ['Rows' => $rows];
    }

    /** Map a lib Service response to UI JSON {status,error,detail}. */
    private function out($res)
    {
        $status = isset($res['Status']) ? (int)$res['Status'] : 4;
        echo json_encode([
            'status' => $status,
            'error'  => $status === 0 ? null : ($res['Error'] ?? 'Error') . (isset($res['Detail']) && is_string($res['Detail']) ? ': ' . $res['Detail'] : ''),
            'detail' => $res['Detail'] ?? null,
        ]);
        exit;
    }
}
