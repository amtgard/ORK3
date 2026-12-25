<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP Brand Guidelines: each scope's brand (colours, fill, fonts, marks,
 * words, voice, rules) and the resolve that every other IMP module reads.
 *
 * Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
 * principality = (k,0), park = (k,p).
 *
 * Resolve (brand-design 4.3): identity (palette with its fill, each font,
 * taglines, primary mark) comes from the nearest contributing rung of the
 * ladder; guidance (hashtags, required lines, voice, rules, About) accumulates
 * down it, own first. A rung contributes while IMP is on for it; its ORK name
 * and ORK heraldry count whatever its switch. The floor is never empty: navy,
 * Open Sans, and the heraldry chain ending in the Amtgard phoenix.
 *
 * This file holds the reads, the element saves and resets with their change
 * log, the About draft, the suite provider hooks, the pure statics, the
 * marks (uploads through ImpBrandMedia, settings, removal), the public
 * switch and the file-serving rule.
 */
class ImpBrand
{
    use ImpDb;

    /** The suite provider declaration (go-live): Brand is shipped, its one page is the brand page. */
    public const SUITE_MODULE = 'brand';
    public const SUITE_PAGES = ['main' => ['label' => 'Brand', 'icon' => 'fa-palette', 'route' => 'ImpBrand/index']];

    public const CONTRACT = 1;
    public const FLOOR_HEX = '#14285a';
    public const MAX_COLORS = 6;
    public const MAX_MARKS = 6;          // uploaded marks per scope; the linked ORK heraldry is not counted
    public const MAX_TAGLINES = 3;
    public const MAX_HASHTAGS = 10;
    public const MAX_REQUIRED = 3;
    public const MAX_VOICE_WORDS = 5;
    public const MAX_RULES = 12;
    public const PLATFORMS = ['facebook', 'instagram', 'tiktok', 'x', 'youtube', 'discord', 'bluesky', 'threads'];
    public const CLEAR_SPACE = ['none' => 0.0, 'small' => 0.10, 'medium' => 0.20, 'large' => 0.33];
    public const MIN_PX = [32, 48, 64, 96, 128];
    public const MIN_IN = [0.5, 0.75, 1.0, 1.5, 2.0];
    /** The 35 brandable faces: every ImpBrandCore.FONTS entry with google === false. Parity-tested (section 9.2). */
    public const FONT_KEYS = ['open-sans', 'cinzel', 'cinzel-decorative', 'marcellus-sc', 'cormorant-unicase', 'eb-garamond',
        'im-fell', 'luxurious-roman', 'grenze', 'grenze-gotisch', 'pirata-one', 'texturina', 'black-chancery', 'medieval-sharp',
        'uncial-antiqua', 'fondamento', 'eagle-lake', 'kings', 'new-rocker', 'great-vibes', 'pinyon-script', 'alex-brush',
        'allura', 'mrs-saint-delafield', 'herr-von-muellerhoff', 'monsieur-la-doulaise', 'cedarville-cursive',
        'metamorphous', 'amarante', 'berkshire-swash', 'macondo', 'emilys-candy', 'mystery-quest', 'rye', 'creepster'];
    public const ELEMENTS = ['short_name', 'palette', 'fill', 'font_title', 'font_body', 'font_note', 'primary_mark',
        'taglines', 'hashtags', 'handles', 'website', 'about', 'required_lines', 'voice', 'rules'];
    public const RESETTABLE = ['palette', 'fill', 'font_title', 'font_body', 'taglines', 'primary_mark'];
    /** S7: hints offered to Amtgard-scope managers, never applied by the system. */
    public const STARTER_RULES = [
        ['kind' => 'do',   'text' => 'Write for newcomers: say "fighting practice", not "park day".'],
        ['kind' => 'do',   'text' => 'Say "foam weapons", not "boffers", in public posts.'],
        ['kind' => 'do',   'text' => 'Say when and where in the first line.'],
        ['kind' => 'dont', 'text' => "Don't use rank or award abbreviations without spelling them out once."],
    ];

    /** Labels of FONT_KEYS, as imp-fonts.js names them. */
    private const FONT_LABELS = [
        'open-sans' => 'Open Sans', 'cinzel' => 'Cinzel', 'cinzel-decorative' => 'Cinzel Decorative',
        'marcellus-sc' => 'Marcellus SC', 'cormorant-unicase' => 'Cormorant Unicase', 'eb-garamond' => 'EB Garamond',
        'im-fell' => 'IM Fell English', 'luxurious-roman' => 'Luxurious Roman', 'grenze' => 'Grenze', 'grenze-gotisch' => 'Grenze Gotisch',
        'pirata-one' => 'Pirata One', 'texturina' => 'Texturina', 'black-chancery' => 'Black Chancery',
        'medieval-sharp' => 'MedievalSharp', 'uncial-antiqua' => 'Uncial Antiqua', 'fondamento' => 'Fondamento',
        'eagle-lake' => 'Eagle Lake', 'kings' => 'Kings', 'new-rocker' => 'New Rocker', 'great-vibes' => 'Great Vibes',
        'pinyon-script' => 'Pinyon Script', 'alex-brush' => 'Alex Brush', 'allura' => 'Allura',
        'mrs-saint-delafield' => 'Mrs Saint Delafield', 'herr-von-muellerhoff' => 'Herr Von Muellerhoff',
        'monsieur-la-doulaise' => 'Monsieur La Doulaise', 'cedarville-cursive' => 'Cedarville Cursive',
        'metamorphous' => 'Metamorphous', 'amarante' => 'Amarante', 'berkshire-swash' => 'Berkshire Swash',
        'macondo' => 'Macondo', 'emilys-candy' => 'Emilys Candy', 'mystery-quest' => 'Mystery Quest', 'rye' => 'Rye',
        'creepster' => 'Creepster',
    ];

    private const PLATFORM_LABELS = [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'x' => 'X', 'youtube' => 'YouTube',
        'discord' => 'Discord', 'bluesky' => 'Bluesky', 'threads' => 'Threads', 'website' => 'Website',
    ];

    private const JSON_COLUMNS = ['palette_json', 'taglines_json', 'hashtags_json', 'handles_json', 'required_json',
        'voice_words_json', 'rules_json'];

    /**
     * Every mark upload carries this attestation (spec 5.4, Ruling R50):
     * marks are served to signed-out visitors and placed by Print Studio,
     * outside the library's no-minors and takedown rules.
     */
    public const MARK_ATTEST = 'This is not a photograph of people.';

    private const MARK_KINDS = ['logo', 'wordmark', 'icon', 'heraldry'];
    private const MARK_VERSIONS = ['full', 'dark', 'mono'];
    private const VERSION_WORDS = ['full' => 'full-color', 'dark' => 'for-dark-grounds', 'mono' => 'one-color'];
    private const AMTGARD_MARK_NAME = 'Amtgard phoenix';
    private const E_NO_MARK = 'That mark could not be found.';
    private const E_ORK_FULL = "The ORK heraldry's full-color image comes from the ORK profile.";
    private const E_MARK_SAVE = "The mark couldn't be saved. Please try again.";

    private const UNAVAILABLE = "This brand page isn't available.";

    private const PHOENIX = 'images/clippy_large.png';

    /** Request memo of built brands, keyed "$k:$p:$mode:$actor". Every write clears it. */
    private array $memo = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // =======================================================================
    // Reads
    // =======================================================================

    /**
     * The resolved brand (brand-design section 5, v: 1) for [k,p].
     * 'member': any role at the scope (NEED_VIEW); a failure envelope passes
     * through. 'public': no actor; the scope must exist, IMP must be on and the
     * scope's own brand page must be on.
     *
     * @return array{Status:int, Error:string, Brand?:array}
     */
    public function resolve(int $k, int $p, string $audience = 'member'): array
    {
        if ($audience === 'member') {
            $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
            if ((int) $chk['Status'] !== 0) {
                return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
            }
            return $this->ok(['Brand' => $this->built($k, $p, 'member')]);
        }
        if ($audience === 'public') {
            if (!$this->scopeExists($k, $p) || !$this->access()->isEnabled($k, $p)) {
                return $this->denied(self::UNAVAILABLE);
            }
            $row = $this->row(
                'SELECT public_on FROM ' . DB_PREFIX . 'imp_brand WHERE kingdom_id = :k AND park_id = :p',
                ['k' => $k, 'p' => $p]
            );
            if ($row === null || (int) $row['public_on'] !== 1) {
                return $this->denied(self::UNAVAILABLE);
            }
            return $this->ok(['Brand' => $this->built($k, $p, 'public')]);
        }
        return $this->fail('Unknown audience.');
    }

    /**
     * The Press Kit's actor-free view (Plan Ruling P18, spec 7.3). Stripped as
     * the public audience is, without needing the scope's own public switch;
     * keeps every enabled rung's non-internal uploaded marks, and each
     * sources[token] row is {name, publicOn}. Only ImpPressBrand and
     * ImpPressKit call this; no model or Ajax action offers it.
     *
     * @return array{Status:int, Error:string, Brand?:array}
     */
    public function pressView(int $k, int $p): array
    {
        if (!$this->scopeExists($k, $p) || !$this->access()->isEnabled($k, $p)) {
            return $this->denied(self::UNAVAILABLE);
        }
        return $this->ok(['Brand' => $this->built($k, $p, 'press')]);
    }

    /**
     * Go-live facts for the Press Kit checklist. No actor check, no envelope.
     * HasAbout: the scope's own about_short is not empty. HasMark: ORK heraldry
     * on file, or an own uploaded mark that is active, not internal and has a
     * full-color file. An unknown scope answers false / false.
     *
     * @return array{HasAbout:bool, HasMark:bool}
     */
    public function ownFacts(int $k, int $p): array
    {
        if (!$this->scopeExists($k, $p)) {
            return ['HasAbout' => false, 'HasMark' => false];
        }
        $px = DB_PREFIX;
        $row = $this->row("SELECT about_short FROM {$px}imp_brand WHERE kingdom_id = :k AND park_id = :p", ['k' => $k, 'p' => $p]);
        $hasAbout = $row !== null && trim((string) $row['about_short']) !== '';
        $hasMark = $this->orkHeraldry($k, $p) !== null;
        if (!$hasMark) {
            $hasMark = $this->row(
                "SELECT 1 AS hit FROM {$px}imp_brand_mark m
                   JOIN {$px}imp_brand_mark_file f ON f.imp_brand_mark_id = m.imp_brand_mark_id AND f.version = 'full'
                  WHERE m.kingdom_id = :k AND m.park_id = :p AND m.source = 'upload'
                    AND m.status = 'active' AND m.internal = 0
                  LIMIT 1",
                ['k' => $k, 'p' => $p]
            ) !== null;
        }
        return ['HasAbout' => $hasAbout, 'HasMark' => $hasMark];
    }

    /**
     * The scope's own raw values for the editors. Managers only.
     *
     * @return array{Status:int, Error:string, Own?:array}
     */
    public function own(int $k, int $p): array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        $row = $this->brandRows([[$k, $p]])[self::key($k, $p)] ?? null;
        $d = self::decodeRow($row);
        $marks = [];
        foreach ($this->loadMarks([[$k, $p]])[self::key($k, $p)] ?? [] as $m) {
            $marks[] = [
                'id' => $m['id'],
                'source' => $m['source'],
                'name' => $m['name'],
                'kind' => $m['kind'],
                'clearSpace' => $m['clearSpaceKey'],
                'minPx' => $m['minPx'],
                'minIn' => $m['minIn'],
                'blazon' => $m['blazon'],
                'internal' => $m['internal'],
                'versions' => $m['versions'],
            ];
        }
        $state = $this->publicState($k, $p);
        return $this->ok(['Own' => [
            'shortName' => $d['short_name'],
            'palette' => array_map(static fn (array $c) => [
                'key' => $c['key'], 'name' => $c['name'], 'hex' => $c['hex'], 'role' => $c['role'], 'print' => $c['print'],
            ], $d['palette']),
            'fill' => $d['fill'],
            'fontTitle' => $d['title_font'],
            'fontBody' => $d['body_font'],
            'fontNote' => $d['font_note'],
            'primary' => ['kind' => $d['primary_kind'], 'id' => $d['primary_mark_id']],
            'taglines' => $d['taglines'],
            'hashtags' => $d['hashtags'],
            'handles' => $d['handles'],
            'website' => $d['website'],
            'about' => ['one' => $d['about_one'], 'short' => $d['about_short'], 'long' => $d['about_long']],
            'requiredLines' => $d['required'],
            'voice' => ['words' => $d['voice_words'], 'note' => $d['voice_note'], 'internal' => $d['voice_internal'], 'below' => $d['voice_below']],
            'rules' => $d['rules'],
            'marks' => $marks,
            'hasOrkHeraldry' => $this->orkHeraldry($k, $p) !== null,
            'public' => ['on' => $state['On'], 'listed' => $state['Listed'], 'url' => $state['Url']],
        ]]);
    }

    /** True when the scope has saved any brand value or active uploaded mark of its own. No actor check. */
    public function hasOwn(int $k, int $p): bool
    {
        $row = $this->brandRows([[$k, $p]])[self::key($k, $p)] ?? null;
        $marks = $this->loadMarks([[$k, $p]])[self::key($k, $p)] ?? [];
        return self::ownFlags(self::decodeRow($row), $marks)['any'];
    }

    /**
     * @return array{On:bool, Listed:bool, Url:string}  No actor check. On is
     * false whenever IMP is off for the scope; Listed is false while On is.
     */
    public function publicState(int $k, int $p): array
    {
        $off = ['On' => false, 'Listed' => false, 'Url' => ''];
        if ($k < 0 || $p < 0) {
            return $off;
        }
        $row = $this->row(
            'SELECT public_on, public_listed FROM ' . DB_PREFIX . 'imp_brand WHERE kingdom_id = :k AND park_id = :p',
            ['k' => $k, 'p' => $p]
        );
        if ($row === null || (int) $row['public_on'] !== 1 || !$this->access()->isEnabled($k, $p)) {
            return $off;
        }
        return [
            'On' => true,
            'Listed' => (int) $row['public_listed'] === 1,
            'Url' => ImpSuite::publicUrl('ImpBrand/public/' . ImpAccess::scopeToken($k, $p)),
        ];
    }

    /**
     * The scope's change log, newest first. Managers only.
     *
     * @return array{Status:int, Error:string, Entries?:list<array{at:string, persona:string, element:string, summary:string, before:string, after:string}>}
     */
    public function log(int $k, int $p, int $limit = 50): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $limit = max(1, min(200, $limit));
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT l.created_at, COALESCE(m.persona, '') AS persona, l.element, l.summary, l.before_json, l.after_json
               FROM {$px}imp_brand_log l
               LEFT JOIN {$px}mundane m ON m.mundane_id = l.actor_id
              WHERE l.kingdom_id = :k AND l.park_id = :p
              ORDER BY l.imp_brand_log_id DESC
              LIMIT {$limit}",
            ['k' => $k, 'p' => $p]
        );
        $entries = [];
        foreach ($rows as $r) {
            $entries[] = [
                'at' => (string) $r['created_at'],
                'persona' => (string) $r['persona'],
                'element' => (string) $r['element'],
                'summary' => (string) $r['summary'],
                'before' => (string) $r['before_json'],
                'after' => (string) $r['after_json'],
            ];
        }
        return $this->ok(['Entries' => $entries]);
    }

    /**
     * S1: a starter About for a park. Base: "{park} is a chapter of the
     * {kingdom} of Amtgard, a live-action combat and fantasy game." then
     * " We meet {days} at {place}." when the park has in-person park days,
     * then " Newcomers are welcome." Loaner is the optional sentence the
     * editor's checkbox adds. Parks only (Status 1); managers only.
     *
     * @return array{Status:int, Error:string, Base?:string, Loaner?:string}
     */
    public function draftAbout(int $k, int $p): array
    {
        if ($p <= 0) {
            return $this->fail('An About draft is written for parks only.');
        }
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $px = DB_PREFIX;
        $text = $this->names($k, $p)['fullName'] . ' is a chapter of the ' . $this->names($k, 0)['fullName']
            . ' of Amtgard, a live-action combat and fantasy game.';

        $days = [];
        $rows = $this->rows(
            "SELECT week_day, time FROM {$px}parkday
              WHERE park_id = :p AND online = 0 AND week_day <> 'None'
              ORDER BY FIELD(week_day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), time",
            ['p' => $p]
        );
        foreach ($rows as $r) {
            $t = strtotime('2000-01-01 ' . (string) $r['time']);
            $phrase = $r['week_day'] . 's' . ($t !== false ? ' at ' . date('g:i A', $t) : '');
            $days[$phrase] = true;
        }
        if ($days !== []) {
            $list = array_keys($days);
            $last = array_pop($list);
            $when = $list === [] ? $last : implode(', ', $list) . ' and ' . $last;
            $park = $this->row("SELECT city, province FROM {$px}park WHERE park_id = :p", ['p' => $p]) ?? [];
            $place = implode(', ', array_filter(
                [self::str($park['city'] ?? ''), self::str($park['province'] ?? '')],
                static fn (string $s) => $s !== ''
            ));
            $text .= ' We meet ' . $when . ($place !== '' ? ' at ' . $place : '') . '.';
        }
        $text .= ' Newcomers are welcome.';
        return $this->ok(['Base' => $text, 'Loaner' => ' Loaner gear is available.']);
    }

    // =======================================================================
    // Writes
    // =======================================================================

    /** Plain words for each element in log summaries. */
    private const ELEMENT_WORDS = [
        'short_name' => 'the short name', 'palette' => 'the colors', 'fill' => 'the fill', 'font_title' => 'the title font',
        'font_body' => 'the body font', 'font_note' => 'the font note', 'primary_mark' => 'the primary mark',
        'taglines' => 'the taglines', 'hashtags' => 'the hashtags', 'handles' => 'the accounts', 'website' => 'the website',
        'about' => 'the About text', 'required_lines' => 'the required lines', 'voice' => 'the voice',
        'rules' => "the do and don't rules",
    ];

    private const SHAPE_ERROR = "That value can't be saved.";

    /**
     * Save one element of the scope's own brand (brand-design 4.2 element
     * table; about is {one, short, long}). Managers of [k,p] with IMP on.
     * A value equal to the stored one answers ok and writes nothing; a
     * change is one UPDATE (rev + 1) and one log row, in one transaction.
     *
     * @param mixed $value decoded JSON, shape per element
     * @return array{Status:int, Error:string, Element?:string, Summary?:string}
     */
    public function save(int $k, int $p, string $element, $value): array
    {
        if (!in_array($element, self::ELEMENTS, true)) {
            return $this->fail('Unknown brand element.');
        }
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        return $this->write($k, $p, $element, $value, false);
    }

    /** Clears the scope's own value of a RESETTABLE element so the ancestor's applies again. */
    public function reset(int $k, int $p, string $element): array
    {
        if (!in_array($element, self::RESETTABLE, true)) {
            return $this->fail("That part of the brand can't be reset.");
        }
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $empty = match ($element) {
            'fill' => null,
            'font_title', 'font_body' => '',
            'primary_mark' => ['kind' => 'auto', 'id' => 0],
            default => [],
        };
        return $this->write($k, $p, $element, $empty, true);
    }

    // =======================================================================
    // Marks (brand-design 4.2 "Marks")
    // =======================================================================

    /**
     * Upload one version of a mark. $markId 0 = a new uploaded mark ($version
     * must be 'full'; $in: Name, Kind, Internal); -1 = the linked ORK
     * heraldry (dark|mono only; its settings row is created when missing);
     * an existing uploaded mark takes full|dark|mono, replacing the version
     * it already has. Every upload needs $in['Attest'] === true
     * (MARK_ATTEST). The mark row, the file row, the rev bump and the log row
     * are one transaction; the new files are removed when it fails and the
     * replaced version's files only once it has committed.
     *
     * @return array{Status:int, Error:string, MarkId?:int, FileId?:int}
     */
    public function markUpload(int $k, int $p, int $markId, string $version, array $in, string $tmpPath, string $mime): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        if (($in['Attest'] ?? null) !== true) {
            return $this->fail('Confirm this is not a photograph of people.');
        }
        if (!in_array($version, self::MARK_VERSIONS, true)) {
            return $this->fail('Choose a version: full color, for dark grounds or one color.');
        }
        $px = DB_PREFIX;
        $new = null;
        $mark = null;
        if ($markId === 0) {
            if ($version !== 'full') {
                return $this->fail('A new mark starts with its full-color version.');
            }
            $name = self::line($in['Name'] ?? '');
            if ($name === null || $name === '' || mb_strlen($name) > 40) {
                return $this->fail('Give the mark a name (40 characters or fewer).');
            }
            $kind = $in['Kind'] ?? 'logo';
            if (!is_string($kind) || !in_array($kind, self::MARK_KINDS, true)) {
                return $this->fail('Choose a kind of mark: logo, wordmark, icon or heraldry.');
            }
            $count = $this->row(
                "SELECT COUNT(*) AS n, COALESCE(MAX(sort_order), 0) AS top FROM {$px}imp_brand_mark
                  WHERE kingdom_id = :k AND park_id = :p AND source = 'upload' AND status = 'active'",
                ['k' => $k, 'p' => $p]
            );
            if ((int) ($count['n'] ?? 0) >= self::MAX_MARKS) {
                return $this->fail('A group can have up to ' . self::MAX_MARKS . ' marks.');
            }
            $new = [
                'name' => $name,
                'kind' => $kind,
                'internal' => self::boolIn($in['Internal'] ?? null, false),
                'sort' => (int) ($count['top'] ?? 0) + 1,
            ];
        } elseif ($markId === -1) {
            if ($version === 'full') {
                return $this->fail(self::E_ORK_FULL);
            }
            if ($this->orkHeraldry($k, $p) === null) {
                return $this->fail('There is no heraldry on the ORK profile yet.');
            }
            $mark = $this->orkMarkRow($k, $p);
        } else {
            $mark = $markId > 0 ? $this->markRow($k, $p, $markId) : null;
            if ($mark === null) {
                return $this->fail(self::E_NO_MARK);
            }
            if ($mark['source'] === 'ork' && $version === 'full') {
                return $this->fail(self::E_ORK_FULL);
            }
        }

        $media = $this->media();
        $f = $media->process($tmpPath, $mime);
        if ((int) $f['Status'] !== 0) {
            return $this->fail((string) $f['Error']);
        }
        $old = $mark !== null ? $this->markFileRow((int) $mark['imp_brand_mark_id'], $version) : null;
        $markName = $new['name'] ?? ($mark !== null ? (string) $mark['name'] : $this->orkMarkName($k, $p));
        $fileFacts = [
            'version' => $version, 'ext' => $f['Ext'], 'w' => $f['Width'], 'h' => $f['Height'],
            'transparent' => $f['Transparent'], 'attested' => true, 'attestation' => self::MARK_ATTEST,
        ];

        $this->db->BeginTrans();
        try {
            $ok = $this->ensureRow($k, $p);
            $id = $mark !== null ? (int) $mark['imp_brand_mark_id'] : 0;
            if ($ok && $new !== null) {
                $ok = $this->exec(
                    "INSERT INTO {$px}imp_brand_mark (kingdom_id, park_id, source, name, kind, internal, status, sort_order, created_by, created_at, updated_at)
                     VALUES (:k, :p, 'upload', :name, :kind, :internal, 'active', :sort, :actor, NOW(), NOW())",
                    ['k' => $k, 'p' => $p, 'name' => $new['name'], 'kind' => $new['kind'], 'internal' => $new['internal'] ? 1 : 0,
                        'sort' => $new['sort'], 'actor' => $this->actor]
                );
                $id = $ok ? $this->lastId() : 0;
            } elseif ($ok && $id === 0) {
                $id = $this->insertOrkMark($k, $p);
            }
            $ok = $ok && $id > 0;
            if ($ok && $old !== null) {
                $ok = $this->exec("DELETE FROM {$px}imp_brand_mark_file WHERE imp_brand_mark_file_id = :id", ['id' => (int) $old['imp_brand_mark_file_id']]);
            }
            $fileId = 0;
            if ($ok) {
                $ok = $this->exec(
                    "INSERT INTO {$px}imp_brand_mark_file (imp_brand_mark_id, version, file_key, ext, width, height, transparent, bytes, created_by, created_at)
                     VALUES (:mark, :version, :fkey, :ext, :w, :h, :transparent, :bytes, :actor, NOW())",
                    ['mark' => $id, 'version' => $version, 'fkey' => $f['FileKey'], 'ext' => $f['Ext'], 'w' => (int) $f['Width'],
                        'h' => (int) $f['Height'], 'transparent' => $f['Transparent'] ? 1 : 0, 'bytes' => (int) $f['Bytes'], 'actor' => $this->actor]
                );
                $fileId = $ok ? $this->lastId() : 0;
                $ok = $ok && $fileId > 0;
            }
            if ($ok && $new === null) {
                $ok = $this->exec("UPDATE {$px}imp_brand_mark SET updated_at = NOW() WHERE imp_brand_mark_id = :id", ['id' => $id]);
            }
            if ($new !== null) {
                $element = 'mark';
                $summary = 'Added the mark "' . $markName . '"';
                $before = null;
                $after = ['id' => $id, 'name' => $new['name'], 'kind' => $new['kind'], 'internal' => $new['internal'],
                    'attested' => true, 'attestation' => self::MARK_ATTEST, 'file' => $fileFacts + ['fileId' => $fileId]];
            } else {
                $element = 'mark_file';
                $summary = ($old !== null ? 'Replaced the ' : 'Added the ') . self::VERSION_WORDS[$version] . ' version of "' . $markName . '"';
                $before = $old === null ? null : ['id' => $id, 'version' => $version, 'fileId' => (int) $old['imp_brand_mark_file_id']];
                $after = ['id' => $id] + $fileFacts + ['fileId' => $fileId];
            }
            $ok = $ok && $this->bumpAndLog($k, $p, $element, $summary, $before, $after);
            if (!$ok) {
                $this->db->RollbackTrans();
                $media->delete((string) $f['FileKey']);
                error_log("ImpBrand::markUpload: {$version} for mark {$markId} at {$k}:{$p} did not save; rolled back");
                return $this->fail(self::E_MARK_SAVE);
            }
            $this->db->CommitTrans();
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            $media->delete((string) $f['FileKey']);
            error_log('ImpBrand::markUpload rolled back: ' . $e->getMessage());
            return $this->fail(self::E_MARK_SAVE);
        }
        if ($old !== null) {
            $media->delete((string) $old['file_key']);
        }
        $this->memo = [];
        return $this->ok(['MarkId' => $id, 'FileId' => $fileId]);
    }

    /**
     * Change a mark's settings. $markId -1 = the linked ORK heraldry (its
     * settings row is created on the first save). $in: any of Name, Kind,
     * ClearSpace, MinPx, MinIn, Blazon, Internal. A blazon belongs to
     * heraldry only; a mark that stops being heraldry loses its blazon.
     *
     * @return array{Status:int, Error:string, MarkId?:int}
     */
    public function markSave(int $k, int $p, int $markId, array $in): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        if ($markId === -1) {
            if ($this->orkHeraldry($k, $p) === null) {
                return $this->fail('There is no heraldry on the ORK profile yet.');
            }
            $mark = $this->orkMarkRow($k, $p);
        } else {
            $mark = $markId > 0 ? $this->markRow($k, $p, $markId) : null;
            if ($mark === null) {
                return $this->fail(self::E_NO_MARK);
            }
        }
        $isOrk = $mark === null || $mark['source'] === 'ork';
        $cur = $mark === null
            ? ['name' => $this->orkMarkName($k, $p), 'kind' => 'heraldry', 'clearSpace' => 'small', 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'internal' => false]
            : self::markSettings($mark);
        $next = $cur;

        if (array_key_exists('Name', $in)) {
            $name = self::line($in['Name']);
            if ($name === null || $name === '' || mb_strlen($name) > 40) {
                return $this->fail('Give the mark a name (40 characters or fewer).');
            }
            $next['name'] = $name;
        }
        if (array_key_exists('Kind', $in)) {
            if (!is_string($in['Kind']) || !in_array($in['Kind'], self::MARK_KINDS, true)) {
                return $this->fail('Choose a kind of mark: logo, wordmark, icon or heraldry.');
            }
            if ($isOrk && $in['Kind'] !== 'heraldry') {
                return $this->fail('The ORK heraldry is always heraldry.');
            }
            $next['kind'] = $in['Kind'];
        }
        if (array_key_exists('ClearSpace', $in)) {
            if (!is_string($in['ClearSpace']) || !array_key_exists($in['ClearSpace'], self::CLEAR_SPACE)) {
                return $this->fail('Choose a clear space: none, small, medium or large.');
            }
            $next['clearSpace'] = $in['ClearSpace'];
        }
        if (array_key_exists('MinPx', $in)) {
            $v = $in['MinPx'];
            if (!is_numeric($v) || (float) $v !== (float) (int) $v || !in_array((int) $v, self::MIN_PX, true)) {
                return $this->fail('Choose a minimum size in pixels from the list.');
            }
            $next['minPx'] = (int) $v;
        }
        if (array_key_exists('MinIn', $in)) {
            $v = $in['MinIn'];
            $hit = null;
            foreach (self::MIN_IN as $allowed) {
                if (is_numeric($v) && abs((float) $v - $allowed) < 0.001) {
                    $hit = (float) $allowed;
                }
            }
            if ($hit === null) {
                return $this->fail('Choose a minimum size in inches from the list.');
            }
            $next['minIn'] = $hit;
        }
        if (array_key_exists('Internal', $in)) {
            $internal = self::boolIn($in['Internal'], false);
            if ($isOrk && $internal) {
                return $this->fail("The ORK heraldry is public and can't be internal.");
            }
            $next['internal'] = $internal;
        }
        if (array_key_exists('Blazon', $in)) {
            $blazon = self::line($in['Blazon']);
            if ($blazon === null) {
                return $this->fail(self::SHAPE_ERROR);
            }
            if (mb_strlen($blazon) > 500) {
                return $this->fail('A blazon can be up to 500 characters.');
            }
            if ($blazon !== '' && $next['kind'] !== 'heraldry') {
                return $this->fail('Only heraldry has a blazon.');
            }
            $next['blazon'] = $blazon;
        }
        if ($next['kind'] !== 'heraldry') {
            $next['blazon'] = '';
        }
        if ($next['internal'] && !$cur['internal'] && $mark !== null && $this->isDesignatedPrimary($k, $p, (int) $mark['imp_brand_mark_id'])) {
            return $this->fail("The primary mark can't be internal. Make another mark primary first.");
        }
        // Nothing changed: no write, no rev bump, no log line, even when the ORK heraldry has no settings row yet.
        if ($next === $cur) {
            return $this->ok(['MarkId' => $mark !== null ? (int) $mark['imp_brand_mark_id'] : 0]);
        }

        $px = DB_PREFIX;
        $this->db->BeginTrans();
        try {
            $ok = $this->ensureRow($k, $p);
            $id = $mark !== null ? (int) $mark['imp_brand_mark_id'] : ($ok ? $this->insertOrkMark($k, $p) : 0);
            $ok = $ok && $id > 0 && $this->exec(
                "UPDATE {$px}imp_brand_mark
                    SET name = :name, kind = :kind, clear_space = :cs, min_px = :minpx, min_in = :minin, blazon = :blazon,
                        internal = :internal, updated_at = NOW()
                  WHERE imp_brand_mark_id = :id",
                ['name' => $next['name'], 'kind' => $next['kind'], 'cs' => $next['clearSpace'], 'minpx' => $next['minPx'],
                    'minin' => number_format($next['minIn'], 2, '.', ''), 'blazon' => $next['blazon'],
                    'internal' => $next['internal'] ? 1 : 0, 'id' => $id]
            );
            $ok = $ok && $this->bumpAndLog($k, $p, 'mark', 'Changed the settings of "' . $next['name'] . '"', ['id' => $id] + $cur, ['id' => $id] + $next);
            if (!$ok) {
                $this->db->RollbackTrans();
                error_log("ImpBrand::markSave: mark {$markId} at {$k}:{$p} did not save; rolled back");
                return $this->fail(self::E_MARK_SAVE);
            }
            $this->db->CommitTrans();
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpBrand::markSave rolled back: ' . $e->getMessage());
            return $this->fail(self::E_MARK_SAVE);
        }
        $this->memo = [];
        return $this->ok(['MarkId' => $id]);
    }

    /**
     * $version '' removes the whole mark: status 'removed', file rows deleted,
     * files unlinked, and the primary designation back to 'auto' when it
     * named this mark (logged and danger-audited). 'dark' | 'mono' removes
     * that version only; 'full' alone cannot be removed. $markId -1 = the
     * linked ORK heraldry's settings row.
     *
     * @return array{Status:int, Error:string}
     */
    public function markRemove(int $k, int $p, int $markId, string $version = ''): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        if ($version !== '' && !in_array($version, self::MARK_VERSIONS, true)) {
            return $this->fail('Choose a version: full color, for dark grounds or one color.');
        }
        $mark = $markId === -1 ? $this->orkMarkRow($k, $p) : ($markId > 0 ? $this->markRow($k, $p, $markId) : null);
        if ($mark === null) {
            return $this->fail(self::E_NO_MARK);
        }
        if ($version === 'full') {
            return $this->fail("The full-color version can't be removed on its own. Remove the whole mark instead.");
        }
        $id = (int) $mark['imp_brand_mark_id'];
        $name = (string) $mark['name'];
        $px = DB_PREFIX;

        if ($version !== '') {
            $file = $this->markFileRow($id, $version);
            if ($file === null) {
                return $this->fail("That version isn't there.");
            }
            $files = [$file];
            $element = 'mark_file';
            $summary = 'Removed the ' . self::VERSION_WORDS[$version] . ' version of "' . $name . '"';
            $before = ['id' => $id, 'version' => $version, 'fileId' => (int) $file['imp_brand_mark_file_id']];
            $after = null;
        } else {
            $files = $this->rows("SELECT * FROM {$px}imp_brand_mark_file WHERE imp_brand_mark_id = :id", ['id' => $id]);
            $element = 'mark';
            $summary = 'Removed the mark "' . $name . '"';
            $before = ['id' => $id] + self::markSettings($mark) + ['files' => array_map(static fn (array $f) => (string) $f['version'], $files)];
            $after = ['id' => $id, 'status' => 'removed'];
        }

        $this->db->BeginTrans();
        try {
            $ok = $this->ensureRow($k, $p);
            if ($version !== '') {
                $ok = $ok && $this->exec("DELETE FROM {$px}imp_brand_mark_file WHERE imp_brand_mark_file_id = :fid", ['fid' => (int) $files[0]['imp_brand_mark_file_id']])
                    && $this->exec("UPDATE {$px}imp_brand_mark SET updated_at = NOW() WHERE imp_brand_mark_id = :id", ['id' => $id]);
            } else {
                $ok = $ok && $this->exec("UPDATE {$px}imp_brand_mark SET status = 'removed', updated_at = NOW() WHERE imp_brand_mark_id = :id", ['id' => $id])
                    && $this->exec("DELETE FROM {$px}imp_brand_mark_file WHERE imp_brand_mark_id = :id", ['id' => $id])
                    && $this->exec(
                        "UPDATE {$px}imp_brand SET primary_kind = 'auto', primary_mark_id = 0
                          WHERE kingdom_id = :k AND park_id = :p AND primary_kind = 'mark' AND primary_mark_id = :id",
                        ['k' => $k, 'p' => $p, 'id' => $id]
                    );
            }
            $ok = $ok && $this->bumpAndLog($k, $p, $element, $summary, $before, $after);
            if (!$ok) {
                $this->db->RollbackTrans();
                error_log("ImpBrand::markRemove: mark {$id} at {$k}:{$p} did not save; rolled back");
                return $this->fail(self::E_MARK_SAVE);
            }
            $this->db->CommitTrans();
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpBrand::markRemove rolled back: ' . $e->getMessage());
            return $this->fail(self::E_MARK_SAVE);
        }
        $media = $this->media();
        foreach ($files as $f) {
            $media->delete((string) $f['file_key']);
        }
        if ($version === '') {
            $this->audit('brandMarkRemove', ['kingdom_id' => $k, 'park_id' => $p, 'mark_id' => $id], 'imp_brand_mark', $id, $before, $after);
        }
        $this->memo = [];
        return $this->ok();
    }

    // =======================================================================
    // The public switch
    // =======================================================================

    /**
     * Turn the scope's public brand page on or off. $listed (the link on the
     * ORK profile) is forced false while the page is off. Logged in the brand
     * log and the danger audit; a call that changes nothing writes nothing.
     *
     * @return array{Status:int, Error:string, On?:bool, Listed?:bool, Url?:string}
     */
    public function setPublic(int $k, int $p, bool $on, bool $listed): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $listed = $on && $listed;
        $d = self::decodeRow($this->brandRows([[$k, $p]])[self::key($k, $p)] ?? null);
        $before = ['on' => $d['public_on'], 'listed' => $d['public_listed']];
        $after = ['on' => $on, 'listed' => $listed];
        if ($before !== $after) {
            $px = DB_PREFIX;
            $summary = $on
                ? 'Turned the public brand page on' . ($listed ? ', linked from the profile' : ', not linked from the profile')
                : 'Turned the public brand page off';
            $this->db->BeginTrans();
            try {
                $ok = $this->ensureRow($k, $p)
                    && $this->exec(
                        "UPDATE {$px}imp_brand SET public_on = :pon, public_listed = :plisted, public_by = :actor, public_at = NOW()
                          WHERE kingdom_id = :k AND park_id = :p",
                        ['pon' => $on ? 1 : 0, 'plisted' => $listed ? 1 : 0, 'actor' => $this->actor, 'k' => $k, 'p' => $p]
                    )
                    && $this->bumpAndLog($k, $p, 'public', $summary, $before, $after);
                if (!$ok) {
                    $this->db->RollbackTrans();
                    error_log("ImpBrand::setPublic: {$k}:{$p} did not save; rolled back");
                    return $this->fail("The setting couldn't be saved. Please try again.");
                }
                $this->db->CommitTrans();
            } catch (Throwable $e) {
                $this->db->RollbackTrans();
                error_log('ImpBrand::setPublic rolled back: ' . $e->getMessage());
                return $this->fail("The setting couldn't be saved. Please try again.");
            }
            $brandId = (int) ($this->row("SELECT imp_brand_id FROM {$px}imp_brand WHERE kingdom_id = :k AND park_id = :p", ['k' => $k, 'p' => $p])['imp_brand_id'] ?? 0);
            $this->audit('brandPublic', ['kingdom_id' => $k, 'park_id' => $p, 'on' => $on, 'listed' => $listed], 'imp_brand', $brandId, $before, $after);
            $this->memo = [];
        }
        $s = $this->publicState($k, $p);
        return $this->ok(['On' => $s['On'], 'Listed' => $s['Listed'], 'Url' => $s['Url']]);
    }

    // =======================================================================
    // Files
    // =======================================================================

    /**
     * May $uid (0 = signed out) be sent this mark file? Never unless the file
     * row exists, its mark is active and IMP is on for the owner scope. Then:
     * an ORK admin; anyone with a role at the owner scope; anyone with a role
     * at an enabled scope whose ladder reaches the owner scope (a member of a
     * descendant); or anyone at all when the mark is not internal and the
     * owner's public page is on.
     */
    public function canServeFile(int $uid, int $fileId): bool
    {
        if ($fileId <= 0) {
            return false;
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT m.kingdom_id, m.park_id, m.internal, m.status
               FROM {$px}imp_brand_mark_file f
               JOIN {$px}imp_brand_mark m ON m.imp_brand_mark_id = f.imp_brand_mark_id
              WHERE f.imp_brand_mark_file_id = :id",
            ['id' => $fileId]
        );
        if ($r === null || (string) $r['status'] !== 'active') {
            return false;
        }
        $k = (int) $r['kingdom_id'];
        $p = (int) $r['park_id'];
        $access = $this->access();
        if (!$access->isEnabled($k, $p)) {
            return false;
        }
        if ($uid > 0) {
            if ($access->isManager($uid, 0, 0) || $access->roleFor($uid, $k, $p) !== null) {
                return true;
            }
            foreach ($access->myScopes($uid) as $s) {
                if (!$s['enabled']) {
                    continue;
                }
                foreach ($access->ancestors((int) $s['kingdom_id'], (int) $s['park_id']) as [$ak, $ap]) {
                    if ($ak === $k && $ap === $p) {
                        return true;
                    }
                }
            }
        }
        if ((int) $r['internal'] === 1) {
            return false;
        }
        $owner = $this->row("SELECT public_on FROM {$px}imp_brand WHERE kingdom_id = :k AND park_id = :p", ['k' => $k, 'p' => $p]);
        return $owner !== null && (int) $owner['public_on'] === 1;
    }

    /** @return array{FileKey:string, Ext:string}|null  null when the file or its mark is gone. */
    public function fileRef(int $fileId): ?array
    {
        if ($fileId <= 0) {
            return null;
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT f.file_key, f.ext
               FROM {$px}imp_brand_mark_file f
               JOIN {$px}imp_brand_mark m ON m.imp_brand_mark_id = f.imp_brand_mark_id
              WHERE f.imp_brand_mark_file_id = :id AND m.status = 'active'",
            ['id' => $fileId]
        );
        return $r === null ? null : ['FileKey' => (string) $r['file_key'], 'Ext' => (string) $r['ext'] === 'jpg' ? 'jpg' : 'png'];
    }

    // -----------------------------------------------------------------------
    // Mark internals
    // -----------------------------------------------------------------------

    private function media(): ImpBrandMedia
    {
        return Ork3::$Lib->impbrandmedia;
    }

    /** An active mark of exactly this scope, or null. */
    private function markRow(int $k, int $p, int $id): ?array
    {
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . "imp_brand_mark
              WHERE imp_brand_mark_id = :id AND kingdom_id = :k AND park_id = :p AND status = 'active'",
            ['id' => $id, 'k' => $k, 'p' => $p]
        );
    }

    /** The scope's active settings row for its linked ORK heraldry, or null. */
    private function orkMarkRow(int $k, int $p): ?array
    {
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . "imp_brand_mark
              WHERE kingdom_id = :k AND park_id = :p AND source = 'ork' AND status = 'active'
              ORDER BY imp_brand_mark_id LIMIT 1",
            ['k' => $k, 'p' => $p]
        );
    }

    /** The default name of a scope's linked ORK heraldry: the Amtgard scope's is the phoenix. */
    private function orkMarkName(int $k, int $p): string
    {
        if ($k === 0 && $p === 0) {
            return self::AMTGARD_MARK_NAME;
        }
        $name = $this->names($k, $p)['name'];
        return $name === '' ? 'Our heraldry' : mb_substr($name, 0, 31, 'UTF-8') . ' heraldry';
    }

    /** Insert the linked ORK heraldry's settings row (inside the caller's transaction); its id, or 0. */
    private function insertOrkMark(int $k, int $p): int
    {
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . "imp_brand_mark (kingdom_id, park_id, source, name, kind, status, sort_order, created_by, created_at, updated_at)
             VALUES (:k, :p, 'ork', :name, 'heraldry', 'active', 0, :actor, NOW(), NOW())",
            ['k' => $k, 'p' => $p, 'name' => $this->orkMarkName($k, $p), 'actor' => $this->actor]
        );
        return $ok ? $this->lastId() : 0;
    }

    private function markFileRow(int $markId, string $version): ?array
    {
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . 'imp_brand_mark_file WHERE imp_brand_mark_id = :id AND version = :version',
            ['id' => $markId, 'version' => $version]
        );
    }

    /** A mark row's editable settings, in markSave()'s terms. */
    private static function markSettings(array $m): array
    {
        $cs = (string) $m['clear_space'];
        return [
            'name' => (string) $m['name'],
            'kind' => (string) $m['kind'],
            'clearSpace' => array_key_exists($cs, self::CLEAR_SPACE) ? $cs : 'small',
            'minPx' => (int) $m['min_px'],
            'minIn' => (float) $m['min_in'],
            'blazon' => (string) $m['blazon'],
            'internal' => (int) $m['internal'] === 1,
        ];
    }

    private function isDesignatedPrimary(int $k, int $p, int $markId): bool
    {
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . "imp_brand
              WHERE kingdom_id = :k AND park_id = :p AND primary_kind = 'mark' AND primary_mark_id = :id",
            ['k' => $k, 'p' => $p, 'id' => $markId]
        ) !== null;
    }

    /** rev + 1 on the scope's row (which must exist) and one log row. Inside the caller's transaction. */
    private function bumpAndLog(int $k, int $p, string $element, string $summary, $before, $after): bool
    {
        $px = DB_PREFIX;
        return $this->exec(
            "UPDATE {$px}imp_brand SET rev = rev + 1, updated_at = NOW(), updated_by = :actor WHERE kingdom_id = :k AND park_id = :p",
            ['actor' => $this->actor, 'k' => $k, 'p' => $p]
        ) && $this->exec(
            "INSERT INTO {$px}imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at)
             VALUES (:k, :p, :actor, :element, :summary, :before, :after, NOW())",
            ['k' => $k, 'p' => $p, 'actor' => $this->actor, 'element' => $element, 'summary' => mb_substr($summary, 0, 255),
                'before' => self::enc($before), 'after' => self::enc($after)]
        );
    }

    // =======================================================================
    // Suite provider hooks (spec 4.2, 7.9, 7.10)
    // =======================================================================

    /** Brand and mark rows of the park still under another kingdom. */
    public function suiteParkRows(int $parkId, int $newKingdomId): int
    {
        if ($parkId <= 0) {
            return 0;
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT (SELECT COUNT(*) FROM {$px}imp_brand WHERE park_id = :p1 AND kingdom_id <> :k1)
                  + (SELECT COUNT(*) FROM {$px}imp_brand_mark WHERE park_id = :p2 AND kingdom_id <> :k2) AS n",
            ['p1' => $parkId, 'k1' => $newKingdomId, 'p2' => $parkId, 'k2' => $newKingdomId]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * Re-home the park's brand row (rev + 1), marks and log under the new
     * kingdom. Runs inside ImpAccess::onParkTransferred()'s transaction and
     * opens none of its own. Inherited values come from the new ladder on the
     * next resolve.
     */
    public function suiteParkTransferred(int $parkId, int $newKingdomId): bool
    {
        if ($parkId <= 0 || $newKingdomId <= 0) {
            return false;
        }
        $px = DB_PREFIX;
        // Each named parameter is bound once per statement.
        $b = ['p' => $parkId, 'k' => $newKingdomId, 'k2' => $newKingdomId];
        $ok = $this->exec("UPDATE {$px}imp_brand SET kingdom_id = :k, rev = rev + 1 WHERE park_id = :p AND kingdom_id <> :k2", $b)
            && $this->exec("UPDATE {$px}imp_brand_mark SET kingdom_id = :k WHERE park_id = :p AND kingdom_id <> :k2", $b)
            && $this->exec("UPDATE {$px}imp_brand_log SET kingdom_id = :k WHERE park_id = :p AND kingdom_id <> :k2", $b);
        $this->memo = [];
        return $ok;
    }

    /** The "Brand" profile link, only while the brand page is on and listed. Works with no actor. */
    public function suiteProfileLinks(int $k, int $p, int $uid): array
    {
        $s = $this->publicState($k, $p);
        if (!$s['On'] || !$s['Listed']) {
            return [];
        }
        return [['Key' => 'brand', 'Label' => 'Brand', 'Icon' => 'fa-palette', 'Route' => 'ImpBrand/public/' . ImpAccess::scopeToken($k, $p)]];
    }

    // -----------------------------------------------------------------------
    // Write internals
    // -----------------------------------------------------------------------

    /** null when the actor manages [k,p] with IMP on; else the failure envelope. */
    private function manageCheck(int $k, int $p): ?array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        return null;
    }

    private function write(int $k, int $p, string $element, $value, bool $isReset): array
    {
        $row = $this->brandRows([[$k, $p]])[self::key($k, $p)] ?? null;
        $d = self::decodeRow($row);
        $before = self::elementValue($element, $d);
        $clean = $this->cleanElement($k, $p, $element, $value, $d);
        if (isset($clean['Error'])) {
            return $this->fail($clean['Error']);
        }
        $after = $clean['Value'];
        $beforeJson = self::enc($before);
        $afterJson = self::enc($after);
        if ($beforeJson === $afterJson) {
            return $this->ok(['Element' => $element, 'Summary' => 'No change']);
        }
        $summary = self::summary($element, $after, $isReset);

        $px = DB_PREFIX;
        $sets = [];
        $bind = ['k' => $k, 'p' => $p, 'actor' => $this->actor];
        foreach ($clean['Cols'] as $col => $v) {
            $sets[] = "{$col} = :v_{$col}";
            $bind['v_' . $col] = $v;
        }
        $this->db->BeginTrans();
        try {
            $ok = $this->ensureRow($k, $p)
                && $this->exec(
                    "UPDATE {$px}imp_brand SET " . implode(', ', $sets) . ', rev = rev + 1, updated_at = NOW(), updated_by = :actor
                      WHERE kingdom_id = :k AND park_id = :p',
                    $bind
                )
                && $this->exec(
                    "INSERT INTO {$px}imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at)
                     VALUES (:k, :p, :actor, :element, :summary, :before, :after, NOW())",
                    ['k' => $k, 'p' => $p, 'actor' => $this->actor, 'element' => $element, 'summary' => $summary,
                        'before' => $beforeJson, 'after' => $afterJson]
                );
            if (!$ok) {
                $this->db->RollbackTrans();
                error_log("ImpBrand::save: {$element} for {$k}:{$p} did not save; rolled back");
                return $this->fail("The brand couldn't be saved. Please try again.");
            }
            $this->db->CommitTrans();
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpBrand::save rolled back: ' . $e->getMessage());
            return $this->fail("The brand couldn't be saved. Please try again.");
        }
        $this->memo = [];
        return $this->ok(['Element' => $element, 'Summary' => $summary]);
    }

    /** The only insert path for a scope's brand row; every JSON column starts as '[]'. */
    private function ensureRow(int $k, int $p): bool
    {
        $px = DB_PREFIX;
        $cols = implode(', ', self::JSON_COLUMNS);
        $vals = implode(', ', array_fill(0, count(self::JSON_COLUMNS), "'[]'"));
        return $this->exec(
            "INSERT INTO {$px}imp_brand (kingdom_id, park_id, {$cols}, created_at, updated_at)
             VALUES (:k, :p, {$vals}, NOW(), NOW())
             ON DUPLICATE KEY UPDATE imp_brand_id = imp_brand_id",
            ['k' => $k, 'p' => $p]
        );
    }

    private static function enc($v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** The element's current value from a decoded row, in the shape cleanElement() produces. */
    private static function elementValue(string $element, array $d)
    {
        return match ($element) {
            'short_name' => $d['short_name'],
            'palette' => $d['palette'],
            'fill' => $d['fill'],
            'font_title' => $d['title_font'],
            'font_body' => $d['body_font'],
            'font_note' => $d['font_note'],
            'primary_mark' => ['kind' => $d['primary_kind'], 'id' => $d['primary_kind'] === 'mark' ? $d['primary_mark_id'] : 0],
            'taglines' => $d['taglines'],
            'hashtags' => $d['hashtags'],
            'handles' => $d['handles'],
            'website' => $d['website'],
            'about' => ['one' => $d['about_one'], 'short' => $d['about_short'], 'long' => $d['about_long']],
            'required_lines' => $d['required'],
            'voice' => ['words' => $d['voice_words'], 'note' => $d['voice_note'], 'internal' => $d['voice_internal'], 'below' => $d['voice_below']],
            'rules' => $d['rules'],
        };
    }

    private static function summary(string $element, $after, bool $isReset): string
    {
        $words = self::ELEMENT_WORDS[$element];
        if ($isReset) {
            return 'Reset ' . $words . ' to the inherited value';
        }
        if ($after === [] || $after === '' || $after === null) {
            return 'Cleared ' . $words;
        }
        $n = is_array($after) && array_is_list($after) ? count($after) : 0;
        return match ($element) {
            'palette' => 'Changed the colors (' . $n . ($n === 1 ? ' color)' : ' colors)'),
            'taglines', 'hashtags', 'handles', 'required_lines', 'rules' => 'Changed ' . $words . ' (' . $n . ')',
            'primary_mark' => $after['kind'] === 'auto' ? 'Set the primary mark to automatic' : 'Changed the primary mark',
            default => 'Changed ' . $words,
        };
    }

    /**
     * Validate and normalize one element's value.
     *
     * @return array{Error:string}|array{Value:mixed, Cols:array<string, string|int>}
     */
    private function cleanElement(int $k, int $p, string $element, $value, array $d): array
    {
        $err = static fn (string $e): array => ['Error' => $e];
        $done = static fn ($v, array $cols): array => ['Value' => $v, 'Cols' => $cols];

        switch ($element) {
            case 'short_name':
            case 'font_note':
            case 'website':
                $s = self::line($value);
                if ($s === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if ($element === 'short_name') {
                    return mb_strlen($s) > 30 ? $err('A short name can be up to 30 characters.') : $done($s, ['short_name' => $s]);
                }
                if ($element === 'font_note') {
                    return mb_strlen($s) > 200 ? $err('A font note can be up to 200 characters.') : $done($s, ['font_note' => $s]);
                }
                if ($s !== '' && self::cleanUrl($s, true) === '') {
                    return $err('Links must start with https://');
                }
                return $done($s, ['website' => $s]);

            case 'font_title':
            case 'font_body':
                $s = self::line($value);
                if ($s === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if ($s !== '' && !in_array($s, self::FONT_KEYS, true)) {
                    return $err("That font isn't available for brands.");
                }
                return $done($s, [$element === 'font_title' ? 'title_font' : 'body_font' => $s]);

            case 'palette':
                return $this->cleanPalette($value, $d);

            case 'fill':
                return self::cleanFill($value, $d);

            case 'primary_mark':
                return $this->cleanPrimary($k, $p, $value);

            case 'taglines':
                $list = self::lines($value);
                if ($list === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if (count($list) > self::MAX_TAGLINES) {
                    return $err('You can have up to 3 taglines.');
                }
                foreach ($list as $t) {
                    if (mb_strlen($t) > 80) {
                        return $err('Each tagline can be up to 80 characters.');
                    }
                }
                return $done($list, ['taglines_json' => self::enc($list)]);

            case 'hashtags':
                return self::cleanHashtags($value);

            case 'handles':
                return self::cleanHandles($value);

            case 'about':
                if (!is_array($value)) {
                    return $err(self::SHAPE_ERROR);
                }
                $one = self::line($value['one'] ?? '');
                $short = self::line($value['short'] ?? '');
                $long = self::para($value['long'] ?? '');
                if ($one === null || $short === null || $long === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if (mb_strlen($one) > 200) {
                    return $err('A one-line About can be up to 200 characters.');
                }
                if (mb_strlen($short) > 300) {
                    return $err('A short About can be up to 300 characters.');
                }
                if (mb_strlen($long) > 1200) {
                    return $err('A long About can be up to 1,200 characters.');
                }
                return $done(['one' => $one, 'short' => $short, 'long' => $long], ['about_one' => $one, 'about_short' => $short, 'about_long' => $long]);

            case 'required_lines':
                $items = self::textItems($value);
                if ($items === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if (count($items) > self::MAX_REQUIRED) {
                    return $err('You can have up to 3 required lines.');
                }
                $out = [];
                foreach ($items as $it) {
                    if (mb_strlen($it['text']) > 160) {
                        return $err('A required line can be up to 160 characters.');
                    }
                    $out[] = ['text' => $it['text'], 'below' => self::boolIn($it['raw']['below'] ?? null, true)];
                }
                return $done($out, ['required_json' => self::enc($out)]);

            case 'voice':
                if (!is_array($value)) {
                    return $err(self::SHAPE_ERROR);
                }
                $words = self::lines($value['words'] ?? []);
                $note = self::para($value['note'] ?? '');
                if ($words === null || $note === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if (count($words) > self::MAX_VOICE_WORDS) {
                    return $err('You can have up to 5 voice words.');
                }
                foreach ($words as $w) {
                    if (mb_strlen($w) > 20) {
                        return $err('Voice words can be up to 20 characters each.');
                    }
                }
                if (mb_strlen($note) > 600) {
                    return $err('A voice note can be up to 600 characters.');
                }
                $internal = self::boolIn($value['internal'] ?? null, false);
                $below = self::boolIn($value['below'] ?? null, false);
                return $done(
                    ['words' => $words, 'note' => $note, 'internal' => $internal, 'below' => $below],
                    ['voice_words_json' => self::enc($words), 'voice_note' => $note, 'voice_internal' => (int) $internal, 'voice_below' => (int) $below]
                );

            case 'rules':
                $items = self::textItems($value);
                if ($items === null) {
                    return $err(self::SHAPE_ERROR);
                }
                if (count($items) > self::MAX_RULES) {
                    return $err('You can have up to 12 rules.');
                }
                $out = [];
                foreach ($items as $it) {
                    $kind = $it['raw']['kind'] ?? '';
                    if (!in_array($kind, ['do', 'dont'], true)) {
                        return $err("Choose Do or Don't for each rule.");
                    }
                    if (mb_strlen($it['text']) > 200) {
                        return $err('A rule can be up to 200 characters.');
                    }
                    $out[] = [
                        'kind' => $kind,
                        'text' => $it['text'],
                        'below' => self::boolIn($it['raw']['below'] ?? null, true),
                        'internal' => self::boolIn($it['raw']['internal'] ?? null, false),
                    ];
                }
                return $done($out, ['rules_json' => self::enc($out)]);
        }
        return $err('Unknown brand element.');
    }

    private function cleanPalette($value, array $d): array
    {
        if ($value === null) {
            $value = [];
        }
        if (!is_array($value)) {
            return ['Error' => self::SHAPE_ERROR];
        }
        $value = array_values($value);
        if (count($value) > self::MAX_COLORS) {
            return ['Error' => 'A palette can have up to 6 colors.'];
        }
        $entries = [];
        $primaries = 0;
        $secondaries = 0;
        foreach ($value as $c) {
            if (!is_array($c)) {
                return ['Error' => self::SHAPE_ERROR];
            }
            $name = self::line($c['name'] ?? '');
            if ($name === null || $name === '' || mb_strlen($name) > 30) {
                return ['Error' => 'Give each color a name (30 characters or fewer).'];
            }
            $hex = is_string($c['hex'] ?? null) ? strtolower(trim($c['hex'])) : '';
            if (preg_match('/^#[0-9a-f]{6}$/D', $hex) !== 1) {
                return ['Error' => "That isn't a color code. Use six letters or numbers, like #5E2D79."];
            }
            $role = $c['role'] ?? '';
            if (!in_array($role, ['primary', 'secondary', 'accent'], true)) {
                return ['Error' => 'Choose a role for each color: Primary, Secondary or Accent.'];
            }
            $print = self::line($c['print'] ?? '');
            if ($print === null || mb_strlen($print) > 60) {
                return ['Error' => 'A print match can be up to 60 characters.'];
            }
            $primaries += $role === 'primary' ? 1 : 0;
            $secondaries += $role === 'secondary' ? 1 : 0;
            $key = is_string($c['key'] ?? null) ? trim($c['key']) : '';
            $entries[] = ['key' => $key, 'name' => $name, 'hex' => $hex, 'role' => $role, 'print' => $print];
        }
        if ($entries !== [] && $primaries !== 1) {
            return ['Error' => 'Choose one Primary color.'];
        }
        if ($secondaries > 1) {
            return ['Error' => 'Only one color can be Secondary.'];
        }
        // Kept keys first (valid and unique), then the lowest unused c{n} for the rest.
        $used = [];
        foreach ($entries as $i => $e) {
            if (preg_match('/^c[1-9][0-9]?$/D', $e['key']) === 1 && !isset($used[$e['key']])) {
                $used[$e['key']] = true;
            } else {
                $entries[$i]['key'] = '';
            }
        }
        foreach ($entries as $i => $e) {
            if ($e['key'] === '') {
                for ($n = 1; isset($used['c' . $n]); $n++) {
                }
                $entries[$i]['key'] = 'c' . $n;
                $used['c' . $n] = true;
            }
        }
        // Stored order: primary, secondary, then accents in the given order.
        $rank = ['primary' => 0, 'secondary' => 1, 'accent' => 2];
        usort($entries, static fn (array $a, array $b) => $rank[$a['role']] <=> $rank[$b['role']]);

        $cols = ['palette_json' => self::enc($entries)];
        $fill = $d['fill'];
        if ($fill !== null) {
            $keys = array_column($entries, 'key');
            $gone = !in_array($fill['c1'], $keys, true) || ($fill['mode'] === 'custom' && !in_array($fill['c2'], $keys, true));
            if ($gone) {
                $cols['fill_json'] = '';
            }
        }
        return ['Value' => $entries, 'Cols' => $cols];
    }

    private static function cleanFill($value, array $d): array
    {
        if ($value === null || $value === '' || $value === []) {
            return ['Value' => null, 'Cols' => ['fill_json' => '']];
        }
        if (!is_array($value)) {
            return ['Error' => self::SHAPE_ERROR];
        }
        if ($d['palette'] === []) {
            return ['Error' => 'Add your colors first.'];
        }
        $mode = $value['mode'] ?? '';
        if (!in_array($mode, ['solid', 'tone', 'custom'], true)) {
            return ['Error' => 'Choose a fill: solid, tone or custom.'];
        }
        $keys = array_column($d['palette'], 'key');
        $c1 = is_string($value['c1'] ?? null) ? $value['c1'] : '';
        $c2 = is_string($value['c2'] ?? null) ? $value['c2'] : '';
        if (!in_array($c1, $keys, true) || ($mode === 'custom' && (!in_array($c2, $keys, true) || $c2 === $c1))) {
            return ['Error' => 'Pick the fill from your own colors.'];
        }
        $fill = ['mode' => $mode, 'c1' => $c1, 'c2' => $mode === 'custom' ? $c2 : '', 'dir' => ($value['dir'] ?? '') === 'diagonal' ? 'diagonal' : 'across'];
        return ['Value' => $fill, 'Cols' => ['fill_json' => self::enc($fill)]];
    }

    private function cleanPrimary(int $k, int $p, $value): array
    {
        if (!is_array($value)) {
            return ['Error' => self::SHAPE_ERROR];
        }
        $kind = $value['kind'] ?? '';
        $id = is_numeric($value['id'] ?? null) ? (int) $value['id'] : 0;
        if ($kind === 'auto') {
            return ['Value' => ['kind' => 'auto', 'id' => 0], 'Cols' => ['primary_kind' => 'auto', 'primary_mark_id' => 0]];
        }
        if ($kind === 'ork') {
            if ($this->orkHeraldry($k, $p) === null) {
                return ['Error' => 'There is no heraldry on the ORK profile yet.'];
            }
            return ['Value' => ['kind' => 'ork', 'id' => 0], 'Cols' => ['primary_kind' => 'ork', 'primary_mark_id' => 0]];
        }
        if ($kind !== 'mark') {
            return ['Error' => 'Choose automatic, the ORK heraldry or one of your own marks.'];
        }
        $px = DB_PREFIX;
        $m = $id > 0 ? $this->row(
            "SELECT m.internal FROM {$px}imp_brand_mark m
               JOIN {$px}imp_brand_mark_file f ON f.imp_brand_mark_id = m.imp_brand_mark_id AND f.version = 'full'
              WHERE m.imp_brand_mark_id = :id AND m.kingdom_id = :k AND m.park_id = :p
                AND m.source = 'upload' AND m.status = 'active'
              LIMIT 1",
            ['id' => $id, 'k' => $k, 'p' => $p]
        ) : null;
        if ($m === null) {
            return ['Error' => 'Choose one of your own marks.'];
        }
        if ((int) $m['internal'] === 1) {
            return ['Error' => "An internal mark can't be the primary mark."];
        }
        return ['Value' => ['kind' => 'mark', 'id' => $id], 'Cols' => ['primary_kind' => 'mark', 'primary_mark_id' => $id]];
    }

    private static function cleanHashtags($value): array
    {
        if ($value === null) {
            $value = [];
        }
        if (!is_array($value)) {
            return ['Error' => self::SHAPE_ERROR];
        }
        $rows = [];
        foreach ($value as $h) {
            $h = is_string($h) ? ['tag' => $h] : $h;
            if (!is_array($h)) {
                return ['Error' => self::SHAPE_ERROR];
            }
            $raw = self::line($h['tag'] ?? '');
            if ($raw === null) {
                return ['Error' => self::SHAPE_ERROR];
            }
            if ($raw !== '') {
                $rows[] = ['raw' => $raw, 'h' => $h];
            }
        }
        if (count($rows) > self::MAX_HASHTAGS) {
            return ['Error' => 'You can have up to 10 hashtags.'];
        }
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $tag = self::cleanHashtag($r['raw']);
            if ($tag === null) {
                return ['Error' => 'Hashtags use letters, numbers and underscores only, with no spaces.'];
            }
            if (isset($seen[strtolower($tag)])) {
                return ['Error' => 'You already have #' . $tag . '.'];
            }
            $seen[strtolower($tag)] = true;
            $out[] = ['tag' => $tag, 'required' => self::boolIn($r['h']['required'] ?? null, false), 'below' => self::boolIn($r['h']['below'] ?? null, true)];
        }
        return ['Value' => $out, 'Cols' => ['hashtags_json' => self::enc($out)]];
    }

    private static function cleanHandles($value): array
    {
        if ($value === null) {
            $value = [];
        }
        if (!is_array($value)) {
            return ['Error' => self::SHAPE_ERROR];
        }
        $out = [];
        $seen = [];
        foreach ($value as $h) {
            if (!is_array($h)) {
                return ['Error' => self::SHAPE_ERROR];
            }
            $platform = $h['platform'] ?? '';
            if (!in_array($platform, self::PLATFORMS, true)) {
                return ['Error' => 'Choose a platform from the list.'];
            }
            if (isset($seen[$platform])) {
                return ['Error' => 'One account per platform.'];
            }
            $seen[$platform] = true;
            $label = self::PLATFORM_LABELS[$platform];
            $handle = self::line($h['handle'] ?? '');
            $url = self::line($h['url'] ?? '');
            if ($handle === null || $url === null) {
                return ['Error' => self::SHAPE_ERROR];
            }
            if (str_starts_with($handle, '@')) {
                $handle = substr($handle, 1);
            }
            if ($handle === '' && $url === '') {
                return ['Error' => 'Add the account name or a link for ' . $label . '.'];
            }
            if ($handle !== '') {
                $good = $platform === 'discord'
                    ? mb_strlen($handle) <= 60 && preg_match('/[<>]/', $handle) !== 1
                    : preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $handle) === 1;
                if (!$good) {
                    return ['Error' => $platform === 'discord'
                        ? 'A Discord name can be up to 60 characters, without < or >.'
                        : 'Account names use letters, numbers, dots, dashes and underscores (up to 60).'];
                }
            }
            if ($url !== '') {
                if (self::cleanUrl($url, true) === '') {
                    return ['Error' => 'Links must start with https://'];
                }
            } else {
                $url = self::defaultHandleUrl($platform, $handle);
            }
            $out[] = ['platform' => $platform, 'handle' => $handle, 'url' => $url];
        }
        return ['Value' => $out, 'Cols' => ['handles_json' => self::enc($out)]];
    }

    /**
     * One line of member text: invalid UTF-8 scrubbed, control characters
     * removed, whitespace runs collapsed to one space, trimmed. null when the
     * value is not a scalar (or null, which reads as '').
     */
    private static function line($v): ?string
    {
        if ($v === null) {
            return '';
        }
        if (!is_scalar($v) || is_bool($v)) {
            return null;
        }
        $s = mb_scrub((string) $v, 'UTF-8');
        $s = (string) preg_replace('/(?![\t\n\r\f\v])\p{Cc}/u', '', $s);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** Multi-line member text: line breaks kept (as \n, at most one blank line), other control characters removed, trimmed. */
    private static function para($v): ?string
    {
        if ($v === null) {
            return '';
        }
        if (!is_scalar($v) || is_bool($v)) {
            return null;
        }
        $s = mb_scrub((string) $v, 'UTF-8');
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = str_replace("\t", ' ', $s);
        $s = (string) preg_replace('/(?!\n)\p{Cc}/u', '', $s);
        $s = (string) preg_replace("/\n{3,}/", "\n\n", $s);
        return trim($s);
    }

    /** A list of single lines with blanks dropped; null when the value is not a list of scalars. */
    private static function lines($v): ?array
    {
        if ($v === null) {
            return [];
        }
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $item) {
            $s = self::line($item);
            if ($s === null) {
                return null;
            }
            if ($s !== '') {
                $out[] = $s;
            }
        }
        return $out;
    }

    /** Rows with a 'text' (a bare string is a row with that text), blanks dropped: [{text, raw}]; null on a bad shape. */
    private static function textItems($v): ?array
    {
        if ($v === null) {
            return [];
        }
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $item) {
            $item = is_string($item) ? ['text' => $item] : $item;
            if (!is_array($item)) {
                return null;
            }
            $text = self::line($item['text'] ?? '');
            if ($text === null) {
                return null;
            }
            if ($text !== '') {
                $out[] = ['text' => $text, 'raw' => $item];
            }
        }
        return $out;
    }

    /** A checkbox-ish value: null = $default; true, 1, '1', 'true', 'on' = true; anything else false. */
    private static function boolIn($v, bool $default): bool
    {
        if ($v === null) {
            return $default;
        }
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }

    // =======================================================================
    // Pure statics
    // =======================================================================

    /**
     * WCAG facts for a colour, the PHP twin of ImpCore.readableText/isMetal:
     * text '#ffffff' or '#111111' (whichever contrasts more; ties go to
     * white), contrast rounded to 1 decimal, metal = luminance >= 0.3, hard =
     * the unrounded contrast < 4.5. A malformed hex reads as the floor navy.
     *
     * @return array{text:string, contrast:float, metal:bool, hard:bool, rgb:array{0:int,1:int,2:int}}
     */
    public static function colorFacts(string $hex): array
    {
        $rgb = self::rgb($hex) ?? self::rgb(self::FLOOR_HEX);
        $l = self::luminance($rgb);
        $white = (1.0 + 0.05) / ($l + 0.05);
        $ld = self::luminance([17, 17, 17]);
        $dark = (max($l, $ld) + 0.05) / (min($l, $ld) + 0.05);
        $useWhite = $white >= $dark;
        $c = $useWhite ? $white : $dark;
        return [
            'text' => $useWhite ? '#ffffff' : '#111111',
            'contrast' => round($c, 1),
            'metal' => $l >= 0.3,
            'hard' => $c < 4.5,
            'rgb' => $rgb,
        ];
    }

    /** Strips one leading '#'; null unless ^[A-Za-z0-9_]{1,60}$. */
    public static function cleanHashtag(string $raw): ?string
    {
        $t = trim($raw);
        if (str_starts_with($t, '#')) {
            $t = substr($t, 1);
        }
        return preg_match('/^[A-Za-z0-9_]{1,60}$/D', $t) === 1 ? $t : null;
    }

    /**
     * '' when not acceptable: trimmed, at most 255 bytes, https:// (or http://
     * too when !$httpsOnly), a valid URL, and no whitespace, quote, angle
     * bracket or backtick anywhere.
     */
    public static function cleanUrl(string $raw, bool $httpsOnly): string
    {
        $u = trim($raw);
        if ($u === '' || strlen($u) > 255) {
            return '';
        }
        if (preg_match($httpsOnly ? '#^https://#i' : '#^https?://#i', $u) !== 1) {
            return '';
        }
        if (preg_match('/[\s"\'<>`]/u', $u) === 1 || filter_var($u, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        return $u;
    }

    /** The profile link for a handle on a known platform; '' for Discord, unknown platforms and bad handles. */
    public static function defaultHandleUrl(string $platform, string $handle): string
    {
        $h = trim($handle);
        if (str_starts_with($h, '@')) {
            $h = substr($h, 1);
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $h) !== 1) {
            return '';
        }
        return match ($platform) {
            'facebook' => 'https://www.facebook.com/' . $h,
            'instagram' => 'https://www.instagram.com/' . $h,
            'tiktok' => 'https://www.tiktok.com/@' . $h,
            'x' => 'https://x.com/' . $h,
            'youtube' => 'https://www.youtube.com/@' . $h,
            'bluesky' => 'https://bsky.app/profile/' . $h,
            'threads' => 'https://www.threads.net/@' . $h,
            default => '',
        };
    }

    // =======================================================================
    // The resolve
    // =======================================================================

    private function access(): ImpAccess
    {
        return Ork3::$Lib->impaccess;
    }

    /** Memoized build for the request. */
    private function built(int $k, int $p, string $mode): array
    {
        $key = $k . ':' . $p . ':' . $mode . ':' . ($mode === 'member' ? $this->actor : 0);
        return $this->memo[$key] ??= $this->build($k, $p, $mode);
    }

    /** $mode: 'member' | 'public' | 'press'. The caller has checked access. */
    private function build(int $k, int $p, string $mode): array
    {
        $member = $mode === 'member';
        $access = $this->access();
        $ladder = $access->ancestors($k, $p);

        $rows = $this->brandRows($ladder);
        $allMarks = $this->loadMarks($ladder);

        // Per rung: token, contributes, names, decoded row, ORK heraldry, marks.
        $rungs = [];
        foreach ($ladder as $i => [$rk, $rp]) {
            $key = self::key($rk, $rp);
            $row = $rows[$key] ?? null;
            $rungs[] = [
                'k' => $rk,
                'p' => $rp,
                'self' => $i === 0,
                'token' => ImpAccess::scopeToken($rk, $rp),
                'on' => $i === 0 || $access->isEnabled($rk, $rp),
                'has' => $row !== null,
                'row' => self::decodeRow($row),
                'names' => $this->names($rk, $rp),
                'heraldry' => $this->orkHeraldry($rk, $rp),
                'marks' => $allMarks[$key] ?? [],
            ];
        }
        $contrib = array_values(array_filter($rungs, static fn (array $r) => $r['on']));
        $me = $rungs[0];

        // Marks a rung may show at this audience.
        $visible = function (array $rung, array $mark) use ($mode): bool {
            if ($mode !== 'member' && $mark['internal']) {
                return false;
            }
            if ($mode === 'public' && !$rung['self'] && !$rung['row']['public_on']) {
                return false;
            }
            return true;
        };

        // ---- identity: palette + fill ----
        $palette = null;
        $fill = null;
        foreach ($contrib as $r) {
            if ($r['row']['palette'] !== []) {
                $palette = array_map(fn (array $c) => self::paletteEntry($c, $r['token']), $r['row']['palette']);
                $fill = self::fillFrom($r['row']['fill'], $r['row']['palette'], $r['token']);
                break;
            }
        }
        if ($palette === null) {
            $palette = [self::paletteEntry(['key' => 'default', 'name' => 'Navy', 'hex' => self::FLOOR_HEX, 'role' => 'primary', 'print' => ''], 'default')];
            $fill = self::fillFrom(null, [['key' => 'default', 'hex' => self::FLOOR_HEX, 'role' => 'primary']], 'default');
        }

        // ---- identity: fonts ----
        $font = static function (string $col) use ($contrib): array {
            foreach ($contrib as $r) {
                $key = $r['row'][$col];
                if (in_array($key, self::FONT_KEYS, true)) {
                    return ['key' => $key, 'label' => self::FONT_LABELS[$key], 'from' => $r['token'], 'note' => $r['row']['font_note']];
                }
            }
            return ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default', 'note' => ''];
        };
        $title = $font('title_font');
        $body = $font('body_font');
        $fonts = [
            'title' => ['key' => $title['key'], 'label' => $title['label'], 'from' => $title['from']],
            'body' => ['key' => $body['key'], 'label' => $body['label'], 'from' => $body['from']],
            'note' => $title['note'],
            'noteFrom' => $title['from'] === 'default' ? '' : $title['from'],
        ];

        // ---- identity: taglines ----
        $taglines = [];
        foreach ($contrib as $r) {
            if ($r['row']['taglines'] !== []) {
                foreach ($r['row']['taglines'] as $t) {
                    $taglines[] = ['text' => $t, 'from' => $r['token']];
                }
                break;
            }
        }

        // ---- identity: primary mark (Ruling 9) and the marks list ----
        $primary = null;
        foreach ($rungs as $r) {
            $ownMarks = $r['on'] ? array_values(array_filter(
                $r['marks'],
                fn (array $m) => $m['source'] === 'upload' && $m['full'] && $visible($r, $m)
            )) : [];
            if ($r['on'] && $r['row']['primary_kind'] === 'mark') {
                foreach ($ownMarks as $m) {
                    if ($m['id'] === $r['row']['primary_mark_id'] && !$m['internal']) {
                        $primary = ['rung' => $r, 'mark' => $m];
                        break 2;
                    }
                }
            }
            if ($r['heraldry'] !== null) {
                $primary = ['rung' => $r, 'mark' => null];
                break;
            }
            foreach ($ownMarks as $m) {
                if (!$m['internal']) {
                    $primary = ['rung' => $r, 'mark' => $m];
                    break 2;
                }
            }
        }

        $list = [];
        foreach ($rungs as $r) {
            if ($r['heraldry'] !== null) {
                $list[] = $this->heraldryMark($r, $mode);
            }
            if (!$r['on']) {
                continue;
            }
            foreach ($r['marks'] as $m) {
                if ($m['source'] === 'upload' && $m['full'] && $visible($r, $m)) {
                    $list[] = self::uploadMark($m, $r['token']);
                }
            }
        }
        $primaryId = $primary === null ? 'orkh-a'
            : ($primary['mark'] === null ? 'orkh-' . $primary['rung']['token'] : $primary['mark']['id']);
        $marks = [];
        $rest = [];
        foreach ($list as $m) {
            $m['primary'] = $m['id'] === $primaryId;
            if ($m['primary']) {
                $marks[] = $m;
            } else {
                $rest[] = $m;
            }
        }
        $marks = array_merge($marks, $rest);

        // ---- guidance ----
        $hashtags = [];
        $seen = [];
        $requiredLines = [];
        $rules = [];
        $voiceWords = [];
        $voiceNotes = [];
        $about = [];
        $alsoTag = [];
        foreach ($contrib as $r) {
            $d = $r['row'];
            $own = $r['self'];
            foreach ($d['hashtags'] as $h) {
                if (!$own && !$h['below']) {
                    continue;
                }
                $lc = strtolower($h['tag']);
                if (isset($seen[$lc])) {
                    $hashtags[$seen[$lc]]['required'] = $hashtags[$seen[$lc]]['required'] || $h['required'];
                    continue;
                }
                $seen[$lc] = count($hashtags);
                $hashtags[] = ['tag' => $h['tag'], 'required' => $h['required'], 'from' => $r['token']];
            }
            foreach ($d['required'] as $l) {
                if ($own || $l['below']) {
                    $requiredLines[] = ['text' => $l['text'], 'from' => $r['token']];
                }
            }
            foreach ($d['rules'] as $rule) {
                if (($own || $rule['below']) && ($member || !$rule['internal'])) {
                    $rules[] = ['kind' => $rule['kind'], 'text' => $rule['text'], 'internal' => $rule['internal'], 'from' => $r['token']];
                }
            }
            if ($own || $d['voice_below']) {
                foreach ($d['voice_words'] as $w) {
                    $voiceWords[] = ['text' => $w, 'from' => $r['token']];
                }
                if ($d['voice_note'] !== '' && ($member || !$d['voice_internal'])) {
                    $voiceNotes[] = ['text' => $d['voice_note'], 'internal' => $d['voice_internal'], 'from' => $r['token']];
                }
            }
            if ($d['about_one'] !== '' || $d['about_short'] !== '' || $d['about_long'] !== '') {
                $about[] = ['one' => $d['about_one'], 'short' => $d['about_short'], 'long' => $d['about_long'], 'from' => $r['token']];
            }
            if (!$own) {
                foreach ($d['handles'] as $h) {
                    $alsoTag[] = self::handleOut($h) + ['from' => $r['token']];
                }
                if ($d['website'] !== '') {
                    $alsoTag[] = ['platform' => 'website', 'label' => 'Website', 'handle' => '', 'url' => $d['website'], 'from' => $r['token']];
                }
            }
        }
        // Required first, then ladder order (usort is stable).
        usort($hashtags, static fn (array $a, array $b) => (int) $b['required'] <=> (int) $a['required']);

        $website = $me['row']['website'];
        $websiteFrom = $website !== '' ? 'own' : '';
        if ($website === '') {
            $website = self::cleanUrl($this->orkUrl($k, $p), false);
            $websiteFrom = $website !== '' ? 'ork' : '';
        }

        // ---- sources, updated, public, lastChange ----
        $sources = [];
        foreach ($rungs as $r) {
            $sources[$r['token']] = $mode === 'press'
                ? ['name' => $r['names']['fullName'], 'publicOn' => $r['row']['public_on'] && $r['on']]
                : $r['names']['fullName'];
        }
        $sources['default'] = $mode === 'press' ? ['name' => 'ORK default', 'publicOn' => true] : 'ORK default';

        $updated = '';
        foreach ($contrib as $r) {
            if ($r['has'] && $r['row']['updated_at'] !== '' && substr($r['row']['updated_at'], 0, 10) > $updated) {
                $updated = substr($r['row']['updated_at'], 0, 10);
            }
        }
        $state = $this->publicState($k, $p);
        $names = $me['names'];

        $brand = [
            'v' => self::CONTRACT,
            'scope' => [
                'token' => $me['token'],
                'level' => $p > 0 ? 'park' : ($k > 0 ? 'kingdom' : 'amtgard'),
                'name' => $names['name'],
                'rank' => $names['rank'],
                'fullName' => $names['fullName'],
                'shortName' => $me['row']['short_name'] !== '' ? $me['row']['short_name'] : $names['name'],
            ],
            'etag' => '',
            'updated' => $updated,
            'own' => self::ownFlags($me['row'], $me['marks']),
            'palette' => $palette,
            'fill' => $fill,
            'fonts' => $fonts,
            'marks' => $marks,
            'words' => [
                'taglines' => $taglines,
                'hashtags' => $hashtags,
                'handles' => array_map(static fn (array $h) => self::handleOut($h), $me['row']['handles']),
                'alsoTag' => $alsoTag,
                'website' => $website,
                'websiteFrom' => $websiteFrom,
                'about' => $about,
                'requiredLines' => $requiredLines,
            ],
            'voice' => ['words' => $voiceWords, 'notes' => $voiceNotes, 'rules' => $rules],
            'sources' => $sources,
            'public' => ['on' => $state['On'], 'listed' => $state['Listed'], 'url' => $state['Url']],
            'lastChange' => null,
        ];
        $hashable = $brand;
        unset($hashable['etag'], $hashable['lastChange']);
        $brand['etag'] = 'b-' . substr(sha1((string) json_encode($hashable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
        if ($member) {
            $brand['lastChange'] = $this->lastChange($k, $p);
        }
        return $brand;
    }

    // -----------------------------------------------------------------------
    // Loading
    // -----------------------------------------------------------------------

    private static function key(int $k, int $p): string
    {
        return $k . ':' . $p;
    }

    /** The ladder's brand rows in one query, keyed "k:p". */
    private function brandRows(array $ladder): array
    {
        $out = [];
        foreach ($this->rows('SELECT * FROM ' . DB_PREFIX . 'imp_brand WHERE (kingdom_id, park_id) IN (' . self::pairs($ladder) . ')') as $r) {
            $out[self::key((int) $r['kingdom_id'], (int) $r['park_id'])] = $r;
        }
        return $out;
    }

    /**
     * Every active mark of the ladder's rungs with its files, in one joined
     * query, keyed "k:p", each rung's list in sort order.
     */
    private function loadMarks(array $ladder): array
    {
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT m.imp_brand_mark_id, m.kingdom_id, m.park_id, m.source, m.name, m.kind, m.clear_space,
                    m.min_px, m.min_in, m.blazon, m.internal, m.sort_order,
                    f.imp_brand_mark_file_id, f.version, f.ext, f.width, f.height, f.transparent
               FROM {$px}imp_brand_mark m
               LEFT JOIN {$px}imp_brand_mark_file f ON f.imp_brand_mark_id = m.imp_brand_mark_id
              WHERE m.status = 'active' AND (m.kingdom_id, m.park_id) IN (" . self::pairs($ladder) . ')
              ORDER BY m.sort_order, m.imp_brand_mark_id, f.imp_brand_mark_file_id'
        );
        $byId = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_brand_mark_id'];
            if (!isset($byId[$id])) {
                $cs = (string) $r['clear_space'];
                $byId[$id] = [
                    'id' => $id,
                    'scope' => self::key((int) $r['kingdom_id'], (int) $r['park_id']),
                    'source' => (string) $r['source'],
                    'name' => (string) $r['name'],
                    'kind' => (string) $r['kind'],
                    'clearSpaceKey' => array_key_exists($cs, self::CLEAR_SPACE) ? $cs : 'small',
                    'minPx' => (int) $r['min_px'],
                    'minIn' => (float) $r['min_in'],
                    'blazon' => (string) $r['blazon'],
                    'internal' => (int) $r['internal'] === 1,
                    'full' => false,
                    'versions' => ['full' => null, 'dark' => null, 'mono' => null],
                ];
            }
            if ($r['imp_brand_mark_file_id'] !== null && $r['imp_brand_mark_file_id'] !== '') {
                $v = (string) $r['version'];
                $byId[$id]['versions'][$v] = self::fileVersion($r);
                if ($v === 'full') {
                    $byId[$id]['full'] = true;
                }
            }
        }
        $out = [];
        foreach ($byId as $m) {
            $out[$m['scope']][] = $m;
        }
        return $out;
    }

    /** "(k,p),(k,p)" of integers. */
    private static function pairs(array $ladder): string
    {
        return implode(',', array_map(static fn (array $r) => '(' . (int) $r[0] . ',' . (int) $r[1] . ')', $ladder));
    }

    private static function fileVersion(array $r): array
    {
        $id = (int) $r['imp_brand_mark_file_id'];
        $base = defined('UIR') ? UIR : 'index.php?Route=';
        return [
            'url' => self::rootRelative($base . 'ImpBrand/file/' . $id . '.display'),
            'master' => self::rootRelative($base . 'ImpBrand/file/' . $id . '.master'),
            'thumb' => self::rootRelative($base . 'ImpBrand/file/' . $id . '.thumb'),
            'w' => (int) $r['width'],
            'h' => (int) $r['height'],
            'transparent' => (int) $r['transparent'] === 1,
            'ext' => (string) $r['ext'] === 'jpg' ? 'jpg' : 'png',
        ];
    }

    /** Path + query of a URL, so canvases never taint. */
    private static function rootRelative(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        return $path . ($query !== null && $query !== false && $query !== '' ? '?' . $query : '');
    }

    /** ['name', 'rank', 'fullName'] from ImpAccess::wordmark; Amtgard is 'Amtgard'. */
    private function names(int $k, int $p): array
    {
        if ($k === 0 && $p === 0) {
            return ['name' => 'Amtgard', 'rank' => '', 'fullName' => 'Amtgard'];
        }
        $w = $this->access()->wordmark($k, $p);
        if ((int) $w['Status'] !== 0) {
            return ['name' => '', 'rank' => '', 'fullName' => ''];
        }
        $name = (string) $w['Name'];
        $rank = (string) $w['Rank'];
        return ['name' => $name, 'rank' => $rank, 'fullName' => trim($rank . ' ' . $name)];
    }

    /**
     * The rung's ORK heraldry when a file is on file: ['url' (root-relative),
     * 'w', 'h', 'ext']; Amtgard's is the phoenix. null when there is none.
     */
    private function orkHeraldry(int $k, int $p): ?array
    {
        if ($k === 0 && $p === 0) {
            $path = DIR_ASSETS . self::PHOENIX;
            $size = is_file($path) ? @getimagesize($path) : false;
            return [
                'url' => self::rootRelative(HTTP_ASSETS . self::PHOENIX),
                'w' => $size ? (int) $size[0] : 0,
                'h' => $size ? (int) $size[1] : 0,
                'ext' => 'png',
            ];
        }
        if ($k < 0 || $p < 0) {
            return null;
        }
        $park = $p > 0;
        $url = (string) (Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => $park ? 'Park' : 'Kingdom', 'Id' => $park ? $p : $k])['Url'] ?? '');
        if (strpos($url, '?v=') === false) {
            return null;
        }
        $ext = str_contains((string) parse_url($url, PHP_URL_PATH), '.png') ? 'png' : 'jpg';
        $file = ($park ? DIR_PARK_HERALDRY : DIR_KINGDOM_HERALDRY) . sprintf($park ? '%05d' : '%04d', $park ? $p : $k) . '.' . $ext;
        $size = is_file($file) ? @getimagesize($file) : false;
        return ['url' => self::rootRelative($url), 'w' => $size ? (int) $size[0] : 0, 'h' => $size ? (int) $size[1] : 0, 'ext' => $ext];
    }

    /** The linked ORK heraldry as a mark, with its settings row (source 'ork') when one exists. */
    private function heraldryMark(array $rung, string $mode): array
    {
        $h = $rung['heraldry'];
        $settings = null;
        foreach ($rung['marks'] as $m) {
            if ($m['source'] === 'ork') {
                $settings = $m;
                break;
            }
        }
        $full = ['url' => $h['url'], 'master' => $h['url'], 'thumb' => $h['url'], 'w' => $h['w'], 'h' => $h['h'], 'transparent' => false, 'ext' => $h['ext']];
        // Its optional dark and one-colour files are uploads: public pages serve them only from a scope whose page is on.
        $filesShown = $settings !== null && $rung['on']
            && ($mode !== 'public' || $rung['self'] || $rung['row']['public_on']);
        $isAmtgard = $rung['k'] === 0 && $rung['p'] === 0;
        return [
            'id' => 'orkh-' . $rung['token'],
            'kind' => 'heraldry',
            'name' => $settings !== null && $settings['name'] !== '' ? $settings['name'] : $this->orkMarkName((int) $rung['k'], (int) $rung['p']),
            'primary' => false,
            'linked' => true,
            'internal' => false,
            'clearSpace' => self::CLEAR_SPACE[$settings['clearSpaceKey'] ?? 'small'],
            'minPx' => $settings['minPx'] ?? 64,
            'minIn' => $settings['minIn'] ?? 0.75,
            'blazon' => $settings['blazon'] ?? '',
            'from' => $rung['token'],
            'versions' => [
                'full' => $full,
                'dark' => $filesShown ? $settings['versions']['dark'] : null,
                'mono' => $filesShown ? $settings['versions']['mono'] : null,
            ],
        ];
    }

    private static function uploadMark(array $m, string $from): array
    {
        return [
            'id' => $m['id'],
            'kind' => $m['kind'],
            'name' => $m['name'],
            'primary' => false,
            'linked' => false,
            'internal' => $m['internal'],
            'clearSpace' => self::CLEAR_SPACE[$m['clearSpaceKey']],
            'minPx' => $m['minPx'],
            'minIn' => $m['minIn'],
            'blazon' => $m['blazon'],
            'from' => $from,
            'versions' => $m['versions'],
        ];
    }

    private function orkUrl(int $k, int $p): string
    {
        if ($p > 0) {
            $r = $this->row('SELECT url FROM ' . DB_PREFIX . 'park WHERE park_id = :p', ['p' => $p]);
        } elseif ($k > 0) {
            $r = $this->row('SELECT url FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :k', ['k' => $k]);
        } else {
            return '';
        }
        return $r === null ? '' : (string) $r['url'];
    }

    /** The persona and time of the scope's latest log row, or null. */
    private function lastChange(int $k, int $p): ?array
    {
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT l.created_at, COALESCE(m.persona, '') AS persona
               FROM {$px}imp_brand_log l
               LEFT JOIN {$px}mundane m ON m.mundane_id = l.actor_id
              WHERE l.kingdom_id = :k AND l.park_id = :p
              ORDER BY l.imp_brand_log_id DESC
              LIMIT 1",
            ['k' => $k, 'p' => $p]
        );
        return $r === null ? null : ['persona' => (string) $r['persona'], 'at' => (string) $r['created_at']];
    }

    private function scopeExists(int $k, int $p): bool
    {
        if ($k === 0 && $p === 0) {
            return true;
        }
        if ($k < 0 || $p < 0) {
            return false;
        }
        $s = $this->access()->resolveScope(ImpAccess::scopeToken($k, $p));
        return $s !== null && (int) $s['kingdom_id'] === $k;
    }

    // -----------------------------------------------------------------------
    // Decoding a stored row (null = no row: every value empty)
    // -----------------------------------------------------------------------

    private static function json($raw): array
    {
        $v = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($v) ? $v : [];
    }

    private static function str($v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    private static function flag($v, bool $default): bool
    {
        return $v === null ? $default : (bool) $v;
    }

    private static function decodeRow(?array $row): array
    {
        $r = $row ?? [];
        $palette = [];
        foreach (self::json($r['palette_json'] ?? '') as $c) {
            if (!is_array($c)) {
                continue;
            }
            $hex = strtolower(self::str($c['hex'] ?? ''));
            if (preg_match('/^#[0-9a-f]{6}$/', $hex) !== 1) {
                continue;
            }
            $role = self::str($c['role'] ?? '');
            $palette[] = [
                'key' => self::str($c['key'] ?? ''),
                'name' => self::str($c['name'] ?? ''),
                'hex' => $hex,
                'role' => in_array($role, ['primary', 'secondary', 'accent'], true) ? $role : 'accent',
                'print' => self::str($c['print'] ?? ''),
            ];
        }
        // palette[0] is always the primary colour; the first entry stands in if none is marked.
        $roleRank = ['primary' => 0, 'secondary' => 1, 'accent' => 2];
        usort($palette, static fn (array $a, array $b) => $roleRank[$a['role']] <=> $roleRank[$b['role']]);
        if ($palette !== [] && $palette[0]['role'] !== 'primary') {
            $palette[0]['role'] = 'primary';
        }

        $fill = null;
        $f = self::json($r['fill_json'] ?? '');
        if ($f !== []) {
            $mode = self::str($f['mode'] ?? '');
            $dir = self::str($f['dir'] ?? '');
            $fill = [
                'mode' => in_array($mode, ['solid', 'tone', 'custom'], true) ? $mode : 'solid',
                'c1' => self::str($f['c1'] ?? ''),
                'c2' => self::str($f['c2'] ?? ''),
                'dir' => $dir === 'diagonal' ? 'diagonal' : 'across',
            ];
        }

        $hashtags = [];
        foreach (self::json($r['hashtags_json'] ?? '') as $h) {
            $tag = is_array($h) ? self::cleanHashtag(self::str($h['tag'] ?? '')) : null;
            if ($tag !== null) {
                $hashtags[] = ['tag' => $tag, 'required' => self::flag($h['required'] ?? null, false), 'below' => self::flag($h['below'] ?? null, true)];
            }
        }
        $handles = [];
        foreach (self::json($r['handles_json'] ?? '') as $h) {
            if (is_array($h) && isset(self::PLATFORM_LABELS[self::str($h['platform'] ?? '')])) {
                $handles[] = ['platform' => self::str($h['platform']), 'handle' => self::str($h['handle'] ?? ''), 'url' => self::str($h['url'] ?? '')];
            }
        }
        $required = [];
        foreach (self::json($r['required_json'] ?? '') as $l) {
            $text = is_array($l) ? self::str($l['text'] ?? '') : '';
            if ($text !== '') {
                $required[] = ['text' => $text, 'below' => self::flag($l['below'] ?? null, true)];
            }
        }
        $rules = [];
        foreach (self::json($r['rules_json'] ?? '') as $l) {
            $text = is_array($l) ? self::str($l['text'] ?? '') : '';
            if ($text !== '') {
                $rules[] = [
                    'kind' => ($l['kind'] ?? '') === 'dont' ? 'dont' : 'do',
                    'text' => $text,
                    'below' => self::flag($l['below'] ?? null, true),
                    'internal' => self::flag($l['internal'] ?? null, false),
                ];
            }
        }
        $strings = static fn (array $list): array => array_values(array_filter(array_map([self::class, 'str'], $list), static fn ($s) => $s !== ''));
        $kind = self::str($r['primary_kind'] ?? 'auto');

        return [
            'short_name' => self::str($r['short_name'] ?? ''),
            'palette' => $palette,
            'fill' => $fill,
            'title_font' => self::str($r['title_font'] ?? ''),
            'body_font' => self::str($r['body_font'] ?? ''),
            'font_note' => self::str($r['font_note'] ?? ''),
            'primary_kind' => in_array($kind, ['auto', 'ork', 'mark'], true) ? $kind : 'auto',
            'primary_mark_id' => (int) ($r['primary_mark_id'] ?? 0),
            'taglines' => $strings(self::json($r['taglines_json'] ?? '')),
            'hashtags' => $hashtags,
            'handles' => $handles,
            'website' => self::cleanUrl((string) ($r['website'] ?? ''), true),
            'about_one' => self::str($r['about_one'] ?? ''),
            'about_short' => self::str($r['about_short'] ?? ''),
            'about_long' => trim((string) ($r['about_long'] ?? '')),
            'required' => $required,
            'voice_words' => $strings(self::json($r['voice_words_json'] ?? '')),
            'voice_note' => self::str($r['voice_note'] ?? ''),
            'voice_internal' => (int) ($r['voice_internal'] ?? 0) === 1,
            'voice_below' => (int) ($r['voice_below'] ?? 0) === 1,
            'rules' => $rules,
            'public_on' => (int) ($r['public_on'] ?? 0) === 1,
            'public_listed' => (int) ($r['public_listed'] ?? 0) === 1,
            'updated_at' => (string) ($r['updated_at'] ?? ''),
        ];
    }

    /** What the scope itself has saved. $marks: the scope's active marks from loadMarks(). */
    private static function ownFlags(array $d, array $marks): array
    {
        $flags = [
            'palette' => $d['palette'] !== [],
            'fonts' => $d['title_font'] !== '' || $d['body_font'] !== '' || $d['font_note'] !== '',
            'marks' => $d['primary_kind'] !== 'auto'
                || array_filter($marks, static fn (array $m) => $m['source'] === 'upload') !== [],
            'words' => $d['short_name'] !== '' || $d['taglines'] !== [] || $d['hashtags'] !== [] || $d['handles'] !== []
                || $d['website'] !== '' || $d['about_one'] !== '' || $d['about_short'] !== '' || $d['about_long'] !== ''
                || $d['required'] !== [],
            'voice' => $d['voice_words'] !== [] || $d['voice_note'] !== '' || $d['rules'] !== [],
        ];
        return ['any' => in_array(true, $flags, true)] + $flags;
    }

    private static function paletteEntry(array $c, string $from): array
    {
        $facts = self::colorFacts($c['hex']);
        return [
            'key' => $c['key'],
            'name' => $c['name'],
            'hex' => $c['hex'],
            'rgb' => $facts['rgb'],
            'role' => $c['role'],
            'print' => $c['print'] ?? '',
            'text' => $facts['text'],
            'contrast' => $facts['contrast'],
            'metal' => $facts['metal'],
            'hard' => $facts['hard'],
            'from' => $from,
        ];
    }

    /** The resolved fill of a palette: $fill names palette keys; null or a missing key = primary, solid. */
    private static function fillFrom(?array $fill, array $palette, string $from): array
    {
        $hexOf = [];
        foreach ($palette as $c) {
            $hexOf[$c['key']] = $c['hex'];
        }
        $primary = $palette[0]['hex'];
        $mode = 'solid';
        $c1 = $primary;
        $c2 = '';
        $dir = 'across';
        if ($fill !== null && isset($hexOf[$fill['c1']])) {
            $c1 = $hexOf[$fill['c1']];
            $dir = $fill['dir'];
            if ($fill['mode'] === 'custom') {
                if (isset($hexOf[$fill['c2']]) && $fill['c2'] !== $fill['c1']) {
                    $mode = 'custom';
                    $c2 = $hexOf[$fill['c2']];
                }
            } else {
                $mode = $fill['mode'];
            }
        }
        return [
            'mode' => $mode,
            'c1' => $c1,
            'c2' => $c2,
            'dir' => $dir,
            'stops' => $mode === 'custom' ? [$c1, $c2] : [$c1],
            'angle' => $dir === 'diagonal' ? 135 : 90,
            'from' => $from,
        ];
    }

    private static function handleOut(array $h): array
    {
        return [
            'platform' => $h['platform'],
            'label' => self::PLATFORM_LABELS[$h['platform']] ?? $h['platform'],
            'handle' => $h['handle'],
            'url' => $h['url'],
        ];
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function rgb(string $hex): ?array
    {
        $h = strtolower(trim($hex));
        if (preg_match('/^#[0-9a-f]{6}$/', $h) !== 1) {
            return null;
        }
        return [(int) hexdec(substr($h, 1, 2)), (int) hexdec(substr($h, 3, 2)), (int) hexdec(substr($h, 5, 2))];
    }

    private static function luminance(array $rgb): float
    {
        $c = array_map(static function (int $v): float {
            $v /= 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, $rgb);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
