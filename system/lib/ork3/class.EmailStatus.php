<?php

/**
 * What the Email Console shows: whether email is working, what has gone wrong,
 * and what one player has been sent or would be.
 */
class EmailStatus
{
    /** The queue runs every minute, and the daily job once a day. 'waiting' is for an email that is due. */
    private const LATE_MINUTES = ['queue' => 10, 'daily' => 36 * 60, 'waiting' => 30];

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * Record how a part of sending email went.
     *
     * @param string $job   'queue', 'daily', 'password_reset' or 'sign_in_code'
     * @param string $error '' when it went well. Must not hold an address
     */
    public function Note(string $job, string $error = ''): void
    {
        $this->db->Clear();
        $this->db->job = $job;
        $this->db->error = mb_substr($error, 0, 255);
        $at = $error === '' ? 'ok_at' : 'failed_at';
        $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'email_job (job, ' . $at . ', error) VALUES (:job, NOW(), :error)'
            . ' ON DUPLICATE KEY UPDATE ' . $at . ' = NOW()' . ($error === '' ? '' : ', error = VALUES(error)')
        );
        $this->db->Clear();
    }

    /**
     * Whether each part of sending email works.
     *
     * @return list<array{name: string, state: string, detail: string}> state is 'ok', 'warn' or 'bad'
     */
    public function Health(): array
    {
        $jobs = $this->jobs();
        $out = [];
        $add = static function (string $name, string $state, string $detail) use (&$out): void {
            $out[] = ['name' => $name, 'state' => $state, 'detail' => $detail];
        };
        if ($jobs === null) {
            $add('Status', 'bad', 'The status could not be read. Has 2026-12-24-email-console.sql been applied?');
        }
        $add(
            'Mail server',
            Mail::configured() ? 'ok' : 'bad',
            Mail::configured() ? 'Its settings are filled in. "Sending the queue" shows whether it answers.' : 'Not set up, so nothing can be sent. Set AMAZON_SES_HOST, _USERNAME and _PASSWORD.'
        );
        foreach (['queue' => ['Sending the queue', 'bin/send-mail-queue.php every minute'], 'daily' => ['Finding who is due an email', 'bin/queue-player-emails.php once a day']] as $job => [$name, $cron]) {
            $j = $jobs[$job] ?? null;
            [$state, $detail] = match (true) {
                $j === null                     => ['bad', 'Has never run. The server\'s cron has to run ' . $cron . '.'],
                $j['failing']               => ['bad', 'Failed ' . self::ago($j['failed']) . ': ' . $j['error']],
                $j['ok'] > self::LATE_MINUTES[$job] => ['bad', 'Last ran ' . self::ago($j['ok']) . '. The server\'s cron has to run ' . $cron . '.'],
                default                         => ['ok', 'Last ran ' . self::ago($j['ok']) . '.'],
            };
            $add($name, $state, $detail);
        }
        [$waiting, $late] = $this->waiting();
        $add('Waiting to be sent', $late > self::LATE_MINUTES['waiting'] ? 'warn' : 'ok', $waiting === 0 ? 'Nothing.' : number_format($waiting) . ' in the queue.'
            . ($late > self::LATE_MINUTES['waiting'] ? ' One has been due for ' . self::span($late) . '.' : ''));
        foreach (['password_reset' => 'Password resets', 'sign_in_code' => 'Verification codes'] as $job => $name) {
            $j = $jobs[$job] ?? null;
            $add($name, $j !== null && $j['failing'] ? 'warn' : 'ok', match (true) {
                $j === null       => 'None sent yet.',
                $j['failing'] => 'The last one failed ' . self::ago($j['failed']) . ': ' . $j['error'],
                default           => 'Last sent ' . self::ago($j['ok']) . '.',
            });
        }
        $reports = Ork3::$Lib->emailfeedback->Summary();
        $add('Bounce reports', $reports !== null && $reports['connected'] && $reports['last'] !== '' ? 'ok' : 'warn', match (true) {
            $reports === null         => 'They could not be read.',
            !$reports['connected']    => 'Not set up, so dead addresses go on being mailed and newsletters can\'t be sent. See docs/email.md.',
            $reports['last'] === ''   => 'Set up, but none has ever come in. To check, send a test to bounce@simulator.amazonses.com: see docs/email.md.',
            default                   => 'The latest was for ' . date('M j, Y', (int) strtotime($reports['last'] . ' UTC')) . '.',
        });
        $dir = DIR_ASSETS . 'email';
        $writable = is_dir($dir) ? is_writable($dir) : is_writable(DIR_ASSETS);
        $add('Pictures for emails', $writable ? 'ok' : 'warn', $writable ? 'Uploads can be stored.' : 'PHP can\'t write to assets/email/, so uploads fail.');

        return $out;
    }

    /**
     * Every email that can be turned on or off, and how it did in the last 30 days.
     * Password resets and codes are not queued, so they have no numbers.
     *
     * @param int $kingdomId 0 for the whole ORK. For a kingdom: what it can turn on or off, its own
     *                       choices, and the numbers for its own players. ork_off: the ORK has it off.
     *                       new: the kingdom has not reviewed it
     *
     * @return list<array{type: string, name: string, detail: string, on: bool, ork_off: bool, new: bool, edit: string, account: bool, essential: bool, sent: int, skipped: int, failed: int}>|null
     */
    public function Emails(int $kingdomId = 0): ?array
    {
        $off = Ork3::$Lib->emailswitch->Off();
        $chosen = $kingdomId === 0 ? [] : Ork3::$Lib->emailswitch->Choices($kingdomId);
        if ($off === null || $chosen === null) {
            return null;
        }
        $counts = [];
        $this->db->Clear();
        $rows = $this->db->DataSet(
            "SELECT q.type, SUM(q.status = 'sent') AS sent, SUM(q.status = 'skipped') AS skipped, SUM(q.status = 'failed') AS failed"
            . ' FROM ' . DB_PREFIX . 'mail_queue q'
            . ($kingdomId === 0 ? '' : ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = q.mundane_id AND m.kingdom_id = ' . $kingdomId)
            . ' WHERE q.finished_at > NOW() - INTERVAL 30 DAY GROUP BY q.type'
        );
        while ($rows && $rows->Next()) {
            $counts[(string) $rows->type] = ['sent' => (int) $rows->sent, 'skipped' => (int) $rows->skipped, 'failed' => (int) $rows->failed];
        }
        $out = [];
        foreach (EmailPreference::Every() as $type => $t) {
            if ($kingdomId > 0 && in_array($type, EmailSwitch::ACCOUNT, true)) {
                continue;
            }
            $orkOff = in_array($type, $off, true) || in_array(EmailSwitch::ALL, $off, true);
            $out[] = [
                'type'      => $type,
                'name'      => $t['label'],
                'detail'    => $t['detail'],
                'on'        => $kingdomId > 0 ? $chosen[$type] ?? false : !in_array($type, $off, true),
                'ork_off'   => $orkOff,
                'new'       => $kingdomId > 0 && !$orkOff && !isset($chosen[$type]),
                // Newsletters and announcements are many designs.
                'edit'      => EmailMoment::isMailing($type) ? '' : $type,
                'account'   => in_array($type, EmailSwitch::ACCOUNT, true),
                'essential' => $t['essential'],
            ] + ($counts[$type] ?? ['sent' => 0, 'skipped' => 0, 'failed' => 0]);
        }

        return $out;
    }

    /**
     * Every active kingdom: the emails it has turned on, and how many it has not reviewed.
     *
     * @return list<array{id: int, name: string, on: string, new: int}>
     */
    public function Kingdoms(): array
    {
        $names = array_map(static fn (array $t): string => $t['label'], EmailPreference::Every());

        return array_map(static fn (array $k): array => [
            'id'   => $k['id'],
            'name' => $k['name'],
            'on'   => implode(', ', array_intersect_key($names, array_flip($k['on']))),
            'new'  => count($k['new']),
        ], Ork3::$Lib->emailswitch->Kingdoms());
    }

    /**
     * What could not be sent, latest first.
     *
     * @return list<array{id: int, persona: string, name: string, error: string, at: string}>
     */
    public function Failures(int $limit = 50): array
    {
        $names = EmailPreference::Every();
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT q.mundane_id, m.persona, q.type, q.last_error, q.finished_at FROM ' . DB_PREFIX . 'mail_queue q'
            . ' LEFT JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = q.mundane_id WHERE q.status = 'failed'"
            . ' ORDER BY q.finished_at DESC, q.mail_id DESC LIMIT ' . max(1, $limit)
        );
        $out = [];
        while ($rows && $rows->Next()) {
            $out[] = [
                'id'      => (int) $rows->mundane_id,
                'persona' => (string) $rows->persona,
                'name'    => $names[(string) $rows->type]['label'] ?? (string) $rows->type,
                'error'   => (string) $rows->last_error,
                'at'      => (string) $rows->finished_at,
            ];
        }

        return $out;
    }

    /**
     * One player: what they would get now, and what they were sent in the last 90 days.
     *
     * @return array{persona: string, email: string, problem: string, would: list<array{name: string, why: string}>,
     *               had: list<array{name: string, subject: string, state: string, why: string, at: string}>}|null
     */
    public function Player(int $mundaneId): ?array
    {
        $this->db->Clear();
        $m = $this->db->DataSet(
            'SELECT persona, email, suspended, penalty_box, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId
        );
        if (!$m || !$m->Next()) {
            return null;
        }
        $email = trim((string) $m->email);
        $out = ['persona' => (string) $m->persona, 'email' => $email, 'problem' => match (true) {
            (int) $m->is_legend === 1                           => 'They are In Memoriam, so they get no email.',
            $email === ''                                       => 'There is no email address on their account.',
            filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'The email address on their account is not a valid one.',
            (int) $m->suspended === 1 || (int) $m->penalty_box === 1 => 'They are suspended or banned, so they get nothing but password resets.',
            default                                             => '',
        }, 'would' => [], 'had' => []];
        $names = EmailPreference::Every();
        foreach ($names as $type => $t) {
            $account = in_array($type, EmailSwitch::ACCOUNT, true);
            $out['would'][] = ['name' => $t['label'], 'why' => Ork3::$Lib->emailpreference->WhyNot($mundaneId, $type)
                // Resets and codes are tried whatever has been reported.
                ?: ($email === '' || $account ? '' : Ork3::$Lib->emailfeedback->Blocks($email, $t['essential']))];
        }
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT type, subject, status, last_error, COALESCE(finished_at, created_at) AS at FROM ' . DB_PREFIX . 'mail_queue'
            . ' WHERE mundane_id = ' . $mundaneId . ' ORDER BY mail_id DESC LIMIT 50'
        );
        while ($rows && $rows->Next()) {
            $out['had'][] = [
                'name'    => $names[(string) $rows->type]['label'] ?? (string) $rows->type,
                'subject' => (string) $rows->subject,
                'state'   => (string) $rows->status,
                'why'     => (string) $rows->last_error,
                'at'      => (string) $rows->at,
            ];
        }

        return $out;
    }

    /** @return array{0: int, 1: int} how many are queued, and how many minutes the longest has been due, mailings aside */
    private function waiting(): array
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT COUNT(*) AS n, COALESCE(TIMESTAMPDIFF(MINUTE, MIN(IF(mailing_id IS NULL, next_attempt_at, NULL)), NOW()), 0) AS late'
            . ' FROM ' . DB_PREFIX . "mail_queue WHERE status = 'queued'"
        );

        return $row && $row->Next() ? [(int) $row->n, (int) $row->late] : [0, 0];
    }

    /** @return array<string, array{ok: int|null, failed: int|null, failing: bool, error: string}>|null minutes since each; null when it cannot be read */
    private function jobs(): ?array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT c.n, j.job, j.error, TIMESTAMPDIFF(MINUTE, j.ok_at, NOW()) AS ok, TIMESTAMPDIFF(MINUTE, j.failed_at, NOW()) AS failed,'
            . ' (j.failed_at >= COALESCE(j.ok_at, 0)) AS failing FROM (SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'email_job) c'
            . ' LEFT JOIN ' . DB_PREFIX . 'email_job j ON 1 = 1'
        );
        $jobs = null;
        while ($rows && $rows->Next()) {
            $jobs ??= [];
            if ($rows->job !== null) {
                $jobs[(string) $rows->job] = [
                    'ok'      => $rows->ok === null ? null : (int) $rows->ok,
                    'failed'  => $rows->failed === null ? null : (int) $rows->failed,
                    'failing' => (int) $rows->failing === 1,
                    'error'   => (string) $rows->error,
                ];
            }
        }

        return $jobs;
    }

    private static function ago(int $minutes): string
    {
        return $minutes < 1 ? 'just now' : self::span($minutes) . ' ago';
    }

    private static function span(int $minutes): string
    {
        [$n, $unit] = match (true) {
            $minutes < 120  => [$minutes, 'minute'],
            $minutes < 2880 => [intdiv($minutes, 60), 'hour'],
            default         => [intdiv($minutes, 1440), 'day'],
        };

        return number_format($n) . ' ' . $unit . ($n === 1 ? '' : 's');
    }
}
