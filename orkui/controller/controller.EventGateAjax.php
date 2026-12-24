<?php

/**
 * Gate Mode's calls. Every route is EventGateAjax/{action}/{eventId}/{detailId}, by POST,
 * and answers {status: 0, …the domain's own keys} or {status, error}. EventGate checks
 * who may do it.
 */
class Controller_EventGateAjax extends Controller
{
    public function state($p = null)
    {
        $this->answer('GetState', $p, ['Version' => (string)($_POST['Version'] ?? '')]);
    }

    public function card($p = null)
    {
        $this->answer('GetCard', $p, ['MundaneId' => (int)($_POST['MundaneId'] ?? 0)]);
    }

    public function search($p = null)
    {
        $this->answer('SearchPlayers', $p, ['Query' => (string)($_POST['Query'] ?? '')]);
    }

    public function checkin($p = null)
    {
        $this->answer('CheckIn', $p, [
            'MundaneId' => (int)($_POST['MundaneId'] ?? 0),
            'ClassId' => (int)($_POST['ClassId'] ?? 0),
            'Credits' => $_POST['Credits'] ?? 1,
            'ConfirmBanned' => !empty($_POST['ConfirmBanned']),
        ]);
    }

    public function undo_checkin($p = null)
    {
        $this->answer('UndoCheckIn', $p, ['AttendanceId' => (int)($_POST['AttendanceId'] ?? 0)]);
    }

    public function pay($p = null)
    {
        $this->answer('AddPayment', $p, [
            'MundaneId' => (int)($_POST['MundaneId'] ?? 0),
            'Tickets' => json_decode((string)($_POST['Tickets'] ?? ''), true),
            'Method' => (string)($_POST['Method'] ?? ''),
            'Note' => (string)($_POST['Note'] ?? ''),
            'RequestToken' => (string)($_POST['RequestToken'] ?? ''),
        ]);
    }

    public function void_payment($p = null)
    {
        $this->answer('VoidPayment', $p, [
            'PaymentIds' => explode(',', (string)($_POST['PaymentIds'] ?? '')),
            'Restore' => !empty($_POST['Restore']),
        ]);
    }

    public function newcomer($p = null)
    {
        $this->answer('CreateNewcomerLink', $p, ['ParkId' => (int)($_POST['ParkId'] ?? 0)]);
    }

    private function answer(string $method, $p, array $request): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'POST required']);
            exit;
        }
        $parts = explode('/', $p ?? '');
        $this->load_model('EventGate');
        $this->load_model('EventPlanning');
        $r = $this->EventGate->call(
            $method,
            (string)($this->session->token ?? ''),
            (int)($parts[0] ?? 0),
            (int)($parts[1] ?? 0),
            $request
        );
        $this->EventPlanning->emit_json($r);
        unset($r['Status']);
        echo json_encode(['status' => 0] + $r);
        exit;
    }
}
