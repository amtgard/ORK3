<?php

/**
 * Where ORK admins see whether email is working and turn each one on or off. The
 * buttons call Controller_EmailDesignerAjax.
 */
class Controller_EmailConsole extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        header('X-Robots-Tag: noindex, nofollow');
        $uid = (int) ($this->session->user_id ?? 0);
        if ($uid <= 0 || !$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . ($uid <= 0 ? 'Login' : ''));
            exit;
        }
        $this->data['page_title'] = 'Email Console';
    }

    public function index($duh = null)
    {
        $this->load_model('EmailConsole');
        $this->load_model('EmailFeedback');
        $this->load_model('EmailMailing');
        $this->data['Health'] = $this->EmailConsole->health();
        $this->data['Emails'] = $this->EmailConsole->emails();
        $this->data['AllOn'] = $this->EmailConsole->all_on();
        $this->data['Kingdoms'] = $this->EmailConsole->kingdoms();
        $this->data['Failures'] = $this->EmailConsole->failures();
        $this->data['Delivery'] = $this->EmailFeedback->summary();
        $this->data['Mailings'] = $this->EmailMailing->recent();
        $this->template = '../revised-frontend/EmailConsole_index.tpl';
    }
}
