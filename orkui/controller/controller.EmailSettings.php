<?php

/**
 * Where a kingdom's officers choose which emails the ORK sends to their own
 * players. For those who can manage the kingdom, as with Roles & Permissions.
 */
class Controller_EmailSettings extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        header('X-Robots-Tag: noindex, nofollow');
        $this->load_model('EmailConsole');
        $this->data['page_title'] = 'Email Settings';
    }

    public function index($duh = null)
    {
        $kingdomId = (int) ($this->session->kingdom_id ?? 0);
        header('Location: ' . UIR . ($kingdomId > 0 ? 'EmailSettings/kingdom/' . $kingdomId : ''));
        exit;
    }

    public function kingdom($id = null)
    {
        $uid = (int) ($this->session->user_id ?? 0);
        $kingdomId = (int) $id;
        $name = $this->manages($uid, $kingdomId);
        if ($name === '') {
            header('Location: ' . UIR . ($uid <= 0 ? 'Login' : ($kingdomId > 0 ? 'Kingdom/profile/' . $kingdomId : '')));
            exit;
        }
        $this->data['KingdomId'] = $kingdomId;
        $this->data['KingdomName'] = $name;
        $this->data['Emails'] = $this->EmailConsole->kingdom_emails($kingdomId);
        $this->data['Changes'] = $this->EmailConsole->kingdom_changes($kingdomId);
        $this->template = '../revised-frontend/EmailSettings_kingdom.tpl';
    }

    /** POST Type and On=0|1. Type * is all of them, or with Unreviewed=1 those not reviewed. */
    public function turn($id = null)
    {
        header('Content-Type: application/json');
        // Cross-site forms cannot set this header.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            $this->reply(1, 'Bad request');
        }
        $this->load_model('AccountRecovery');
        $uid = $this->AccountRecovery->session_uid((string) ($this->session->token ?? ''));
        if ($uid <= 0 || $uid !== (int) ($this->session->user_id ?? 0)) {
            $this->reply(5, 'Please sign in again.');
        }
        if ($this->manages($uid, (int) $id) === '') {
            $this->reply(5, 'Only those who can manage this kingdom can do this.');
        }
        $type = is_string($_POST['Type'] ?? null) ? $_POST['Type'] : '';
        $on = ($_POST['On'] ?? '') === '1';
        $ok = $type === '*'
            ? $this->EmailConsole->turn_all_for_kingdom((int) $id, $on, $uid, ($_POST['Unreviewed'] ?? '') === '1')
            : $this->EmailConsole->turn_for_kingdom((int) $id, $type, $on, $uid);
        $this->reply($ok ? 0 : 1, $ok ? '' : 'That could not be saved. Try again.');
    }

    /** The kingdom's name when this person can manage it, otherwise ''. */
    private function manages(int $uid, int $kingdomId): string
    {
        if ($uid <= 0 || $kingdomId <= 0 || !$this->Authorization->has_authority($uid, AUTH_KINGDOM, $kingdomId, AUTH_CREATE)) {
            return '';
        }
        $this->load_model('Kingdom');

        return (string) ($this->Kingdom->get_kingdom_info($kingdomId)['KingdomInfo']['KingdomName'] ?? '');
    }

    private function reply(int $status, string $error): never
    {
        echo json_encode(['status' => $status] + ($error === '' ? [] : ['error' => $error]));
        exit;
    }
}
