<?php

/**
 * What Amazon SES tells us after a message has gone: the address does not exist
 * (bounce), or the reader marked it as spam (complaint). SES publishes both to
 * an SNS topic, and SNS posts them to MailFeedback/ses.
 *
 *  - A permanent bounce stops all queued mail to the address, the welcome included.
 *  - A complaint stops optional mail to it.
 *  - Password resets and sign-in codes are still tried. Someone is waiting for
 *    them, and they are the way back in if the report was wrong.
 *
 * Temporary bounces (a full mailbox, a server that is down) change nothing.
 */
class EmailFeedback
{
    private const SNS_HOST = '/^sns\.[a-z0-9-]{3,}\.amazonaws\.com$/D';

    /** The parts of an SNS message that are signed, in order. Subject is left out when absent. */
    private const SIGNED = [
        'Notification'             => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        'SubscriptionConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        'UnsubscribeConfirmation'  => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    private const CERTIFICATE_SECONDS = 86400;

    private $db;

    /** @var callable(string): ?string */
    private $fetch;

    /** @param callable(string): ?string|null $fetch reads an https address (tests) */
    public function __construct(?callable $fetch = null)
    {
        global $DB;
        $this->db = $DB;
        $this->fetch = $fetch ?? self::get(...);
    }

    /**
     * The one SNS topic we listen to, or '' when this server is not set up for it.
     * With the real SES it has to be an ARN: .dev.env has a placeholder for Mailpit.
     */
    public static function Topic(): string
    {
        $topic = Mail::setting('AMAZON_SES_FEEDBACK_TOPIC');

        return Mail::usesSes() && !str_starts_with($topic, 'arn:aws') ? '' : $topic;
    }

    /**
     * One request from SNS.
     *
     * @return int the HTTP status to answer with. SNS tries again later after a 5xx
     */
    public function Receive(string $body, ?string $topic = null): int
    {
        $topic ??= self::Topic();
        $sns = json_decode($body, true);
        // Anyone with an AWS account can send validly signed messages, from a topic of their own.
        if ($topic === '' || !is_array($sns) || ($sns['TopicArn'] ?? null) !== $topic) {
            return 403;
        }
        $genuine = $this->genuine($sns);
        if ($genuine === null) {
            error_log('Email feedback: the SNS certificate could not be read');

            return 503;
        }
        if (!$genuine) {
            error_log('Email feedback: a message with a bad signature was refused');

            return 403;
        }
        if ($sns['Type'] === 'SubscriptionConfirmation') {
            $ok = self::isSns((string) $sns['SubscribeURL']) && ($this->fetch)((string) $sns['SubscribeURL']) !== null;
            error_log('Email feedback: subscription to ' . $topic . ($ok ? ' confirmed' : ' could not be confirmed'));

            return $ok ? 200 : 503;
        }
        if ($sns['Type'] === 'UnsubscribeConfirmation') {
            error_log('Email feedback: SNS was told to stop sending reports from ' . $topic);

            return 200;
        }
        $event = json_decode((string) $sns['Message'], true);

        // Anything else on the topic, such as SES's own test message, is not for us.
        return !is_array($event) || $this->record($event) ? 200 : 500;
    }

    /**
     * What is held against an address.
     *
     * @return array{bounce: bool, complaint: bool}|null null when it cannot be read
     */
    public function State(string $email): ?array
    {
        $this->db->Clear();
        $this->db->address_hash = self::hash($email);
        // The aggregate always returns a row, so no row means the query failed.
        $row = $this->db->DataSet(
            "SELECT COUNT(*) AS n, COALESCE(SUM(reason = 'bounce'), 0) AS bounce, COALESCE(SUM(reason = 'complaint'), 0) AS complaint"
            . ' FROM ' . DB_PREFIX . 'email_suppression WHERE address_hash = :address_hash AND lifted_at IS NULL'
        );
        $state = $row && $row->Next() && $row->n !== null ? ['bounce' => (int) $row->bounce > 0, 'complaint' => (int) $row->complaint > 0] : null;
        $this->db->Clear();

        return $state;
    }

    /**
     * Why queued mail must not go to an address, or '' when it may. When that cannot
     * be read, only essential mail goes.
     */
    public function Blocks(string $email, bool $essential): string
    {
        $state = $this->State($email);

        return match (true) {
            $state === null                    => $essential ? '' : 'it could not be checked whether the address accepts our mail',
            $state['bounce']                   => 'mail to this address bounces',
            $state['complaint'] && !$essential => 'mail to this address was marked as spam',
            default                            => '',
        };
    }

    /** What is held against a player's current address, or null when nothing is or it cannot be read. */
    public function Problem(int $mundaneId): ?string
    {
        $email = $this->address($mundaneId);
        $state = $email === '' ? null : $this->State($email);

        return $state === null ? null : ($state['bounce'] ? 'bounce' : ($state['complaint'] ? 'complaint' : null));
    }

    /** A player asks us to mail their address again. */
    public function Lift(int $mundaneId): bool
    {
        $email = $this->address($mundaneId);
        if ($email === '') {
            return false;
        }
        $this->db->Clear();
        $this->db->address_hash = self::hash($email);
        $this->db->lifted_at = gmdate('Y-m-d H:i:s');
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'email_suppression SET lifted_at = :lifted_at WHERE address_hash = :address_hash AND lifted_at IS NULL'
        );
        $this->db->Clear();

        return $ok;
    }

    /**
     * For the admin: the last 30 days, and how many addresses are held back now.
     *
     * @return array{connected: bool, sent: int, bounce: int, complaint: int, held: int, last: string}|null null when it cannot be read
     */
    public function Summary(): ?array
    {
        $recent = "reported_at > UTC_TIMESTAMP() - INTERVAL 30 DAY AND reason = ";
        $this->db->Clear();
        $row = $this->db->DataSet(
            "SELECT COUNT(DISTINCT IF(lifted_at IS NULL, address_hash, NULL)) AS held, COALESCE(SUM($recent'bounce'), 0) AS bounce,"
            . " COALESCE(SUM($recent'complaint'), 0) AS complaint, COALESCE(MAX(reported_at), '') AS last,"
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . "mail_queue WHERE status = 'sent' AND finished_at > NOW() - INTERVAL 30 DAY) AS sent"
            . ' FROM ' . DB_PREFIX . 'email_suppression'
        );
        if (!$row || !$row->Next() || $row->held === null) {
            return null;
        }

        return [
            'connected' => self::Topic() !== '',
            'sent'      => (int) $row->sent,
            'bounce'    => (int) $row->bounce,
            'complaint' => (int) $row->complaint,
            'held'      => (int) $row->held,
            'last'      => (string) $row->last,
        ];
    }

    /** @param array<string, mixed> $event what SES says happened */
    private function record(array $event): bool
    {
        // Called notificationType or eventType, depending on how SES was set up.
        $kind = strtolower((string) ($event['notificationType'] ?? $event['eventType'] ?? ''));
        $about = is_array($event[$kind] ?? null) ? $event[$kind] : [];
        $mail = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        if ($kind === 'bounce') {
            if (strcasecmp((string) ($about['bounceType'] ?? ''), 'Permanent') !== 0) {
                return true;
            }
            $detail = (string) ($about['bounceSubType'] ?? '');
            // When it was sent: a message from before a player asked us to try again proves nothing.
            $at = (string) ($mail['timestamp'] ?? $about['timestamp'] ?? '');
        } elseif ($kind === 'complaint') {
            $detail = (string) ($about['complaintFeedbackType'] ?? $about['complaintSubType'] ?? '');
            if ($detail === 'not-spam') {
                return true;
            }
            $at = (string) ($about['timestamp'] ?? $mail['timestamp'] ?? '');
        } else {
            return true;
        }
        // The address we wrote to. The recipient in the report can be one it was forwarded to.
        $to = is_array($mail['destination'] ?? null) ? $mail['destination'] : [];
        if (count($to) !== 1 || !is_string($to[0] ?? null)) {
            return true;
        }
        $email = preg_match('/<([^<>]+)>\s*$/', $to[0], $m) === 1 ? $m[1] : $to[0];
        $time = strtotime($at);

        return $this->hold($email, $kind, $detail, gmdate('Y-m-d H:i:s', $time === false ? time() : min($time, time())));
    }

    private function hold(string $email, string $reason, string $detail, string $at): bool
    {
        $before = $this->State($email);
        $this->db->Clear();
        $this->db->address_hash = self::hash($email);
        $this->db->reason = $reason;
        $this->db->detail = mb_substr((string) preg_replace('/[^\w -]/', '', $detail), 0, 60);
        $this->db->reported_at = $at;
        // SNS may deliver a report twice, or late.
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'email_suppression (address_hash, reason, detail, reported_at)'
            . ' VALUES (:address_hash, :reason, :detail, :reported_at) ON DUPLICATE KEY UPDATE'
            . ' lifted_at = IF(VALUES(reported_at) > lifted_at, NULL, lifted_at),'
            . ' detail = VALUES(detail), reported_at = GREATEST(reported_at, VALUES(reported_at))'
        );
        $this->db->Clear();
        if ($ok && $reason === 'bounce' && $before !== null && !$before['bounce'] && ($this->State($email)['bounce'] ?? false)) {
            $this->tell($email);
        }

        return $ok;
    }

    /** They can't be told by email, so tell them on the site. */
    private function tell(string $email): void
    {
        $this->db->Clear();
        $this->db->email = trim($email);
        $rows = $this->db->DataSet('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE email = :email LIMIT 50');
        $ids = [];
        while ($rows && $rows->Next()) {
            $ids[] = (int) $rows->mundane_id;
        }
        $this->db->Clear();
        foreach ($ids as $id) {
            Ork3::$Lib->notification->Add(
                $id,
                'email_bounce',
                'Email to your address is bouncing, so a password reset might not reach you. Check the address on your account.',
                (defined('UIR') ? UIR : '') . 'Player/profile/' . $id . '&email_preferences=1'
            );
        }
    }

    private function address(int $mundaneId): string
    {
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId);

        return $row && $row->Next() ? trim((string) $row->email) : '';
    }

    private static function hash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    /**
     * Whether a message was signed by SNS, checked as AWS's own validators do.
     *
     * @param array<string, mixed> $sns
     *
     * @return bool|null null when the certificate cannot be read just now
     */
    private function genuine(array $sns): ?bool
    {
        $type = $sns['Type'] ?? null;
        $algorithm = ['1' => OPENSSL_ALGO_SHA1, '2' => OPENSSL_ALGO_SHA256][is_string($sns['SignatureVersion'] ?? null) ? $sns['SignatureVersion'] : ''] ?? null;
        $url = $sns['SigningCertURL'] ?? null;
        $signature = is_string($sns['Signature'] ?? null) ? base64_decode($sns['Signature'], true) : false;
        if (!is_string($type) || !isset(self::SIGNED[$type]) || $algorithm === null || $signature === false
            || !is_string($url) || !self::isSns($url) || !str_ends_with($url, '.pem')) {
            return false;
        }
        $signed = '';
        foreach (self::SIGNED[$type] as $key) {
            $value = $sns[$key] ?? null;
            if ($key === 'Subject' && $value === null) {
                continue;
            }
            // Only free text may hold line breaks, or one field could pass for two.
            if (!is_string($value) || ($key !== 'Message' && $key !== 'Subject' && preg_match('/[\r\n]/', $value) === 1)) {
                return false;
            }
            $signed .= $key . "\n" . $value . "\n";
        }
        $key = $this->certificate($url);

        return $key === null ? null : openssl_verify($signed, $signature, $key, $algorithm) === 1;
    }

    private function certificate(string $url): ?\OpenSSLAsymmetricKey
    {
        $cache = Ork3::$Lib->ghettocache;
        $id = hash('sha256', $url);
        $pem = $cache->get(__CLASS__, $id, self::CERTIFICATE_SECONDS);
        $cached = is_string($pem) && $pem !== '';
        if (!$cached) {
            $pem = (string) ($this->fetch)($url);
        }
        $key = $pem === '' ? false : openssl_pkey_get_public($pem);
        if ($key !== false && !$cached) {
            $cache->cache(__CLASS__, $id, $pem);
        }

        return $key === false ? null : $key;
    }

    private static function isSns(string $url): bool
    {
        $u = parse_url($url);

        return is_array($u) && ($u['scheme'] ?? '') === 'https' && preg_match(self::SNS_HOST, $u['host'] ?? '') === 1
            && !isset($u['port']) && !isset($u['user']) && !isset($u['pass']) && preg_match('/[\s\\\\#]/', $url) === 0;
    }

    private static function get(string $url): ?string
    {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        $body = curl_exec($c);
        $ok = is_string($body) && curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($c);

        return $ok ? $body : null;
    }
}
