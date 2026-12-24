<?php

/**
 * Controller_ContactAjax — receives the contact form on kingdom and park sites.
 *
 * Anyone may post here, signed in or not, so there is no session token to check:
 * the request can do nothing but send the officers of a site that shows the form
 * a message, within CmsContact's limits. Works without JavaScript too, which is
 * why it can answer with a page.
 */
class Controller_ContactAjax extends Controller
{
    public function send($action = null)
    {
        $problem = 'This form was not filled in.';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            // Real visitors never see the "website" box; form-filling robots do.
            // They are told it worked, so they have nothing to adapt to.
            if (trim((string)($_POST['website'] ?? '')) !== '') {
                $problem = '';
            } else {
                $this->load_model('CmsContact');
                $problem = $this->CmsContact->send((string)($_POST['site'] ?? ''), array(
                    'name'    => (string)($_POST['name'] ?? ''),
                    'email'   => (string)($_POST['email'] ?? ''),
                    'message' => (string)($_POST['message'] ?? ''),
                ), (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''));
            }
        }
        header('Cache-Control: no-store');
        if (strpos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => $problem === '', 'error' => $problem));
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>Contact</title><body style="max-width:40rem;margin:3rem auto;padding:0 1rem;font:16px/1.6 sans-serif"><h1>'
            . ($problem === '' ? 'Your message was sent' : 'Your message was not sent') . '</h1><p>'
            . htmlspecialchars($problem === '' ? 'Use your browser’s Back button to return to the site.'
                : $problem . ' Use your browser’s Back button to return to what you wrote.', ENT_QUOTES) . '</p></body></html>';
        exit;
    }
}
