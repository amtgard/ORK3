<?php

/**
 * Where Amazon SNS posts bounces and spam complaints (see EmailFeedback). Public:
 * a message counts only if AWS signed it and it comes from our own topic.
 */
class Controller_MailFeedback extends Controller
{
    /** SNS messages are at most 256 KB. */
    private const MAX_BYTES = 300000;

    public function ses($p = null)
    {
        header('Cache-Control: no-store');
        header('Content-Type: text/plain');
        $body = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            ? (string) file_get_contents('php://input', false, null, 0, self::MAX_BYTES + 1) : '';
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            http_response_code(400);
            exit;
        }
        $this->load_model('EmailFeedback');
        http_response_code($this->EmailFeedback->receive($body));
        exit;
    }
}
