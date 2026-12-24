<?php

/**
 * The emails ORK admins write in the Email Designer: storing, checking and
 * publishing them. EmailRender turns one into a message, PlayerEmails sends it.
 *
 * A design is a subject, a preview line and a list of blocks. Its type is also
 * its type in EmailPreference. Custom emails are always optional.
 */
class EmailDesign
{
    /** When an email is sent. */
    public const TRIGGERS = [
        'registered' => 'When a player registers',
        'lapsed'     => 'When a new player stops signing in',
    ];

    /**
     * What each block holds: field => longest text allowed. 'when' is on every
     * block; 'items' and 'shade' are handled apart.
     */
    public const BLOCKS = [
        'banner'   => ['heading' => 150, 'text' => 2000],
        'text'     => ['heading' => 150, 'text' => 5000],
        'schedule' => ['heading' => 150],
        'steps'    => ['heading' => 150],
        'officers' => ['text' => 1000],
        'button'   => ['label' => 60, 'url' => 500],
        'image'    => ['url' => 500, 'alt' => 200],
        'signoff'  => ['text' => 300],
    ];

    public const MIN_DAYS = 7;
    public const MAX_DAYS = 180;

    private const MAX_BLOCKS = 40;
    private const MAX_ITEMS = 12;

    /** Gmail cuts off a message of about 102 KB. Leaves room for a park with more to say than the sample. */
    private const MAX_HTML = 80000;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * Every email in the designer, built-in ones first.
     *
     * @return array<string, array<string, mixed>>
     */
    public function All(): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet('SELECT * FROM ' . DB_PREFIX . 'email_design ORDER BY type');
        $stored = [];
        while ($rows && $rows->Next()) {
            $stored[(string) $rows->type] = [
                'live'         => (int) $rows->live === 1,
                'draft'        => (string) $rows->draft,
                'published'    => (string) $rows->published,
                'revision'     => (int) $rows->revision,
                'updated_by'   => (int) $rows->updated_by,
                'updated_at'   => (string) $rows->updated_at,
                'published_at' => (string) $rows->published_at,
            ];
        }
        $this->db->Clear();

        $all = [];
        foreach (self::defaults() as $type => $design) {
            $row = $stored[$type] ?? null;
            $published = self::decode($row['published'] ?? '') ?? $design;
            $all[$type] = [
                'type'      => $type,
                'builtin'   => true,
                'essential' => $type === 'welcome',
                'live'      => $row['live'] ?? true,
                'draft'     => self::decode($row['draft'] ?? '') ?? $published,
                'published' => $published,
                'original'  => $design,
                'revision'  => $row['revision'] ?? 0,
            ] + self::when($row);
            unset($stored[$type]);
        }
        foreach ($stored as $type => $row) {
            $published = self::decode($row['published']);
            $draft = self::decode($row['draft']) ?? $published;
            if ($draft === null || !self::isCustom($type)) {
                continue;
            }
            $all[$type] = [
                'type'      => $type,
                'builtin'   => false,
                'essential' => false,
                'live'      => $row['live'] && $published !== null,
                'draft'     => $draft,
                'published' => $published,
                'original'  => null,
                'revision'  => $row['revision'],
            ] + self::when($row);
        }

        return $all;
    }

    /** @return array<string, mixed>|null */
    public function Load(string $type): ?array
    {
        return $this->All()[$type] ?? null;
    }

    /**
     * The emails being sent for a trigger, as published.
     *
     * @return array<string, array<string, mixed>>
     */
    public function Live(string $trigger): array
    {
        $out = [];
        foreach ($this->All() as $type => $email) {
            if ($email['live'] && $email['published']['trigger'] === $trigger) {
                $out[$type] = $email['published'];
            }
        }

        return $out;
    }

    /**
     * Email Preferences entries for every email ever published here, in the form of
     * EmailPreference::TYPES plus 'live'. One that is turned off is kept, so the
     * unsubscribe links in messages already sent go on working.
     *
     * @return array<string, array<string, mixed>>
     */
    public function Types(): array
    {
        $out = [];
        foreach ($this->All() as $type => $email) {
            if ($email['published'] !== null) {
                $out[$type] = ['essential' => $email['essential'], 'live' => $email['live']] + self::Preference($email['published']);
            }
        }

        return $out;
    }

    /**
     * How players see an email: its name and detail in Email Preferences, and why
     * they got it, for "You received this because ..." at the foot of the message.
     *
     * @param array<string, mixed> $design
     *
     * @return array{label: string, detail: string, reason: string}
     */
    public static function Preference(array $design): array
    {
        $after = $design['days'] % 7 === 0 ? $design['days'] / 7 . ' week' : $design['days'] . ' day';
        $after .= $after === '1 week' ? '' : 's';

        return ['label' => $design['name']] + ($design['trigger'] === 'registered'
            ? ['detail' => 'Sent once, when your account is created.', 'reason' => 'you registered on the ORK']
            : [
                'detail' => 'Sent to new players, once ever, after ' . $after . ' without a park sign-in.',
                'reason' => 'you registered on the ORK and haven\'t signed in at a park for ' . $after,
            ]);
    }

    /**
     * Start a custom email, as a draft that is not sent.
     *
     * @param string $copy an existing email to start from, or ''
     *
     * @return string|null its type, or null when it could not be made
     */
    public function Create(string $name, string $copy, int $uid): ?string
    {
        $from = $copy === '' ? null : $this->Load($copy);
        if ($copy !== '' && $from === null) {
            return null;
        }
        $design = self::Clean(['name' => $name] + ($from['draft'] ?? [
            'trigger' => 'lapsed',
            'days'    => 21,
            'subject' => '',
            'preview' => '',
            'blocks'  => [
                ['type' => 'banner', 'heading' => 'Hail, {{persona}}!', 'text' => ''],
                ['type' => 'text', 'heading' => '', 'text' => ''],
                ['type' => 'schedule', 'heading' => 'Next at {{park}}'],
                ['type' => 'signoff', 'text' => 'See you on the field!'],
            ],
        ]));
        if ($design['name'] === '') {
            return null;
        }
        $type = 'custom_' . bin2hex(random_bytes(6));

        return $this->insert($type, false, $design, $uid) ? $type : null;
    }

    /**
     * Save a draft. What is being sent does not change.
     *
     * @param int                  $revision the revision the editor started from
     * @param array<string, mixed> $input
     *
     * @return int|null the new revision, or null when someone else has saved since
     */
    public function Save(string $type, int $revision, array $input, int $uid): ?int
    {
        $email = $this->Load($type);
        if ($email === null || $email['revision'] !== $revision) {
            return null;
        }
        $design = self::Clean($input);
        if ($email['builtin']) {
            // What these are for is fixed: only the days can change.
            $design['name'] = $email['published']['name'];
            $design['trigger'] = $email['published']['trigger'];
        } elseif ($email['published'] !== null) {
            // Players have already received it for this reason.
            $design['trigger'] = $email['published']['trigger'];
        }
        if ($revision === 0) {
            return $this->insert($type, $email['live'], $design, $uid) ? 1 : null;
        }

        return $this->change($type, $revision, 'draft = :draft', ['draft' => json_encode($design)], $uid);
    }

    /**
     * Send the saved draft from now on. Also turns a stopped email back on.
     *
     * @return array{revision: int|null, problems: list<array{block: int, text: string}>} revision is null when nothing changed
     */
    public function Publish(string $type, int $revision, int $uid): array
    {
        $email = $this->Load($type);
        if ($email === null || $email['revision'] !== $revision) {
            return ['revision' => null, 'problems' => []];
        }
        $problems = self::Problems($email['draft']);
        if ($problems !== []) {
            return ['revision' => null, 'problems' => $problems];
        }
        if ($revision === 0 && !$this->insert($type, true, $email['draft'], $uid)) {
            return ['revision' => null, 'problems' => []];
        }
        // An unedited built-in stays NULL, so it follows later releases.
        $published = $email['draft'] == (self::defaults()[$type] ?? null) ? null : json_encode($email['draft']);
        $next = $this->change($type, max(1, $revision), 'live = 1, published = :published, published_at = NOW()', ['published' => $published], $uid);
        if ($next !== null) {
            $this->audit(__FUNCTION__, $type, $email['live'] ? $email['published'] : null, $email['draft'], $uid);
        }

        return ['revision' => $next, 'problems' => []];
    }

    /** Stop sending an email. Copies already queued are not sent if it is optional. */
    public function Stop(string $type, int $revision, int $uid): ?int
    {
        $email = $this->Load($type);
        if ($email === null || $email['revision'] !== $revision || !$email['live']) {
            return null;
        }
        if ($revision === 0) {
            $next = $this->insert($type, false, $email['draft'], $uid) ? 1 : null;
        } else {
            $next = $this->change($type, $revision, 'live = 0', [], $uid);
        }
        if ($next !== null) {
            $this->audit(__FUNCTION__, $type, $email['published'], null, $uid);
        }

        return $next;
    }

    /** Delete a custom email that was never published. */
    public function Delete(string $type): bool
    {
        $email = $this->Load($type);
        if ($email === null || $email['builtin'] || $email['published'] !== null) {
            return false;
        }
        $this->db->Clear();
        $this->db->type = $type;
        $ok = $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'email_design WHERE type = :type AND published IS NULL');
        $this->db->Clear();

        return $ok;
    }

    /**
     * What the editor sent, reduced to what a design may hold.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public static function Clean(array $input): array
    {
        $trigger = $input['trigger'] ?? '';
        $design = [
            'name'    => self::str($input, 'name', 80, true),
            'trigger' => is_string($trigger) && isset(self::TRIGGERS[$trigger]) ? $trigger : 'lapsed',
            'days'    => max(self::MIN_DAYS, min(self::MAX_DAYS, is_numeric($input['days'] ?? null) ? (int) $input['days'] : 21)),
            'subject' => self::str($input, 'subject', 200, true),
            'preview' => self::str($input, 'preview', 200, true),
            'blocks'  => [],
        ];
        foreach (array_slice(self::rows($input['blocks'] ?? null), 0, self::MAX_BLOCKS) as $in) {
            $type = is_string($in['type'] ?? null) ? $in['type'] : '';
            if (!isset(self::BLOCKS[$type])) {
                continue;
            }
            $block = ['type' => $type];
            foreach (self::BLOCKS[$type] as $field => $max) {
                $block[$field] = self::str($in, $field, $max, $field !== 'text');
            }
            if ($type === 'steps') {
                $block['items'] = [];
                foreach (array_slice(self::rows($in['items'] ?? null), 0, self::MAX_ITEMS) as $item) {
                    $block['items'][] = ['title' => self::str($item, 'title', 150, true), 'text' => self::str($item, 'text', 1000, false)] + self::condition($item);
                }
            }
            if ($type === 'text') {
                $block['shade'] = !empty($in['shade']);
            }
            $design['blocks'][] = $block + self::condition($in);
        }

        return $design;
    }

    /**
     * What has to be put right before a design can be sent. block is its position,
     * or -1 for the settings above the blocks.
     *
     * @param array<string, mixed> $design Clean()
     *
     * @return list<array{block: int, text: string}>
     */
    public static function Problems(array $design): array
    {
        $out = [];
        $add = static function (int $block, string ...$texts) use (&$out): void {
            foreach ($texts as $text) {
                $out[] = ['block' => $block, 'text' => $text];
            }
        };
        if ($design['name'] === '') {
            $add(-1, 'Give the email a name.');
        }
        if ($design['subject'] === '') {
            $add(-1, 'Write a subject.');
        }
        $add(-1, ...EmailRender::problems($design['subject']), ...EmailRender::problems($design['preview']));
        $body = false;
        foreach ($design['blocks'] as $i => $block) {
            $body = $body || ($block['type'] !== 'banner' && $block['type'] !== 'signoff');
            foreach (['heading', 'text', 'label', 'alt'] as $field) {
                $add($i, ...EmailRender::problems($block[$field] ?? ''));
            }
            switch ($block['type']) {
                case 'banner':
                case 'text':
                    if ($block['heading'] === '' && $block['text'] === '') {
                        $add($i, 'This block is empty.');
                    }
                    break;
                case 'signoff':
                    if ($block['text'] === '') {
                        $add($i, 'This block is empty.');
                    }
                    break;
                case 'steps':
                    if ($block['items'] === []) {
                        $add($i, 'Add a step.');
                    }
                    foreach ($block['items'] as $n => $item) {
                        if ($item['title'] === '' && $item['text'] === '') {
                            $add($i, 'Step ' . ($n + 1) . ' is empty.');
                        }
                        $add($i, ...EmailRender::problems($item['title']), ...EmailRender::problems($item['text']));
                    }
                    break;
                case 'button':
                    if ($block['label'] === '') {
                        $add($i, 'Write what the button says.');
                    }
                    if (!EmailRender::isUrl($block['url'])) {
                        $add($i, 'The button needs a link starting with https://, or a link tag.');
                    }
                    break;
                case 'image':
                    if (stripos($block['url'], 'https://') !== 0 || !EmailRender::isUrl($block['url'])) {
                        $add($i, 'The image needs an address starting with https://.');
                    }
                    if ($block['alt'] === '') {
                        $add($i, 'Describe the image, for people who can\'t see it.');
                    }
                    break;
            }
        }
        if (!$body) {
            $add(-1, 'Add something between the banner and the closing line.');
        }
        if ($out === [] && strlen(EmailRender::Compose($design, ParkEmail::Sample() + ['self' => true])['html']) > self::MAX_HTML) {
            $add(-1, 'This is too long: Gmail would cut it off.');
        }

        return $out;
    }

    /**
     * A design filled in for the editor's preview, footer included.
     *
     * @param array<string, mixed> $input what the editor holds, saved or not
     * @param string               $as    a sample ('self', 'officer', 'bare') or a player's id
     * @param int                  $uid   whose profile the footer's links open
     *
     * @return array{subject: string, preview: string, html: string, text: string, tags: array<string, string>,
     *               problems: list<array{block: int, text: string}>}|null null when there is nobody to fill it in with
     */
    public function Preview(string $type, array $input, string $as, int $uid): ?array
    {
        $email = $this->Load($type);
        $w = ctype_digit($as) ? $this->player((int) $as) : self::sample($as);
        if ($email === null || $w === null) {
            return null;
        }
        $design = self::Clean($input);
        $message = EmailRender::Compose($design, $w);
        $prefs = UIR . 'Player/profile/' . $uid . '&email_preferences=1';
        if ($email['essential']) {
            $notice = EmailPreference::Notice($type);
            $footer = ['html' => EmailPreference::EssentialHtml($notice), 'text' => EmailPreference::EssentialText($notice)];
        } else {
            $footer = EmailPreference::OptionalFooter(self::Preference($design)['reason'], $prefs, $prefs);
        }
        $tags = EmailRender::values($w);

        return [
            'subject'  => $message['subject'],
            'preview'  => EmailRender::line($design['preview'], $tags),
            'html'     => str_replace(MailQueue::FOOTER, $footer['html'], $message['html']),
            'text'     => $message['text'] . $footer['text'],
            'tags'     => $tags,
            'problems' => self::Problems($design),
        ];
    }

    /**
     * Send what the editor holds to the admin's own address, as it would look to a player.
     *
     * @param array<string, mixed> $input
     *
     * @return string '' when it was sent, or what went wrong
     */
    public function Test(string $type, array $input, string $as, int $uid): string
    {
        $message = $this->Preview($type, $input, $as, $uid);
        if ($message === null) {
            return 'That player could not be read.';
        }
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $uid);
        $to = $row && $row->Next() ? trim((string) $row->email) : '';
        $this->db->Clear();
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return 'Your own account has no email address to send it to.';
        }
        $mail = new Mail();
        $sent = $mail->send($to, '[Test] ' . $message['subject'], $message['html'], $message['text']);
        if (!$sent) {
            error_log('Email Designer test not sent: ' . $mail->error());
        }
        $mail->close();

        return $sent ? '' : 'The mail server did not accept it. The details are in the server log.';
    }

    /** @return array<string, mixed>|null */
    private function player(int $mundaneId): ?array
    {
        $data = ParkEmail::Data($mundaneId, date('Y-m-d', strtotime('+1 day')));
        if ($data === null) {
            return null;
        }
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT self_registered FROM ' . DB_PREFIX . 'new_player_email WHERE mundane_id = ' . $mundaneId);
        $self = $row && $row->Next() && (int) $row->self_registered === 1;
        $this->db->Clear();

        return $data + ['self' => $self];
    }

    /** @return array<string, mixed>|null */
    private static function sample(string $as): ?array
    {
        $w = ParkEmail::Sample();
        if ($as === 'officer') {
            return ['waivered' => true] + $w + ['self' => false];
        }
        if ($as === 'bare') {
            $w['days'] = $w['officers'] = [];
            $w['park'] = ['address' => '', 'map' => '', 'website' => '', 'directions' => ''] + $w['park'];
        }

        return $as === 'self' || $as === 'bare' ? $w + ['self' => true] : null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function defaults(): array
    {
        return array_map(self::Clean(...), EmailDesignDefaults::All());
    }

    public static function isCustom(string $type): bool
    {
        return preg_match('/^custom_[a-f0-9]{12}$/', $type) === 1;
    }

    /** @return array{when?: string} */
    private static function condition(array $in): array
    {
        $when = $in['when'] ?? '';

        return is_string($when) && $when !== '' && isset(EmailRender::WHEN[$when]) ? ['when' => $when] : [];
    }

    /** @return list<array<string, mixed>> */
    private static function rows($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function str(array $in, string $key, int $max, bool $oneLine): string
    {
        $value = is_scalar($in[$key] ?? null) ? mb_scrub((string) $in[$key], 'UTF-8') : '';
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace($oneLine ? '/\s*[\x00-\x1F\x7F]+\s*/u' : '/[\x00-\x08\x0B-\x1F\x7F]+/u', $oneLine ? ' ' : '', $value);

        return mb_substr(trim($value), 0, $max);
    }

    /** @return array<string, mixed>|null null when it cannot be read */
    private static function decode(string $json): ?array
    {
        $design = $json === '' ? null : json_decode($json, true);

        return is_array($design) ? self::Clean($design) : null;
    }

    /** @return array{updated_by: int, updated_at: string, published_at: string} */
    private static function when(?array $row): array
    {
        return [
            'updated_by'   => $row['updated_by'] ?? 0,
            'updated_at'   => $row['updated_at'] ?? '',
            'published_at' => $row['published_at'] ?? '',
        ];
    }

    private function insert(string $type, bool $live, array $design, int $uid): bool
    {
        $draft = (string) json_encode($design);
        $this->db->Clear();
        $this->db->type = $type;
        $this->db->live = (int) $live;
        $this->db->draft = $draft;
        $this->db->updated_by = $uid;
        $ok = $this->db->ExecuteChecked(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'email_design (type, live, draft, updated_by, updated_at)'
            . ' VALUES (:type, :live, :draft, :updated_by, NOW())'
        );

        return $ok && $this->at($type, 1, $uid);
    }

    /**
     * Change a row that is still at $revision, moving it to the next.
     *
     * @param array<string, string|null> $values
     */
    private function change(string $type, int $revision, string $set, array $values, int $uid): ?int
    {
        $this->db->Clear();
        foreach ($values + ['type' => $type, 'revision' => $revision, 'updated_by' => $uid] as $name => $value) {
            $this->db->$name = $value;
        }
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'email_design SET ' . $set . ', revision = revision + 1, updated_by = :updated_by, updated_at = NOW()'
            . ' WHERE type = :type AND revision = :revision'
        );

        return $ok && $this->at($type, $revision + 1, $uid) ? $revision + 1 : null;
    }

    /** Whether the row is now at $revision by this person: the query does not say how many rows it changed. */
    private function at(string $type, int $revision, int $uid): bool
    {
        $this->db->Clear();
        $this->db->type = $type;
        $row = $this->db->DataSet('SELECT revision, updated_by FROM ' . DB_PREFIX . 'email_design WHERE type = :type');
        $at = $row && $row->Next() && (int) $row->revision === $revision && (int) $row->updated_by === $uid;
        $this->db->Clear();

        return $at;
    }

    private function audit(string $call, string $type, ?array $before, ?array $after, int $uid): void
    {
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . $call, ['type' => $type, 'by_whom_id' => $uid], 'EmailDesign', 0, $before, $after);
    }
}
