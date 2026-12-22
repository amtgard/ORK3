<?php

class Controller_TreasuryAjax extends Controller
{
    public function handle($p = null)
    {
        header('Content-Type: application/json');
        $parts      = explode('/', $p ?? '');
        $owner_type = ($parts[0] ?? '') === 'park' ? 'park' : 'kingdom';
        $owner_id   = (int)preg_replace('/[^0-9]/', '', $parts[1] ?? '');
        $action     = $parts[2] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (!valid_id($owner_id)) {
            echo json_encode(['status' => 4, 'error' => 'Invalid org']);
            exit;
        }

        $this->load_model('Treasury');
        $tok = $this->session->token;

        switch ($action) {
            case 'ledger':
                $filters = $this->ledgerFilters() + ['page' => $_GET['page'] ?? 1, 'per' => $_GET['per'] ?? 25];
                return $this->out($this->Treasury->get_ledger($tok, $owner_type, $owner_id, $filters));
            case 'balanceasof':
                return $this->out($this->Treasury->get_balance_as_of($tok, $owner_type, $owner_id, $_GET['date'] ?? null));
            case 'summary':
                return $this->out($this->Treasury->get_summary($tok, $owner_type, $owner_id, $_GET['from'] ?? null, $_GET['to'] ?? null));
            case 'series':
                return $this->out($this->Treasury->get_series($tok, $owner_type, $owner_id));
            case 'reconciliations':
                return $this->out($this->Treasury->get_reconciliations($tok, $owner_type, $owner_id));
            case 'rev':
                return $this->out($this->Treasury->get_revision($tok, $owner_type, $owner_id));
            case 'getentry':
                return $this->out($this->Treasury->get_entry($tok, $owner_type, $owner_id, (int)($_GET['id'] ?? 0)));
            case 'addentry':
            case 'editentry':
                $data = $this->entryData($owner_type, $owner_id);
                if ($action === 'editentry') {
                    $data['id'] = (int)($_POST['id'] ?? 0);
                    // What the edit form loaded; the lib rejects the save if the entry changed since.
                    $data['expected_version'] = $_POST['expected_version'] ?? '';
                }
                return $this->out($this->Treasury->save_entry($tok, $data));
            case 'deleteentry':
                return $this->out($this->Treasury->delete_entry($tok, $owner_type, $owner_id, (int)($_POST['id'] ?? 0)));
            case 'restoreentry':
                return $this->out($this->Treasury->restore_entry($tok, $owner_type, $owner_id, (int)($_POST['id'] ?? 0)));
            case 'history':
                return $this->out($this->Treasury->get_entry_history($tok, $owner_type, $owner_id, (int)($_GET['id'] ?? 0)));
            case 'statement':
                return $this->out($this->Treasury->get_statement($tok, $owner_type, $owner_id, $_GET['from'] ?? null, $_GET['to'] ?? null));
            case 'addreconciliation':
                return $this->out($this->Treasury->save_reconciliation($tok, $this->balanceData($owner_type, $owner_id)
                    + ['set_opening' => (string)($_POST['set_opening'] ?? '') === '1']));
            case 'editopening':
                return $this->out($this->Treasury->edit_opening_balance($tok, $this->balanceData($owner_type, $owner_id)
                    + ['expected_id' => (int)($_POST['expected_id'] ?? 0)]));
            case 'export':
                return $this->exportCsv($tok, $owner_type, $owner_id);
            default:
                echo json_encode(['status' => 4, 'error' => 'Unknown action']);
                exit;
        }
    }

    /** The display filters shared by the ledger and its CSV export, so the two always match. */
    private function ledgerFilters()
    {
        return [
            'from' => $_GET['from'] ?? null, 'to' => $_GET['to'] ?? null,
            'category' => $_GET['category'] ?? null, 'direction' => $_GET['direction'] ?? null,
            'q' => is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
            'include_deleted' => (string)($_GET['include_deleted'] ?? '') === '1',
        ];
    }

    private function entryData($owner_type, $owner_id)
    {
        return [
            'owner_type' => $owner_type, 'owner_id' => $owner_id,
            'entry_date' => $_POST['entry_date'] ?? '', 'direction' => $_POST['direction'] ?? 'credit',
            'amount' => $_POST['amount'] ?? 0, 'category' => $_POST['category'] ?? '',
            'payment_method' => $_POST['payment_method'] ?? '', 'description' => $_POST['description'] ?? '',
            'counterparty' => $_POST['counterparty'] ?? '', 'reference_no' => $_POST['reference_no'] ?? '',
            'counterparty_player_id' => $_POST['counterparty_player_id'] ?? 0,
        ];
    }

    private function balanceData($owner_type, $owner_id)
    {
        return [
            'owner_type' => $owner_type, 'owner_id' => $owner_id,
            'as_of_date' => $_POST['as_of_date'] ?? '', 'actual_balance' => $_POST['actual_balance'] ?? '',
            'explanation' => $_POST['explanation'] ?? '',
            // The ConfirmKey the lib answered with when moving the opening changes which entries count.
            'confirm' => $_POST['confirm'] ?? '',
        ];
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

    private function exportCsv($tok, $owner_type, $owner_id)
    {
        $res = $this->Treasury->get_ledger($tok, $owner_type, $owner_id, $this->ledgerFilters() + ['per' => 100000, 'page' => 1]);
        if (($res['Status'] ?? 4) !== 0) {
            $why = is_string($res['Detail'] ?? null) && $res['Detail'] !== '' ? $res['Detail'] : 'Denied';
            echo json_encode(['status' => $res['Status'] ?? 4, 'error' => $why]);
            exit;
        }
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="treasury_' . $owner_type . '_' . $owner_id . '.csv"');
        $rows = array_reverse($res['Detail']['Rows']); // chronological for export
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Direction', 'Amount', 'Category', 'Payment Method', 'Description', 'Counterparty', 'Reference', 'Running Balance', 'Status']);
        foreach ($rows as $r) {
            $row = $this->csv_safe_row([$r['Date'], $r['DirectionLabel'], number_format($r['Amount'], 2, '.', ''),
                $r['CategoryLabel'], $r['PaymentMethodLabel'], $r['Description'], $r['Counterparty'], $r['ReferenceNo']]);
            // Added after the sanitiser: a negative balance is a number, not a formula.
            $row[] = $r['Voided'] ? '' : number_format($r['RunningBalance'], 2, '.', '');
            $row[] = $r['Voided'] ? 'Voided' : 'Active';
            fputcsv($out, $row);
        }
        fclose($out);
        exit;
    }
}
