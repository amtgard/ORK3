<?php

/**
 * BattleGameFeatures — the shared frame of the battle game library's creative additions (phase 9, spec 17.1).
 *
 * One flag per addition (BGL_CA_<NAME>, defined false in config.dist.php). This class is the ONLY reader of those flags, and the only
 * place the core pages learn that an addition exists: a core template calls bgl_slot('<slot>', $ctx) or bgl_addons('<page>'), and a
 * slot with no enabled renderer prints nothing, so with every flag off a page is byte-for-byte the page without this file.
 *
 * To CUT an addition: delete its own files (tests/Unit/BattleGameFeaturesCutTest.php lists them), its delimited block in this file
 * ("---- CA-nn ... ---- end CA-nn ----"), its delimited method groups in controller.BattleGameX.php, controller.BattleGameXAjax.php and
 * model.BattleGameX.php, and drop its tables (the migration ends with the DROP statements). Nothing else refers to it.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`, so the constructor stays public and default.
 * Slot renderers return already-escaped HTML.
 */
class BattleGameFeatures
{
    /** name => constant */
    public const FLAGS = [
        'card' => 'BGL_CA_CARD', 'narrate' => 'BGL_CA_NARRATE', 'random' => 'BGL_CA_RANDOM', 'runner' => 'BGL_CA_RUNNER', 'plan' => 'BGL_CA_PLAN',
        'collections' => 'BGL_CA_COLLECTIONS', 'feedback' => 'BGL_CA_FEEDBACK', 'hints' => 'BGL_CA_HINTS', 'kit' => 'BGL_CA_KIT', 'export' => 'BGL_CA_EXPORT',
    ];

    /** Slot names the core exposes: server (template) slots first, then the client slots of the suggestions panel. */
    public const SLOTS = [
        'game_view_top', 'game_view_primary', 'game_view_actions', 'game_view_notes', 'game_view_stats', 'game_view_props', 'game_view_credit',
        'game_edit_extra', 'game_edit_side', 'library_toolbar', 'library_tabs', 'library_scope_top', 'library_nav', 'library_card_actions',
        'suggest_filters', 'suggest_row_actions', 'suggest_row_notes', 'play_logged',
    ];

    /** Pages that can load addon scripts. */
    public const PAGES = ['game_view', 'game_edit', 'library', 'suggest'];

    /** @var array<string, bool>|null tests only: name => on, winning over the constants */
    private static ?array $override = null;

    /** True when the addition's constant is defined and exactly true (an install whose config.php predates it has it off). */
    public static function on(string $name): bool
    {
        if (self::$override !== null && array_key_exists($name, self::$override)) {
            return self::$override[$name] === true;
        }
        $const = static::flagConstant($name);
        return $const !== null && defined($const) && constant($const) === true;
    }

    /** The config constant of an addition (a seam: a test subclass can map a name to an undefined constant). */
    protected static function flagConstant(string $name): ?string
    {
        return self::FLAGS[$name] ?? null;
    }

    /** Tests only. `override(['card' => false])` forces those names; `override(null)` goes back to the config. */
    public static function override(?array $map): void
    {
        self::$override = $map;
    }

    /** Tests only: every addition off, as if no flag were set. */
    public static function allOff(): void
    {
        self::$override = array_fill_keys(array_keys(self::FLAGS), false);
    }

    /** Names of the additions that are on. */
    public static function enabled(): array
    {
        return array_values(array_filter(array_keys(self::FLAGS), static fn ($n) => self::on($n)));
    }

    /**
     * Enabled additions' server slot renderers: slot => list<callable(array $ctx): string>. One delimited block per addition.
     *
     * @return array<string, list<callable>>
     */
    public static function slots(): array
    {
        $s = [];
        // ---- CA-01 card ----
        if (self::on('card')) {
            $s['game_view_actions'][] = [BattleGameCardSlots::class, 'actions'];
        }
        // ---- end CA-01 ----
        // ---- CA-02 narrate ----
        if (self::on('narrate')) {
            $s['game_view_top'][]   = [BattleGameNarrateSlots::class, 'top'];
            $s['game_edit_extra'][] = [BattleGameNarrateSlots::class, 'edit'];
        }
        // ---- end CA-02 ----
        // ---- CA-03 random ----
        if (self::on('random')) {
            $s['library_toolbar'][] = [BattleGameRandomSlots::class, 'toolbar'];
        }
        // ---- end CA-03 ----
        // ---- CA-04 runner ----
        if (self::on('runner')) {
            $s['game_view_primary'][]    = [BattleGameRunnerSlots::class, 'primary'];
            $s['library_card_actions'][] = [BattleGameRunnerSlots::class, 'card'];
        }
        // ---- end CA-04 ----
        // ---- CA-05 plan ----
        if (self::on('plan')) {
            $s['game_view_actions'][] = [BattleGamePlanSlots::class, 'actions'];
            $s['library_nav'][]       = [BattleGamePlanSlots::class, 'nav'];
        }
        // ---- end CA-05 ----
        // ---- CA-06 collections ----
        if (self::on('collections')) {
            $s['library_nav'][]        = [BattleGameCollectionSlots::class, 'nav'];
            $s['game_view_actions'][]  = [BattleGameCollectionSlots::class, 'actions'];
        }
        // ---- end CA-06 ----
        // ---- CA-07 feedback ----
        if (self::on('feedback')) {
            $s['game_view_stats'][] = [BattleGameFeedbackSlots::class, 'stats'];
        }
        // ---- end CA-07 ----
        // ---- CA-08 hints ----
        if (self::on('hints')) {
            $s['game_view_notes'][] = [BattleGameHintsSlots::class, 'notes'];
            $s['game_edit_side'][]  = [BattleGameHintsSlots::class, 'side'];
        }
        // ---- end CA-08 ----
        // ---- CA-09 kit ----
        if (self::on('kit')) {
            $s['game_view_props'][] = [BattleGameKitSlots::class, 'props'];
        }
        // ---- end CA-09 ----
        // ---- CA-10 export ----
        if (self::on('export')) {
            $s['game_view_actions'][] = [BattleGameExportSlots::class, 'actions'];
        }
        // ---- end CA-10 ----
        return $s;
    }

    /**
     * Server hooks of the additions: hook => list<callable(array $ctx): void>. A hook is data hygiene, not display, so it is registered
     * whether or not the addition's flag is on (an off addition can still hold rows). One delimited block per addition.
     *
     * @return array<string, list<callable>>
     */
    public static function hooks(): array
    {
        $h = [];
        // ---- CA-07 feedback ----
        $h['play_undone'][] = [BattleGameFeedback::class, 'onPlayUndone'];
        // ---- end CA-07 ----
        return $h;
    }

    /** One entry of the battle game pages' navigation (slot library_nav): $ctx is {uid, section, exact, park_id}. */
    public static function navLink(array $ctx, string $key, string $label, string $route): string
    {
        $on = ($ctx['section'] ?? '') === $key;
        return "\t\t\t" . '<a class="bgl-nav-link' . ($on ? ' is-active' : '') . '"' . ($on ? ' aria-current="' . (!empty($ctx['exact']) ? 'page' : 'true') . '"' : '')
            . ' href="' . htmlspecialchars(UIR . $route, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>' . "\n";
    }

    /** Run every handler of a hook; a handler that throws is skipped (an addition must never break a core action). */
    public static function fire(string $hook, array $ctx): void
    {
        foreach (self::hooks()[$hook] ?? [] as $fn) {
            try {
                $fn($ctx);
            } catch (Throwable $e) {
                // ignored on purpose
            }
        }
    }

    /**
     * Enabled additions' client scripts for a page (`game_view`, `game_edit`, `library` or `suggest`): list<{name, src, css?}>. The
     * addresses are absolute on this site (HTTP_TEMPLATE) and cache-busted with the file's mtime.
     *
     * @return list<array{name: string, src: string, css?: string}>
     */
    public static function clientAddons(string $page): array
    {
        if (!in_array($page, self::PAGES, true)) {
            return [];
        }
        $a = [];
        // ---- CA-01 card ----
        if (self::on('card')) {
            $a['suggest'][] = self::script('card', 'battlegame-x-card-row.js');
        }
        // ---- end CA-01 ----
        // ---- CA-02 narrate ----
        if (self::on('narrate')) {
            foreach (['game_view', 'game_edit'] as $pg) {
                $a[$pg][] = self::script('narrate', 'battlegame-x-narrate.js', 'battlegame-x-narrate.css');
            }
        }
        // ---- end CA-02 ----
        // ---- CA-03 random ----
        if (self::on('random')) {
            foreach (['library', 'suggest'] as $pg) {
                $a[$pg][] = self::script('random', 'battlegame-x-random.js', 'battlegame-x-random.css');
            }
        }
        // ---- end CA-03 ----
        // ---- CA-04 runner ----
        if (self::on('runner')) {
            $a['suggest'][] = self::script('runner', 'battlegame-x-runner-row.js');
        }
        // ---- end CA-04 ----
        // ---- CA-05 plan ----
        if (self::on('plan')) {
            foreach (['game_view', 'suggest'] as $pg) {
                $a[$pg][] = self::script('plan', 'battlegame-x-plan.js', 'battlegame-x-plan.css');
            }
        }
        // ---- end CA-05 ----
        // ---- CA-06 collections ----
        if (self::on('collections')) {
            $a['game_view'][] = self::script('collections', 'battlegame-x-collections.js', 'battlegame-x-collections.css');
        }
        // ---- end CA-06 ----
        // ---- CA-07 feedback ----
        if (self::on('feedback')) {
            foreach (['game_view', 'suggest'] as $pg) {
                $a[$pg][] = self::script('feedback', 'battlegame-x-feedback.js', 'battlegame-x-feedback.css');
            }
        }
        // ---- end CA-07 ----
        // ---- CA-08 hints ----
        if (self::on('hints')) {
            $a['game_edit'][] = self::script('hints', 'battlegame-x-hints.js', 'battlegame-x-hints.css');
        }
        // ---- end CA-08 ----
        // ---- CA-09 kit ----
        if (self::on('kit')) {
            $a['suggest'][] = self::script('kit', 'battlegame-x-kit.js', 'battlegame-x-kit.css');
        }
        // ---- end CA-09 ----
        // ---- CA-10 export ----
        if (self::on('export')) {
            $a['game_view'][] = self::script('export', 'battlegame-x-export.js', 'battlegame-x-export.css');
        }
        // ---- end CA-10 ----
        return array_values(array_filter($a[$page] ?? []));
    }

    /** One client script entry: the file under script/ and, optionally, one under style/. Null when the file is missing. */
    public static function script(string $name, string $file, ?string $css = null): ?array
    {
        $dir = DIR_UI . 'template/default/';
        if (!is_file($dir . 'script/' . $file)) {
            return null;
        }
        $out = ['name' => $name, 'src' => HTTP_TEMPLATE . 'default/script/' . $file . '?v=' . filemtime($dir . 'script/' . $file)];
        if ($css !== null && is_file($dir . 'style/' . $css)) {
            $out['css'] = HTTP_TEMPLATE . 'default/style/' . $css . '?v=' . filemtime($dir . 'style/' . $css);
        }
        return $out;
    }

    /** The concatenated output of every enabled renderer of a slot ('' for an unknown or empty slot). A renderer that throws is skipped. */
    public static function render(string $slot, array $ctx): string
    {
        if (!in_array($slot, self::SLOTS, true)) {
            return '';
        }
        $out = '';
        foreach (self::slots()[$slot] ?? [] as $fn) {
            try {
                $out .= (string) $fn($ctx);
            } catch (Throwable $e) {
                // An addition must never take a core page down.
            }
        }
        return $out;
    }

    /**
     * The script tags a core page prints for its addons: the list as `window.BglAddons`, then battlegame-x-slots.js, which loads each.
     * '' when no addon is enabled for the page.
     */
    public static function addonsHtml(string $page): string
    {
        $list = self::clientAddons($page);
        if (!$list) {
            return '';
        }
        $slots = self::script('slots', 'battlegame-x-slots.js');
        $json  = json_encode($list, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<script>window.BglAddons = ' . $json . ';</script>' . "\n"
            . ($slots !== null ? '<script src="' . htmlspecialchars($slots['src'], ENT_QUOTES, 'UTF-8') . '"></script>' . "\n" : '');
    }
}

/** Template helper: echoes nothing when the slot has no enabled renderer. */
function bgl_slot(string $slot, array $ctx = []): void
{
    echo BattleGameFeatures::render($slot, $ctx);
}

/** Template helper: the page's addon scripts, or nothing. */
function bgl_addons(string $page): void
{
    echo BattleGameFeatures::addonsHtml($page);
}
