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
            $emails[$type]['mailing'] = $this->EmailDesign->is_mailing($email['draft']);
        }
        $this->data['Emails'] = $emails;
        $this->load_model('EmailMailing');
        $this->data['Mailings'] = $this->EmailMailing->latest();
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
        $this->load_model('EmailMailing');
        $this->data['Sent'] = $this->EmailMailing->history((string) $type) !== [];
        $this->template = '../revised-frontend/EmailDesigner_edit.tpl';
    }

    /** Choose who gets a newsletter or announcement, and send it. */
    public function send($type = null)
    {
        $email = $this->EmailDesign->load((string) $type);
        if ($email === null || !$this->EmailDesign->is_mailing($email['draft'])) {
            header('Location: ' . UIR . 'EmailDesigner');
            exit;
        }
        $this->load_model('EmailMailing');
        $this->data['Email'] = $email;
        $this->data['Problems'] = $this->EmailDesign->problems($email['draft']);
        $this->data['Options'] = $this->EmailMailing->options();
        $this->data['History'] = $this->EmailMailing->history((string) $type);
        $this->template = '../revised-frontend/EmailDesigner_send.tpl';
    }
}
