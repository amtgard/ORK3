<?php

class Controller_Treasury extends Controller
{
    public function kingdom($id = null)
    {
        $this->render('kingdom', (int)preg_replace('/[^0-9]/', '', $id));
    }

    public function park($id = null)
    {
        $this->render('park', (int)preg_replace('/[^0-9]/', '', $id));
    }

    private function render($owner_type, $owner_id)
    {
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $authType = $owner_type === 'park' ? AUTH_PARK : AUTH_KINGDOM;
        if (!valid_id($owner_id)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->load_model('Authorization');
        if (!$uid || !$this->Authorization->has_authority($uid, $authType, $owner_id, AUTH_EDIT)) {
            header('Location: ' . UIR . 'Login/login/Treasury/' . $owner_type . '/' . $owner_id);
            exit;
        }

        $this->template = '../revised-frontend/Treasury_index.tpl';
        $this->load_model('Treasury');
        $tok = $this->session->token;

        $this->data['owner_type'] = $owner_type;
        $this->data['owner_id']   = $owner_id;
        $this->data['categories'] = Treasury::categoriesFor($owner_type);
        $this->data['methods']    = Treasury::$METHODS;
        $nameRes = $this->Treasury->get_owner_name($tok, $owner_type, $owner_id);
        $this->data['org_name']   = ($nameRes['Status'] ?? 4) === 0 ? $nameRes['Detail']['Name'] : '';
        $this->data['kingdom_id'] = ($nameRes['Status'] ?? 4) === 0 ? (int)$nameRes['Detail']['KingdomId'] : 0;
        // default.theme prints this into <title> unescaped; verbatim skips its ucwords().
        $this->data['page_title'] = htmlspecialchars('Treasury' . ($this->data['org_name'] !== '' ? ' · ' . $this->data['org_name'] : ''), ENT_QUOTES, 'UTF-8');
        $this->data['page_title_verbatim'] = true;

        $hasOpen = $this->Treasury->has_opening($tok, $owner_type, $owner_id);
        $this->data['has_opening'] = ($hasOpen['Status'] ?? 4) === 0 ? (bool)$hasOpen['Detail']['HasOpening'] : false;
        $this->data['opening_date'] = ($hasOpen['Status'] ?? 4) === 0 ? (string)($hasOpen['Detail']['OpeningDate'] ?? '') : '';

        // Every row: the page's DataTable sorts and pages in the browser. null (not an empty ledger)
        // when the read fails, so the page can say so.
        $led = $this->Treasury->get_ledger($tok, $owner_type, $owner_id, ['page' => 1, 'per' => 100000]);
        $this->data['ledger'] = ($led['Status'] ?? 4) === 0 ? $led['Detail'] : null;

        $rec = $this->Treasury->get_reconciliations($tok, $owner_type, $owner_id);
        $this->data['reconciliations'] = ($rec['Status'] ?? 4) === 0 ? $rec['Detail']['Rows'] : null;
    }
}
