<?php

/**
 * Email that can wait: written here by the site, sent by bin/send-mail-queue.php
 * from cron, so a page never waits on the mail server and a failure is retried.
 *
 * Never queue a password or a sign-in code. Bodies are stored in plain text
 * until they are pruned; send those directly with Mail.
 *
 * EmailPreference decides what a player receives. It is asked when a message is
 * queued and again when it goes out, and it supplies the footer. EmailFeedback is
 * asked at the same two moments whether the address still takes our mail.
 */
class MailQueue
{
    public const MAX_ATTEMPTS = 4;

    /** Minutes to wait after the first, second and third failed attempt. */
    private const RETRY_MINUTES = [5, 30, 120];

    /** Finished messages, bodies included, are deleted after this long. */
    private const KEEP_DAYS = 90;

    /** News this old is not worth sending, e.g. after cron was off for a week. */
    private const STALE_DAYS = 3;

    /** Stays well under the 14 a second SES gives a new production account. */
    private const PAUSE_MICROSECONDS = 200000;

    /** Put this in a full HTML page where the footer belongs; without it the footer goes at the end. */
    public const FOOTER = '<!--ork-email-footer-->';

    private const LOCK = 'ork_mail_queue';

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * Queue one message for one player.
     *
     * @param string      $type      a type listed in EmailPreference
     * @param string|null $dedupeKey queue at most one message with this key, while it is kept (90 days after it finishes; not once it is skipped)
     * @param int|null    $mailingId the mailing it is part of (EmailMailing)
     *
     * @return bool false when the type is not listed, the player cannot receive mail or has turned
     *              this type off, their address bounces, or the row could not be written;
     *              true when it is queued, or already was under the same key
     */
    public function Add(int $mundaneId, string $type, string $subject, string $html, string $text = '', ?string $dedupeKey = null, ?int $mailingId = null): bool
    {
        $to = $this->addressFor($mundaneId);
        if (trim($subject) === '' || ($html === '' && $text === '') || $to === null
            || !Ork3::$Lib->emailpreference->Allows($mundaneId, $type)
            || Ork3::$Lib->emailfeedback->Blocks($to, EmailPreference::Essential($type)) !== '') {
            return false;
        }
        $footer = Ork3::$Lib->emailpreference->Footer($mundaneId, $type);
        if ($footer === null) {
            return false;
        }
        // An empty part stays empty: Mail then derives it, footer included, or leaves it out.
        if ($html !== '') {
            $html = str_contains($html, self::FOOTER) ? str_replace(self::FOOTER, $footer['html'], $html) : $html . $footer['html'];
        }
        $text = $text === '' ? '' : $text . $footer['text'];

        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $this->db->type = $type;
        $this->db->mailing_id = $mailingId;
        $this->db->dedupe_key = $dedupeKey;
        $this->db->subject = $subject;
        $this->db->html = $html;
        $this->db->body_text = $text;
        $this->db->unsubscribe_url = $footer['url'];
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'mail_queue'
            . ' (mundane_id, type, mailing_id, dedupe_key, subject, html, body_text, unsubscribe_url, next_attempt_at, created_at)'
            . ' VALUES (:mundane_id, :type, :mailing_id, :dedupe_key, :subject, :html, :body_text, :unsubscribe_url, NOW(), NOW())'
            . ' ON DUPLICATE KEY UPDATE mail_id = mail_id'
        );
        $this->db->Clear();

        return $ok;
    }

    /**
     * Send what is due. Only one run works at a time; a second returns at once.
     *
     * @return array{sent: int, skipped: int, retry: int, failed: int, error: string}
     */
    public function Run(int $limit = 250): array
    {
        $result = ['sent' => 0, 'skipped' => 0, 'retry' => 0, 'failed' => 0, 'error' => ''];
        if ((int) $this->scalar("SELECT GET_LOCK('" . self::LOCK . "', 0)") !== 1) {
            $result['error'] = 'another run is still working';

            return $result;
        }

        $mail = new Mail();
        try {
            $this->tidy();
            $due = $this->dueIds($limit);
            if (count($due) < $limit) {
                // Mailings only take the room other mail leaves.
                Ork3::$Lib->emailmailing->Fill($limit - count($due));
                $due = $this->dueIds($limit);
            }
            if ($due === []) {
                return $result;
            }
            // Checked once up front, so an outage uses up nobody's attempts.
            if (!$mail->connect()) {
                $result['error'] = $mail->error();

                return $result;
            }
            foreach ($due as $i => $mailId) {
                if ($i > 0) {
                    usleep(self::PAUSE_MICROSECONDS);
                }
                $outcome = $this->deliver($mail, $mailId);
                if ($outcome === Mail::FAIL_SERVICE) {
                    $result['error'] = $mail->error();
                    break;
                }
                $result[$outcome]++;
            }
        } catch (\Throwable $e) {
            // Noted below, so that the console does not show a crash as a good run.
            $result['error'] = 'crashed: ' . $e->getMessage();
            throw $e;
        } finally {
            $mail->close();
            Ork3::$Lib->emailstatus->Note('queue', $result['error']);
            $this->scalar("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }

        return $result;
    }

    /**
     * @return string 'sent', 'skipped', 'retry' or 'failed'; Mail::FAIL_SERVICE when the run should stop
     */
    private function deliver(Mail $mail, int $mailId): string
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT mundane_id, type, mailing_id, unsubscribe_url, subject, html, body_text, attempts FROM ' . DB_PREFIX . 'mail_queue WHERE mail_id = ' . $mailId
        );
        if (!$row || !$row->Next()) {
            return 'skipped';
        }
        $attempts = (int) $row->attempts + 1;
        if ($row->mailing_id !== null
            && (!Ork3::$Lib->emailmailing->Running((int) $row->mailing_id) || Ork3::$Lib->emailswitch->TurnedOff((string) $row->type))) {
            // Stopped since. Deleted, so that the player can still be sent it later.
            $this->db->Clear();
            $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'mail_queue WHERE mail_id = ' . $mailId);

            return 'skipped';
        }

        $to = $this->addressFor((int) $row->mundane_id);
        if ($to === null) {
            $this->finish($mailId, 'skipped', 'the player can no longer receive mail');

            return 'skipped';
        }
        $whyNot = Ork3::$Lib->emailpreference->WhyNot((int) $row->mundane_id, (string) $row->type);
        if ($whyNot !== '') {
            $this->finish($mailId, 'skipped', $whyNot);

            return 'skipped';
        }

        $blocked = Ork3::$Lib->emailfeedback->Blocks($to, EmailPreference::Essential((string) $row->type));
        if ($blocked !== '') {
            $this->finish($mailId, 'skipped', $blocked);

            return 'skipped';
        }

        // Marked before it goes out. If this process dies in between, tidy() gives
        // up on the message rather than risk sending it twice. If it cannot be
        // marked, it is not sent, for the same reason.
        if (!$this->set($mailId, "status = 'sending', attempts = " . $attempts)) {
            return 'retry';
        }

        if ($mail->send($to, (string) $row->subject, (string) $row->html, (string) $row->body_text, self::headers((string) $row->unsubscribe_url))) {
            $this->finish($mailId, 'sent');

            return 'sent';
        }

        if ($mail->failure() === Mail::FAIL_SERVICE) {
            $this->set($mailId, "status = 'queued', attempts = " . ($attempts - 1), $mail->error());

            return Mail::FAIL_SERVICE;
        }
        if ($mail->failure() === Mail::FAIL_PERMANENT || $attempts >= self::MAX_ATTEMPTS) {
            $this->finish($mailId, 'failed', $mail->error());
            if ($mail->failure() === Mail::FAIL_PERMANENT && $row->mailing_id !== null) {
                // It certainly did not arrive, so it does not count as had. A last temporary failure might have.
                $this->db->Clear();
                $this->db->Execute('UPDATE ' . DB_PREFIX . 'mail_queue SET dedupe_key = NULL WHERE mail_id = ' . $mailId);
            }

            return 'failed';
        }
        $this->set(
            $mailId,
            "status = 'queued', next_attempt_at = NOW() + INTERVAL " . self::RETRY_MINUTES[$attempts - 1] . ' MINUTE',
            $mail->error()
        );

        return 'retry';
    }

    /**
     * Lets a mail app offer its own Unsubscribe button. One-click needs https.
     *
     * @return array<string, string>
     */
    private static function headers(string $unsubscribeUrl): array
    {
        if ($unsubscribeUrl === '') {
            return [];
        }
        $headers = ['List-Unsubscribe' => '<' . $unsubscribeUrl . '>'];
        if (str_starts_with($unsubscribeUrl, 'https://')) {
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        return $headers;
    }

    /**
     * The address to use for a player, or null when they should get no mail: no
     * valid address, suspended, banned, or a Legend (In Memoriam). The same rule
     * as the sign-in code (IdpIntegration::mailClaimCodeForMundane).
     */
    private function addressFor(int $mundaneId): ?string
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId
            . ' AND suspended = 0 AND penalty_box = 0 AND is_legend = 0'
        );
        if (!$row || !$row->Next()) {
            return null;
        }
        $email = trim((string) $row->email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /** @return list<int> */
    private function dueIds(int $limit): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT mail_id FROM ' . DB_PREFIX . "mail_queue WHERE status = 'queued' AND next_attempt_at <= NOW()"
            . ' ORDER BY mailing_id IS NOT NULL, next_attempt_at, mail_id LIMIT ' . max(1, $limit)
        );
        $ids = [];
        while ($rows && $rows->Next()) {
            $ids[] = (int) $rows->mail_id;
        }

        return $ids;
    }

    /** Runs under the lock, so a row still marked 'sending' belongs to a run that died. */
    private function tidy(): void
    {
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . "mail_queue SET status = 'failed', finished_at = NOW(),"
            . " last_error = 'interrupted while sending; it may have been delivered' WHERE status = 'sending'"
        );
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . "mail_queue SET status = 'skipped', finished_at = NOW(), last_error = 'too old to send'"
            . " WHERE status = 'queued' AND created_at < NOW() - INTERVAL " . self::STALE_DAYS . ' DAY'
        );
        // Whatever was skipped, now or by the last run, never went out, so it can be queued again.
        $this->db->Execute(
            'DELETE o FROM ' . DB_PREFIX . 'email_once o JOIN ' . DB_PREFIX . 'mail_queue q ON q.mundane_id = o.mundane_id AND q.type = o.type'
            . " WHERE q.status = 'skipped' AND q.dedupe_key IS NOT NULL"
        );
        $this->db->Execute('UPDATE ' . DB_PREFIX . "mail_queue SET dedupe_key = NULL WHERE status = 'skipped' AND dedupe_key IS NOT NULL");
        $this->db->Execute(
            'DELETE FROM ' . DB_PREFIX . 'mail_queue WHERE finished_at < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY'
        );
    }

    private function finish(int $mailId, string $status, ?string $error = null): void
    {
        // A mailing can be tens of thousands of copies, and its design is kept with it, so they need not be.
        $this->set(
            $mailId,
            "status = '" . $status . "', finished_at = NOW(), html = IF(mailing_id IS NULL, html, ''), body_text = IF(mailing_id IS NULL, body_text, '')",
            $error
        );
    }

    private function set(int $mailId, string $assignments, ?string $error = null): bool
    {
        $this->db->Clear();
        $this->db->last_error = $error === null ? null : mb_substr($error, 0, 255);
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'mail_queue SET ' . $assignments . ', last_error = :last_error WHERE mail_id = ' . $mailId
        );
        $this->db->Clear();

        return $ok;
    }

    private function scalar(string $sql): mixed
    {
        $this->db->Clear();
        $row = $this->db->DataSet($sql . ' AS v');

        return $row && $row->Next() ? $row->v : null;
    }
}
