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
    /**
     * What each block holds: field => longest text allowed. 'when' is on every
     * block; choices are in CHOICES and what 'items' hold is in ITEMS.
     */
    public const BLOCKS = [
        'banner'   => ['heading' => 150, 'text' => 2000],
        'text'     => ['heading' => 150, 'text' => 10000],
        'big'      => ['text' => 300],
        'button'   => ['label' => 60, 'url' => 500, 'label2' => 60, 'url2' => 500],
        'image'    => ['url' => 500, 'alt' => 200, 'link' => 500],
        'columns'  => ['heading' => 150],
        'steps'    => ['heading' => 150],
        'list'     => ['heading' => 150, 'text' => 1000, 'empty' => 300],
        'schedule' => ['heading' => 150],
        'officers' => ['text' => 1000],
        'divider'  => [],
        'signoff'  => ['text' => 300],
    ];

    /** What the items of a block hold, as in BLOCKS. */
    public const ITEMS = [
        'steps'   => ['title' => 150, 'text' => 1000],
        'columns' => ['image' => 500, 'title' => 150, 'text' => 2000, 'label' => 60, 'url' => 500],
    ];

    private const BACK = ['' => 'Same as the block above', 'white' => 'New section, white', 'shade' => 'New section, shaded', 'dark' => 'New section, banner color'];
    private const ALIGN = ['' => 'Left', 'center' => 'Center'];

    /** Fields with a fixed set of answers: value => label. The first is what a new block gets. */
    public const CHOICES = [
        'banner'   => ['logo' => ['amtgard' => 'The Amtgard phoenix', 'park' => 'Their park\'s heraldry', 'kingdom' => 'Their kingdom\'s heraldry', 'none' => 'None']],
        'text'     => ['back' => self::BACK, 'align' => self::ALIGN],
        'big'      => ['back' => self::BACK, 'align' => self::ALIGN],
        'button'   => ['back' => self::BACK, 'align' => self::ALIGN],
        'image'    => ['size' => ['full' => 'Width of the text', 'small' => 'Small', 'edge' => 'Edge to edge'], 'back' => self::BACK, 'align' => self::ALIGN],
        'columns'  => ['across' => ['2' => 'Two across', '3' => 'Three across'], 'back' => self::BACK, 'align' => self::ALIGN],
        'steps'    => ['back' => self::BACK],
        'list'     => ['look' => ['cards' => 'Cards', 'plain' => 'Plain', 'bullets' => 'Bullets', 'numbers' => 'Numbers'], 'back' => self::BACK],
        'schedule' => ['back' => self::BACK],
        'officers' => ['back' => self::BACK],
        'divider'  => ['look' => ['line' => 'A line', 'space' => 'Empty space'], 'back' => self::BACK],
        'signoff'  => ['back' => self::BACK, 'align' => self::ALIGN],
    ];

    public const MAX_WHEN = 5;

    /** How many addresses one test can go to. */
    private const MAX_TESTS = 10;

    public const MAX_ROWS = 20;

    /** Widest an uploaded picture is kept: twice the email's width, for sharp screens. */
    private const IMAGE_WIDTH = 1200;

    public const MIN_DAYS = 7;
    public const MAX_DAYS = 180;

    private const MAX_BLOCKS = 60;
    public const MAX_ITEMS = 12;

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
                'essential' => EmailPreference::BuiltIn($type)['essential'] ?? false,
                'live'      => Ork3::$Lib->emailswitch->On($type),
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
                'live'      => $published !== null && Ork3::$Lib->emailswitch->On($type),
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
     * EmailPreference::TYPES. One that is turned off is kept, so the
     * unsubscribe links in messages already sent go on working.
     *
     * @return array<string, array<string, mixed>>
     */
    public function Types(): array
    {
        $out = [];
        foreach ($this->All() as $type => $email) {
            if ($email['published'] !== null) {
                $out[$type] = ['essential' => $email['essential']] + self::Preference($email['published']);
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
        $builtin = EmailPreference::BuiltIn($design['trigger']);
        if (EmailMoment::isMailing($design['trigger'])) {
            return ['label' => $builtin['label'], 'detail' => $builtin['detail'], 'reason' => $builtin['reason']];
        }
        $time = $design['days'] % 7 === 0 ? $design['days'] / 7 . ' week' : $design['days'] . ' day';
        $time .= $time === '1 week' ? '' : 's';
        [$detail, $reason] = match ($design['trigger']) {
            'registered'   => ['Sent once, when your account is created.', 'you registered on the ORK'],
            'after'        => ['Sent to new players once, ' . $time . ' after registering.', 'you registered on the ORK ' . $time . ' ago'],
            'lapsed'       => [
                'Sent to new players, once ever, after ' . $time . ' without a park sign-in.',
                'you registered on the ORK and haven\'t signed in at a park for ' . $time,
            ],
            default        => [EmailMoment::Get($design['trigger'])['label'] . '.', 'you have an account on the ORK'],
        };

        return ['label' => $design['name'], 'detail' => $detail, 'reason' => $reason];
    }

    /**
     * Start a custom email, as a draft that is not sent.
     *
     * @param string $from a layout from EmailDesignDefaults::Starters, or an existing email to copy
     *
     * @return string|null its type, or null when it could not be made
     */
    public function Create(string $name, string $from, int $uid): ?string
    {
        $start = EmailDesignDefaults::Starters()[$from][1] ?? $this->Load($from)['draft'] ?? null;
        if ($start === null) {
            return null;
        }
        if (!EmailMoment::Get($start['trigger'])['custom']) {
            $start['trigger'] = 'announcement';
        }
        $design = self::Clean(['name' => $name] + $start);
        if ($design['name'] === '') {
            return null;
        }
        $type = 'custom_' . bin2hex(random_bytes(6));

        return $this->insert($type, $design, $uid) ? $type : null;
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
        } elseif ($email['published'] !== null || !EmailMoment::Get($design['trigger'])['custom']) {
            // Players have already received it for this reason.
            $design['trigger'] = ($email['published'] ?? $email['draft'])['trigger'];
        }
        if ($revision === 0) {
            return $this->insert($type, $design, $uid) ? 1 : null;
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
        $problems = EmailMoment::isMailing($email['draft']['trigger'])
            ? [['block' => -1, 'text' => 'Choose who gets this instead of publishing it.']] : self::Problems($email['draft']);
        if ($problems !== []) {
            return ['revision' => null, 'problems' => $problems];
        }
        if ($revision === 0 && !$this->insert($type, $email['draft'], $uid)) {
            return ['revision' => null, 'problems' => []];
        }
        // An unedited built-in stays NULL, so it follows later releases.
        $published = $email['draft'] == (self::defaults()[$type] ?? null) ? null : json_encode($email['draft']);
        $next = $this->change($type, max(1, $revision), 'published = :published, published_at = NOW()', ['published' => $published], $uid);
        if ($next !== null) {
            Ork3::$Lib->emailswitch->Set(0, $type, true, $uid);
            $this->audit(__FUNCTION__, $type, $email['live'] ? $email['published'] : null, $email['draft'], $uid);
        }

        return ['revision' => $next, 'problems' => []];
    }

    /** Delete a custom email that was never published or sent. */
    public function Delete(string $type): bool
    {
        $email = $this->Load($type);
        if ($email === null || $email['builtin'] || $email['published'] !== null || Ork3::$Lib->emailmailing->History($type) !== []) {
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
            'trigger' => is_string($trigger) && isset(EmailMoment::ALL[$trigger]) ? $trigger : 'lapsed',
            'days'    => max(self::MIN_DAYS, min(self::MAX_DAYS, is_numeric($input['days'] ?? null) ? (int) $input['days'] : 21)),
            'subject' => self::str($input, 'subject', 200, true),
            'preview' => self::str($input, 'preview', 200, true),
            'style'   => [],
            'blocks'  => [],
        ];
        $style = is_array($input['style'] ?? null) ? $input['style'] : [];
        foreach (EmailRender::STYLE as $part => $original) {
            $value = is_string($style[$part] ?? null) ? strtolower($style[$part]) : '';
            $ok = $part === 'font' ? in_array($value, ['classic', 'plain'], true) : preg_match('/^#[0-9a-f]{6}$/D', $value) === 1;
            $design['style'][$part] = $ok ? $value : $original;
        }
        foreach (array_slice(self::rows($input['blocks'] ?? null), 0, self::MAX_BLOCKS) as $in) {
            $type = is_string($in['type'] ?? null) ? $in['type'] : '';
            if (!isset(self::BLOCKS[$type])) {
                continue;
            }
            $block = ['type' => $type] + self::fields($in, self::BLOCKS[$type]);
            foreach (self::CHOICES[$type] as $field => $answers) {
                $value = is_scalar($in[$field] ?? null) ? (string) $in[$field] : '';
                $block[$field] = isset($answers[$value]) ? $value : (string) array_key_first($answers);
            }
            if (isset(self::ITEMS[$type])) {
                $block['items'] = [];
                foreach (array_slice(self::rows($in['items'] ?? null), 0, self::MAX_ITEMS) as $item) {
                    $block['items'][] = self::fields($item, self::ITEMS[$type]) + self::condition($item);
                }
            }
            if ($type === 'list') {
                $block['source'] = self::str($in, 'source', 40, true);
                $block['max'] = max(1, min(self::MAX_ROWS, is_numeric($in['max'] ?? null) ? (int) $in['max'] : 5));
            }
            $design['blocks'][] = $block + self::condition($in);
        }

        return $design;
    }

    /**
     * What has to be put right before a design can be sent. block is its position,
     * or -1 for the settings above the blocks.
     *
     * @param array<string, mixed>      $design Clean()
     * @param array<string, mixed>|null $moment EmailMoment::Get() of its trigger, unless given
     *
     * @return list<array{block: int, text: string}>
     */
    public static function Problems(array $design, ?array $moment = null): array
    {
        $moment ??= EmailMoment::Get($design['trigger']);
        $tags = EmailMoment::Tags($moment);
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
        $add(-1, ...self::textProblems($design['subject'], $tags), ...self::textProblems($design['preview'], $tags));
        $body = false;
        foreach ($design['blocks'] as $i => $block) {
            $body = $body || !in_array($block['type'], ['banner', 'signoff', 'divider'], true);
            $add($i, ...self::blockProblems($block, $moment, $tags));
        }
        if (!$body) {
            $add(-1, 'Add something besides the banner and the closing line.');
        }
        if ($out !== []) {
            return $out;
        }
        foreach (['self', 'officer', 'bare'] as $as) {
            $w = self::sample($as, $moment);
            $message = EmailRender::Compose($design, $w);
            if (strlen($message['html']) > self::MAX_HTML) {
                return [['block' => -1, 'text' => 'This is too long: Gmail would cut it off.']];
            }
            if (!self::Carries($message, $moment, $w['tags'])) {
                $names = array_map(static fn (array $set): string => '{{' . implode('}} or {{', $set) . '}}', $moment['requires']);

                return [['block' => -1, 'text' => 'This has to show ' . implode(' and ', $names) . ' to everyone, or it is no use to them.']];
            }
        }

        return [];
    }

    /**
     * What has to be put right in one block.
     *
     * @param array<string, mixed>                $block
     * @param array<string, mixed>                $moment
     * @param array<string, array<string, mixed>> $tags   EmailMoment::Tags()
     *
     * @return list<string>
     */
    private static function blockProblems(array $block, array $moment, array $tags): array
    {
        $out = [];
        $type = $block['type'];
        $check = static fn (string $text, array $item = []): array => self::textProblems($text, $tags, $item);
        $fields = $type === 'list' ? $moment['lists'][$block['source']][1] ?? null : [];
        if ($fields === null) {
            $out[] = 'Choose what to list.';
            $fields = [];
        }
        array_push($out, ...$check($block['heading'] ?? ''), ...$check($block['text'] ?? '', $fields), ...$check($block['label'] ?? ''));
        array_push($out, ...$check($block['label2'] ?? ''), ...$check($block['alt'] ?? ''), ...$check($block['empty'] ?? ''));
        array_push($out, ...self::conditionProblems($block, $tags));
        if (in_array($type, ['banner', 'text', 'big', 'signoff', 'list'], true) && ($block['heading'] ?? '') === '' && $block['text'] === '') {
            $out[] = 'This block is empty.';
        }
        if ($type === 'button') {
            if ($block['label'] === '') {
                $out[] = 'Write what the button says.';
            }
            array_push($out, ...self::urlProblems('The button', $block['url'], $tags['links']));
            if ($block['label2'] !== '' || $block['url2'] !== '') {
                array_push($out, ...self::urlProblems('The second button', $block['url2'], $tags['links']));
            }
            if ($block['label2'] === '' && $block['url2'] !== '') {
                $out[] = 'Write what the second button says.';
            }
        }
        if ($type === 'image') {
            array_push($out, ...self::imageProblems($block['url'], $tags['images']));
            if ($block['alt'] === '') {
                $out[] = 'Describe the image, for people who can\'t see it.';
            }
            if ($block['link'] !== '') {
                array_push($out, ...self::urlProblems('The image', $block['link'], $tags['links']));
            }
        }
        if (isset($block['items'])) {
            $one = $type === 'steps' ? 'Step ' : 'Column ';
            if ($block['items'] === []) {
                $out[] = $type === 'steps' ? 'Add a step.' : 'Add a column.';
            }
            foreach ($block['items'] as $n => $item) {
                if (implode('', array_filter($item, 'is_string')) === '') {
                    $out[] = $one . ($n + 1) . ' is empty.';
                }
                array_push($out, ...$check($item['title']), ...$check($item['text']), ...$check($item['label'] ?? ''));
                array_push($out, ...self::conditionProblems($item, $tags));
                if (($item['image'] ?? '') !== '') {
                    array_push($out, ...self::imageProblems($item['image'], $tags['images']));
                }
                if (($item['url'] ?? '') !== '' || ($item['label'] ?? '') !== '') {
                    array_push($out, ...self::urlProblems($one . ($n + 1) . '\'s link', $item['url'], $tags['links']));
                }
            }
        }

        return $out;
    }

    /**
     * Whether a message shows what its moment requires, in both of its versions.
     *
     * @param array{html: string, text: string} $message
     * @param array<string, mixed>              $moment EmailMoment::Get()
     * @param array<string, string>             $tags   the moment's tags as filled in
     */
    public static function Carries(array $message, array $moment, array $tags): bool
    {
        foreach ($moment['requires'] as $set) {
            $values = array_filter(array_map(static fn (string $t): string => $tags[$t] ?? '', $set), 'strlen');
            foreach ([html_entity_decode($message['html'], ENT_QUOTES, 'UTF-8'), $message['text']] as $part) {
                if (array_filter($values, static fn (string $v): bool => str_contains($part, $v)) === []) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Keep a picture for use in emails.
     *
     * @return array{url: string, error: string}
     */
    public static function Image(string $path): array
    {
        $info = is_file($path) && filesize($path) <= 8 * 1024 * 1024 ? @getimagesize($path) : false;
        $read = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_GIF => 'imagecreatefromgif'][$info[2] ?? 0] ?? null;
        if ($read === null || $info[0] * $info[1] > 25000000) {
            return ['url' => '', 'error' => 'Choose a JPG, PNG or GIF of up to 8 MB and 25 megapixels.'];
        }
        // Drawn again rather than copied: smaller, and without anything hidden in the file.
        $image = @$read($path);
        if ($image !== false && $info[0] > self::IMAGE_WIDTH) {
            $image = imagescale($image, self::IMAGE_WIDTH);
        }
        $jpeg = $info[2] === IMAGETYPE_JPEG;
        ob_start();
        if ($image !== false) {
            imagesavealpha($image, true);
            $jpeg ? imagejpeg($image, null, 82) : imagepng($image);
        }
        $data = (string) ob_get_clean();
        $name = substr(hash('sha256', $data), 0, 32) . ($jpeg ? '.jpg' : '.png');
        $dir = DIR_ASSETS . 'email/';
        if ($data === '' || (!is_dir($dir) && !@mkdir($dir, 0775, true)) || @file_put_contents($dir . $name, $data) !== strlen($data)) {
            error_log('Email Designer image not stored in ' . $dir);

            return ['url' => '', 'error' => 'The image could not be stored.'];
        }

        return ['url' => HTTP_ASSETS . 'email/' . $name, 'error' => ''];
    }

    /**
     * @param array{tags: array<string, string>, links: array<string, string>, images: array<string, string>} $tags
     * @param array<string, string>                                                                           $item fields of the list it is written for
     *
     * @return list<string>
     */
    private static function textProblems(string $text, array $tags, array $item = []): array
    {
        $out = [];
        preg_match_all('/\{\{(.*?)\}\}/s', $text, $m);
        foreach (array_unique($m[1]) as $tag) {
            $name = preg_replace('/\|[^{}|]*$/', '', $tag);
            $field = str_starts_with($name, 'item.') ? substr($name, 5) : null;
            if ($field === null ? !isset($tags['tags'][$name]) && !isset($tags['links'][$name]) : !isset($item[$field])) {
                $out[] = '{{' . $tag . '}} is not a tag you can use here.';
            }
        }
        $left = (string) preg_replace('/\{\{.*?\}\}/s', '', $text);
        if (str_contains($left, '{{') || str_contains($left, '}}')) {
            $out[] = 'A tag is missing a {{ or }}.';
        }
        preg_match_all('/\[[^\]\n]+\]\(([^)\n]*)\)/', $text, $m);
        $links = $tags['links'];
        foreach (array_keys($item) as $field) {
            $links['item.' . $field] = '';
        }
        foreach (array_unique($m[1]) as $url) {
            if (!self::goesSomewhere($url, $links)) {
                $out[] = '"' . $url . '" is not a link. Use an address starting with https://, or a link tag.';
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function urlProblems(string $what, string $url, array $links): array
    {
        return self::goesSomewhere($url, $links) ? [] : [$what . ' needs a link starting with https://, or a link tag.'];
    }

    /** @return list<string> */
    private static function imageProblems(string $url, array $images): array
    {
        $ours = str_starts_with($url, HTTP_ASSETS) || stripos($url, 'https://') === 0 || str_starts_with($url, '{{');

        return $ours && self::goesSomewhere($url, $images) ? [] : ['Upload an image, or use an address starting with https://.'];
    }

    /** @param array<string, string> $names tags that are addresses */
    private static function goesSomewhere(string $url, array $names): bool
    {
        return preg_match('/^\{\{([\w.]+)\}\}$/', $url, $m) === 1 ? isset($names[$m[1]]) : EmailRender::isUrl($url);
    }

    /** @return list<string> */
    private static function conditionProblems(array $item, array $tags): array
    {
        foreach ($item['when'] ?? [] as $rule) {
            if (!isset(EmailRender::WHEN[$rule['if']]) && !isset($tags['tags'][$rule['if']]) && !isset($tags['links'][$rule['if']]) && !isset($tags['images'][$rule['if']])) {
                return ['Its "Show this" depends on something this email does not have.'];
            }
        }

        return [];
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
        $design = self::Clean($input);
        $moment = EmailMoment::Get($design['trigger']);
        // What the moment brings is made up, also for a real player: there is no award or code to show.
        $w = ctype_digit($as) ? $this->player((int) $as, $moment) : self::sample($as, $moment);
        if ($email === null || $w === null) {
            return null;
        }
        $message = EmailRender::Compose($design, $w);
        $prefs = UIR . 'Player/profile/' . $uid . '&email_preferences=1';
        if ($email['essential']) {
            $footer = EmailPreference::EssentialFooter($type);
        } else {
            $footer = EmailPreference::OptionalFooter(
                EmailPreference::BuiltIn($type)['reason'] ?? self::Preference($design)['reason'],
                $prefs,
                $prefs,
                $moment['mailing'] ? EmailMailing::POSTAL_ADDRESS : ''
            );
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
     * Send what the editor holds to a few addresses, as it would look to a player.
     * Each gets a message of its own, so nobody sees the others.
     *
     * @param array<string, mixed> $input
     * @param string               $to    addresses with commas between them
     *
     * @return array{error: string, sent: list<string>, failed: array<string, string>} error is set when
     *         nothing was tried; failed is address => what went wrong
     */
    public function Test(string $type, array $input, string $as, string $to, int $uid): array
    {
        $result = ['error' => '', 'sent' => [], 'failed' => []];
        $addresses = [];
        foreach (preg_split('/[\s,;]+/', $to, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                return ['error' => '"' . mb_strimwidth($address, 0, 80, '...') . '" is not an email address. Nothing was sent.'] + $result;
            }
            $addresses[strtolower($address)] = $address;
        }
        $message = $this->Preview($type, $input, $as, $uid);
        $result['error'] = match (true) {
            $addresses === []                     => 'Enter at least one email address.',
            count($addresses) > self::MAX_TESTS   => 'A test can go to ' . self::MAX_TESTS . ' addresses at most. Nothing was sent.',
            $message === null                     => 'That player could not be read.',
            !Mail::configured()                   => 'This server is not set up to send email.',
            default                               => '',
        };
        if ($result['error'] !== '') {
            return $result;
        }

        $mail = new Mail();
        $down = false;
        foreach ($addresses as $address) {
            $held = $down ? null : Ork3::$Lib->emailfeedback->State($address);
            if ($down) {
                $result['failed'][$address] = 'the mail server is not taking our mail';
            } elseif ($held !== null && ($held['bounce'] || $held['complaint'])) {
                $result['failed'][$address] = $held['bounce'] ? 'mail to this address bounces' : 'mail to this address was marked as spam';
            } elseif ($mail->send($address, '[Test] ' . $message['subject'], $message['html'], $message['text'])) {
                $result['sent'][] = $address;
            } else {
                error_log('Email Designer test not sent: ' . $mail->error());
                $down = $mail->failure() === Mail::FAIL_SERVICE;
                $result['failed'][$address] = $down ? 'the mail server is not taking our mail' : 'the mail server turned it away';
            }
        }
        $mail->close();
        // How many, not to whom: the audit log is kept for good.
        $this->audit(__FUNCTION__, $type, null, ['sent' => count($result['sent']), 'failed' => count($result['failed'])], $uid);

        return $result;
    }

    /** An admin's own address, to start the list of a test with, or ''. */
    public function OwnAddress(int $uid): string
    {
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $uid);

        return $row && $row->Next() ? trim((string) $row->email) : '';
    }

    /**
     * @param array<string, mixed> $moment
     *
     * @return array<string, mixed>|null
     */
    private function player(int $mundaneId, array $moment): ?array
    {
        $data = ParkEmail::Data($mundaneId);
        if ($data === null) {
            return null;
        }
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT self_registered FROM ' . DB_PREFIX . 'new_player_email WHERE mundane_id = ' . $mundaneId);
        $self = $row && $row->Next() && (int) $row->self_registered === 1;
        $this->db->Clear();

        return $data + EmailMoment::Sample($moment) + ['self' => $self];
    }

    /**
     * A made-up player: 'self' and 'officer' for how they registered, or 'bare' when nothing is known of their park.
     *
     * @param array<string, mixed> $moment EmailMoment::Get()
     *
     * @return array<string, mixed>|null
     */
    private static function sample(string $as, array $moment): ?array
    {
        if (!in_array($as, ['self', 'officer', 'bare'], true)) {
            return null;
        }
        $w = $moment['account'] ? ParkEmail::Blank() : ParkEmail::Sample();
        $w['self'] = $as !== 'officer';
        $w['waivered'] = $as === 'officer';
        if ($as === 'bare') {
            $w['days'] = $w['officers'] = $w['events'] = [];
            $w['park'] = ['address' => '', 'map' => '', 'website' => '', 'directions' => '', 'heraldry' => ''] + $w['park'];
        }

        return $w + EmailMoment::Sample($moment);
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

    /** @return array{when?: list<array<string, string>>} */
    private static function condition(array $in): array
    {
        $when = [];
        foreach (array_slice(self::rows($in['when'] ?? null), 0, self::MAX_WHEN) as $rule) {
            $if = is_string($rule['if'] ?? null) && preg_match('/^\w{1,40}$/D', $rule['if']) === 1 ? $rule['if'] : '';
            if ($if === '') {
                continue;
            }
            $clean = ['if' => $if];
            if (!isset(EmailRender::WHEN[$if])) {
                $clean['op'] = is_string($rule['op'] ?? null) && isset(EmailRender::COMPARE[$rule['op']]) ? $rule['op'] : 'set';
                if ($clean['op'] === 'is' || $clean['op'] === 'not') {
                    $clean['value'] = self::str($rule, 'value', 150, true);
                }
            }
            $when[] = $clean;
        }

        return $when === [] ? [] : ['when' => $when];
    }

    /**
     * @param array<string, int> $fields name => longest
     *
     * @return array<string, string>
     */
    private static function fields(array $in, array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $max) {
            $out[$field] = self::str($in, $field, $max, $field !== 'text');
        }

        return $out;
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

    private function insert(string $type, array $design, int $uid): bool
    {
        $draft = (string) json_encode($design);
        $this->db->Clear();
        $this->db->type = $type;
        $this->db->draft = $draft;
        $this->db->updated_by = $uid;
        $ok = $this->db->ExecuteChecked(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'email_design (type, draft, updated_by, updated_at)'
            . ' VALUES (:type, :draft, :updated_by, NOW())'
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
