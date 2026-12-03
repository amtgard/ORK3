<?php

declare(strict_types=1);

/**
 * Award certificate ("scroll") definitions and rendering.
 *
 * Artwork and layer designs originate in Arcanyst by Valory Fox — see NOTICE.
 *
 * NOTE: startup.php scans system/lib/ork3 and instantiates every class it finds
 * as Ork3::$Lib->scroll. The constructor must therefore take no arguments.
 */
class Scroll extends Ork3
{
    public const DEFAULT_RANKS = ['from' => 0, 'to' => 10];

    /**
     * The most certificates one print run may contain.
     *
     * Each one costs several domain queries to build and a full 2550x3300 page to
     * render, and the awards table holds ~391k rows, so both the bulk selection and
     * the render route stop here rather than accepting an unbounded list.
     */
    public const MAX_PRINT_RUN = 200;

    /**
     * How many certificates one BROWSER print job should contain.
     *
     * MAX_PRINT_RUN is the server's hard guard on a single render URL; this is the
     * separate, smaller number a bulk run should chunk itself into, because the
     * limit that actually bites is the print rasteriser's, not the database's. Named
     * here as a domain constant so the page and any future PDF service agree on one
     * value rather than each hard-coding its own.
     *
     * Front end, not domain, decides whether to use it — see the handoff note in
     * Model_Scrollery::awards_for_bulk().
     */
    public const PRINT_CHUNK = 25;

    /**
     * THE ALLOWLIST'S ONLY NON-ORDER MEMBERS — the two catalogue entries that are not
     * an award at all, but the placeholder a kingdom hangs its own honour from:
     * Custom Award (94) and Custom Title (246).
     *
     * Scrollery prints an award if and only if it resolves to a real, art-backed
     * order in scroll-orders.php, or its id is one of these two. Everything else —
     * every title, master, paragon, knighthood, associate title, noble title,
     * Defender, Weaponmaster, Dragonmaster, Warmaster, Esquire, bare Master, and
     * Order of the Walker in the Middle (31) — does not print. See OrderForAwardRow().
     *
     * Maintainer's words: "remove all awards from the drop-down other than Order of X
     * awards (the ladders). No titles, no masters, etc. Leave Custom Award and Custom
     * Title but specifically give a space for that to be typed in to replace the
     * 'Custom Title' or 'Custom Award' wording."
     *
     * WHY AN ALLOWLIST AND NOT THE 74-ID DENYLIST IT REPLACED: the denylist enumerated
     * what must not print, so anything the catalogue grew that nobody thought about —
     * a new title, a kingdom's orphan id, a class the buckets could not express — was
     * printable by default. It failed OPEN. This rule fails CLOSED: an award has to
     * earn its way in by having artwork, and the artwork is a file somebody drew.
     *
     * The old denylist is not gone in spirit — every one of its 74 ids is still
     * refused, and ScrollExcludedAwardsTest keeps that as an explicit regression
     * guard so a later loosening of the allowlist cannot quietly re-admit a
     * knighthood.
     *
     * ON AWARD 31 — "Order of the Walker in the Middle" is a genuine is_ladder award
     * with 379 grants and it is dropped anyway, by explicit decision, because
     * Scrollery has no artwork for it: it is the ONE ladder in the catalogue with no
     * entry in scroll-orders.php. That also drops Crystal Groves' "Master Reeve"
     * (a kingdomaward on base 31) as a side effect, with no name-matching heuristic —
     * 31 is the only ladder in the whole catalogue carrying off-pattern kingdom
     * names, exactly three of them, 33 grants.
     *
     * @var list<int>
     */
    public const CUSTOM_AWARD_IDS = [94, 246];

    /**
     * Custom Title, specifically — the half of CUSTOM_AWARD_IDS that is a title
     * rather than an award, and the only entry that takes an interstitial phrase.
     * See TitlePhrase().
     */
    public const CUSTOM_TITLE_AWARD_ID = 246;

    /** Custom Award, specifically — the half of CUSTOM_AWARD_IDS that is an award. */
    public const CUSTOM_AWARD_AWARD_ID = 94;

    /**
     * The interstitial line between the recipient's name and the title, for the two
     * custom entries only. A ranked award already has one — "with her third" — built
     * from the ordinal, and the template renders exactly one of the two.
     *
     * Different defaults because the two entries are different parts of speech.
     * A Custom Title names what someone IS ("with the title of / Fantastic Beast");
     * a Custom Award names a thing granted, and its custom_name values are frequently
     * already order-shaped in the real data — "Order of the Raider", "Order of the
     * Facade" — so "with the / Order of the Raider" reads as a sentence where the
     * title wording would not.
     *
     * Both are DEFAULTS, not fixed: the composer offers a "With phrase" field, and an
     * officer can reword or clear it per print. PHRASE_UNSET distinguishes "no override
     * supplied" from "overridden to empty", which is a real and different choice —
     * see TitlePhrase().
     */
    public const DEFAULT_TITLE_PHRASE = 'with the title of';

    public const DEFAULT_AWARD_PHRASE = 'with the';

    /** Sentinel: no override supplied. Any string, including '', is an override. */
    public const PHRASE_UNSET = "\0unset";

    /**
     * The catalogue names those two entries carry. They are placeholders — the ORK's
     * internal word for "this kingdom made something up" — never the honour's name,
     * so ResolveTitle() must not print them on a certificate.
     *
     * "Nonnoble Title" and "Noble Title" are the same kind of slot under another
     * name: one kingdom's Custom Award kingdomaward is literally called "Nonnoble
     * Title" (1,168 grants), and 88 grants carry "Nonnoble Title" / "Non-Noble Title"
     * as their custom_name. Matched after CustomNameKey() folds case, hyphens and
     * spacing, so every spelling of the slot reads as the slot.
     *
     * @var list<string>
     */
    private const CUSTOM_PLACEHOLDER_NAMES = ['custom award', 'custom title', 'nonnoble title', 'noble title'];

    /**
     * Custom Award (94) names that are not an honour Scrollery prints, by pattern —
     * see RefusedCustomAwardName(). Matched against CustomNameKey()'s folded form
     * (lower case, apostrophes dropped, every other non-letter/digit a single space).
     *
     * The award catalogue's own classes are the model: the grant picker's
     * Award::OptionGroupLabelFor() sorts catalogue rows into Knighthoods,
     * Masterhoods, Paragons, Noble Titles and Associate Titles from their peerage and
     * is_title columns, and every one of those groups is refused by policy
     * (DENIED_EXCLUDED). A Custom Award has no such columns — its name is free text —
     * so the same classes are recognised by the names those catalogue rows carry
     * (Knight of the Flame, Master Rose, Dragonmaster, Weaponmaster, Paragon Bard,
     * Esquire, Squire, Page, Man-at-Arms, Apprentice, Defender, Warlord, Lord, Baron,
     * Duchess ...) plus the shapes the real data writes them in.
     *
     * @var array<string, string> reason => regex over the folded name
     */
    private const REFUSED_CUSTOM_AWARD_PATTERNS = [
        // "Title: Shadow Boxer", "Non-Noble: Bane of Bears", "Master Title".
        'title'      => '/\b(title|titled|non ?noble|nonnoble|noble)\b/',
        // Knighthoods, Paragons, Associate Titles, and the two title_class-10
        // catalogue titles that carry no "Master" in their name.
        'peerage'    => '/\b(knight|knighthood|paragon|squire|esquire|page|man at arms|woman at arms|men at arms|apprentice|defender|warlord)\b/',
        // Masterhoods, and every "<thing>master": Dragonmaster, Weaponmaster,
        // Warmaster, Battlemaster — and Guildmaster, which is an office besides.
        'master'     => '/(master|mistress)\b/',
        // Noble titles, as the leading word: "Baronet", "Duke, Northern Holdfast",
        // "Grand Duke of Midgard". Anchored at the start so "Order of the Lady's
        // Grace" style honours are left alone.
        'noble'      => '/^(lord|lady|baronet|baronetess|baron|baroness|viscount|viscountess|count|countess|marquis|marquess|marchioness|duke|duchess|archduke|archduchess|grand duke|grand duchess|prince|princess)\b/',
        // Offices — a job somebody held (IsOfficerPosition()'s rule, for free text).
        // Champion only as an office ("Shire Champion", bare "Champion"), so a
        // tournament "Champion of the Gods" is not caught.
        'office'     => '/\b(monarch|regent|prime minister|gmr|heir apparent)\b|^((kingdom|principality|baronial|barony|ducal|duchy|shire|provincial|imperial|park) )?champion$/',
        // Book-keeping recorded as an award: dues, credits, qualifications, renames.
        'non-honour' => '/\b(dues|name change|qualified|qualification|bonus credits?|credit transfer|credits added)\b/',
    ];

    /**
     * The longest custom title Scrollery will print.
     *
     * ork_awards.custom_name is varchar(64) and is the natural precedent: it is where
     * this value comes from on an existing grant, so a typed override that could not
     * have been stored is not a value the module should print either. The longest
     * ork_kingdomaward.name in the ORK is 35 characters ("Guildmaster of Reeves,
     * Principality"), so 64 is roughly double the real-world worst case.
     *
     * It matters because `.Order` in scrollery.css starts from a size _text.tpl only
     * guesses (min(1.5em, 0.85 x the name's guess)) and the typeset engine sizes and
     * breaks it in the browser, after layout — so an unbounded value is a layout
     * break, not a small font.
     */
    public const CUSTOM_NAME_MAX_LENGTH = 64;

    public const DEFAULT_RESOURCES = [
        'flourish_top'    => 'scrolls/common/text/squiggly-top.svg',
        'flourish_right'  => 'scrolls/common/text/squiggly-right.svg',
        'flourish_bottom' => 'scrolls/common/text/squiggly-bottom.svg',
        'writing_line'    => 'scrolls/common/text/writing-line.svg',
    ];

    /**
     * The custom scroll used when an award has no design of its own.
     *
     * A recipe is chosen per print and travels in the URL, so nothing persists it.
     * This constant is what every path that prints WITHOUT an explicit recipe uses —
     * the reprint list and a bulk run both reach that state — which is what makes an
     * uncovered award printable everywhere and a reprint deterministic.
     *
     * primary/secondary here match the `custom` order's own colour pair in
     * system/lib/ork3/data/scroll-orders.php — but as an independent literal, not
     * derived from it (that file is a plain data file with no access to this
     * constant). Change one, change both, or a custom scroll's CSS and its rendered
     * border will disagree.
     */
    public const DEFAULT_RECIPE = [
        'ground'    => 'parchment',
        'border'    => 'knot',
        'primary'   => 'hsl(35, 29%, 55%)',
        'secondary' => 'hsl(34, 72%, 78%)',
        'rankSet'   => 'common',
    ];

    /** The Jovious ribbon tint when none (or a malformed one) is requested. */
    public const RIBBON_DEFAULT = '#4473CF';

    /**
     * The three flourishes a Custom Ribbon swaps in, in the same `scrolls/`-prefixed
     * form as an order's `resources`. Neutral tint bases: _text.tpl multiplies them by
     * the chosen colour through #sc-ribbon-tint. Their alpha is jovious/ribbon-*.png's,
     * so ink-extents.json carries the same grids under these paths.
     */
    public const RIBBON_RESOURCES = [
        'flourish_top'    => 'scrolls/common/ribbon/ribbon-top.png',
        'flourish_right'  => 'scrolls/common/ribbon/ribbon-right.png',
        'flourish_bottom' => 'scrolls/common/ribbon/ribbon-bottom.png',
    ];

    /**
     * The Custom Border's two-band knot, relative to assets/scrolls/: a symbols-only
     * sprite (Knot-Band-1, Knot-Band-2) that _knot_defs.tpl inlines once per page.
     */
    public const KNOT_SPRITE = 'common/knot/knot.svg';

    /**
     * The Custom Border's styles, by the number the composer's Style toggle sends.
     * Each is a symbols-only sprite in the same contract as KNOT_SPRITE: two symbols,
     * '<symbol>-Band-1' then '<symbol>-Band-2', on the 2550x3300 page, colour read
     * from --knot-c1 / --knot-c2, outlines black. 1 is the Jovious knot itself; 2-4
     * are generated by tools/knot-match/analyze/export-scrollery.cjs (branch
     * feature/knot-hand-drawn), fitted to the Jovious knot's band box and openings:
     *   2 interlock, under-passes cut with a gap — band 1 the pieces in colour 1,
     *     band 2 those in colour 2
     *   3 single strand, holes filled (colour 2), drawn solid with no gaps and a white
     *     halo, the original darkened-corner look — all in band 1, band 2 empty
     *   4 single strand, holes clear, under-passes cut with a gap — band 1 the strand
     *     (colour 1); colour 2 unused
     */
    public const KNOT_STYLES = [
        1 => ['sprite' => 'common/knot/knot.svg',             'symbol' => 'Knot'],
        2 => ['sprite' => 'common/knot/knot-interlock.svg',   'symbol' => 'Knot-Interlock'],
        3 => ['sprite' => 'common/knot/knot-single-dark.svg', 'symbol' => 'Knot-Single-Dark'],
        4 => ['sprite' => 'common/knot/knot-single.svg',      'symbol' => 'Knot-Single'],
    ];

    /**
     * The "Customize Design" card's choices. A design is per print and travels with the
     * request like a recipe, so nothing persists it; a caller that passes none gets
     * exactly this, which renders as the certificate always did.
     *
     * heraldrySource '' means the scope's own default. color1/color2 are the Jovious
     * "Primary" and "Secondary" bands.
     */
    public const DEFAULT_DESIGN = [
        'heraldrySource' => '',
        'customBorder'   => false,
        'color1'         => '#6AC1FF',
        'color2'         => '#E84C92',
        'matchStyle'     => false,
        'knotStyle'      => 1,
        'customRibbon'   => false,
        'ribbonColor'    => self::RIBBON_DEFAULT,
        'heraldryLayout' => 'single',
        'heraldryStamp'  => false,
        'drawIn'         => '',
    ];

    /** @var string[] */
    public const HERALDRY_SOURCES = ['kingdom', 'park', 'persona'];

    /*
     * EXPERIMENT (scrollery-heraldry): where the arms go when more than one set is drawn.
     * Each layout names the arms it cannot be drawn without; a layout whose arms are not
     * all on file falls back to 'single', the one device top centre it has always been.
     *
     *   single  the chosen heraldry source, top centre
     *   overlap kingdom behind, park in front and offset down-right, top centre
     *   flank   recipient top centre; kingdom left and park right of the issuing lines
     *   seals   recipient top centre; kingdom over the date, park over the signature
     */
    public const HERALDRY_LAYOUTS = [
        'single'  => [],
        'overlap' => ['kingdom', 'park'],
        'flank'   => ['kingdom', 'park', 'persona'],
        'seals'   => ['kingdom', 'park', 'persona'],
    ];

    /*
     * EXPERIMENT (scrollery-heraldry): "Draw In Heraldry". The top-centre arms are
     * replaced by a blank white shape, outlined in black, for the arms to be drawn in by
     * hand. With it the recipient's arms are never drawn, so no layout needs them; and
     * Overlap, whose pair IS the top-centre arms, has nothing left to draw.
     */
    public const DRAW_IN_SHAPES = ['heater', 'circle'];

    /** The outline, in frame px: the knotwork borders' own outline measures 10-12. */
    public const DRAW_IN_STROKE = 11;

    /*
     * ------------------------------------------------------------------------------
     * Recipe exceptions.
     *
     * scroll-recipes.php stores every ground and border as a bare path, which asserts
     * that all grounds are opaque base plates and all borders are full-page frames.
     * Six pieces of the shipped artwork are not, and custom.tpl composes them
     * accordingly. Those facts live here rather than in the data file because the data
     * file's shape is not theirs to change — but they key on vocabulary NAMES, and a
     * rename in scroll-recipes.php would leave every existing test green while the
     * certificate silently started printing a wash as a bare plate, a black page, or a
     * band smeared down the page. ScrollRecipeTest::testEveryRecipeExceptionStillNames
     * AnEntryInTheVocabulary is the guard against exactly that.
     *
     * Task 6 (and anything else that needs to know which pieces are special) should
     * consume these rather than re-deriving them.
     * ------------------------------------------------------------------------------
     */

    /**
     * Ground entries that are WASHES rather than base plates: their own orders lay
     * them over the parchment, never instead of it. Measured mean luminance across
     * the text box is 118 and 120 for forge and arcane, against ~200 for a genuine
     * ground, so drawn alone each is a flat mid-grey the type sinks into. rosewash
     * fails the same way from the opposite end — 88.5% of its pixels are >= 250 and
     * its mean luminance is 0.939, so drawn alone it is a sheet of near-white with
     * no parchment beneath it.
     *
     * Values are the blend each file's own order uses — smith.tpl, battle.tpl and
     * rose.tpl respectively. rose.tpl's genuinely includes the hue-rotate, which is
     * why this is the first entry carrying a filter:.
     *
     * @var array<string, string>
     */
    public const GROUND_WASHES = [
        'forge'    => 'mix-blend-mode:soft-light;',
        'arcane'   => 'mix-blend-mode:soft-light;opacity:0.8;',
        'rosewash' => 'mix-blend-mode:multiply;opacity:0.2;filter:hue-rotate(80deg);',
    ];

    /**
     * Grounds dark enough that the four layers drawn over them have to be lifted
     * rather than multiplied down. Type, device, numeral and border all get a
     * different treatment on these; see custom.tpl and the [data-ground] rules in
     * scrollery.css, which key on the same names.
     *
     * @var array<int, string>
     */
    public const DARK_GROUNDS = ['cyanotype'];

    /**
     * How a raster border is composited, per ground tone.
     *
     * On a LIGHT ground a frame multiplies into the paper, which is what all nine of
     * them do in their own orders. On a DARK ground that buries them: the eight
     * transparent PNGs are dark line art (opaque mean luminance 61-100), and measured
     * on cyanotype (ground 57) they land at 22 — darker than the ground they sit on,
     * a contrast ratio of 1.2:1. So on a dark ground the default is inverted to lift
     * the ink, hue-rotated to give the artist's colour back, and screened so no part
     * of it can come out darker than the ground.
     *
     * owl is the exception in both directions, because owl/border.jpg is white line
     * art on an OPAQUE black plate where the other eight are transparent PNGs
     * (measured: mean luminance 6.7, 0% transparent). On a light ground, multiplied
     * unfiltered, it turns the whole certificate black; on a dark ground, inverted, it
     * disappears into the plate. Both entries here are owl.tpl's own two branches —
     * its parchment variant and its cyanotype variant — copied, not reinvented.
     *
     * @var array<string, array<string, string>>
     */
    public const BORDER_STYLES = [
        'owl' => [
            'light' => 'filter:invert();mix-blend-mode:multiply;',
            'dark'  => 'mix-blend-mode:screen;',
        ],
    ];

    /** @var array<string, string> */
    public const BORDER_STYLE_DEFAULT = [
        'light' => 'mix-blend-mode:multiply;',
        'dark'  => 'filter:invert() hue-rotate(180deg);mix-blend-mode:screen;',
    ];

    /**
     * The one border entry that is not a frame at all. battle/border_symbols.png is a
     * 2292x292 decorative band; battle.tpl draws the parametric knotwork and centres
     * the band over it. Full-bleed a 292px strip becomes vertical smear down the page,
     * and a border that draws no frame reads as a broken selection.
     */
    public const BORDER_BAND = 'battle';

    /**
     * The border slot's "draw nothing" value. Distinct from BORDER_BAND and from
     * 'knot': both of those DRAW something, they just do not come from a file.
     *
     * Forced by NormaliseRecipe() for any ground in groundsWithOwnBorder, and
     * selectable on its own for a plain sheet.
     */
    public const BORDER_NONE = 'none';

    /**
     * Whether a border draws the PARAMETRIC KNOTWORK rather than a raster frame.
     *
     * The single source of truth for that question. It was previously restated as
     * `$border === 'knot' || $border === Scroll::BORDER_BAND` in custom.tpl, and the
     * composer needed the same answer to stamp its swatches — so the predicate
     * existed twice and a rename of the 'knot' vocabulary key in scroll-recipes.php
     * would have broken one copy silently, exactly the drift the recipe-exception
     * block above exists to prevent.
     *
     * BORDER_BAND is included because battle/border_symbols.png is a 292px decorative
     * band, not a frame: battle.tpl draws the knotwork and centres the band over it,
     * so the band border draws a knot too.
     *
     * NOT to be confused with BORDER_STYLES, which is the per-tone compositing
     * exception map and holds exactly one entry (owl).
     */
    /**
     * Whether a ground already has its border painted into the image.
     *
     * Five of the twelve grounds come from orders that draw no border layer, because
     * the frame is part of the plate. Any border drawn over one of these is a SECOND
     * border sitting on the first. See the list's own note in scroll-recipes.php.
     */
    public static function GroundDrawsOwnBorder(string $ground): bool
    {
        $v = self::Recipes();

        return in_array($ground, $v['groundsWithOwnBorder'] ?? [], true);
    }

    public static function BorderDrawsKnot(string $border): bool
    {
        return $border === 'knot' || $border === self::BORDER_BAND;
    }

    /**
     * The style custom.tpl appends to the knot partial for a ground: screen on a dark
     * ground (multiplied, the knot reads as a dim silhouette), nothing otherwise. Shared
     * with CustomBorderRule() so match-style blends the replacement knot the way the
     * custom scroll's own knot is blended.
     */
    public static function CustomKnotStyle(string $ground): string
    {
        return in_array($ground, self::DARK_GROUNDS, true) ? 'mix-blend-mode:screen;' : '';
    }

    /** _border.tpl's outer layer style, before any per-pass $style is appended. */
    public const KNOT_PARTIAL_STYLE = 'mix-blend-mode:multiply;padding:1px;margin:-1px;';

    /**
     * The one rank set whose numerals are a small glyph (292x171) rather than a
     * whole-page plate, so it alone needs a box and a bottom offset.
     */
    public const RANK_SET_GLYPH = 'common';

    /**
     * The one rank set whose plates are oversized — 2625x3375 against the page's
     * 2550x3300 — and so need zodiac.tpl's own margin to re-centre.
     */
    public const RANK_SET_OVERSIZED = 'zodiac';

    /**
     * Where each border's art STOPS — the inner boundary of the frame, in frame px
     * on the 2550x3300 page.
     *
     * The certificate had no notion of this. `.Award` carried one flat 17% side
     * padding (433px) for every order, and the issuing section then deliberately
     * broke out of even that by 10%, which is how the issuer name came to sit on top
     * of the knotwork.
     *
     * Measured rather than guessed: each plate is scanned inward from both sides
     * along 25 lines spanning the vertical band the text actually occupies (30%-72%
     * of the page), skipping the transparent margin outside the frame, then the
     * frame's own ink, and taking the first sustained clear run after it. The number
     * kept is the DEEPER of the two sides, because a text area has to clear the whole
     * frame and not its thinnest part. Scanning the full height instead picks up the
     * corner devices and answers a different question.
     *
     *   hunter 592   crown 453   lion 485   hydra 480   mask 414
     *   rose   350   smith 351   battle 112
     *
     * Four of the eight intrude PAST the 433px padding — hunter by 159px. On the
     * fixed orders that has always been survivable because each one's own artwork and
     * text were drawn together. On the custom scroll it is not: an officer can put
     * any of these borders on any of the twelve grounds, and nothing in that pairing
     * was ever composed by hand.
     *
     * 'knot' is the parametric SVG border drawn by _border.tpl rather than a file. It is
     * 233, and it was 92 here until a review caught it: 92 is the braid's OUTER edge,
     * which is what reading the <use> elements' bounding boxes gives you. Rasterising
     * the border and scanning the alpha shows a ~141px woven band at x 92..233 and
     * 2316..2458. The wrong number is what made "the type at 2285 is clear of the
     * frame" look true when it never was.
     *
     * A CAVEAT ON THIS WHOLE TABLE. These are body-band numbers, scanned through
     * y 30%..72% where the citation sits. The frames are not uniform in y: at the
     * HEADING (y 300..1050) every one of them is thinner, ending at 206..318 on the
     * left and starting at 2243..2343 on the right, and hunter's 592 in particular is
     * its mid-height medallion and not anything the heading has to clear. The heading
     * does not read this table for that reason — it clamps to the text area instead.
     * If a caller ever wants a head-band inset, it needs its own measured table.
     */
    public const BORDER_INSETS = [
        'none'   => 0,
        'knot'   => 233,
        'crown'  => 453,
        'hunter' => 592,
        'hydra'  => 480,
        'lion'   => 485,
        'mask'   => 414,
        'owl'    => 433,
        'rose'   => 350,
        'smith'  => 351,
        'battle' => 112,
    ];

    /**
     * The text area's inset for a recipe, in frame px — the border's own inner
     * boundary, never less than the flat padding the design already used.
     */
    public static function SafeInsetFor(string $border): int
    {
        return max(433, self::BORDER_INSETS[$border] ?? 0);
    }

    /**
     * How far a COMPOSED certificate has to raise its signature block, in frame px,
     * so the date and the signature are not printed on top of the artwork.
     *
     * The block is the last thing on the page and sits lowest, which is where a
     * border's bottom corner ornaments and a full-page rank plate's own furniture
     * also are. On the sixteen fixed orders the art and the text were drawn together
     * and only four needed adjusting (those live in scrollery.css, keyed on
     * [data-order]/[data-rank]). The composed scroll is the case nobody composed: any
     * border, any rank set, and the pairing decides whether they collide.
     *
     * Measured, not guessed. A one-off browser probe (not committed) renders each
     * pairing, reads the five
     * text boxes of the block off the DOM in frame px, composites every transparent
     * plate that reaches that band, and reports the share of each box sitting on dark
     * ink. The number below is the smallest 5px step that takes the worst box under
     * 0.5%, plus a margin. Two axes came out of it:
     *
     *   the BORDER    only crown intrudes - 18.3% of the block, at every rank set,
     *                 from the corner ornaments. The other ten measure clean.
     *   the RANK SET  garber at every border (its tape measure and scissors are
     *                 full-page furniture drawn for garber's OWN wider block),
     *                 zodiac and flame only against the deepest inset. `common` is a
     *                 292x171 glyph and never reaches.
     *
     * And it depends on the inset, because the inset is what pushes the two columns
     * inward toward a centred plate: .Award's padding is max(17%, --sc-safe-inset),
     * so anything past 433 moves the date further under the artwork. Hence the
     * shallow/deep split rather than one number.
     *
     * This is a CEILING. scrollery-autofit.js clamps it to the room the citation
     * actually left, so a six-line citation keeps its space and gets no lift at all.
     */
    public const SIGN_LIFT_BORDER = ['crown' => 290];

    public static function SignLiftFor(string $border, string $rankSet, int $rank): int
    {
        $lift = self::SIGN_LIFT_BORDER[$border] ?? 0;

        /* Where the columns actually sit, which is the padding and not the border's
           own edge — a shallow border still gets the 433px flat padding. */
        $deep = self::SafeInsetFor($border) > 433;

        if ($rankSet === 'garber') {
            /* r3 measured 155 shallow / 250 at hunter; r7 300/375; r10 325/380. The
               plate grows with the rank, so the bands are by rank as well as inset. */
            if ($rank <= 3) {
                $lift = max($lift, $deep ? 270 : 175);
            } elseif ($rank <= 7) {
                $lift = max($lift, $deep ? 395 : 320);
            } else {
                $lift = max($lift, $deep ? 400 : 345);
            }
        } elseif ($rankSet === 'zodiac' && self::SafeInsetFor($border) >= 592) {
            /* Only against hunter's 592: 125-175 across the ranks. */
            $lift = max($lift, 195);
        } elseif ($rankSet === 'flame' && self::SafeInsetFor($border) >= 592) {
            /* A glyph tip grazing the signer's box at r7, 1.9%. */
            $lift = max($lift, 35);
        }

        return $lift;
    }

    /**
     * The rank sets painted in LIGHT ink, because their home order's plate is dark.
     *
     * zodiac's numeral is a pale constellation for a night sky; flame's is a bright
     * numeral for the fire at the foot of its own ground. Both are correct on the
     * plate they were drawn for and invisible on a pale one — and the custom scroll
     * lets an officer put either on any of the twelve grounds.
     *
     * Measured by compositing each set's rank_7 over each ground and taking the mean
     * WCAG contrast over the numeral's own solid ink. Nine pairs came back under
     * 2:1, all of them one of these two sets on a light ground: zodiac on parchment
     * and starfield at 1.50:1, linen 1.52, map 1.59, jovious 1.81; flame on
     * parchment and jovious at 1.58:1, map 1.60, linen 1.68. For scale, the darkest
     * pairing in the set is 14.51:1 and the ink-on-ground rule the text uses never
     * drops below 11.35:1.
     *
     * garber is deliberately NOT here. Its numerals are outlined — solid ink from
     * L 0 to L 0.892 in the same glyph — so they carry their own contrast onto any
     * ground; its worst pairing is 2.58:1 on `arcane`, and darkening a plate that is
     * already half dark would flatten the outline that is doing the work.
     *
     * Consumed by custom.tpl (which stamps data-rankset) and the [data-rankset]
     * rules in scrollery.css. Sits beside the other recipe exceptions and is guarded
     * the same way — see ScrollRecipeTest.
     */
    public const PALE_RANK_SETS = ['zodiac', 'flame'];

    /**
     * The face a bare .award-template draws, with no hand selecting anything else.
     *
     * BlackChancery over Averia Serif Libre — what the module drew before the
     * alternates existed. It is the stylesheet's unconditional declaration, and the
     * hand an order with no theme of its own (the custom scroll) letters in.
     */
    public const BASE_HAND = 'chancery';

    /**
     * The choice every surface falls back to: letter each certificate in its own
     * order's hand (ORDER_HANDS). Not a face itself — a sentinel that the pickers
     * offer first and that scrollery.css resolves per certificate off the
     * .award-template's own data-order, so a mixed run prints each order in its hand.
     */
    public const ORDER_HAND = 'order';

    public const DEFAULT_HAND = self::ORDER_HAND;

    /**
     * Each order's own hand — the face a certificate letters in when nobody has
     * chosen one. Picked to evoke what the order recognises, and from the period
     * hands except where noted: the themed ones (berkshire onward) stop at Latin-1,
     * so a marked letter in a persona prints in the Grenze fallback (scrollery.css
     * section 1a-iv). Jovious takes Emily's Candy anyway — its whole point is cheer.
     *
     * The stylesheet carries the same map as `[data-scroll-face="order"]
     * .award-template[data-order="…"]` selectors on each hand's block; this copy is
     * what the print page preloads from. ScrollRecipeTest keeps the two in agreement
     * and requires every order to appear here.
     *
     * @var array<string, string>
     */
    public const ORDER_HANDS = [
        'battle'  => 'rocker',       // heavy blackletter — prowess on the field
        'crown'   => 'decorative',   // swash capitals — service to the crown
        'dragon'  => 'uncial',       // illuminated-manuscript hand — the arts
        'flame'   => 'fondamento',   // a running hand that flickers — the club's culture
        'garber'  => 'luxurious',    // a pen-made roman with a tailor's elegance — garbing
        'griffon' => 'cinzel',       // inscriptional capitals — honour cut in stone
        'hunter'  => 'fell',         // English book face — the longbow
        'hydra'   => 'kings',        // formal court calligraphy — rulership
        'jovious' => 'candy',        // curled and sweet — good cheer (a themed hand, on purpose)
        'lion'    => 'marcellus',    // Roman small caps — steady leadership
        'mask'    => 'metamorphous', // storybook transformation — roleplay
        'owl'     => 'garamond',     // the scholar's book face — craft and wisdom
        'rose'    => 'eagle',        // a warm calligraphic italic — kindness and service
        'smith'   => 'sharp',        // chiselled, struck letterforms — the forge
        'warrior' => 'gotisch',      // Landsknecht blackletter — the fighter
        'zodiac'  => 'unicase',      // engraved, astrolabe-like capitals — the stars
        'custom'  => self::BASE_HAND,
    ];

    /**
     * The hands, keyed by the value that goes in &face= and [data-scroll-face].
     *
     * @return array<string, array{label:string, fonts:list<string>}>
     */
    public static function Hands(): array
    {
        return self::Recipes()['hands'];
    }

    /**
     * What a hand picker offers: the order's-own-hand choice first, then every face.
     * The ORDER_HAND entry has no family or file — like the signature picker's
     * "Match the lettering", its option is drawn in the control's own type.
     *
     * @return array<string, array{label:string, family:string, file:string, fonts:list<string>}>
     */
    public static function HandChoices(): array
    {
        return [self::ORDER_HAND => [
            'label'  => "Each Order's Own Scroll Font",
            'family' => '',
            'file'   => '',
            'fonts'  => [],
        ]] + self::Hands();
    }

    /** The hand an order letters in under ORDER_HAND; the base hand for an unknown order. */
    public static function HandForOrder(string $orderId): string
    {
        return self::ORDER_HANDS[$orderId] ?? self::BASE_HAND;
    }

    /**
     * A requested hand reduced to one this installation actually ships.
     *
     * An ALLOWLIST rather than a sanitiser, because the value lands in an HTML
     * attribute and selects a font: an unknown key has to fall back to the default
     * hand rather than reaching either. Case and stray characters are stripped first
     * so a hand-typed `&face=Cinzel ` still resolves rather than silently reverting.
     */
    public static function NormaliseHand(string $face): string
    {
        $key = strtolower(preg_replace('/[^a-z]/i', '', $face) ?? '');

        return isset(self::HandChoices()[$key]) ? $key : self::DEFAULT_HAND;
    }

    /**
     * The woff2 filenames a hand needs preloaded. ORDER_HAND has no face of its own,
     * so pass the order ids on the page and it answers the union of their hands.
     *
     * @param list<string> $orderIds
     * @return list<string>
     */
    public static function HandFonts(string $face, array $orderIds = []): array
    {
        $face = self::NormaliseHand($face);
        if ($face !== self::ORDER_HAND) {
            return self::Hands()[$face]['fonts'] ?? [];
        }

        $fonts = [];
        foreach (array_unique($orderIds) as $orderId) {
            $fonts = array_merge($fonts, self::Hands()[self::HandForOrder((string) $orderId)]['fonts'] ?? []);
        }

        return array_values(array_unique($fonts));
    }

    /**
     * The signature hand every surface falls back to: none. The given-by line stays in
     * the certificate's own text face, which is what every certificate printed before
     * the picker existed did.
     */
    public const DEFAULT_SIGNATURE_HAND = 'hand';

    /**
     * The signature hands, keyed by the value that goes in &sig= and
     * [data-scroll-sig]. See the long note on 'signatureHands' in scroll-recipes.php.
     *
     * @return array<string, array{label:string, family:string, file:string, scale:float, fonts:list<string>}>
     */
    public static function SignatureHands(): array
    {
        return self::Recipes()['signatureHands'];
    }

    /**
     * A requested signature hand reduced to one this installation ships — an ALLOWLIST,
     * as NormaliseHand() is, because the value lands in an HTML attribute and selects a
     * font. Case and surrounding whitespace are forgiven; anything else, including a
     * value with junk after a valid word, is the default rather than a guess.
     */
    public static function NormaliseSignatureHand(?string $v): string
    {
        $key = strtolower(trim((string) $v));

        return isset(self::SignatureHands()[$key]) ? $key : self::DEFAULT_SIGNATURE_HAND;
    }

    /**
     * The woff2 filenames one signature hand needs preloaded: its own face, and nothing
     * for the default. Answers through NormaliseSignatureHand(), so it cannot name a
     * file the installation does not ship.
     *
     * @return list<string>
     */
    public static function SignatureHandFonts(?string $v): array
    {
        return self::SignatureHands()[self::NormaliseSignatureHand($v)]['fonts'] ?? [];
    }

    /** What every surface falls back to: let the engine choose. */
    public const DEFAULT_HEADING = 'auto';

    /**
     * How the certificate's top block is composed when the page is asked, per print,
     * to override the engine's own choice.
     *
     * `auto` lets the typeset engine choose (Classic when the text fits it, Centered
     * when it does not); `classic` and `centered` force one. Like the hand it is a
     * per-PRINT choice that travels in the URL (&heading=) and is never stored on the
     * award, so a reprint chooses again. Keys are the values that go in &heading= and
     * on <body data-sc-heading>.
     *
     * @return array<string, string> key => label
     */
    public static function Headings(): array
    {
        return ['auto' => 'Automatic', 'classic' => 'Classic', 'centered' => 'Centered'];
    }

    /**
     * A requested heading reduced to one Headings() lists.
     *
     * An ALLOWLIST, as NormaliseHand() is, because the value lands in an HTML
     * attribute and selects a layout. Only case and surrounding whitespace are
     * forgiven, so a hand-typed `&heading=Classic ` still resolves; anything else,
     * including a value with junk after a valid word, is not a heading and gets the
     * default rather than a guess at what was meant.
     */
    public static function NormaliseHeading(?string $v): string
    {
        $key = strtolower(trim((string) $v));

        return isset(self::Headings()[$key]) ? $key : self::DEFAULT_HEADING;
    }

    /**
     * Whether the citation's ruled writing lines are drawn.
     *
     * Six ruled rules sit behind the reason on every one of the seventeen orders —
     * they are in the SHARED text layer, not in any order's own art — and they exist
     * so a certificate can be finished by hand. When the citation is typed they are
     * just ruling, and some heralds want a clean sheet.
     *
     * A per-PRINT choice, like the hand: it changes nothing about what the award is,
     * so it is not stored on the award and a reprint is free to differ. Default ON,
     * so every certificate printed before this existed reprints identically.
     *
     * Only the literal string '0' turns them off. Anything else — absent, empty,
     * 'banana' — is on, because the failure mode of a typo has to be the certificate
     * people already know rather than a silently different one.
     */
    public const SHOW_LINES_DEFAULT = true;

    public static function NormaliseShowLines(?string $value): bool
    {
        return trim((string) $value) !== '0';
    }

    /**
     * @font-face rules for the ten display faces, for a page that shows the hand
     * picker but does NOT load scrollery.css.
     *
     * `mine` and `bulk` are ordinary CRM pages: they carry the picker, but the
     * certificate stylesheet has no business on them and the CSS-boundary discipline
     * says so. Without the declarations, though, each <option>'s font-family names a
     * family the document has never heard of, so every specimen renders in the
     * fallback serif and the whole point of the picker is lost — measured, 10 of 10
     * unloaded on `mine` against 0 of 10 on the composer, which does load the sheet.
     *
     * Generated from the same 'hands' data the picker itself reads, rather than
     * copied into a second stylesheet that could drift from section 1a.
     *
     * font-display: swap, NOT the `block` the certificate uses. Opposite jobs: on a
     * certificate a face arriving late means the wrong letterforms on paper, so it is
     * worth painting nothing until it lands. In a dropdown, painting nothing means an
     * empty list. Swap shows the readable label immediately and upgrades it in place.
     */
    public static function HandSpecimenStyles(string $fontBase): string
    {
        $css = '';
        foreach (self::Hands() as $hand) {
            $css .= "@font-face{font-family:'" . $hand['family'] . "';"
                . "src:url('" . $fontBase . $hand['file'] . "') format('woff2');"
                . 'font-weight:400;font-style:normal;font-display:swap}';
        }

        return $css;
    }

    /** @var array<string, array>|null */
    private static ?array $recipes = null;

    /** @return array{grounds:array,borders:array,rankSets:array,palette:array} */
    public static function Recipes(): array
    {
        if (self::$recipes !== null) {
            return self::$recipes;
        }

        return self::$recipes = require DIR_ORK3 . 'data/scroll-recipes.php';
    }

    /**
     * A hex colour as uppercase #RRGGBB, or $fallback. Strict six-digit only: the value
     * reaches a style attribute, so shorthand, names and anything trailing are refused
     * rather than repaired.
     */
    public static function NormaliseHexColour(string $raw, string $fallback): string
    {
        $raw = trim($raw);
        if (preg_match('/^#?([0-9A-Fa-f]{6})$/', $raw, $m) !== 1) {
            return $fallback;
        }

        return '#' . strtoupper($m[1]);
    }

    /**
     * Validate a requested design against DEFAULT_DESIGN's keys. Allowlist, same as
     * NormaliseRecipe(): the heraldry source is a closed set, colours are strict hex,
     * and booleans accept only the spellings a checkbox or a query string produces.
     */
    public static function NormaliseDesign(array $requested): array
    {
        $d    = self::DEFAULT_DESIGN;
        $bool = static fn ($v): bool => in_array($v, ['1', 1, true, 'true', 'on'], true);

        $source = (string) ($requested['heraldrySource'] ?? '');
        if (in_array($source, self::HERALDRY_SOURCES, true)) {
            $d['heraldrySource'] = $source;
        }

        $d['customBorder'] = $bool($requested['customBorder'] ?? false);
        $d['matchStyle']   = $bool($requested['matchStyle'] ?? false);
        $d['customRibbon'] = $bool($requested['customRibbon'] ?? false);
        $d['color1']       = self::NormaliseHexColour((string) ($requested['color1'] ?? ''), $d['color1']);
        $d['color2']       = self::NormaliseHexColour((string) ($requested['color2'] ?? ''), $d['color2']);
        // The Custom Border's style: a key of KNOT_STYLES, digits only, else the default.
        $knotStyle = (string) ($requested['knotStyle'] ?? '');
        if (preg_match('/^[0-9]$/', $knotStyle) && isset(self::KNOT_STYLES[(int) $knotStyle])) {
            $d['knotStyle'] = (int) $knotStyle;
        }
        $d['ribbonColor']  = self::NormaliseHexColour((string) ($requested['ribbonColor'] ?? ''), $d['ribbonColor']);

        $layout = (string) ($requested['heraldryLayout'] ?? '');
        if (array_key_exists($layout, self::HERALDRY_LAYOUTS)) {
            $d['heraldryLayout'] = $layout;
        }
        $d['heraldryStamp'] = $bool($requested['heraldryStamp'] ?? false);

        $drawIn = (string) ($requested['drawIn'] ?? '');
        if (in_array($drawIn, self::DRAW_IN_SHAPES, true)) {
            $d['drawIn'] = $drawIn;
        }

        return $d;
    }

    /**
     * The heraldry layout that actually draws: the requested one when every set of arms
     * it needs is on file, otherwise 'single'.
     *
     * @param array{kingdom?:bool,park?:bool,persona?:bool} $available
     */
    public static function ResolveHeraldryLayout(string $requested, array $available, bool $drawIn = false): string
    {
        if (!array_key_exists($requested, self::HERALDRY_LAYOUTS) || ($drawIn && $requested === 'overlap')) {
            return 'single';
        }
        foreach (self::HERALDRY_LAYOUTS[$requested] as $source) {
            if ($drawIn && $source === 'persona') {
                continue;
            }
            if (empty($available[$source])) {
                return 'single';
            }
        }

        return $requested;
    }

    /**
     * The park whose arms the Park heraldry source draws: the scope's own park on a
     * park scope; on a kingdom scope (no single park) the recipient's home park;
     * 0 when there is none.
     */
    public static function HeraldryParkId(string $scopeType, int $scopeId, int $recipientParkId): int
    {
        if ($scopeType === 'park') {
            return max(0, $scopeId);
        }

        return max(0, $recipientParkId);
    }

    /**
     * Which heraldry source actually draws: the requested one when it has arms,
     * otherwise the scope's own (kingdom for a kingdom scope, park for a park scope).
     * Unknown or unavailable never reaches a URL lookup; a missing default simply
     * draws no arms, as it always has.
     *
     * @param array{kingdom?:bool,park?:bool,persona?:bool} $available
     */
    public static function ResolveHeraldrySource(string $requested, string $scopeType, array $available): string
    {
        if (in_array($requested, self::HERALDRY_SOURCES, true) && !empty($available[$requested])) {
            return $requested;
        }

        return $scopeType === 'park' ? 'park' : 'kingdom';
    }

    /** The print page's run-level heraldry choice that means "as it always drew". */
    public const HERALDRY_AUTO = 'auto';

    /**
     * The order a run-level heraldry choice falls back through when a scroll has no
     * arms from the chosen source: the issuing park, then its kingdom, then the
     * recipient's own arms — the chosen source itself skipped.
     *
     * @var string[]
     */
    public const HERALDRY_FALLBACK_ORDER = ['park', 'kingdom', 'persona'];

    /**
     * The court print route's selected line ids, from the query. &courtLines= is the
     * parameter; when it is absent, an older link's &lines=12,13 is read the same way.
     * A bare 0 or 1 is the render page's Reason-lines switch, not a line id, so it
     * selects nothing. Positive ints only, de-duplicated, in the order given.
     *
     * @param array<string, mixed> $query
     * @return int[]
     */
    public static function CourtLineIds(array $query): array
    {
        $raw = (string) ($query['courtLines'] ?? '');
        if ($raw === '' && !isset($query['courtLines'])) {
            $legacy = trim((string) ($query['lines'] ?? ''));
            if ($legacy !== '' && $legacy !== '0' && $legacy !== '1') {
                $raw = $legacy;
            }
        }

        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * The print page's &heraldry= — a run-level choice of whose arms every certificate
     * on the page draws. Allowlist: 'auto' or one of HERALDRY_SOURCES, and anything
     * else (absent, empty, a stranger) is 'auto', which draws exactly what the page
     * drew before the choice existed.
     */
    public static function NormaliseRunHeraldry(?string $raw): string
    {
        $raw = strtolower(trim((string) $raw));

        return in_array($raw, self::HERALDRY_SOURCES, true) ? $raw : self::HERALDRY_AUTO;
    }

    /**
     * Which source one certificate in a run draws, or '' for none.
     *
     * 'auto' walks $autoOrder — the surface's own legacy order, which differs by
     * surface: a reprint has always drawn its park's arms and then its kingdom's
     * (['park', 'kingdom']), a court run only its court's own (['park'] or
     * ['kingdom']). Passing it in keeps 'auto' byte-for-byte what each surface drew.
     *
     * A chosen source is tried first and then HERALDRY_FALLBACK_ORDER without it, so
     * a run set to Persona arms still puts SOME arms on the scroll of a recipient who
     * has none. Only when no source has arms does the certificate draw none.
     *
     * Pure: availability is the caller's lookup, so the rule is pinned without a
     * database (ScrollRunHeraldryTest).
     *
     * @param array{kingdom?:bool,park?:bool,persona?:bool} $available
     * @param string[] $autoOrder
     */
    public static function ResolveRunHeraldrySource(string $choice, array $available, array $autoOrder): string
    {
        $choice = self::NormaliseRunHeraldry($choice);
        $order  = $choice === self::HERALDRY_AUTO
            ? $autoOrder
            : array_merge([$choice], array_diff(self::HERALDRY_FALLBACK_ORDER, [$choice]));

        foreach ($order as $source) {
            if (in_array($source, self::HERALDRY_SOURCES, true) && !empty($available[$source])) {
                return $source;
            }
        }

        return '';
    }

    /** Below this relative luminance a colour does not survive a screen-blended pass. */
    public const MATCH_SCREEN_MIN_LUMINANCE = 0.08;

    /** At or above this opacity a multiply/normal pass is the one that draws the band. */
    public const MATCH_BAND_MIN_OPACITY = 0.5;

    /**
     * Whether a custom-border rule's resolved passes draw the knot screened — i.e. a
     * near-black colour vanishes. That is true only when some pass screens and NO pass
     * carries the band with multiply or normal at opacity >= MATCH_BAND_MIN_OPACITY:
     * owl cyanotype (screen only) screens; mask (a screen@0.6 glow under a multiply@1
     * band) does not, because the multiply pass draws a dark knot perfectly well.
     * Within one pass the last declaration wins, as in CSS (the knot partial's
     * multiply followed by a dark ground's screen is a screen pass).
     */
    public static function PassesScreen(array $passes): bool
    {
        $screens = false;
        foreach ($passes as $style) {
            $blend   = 'normal';
            $opacity = 1.0;
            foreach (explode(';', (string) $style) as $decl) {
                $pair = explode(':', $decl, 2);
                if (count($pair) !== 2) {
                    continue;
                }
                $prop = strtolower(trim($pair[0]));
                if ($prop === 'mix-blend-mode') {
                    $blend = strtolower(trim($pair[1]));
                } elseif ($prop === 'opacity') {
                    $opacity = (float) trim($pair[1]);
                }
            }
            if ($blend === 'screen') {
                $screens = true;
            } elseif (in_array($blend, ['multiply', 'normal'], true) && $opacity >= self::MATCH_BAND_MIN_OPACITY) {
                return false;
            }
        }

        return $screens;
    }

    /**
     * PassesScreen() answered for every order/variant (and, for the custom order, every
     * recipe ground), so the builder's contrast hint reads the server's answer instead of
     * re-deriving it: `orders[order]` is a bool, or bool-per-variant for variant-keyed
     * rules; `grounds[ground]` is the custom order's answer on that ground (its knot and
     * raster borders both screen exactly on DARK_GROUNDS).
     *
     * @return array{orders: array<string, bool|array<string, bool>>, grounds: array<string, bool>}
     */
    public static function MatchScreens(): array
    {
        $orders = [];
        foreach (self::CustomBorderRules() as $order => $rule) {
            if ($order === 'custom') {
                continue;
            }
            $passes         = $rule['passes'] ?? [];
            $orders[$order] = array_is_list($passes)
                ? self::PassesScreen($passes)
                : array_map(static fn (array $list): bool => self::PassesScreen($list), $passes);
        }

        $grounds = [];
        foreach (array_keys(self::Recipes()['grounds']) as $ground) {
            $grounds[$ground] = self::PassesScreen([self::KNOT_PARTIAL_STYLE . self::CustomKnotStyle((string) $ground)]);
        }

        return ['orders' => $orders, 'grounds' => $grounds];
    }

    /** WCAG relative luminance of a normalised #RRGGBB colour. */
    public static function RelativeLuminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
            return 1.0;
        }
        $lin = static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $lin(substr($hex, 0, 2)) + 0.7152 * $lin(substr($hex, 2, 2)) + 0.0722 * $lin(substr($hex, 4, 2));
    }

    /**
     * Which ground each fixed order draws as its paper, for the builder's colour-contrast
     * hint. A string is a key of Recipes()['grounds'] (washes already composited over the
     * parchment in the measurement); an array is keyed by variant; PAPER_WHITE is no
     * ground at all (owl "transparency" prints on the page itself).
     *
     * The ground is the one the order's own template draws at its common rank:
     * warrior's rank 10 swaps in sunburst (0.70 against parchment 0.58) and zodiac's
     * unranked plate is starfield (0.58 against starfield II 0.55); neither moves a
     * 1.5:1 line far enough to matter, so each order carries one number per variant.
     *
     * @var array<string, string|array<string, string>>
     */
    public const ORDER_GROUNDS = [
        'battle'  => ['martial' => 'parchment', 'arcane' => 'arcane'],
        'crown'   => 'parchment',
        'dragon'  => 'parchment',
        'flame'   => 'flame',
        'garber'  => 'linen',
        'griffon' => 'parchment',
        'hunter'  => 'parchment',
        'hydra'   => 'parchment',
        'jovious' => 'jovious',
        'lion'    => 'parchment',
        'mask'    => 'parchment',
        'owl'     => ['parchment' => 'parchment', 'cyanotype' => 'cyanotype', 'transparency' => self::PAPER_WHITE],
        'rose'    => 'parchment',
        'smith'   => 'forge',
        'warrior' => 'parchment',
        'zodiac'  => 'starfield2',
    ];

    /** Sentinel in ORDER_GROUNDS: bare white paper, relative luminance 1. */
    public const PAPER_WHITE = '@paper';

    /** @var array<string, mixed>|null */
    private static ?array $groundLuminance = null;

    /**
     * Mean WCAG relative luminance of the text box, per ground and per fixed order/variant.
     * The grounds are measured (data/scroll-ground-luminance.json, regenerated by
     * ScrollGroundContrastTest); the orders point at them through ORDER_GROUNDS.
     *
     * @return array{grounds: array<string, float>, orders: array<string, float|array<string, float>>}
     */
    public static function GroundLuminance(): array
    {
        if (self::$groundLuminance !== null) {
            return self::$groundLuminance;
        }

        $file    = json_decode((string) file_get_contents(DIR_ORK3 . 'data/scroll-ground-luminance.json'), true);
        $grounds = [];
        foreach (($file['grounds'] ?? []) as $name => $row) {
            $grounds[$name] = (float) $row['luminance'];
        }
        // An unmeasured ground reads as white paper (1.0) rather than failing the page;
        // ScrollGroundLuminanceTest::testEveryOrderGroundIsMeasured keeps that from
        // happening to any ground ORDER_GROUNDS names.
        $lum = static fn (string $g): float => $g === self::PAPER_WHITE ? 1.0 : ($grounds[$g] ?? 1.0);

        $orders = [];
        foreach (self::ORDER_GROUNDS as $order => $ground) {
            $orders[$order] = is_array($ground) ? array_map($lum, $ground) : $lum($ground);
        }

        return self::$groundLuminance = ['grounds' => $grounds, 'orders' => $orders];
    }

    /** @var array<string, array>|null */
    private static ?array $customBorderRules = null;

    /**
     * The raw compatibility data (data/scroll-custom-border.php): per order, `passes`
     * (style strings, or keyed by variant), optional `ground`, `ranks`, `recipeGrounds`.
     * An absent order is incompatible.
     *
     * @return array<string, array>
     */
    public static function CustomBorderRules(): array
    {
        if (self::$customBorderRules !== null) {
            return self::$customBorderRules;
        }

        return self::$customBorderRules = require DIR_ORK3 . 'data/scroll-custom-border.php';
    }

    /**
     * Can this order, at this rank/variant/recipe, take a Custom Border?
     *
     * null = no. Otherwise `passes` are the style attributes of the border layers the
     * knot replaces (match-style mode re-uses them) and `ground` is the frameless ground
     * to draw instead, relative to assets/scrolls/, or null when the order's border is
     * a separate layer that is simply not drawn.
     *
     * @return array{passes: string[], ground: ?string}|null
     */
    public static function CustomBorderRule(string $orderId, int $rank, string $variant, array $recipe): ?array
    {
        $rule = self::CustomBorderRules()[$orderId] ?? null;
        if ($rule === null) {
            return null;
        }

        $passes = $rule['passes'] ?? [];
        if ($passes !== [] && !array_is_list($passes)) {
            $passes = $passes[$variant] ?? null;
            if ($passes === null) {
                return null;
            }
        }
        $ground = $rule['ground'] ?? null;

        // A string-valued rank swaps the ground ONLY; the order's own passes stay, so
        // match-style still has something to draw the knot with. false = incompatible.
        if (isset($rule['ranks']) && array_key_exists($rank, $rule['ranks'])) {
            if ($rule['ranks'][$rank] === false) {
                return null;
            }
            $ground = $rule['ranks'][$rank];
        }

        if ($orderId === 'custom') {
            // The recipe, not a fixed list, decides what is being replaced: custom.tpl
            // draws the knot (or the band strip, which the custom border replaces too)
            // with the ground's knot style, and a raster with BORDER_STYLES[border][tone].
            // BORDER_NONE is a framed ground that was swapped, or a plain sheet: the knot.
            $recipe = self::NormaliseRecipe($recipe);
            $tone   = in_array($recipe['ground'], self::DARK_GROUNDS, true) ? 'dark' : 'light';
            $border = (string) $recipe['border'];
            $passes = [
                $border === self::BORDER_NONE || self::BorderDrawsKnot($border)
                    ? self::KNOT_PARTIAL_STYLE . self::CustomKnotStyle($recipe['ground'])
                    : (self::BORDER_STYLES[$border][$tone] ?? self::BORDER_STYLE_DEFAULT[$tone]),
            ];
        }

        if (isset($rule['recipeRankSets'])) {
            $set = (string) (self::NormaliseRecipe($recipe)['rankSet'] ?? '');
            $min = $rule['recipeRankSets'][$set]['minIncompatibleRank'] ?? null;
            if ($min !== null && $rank >= $min) {
                return null;
            }
        }

        if (isset($rule['recipeGrounds'])) {
            $rg = (string) ($recipe['ground'] ?? '');
            if (self::GroundDrawsOwnBorder($rg)) {
                $mapped = $rule['recipeGrounds'][$rg] ?? false;
                if (!is_string($mapped)) {
                    return null;
                }
                $ground = $mapped;
            }
        }

        // A compatible rule always draws at least one pass; an empty list would mean
        // match-style paints no border at all.
        assert($passes !== [], "custom-border rule for {$orderId} has no passes");

        return ['passes' => array_values($passes), 'ground' => $ground];
    }

    /**
     * Validate a requested recipe against the vocabulary.
     *
     * Anything unrecognised falls back to the default rather than being passed
     * through — these values reach an <img src> and a style attribute, and the
     * vocabulary is a closed set, so an allowlist is the whole defence.
     */
    public static function NormaliseRecipe(array $requested): array
    {
        $v      = self::Recipes();
        $recipe = self::DEFAULT_RECIPE;

        $ground = (string) ($requested['ground'] ?? '');
        if (isset($v['grounds'][$ground])) {
            $recipe['ground'] = $ground;
        }

        $border = (string) ($requested['border'] ?? '');
        if (isset($v['borders'][$border])) {
            $recipe['border'] = $border;
        }

        // A ground that already carries a frame takes no border layer, whatever was
        // asked for. Enforced HERE rather than in the composer because the recipe
        // travels in the query string: the UI going inert stops the honest mistake,
        // this stops the hand-edited URL, and both surfaces then agree because both
        // read the answer from the same place.
        if (self::GroundDrawsOwnBorder($recipe['ground'])) {
            $recipe['border'] = self::BORDER_NONE;
        }

        $rankSet = (string) ($requested['rankSet'] ?? '');
        if (isset($v['rankSets'][$rankSet])) {
            $recipe['rankSet'] = $rankSet;
        }

        // Colours are only accepted as a PAIR drawn from the curated palette, so a
        // caller cannot mix one order's primary with another's secondary.
        $primary   = (string) ($requested['primary'] ?? '');
        $secondary = (string) ($requested['secondary'] ?? '');
        foreach ($v['palette'] as $pair) {
            if ($pair[0] === $primary && $pair[1] === $secondary) {
                $recipe['primary']   = $primary;
                $recipe['secondary'] = $secondary;
                break;
            }
        }

        return $recipe;
    }

    /** @var array<string, array>|null */
    private static ?array $orders = null;

    /** @return array<string, array> */
    public static function Orders(): array
    {
        if (self::$orders !== null) {
            return self::$orders;
        }

        $raw = require DIR_ORK3 . 'data/scroll-orders.php';
        $orders = [];
        foreach ($raw as $id => $order) {
            $order['id']        = $id;
            $order['award_id']  = (int) $order['award_id'];
            $order['ranks']     = $order['ranks'] ?? self::DEFAULT_RANKS;
            $order['variants']  = $order['variants'] ?? [];
            // Overrides are partial: merge over the defaults, never replace them.
            $order['resources'] = array_merge(self::DEFAULT_RESOURCES, $order['resources'] ?? []);
            $orders[$id] = $order;
        }

        return self::$orders = $orders;
    }

    /**
     * No caller outside OrderForAwardRow() should need this directly: a bare
     * award id can never distinguish a genuine award from a job title sharing
     * its id space, which is exactly what OrderForAwardRow()'s OfficerRole
     * check is for. Left public only because ScrollOrdersTest and
     * ScrolleryPermissionTest assert on it directly.
     */
    public static function OrderForAwardId(int $awardId): ?array
    {
        // 0 is a sentinel, never a real award id (see the `custom` order's own
        // award_id: 0, chosen precisely so it cannot be reached this way). Real
        // archery grants DO carry award_id 0, so without this guard a lookup for
        // an actual award would collide with the sentinel and wrongly resolve to
        // the custom order by id instead of falling through to name matching in
        // OrderForAwardRow().
        if ($awardId === 0) {
            return null;
        }

        foreach (self::Orders() as $order) {
            if ($order['award_id'] === $awardId) {
                return $order;
            }
        }
        return null;
    }

    /**
     * Which of the ORK's four names for an award appears on the certificate.
     *
     * Arcanyst had no such concept — it computed "Order of the " . ucfirst($orderId),
     * which is why one archery award had to become four order ids. Here the word
     * after "Order of the" is data. The title prints on its own line, between the
     * recipient's rank and the reason, so it has to read as a whole order name.
     *
     * The kingdom's own name for the award leads, because that is the field that
     * holds one. awards.custom_name does not: on ladder awards it is overwhelmingly
     * a short tag typed beside the real name ("Rose" against a kingdomaward of
     * "Order of the Rose", "Warrior", "Gryphon" — 89,849 of 343,091 ladder awards),
     * so leading with it would misprint a quarter of every ladder scroll. Custom and
     * alias names stay in the chain as a last resort, purely so a row missing both
     * real names still prints something.
     *
     * Per-kingdom name variants are a later phase; see the plan's Deferred section.
     *
     * ---------------------------------------------------------------------------
     * THE TWO CUSTOM ENTRIES INVERT THAT ORDER, and only they do.
     *
     * The reasoning above is measured against LADDER grants, where custom_name is a
     * junk tag typed beside the real name. It does not hold for Custom Award (94) and
     * Custom Title (246), where custom_name IS the title and there is no other name
     * to have: 12,213 of award 94's 18,077 grants carry one, and 203 of award 246's
     * 206. Under the ladder order those all print the literal words "Custom Award".
     *
     * So for 94/246 only:
     *
     *   1. $customName — what an officer typed at print time. See BuildScroll().
     *   2. CustomAwardName — the per-grant ork_awards.custom_name.
     *   3. KingdomAwardName, but only when the kingdom actually named the row.
     *      Most kingdoms leave it literally "Custom Award"/"Custom Title" (37 rows
     *      each, one per kingdom), but some created real ones on base 94 —
     *      Dreamkeeper, Order of the Hellrider, Grand Marquis, Order of the Hardcore,
     *      Mistress, Order of the Emerald — and those are the award's real name.
     *   4. Nothing. See below.
     *
     * A BLANK CUSTOM TITLE PRINTS BLANK, deliberately — 5,864 grants on 94 and 3 on
     * 246 have neither a custom_name nor a distinct kingdomaward name, and the ORK
     * genuinely does not know what those awards were called. "Custom Award" is the
     * ORK's internal placeholder; lettering it onto a certificate states something
     * false about the honour. A blank line states nothing and can be completed by
     * hand, which is the convention this certificate already uses everywhere else:
     * FormatDate() returns '' for a zero date so the writing-line draws blank rather
     * than "30th Nov -0001", and BuildScroll()'s `ranked` leaves the ordinal blank as
     * "an invitation to write the rank in by hand". Since the composer now carries a
     * customName box, the blank case is also fixable at print time rather than a dead
     * end — which is what makes blank the better of two imperfect answers.
     * ---------------------------------------------------------------------------
     *
     * @param string $customName A title typed at print time; honoured ONLY for 94/246.
     */
    public static function ResolveTitle(array $awardRow, string $customName = ''): string
    {
        if (self::IsCustomAward($awardRow)) {
            // A typed name is honoured only when it could print. On Custom Award (94)
            // a typed title, masterhood or office is IGNORED rather than printed —
            // the officer gets the stored name (or the blank line, which the composer
            // refuses as COMPOSE_BLANK_TITLE), never "Esquire" on a certificate the
            // allowlist would refuse for a stored grant of the same name.
            $typed = self::SanitiseCustomName($customName);
            if ($typed !== '' && !self::IsPlaceholderName($typed)
                && !(self::IsCustomAwardOnly($awardRow) && self::RefusedCustomAwardName($typed) !== '')) {
                return $typed;
            }

            // A custom_name that is itself the slot's name ("Nonnoble Title",
            // "Custom Award") names nothing, exactly like the catalogue placeholder.
            $granted = trim((string) ($awardRow['CustomAwardName'] ?? ''));
            if ($granted !== '' && !self::IsPlaceholderName($granted)) {
                return $granted;
            }

            $kingdom = trim((string) ($awardRow['KingdomAwardName'] ?? ''));
            if ($kingdom !== '' && !self::IsPlaceholderName($kingdom)) {
                return $kingdom;
            }

            return '';
        }

        foreach (['KingdomAwardName', 'Name', 'AliasAwardName', 'CustomAwardName'] as $key) {
            $name = trim((string) ($awardRow[$key] ?? ''));
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    /**
     * Clean a hand-typed custom title down to something that can be lettered onto a
     * certificate. Sanitising happens HERE, in the domain, not in the controller: it
     * is free text landing on a printed page, and every door into BuildScroll() has
     * to get the same treatment.
     *
     * - Control characters (newlines included) collapse to a space. `.Order` is one
     *   line; `.Multiline`'s `white-space: pre-line` is not applied to it, so an
     *   embedded newline is either invisible or a layout surprise depending on the
     *   partial.
     * - Runs of whitespace collapse, and the result is trimmed. A pasted value
     *   carrying a trailing tab must not change the rendered width.
     * - TRUNCATED at CUSTOM_NAME_MAX_LENGTH, not refused. Refusing silently prints a
     *   blank line and loses what the officer typed; truncating prints as much of it
     *   as the page can carry. ResolvePronounOverride() caps the same way, for the
     *   same reason.
     * - Invalid UTF-8 yields '' — preg_replace returns null on a bad subject with the
     *   /u modifier, and the fail-closed answer for a value bound for a printed page
     *   is to print nothing.
     *
     * Escaping is NOT done here: every partial passes the title through scroll_e()
     * (_text.tpl:128). Escaping twice would print "&amp;" on the certificate.
     */
    public static function SanitiseCustomName(string $raw): string
    {
        // Repair double-encoded text FIRST. Its closing quote ends in U+009D, a control
        // character, which the line below turns into a space: sanitising before repairing
        // left "â€" and a gap where the quote belonged (corpus case s20).
        $raw = ScrollText::RepairMojibake($raw);

        $clean = preg_replace('/\p{C}+/u', ' ', $raw);
        if ($clean === null) {
            return '';
        }

        $clean = preg_replace('/\s+/u', ' ', $clean);
        if ($clean === null) {
            return '';
        }

        return trim(mb_substr(trim($clean), 0, self::CUSTOM_NAME_MAX_LENGTH, 'UTF-8'));
    }

    /** Whether a bare award id is one of the two custom placeholder entries. */
    public static function IsCustomAwardId(int $awardId): bool
    {
        return in_array($awardId, self::CUSTOM_AWARD_IDS, true);
    }

    /**
     * A free-text name folded for matching: lower case, apostrophes dropped (so
     * "Lord's" stays one word), every other run of non-letters/digits one space.
     * "Non-Noble  Title" and "nonnoble title" fold to "non noble title" and
     * "nonnoble title".
     */
    public static function CustomNameKey(string $name): string
    {
        $key = mb_strtolower($name, 'UTF-8');
        $key = (string) preg_replace("/['\u{2019}`]/u", '', $key);
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $key);

        return trim($key);
    }

    /** Whether a name is one of CUSTOM_PLACEHOLDER_NAMES, however it is spelt. */
    public static function IsPlaceholderName(string $name): bool
    {
        $joined = str_replace(' ', '', self::CustomNameKey($name));
        if ($joined === '') {
            return false;
        }
        foreach (self::CUSTOM_PLACEHOLDER_NAMES as $placeholder) {
            if ($joined === str_replace(' ', '', $placeholder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why a Custom Award (94) name is not an honour Scrollery prints — 'title',
     * 'peerage', 'master', 'noble', 'office', 'non-honour' — or '' when it may print.
     * See REFUSED_CUSTOM_AWARD_PATTERNS for each class and where it comes from.
     *
     * Custom Award ONLY. Custom Title (246) is kept on the allowlist precisely to
     * print a typed title, so this is never asked of it.
     */
    public static function RefusedCustomAwardName(string $name): string
    {
        $key = self::CustomNameKey($name);
        if ($key === '') {
            return '';
        }
        foreach (self::REFUSED_CUSTOM_AWARD_PATTERNS as $reason => $pattern) {
            if (preg_match($pattern, $key) === 1) {
                return $reason;
            }
        }

        return '';
    }

    /** Whether a row is a grant of Custom Award (94) specifically, not Custom Title. */
    private static function IsCustomAwardOnly(array $awardRow): bool
    {
        return self::IsCustomAward($awardRow)
            && (int) ($awardRow['AwardId'] ?? 0) !== self::CUSTOM_TITLE_AWARD_ID
            && (int) ($awardRow['AliasAwardId'] ?? 0) !== self::CUSTOM_TITLE_AWARD_ID;
    }

    /**
     * Whether a catalogue row has no name of its own, so it cannot print until the
     * officer types one — and if so, whether that typed name is an award or a title.
     *
     * Returns '' for every row that already resolves to a real title (including a
     * custom placeholder a kingdom did rename); otherwise 'title' for the row named
     * "Custom Title" and 'award' for the rest. ResolveTitle() asked with no typed name
     * is the test, so this never restates CUSTOM_PLACEHOLDER_NAMES or its precedence.
     *
     * @param array{AwardId:int, KingdomAwardName:string} $awardRow
     */
    public static function CustomNameKind(array $awardRow): string
    {
        if (!self::IsCustomAwardId((int) ($awardRow['AwardId'] ?? 0))) {
            return '';
        }
        $name     = (string) ($awardRow['KingdomAwardName'] ?? '');
        $resolved = self::ResolveTitle([
            'AwardId'          => (int) $awardRow['AwardId'],
            'KingdomAwardName' => $name,
        ]);
        if ($resolved !== '') {
            return '';
        }

        return strcasecmp(trim($name), 'Custom Title') === 0 ? 'title' : 'award';
    }

    /**
     * Whether an award ROW is a grant of one of the two custom placeholder entries —
     * the rows whose real title lives in custom_name rather than in the catalogue.
     *
     * Reads AliasAwardId as well as AwardId for the same reason the printability rule
     * does: AwardsForPlayer() resolves an alias into AliasAwardId and leaves AwardId
     * on the base award.
     */
    public static function IsCustomAward(array $awardRow): bool
    {
        foreach (['AwardId', 'AliasAwardId'] as $key) {
            if (self::IsCustomAwardId((int) ($awardRow[$key] ?? 0))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line that introduces the title, printed between the recipient's name and
     * the title itself.
     *
     * A ranked award already has one — "with her third" — rendered from the ordinal.
     * A Custom Title had nothing, so the certificate ran the recipient's name straight
     * into a bare phrase and read as two unrelated lines:
     *
     *     Haliax Duskstrider
     *     Fantastic Beast
     *
     * Returns '' for everything else, and the template renders nothing when it is
     * empty — so this cannot introduce a phrase on an order that already has one.
     *
     * ON CUSTOM AWARD (94): deliberately NOT given a phrase. It is the far larger
     * population (18,077 grants against 246's 206) and its custom_name values are
     * frequently already order-shaped — "Order of the Raider", "Order of the Facade" —
     * where any introducing phrase would read worse than the bare name, not better.
     * A parallel "with the award of" is a live option if the maintainer wants it;
     * it was not asked for, and applying the title wording to ninety times more
     * certificates on inference would be the wrong way round.
     */
    public static function TitlePhrase(array $awardRow, string $override = self::PHRASE_UNSET): string
    {
        if (!self::IsCustomAward($awardRow)) {
            // Every other order already has the ordinal phrase, and the template renders
            // exactly one of the two. An override must not be able to give an award both.
            return '';
        }

        if ($override !== self::PHRASE_UNSET) {
            // Deliberately allows ''. Clearing the box is a real choice — it prints the
            // title with no introducing line, which is what the certificate did before
            // this existed and is still right for some wordings.
            return self::SanitiseCustomName($override);
        }

        foreach (['AwardId', 'AliasAwardId'] as $key) {
            if ((int) ($awardRow[$key] ?? 0) === self::CUSTOM_TITLE_AWARD_ID) {
                return self::DEFAULT_TITLE_PHRASE;
            }
        }

        return self::DEFAULT_AWARD_PHRASE;
    }

    public static function ClampRank(array $order, int $rank): int
    {
        return max($order['ranks']['from'], min($order['ranks']['to'], $rank));
    }

    /**
     * The rank the certificate's WORD is written from — which is NOT the rank its
     * art is drawn from.
     *
     * Art clamps and has to: the numerals ship as rank_1..10 and nothing draws an
     * eleventh, so ClampRank() above stays exactly as it was. The ordinal has no
     * such limit, and clamping it printed the wrong sentence. 79 live grants sit
     * above the ceiling — 35 at rank 11, 19 at 12, and a tail out to 22 — and every
     * one of them lettered "with their tenth" onto a certificate that was in fact
     * the eleventh or the twenty-second.
     *
     * Scroll::OrdinalWord() is ready for this: it names ordinals through "twelfth"
     * and falls back to "13th"/"22nd" past that. The old _text.tpl comment anticipated
     * "the moment anything lifts Scroll::ClampRank() past its current ceiling" — the
     * data had already lifted it, so that branch was unreachable rather than unnecessary.
     *
     * The LOWER bound is kept deliberately. `from` is 1 only on warrior, whose art
     * starts at rank 1, and a warrior row recorded at 0 has always printed "first".
     * That is an existing reading of a data gap; changing it is not this fix's to
     * make, and unclamping it would silently turn those into blank hand-write lines.
     */
    public static function OrdinalRank(array $order, int $rank): int
    {
        return max($order['ranks']['from'], $rank);
    }

    /**
     * The word the certificate prints for an ordinal rank: "first" through "twelfth",
     * then the numeral with its suffix ("13th", "21st", "22nd"). Rank 0 (or below) is
     * '' on purpose: the ordinal is a hand-written blank there, drawn as a writing line.
     */
    public static function OrdinalWord(int $rank): string
    {
        $ordinals = ['', 'first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth', 'tenth', 'eleventh', 'twelfth'];
        if ($rank <= 0) {
            return '';
        }
        if (isset($ordinals[$rank])) {
            return $ordinals[$rank];
        }
        $mod100 = $rank % 100;
        return $rank . (($mod100 >= 11 && $mod100 <= 13)
            ? 'th'
            : ([1 => 'st', 2 => 'nd', 3 => 'rd'][$rank % 10] ?? 'th'));
    }

    /**
     * Kingdomaward names that print the archery certificate.
     *
     * Archery is the one order with no base award id to key on: real grants hang off
     * award_id 0 (no base award), 94 (Custom Award) and 131, under a dozen names. The
     * printed title still comes from ork_kingdomaward.name, so every spelling renders
     * on its own certificate.
     *
     * "Master Hunter" and "Master Archer" are deliberately absent — they take the
     * custom scroll with every other Master, because no ladder gives its Master tier
     * the ladder's own artwork.
     */
    public const ARCHERY_NAMES = [
        'order of the hunter',
        'order of the archer',
        'order of the marksman',
        'order of the sharpshooter',
        'hunter',
    ];

    public static function ArcheryOrderForName(string $name): ?array
    {
        $key = strtolower(trim($name));

        return in_array($key, self::ARCHERY_NAMES, true) ? (self::Orders()['hunter'] ?? null) : null;
    }

    /**
     * Whether an award row names an officer position rather than an honour.
     *
     * The single source of truth for that predicate — IsCustomEligible() and
     * OrderForAwardRow() both defer to it, rather than each keeping their own copy of
     * the `?? 'none'` expression, which is how the rule would drift between them.
     *
     * Two holes here need OPPOSITE treatment, and a single `?? 'none'` used to serve
     * both identically — that was itself the bug:
     *
     * - Key ABSENT — the caller never told us what this is — FAILS CLOSED (treated
     *   as an officer position). A caller with a real award row always has an
     *   OfficerRole key, even when its value is null; an absent key means something
     *   built this row by hand and forgot the field, which is a caller bug, not a
     *   printable award.
     * - Key present but `null` / `''` — stays OPEN (not an officer). A real archery
     *   grant's award_id dangles (0, 94, 131 under a base id nothing else uses), so
     *   the LEFT JOIN to officer_role misses and yields exactly this NULL. NULL
     *   there means "unknown award", not "this is an officer position", and archery
     *   must still print.
     * - Key present, non-empty, not `'none'` — an officer position. Unchanged.
     */
    private static function IsOfficerPosition(array $awardRow): bool
    {
        if (!array_key_exists('OfficerRole', $awardRow)) {
            return true;
        }

        $role = strtolower(trim((string) ($awardRow['OfficerRole'] ?? 'none')));

        return $role !== '' && $role !== 'none';
    }

    /**
     * Every award id the allowlist admits, as a flat list — for the one caller that
     * has to state the rule in SQL rather than row by row
     * (Model_Scrollery::bulkFromWhere(), which must filter BEFORE the LIMIT or its
     * total and its paging both lie).
     *
     * Derived from scroll-orders.php rather than restated, so adding an order cannot
     * leave the bulk query behind. hunter's fabricated award_id 6969 is included and
     * that is correct, not a leak: no ork_award row carries it, and if one ever did,
     * OrderForAwardId() would resolve it in PHP too — the SQL and the PHP agree.
     * custom's own 0 sentinel is skipped, because 0 means "no base award" on a real
     * row and would open the gate to every dangling kingdomaward in the ORK.
     *
     * @return list<int>
     */
    public static function PrintableAwardIds(): array
    {
        $ids = self::CUSTOM_AWARD_IDS;
        foreach (self::Orders() as $order) {
            if ((int) $order['award_id'] > 0) {
                $ids[] = (int) $order['award_id'];
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Whether Scrollery's award-class policy refuses this row.
     *
     * The INVERSE of the allowlist, kept under the name every caller already uses.
     * It no longer consults an id denylist: a row is excluded exactly when
     * OrderForAwardRow() can find nothing to print it as, which is the same question
     * asked from the other side. Officer positions answer true here too — they are
     * refused, and by the time a caller is choosing a refusal message the distinction
     * between "job, not an honour" and "off the menu" is one it does not act on.
     *
     * @see CUSTOM_AWARD_IDS for the policy and its reasoning.
     */
    public static function IsExcludedFromScrollery(array $awardRow): bool
    {
        return self::OrderForAwardRow($awardRow) === null;
    }

    /**
     * Whether an award with no design of its own may still be printed.
     *
     * Officer positions are excluded: an officer position is a job somebody held, not
     * an honour they were given.
     *
     * This answers ONLY that question — it is not the award-class gate and must never
     * become one. The gate is the allowlist inside OrderForAwardRow(), which every
     * surface goes through; an excluded award that happened to have artwork of its
     * own would sail straight past a gate placed here, because OrderForAwardId()
     * resolves before the custom fallback is ever consulted.
     */
    public static function IsCustomEligible(array $awardRow): bool
    {
        return !self::IsOfficerPosition($awardRow);
    }

    /**
     * THE single resolution point for "what does this award print as", and THE
     * ALLOWLIST — a row that does not leave this function with an order does not
     * print anywhere. One gate here is inherited by mine, bulk, create, compose,
     * render, the profile Awards and Titles print buttons and the post-grant link,
     * because HasArt() and BuildScroll() both resolve through it.
     *
     * A row is printable if and only if it reaches one of exactly three returns:
     *
     *   1. its award id names a real, art-backed order in scroll-orders.php;
     *   2. it is an archery grant, which has no base award of its own to key on and
     *      is recognised by kingdomaward name (see ARCHERY_NAMES);
     *   3. its award id is Custom Award (94) or Custom Title (246), and it takes the
     *      custom scroll.
     *
     * Everything else falls off the end and returns null. There is no denylist to
     * keep current: a class nobody anticipated is refused because it was never
     * admitted, not because somebody remembered to name it.
     */
    public static function OrderForAwardRow(array $awardRow): ?array
    {
        // An officer position is a job someone held, not an honour someone was given,
        // and that is true whichever door resolution comes through. Checked first so
        // a kingdom that happens to name an officer role "Hunter" cannot reach the
        // archery branch below — the name list is matched on kingdomaward text, which
        // nothing validates against what the row actually is.
        if (self::IsOfficerPosition($awardRow)) {
            return null;
        }

        $awardId = (int) ($awardRow['AwardId'] ?? 0);
        $aliasId = (int) ($awardRow['AliasAwardId'] ?? 0);

        // An alias RE-POINTS the grant at a different catalogue entry, and that entry
        // is what was really given. Every one of the ORK's 11 alias rows sits on
        // Custom Title (246) and points at a real title — Lord, Lady, Baronet,
        // Countess, Baron, Archduke, Paragon Anti-Paladin — so without this the
        // allowlist would admit all 11 through their harmless-looking base id and
        // print the very titles the policy removed. AwardsForPlayer() resolves the
        // alias into AliasAwardId and leaves AwardId on the base award, which is why
        // both have to be read.
        if ($aliasId > 0 && self::OrderForAwardId($aliasId) === null && !self::IsCustomAwardId($aliasId)) {
            return null;
        }

        $specific = self::OrderForAwardId($awardId);
        if ($specific !== null) {
            return $specific;
        }

        // Archery is the one order matched by NAME, so the match is confined to the
        // rows that can legitimately be archery: its real grants carry no resolvable
        // base award (award_id 0 — the LEFT JOIN missed) or hang off Custom Award.
        // Without that confinement the name list would be a second, weaker door into
        // the allowlist — a knighthood a kingdom happened to call "Order of the
        // Hunter" would print. No such row exists today; the gate is what keeps that
        // true.
        //
        // A Custom Award grant names its honour in custom_name, not the catalogue —
        // 300+ archery grants are recorded as Custom Award + "Order of the Marksman"
        // / "Order of the Hunter" — so on 94 that name is asked too, after the
        // catalogue's own names (a kingdomaward the kingdom named for archery wins).
        if ($awardId === 0 || self::IsCustomAwardId($awardId)) {
            $keys = $awardId === self::CUSTOM_AWARD_AWARD_ID ? ['KingdomAwardName', 'Name', 'CustomAwardName'] : ['KingdomAwardName', 'Name'];
            foreach ($keys as $key) {
                $archery = self::ArcheryOrderForName((string) ($awardRow[$key] ?? ''));
                if ($archery !== null) {
                    return $archery;
                }
            }
        }

        // The custom scroll is no longer the catch-all it was: only the two custom
        // catalogue entries reach it. A dangling kingdomaward, an orphan noble id, a
        // title, a masterhood — all of which used to land here — now return null.
        if (!self::IsCustomAwardId($awardId) || !self::IsCustomEligible($awardRow)) {
            return null;
        }

        // ...and a Custom Award is a free-text door to the same classes. Its stored
        // name is classified the way the catalogue's would be (RefusedCustomAwardName()):
        // "Esquire", "Dragonmaster", "Baronial Monarch", "Dues Paid For Life" are not
        // ladder honours and are refused, DENIED_EXCLUDED, like their catalogue twins.
        // A blank name still prints its blank line. Custom Title (246) is exempt — a
        // typed title is what it is on the allowlist for.
        if ($awardId === self::CUSTOM_AWARD_AWARD_ID && self::RefusedCustomAwardName(self::ResolveTitle($awardRow)) !== '') {
            return null;
        }

        return self::Orders()['custom'] ?? null;
    }

    public static function HasArt(array $awardRow): bool
    {
        return self::OrderForAwardRow($awardRow) !== null;
    }

    /**
     * Whether an AwardsForPlayer()-shaped row may be offered for printing at all:
     * not revoked (ork_awards.revoked — revocation normally nulls mundane_id, but
     * some stripped rows still carry a live one) and has certificate art once the
     * dangling-officer correction (Award::correct_dangling_officer_role()) has run.
     * Viewer authority is a separate question — see PrintDecision().
     */
    public static function IsPrintableRow(array $awardRow): bool
    {
        return (int) ($awardRow['Revoked'] ?? 0) !== 1
            && self::HasArt(Award::correct_dangling_officer_role($awardRow));
    }

    /**
     * The DESIGN a printable row carries, for the reprint list: which order's art it
     * resolves to, the plate variants that order offers (Owl ships parchment /
     * cyanotype / transparency, Battle arcane / martial), and whether it is the
     * order's own artwork or the generic composed scroll ('custom' — a ground, a
     * border and a numeral rather than real plates). Pass the row AFTER
     * Award::correct_dangling_officer_role(), as IsPrintableRow() resolves it.
     *
     * @return array{OrderId: string, Variants: list<string>, HasOrderArt: bool}
     */
    public static function ReprintDesign(array $awardRow): array
    {
        $order    = self::OrderForAwardRow($awardRow);
        $orderId  = (string) ($order['id'] ?? '');
        $variants = is_array($order['variants'] ?? null) ? $order['variants'] : [];

        return [
            'OrderId'     => $orderId,
            'Variants'    => array_values(array_filter(array_map('strval', $variants))),
            'HasOrderArt' => $orderId !== '' && $orderId !== 'custom',
        ];
    }

    /**
     * Why a print was refused. Returned by PrintPermission() so a caller can render a
     * real message instead of a silent redirect.
     *
     * Fail-closed by construction: DENIED_AUTH is the default, and every branch that
     * returns a different reason has already decided the answer is no. A new reason
     * added here can never widen access — only relabel a refusal.
     */
    public const PRINT_ALLOWED = '';
    public const DENIED_MISSING = 'missing';
    public const DENIED_REVOKED = 'revoked';
    public const DENIED_UNATTRIBUTED = 'unattributed';
    public const DENIED_NO_ART = 'no-art';
    public const DENIED_EXCLUDED = 'excluded-class';
    public const DENIED_AUTH = 'not-authorised';

    /**
     * The officer-facing sentence for each refusal. Kept beside the reasons so every
     * surface — the render route, the Ajax preview, the post-grant link, a JSON
     * client — says the same thing.
     *
     * @var array<string, string>
     */
    public const DENIAL_MESSAGES = [
        self::DENIED_MISSING => 'That award record could not be found. It may have been deleted.',
        self::DENIED_REVOKED => 'That award has been revoked, so its certificate can no longer be printed.',
        self::DENIED_UNATTRIBUTED => 'That award is not attributed to a park or kingdom, so there is no issuing body '
            . 'to print it under. An officer can set "where given" on the award record, after which it will print.',
        self::DENIED_NO_ART => 'That award has no certificate artwork, so there is nothing to print.',
        self::DENIED_EXCLUDED => 'Scrollery prints certificates for the ladder orders — Order of the Rose, the '
            . 'Lion, the Warrior and the rest — and for a kingdom\'s own Custom Award and Custom Title. Titles, '
            . 'masterhoods, paragons, knighthoods and officer positions are awarded by other means.',
        self::DENIED_AUTH => 'You do not have permission to print that certificate. Printing is open to the '
            . 'recipient, to an officer with edit rights over the park or kingdom that granted it, and to an ORK '
            . 'administrator.',
    ];

    /** @return array{Allowed: bool, Reason: string, Message: string} */
    public static function PrintAllowed(): array
    {
        return ['Allowed' => true, 'Reason' => self::PRINT_ALLOWED, 'Message' => ''];
    }

    /** @return array{Allowed: bool, Reason: string, Message: string} */
    public static function PrintDenial(string $reason): array
    {
        return [
            'Allowed' => false,
            'Reason'  => $reason,
            'Message' => self::DenialMessage($reason),
        ];
    }

    public static function DenialMessage(string $reason): string
    {
        return self::DENIAL_MESSAGES[$reason] ?? self::DENIAL_MESSAGES[self::DENIED_AUTH];
    }

    /**
     * The global-admin branch of PrintPermission(), on its own so a batch caller can
     * ask it once per call through the same expression rather than a copy of it.
     *
     * HasAuthority() short-circuits on a TRUE global grant (role=admin with
     * park_id/kingdom_id/unit_id/event_id all zero) before its own `0 == $id`
     * bail-out, so AUTH_ADMIN with id 0 is the shape the rest of the CRM already
     * uses. It returns NULL on denial, not false, so it is cast.
     */
    public static function IsPrintAdmin(int $viewerId): bool
    {
        return $viewerId > 0
            && (bool) Ork3::$Lib->authorization->HasAuthority($viewerId, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /**
     * WHO MAY PRINT an award row's certificate — the module's whole authorization
     * ladder, in order: a global admin is entitled; the recipient is entitled; an
     * unattributed row (no at_park_id and no at_kingdom_id) refuses; park AUTH_EDIT
     * at the park it was given at is entitled; kingdom AUTH_EDIT at the kingdom it
     * was given at is entitled; everyone else is refused (DENIED_AUTH). Only THEN,
     * for an entitled viewer, does a revoked row refuse (DENIED_REVOKED).
     *
     * Revocation still refuses everyone, so neither a recipient nor an admin can
     * reprint a stripped award (2,856 rows are revoked, 59 still carry a live
     * mundane_id) — but it is checked AFTER identity, so a viewer with no claim on
     * the row is told only "not authorised" and cannot use the reason as an oracle
     * for which award ids were revoked. ~120k rows (30.74%) carry neither
     * at_park_id nor at_kingdom_id, so there is no issuing body to name and no scope
     * for an officer's authority to attach to; the admin branch is checked before
     * that attribution gate so an admin can still reach them. DELIBERATELY NOT WIDENED to the awards.park_id /
     * awards.kingdom_id fallback columns (the recipient's home park at grant time):
     * that would hand a park officer print rights over awards their park never
     * granted, and the maintainer has not ruled on it.
     *
     * Art is NOT checked here: an unauthorised viewer must not learn from the reason
     * whether an award id has a certificate, so callers test HasArt() after this.
     *
     * NEVER CACHED. An authority decision keyed on anything less than
     * (viewer, award) is a cross-tenant disclosure waiting to happen. $isAdmin lets a
     * batch caller pass IsPrintAdmin() asked once for the same viewer; null asks it.
     *
     * $awardRow carries Revoked, MundaneId, ParkId (at_park_id), KingdomId
     * (at_kingdom_id) — the AwardsForPlayer() shape.
     *
     * @return array{Allowed: bool, Reason: string, Message: string}
     */
    public static function PrintPermission(array $awardRow, int $viewerId, ?bool $isAdmin = null): array
    {
        // WHO first, WHAT second. Revocation still refuses everyone — recipient and
        // admin included — but only a viewer already entitled to the row learns that
        // it was revoked. Checking it before identity told any logged-in stranger
        // which award ids had been stripped (an oracle over ork_awards.revoked).
        $authorised = self::viewerEntitledToRow($awardRow, $viewerId, $isAdmin);
        if ($authorised !== true) {
            return $authorised;
        }

        if ((int) ($awardRow['Revoked'] ?? 0) === 1) {
            return self::PrintDenial(self::DENIED_REVOKED);
        }

        return self::PrintAllowed();
    }

    /**
     * The identity half of PrintPermission(): true when the viewer is entitled to the
     * row at all, else the denial to show them. Says nothing about revocation or art.
     *
     * @return true|array{Allowed: bool, Reason: string, Message: string}
     */
    private static function viewerEntitledToRow(array $awardRow, int $viewerId, ?bool $isAdmin)
    {
        if ($viewerId <= 0) {
            return self::PrintDenial(self::DENIED_AUTH);
        }

        $parkId    = (int) ($awardRow['ParkId'] ?? 0);
        $kingdomId = (int) ($awardRow['KingdomId'] ?? 0);
        $auth      = Ork3::$Lib->authorization;

        if ($isAdmin ?? self::IsPrintAdmin($viewerId)) {
            return true;
        }

        if ((int) ($awardRow['MundaneId'] ?? 0) === $viewerId) {
            return true;
        }

        // No body to hold office over, so no officer can be entitled. Report it as
        // not-authorised: this viewer is neither admin nor recipient, and naming the
        // row "unattributed" would confirm the award id exists (an existence oracle).
        if ($parkId <= 0 && $kingdomId <= 0) {
            return self::PrintDenial(self::DENIED_AUTH);
        }

        if ($parkId > 0 && (bool) $auth->HasAuthority($viewerId, AUTH_PARK, $parkId, AUTH_EDIT)) {
            return true;
        }
        if ($kingdomId > 0 && (bool) $auth->HasAuthority($viewerId, AUTH_KINGDOM, $kingdomId, AUTH_EDIT)) {
            return true;
        }

        return self::PrintDenial(self::DENIED_AUTH);
    }

    /**
     * WHICH rung of viewerEntitledToRow()'s ladder entitles this viewer to the row —
     * 'admin', 'recipient', 'park-officer' or 'kingdom-officer' — or '' when none
     * does. Same order as the ladder, so the first rung that would have let the print
     * through is the one named. For the print log's auth_basis only; it decides
     * nothing, and PrintPermission() stays the gate.
     */
    public static function PrintAuthBasis(array $awardRow, int $viewerId, ?bool $isAdmin = null): string
    {
        if ($viewerId <= 0) {
            return '';
        }
        if ($isAdmin ?? self::IsPrintAdmin($viewerId)) {
            return 'admin';
        }
        if ((int) ($awardRow['MundaneId'] ?? 0) === $viewerId) {
            return 'recipient';
        }

        $parkId    = (int) ($awardRow['ParkId'] ?? 0);
        $kingdomId = (int) ($awardRow['KingdomId'] ?? 0);
        $auth      = Ork3::$Lib->authorization;
        if ($parkId > 0 && (bool) $auth->HasAuthority($viewerId, AUTH_PARK, $parkId, AUTH_EDIT)) {
            return 'park-officer';
        }
        if ($kingdomId > 0 && (bool) $auth->HasAuthority($viewerId, AUTH_KINGDOM, $kingdomId, AUTH_EDIT)) {
            return 'kingdom-officer';
        }

        return '';
    }

    /**
     * The whole gate for an award row: PrintPermission() first, then art — so a
     * refusal never discloses whether the award has a certificate. Art missing is
     * the allowlist refusing it (DENIED_EXCLUDED).
     *
     * @return array{Allowed: bool, Reason: string, Message: string}
     */
    public static function PrintDecision(array $awardRow, int $viewerId): array
    {
        $permission = self::PrintPermission($awardRow, $viewerId);
        if (!$permission['Allowed']) {
            return $permission;
        }

        return self::HasArt($awardRow) ? self::PrintAllowed() : self::PrintDenial(self::DENIED_EXCLUDED);
    }

    /**
     * May this viewer issue scrolls for this park or kingdom?
     *
     * The one copy of the issue gate: AUTH_EDIT over the issuing scope, the same gate
     * Controller_Award uses to grant an award in the first place. NOT CACHED: an
     * authority decision keyed on anything less than the viewer is a cross-tenant
     * disclosure.
     */
    public static function MayIssueFor(int $viewerId, string $scopeType, int $scopeId): bool
    {
        if ($viewerId <= 0 || $scopeId <= 0) {
            return false;
        }

        // (bool) is load-bearing: HasAuthority() returns NULL on denial, not false,
        // so returning it straight through a : bool signature is a TypeError.
        return (bool) Ork3::$Lib->authorization->HasAuthority(
            $viewerId,
            $scopeType === 'kingdom' ? AUTH_KINGDOM : AUTH_PARK,
            $scopeId,
            AUTH_EDIT
        );
    }

    /**
     * MayIssueFor() over a court's ISSUING scope (Court::issuingScope): the kingdom
     * for a Kingdom Court, even one held at a park, else the court's park. $court is
     * a getCourtDetail() row.
     *
     * Intentionally narrower than Court::canIssueForCourt(): that rule also admits the
     * officer-table Monarch/Regent/Prime Minister roles (canManage) for granting and
     * finalizing; printing a scroll is gated on AUTH_EDIT authority alone, the same
     * gate as every other print door, so a court officer without it can plan but not print.
     */
    public static function MayIssueForCourt(int $viewerId, array $court): bool
    {
        [$scopeType, $scopeId] = Court::issuingScope($court);

        return self::MayIssueFor($viewerId, $scopeType, (int) $scopeId);
    }

    /**
     * The 300 dpi print plates — the masters, and the default.
     */
    public const ART_MASTER = 'master';

    /**
     * A screen-sized rendition of every plate — one third of the master's linear
     * size (850x1100 for a page plate), for the composer's ~600px preview stage.
     *
     * WHY. The preview downloads the print plates today: a lion rank-1 preview
     * pulls 3.83 MB and warrior rank 9 pulls 4.60 MB, to be drawn into a box about
     * 600 px wide. Nothing on that page needs 300 dpi.
     */
    public const ART_DISPLAY = 'display';

    /** @var list<string> */
    public const ART_SIZES = [self::ART_MASTER, self::ART_DISPLAY];

    /**
     * The base URL every certificate partial builds its plate URLs on.
     *
     * DELIBERATELY SIZE-FREE. The renditions are SIBLINGS of their masters, not a
     * parallel tree — bin/build-scroll-renditions.sh emits `<name>.webp` and
     * `<name>_display.webp` beside `<name>.png`, matching the naming the heraldry
     * masters/renditions pipeline already established. So a size is a FILENAME
     * concern, not a directory one, and ArtUrl() is where it is resolved. An
     * ArtBase('display') returning a /display directory would be a path nothing
     * writes to.
     */
    public static function ArtBase(): string
    {
        return rtrim(HTTP_ASSETS, '/') . '/scrolls';
    }

    /**
     * One plate's URL at a given size — THE seam for the rendition pass.
     *
     * Driven by assets/scrolls/renditions.json, which
     * bin/build-scroll-renditions.sh writes, rather than by guessing a filename:
     * a rendition is only emitted when it actually beats its master, so 17 of the
     * 244 masters have `"print": null` (WebP LOSES on garber/linen.jpg,
     * flame/bg.jpg, warrior/bg_10.jpg and both zodiac plates — lossless inflates
     * an already-lossy JPEG). Constructing `<name>.webp` blindly would 404 on
     * exactly those, and they are the biggest files in the set.
     *
     * Resolution, per size:
     *   display — the display rendition; falls back to the print rendition, then
     *             to the master, so a plate the pass skipped still draws.
     *   master  — the print rendition when one exists, else the master itself.
     *             PNG masters are re-encoded LOSSLESS, so those are bit-identical
     *             (RMSE 0 / PAE 0, measured through both blend paths). JPEG masters
     *             are q90 LOSSY, so "same pixels" is true of the PNGs only — the
     *             error there is a fraction of a level and was validated on the
     *             composited certificate, not on the file.
     *             Never a display rendition: only render/compose ask for master,
     *             and they print at 300 dpi.
     *
     * An unknown size is treated as the master. A preview heavier than it should
     * be is a performance bug; a blank preview is a broken feature.
     *
     * @param string $relative e.g. 'warrior/bg_10.jpg', relative to assets/scrolls/
     */
    public static function ArtUrl(string $relative, string $size = self::ART_MASTER): string
    {
        $relative = ltrim(trim($relative), '/');
        if ($relative === '') {
            return self::ArtBase();
        }

        // Strip any cache-buster or fragment before the lookup and re-attach it,
        // so a caller that already appended one is not silently un-busted.
        $suffix = '';
        $cut    = strcspn($relative, '?#');
        if ($cut < strlen($relative)) {
            $suffix   = substr($relative, $cut);
            $relative = substr($relative, 0, $cut);
        }

        $entry = self::renditionManifest()[$relative] ?? null;

        /*
         * The cache-buster.
         *
         * assets/ is served `Cache-Control: public, max-age=31536000, immutable`, and
         * `immutable` means a browser that already holds a plate will not so much as
         * revalidate it for a year. So a correction to the ARTWORK never reaches
         * anyone who has printed that certificate before — which is not hypothetical:
         * owl/rank_9.png printed the numeral XI where IX belongs, and the redrawn
         * plate was invisible in a browser that had the old one.
         *
         * The manifest already carries the answer. Its `sha` is of the MASTER and
         * changes whenever the art does, and both renditions are rebuilt from that
         * master, so one token is correct for all three URLs. This is what
         * bin/build-scroll-renditions.sh's own note means by "sha doubles as the ?v=
         * cache-busting token for the immutable nginx block" — it was written down
         * and never wired up.
         *
         * A plate with no manifest entry gets no token: there is nothing to key on,
         * and that is exactly the pre-rendition behaviour. A caller that appended its
         * own query keeps it and gets no second one.
         */
        $bust = '';
        if ($suffix === '' && is_string($entry['sha'] ?? null) && $entry['sha'] !== '') {
            $bust = '?v=' . $entry['sha'];
        }

        if (is_array($entry)) {
            $order = $size === self::ART_DISPLAY ? ['display', 'print'] : ['print'];
            foreach ($order as $key) {
                $file = $entry[$key]['file'] ?? null;
                if (is_string($file) && $file !== '') {
                    return self::ArtBase() . '/' . ltrim($file, '/') . $suffix . $bust;
                }
            }
        }

        return self::ArtBase() . '/' . $relative . $suffix . $bust;
    }

    /**
     * A plate's MASTER pixel box, for the width/height an <img> has to declare.
     *
     * The renditions pass swaps a smaller file in behind the same URL, and nothing in
     * the markup told the browser what box that file was standing in for. An <img>
     * with no width/height draws at its own intrinsic size — so on the composer, where
     * ArtUrl() serves display renditions at a third scale, every unsized plate drew a
     * third of the size it was laid out for. Order of the Flame rendered its whole
     * ground 850x1100 in the corner of a 2550x3300 page; Order of the Crown drew a
     * quarter-size border and a third-size phoenix. On the print surface the masters
     * ARE 2550x3300, so the same markup looked correct there by luck.
     *
     * Derived rather than stored: the manifest records each display rendition's
     * dimensions and the single displayScale they were cut at, so the master is the
     * one divided by the other. Nothing new has to be generated.
     *
     * ACCURATE TO +/-1px, not exactly. The rendition pass rounded when it cut the
     * display file, so the master is not always recoverable from it: common/rank_7.png
     * is 292 wide and its 97px display rendition divides back to 291. On a 2550px page
     * that is 0.04% of the frame and invisible at 300 dpi — and it is the aspect ratio
     * that matters here, which survives. Reading the true size would mean a
     * getimagesize() per plate per certificate, which is a real cost for a pixel.
     *
     * Null when the manifest has no entry, no display rendition, or an unreadable
     * scale — an installation that has never run the renditions pass serves masters
     * for everything, where declaring nothing is exactly right.
     *
     * @return array{0:int,1:int}|null
     */
    public static function ArtBox(string $relative): ?array
    {
        $entry = self::renditionManifest()[ltrim(trim($relative), '/')] ?? null;
        $dims  = $entry['display']['dimensions'] ?? null;
        if (!is_string($dims) || !preg_match('/^(\d+)x(\d+)$/', $dims, $m)) {
            return null;
        }

        $scale = (float) rtrim((string) (self::renditionMeta()['displayScale'] ?? ''), '%');
        if ($scale <= 0.0 || $scale >= 100.0) {
            return null;
        }

        return [
            (int) round((int) $m[1] * 100.0 / $scale),
            (int) round((int) $m[2] * 100.0 / $scale),
        ];
    }

    /**
     * assets/scrolls/renditions.json, read once per process.
     *
     * Absent or unreadable is not an error: an installation that has not run
     * bin/build-scroll-renditions.sh has only masters, and ArtUrl() then returns
     * exactly the URLs it always did. That is also what makes this change safe to
     * land before the generated files do.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function renditionManifest(): array
    {
        static $manifest = null;
        if ($manifest !== null) {
            return $manifest;
        }

        $manifest = [];
        $path     = (defined('DIR_ASSETS') ? DIR_ASSETS : '') . 'scrolls/renditions.json';
        if (!is_file($path)) {
            return $manifest;
        }

        $decoded = json_decode((string) @file_get_contents($path), true);
        if (is_array($decoded) && is_array($decoded['files'] ?? null)) {
            $manifest = $decoded['files'];
            self::$renditionMeta = array_diff_key($decoded, ['files' => true]);
        }

        return $manifest;
    }

    /** @var array<string,mixed> */
    private static array $renditionMeta = [];

    /**
     * The manifest's own top matter — printQuality, displayQuality, displayScale.
     * Populated by renditionManifest(), so reading it primes the same one-time load.
     *
     * @return array<string,mixed>
     */
    private static function renditionMeta(): array
    {
        self::renditionManifest();

        return self::$renditionMeta;
    }

    /**
     * The art size the partial currently being rendered should use.
     *
     * A static rather than a parameter because scroll_partial() is called from
     * INSIDE the order partials, which take no arguments of their own — there is
     * nothing to thread a size through. Render() sets it and restores the previous
     * value, so a nested render cannot leak a display size into a master print.
     *
     * The partials reach it through the scroll_art() helper at the foot of this
     * file rather than reading the static themselves.
     */
    private static string $artSize = self::ART_MASTER;

    public static function CurrentArtSize(): string
    {
        return self::$artSize;
    }

    public static function PartialPath(string $orderId): string
    {
        return DIR_TEMPLATE . 'revised-frontend/scroll/' . $orderId . '.tpl';
    }

    /*
     * ------------------------------------------------------------------------------
     * Layout data for the typeset engine.
     *
     * The engine runs in the browser and cannot see the plate it is typing on, so the
     * template hands it two things measured offline: where the type may run on this
     * exact certificate (free-space.json, as `data-sc-free` on .Award) and which cells
     * of each flourish are inked (ink-extents.json, as `data-sc-ink` on each flourish
     * <img>). Both are optional: an installation that has not run the builders gets
     * null and '' here, and the engine treats that as unconstrained.
     * ------------------------------------------------------------------------------
     */

    /**
     * Where free-space.json is read from when it is not the shipped file. Null means
     * assets/scrolls/free-space.json. Tests point it at a fixture, because the shipped
     * manifest is a generated artefact and a unit test must not depend on its numbers.
     */
    public static ?string $freeSpacePathOverride = null;

    private static function freeSpacePath(): string
    {
        return self::$freeSpacePathOverride
            ?: ((defined('DIR_ASSETS') ? DIR_ASSETS : '') . 'scrolls/free-space.json');
    }

    private static function inkExtentsPath(): string
    {
        return (defined('DIR_ASSETS') ? DIR_ASSETS : '') . 'scrolls/ink-extents.json';
    }

    /** @var array<string, array<string, mixed>|null> parsed free-space manifests, by path */
    private static array $freeSpaceManifests = [];

    /**
     * free-space.json, parsed once per process. Absent, unreadable or not JSON is
     * null, not an error: the file is generated, and a certificate with no profile is
     * still a certificate. Keyed by path so a test that swaps the override reads the
     * file it named.
     *
     * @return array<string, mixed>|null
     */
    private static function freeSpaceManifest(): ?array
    {
        $path = self::freeSpacePath();
        if (array_key_exists($path, self::$freeSpaceManifests)) {
            return self::$freeSpaceManifests[$path];
        }

        $manifest = null;
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded)) {
                $manifest = $decoded;
            }
        }

        return self::$freeSpaceManifests[$path] = $manifest;
    }

    /**
     * One manifest entry as two int lists of the same length, or null if it is not
     * that. A half-formed entry is treated as absent rather than trusted: a profile
     * whose L and R disagree about how many bands there are has no meaning band by
     * band, and the engine would be handed edges that belong to different rows.
     *
     * @return array{L: list<int>, R: list<int>}|null
     */
    private static function freeSpaceEntry(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_array($entry['L'] ?? null) || !is_array($entry['R'] ?? null)) {
            return null;
        }

        // intval() would turn a non-numeric value into 0 — a plausible edge — so one is
        // treated as the entry being absent instead.
        foreach ([$entry['L'], $entry['R']] as $edges) {
            foreach ($edges as $edge) {
                if (!is_int($edge) && !is_float($edge) && !(is_string($edge) && is_numeric($edge))) {
                    return null;
                }
            }
        }

        $left  = array_map('intval', array_values($entry['L']));
        $right = array_map('intval', array_values($entry['R']));

        return $left !== [] && count($left) === count($right) ? ['L' => $left, 'R' => $right] : null;
    }

    /**
     * The free interval the type may run in, per 25px band, for one certificate.
     * See spec section 7.1 for the format and how the manifest is built.
     *
     * A fixed order has one measured profile per order/variant/rank, keyed
     * "smith//5" or "owl/parchment/0". A custom scroll has no profile of its own: it
     * is a ground, a border and a numeral set composed, and the ink of each was
     * measured alone, so the free space is where all of them are clear — the
     * rightmost left edge and the leftmost right edge, band by band. A component with
     * no entry is skipped rather than counted as blocked: the manifest only lists
     * what it measured, and "none" is not a border to measure. If nothing at all is
     * known the answer is null, which the engine reads as unconstrained.
     *
     * A band a component does not cover is unconstrained BY THAT COMPONENT, so a
     * shorter profile never truncates a longer one.
     *
     * `$manifest` is for tests; production passes nothing and gets the shipped file.
     *
     * @param  array<string, mixed>      $s         a BuildScroll() array
     * @param  array<string, mixed>|null $manifest
     * @return array{y0: int, step: int, L: list<int>, R: list<int>}|null
     */
    public static function FreeSpace(array $s, ?array $manifest = null): ?array
    {
        $manifest ??= self::freeSpaceManifest();
        if ($manifest === null) {
            return null;
        }

        $y0   = $manifest['y0'] ?? null;
        $step = $manifest['step'] ?? null;
        if (!is_numeric($y0) || !is_numeric($step) || (int) $step < 1) {
            return null;
        }

        $order = (string) ($s['order'] ?? '');
        $rank  = (int) ($s['rank'] ?? 0);
        if ($order === 'custom') {
            $recipe = is_array($s['recipe'] ?? null) ? $s['recipe'] : [];
            $ground = (string) ($recipe['ground'] ?? '');
            $border = (string) ($recipe['border'] ?? '');
            $set    = (string) ($recipe['rankSet'] ?? '');
            $keys   = array_values(array_filter([
                $ground === '' ? '' : 'ground/' . $ground,
                $border === '' ? '' : 'border/' . $border,
                $set === '' ? '' : 'rankset/' . $set . '/' . $rank,
            ], static fn (string $k): bool => $k !== ''));
            $source = $manifest['components'] ?? null;
        } else {
            $keys   = [$order . '/' . (string) ($s['variant'] ?? '') . '/' . $rank];
            $source = $manifest['configs'] ?? null;
        }

        if (!is_array($source)) {
            return null;
        }

        $left  = [];
        $right = [];
        $found = false;
        foreach ($keys as $key) {
            $entry = self::freeSpaceEntry($source[$key] ?? null);
            if ($entry === null) {
                continue;
            }
            $found = true;
            foreach ($entry['L'] as $band => $edge) {
                $left[$band] = isset($left[$band]) ? max($left[$band], $edge) : $edge;
            }
            foreach ($entry['R'] as $band => $edge) {
                $right[$band] = isset($right[$band]) ? min($right[$band], $edge) : $edge;
            }
        }

        return $found ? ['y0' => (int) $y0, 'step' => (int) $step, 'L' => $left, 'R' => $right] : null;
    }

    /**
     * FreeSpace() as the compact string `_text.tpl` puts in `data-sc-free`:
     * "<y0>,<step>|<L,L,…>|<R,R,…>". Empty when there is no profile, so the template
     * can omit the attribute with one test. All digits and separators, so it needs no
     * escaping.
     *
     * @param array<string, mixed>      $s
     * @param array<string, mixed>|null $manifest
     */
    public static function FreeSpaceAttr(array $s, ?array $manifest = null): string
    {
        $free = self::FreeSpace($s, $manifest);
        if ($free === null) {
            return '';
        }

        return $free['y0'] . ',' . $free['step'] . '|' . implode(',', $free['L']) . '|' . implode(',', $free['R']);
    }

    /** @var array<string, mixed>|null the `files` map of ink-extents.json */
    private static ?array $inkFiles = null;

    /**
     * ink-extents.json's per-file entries, read once per process. Missing or broken
     * is an empty map: no grids, which is the behaviour before the grids existed.
     *
     * @return array<string, mixed>
     */
    private static function inkFiles(): array
    {
        if (self::$inkFiles !== null) {
            return self::$inkFiles;
        }

        self::$inkFiles = [];
        $path           = self::inkExtentsPath();
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded) && is_array($decoded['files'] ?? null)) {
                self::$inkFiles = $decoded['files'];
            }
        }

        return self::$inkFiles;
    }

    /**
     * A flourish's ink grid as "32x32:" plus its 32 rows of 8 hex digits, which is
     * what `data-sc-ink` carries (spec section 7.2). '' when the file has no grid.
     *
     * The shape is checked rather than trusted: this lands in an attribute the engine
     * indexes by cell, and a short row would shift every cell after it.
     *
     * Takes a path with or without the `scrolls/` prefix — order `resources` carry
     * it, the manifest keys do not — and strips it exactly as scroll_resource() does.
     */
    public static function InkGrid(string $relative): string
    {
        $key  = preg_replace('#^scrolls/#', '', ltrim(trim($relative), '/')) ?? '';
        $grid = self::inkFiles()[$key]['grid'] ?? null;
        if (!is_array($grid) || ($grid['w'] ?? null) !== 32 || ($grid['h'] ?? null) !== 32) {
            return '';
        }

        $rows = is_array($grid['rows'] ?? null) ? array_values($grid['rows']) : [];
        if (count($rows) !== 32) {
            return '';
        }
        foreach ($rows as $row) {
            if (!is_string($row) || preg_match('/^[0-9a-f]{8}\z/', $row) !== 1) {
                return '';
            }
        }

        return '32x32:' . implode('', $rows);
    }

    /**
     * Certificate date, e.g. "13th May 2024". Empty for a missing/zero date so the
     * text layer draws its writing-line blank instead of "30th Nov -0001".
     */
    public static function FormatDate(string $date): string
    {
        if ($date === '' || str_starts_with($date, '0000')) {
            return '';
        }
        $ts = strtotime($date);
        if ($ts === false) {
            return '';
        }
        $day    = (int) date('j', $ts);
        $suffix = ($day % 100 >= 11 && $day % 100 <= 13)
            ? 'th'
            : ['th', 'st', 'nd', 'rd', 'th', 'th', 'th', 'th', 'th', 'th'][$day % 10];

        return $day . $suffix . date(' F Y', $ts);
    }

    /**
     * Expand the placeholders Arcanyst's flavour text carries.
     *
     * Its viewmodel did this before display, so transliterating the strings alone
     * would print the raw markup on the certificate. Two forms exist, both only in
     * zodiac:
     *
     *   <<ISSUER>>                    the issuer as it reads after "of" — a park's
     *                                 name, or "the Kingdom of the Wetlands"
     *   <<prefix|MONTH|suffix|else>>  prefix . month . suffix when a month is
     *                                 known, otherwise the else branch verbatim
     *
     * Month handling proper is a separate branch, so $month is normally null and
     * the else branch is taken — which is exactly what those branches were written
     * for ("for whole months", "You're a", "the"). An unrecognised << >> block is
     * left alone rather than guessed at; ScrollFlavourTest fails if one ever
     * reaches a certificate.
     */
    public static function ExpandFlavour(string $flavour, string $issuerName = '', ?string $month = null): string
    {
        if ($flavour === '' || !str_contains($flavour, '<<')) {
            return $flavour;
        }

        $flavour = str_replace('<<ISSUER>>', $issuerName, $flavour);

        return (string) preg_replace_callback(
            '/<<([^<>]*)>>/',
            static function (array $m) use ($month): string {
                $parts = explode('|', $m[1]);
                // prefix | MONTH | suffix | else
                if (count($parts) !== 4 || $parts[1] !== 'MONTH') {
                    return $m[0];
                }
                return $month === null || $month === ''
                    ? $parts[3]
                    : $parts[0] . $month . $parts[2];
            },
            $flavour
        );
    }

    /**
     * The highest ladder rank Scrollery attributes to a PARK when a grant names both a
     * park and a kingdom. Above it, the kingdom is named as issuer. See
     * IssuerScopeForRow().
     *
     * A Scrollery heuristic, NOT an ORK or Amtgard rule: nothing in the ORK records
     * which body granted an award, and no park ceiling exists anywhere in the
     * codebase (kingdom corpora set their own). 5 is the conservative line — beyond
     * it a grant is most likely the Crown's — and errs toward naming the kingdom,
     * which is never false about who stands behind an award, rather than toward a
     * park that may only have been the venue.
     */
    public const PARK_LADDER_RANK_CEILING = 5;

    /**
     * Which body a REPRINTED grant names as its issuer: 'park', 'kingdom', or '' when
     * the row names neither. The single rule behind the issuer name, the issuer title
     * and the issuer's arms, so those three cannot disagree.
     *
     * WHY IT IS NEEDED. at_park_id is where an award was GIVEN, not who gave it. The
     * grant forms record a park pick with its kingdom as well (Player::UpdateAward()
     * derives at_kingdom_id from the park), so
     * 215,548 grants carry both ids — including Crown honours handed out at a park
     * court: 4,358 ladder grants at rank 8-10 name a park. Naming the park first
     * printed "the Barony of <venue> presents" on a kingdom's Dragon 9.
     *
     * THE RULE, from what the row reliably carries (ParkId, KingdomId, Rank,
     * IsLadder / the resolved order — the ORK has no grantor column, and officer
     * history carries no dates, so "did the giver hold that park's office then"
     * cannot be answered):
     *
     *   - only a park  -> 'park';  only a kingdom -> 'kingdom';  neither -> ''.
     *   - both, on a LADDER above PARK_LADDER_RANK_CEILING -> 'kingdom'.
     *   - both, otherwise -> 'park'. A low ladder rank is the common park grant
     *     (88% of rank-1 ladder grants name a park), rank 0 says nothing, and a
     *     Custom Award at a park is overwhelmingly the park's own honour ("Shire
     *     Champion", "Order of the Facade") — so the venue is kept where the row
     *     gives no reason to doubt it.
     *
     * Reads ids, not names. A row that names only one body by NAME — a court run's
     * or the composer's — is BuildScroll()'s to resolve by that name.
     */
    public static function IssuerScopeForRow(array $awardRow): string
    {
        $parkId    = (int) ($awardRow['ParkId'] ?? 0);
        $kingdomId = (int) ($awardRow['KingdomId'] ?? 0);

        if ($parkId <= 0) {
            return $kingdomId > 0 ? 'kingdom' : '';
        }
        if ($kingdomId <= 0) {
            return 'park';
        }

        $isLadder = (int) ($awardRow['IsLadder'] ?? 0) === 1;
        if (!$isLadder) {
            // Every bespoke order is a ladder; AwardsForPlayer()'s IsLadder misses the
            // ones whose base award carries no is_ladder flag of its own.
            $order    = self::OrderForAwardRow($awardRow);
            $isLadder = $order !== null && $order['id'] !== 'custom';
        }

        return $isLadder && (int) ($awardRow['Rank'] ?? 0) > self::PARK_LADDER_RANK_CEILING ? 'kingdom' : 'park';
    }

    /**
     * Whether a CUSTOM-scroll certificate prints an ordinal ("with their second").
     *
     * True when the kingdom made the award a ladder (IsLadder — a rank-0 ladder keeps
     * its hand-write blank), when it was given at rank 2 or above (a second grant is
     * a sequence whatever the catalogue says), or when the officer explicitly chose a
     * rank in the composer ($explicitRank). A bare stored rank of 1 is NOT enough:
     * it is the grant form's default for a one-off honour.
     *
     * @param int $rank the clamped art rank BuildScroll() resolved
     */
    public static function CustomIsRanked(array $awardRow, int $rank, bool $explicitRank = false): bool
    {
        return (int) ($awardRow['IsLadder'] ?? 0) === 1
            || $rank > 1
            || ($explicitRank && $rank > 0);
    }

    /**
     * @param array $context Recognised keys include:
     *   - customName (string) the title an officer typed at print time. Honoured ONLY
     *     when the award resolves to a custom entry (Custom Award 94 / Custom Title
     *     246), where it beats the stored custom_name and the kingdomaward name;
     *     IGNORED entirely for every other award, whose name comes from the
     *     catalogue and is not the officer's to retype. Sanitised and capped here —
     *     see SanitiseCustomName() and CUSTOM_NAME_MAX_LENGTH.
     */
    public static function BuildScroll(array $awardRow, array $context): array
    {
        $order = self::OrderForAwardRow($awardRow);
        if ($order === null) {
            throw new InvalidArgumentException(
                'No certificate for award_id ' . (int) ($awardRow['AwardId'] ?? 0)
            );
        }

        $rawRank     = (int) ($awardRow['Rank'] ?? 0);
        $rank        = self::ClampRank($order, $rawRank);
        $ordinalRank = self::OrdinalRank($order, $rawRank);

        $variant = '';
        if ($order['variants'] !== []) {
            $requested = (string) ($context['variant'] ?? '');
            $variant = in_array($requested, $order['variants'], true)
                ? $requested
                : $order['variants'][0];
        }

        // Display text that arrives double-encoded (UTF-8 read as Windows-1252 and encoded
        // again: "â€œHeadâ€" for “Head”) is repaired as it becomes a certificate, never in
        // the database. Every user-supplied string below goes through it — see
        // ScrollText::RepairMojibake(), whose browser twin the composer applies to the
        // boxes an officer types in, so the preview and the print agree.
        $parkName = ScrollText::RepairMojibake(trim((string) ($awardRow['ParkName'] ?? '')));

        // The issuer line reads: "and" [the] [title] [of] / NAME.
        //
        // A PARK needs all of it. Park names are bare — "Mordengaard", "Granite Spyre";
        // only 1 of ~600 carries a rank word — so "and the Barony of / Mordengaard"
        // reads correctly. ORK stores the real word per park (ork_park.parktitle_id ->
        // ork_parktitle.title, defined per kingdom) and most parks are not baronies
        // (349 Freeholds, 274 Grand Duchies, ~90 Baronies), so the model passes the
        // true word in and Barony is only the floor.
        //
        // A KINGDOM supplies its own. Every kingdom name in the ORK is already a whole
        // phrase — "The Kingdom of the Wetlands", "The Empire of the Iron Mountains",
        // "The Freeholds of Amtgard", "The Celestial Kingdom" — so prepending an
        // article and rank word gives "and the Kingdom of The Kingdom of the Wetlands".
        // 159,768 ladder awards, 47% of them, are kingdom-issued.
        //
        // Arcanyst carried UseThe/UseOf for exactly this, toggled by hand per scroll.
        // Here the shape is known from the data, so they are derived instead — and an
        // explicit context value still overrides, which is what the create flow uses.
        //
        // issuerName, issuerTitle, useThe and useOf stay the stored form. What the
        // certificate sets in separate sizes — "and the Kingdom of" / "the" / "Wetlands"
        // — is split out of them by ScrollText::IssuerLines() into issuerLead,
        // issuerArticle and issuerPlace, below.
        //
        // WHICH body is IssuerScopeForRow()'s call when the row names both — a reprint,
        // whose park is where the award was given and not necessarily who gave it. A
        // row naming only one body by name (a court run, the composer) is that body.
        $kingdomName = ScrollText::RepairMojibake((string) ($awardRow['KingdomName'] ?? ''));
        $isPark      = $parkName !== ''
            && (trim($kingdomName) === '' || self::IssuerScopeForRow($awardRow) !== 'kingdom');
        $issuerName  = $isPark ? $parkName : $kingdomName;

        // The title is the officer's or the park's own, corrected before the model runs:
        // "Inactive" (a park status that leaked into ork_parktitle.title on 5 parks) reads
        // as empty, and an empty park title takes the Barony floor rather than printing
        // "and the Inactive of". ScrollText::IssuerTitle() holds both rules and the
        // browser's issuerLines() applies the same two, so the preview agrees.
        $issuerTitle = ScrollText::IssuerTitle(
            ScrollText::RepairMojibake(trim((string) ($context['issuerTitle'] ?? ''))),
            $isPark ? 'park' : 'kingdom'
        );

        // PROVENANCE — who this certificate is for and which body issued it.
        //
        // Nothing on the certificate draws these; they exist so a caller that records
        // the print (ScrollPrintLog::RecordPrint()) does not have to re-derive facts
        // this function already resolved, and cannot disagree with it about them.
        // Without them the print log answers neither "has this player already had a
        // scroll?" nor "which kingdoms actually use this module?" — and for a
        // composed scroll, which has no awards_id at all, mundaneId is the ONLY link
        // back to a person.
        //
        // Derived from the award row where there is one, overridable from context
        // where there is not — the same pattern issuerTitle / useThe / useOf already
        // follow. An award-backed print (Model_Scrollery::scroll_for_awards_id())
        // needs no context at all: MundaneId / ParkId / KingdomId are on the row.
        // Scrollery/compose builds its row out of $_GET and carries none of the
        // three, so its controller passes them in context.
        //
        // Park beats kingdom, matching Award::kingdom_for_grant_row(): this is the
        // body whose officers may print the grant (PrintPermission()) and whose bulk
        // list it appears on — the place it was GIVEN, the narrower of the two ids.
        // Most park-given grants carry at_kingdom_id as well (the grant forms record
        // the park's kingdom alongside it), so "both set" is the ordinary park grant,
        // not a kingdom one. The body the certificate NAMES is a different question —
        // see IssuerScopeForRow() — and can be the kingdom on a park-given grant.
        $rowParkId    = (int) ($awardRow['ParkId'] ?? 0);
        $rowKingdomId = (int) ($awardRow['KingdomId'] ?? 0);
        $scopeType    = $rowParkId > 0 ? 'park' : ($rowKingdomId > 0 ? 'kingdom' : '');
        $scopeId      = $rowParkId > 0 ? $rowParkId : $rowKingdomId;

        // A zero is "the row does not say", not "the row says zero" — 120,284 award
        // rows carry neither scope id — so the fallback tests the VALUE, not just key
        // presence. ?? would keep a present-but-zero row value and never reach context.
        if ($scopeType === '') {
            $fromContext = (string) ($context['scopeType'] ?? '');
            $scopeType   = in_array($fromContext, ['park', 'kingdom'], true) ? $fromContext : '';
            $scopeId     = $scopeType === '' ? 0 : (int) ($context['scopeId'] ?? 0);
        }

        $mundaneId = (int) ($awardRow['MundaneId'] ?? 0);
        if ($mundaneId <= 0) {
            $mundaneId = (int) ($context['mundaneId'] ?? 0);
        }

        $useThe      = (bool) ($context['useThe'] ?? $isPark);
        $useOf       = (bool) ($context['useOf'] ?? $isPark);
        $issuerLines = ScrollText::IssuerLines($issuerTitle, $issuerName, $useThe, $useOf, $isPark ? 'park' : 'kingdom');

        // Only the custom scroll composes its own art; every other order's layers
        // are fixed by its partial.
        $recipe = $order['id'] === 'custom'
            ? self::NormaliseRecipe(is_array($context['recipe'] ?? null) ? $context['recipe'] : [])
            : [];

        $design = self::NormaliseDesign(is_array($context['design'] ?? null) ? $context['design'] : []);

        // A requested Custom Border is honoured only where the order's art can lose its
        // frame; elsewhere it is silently ignored, so a hand-edited URL cannot ask for it.
        $customBorder = null;
        if ($design['customBorder']) {
            $rule = self::CustomBorderRule((string) $order['id'], $rank, $variant, $recipe);
            if ($rule !== null) {
                // Match mode blends the knot through each pass's own style. A knot whose
                // band is screened (owl cyanotype, custom on a dark ground — see
                // PassesScreen(); mask's glow is not, its band is multiply) cannot draw
                // a near-black colour: screen(black, ground) is the ground, so the band
                // and its outlines vanish and the knot reads as dashes. Draw those
                // exact instead, and say so, so the builder can tell the officer.
                // Match blending was tuned on the Jovious knot's own passes; the generated
                // styles always print in their exact colours.
                if ($design['knotStyle'] !== 1) {
                    $design['matchStyle'] = false;
                }
                $fallback = $design['matchStyle']
                    && self::PassesScreen($rule['passes'])
                    && (self::RelativeLuminance($design['color1']) < self::MATCH_SCREEN_MIN_LUMINANCE
                        || self::RelativeLuminance($design['color2']) < self::MATCH_SCREEN_MIN_LUMINANCE);
                if ($fallback) {
                    $design['matchStyle'] = false;
                }
                $customBorder = [
                    'color1'        => $design['color1'],
                    'color2'        => $design['color2'],
                    'matchStyle'    => $design['matchStyle'],
                    'matchFallback' => $fallback,
                    'knotStyle'     => $design['knotStyle'],
                    'passes'        => $rule['passes'],
                    'ground'        => $rule['ground'],
                ];
            }
        }

        // The design handed back (and logged) is what was DRAWN, not what was asked for:
        // a border the order cannot lose is not a border the certificate has.
        $design['customBorder'] = $customBorder !== null;
        $design['matchStyle']   = $customBorder !== null && $design['matchStyle'];

        // Every set of arms the caller looked up, by source; '' where there are none.
        // Only a multi-arms layout or the stamp reads them. The layout and the stamp are
        // resolved against what is on file here, so the design logged is what drew.
        $arms = ['kingdom' => '', 'park' => '', 'persona' => ''];
        foreach (array_keys($arms) as $source) {
            $arms[$source] = (string) ($context['heraldryArms'][$source] ?? '');
        }
        $design['heraldryLayout'] = self::ResolveHeraldryLayout(
            $design['heraldryLayout'],
            array_map(static fn (string $u): bool => $u !== '', $arms),
            $design['drawIn'] !== ''
        );
        // The stamp is the issuing body's own arms under the signature — the body the
        // certificate names, which on a reprint can be the kingdom of a park-given
        // grant. Seals already puts the park's there, so the two never draw together.
        $stamp = $design['heraldryStamp'] && $design['heraldryLayout'] !== 'seals' && $scopeType !== ''
            ? $arms[$parkName === '' && trim($kingdomName) === '' ? $scopeType : ($isPark ? 'park' : 'kingdom')]
            : '';
        $design['heraldryStamp'] = $stamp !== '';

        // Top centre: the chosen source on a single layout, the recipient's arms on the
        // two that move the kingdom and park elsewhere, and nothing on overlap, whose
        // pair _heraldry.tpl draws from heraldryArms.
        $heraldry = match (true) {
            $design['drawIn'] !== ''                                    => '',
            in_array($design['heraldryLayout'], ['flank', 'seals'], true) => $arms['persona'],
            $design['heraldryLayout'] === 'overlap'                     => '',
            default                                                     => (string) ($context['heraldry'] ?? ''),
        };

        return [
            'mundaneId'   => max(0, $mundaneId),
            'scopeType'   => $scopeType,
            'scopeId'     => max(0, $scopeId),
            'order'       => $order['id'],
            // The ART rank. Every order partial keys its numeral off this, so it stays
            // clamped to what the plates actually ship. See OrdinalRank() for why the
            // word beside it is written from a different number.
            'rank'        => $rank,
            'ordinalRank' => $ordinalRank,
            'ordinalWord' => self::OrdinalWord($ordinalRank),
            // A blank ordinal is an invitation to write the rank in by hand. That is right
            // for a ladder — including one recorded at rank 0, which 292 of Walker in the
            // Middle's 379 grants are — and wrong for a Knighthood, which has no ordinal to
            // write. Every bespoke order is a ladder, so they are excluded from the question
            // entirely rather than made to depend on a column their synthesised rows do not
            // carry: controller.Scrollery and controller.ScrolleryAjax build an award row
            // out of $_GET/$_POST with no IsLadder key, and a blank Griffon at rank 0 is
            // exactly the hand-writing case. The (int) cast is load-bearing — IsLadder
            // arrives from Yapo as the raw column value ('1'/'0'/null), so a strict === 1
            // would be false for every ladder and invert the rule.
            //
            // A CUSTOM award is ranked only when something says it is a sequence: the
            // kingdom made it a ladder (IsLadder), it was given at rank 2+, or the
            // officer chose a rank in the composer (context rankExplicit). A stored
            // rank of 1 alone is not enough — 4,726 Custom Award grants sit at rank 1,
            // most of them one-off honours the grant form defaulted, and "with their
            // first / Shire Champion" reads as if a second were coming. See
            // CustomIsRanked().
            'ranked'      => $order['id'] !== 'custom'
                || self::CustomIsRanked($awardRow, $rank, !empty($context['rankExplicit'])),
            'variant'     => $variant,
            'title'       => ScrollText::RepairMojibake(self::ResolveTitle($awardRow, (string) ($context['customName'] ?? ''))),
            // Introduces the title on the two custom entries, where 'ranked' is false and
            // the ordinal phrase above renders nothing. '' everywhere else, so the two can
            // never both appear. array_key_exists, not ??, because '' is a legitimate
            // override meaning "print no phrase" and must not fall back to the default.
            // See TitlePhrase().
            'titlePhrase' => ScrollText::RepairMojibake(self::TitlePhrase(
                $awardRow,
                array_key_exists('titlePhrase', $context)
                    ? (string) $context['titlePhrase']
                    : self::PHRASE_UNSET
            )),
            'player'      => ScrollText::RepairMojibake((string) ($context['player'] ?? '')),
            'pronoun'     => ScrollText::RepairMojibake((string) ($context['pronoun'] ?? 'their')),
            'reason'      => ScrollText::RepairMojibake((string) ($awardRow['Note'] ?? '')),
            'date'        => self::FormatDate((string) ($awardRow['Date'] ?? '')),
            'givenBy'     => ScrollText::RepairMojibake((string) ($awardRow['GivenBy'] ?? '')),
            'issuerTitle' => $issuerTitle,
            'issuerName'  => $issuerName,
            'useThe'      => $useThe,
            'useOf'       => $useOf,
            // The display split of the four keys above, which are left as stored. A
            // template that draws the issuer in parts reads these. The flavour text
            // gets ScrollText's "phrase" instead (see below), not these parts.
            'issuerLead'    => $issuerLines['lead'],
            'issuerArticle' => $issuerLines['article'],
            'issuerPlace'   => $issuerLines['place'],
            'heraldry'    => $heraldry,
            'heraldryLayout' => $design['heraldryLayout'],
            'heraldryArms'   => $design['heraldryLayout'] === 'single' ? [] : $arms,
            'heraldryStamp'  => $stamp,
            'heraldryDrawIn' => $design['drawIn'],
            'flavour'     => self::ExpandFlavour(
                (string) ($order['flavour'][(string) $rank] ?? ''),
                // "a shining star of <<ISSUER>>" wants the issuer as it reads after "of":
                // a park's name as stored, a kingdom as "the Kingdom of the Wetlands".
                // The stored kingdom name alone gave "star of The Kingdom of the Wetlands",
                // and the composer's split name gave "star of the Wetlands".
                $issuerLines['phrase'],
                $context['month'] ?? null
            ),
            'primary'     => $order['primary'],
            'secondary'   => $order['secondary'],
            'resources'   => $order['resources'],
            'recipe'       => $recipe,
            'design'       => $design,
            // Every order takes the ribbon; only a ticked design asks for it.
            'customRibbon' => $design['customRibbon'] ? $design['ribbonColor'] : null,
            'customBorder' => $customBorder,
        ];
    }

    /**
     * What a print logs in recipe_json: the custom recipe's keys at the top level (as
     * ever) plus a 'design' key ONLY when the drawn design differs from the default, so
     * a print that chose nothing logs exactly what it did before designs existed.
     *
     * @param array<string, mixed> $scroll a BuildScroll() result
     * @return array<string, mixed>
     */
    public static function PrintRecipe(array $scroll): array
    {
        $recipe = is_array($scroll['recipe'] ?? null) ? $scroll['recipe'] : [];
        $design = $scroll['design'] ?? null;
        if (is_array($design) && $design !== self::DEFAULT_DESIGN) {
            $recipe['design'] = $design;
        }
        return $recipe;
    }

    /**
     * The certificate is the whole 8.5 x 11in sheet: the 2550 x 3300 canvas maps to
     * the paper edge to edge, on every surface (print, the render page, the composer's
     * preview, multi-up cells, trim mode). What used to be a 0.25in white page margin
     * around the art is now the order's own ground, carried out to the sheet edge, with
     * the composed certificate drawn SHEET_SCALE of full size and centred on it.
     *
     * The numbers: at 0.97 the certificate's own edge sits 38px (0.13in) in from the
     * sides and 50px (0.17in) from the top and bottom, and the knotwork's outer edge
     * lands about 0.43in from the paper where it used to land about 0.54in. A printer
     * that cannot reach the edge of the sheet (most leave 0.16 to 0.25in unprinted)
     * clips only that outer band of ground; nothing the certificate composed is out
     * there to lose.
     */
    public const SHEET_SCALE = 0.97;

    /**
     * Bumped whenever Sheet()'s markup changes, so Render()'s cache cannot serve a
     * certificate wrapped the old way. Sheet() lives in this class, not in a .tpl, so
     * partialGeneration() would never notice it move.
     */
    private const SHEET_VERSION = 2;

    /**
     * Wrap one composed certificate in its sheet.
     *
     * Two layers. Behind: a full-size copy of the certificate's ground — every layer an
     * order partial tags data-sc-ground, in document order, so a ground built of more
     * than one plate (a parchment under a wash, a soft-light plate) stacks the same way
     * here as it does in the certificate. In front: the certificate itself, scaled about
     * the centre. Only the backdrop's outer band ever shows.
     *
     * The WHOLE certificate is scaled, ground included, rather than everything above
     * the ground: jovious, flame, zodiac and warrior 10 paint their frame INTO the ground
     * plate, and scaling the layers over an unscaled plate would pull their knot and
     * heraldry off the painted frame. The backdrop's copy is unscaled, but its frame (90
     * or more px in from its edge) is covered: the scaled certificate starts at 38px.
     *
     * A certificate with no tagged ground gets an empty backdrop, so its band is white,
     * which is how it looked before; every shipping order does tag one.
     */
    public static function Sheet(string $certificate): string
    {
        preg_match_all('/<img\b(?=[^>]*\sdata-sc-ground\b)[^>]*>/i', $certificate, $m);
        $ground = implode('', $m[0]);

        return '<div class="sc-paper" style="--sc-paper-scale:' . self::SHEET_SCALE . ';">'
            . '<div class="sc-paper-bleed" aria-hidden="true">' . $ground . '</div>'
            . '<div class="sc-paper-trim">' . $certificate . '</div>'
            . '</div>';
    }

    /**
     * Render one certificate's markup. `$s` is the name every partial binds to.
     *
     * A missing partial file is a deploy/packaging fault, not a user error, and a
     * bulk run may be 200 certificates deep when it surfaces — so it degrades to a
     * visible placeholder and the rest of the batch still prints. A scroll with no
     * order at all is a programmer error and still throws.
     */
    public static function Render(array $s, string $artSize = self::ART_MASTER): string
    {
        $orderId = (string) ($s['order'] ?? '');
        if ($orderId === '') {
            throw new RuntimeException('Scroll::Render() called with no order');
        }

        $path = self::PartialPath($orderId);
        if (!is_file($path)) {
            return '<div xmlns="http://www.w3.org/1999/xhtml"'
                . ' style="display:flex;align-items:center;justify-content:center;'
                . 'width:2550px;height:3300px;border:8px dashed #999;box-sizing:border-box;'
                . 'font:64px/1.4 serif;color:#666;text-align:center;padding:200px;">'
                . 'This certificate could not be printed: its artwork is missing from this'
                . ' installation (' . scroll_e($orderId) . ').'
                . '</div>';
        }

        $cacheKey = self::renderCacheKey($s, $artSize);
        $cached   = self::cacheGet($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        // Restored rather than reset: a partial that renders another scroll inside
        // itself must not silently change this one's plate size.
        $previousSize  = self::$artSize;
        self::$artSize = in_array($artSize, self::ART_SIZES, true) ? $artSize : self::ART_MASTER;

        // $art stays the bare base, byte-for-byte what every partial already binds
        // to. A partial that wants the rendition for the size in force calls
        // scroll_art() instead; one that has not been converted yet keeps drawing
        // masters, which is correct rather than broken.
        $art = self::ArtBase();
        ob_start();
        try {
            include $path;
            $html = self::Sheet((string) ob_get_clean());
        } finally {
            self::$artSize = $previousSize;
        }

        self::cachePut($cacheKey, $html);

        return $html;
    }

    /**
     * How long a composed certificate stays cached. One hour: long enough that a
     * bulk run's reprint, a re-paginate and a "that one came out wrong, print it
     * again" are all hits, short enough that nothing is stale for a working day.
     */
    public const RENDER_CACHE_TTL = 3600;

    /**
     * Refuse to cache anything approaching memcached's 1 MB per-item limit.
     *
     * An oversized set() fails SILENTLY — no exception, no false that anything
     * checks — so a page-sized entry would look cached and never be. That is also
     * exactly why this cache is per CERTIFICATE and never per page: 200 certificates
     * is megabytes, one certificate is kilobytes.
     */
    private const RENDER_CACHE_MAX_BYTES = 900000;

    /**
     * The cache key for one composed certificate.
     *
     * `$s` IS the whole input. Render() is a pure function of it and the partial
     * files, so hashing it wholesale is both the cheapest correct key and the only
     * one that cannot forget a field: the recipe, the variant, the resolved pronoun
     * (including a per-print override), the custom name and the title phrase are all
     * inside it, so two prints that differ in any of them cannot collide. A key
     * hand-assembled from awards_id + variant would have made a reprint with a
     * different recipe serve the first one's markup.
     *
     * The partial generation stamp is the second half. Markup composed before a
     * deploy that edits a .tpl must not survive it, and the .tpl files are the other
     * input Render() has.
     *
     * ⚠️ NO VIEWER IS IN THIS KEY, AND NONE MAY BE. That is safe only because `$s`
     * carries no authority decision: by the time Render() sees it, the (viewer,
     * award) gate in Scroll::PrintPermission() has already said yes, and
     * that gate is deliberately never cached on anything less than the pair. This
     * caches the ARTEFACT, not the permission to have it.
     */
    private static function renderCacheKey(array $s, string $artSize): string
    {
        return hash('sha256', (string) json_encode([
            'art'  => in_array($artSize, self::ART_SIZES, true) ? $artSize : self::ART_MASTER,
            'tpl'  => self::partialGeneration(),
            /*
             * The ARTWORK's generation, which is not the templates'. Redrawing a plate
             * changes no .tpl, so partialGeneration() does not move and the cached HTML
             * keeps serving the URL it was built with. That is how a corrected
             * owl/rank_9 stayed invisible after the file on disk was already right.
             * The manifest is rewritten by bin/build-scroll-renditions.sh on every art
             * change — and its `sha` entries are what ArtUrl() now puts in the URL —
             * so its own mtime is the right stamp for "the art moved".
             */
            'gen'  => self::artGeneration(),
            /*
             * The LAYOUT data's generation. `data-sc-free` and `data-sc-ink` are baked
             * into the cached markup from free-space.json and ink-extents.json, and
             * regenerating either changes no template, no art and no input, so neither
             * stamp above moves. Without this a recalibrated profile would reach the
             * browser only as each certificate's cache entry expired.
             */
            'layout' => self::layoutGeneration(),
            /* Sheet()'s wrapper is in this class, not a template; see SHEET_VERSION. */
            'sheet' => self::SHEET_VERSION,
            'data' => $s,
        ]));
    }

    /** renditions.json's mtime: the stamp that moves when the artwork does. */
    private static function artGeneration(): int
    {
        static $stamp = null;
        if ($stamp !== null) {
            return $stamp;
        }

        $mtime = @filemtime((defined('DIR_ASSETS') ? DIR_ASSETS : '') . 'scrolls/renditions.json');
        $stamp = $mtime === false ? 0 : $mtime;

        return $stamp;
    }

    /** @var array{0: string, 1: string}|null [free-space path, stamp] */
    private static ?array $layoutStamp = null;

    /**
     * The mtimes of free-space.json and ink-extents.json, as "free|ink": the stamp
     * that moves when the layout data does. 0 stands for a file that is not there,
     * so a missing manifest is a stable key rather than an error.
     *
     * Taken once per process, like artGeneration(), and remembered with the path it
     * was taken for so that pointing $freeSpacePathOverride at another file cannot be
     * answered from the old one.
     */
    private static function layoutGeneration(): string
    {
        $free = self::freeSpacePath();
        if (self::$layoutStamp !== null && self::$layoutStamp[0] === $free) {
            return self::$layoutStamp[1];
        }

        $mtime = static function (string $path): int {
            $t = @filemtime($path);

            return $t === false ? 0 : $t;
        };
        $stamp = $mtime($free) . '|' . $mtime(self::inkExtentsPath());

        self::$layoutStamp = [$free, $stamp];

        return $stamp;
    }

    /**
     * The newest mtime across every scroll partial, memoised per process.
     *
     * One directory scan per request buys a key that invalidates itself on deploy.
     * A per-order stamp would be cheaper still and would be wrong: an order partial
     * pulls in the shared `_border.tpl` / `_text.tpl` / `_heraldry.tpl` layers, so
     * editing a shared one must invalidate all sixteen.
     */
    private static function partialGeneration(): int
    {
        static $stamp = null;
        if ($stamp !== null) {
            return $stamp;
        }

        $stamp = 0;
        foreach (glob(DIR_TEMPLATE . 'revised-frontend/scroll/*.tpl') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime > $stamp) {
                $stamp = $mtime;
            }
        }

        return $stamp;
    }

    /**
     * GhettoCache, or nothing at all.
     *
     * Never throws and never fails a render: memcached may be absent (the unit-test
     * bootstrap stubs the extension with a get() that always misses), and a cache
     * that is down must cost a rebuild, not a blank certificate.
     */
    private static function cacheGet(string $key): ?string
    {
        $cache = Ork3::$Lib->ghettocache ?? null;
        if (!is_object($cache)) {
            return null;
        }

        try {
            $hit = $cache->get('Scroll.Render', $key, self::RENDER_CACHE_TTL);
        } catch (Throwable $e) {
            return null;
        }

        return is_string($hit) ? $hit : null;
    }

    private static function cachePut(string $key, string $html): void
    {
        if ($html === '' || strlen($html) > self::RENDER_CACHE_MAX_BYTES) {
            return;
        }

        $cache = Ork3::$Lib->ghettocache ?? null;
        if (!is_object($cache)) {
            return;
        }

        try {
            $cache->cache('Scroll.Render', $key, $html);
        } catch (Throwable $e) {
            // A cache write failing is not a print failing.
        }
    }

    /**
     * Possessive from a free-text pronoun string.
     *
     * Free text is subject/object — "he/him", "she/her", "they/them" — and the
     * certificate needs the POSSESSIVE. Reading the second token gives "him", so the
     * certificate would say "with him third". Match the LEADING token against the
     * known subjects instead.
     *
     * Longest subject first, because "e/ey" and "ze/zie" are themselves slash-joined
     * and would otherwise lose to the bare "e" and "ze" they begin with.
     *
     * BOTH SIDES ARE NORMALISED before matching — see NormalisePronounText(). The
     * match used to require an exact string or a bare `subject/` prefix, so the two
     * commonest shapes people actually type missed: "she / her" (spaces around the
     * slash) and "They." (trailing punctuation) both fell through to "their",
     * silently, for a recipient who had stated otherwise. "He/Him." already worked —
     * the `he/` prefix test never looked past the slash — so the punctuation half of
     * this only ever bit slash-less values.
     *
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     */
    public static function PossessiveFromFreetext(string $freetext, array $pronounRows): string
    {
        $text = self::NormalisePronounText($freetext);
        if ($text === '') {
            return '';
        }

        $subjects = [];
        foreach ($pronounRows as $row) {
            // The stored subjects are normalised the same way rather than merely
            // lowercased, so the two sides can never disagree about a space.
            $subject = self::NormalisePronounText((string) ($row['Subject'] ?? ''));
            if ($subject !== '') {
                $subjects[$subject] = (string) ($row['Possessive'] ?? '');
            }
        }
        uksort($subjects, static fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($subjects as $subject => $possessive) {
            if ($text === $subject || str_starts_with($text, $subject . '/')) {
                return $possessive;
            }
        }

        return '';
    }

    /**
     * A free-text pronoun string reduced to the form the subject table is in.
     *
     * Lowercased; whitespace runs collapsed to one space and then removed from
     * either side of a slash ("she / her" -> "she/her"); leading and trailing
     * punctuation trimmed ("They." -> "they", "(he/him)" -> "he/him").
     *
     * The slash itself is NEVER removed — the pronoun table's own subjects include
     * "e/ey" and "ze/zie", and the prefix rule in PossessiveFromFreetext() depends
     * on it.
     */
    public static function NormalisePronounText(string $raw): string
    {
        $text = mb_strtolower(trim($raw));
        // \s and the non-breaking space people paste out of documents.
        $text = (string) preg_replace('/[\s\x{00a0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\/\s*/u', '/', $text);

        return trim($text, " \t\n\r\0\x0B.,;:!?\"'()[]{}<>");
    }

    /** Server-side twin of the create-tool's `<input maxlength>` on the override field. */
    public const PRONOUN_OVERRIDE_MAX_LENGTH = 20;

    /** The width of ork_mundane.pronoun_freetext — the profile door's own input cap. */
    public const PRONOUN_FREETEXT_MAX_LENGTH = 40;

    /**
     * Resolve a per-print pronoun override — free text a human typed into a box,
     * not a closed vocabulary. It goes through the exact same subject/object ->
     * possessive resolution PossessiveFromFreetext() gives a stored
     * pronoun_freetext value, so the certificate cannot print "with he/him
     * third" through the override door after the profile door was closed
     * against exactly that.
     *
     * A typed value that matches no known subject — "his", "eir", or any
     * neopronoun possessive that is not itself a subject in ork_pronoun — is
     * already a possessive word, so it passes through unresolved rather than
     * being discarded.
     *
     * An unmatched value that still contains a "/" is different: that shape is
     * an officer typing a pronoun SET ("ze/zir"), not a single possessive word,
     * and a set printed on the certificate is the same class of error the
     * table match above exists to prevent — just for a set ork_pronoun does
     * not carry ("ze/zie" resolves to "hir" via the table; "ze/zir" cannot,
     * because no such row exists — a data gap, not a logic one; the fix is a
     * row in ork_pronoun, not more parsing here). The token after the FIRST
     * slash is the best guess for the subject/object[/possessive] shapes
     * people actually type: "ze/zir" -> "zir", correct for that set. If
     * nothing usable survives the split (e.g. the value is only slashes),
     * fall back to "their" rather than print a fragment.
     *
     * Capped at the same length the create-tool's own input enforces
     * client-side: a client-side cap is not a server-side guarantee, and this
     * value reaches a printed certificate. Lowercased unconditionally — every
     * inferred pronoun is already lowercase, and "with His third" is wrong
     * mid-sentence, so the override cannot be the one path that prints a
     * capital.
     *
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     */
    public static function ResolvePronounOverride(string $raw, array $pronounRows): string
    {
        return self::ResolvePossessive($raw, $pronounRows, self::PRONOUN_OVERRIDE_MAX_LENGTH);
    }

    /**
     * How long a minted print token stays good.
     *
     * FIVE MINUTES, and the reasoning is worth keeping. The token exists so a
     * headless renderer, an archiver or a PDF sidecar can fetch Scrollery/render
     * without a session — it is a hand-off from a page that has ALREADY passed the
     * per-(viewer, award) gate, not a second way to earn permission. The whole
     * hand-off is a fetch that starts immediately, so anything longer is a window
     * with no use for it. Long enough to survive a slow rasteriser and a retry;
     * short enough that a token in an access log or a Referer header is worthless
     * by the time anyone reads it.
     */
    public const PRINT_TOKEN_TTL = 300;

    /**
     * The token format's own version, so a future change to what is signed can be
     * rejected rather than silently mis-verified.
     */
    private const PRINT_TOKEN_VERSION = 'v1';

    /**
     * A short-lived signed grant to print an EXACT set of awards, as one viewer.
     *
     * ⚠️ NOT SINGLE-USE, deliberately. Recorded because it is the first thing a
     * reviewer will ask.
     *
     * Single use needs server-side state, and the surface it would guard is a GET:
     * Scrollery/render is refreshed, back-buttoned, prefetched by the browser, and
     * re-requested when a print dialog is cancelled and reopened. A one-shot token
     * turns every one of those into a denial an officer cannot explain. Against
     * that, replay buys an attacker nothing new — the token authorises exactly the
     * id set someone was already entitled to print, for at most five minutes, and
     * the print log records every fetch either way.
     *
     * If single use is later wanted, the shape is: add a random `jti` to the signed
     * payload, write it to memcached with PRINT_TOKEN_TTL on first verify, and
     * refuse a token whose jti is already present. That is a real change in
     * behaviour for refresh, so it should be a decision, not a tightening.
     *
     * THE ID SET IS PART OF THE SIGNATURE AND IS NOT CARRIED IN THE TOKEN. The
     * verifier re-derives it from the ids the request actually asks for, so a token
     * minted for awards 1,2,3 cannot be replayed against 1,2,3,4 — the signed
     * string differs and the MAC fails. Narrowing fails for the same reason, which
     * is stricter than it needs to be and is left that way: "this token is for this
     * run" is a rule with no edges.
     *
     * The viewer id and the expiry ARE carried, because a headless fetch has no
     * session to read an identity out of — the token is the identity.
     *
     * @param array<int, mixed> $awardsIds the exact ids this token may print
     */
    public static function MintPrintToken(array $awardsIds, int $viewerId, int $ttl = self::PRINT_TOKEN_TTL): string
    {
        // No configured secret, no tokens — see printTokenSecret().
        if ($viewerId <= 0 || self::printTokenSecret() === '') {
            return '';
        }

        $canonical = self::canonicalPrintIds($awardsIds);
        if ($canonical === '') {
            return '';
        }

        // $ttl is taken as given rather than clamped: a non-positive TTL mints a
        // token that is already expired, which is refused on arrival — fail-closed,
        // useless to a caller, and the only way to exercise the expiry branch in a
        // test without sleeping through it.
        $expires = time() + $ttl;
        $sig     = self::printTokenSignature($canonical, $viewerId, $expires);

        return self::PRINT_TOKEN_VERSION . '.' . $viewerId . '.' . $expires . '.' . $sig;
    }

    /**
     * Verify a print token against the ids the request is actually asking for.
     *
     * Returns the viewer the token speaks for, or 0 with a reason. A controller
     * uses it IN PLACE OF the session read, then runs the ordinary per-award
     * permission gate with that viewer id — the token says "this is who is asking",
     * never "let this through".
     *
     * Reasons are for logging, not for the requester: telling an unauthenticated
     * caller the difference between "expired" and "bad signature" is free
     * information about the secret.
     *
     * @param array<int, mixed> $awardsIds the ids the request carries
     * @return array{Valid: bool, ViewerId: int, Reason: string}
     */
    public static function VerifyPrintToken(string $token, array $awardsIds): array
    {
        $bad = static fn (string $why): array => ['Valid' => false, 'ViewerId' => 0, 'Reason' => $why];

        // Fail closed: with no configured secret every token is refused, rather than
        // checked against a key someone else could compute.
        if (self::printTokenSecret() === '') {
            return $bad('no-secret');
        }

        $parts = explode('.', trim($token));
        if (count($parts) !== 4 || $parts[0] !== self::PRINT_TOKEN_VERSION) {
            return $bad('malformed');
        }

        [, $viewer, $expires, $sig] = $parts;

        $viewerId = (int) $viewer;
        $expiry   = (int) $expires;
        // Only the CANONICAL decimal form of each number is accepted. " 7", "07"
        // and "7e2" all survive (int) as 7 and would otherwise let one grant be
        // presented under several spellings — the signature would still verify,
        // because it is recomputed from the parsed value, so this is the check that
        // makes the token's text and its meaning the same thing.
        if ((string) $viewerId !== $viewer || (string) $expiry !== $expires || $viewerId <= 0) {
            return $bad('malformed');
        }

        $canonical = self::canonicalPrintIds($awardsIds);
        if ($canonical === '') {
            return $bad('no-ids');
        }

        // The MAC is checked BEFORE the clock. An expired token and a forged one
        // must take the same path, and hash_equals is what keeps the comparison
        // constant-time.
        if (!hash_equals(self::printTokenSignature($canonical, $viewerId, $expiry), $sig)) {
            return $bad('bad-signature');
        }

        if ($expiry < time()) {
            return $bad('expired');
        }

        return ['Valid' => true, 'ViewerId' => $viewerId, 'Reason' => ''];
    }

    /**
     * The id set as one canonical string: unique, ascending, comma-joined.
     *
     * Sorted so the same SET signs identically however the caller ordered it —
     * a render URL's ids are a selection, not a sequence — and de-duplicated so
     * "1,1,2" and "1,2" cannot be two different grants for the same run.
     *
     * @param array<int, mixed> $awardsIds
     */
    private static function canonicalPrintIds(array $awardsIds): string
    {
        $ids = [];
        foreach ($awardsIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return '';
        }

        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);

        return implode(',', $ids);
    }

    /**
     * hmac_sha256 over `version|ids|viewer|expiry`, hex.
     *
     * The pipe-joined layout matters: every field is either digits or a
     * comma-joined digit list, so no value can contain the separator and shift a
     * boundary — "1,2|3" is unreachable, and with it the class of attack where two
     * different (ids, viewer) pairs produce one signed string.
     */
    private static function printTokenSignature(string $canonicalIds, int $viewerId, int $expires): string
    {
        return hash_hmac(
            'sha256',
            self::PRINT_TOKEN_VERSION . '|' . $canonicalIds . '|' . $viewerId . '|' . $expires,
            self::printTokenSecret()
        );
    }

    /**
     * The signing key, or '' when there is none — and '' DISABLES TOKENS.
     *
     * `SCROLL_PRINT_SECRET` in config is the ONLY source. A deployment that wants
     * print tokens must define one (any long random string; it never leaves the
     * server and rotating it only invalidates tokens minted in the last five
     * minutes). It must be stable across processes — never generated per request —
     * or PHP-FPM answering the render with a different worker than minted the token
     * breaks every token.
     *
     * FAILS CLOSED. There used to be a fallback key derived from DB_PASSWORD /
     * DB_USERNAME / DB_DATABASE; on any install still carrying config.dist.php's
     * placeholder credentials that key is public, and a token is an IDENTITY (see
     * Controller_Scrollery::print_viewer()), so a guessable key let anyone print as
     * anyone. With no constant, MintPrintToken() mints nothing and
     * VerifyPrintToken() refuses everything; the render route then falls back to
     * the session exactly as it did before tokens existed.
     */
    private static function printTokenSecret(): string
    {
        return self::printTokenSecretFromForTest(
            defined('SCROLL_PRINT_SECRET') ? (string) constant('SCROLL_PRINT_SECRET') : null
        );
    }

    /**
     * The secret-resolution rule on its own, so a test can pin "absent or blank
     * means no key" without a process that lacks the constant. Never derives one.
     */
    public static function printTokenSecretFromForTest(?string $configured): string
    {
        if ($configured === null || trim($configured) === '') {
            return '';
        }

        return $configured;
    }

    /**
     * THE possessive resolver. Both doors go through it, which is the point.
     *
     * The two doors used to disagree. A stored profile value that missed the
     * subject table fell straight to "their"; the SAME STRING typed into the
     * officer's override box got the post-slash fallback documented above. So
     * "ze/zir" on a recipient's own profile printed "their", while an officer
     * retyping it verbatim printed "zir" — the recipient's own statement about
     * themselves was the one the certificate ignored. There is no reading of that
     * which is correct, so there is now one function and no second opinion.
     *
     * $maxLength is each door's own input width, not a policy difference: the
     * override box is `maxlength=20` and ork_mundane.pronoun_freetext is
     * varchar(40). A client-side cap is not a server-side guarantee and this value
     * reaches a printed certificate, so it is re-applied here either way.
     *
     * Order, and why:
     *   1. the subject table — "he/him" -> "his";
     *   2. the post-slash token for a SET the table does not carry — "ze/zir" ->
     *      "zir", and "their" if nothing usable survives the split;
     *   3. otherwise the value itself, which for a slash-less string is already a
     *      possessive word ("his", "eir", a neopronoun that is not a subject row).
     *
     * Lowercased unconditionally — every inferred pronoun is already lowercase and
     * "with His third" is wrong mid-sentence, so neither door may be the one path
     * that prints a capital.
     *
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     */
    public static function ResolvePossessive(string $raw, array $pronounRows, int $maxLength): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $capped   = $maxLength > 0 ? mb_substr($trimmed, 0, $maxLength) : $trimmed;
        $resolved = self::PossessiveFromFreetext($capped, $pronounRows);
        if ($resolved !== '') {
            return mb_strtolower($resolved);
        }

        // Normalised BEFORE the split, so "ze / zir" and "ze/zir." reach the same
        // token the table lookup above already agreed to read.
        $normalised = self::NormalisePronounText($capped);
        if ($normalised === '') {
            return '';
        }

        if (str_contains($normalised, '/')) {
            $afterSlash = trim(explode('/', $normalised)[1] ?? '');

            return $afterSlash !== '' ? mb_strtolower($afterSlash) : 'their';
        }

        return mb_strtolower($normalised);
    }

    /**
     * The POSSESSIVE pronoun a recipient's certificate prints — the text layer
     * reads "with <her> third".
     *
     * Never blank: an empty value makes the sentence read "with third".
     *
     * This is an outright improvement on Arcanyst, where the pronoun was typed in
     * per recipient and defaulted to "their".
     *
     * Precedence: pronoun_id, then the custom-pronoun JSON "p" set, then
     * pronoun_freetext through ResolvePossessive(), then "their".
     *
     * @param array<string, mixed> $player a Player::GetScrollRecipient() row
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     *        the WHOLE ork_pronoun list, keyed by pronoun_id
     */
    public static function PossessiveForRecipient(array $player, array $pronounRows): string
    {
        $pronounId = (int) ($player['PronounId'] ?? 0);
        if ($pronounId > 0) {
            $possessive = self::possessiveForIds([$pronounId], $pronounRows);
            if ($possessive !== '') {
                return $possessive;
            }
        }

        // Custom pronouns are stored as {"s":[ids],"o":[ids],"p":[ids],...} — "p"
        // being the possessive set. Rare (66 players), but cheap to honour.
        $custom = (string) ($player['PronounCustom'] ?? '');
        if ($custom !== '') {
            $decoded = json_decode($custom, true);
            if (is_array($decoded) && !empty($decoded['p']) && is_array($decoded['p'])) {
                $ids = array_values(array_filter(array_map('intval', $decoded['p'])));
                if ($ids !== []) {
                    $possessive = self::possessiveForIds($ids, $pronounRows);
                    if ($possessive !== '') {
                        return $possessive;
                    }
                }
            }
        }

        // pronoun_freetext is populated by another branch; read it only if the key is
        // actually present, so this works either side of that merge.
        //
        // ResolvePossessive(), NOT a bare PossessiveFromFreetext() with a fall to
        // "their". This branch used to give up the moment the subject table
        // missed, while the officer's override box — the same free text, typed by
        // someone else — got a post-slash fallback. So a recipient whose profile
        // said "ze/zir" printed "their", and an officer retyping it verbatim printed
        // "zir". One resolver now serves both doors; the cap is this door's own
        // column width rather than the override input's maxlength.
        $freetext = trim((string) ($player['PronounFreetext'] ?? ''));
        if ($freetext !== '') {
            $possessive = self::ResolvePossessive(
                $freetext,
                $pronounRows,
                self::PRONOUN_FREETEXT_MAX_LENGTH
            );
            if ($possessive !== '') {
                return $possessive;
            }
        }

        return 'their';
    }

    /**
     * The possessive forms the composer's "pronoun" datalist offers, de-duplicated
     * and in table order (ork_pronoun.pronoun_id asc): rows 4 and 12 both give
     * "her", 2 and 11 both give "his".
     *
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     * @return list<string>
     */
    public static function PossessiveSuggestions(array $pronounRows): array
    {
        $seen = [];
        foreach ($pronounRows as $row) {
            $possessive = trim((string) ($row['Possessive'] ?? ''));
            if ($possessive !== '') {
                $seen[mb_strtolower($possessive)] = true;
            }
        }

        return array_keys($seen);
    }

    /**
     * @param int[] $ids
     * @param array<int, array{Subject:string, Possessive:string}> $pronounRows
     */
    private static function possessiveForIds(array $ids, array $pronounRows): string
    {
        foreach ($ids as $id) {
            $possessive = trim((string) ($pronounRows[$id]['Possessive'] ?? ''));
            if ($possessive !== '') {
                return $possessive;
            }
        }

        return '';
    }

    /**
     * Why a Court Planner line did not make it into a Scrollery print run. The
     * planner shows these verbatim, so they are written for the officer.
     */
    public const COURT_SKIP_UNPRINTABLE = "Scrollery can't print this award.";
    public const COURT_SKIP_NO_NAME     = 'This award has no name to print.';
    public const COURT_SKIP_NO_PLAYER   = 'The recipient could not be found.';

    /**
     * Which of a court's lines take part in a Scrollery print run, keyed by
     * CourtAwardId and in the order given (getCourtAwards()'s running order).
     *
     * Silently left out — these are not errors, they are simply not this run:
     *   - lines whose id is not in $wantedIds (when $wantedIds is non-empty);
     *   - lines whose ScrollStatus is no longer Court::SCROLL_SCROLLERY, because a
     *     peer moved the chip after the planner opened the print tab;
     *   - cancelled lines.
     * $wantedIds === [] means every line.
     *
     * @param array<int|string, array<string, mixed>> $courtLines getCourtAwards() lines
     * @param array<int, mixed> $wantedIds
     * @return array<int, array<string, mixed>>
     */
    public static function CourtRunLines(array $courtLines, array $wantedIds): array
    {
        $wanted = [];
        foreach ($wantedIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $wanted[$id] = true;
            }
        }

        $lines = [];
        foreach ($courtLines as $line) {
            $caId = (int) ($line['CourtAwardId'] ?? 0);
            if ($caId <= 0 || ($wanted !== [] && !isset($wanted[$caId]))) {
                continue;
            }
            if ((int) ($line['ScrollStatus'] ?? 0) !== Court::SCROLL_SCROLLERY
                || (string) ($line['Status'] ?? '') === 'cancelled'
            ) {
                continue;
            }
            $lines[$caId] = $line;
        }

        return $lines;
    }

    /**
     * Why a court line cannot print, checked in this order, or '' when it can:
     *   - its kingdomaward is not in the kingdom's printable catalog ($choice null)
     *     — COURT_SKIP_UNPRINTABLE;
     *   - it resolves to a blank title (CourtChoicePrintsAName() false) —
     *     COURT_SKIP_NO_NAME;
     *   - its recipient's player record is gone ($recipient null) —
     *     COURT_SKIP_NO_PLAYER.
     *
     * @param array<string, mixed>|null $choice    a CatalogChoices() entry
     * @param array<string, mixed>|null $recipient a ScrollQuery::ScrollRecipients() row
     */
    public static function CourtLineSkipReason(?array $choice, ?array $recipient): string
    {
        if ($choice === null) {
            return self::COURT_SKIP_UNPRINTABLE;
        }
        if (!self::CourtChoicePrintsAName($choice)) {
            return self::COURT_SKIP_NO_NAME;
        }
        if ($recipient === null) {
            return self::COURT_SKIP_NO_PLAYER;
        }

        return '';
    }

    /**
     * One court line -> the row BuildScroll() draws from. Pure, so the mapping is
     * pinned without a database (ScrolleryCourtLineTest).
     *
     * The award comes from the kingdom's catalog CHOICE, never from the line's own
     * text: AwardId and Name are the allowlist's, and OfficerRole is 'none' because
     * CatalogChoices() only ever returns non-officer rows — the same construction
     * compose() uses. The date is the court's (a line has none of its own). The
     * citation is Court::effectiveCitation() — the exact rule the commit path
     * publishes by: the typed public comment; else the rec's reason unless the
     * officer cleared the citation or the rec is Monarchy Only; then the publishing
     * gate, so a Monarchy Only reason saved as the typed comment never prints
     * either. Scrolls print BEFORE court, so without the inheritance most of them
     * would carry no citation at all.
     *
     * The issuer follows compose(): a park court names the park, a kingdom court
     * names the kingdom, and only that one name is set. MundaneId and IsLadder ride
     * along because BuildScroll() reads them for provenance and for whether a
     * Custom Award at rank 0 still draws a blank to write its level into.
     *
     * @param array<string, mixed> $line    a getCourtAwards() line
     * @param array<string, mixed> $choice  a CatalogChoices() entry
     * @param array<string, mixed> $court   Date, ParkId, KingdomId, ParkName, KingdomName
     * @return array<string, mixed>
     */
    public static function CourtLineRow(array $line, array $choice, array $court, string $givenBy): array
    {
        $parkId = (int) ($court['ParkId'] ?? 0);

        return [
            'AwardId'          => (int) ($choice['AwardId'] ?? 0),
            'OfficerRole'      => 'none',
            'KingdomAwardName' => (string) ($choice['Name'] ?? ''),
            'MundaneId'        => (int) ($line['MundaneId'] ?? 0),
            'Rank'             => (int) ($line['Rank'] ?? 0),
            'IsLadder'         => !empty($line['IsLadder']) ? 1 : 0,
            'Date'             => (string) ($court['Date'] ?? ''),
            'Note'             => Court::effectiveCitation(
                (string) ($line['PublicComment'] ?? ''),
                (bool) ($line['PublicCommentCleared'] ?? false),
                (string) ($line['RecReason'] ?? ''),
                (bool) ($line['RecMonarchyOnly'] ?? false)
            ),
            'GivenBy'          => $givenBy,
            'ParkId'           => $parkId,
            'KingdomId'        => (int) ($court['KingdomId'] ?? 0),
            'ParkName'         => $parkId > 0 ? (string) ($court['ParkName'] ?? '') : '',
            'KingdomName'      => $parkId > 0 ? '' : (string) ($court['KingdomName'] ?? ''),
        ];
    }

    /**
     * Whether a catalog choice, printed from a court line, would carry an award
     * name. THE one predicate behind both what the Court Planner offers as
     * Scrollery Print and the run's COURT_SKIP_NO_NAME, so the two cannot drift.
     *
     * Resolved the way BuildScroll() resolves the title it draws — the same row
     * CourtLineRow() builds, through ResolveTitle() and the mojibake repair — and
     * nothing on a court line changes that answer: the title depends only on the
     * choice's AwardId and Name. A Custom Award whose kingdomaward is blank or
     * still the ORK's "Custom Award" placeholder resolves to '' and so prints no
     * name.
     *
     * @param array<string, mixed> $choice a CatalogChoices() entry
     */
    public static function CourtChoicePrintsAName(array $choice): bool
    {
        $title = self::ResolveTitle(self::CourtLineRow([], $choice, [], ''));

        return trim(ScrollText::RepairMojibake($title)) !== '';
    }

    /**
     * Which of a kingdom's awards Scrollery can print, in picker group and order —
     * the per-row body behind Model_Scrollery::printable_award_choices(), DB-free so
     * a hand-built GetAwardList()-shaped fixture can exercise it directly (see
     * ScrolleryChoicesForAwardListTest).
     *
     * GetAwardList()'s LEFT JOIN from ork_kingdomaward to ork_award misses whenever
     * a kingdomaward's award_id points at nothing (archery's real grants live here,
     * under base award_id 0/94/131 — no ork_award row exists for those ids at all),
     * leaving BOTH AwardId and OfficerRole NULL on the row. OrderForAwardRow()
     * correctly stays open for that shape, or archery could never print — but that
     * also means it cannot tell an actual archery row apart from an unrelated
     * officer position whose base award has simply gone missing (kingdom 28 holds
     * two "Sheriff" kingdomaward rows: kingdomaward_id 4935 resolves to a real
     * award_id 70 with officer_role='park' and is correctly excluded; kingdomaward_id
     * 5028 points at award_id 163, for which no ork_award row exists, so it dangles
     * exactly like archery and — before this fix — was offered as a printable
     * custom scroll).
     *
     * The two rows sharing the SAME NAME is what tells them apart: any dangling row
     * whose name exactly matches a resolved sibling's is that same position, wearing
     * its cover. Checked against kingdom 28's real data, this rule catches all 23
     * officer positions there (including bare "Sheriff", which
     * Kingdom::awardNameLooksLikeOfficer()'s prefix-anchored regex misses), keeps
     * Warlord and Defender (whose resolved siblings carry officer_role='none' and
     * are real awards), and touches no archery row anywhere — no archery name has a
     * resolved officer sibling.
     *
     * @param array<int, array<string, mixed>> $awardListRows GetAwardList()'s response rows.
     * @return array<int, array{KingdomAwardId:int, AwardId:int, Name:string, Order:string, MaxRank:int, Variants:array}>
     */
    public static function CatalogChoices(array $awardListRows): array
    {
        $officerNames    = Award::officer_names_from($awardListRows);
        $pseudoLadderIds = Award::pseudoLadderKingdomAwardIds();

        $choices = [];
        foreach ($awardListRows as $row) {
            $name     = (string) ($row['KingdomAwardName'] ?? $row['kingdom_awardname'] ?? '');
            $dangling = ($row['AwardId'] ?? $row['award_id'] ?? null) === null;
            if ($dangling && Award::is_dangling_row_an_officer($name, $officerNames)) {
                continue;
            }

            // OrderForAwardRow(), not OrderForAwardId(): GetAwardList() already returns
            // OfficerRole and KingdomAwardName on every row, so this list can apply the
            // same officer-exclusion / archery-by-name / custom-eligibility precedence
            // as every other surface. OrderForAwardId() alone would drop every
            // custom-eligible catalog award (e.g. Master Rose) from the create dropdown,
            // since custom's own award_id is the 0 sentinel that function always misses.
            $order = self::OrderForAwardRow($row);
            if ($order === null) {
                continue;
            }

            $choices[] = [
                'KingdomAwardId' => (int) ($row['KingdomAwardId'] ?? $row['kingdomaward_id'] ?? 0),
                'AwardId'        => (int) ($row['AwardId'] ?? $row['award_id'] ?? 0),
                'Name'           => (string) ($row['KingdomAwardName'] ?? $row['kingdom_awardname'] ?? ''),
                'Order'          => (string) $order['id'],
                'MinRank'        => (int) $order['ranks']['from'],
                'MaxRank'        => (int) $order['ranks']['to'],
                'Variants'       => array_values($order['variants']),
                // Which section of the composer's picker this belongs in. Award's own
                // rule, not a second opinion — the grant and recommend dropdowns bucket
                // the identical row shape through the identical call, so a catalog entry
                // that reads as a Masterhood there cannot read as Other here.
                'Group'          => Award::OptionGroupLabelFor($row, $pseudoLadderIds),
                // '' | 'award' | 'title': whether this row needs a typed name to print.
                'CustomKind'     => self::CustomNameKind([
                    'AwardId'          => (int) ($row['AwardId'] ?? $row['award_id'] ?? 0),
                    'KingdomAwardName' => $name,
                ]),
            ];
        }

        // Section order first, then alphabetical inside each section, so the template
        // can emit optgroups by walking the list once. 'Custom' sorts last and is
        // rendered as bare options rather than a section, exactly as the grant picker
        // does — awInitPicker() reads standalone <option>s as .aw-pick-standalone.
        $rank = array_flip([...Award::OptionGroupOrder(), 'Custom']);
        usort($choices, static function (array $a, array $b) use ($rank): int {
            return ($rank[$a['Group']] <=> $rank[$b['Group']])
                ?: strcasecmp($a['Name'], $b['Name']);
        });

        return $choices;
    }

    /**
     * The catalog choice a hand-composed scroll for one award id + title pair
     * prints from, or null when the catalog holds no such entry. Matches on the
     * id AND the title (case- and whitespace-insensitive): archery's real grants
     * share award_id 0 (also 94, 131) and are told apart only by name. See
     * Model_Scrollery::award_order_for_compose() for why the match is recomputed
     * against the catalog rather than trusting the client's pair.
     *
     * @param array<int, array{AwardId:int, Name:string, Order:string}> $choices CatalogChoices() output
     */
    public static function MatchCatalogChoice(array $choices, int $awardId, string $title): ?array
    {
        $title = trim($title);
        foreach ($choices as $choice) {
            if ($choice['AwardId'] === $awardId && strcasecmp(trim($choice['Name']), $title) === 0) {
                return $choice;
            }
        }

        return null;
    }
}

/**
 * Escape a value for a certificate partial.
 *
 * NOT html_encode(): that is htmlentities() with the HTML5 tables, which turns "#"
 * into "&num;" — so a colour reaching a style attribute renders as
 * "--primary-color:&num;333333". A browser does decode that reference before CSS
 * sees it, but it is fragile and unreadable in view-source, and these partials put
 * colours and length-driven calc() values into style attributes constantly.
 * htmlspecialchars is also what the rest of the ORK's templates use.
 */
function scroll_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Include a shared scroll partial with an isolated variable scope.
 *
 * A bare `include` shares the caller's scope, which lets a partial silently
 * inherit a stray $primary from an earlier layer. extract() inside a function
 * gives partials real parameters, the way Aurelia's `bindable` did.
 */
function scroll_partial(string $name, array $vars = []): void
{
    extract($vars, EXTR_SKIP);
    $art = Scroll::ArtBase();
    include DIR_TEMPLATE . 'revised-frontend/scroll/_' . $name . '.tpl';
}

/**
 * One plate's URL at whatever size the render in progress asked for.
 *
 * THE ONE-LINE CHANGE A CERTIFICATE PARTIAL NEEDS. `<?= $art ?>/lion/border.png`
 * becomes `<?= scroll_art('lion/border.png') ?>`, and that URL is then the display
 * rendition on the composer's preview stage and the print rendition (or the master,
 * where WebP lost to it) on render and compose. The size comes from the static
 * Scroll::Render() sets, because these partials take no arguments.
 *
 * Not applied to the partials here: those are .tpl files another workstream owns.
 * Until they are converted, every partial keeps composing off $art and keeps
 * drawing masters — correct, just not yet cheap.
 */
function scroll_art(string $relative): string
{
    return Scroll::ArtUrl($relative, Scroll::CurrentArtSize());
}

/**
 * The same, for a path out of an order's `resources` set.
 *
 * Those paths carry their own `scrolls/` prefix — they were re-rooted from
 * Arcanyst's ./resources/ash/ and kept whole — while ArtUrl() keys the rendition
 * manifest on the path BELOW that directory. _text.tpl bridged the two by
 * concatenating HTTP_ASSETS onto the raw value, which reaches the file but never
 * the manifest, and _text.tpl is the only scroll partial with no scroll_art() call
 * in it at all.
 *
 * That was invisible for fifteen orders, whose flourishes are the shared SVGs and
 * have no renditions to miss. jovious is the exception: it overrides all three with
 * rasters, so every jovious certificate served ribbon-top/right/bottom.png — 309 KB
 * of masters — including on the composer's preview stage, where the display
 * renditions of the same three come to about 24 KB.
 *
 * Stripping the prefix rather than storing the paths without it: the `resources`
 * values are also read by callers that want the asset path itself, and re-rooting
 * the data would move the problem rather than fix it.
 */
/**
 * A plate's src AND the box it must be drawn in, as attributes.
 *
 * `<img <?= scroll_art_attrs('crown/border.png') ?> alt="">` rather than
 * `<img src="<?= scroll_art('crown/border.png') ?>" alt="">`. The difference is the
 * width and height, and they matter because ArtUrl() may serve a rendition a third
 * the size of the master the layout was drawn against — see Scroll::ArtBox().
 *
 * Emits no dimensions when the master box is unknown, which reproduces the old
 * behaviour exactly for an installation that has not run the renditions pass.
 */
function scroll_art_attrs(string $relative): string
{
    $out = 'src="' . scroll_e(scroll_art($relative)) . '"';
    $box = Scroll::ArtBox($relative);

    return $box === null ? $out : $out . ' width="' . $box[0] . '" height="' . $box[1] . '"';
}

function scroll_resource(string $relative): string
{
    return scroll_art(preg_replace('#^scrolls/#', '', ltrim(trim($relative), '/')) ?? '');
}

/**
 * A flourish's ink grid, for `data-sc-ink`: "32x32:" and the 32 rows, or '' when the
 * file has none. Takes the same `scrolls/`-prefixed path scroll_resource() does.
 */
function scroll_ink_grid(string $relative): string
{
    return Scroll::InkGrid($relative);
}

/**
 * Is a Custom Border drawing on this certificate? BuildScroll() sets
 * `customBorder` only where the order, at this rank/variant/recipe, can lose its
 * frame, so an order template wraps its border passes in `if (!…)` and nothing more.
 */
function scroll_custom_border_active(array $s): bool
{
    return is_array($s['customBorder'] ?? null);
}

/**
 * Draw the Custom Border's knot at one of an order template's two slots.
 *
 * 'match' sits where the order's border passes were and draws one knot per entry in
 * `passes`, each blended with that pass's own style — the knot goes into the paper
 * the way the art it replaces did. 'exact' draws one plain knot, so the colours print
 * as picked: just below the heraldry, or — on mask, smith and battle arcane, whose
 * glow/burn/wash already lies over the heraldry — just over that effect. Every
 * template calls both; whichever does not match `matchStyle` echoes nothing, which is
 * what lets one template serve both modes without a branch of its own.
 */
function scroll_custom_border_slot(array $s, string $mode): void
{
    if (!scroll_custom_border_active($s)) {
        return;
    }
    $cb    = $s['customBorder'];
    $match = $mode === 'match';
    if ((bool) ($cb['matchStyle'] ?? false) !== $match) {
        return;
    }

    $styles = $match ? (array) ($cb['passes'] ?? []) : ['mix-blend-mode:normal;'];
    foreach ($styles as $style) {
        scroll_partial('knot', [
            'color1'    => (string) ($cb['color1'] ?? ''),
            'color2'    => (string) ($cb['color2'] ?? ''),
            'knotKind'  => (int) ($cb['knotStyle'] ?? 1),
            'style'     => (string) $style,
        ]);
    }
}

/**
 * The ground an order draws: its frameless twin while a Custom Border is active and
 * the rule names one (jovious, warrior's tenth, custom on a framed ground), else
 * $default. Only a ground the compatibility data actually lists is honoured — the
 * value reaches an <img src>, and Render() is reachable with any scroll array.
 */
function scroll_custom_ground(array $s, string $default): string
{
    $ground = scroll_custom_border_active($s) ? ($s['customBorder']['ground'] ?? null) : null;
    if (!is_string($ground) || $ground === '') {
        return $default;
    }

    static $known = null;
    if ($known === null) {
        $known = [];
        foreach (Scroll::CustomBorderRules() as $rule) {
            $known = array_merge(
                $known,
                isset($rule['ground']) ? [$rule['ground']] : [],
                array_filter($rule['ranks'] ?? [], 'is_string'),
                array_filter($rule['recipeGrounds'] ?? [], 'is_string')
            );
        }
    }

    return in_array($ground, $known, true) ? $ground : $default;
}
