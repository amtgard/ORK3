<?php

/**
 * CmsContact — passes a visitor's message from a kingdom or park site to that
 * group's current officers. The visitor never sees who they are writing to by
 * address, and the message is not kept: only that one was sent, for two days,
 * so nobody can flood the officers.
 */
class CmsContact extends CmsBase
{
    /** Offices that answer for the group, in the order a visitor would expect. */
    private const OFFICES = array('Monarch', 'Prime Minister', 'Regent');

    private const PER_SENDER_HOUR = 3;
    private const PER_SITE_DAY    = 40;

    /** Can a message to this group reach anybody? */
    public function CanReceive($scopeType, $scopeId)
    {
        return $this->_recipients($scopeType, (int)$scopeId) !== array();
    }

    /**
     * Send a message from the contact form on a published site.
     *
     * @param array  $message ['name','email','message']
     * @param string $ip      the visitor's network address
     * @return string '' when it was sent, otherwise what to tell the visitor
     */
    public function Send($siteSlug, array $message, $ip)
    {
        $site = (new CmsSite())->GetSiteBySlug((string)$siteSlug);
        if (empty($site) || (string)$site['status'] !== 'published'
            || !$this->_hasForm((string)$site['scope_type'], (int)$site['scope_id'])) {
            return 'This form is no longer in use.';
        }
        $type  = (string)$site['scope_type'];
        $id    = (int)$site['scope_id'];
        $name  = $this->_line($message['name'] ?? '', 80);
        $email = trim((string)($message['email'] ?? ''));
        $text  = trim(mb_substr((string)($message['message'] ?? ''), 0, 4000, 'UTF-8'));
        if ($name === '' || $text === '') {
            return 'Please give your name and a message.';
        }
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Please give an email address they can reply to.';
        }
        $to = $this->_recipients($type, $id);
        if ($to === array()) {
            return 'There is nobody to receive this at the moment.';
        }
        $sender = hash_hmac('sha256', (string)$ip, DB_PASSWORD . 'cms-contact');
        if (!$this->_allowed($type, $id, $sender)) {
            return 'Too many messages have been sent from here. Please try again later.';
        }

        $org  = trim((string)$site['site_name']) !== '' ? $this->_line($site['site_name'], 80) : 'your Amtgard website';
        $body = $name . ' <' . $email . '> sent this from the contact form on the ' . $org . " website.\n"
            . "Reply to this email to answer them.\n\n----\n\n" . $text . "\n";
        $sent = 0;
        foreach ($to as $address) {
            $sent += $this->_mail($address, $email, 'Message from ' . $name . ' (' . $org . ' website)', $body) ? 1 : 0;
        }
        return $sent > 0 ? '' : 'Your message could not be sent just now. Please try again later.';
    }

    /** A form nobody put on the site must not be a way to write to its officers. */
    private function _hasForm($scopeType, $scopeId)
    {
        global $DB;
        $DB->Clear();
        $DB->scope_type = $scopeType;
        $DB->scope_id   = $scopeId;
        // A form inside a columns block is stored in that block's fields.
        $row = $this->_firstRow($DB->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'cms_block b'
            . ' LEFT JOIN ' . DB_PREFIX . "cms_page p ON b.owner_type = 'page' AND p.page_id = b.owner_id"
            . ' LEFT JOIN ' . DB_PREFIX . "cms_post o ON b.owner_type = 'post' AND o.post_id = b.owner_id"
            . ' WHERE COALESCE(p.scope_type, o.scope_type) = :scope_type AND COALESCE(p.scope_id, o.scope_id) = :scope_id'
            . " AND COALESCE(p.status, o.status) = 'published' AND p.deleted_at IS NULL AND o.deleted_at IS NULL AND b.enabled = 1"
            . " AND (b.type = 'contact_form' OR (b.type = 'columns' AND b.fields_json LIKE '%\"contact_form\"%'))"
        ));
        return (int)($row['n'] ?? 0) > 0;
    }

    /** @return string[] email addresses, never shown to anyone */
    private function _recipients($scopeType, $scopeId)
    {
        global $DB;
        if (($scopeType !== 'kingdom' && $scopeType !== 'park') || $scopeId <= 0) {
            return array();
        }
        $DB->Clear();
        $DB->scope_id = $scopeId;
        $out = array();
        foreach ($this->_eachRow($DB->DataSet(
            'SELECT m.email FROM ' . DB_PREFIX . 'officer o'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id AND m.penalty_box = 0'
            . ' WHERE ' . ($scopeType === 'park' ? 'o.park_id = :scope_id' : 'o.kingdom_id = :scope_id AND o.park_id = 0')
            . " AND o.role IN ('" . implode("', '", self::OFFICES) . "') ORDER BY o.role"
        )) as $row) {
            $email = strtolower(trim((string)$row['email']));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[$email] = $email;
            }
        }
        return array_values($out);
    }

    /** Count this message against the limits, and say whether it may go. */
    private function _allowed($scopeType, $scopeId, $sender)
    {
        global $DB;
        $table = DB_PREFIX . 'cms_contact_log';
        $DB->Clear();
        $DB->Execute('DELETE FROM ' . $table . ' WHERE sent_at < DATE_SUB(NOW(), INTERVAL 2 DAY)');
        $DB->Clear();
        $DB->sender_hash = $sender;
        $DB->scope_type  = $scopeType;
        $DB->scope_id    = $scopeId;
        $row = $this->_firstRow($DB->DataSet(
            'SELECT (SELECT COUNT(*) FROM ' . $table . ' WHERE sender_hash = :sender_hash AND sent_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)) AS mine,'
            . ' (SELECT COUNT(*) FROM ' . $table . ' WHERE scope_type = :scope_type AND scope_id = :scope_id AND sent_at > DATE_SUB(NOW(), INTERVAL 1 DAY)) AS site'
        ));
        if ($row === null || (int)$row['mine'] >= self::PER_SENDER_HOUR || (int)$row['site'] >= self::PER_SITE_DAY) {
            return false;
        }
        $DB->Clear();
        $DB->sender_hash = $sender;
        $DB->scope_type  = $scopeType;
        $DB->scope_id    = $scopeId;
        return (bool)$DB->ExecuteChecked(
            'INSERT INTO ' . $table . ' (scope_type, scope_id, sender_hash) VALUES (:scope_type, :scope_id, :sender_hash)'
        );
    }

    private function _mail($to, $replyTo, $subject, $body)
    {
        $set = function ($name) {
            return defined($name) ? trim((string)constant($name)) : '';
        };
        if ($set('AMAZON_SES_HOST') === '') {
            error_log('CmsContact: outgoing mail is not configured');
            return false;
        }
        $mail = new Mail('smtp', $set('AMAZON_SES_HOST'), $set('AMAZON_SES_USERNAME'), $set('AMAZON_SES_PASSWORD'), (int)($set('AMAZON_SES_PORT') ?: 587));
        $mail->setTo($to);
        $mail->setFrom('ork3@amtgard.com');
        $mail->setSender('Amtgard website');
        $mail->setReplyTo($replyTo);
        $mail->setSubject(mb_encode_mimeheader($subject, 'UTF-8', 'Q', "\r\n"));
        $mail->setText($body);
        // Mail::send() reports a refusal by printing it.
        ob_start();
        $mail->send();
        $trouble = trim(strip_tags((string)ob_get_clean()));
        if ($trouble !== '') {
            error_log('CmsContact: ' . preg_replace('/\s+/', ' ', $trouble));
        }
        return $trouble === '';
    }

    /** One line of plain text, safe to put in a mail header. */
    private function _line($text, $max)
    {
        return trim(mb_substr(preg_replace('/[\p{C}\s<>"]+/u', ' ', (string)$text) ?? '', 0, $max, 'UTF-8'));
    }
}
