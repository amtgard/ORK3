<?php

/**
 * Where ORK admins write the emails the ORK sends. The buttons call
 * Controller_EmailDesignerAjax.
 */
class Controller_EmailDesigner extends Controller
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
        $this->load_model('EmailDesign');
        $this->data['page_title'] = 'Email Designer';
    }

    public function index($duh = null)
    {
        $emails = $this->EmailDesign->all();
        foreach ($emails as $type => $email) {
            $emails[$type]['about'] = $this->EmailDesign->preference($email['published'] ?? $email['draft'])['detail'];
        }
        $this->data['Emails'] = $emails;
        $this->load_model('EmailFeedback');
        $this->data['Delivery'] = $this->EmailFeedback->summary();
        $this->data['Starters'] = $this->EmailDesign->starters();
        $this->template = '../revised-frontend/EmailDesigner_index.tpl';
    }

    public function edit($type = null)
    {
        $email = $this->EmailDesign->load((string) $type);
        if ($email === null) {
            header('Location: ' . UIR . 'EmailDesigner');
            exit;
        }
        $this->data['Email'] = $email;
        $this->data['Options'] = $this->EmailDesign->options();
        $this->template = '../revised-frontend/EmailDesigner_edit.tpl';
    }
}
