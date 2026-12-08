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
 * This file holds the reads and the pure statics. Saves, marks, the log and
 * the public switch are added by later tasks.
 */
class ImpBrand
{
    use ImpDb;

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
    /** The 34 brandable faces: every ImpBrandCore.FONTS entry with google === false. Parity-tested (section 9.2). */
    public const FONT_KEYS = ['open-sans', 'cinzel', 'cinzel-decorative', 'marcellus-sc', 'cormorant-unicase', 'eb-garamond',
        'im-fell', 'luxurious-roman', 'grenze-gotisch', 'pirata-one', 'texturina', 'black-chancery', 'medieval-sharp',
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
        'im-fell' => 'IM Fell English', 'luxurious-roman' => 'Luxurious Roman', 'grenze-gotisch' => 'Grenze Gotisch',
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
     * full-colour file. An unknown scope answers false / false.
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
            'name' => $settings !== null && $settings['name'] !== '' ? $settings['name'] : ($isAmtgard ? 'Amtgard phoenix' : 'Heraldry (from the ORK)'),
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
