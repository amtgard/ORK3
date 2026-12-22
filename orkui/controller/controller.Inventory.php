<?php

class Controller_Inventory extends Controller
{
    /** The register works on the whole filtered set (grouping, subtotals, counting), up to this many lines. */
    private const REGISTER_ROWS = 5000;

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
            header('Location: ' . UIR . 'Login/login/Inventory/' . $owner_type . '/' . $owner_id);
            exit;
        }

        $this->template = '../revised-frontend/Inventory_index.tpl';
        $this->load_model('Inventory');
        $tok = $this->session->token;

        $this->data['owner_type']      = $owner_type;
        $this->data['owner_id']        = $owner_id;
        $this->data['categories']      = Inventory::$CATEGORIES;
        $this->data['removal_reasons'] = Inventory::$REMOVAL_REASONS;
        $this->data['conditions']      = Inventory::$CONDITIONS;
        $this->data['treasury_income_categories'] = Treasury::categoriesFor($owner_type)['income'];
        $this->data['treasury_methods'] = Treasury::$METHODS;

        $nameRes = $this->Inventory->get_owner_name($tok, $owner_type, $owner_id);
        $this->data['org_name']   = ($nameRes['Status'] ?? 4) === 0 ? $nameRes['Detail']['Name'] : '';
        $this->data['kingdom_id'] = ($nameRes['Status'] ?? 4) === 0 ? (int)$nameRes['Detail']['KingdomId'] : 0;
        // default.theme prints this into <title> unescaped; verbatim skips its ucwords().
        $this->data['page_title'] = htmlspecialchars('Inventory' . ($this->data['org_name'] !== '' ? ' · ' . $this->data['org_name'] : ''), ENT_QUOTES, 'UTF-8');
        $this->data['page_title_verbatim'] = true;

        $sum = $this->Inventory->get_summary($tok, $owner_type, $owner_id, []);
        // null = could not be loaded; the page then retries and shows an error instead of zeros.
        $this->data['summary'] = ($sum['Status'] ?? 4) === 0 ? $sum['Detail'] : null;

        $items = $this->Inventory->get_items($tok, $owner_type, $owner_id, ['page' => 1, 'per' => self::REGISTER_ROWS, 'status' => 'active']);
        $this->data['items'] = ($items['Status'] ?? 4) === 0 ? $items['Detail'] : null;
        $this->data['register_rows'] = self::REGISTER_ROWS;
    }
}
