<?php
/*
 * frontdoor/_helpers.tpl — shared PLAIN-PHP helpers for the front-door, blog,
 * and org-site templates (extract()+include; never Smarty).
 *
 * Included (function_exists-guarded, so it is safe to include more than once per
 * request) wherever a raw DB date needs human-readable display formatting.
 * render_blocks.tpl includes it once up front so every block partial can rely on
 * it; the standalone blog page templates include it themselves because they
 * format dates OUTSIDE the block-render loop.
 */
if (!function_exists('fdFormatDate')) {
    /**
     * Format a raw date/datetime string for human-readable display.
     *
     * Guards bad input: returns '' when $raw is empty or unparseable (never a
     * raw ISO string or a bogus 1970 epoch), so callers can test the result
     * for '' and suppress the label. Replaces the strtotime()+date() idiom that
     * was copy-pasted across the blog + front-door date sites.
     *
     * @param mixed  $raw a date string (e.g. a DB "Y-m-d H:i:s")
     * @param string $fmt a PHP date() format (e.g. 'M j, Y')
     * @return string the formatted date, or '' on empty/invalid input
     */
    function fdFormatDate($raw, $fmt)
    {
        $raw = (string) $raw;
        if ($raw === '') {
            return '';
        }
        $ts = strtotime($raw);
        return $ts !== false ? date($fmt, $ts) : '';
    }
}

if (!function_exists('fdClampLimit')) {
    /**
     * Clamp an authored "how many items to show" field to a usable count.
     *
     * Shared by every list block (blog_feed, events_feed, kingdom_events/
     * officers/parks, kingdoms_teaser, park_events/meeting/officers). Two bits
     * of the contract are non-obvious:
     *  - a value below 1 falls back to $default, NOT to 1. A cleared number input
     *    arrives as 0/''/null, and slicing to an empty grid under a live heading
     *    is worse than showing the default count.
     *  - $max === null means "no upper bound", which is what events_feed does
     *    today (it is the one list block with no ceiling). Do not invent one:
     *    the clamp bounds define the enumerated render-cache key space.
     *
     * Callers pass the RAW field (e.g. $blockFields['limit'] ?? null); the (int)
     * cast here reproduces both prior read idioms — `isset(..) ? (int)$v : $d`
     * and `(int)($v ?? $d)` — because (int) null is 0, which trips the < 1 floor.
     *
     * @param mixed    $raw     the authored field value, unvalidated
     * @param int      $default fallback when $raw is absent/blank/non-positive
     * @param int|null $max     inclusive upper bound, or null for no ceiling
     * @return int a positive item count
     */
    function fdClampLimit($raw, $default, $max = null)
    {
        $n = (int) $raw;
        if ($n < 1) {
            return (int) $default;
        }
        if ($max !== null && $n > (int) $max) {
            return (int) $max;
        }
        return $n;
    }
}

if (!function_exists('fdUpcomingEvents')) {
    /**
     * Events still to come, or under way right now, soonest first. One source
     * for the front-door feed, the hero's event count and the kingdom / park
     * event blocks, so a finished event leaves all of them together.
     * SearchService caches the answer (300s).
     *
     * @param string $scopeKind '' for every event, or 'kingdom' | 'park'
     * @param int    $orgId     the kingdom or park id when scoped
     * @param int    $limit     how many rows
     * @return array rows as SearchService::UpcomingEvents() documents them
     */
    function fdUpcomingEvents($scopeKind, $orgId, $limit)
    {
        if (!class_exists('APIModel')) {
            return [];
        }
        try {
            $model = new APIModel('SearchService');
            $rows  = $model->UpcomingEvents(
                $scopeKind === 'kingdom' ? (int) $orgId : 0,
                $scopeKind === 'park' ? (int) $orgId : 0,
                (int) $limit
            );
            return is_array($rows) ? array_values($rows) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('fdEventLabels')) {
    /**
     * The words an event card shows: when it is, whether it is on now, and the
     * town it is in. Raw strings; the caller escapes them.
     *
     * @param array $row a fdUpcomingEvents() row
     * @return array{date: string, now: bool, place: string}
     */
    function fdEventLabels(array $row)
    {
        $start = strtotime((string) ($row['NextDate'] ?? ''));
        $end   = strtotime((string) ($row['EndDate'] ?? ''));
        $now   = !empty($row['HappeningNow']);
        $date  = '';
        if ($start) {
            $date = date('D, M j, Y', $start);
            if ($end && date('Y-m-d', $end) !== date('Y-m-d', $start)) {
                $date = date(date('Y', $end) === date('Y', $start) ? 'D, M j' : 'D, M j, Y', $start)
                    . ' – ' . date('D, M j, Y', $end);
            }
        }
        $place = implode(', ', array_filter([
            trim((string) ($row['City'] ?? '')),
            trim((string) ($row['Province'] ?? '')),
        ], 'strlen'));
        return ['date' => $date, 'now' => $now, 'place' => $place];
    }
}

if (!function_exists('fdImg')) {
    /**
     * One <img> for an authored photo: a phone-sized file where there is one,
     * lazy loading unless told otherwise, the focal point, and the description.
     *
     * @param mixed $img a media ref {src, display?, phone?, width?, height?, alt, focal?}
     * @param array $opt class, style (raw attribute values), sizes (default
     *                   '100vw'), eager (true for the photo visible on arrival)
     * @return string the tag, or '' when there is no photo
     */
    function fdImg($img, array $opt = [])
    {
        if (!is_array($img)) {
            return '';
        }
        $src = (string) ($img['display'] ?? $img['src'] ?? '');
        if ($src === '') {
            return '';
        }
        $phone = (string) ($img['phone'] ?? '');
        $width = min(1800, (int) ($img['width'] ?? 0));
        // The photos that ship with the site have their phone copy beside them.
        if ($phone === '' && preg_match('#/img/frontdoor/(hero-\d+)\.jpg$#', $src, $m)
            && is_file(DIR_TEMPLATE . 'default/img/frontdoor/' . $m[1] . '-phone.webp')
        ) {
            $phone = substr($src, 0, -4) . '-phone.webp';
            $width = 1600;
        }
        $e = static function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $style = (string) ($opt['style'] ?? '');
        $focal = (string) ($img['focal'] ?? '');
        if (preg_match('/^\d{1,3}(\.\d+)?% \d{1,3}(\.\d+)?%$/', $focal) && $focal !== '50% 50%') {
            $style = rtrim($style, ';') . ($style === '' ? '' : ';') . 'object-position:' . $focal;
        }
        $out = '<img src="' . $e($src) . '"';
        if ($phone !== '' && $width > 800) {
            $out .= ' srcset="' . $e($phone) . ' 800w, ' . $e($src) . ' ' . $width . 'w"'
                . ' sizes="' . $e($opt['sizes'] ?? '100vw') . '"';
        }
        $out .= ' alt="' . $e($img['alt'] ?? '') . '"';
        if (!empty($opt['class'])) {
            $out .= ' class="' . $e($opt['class']) . '"';
        }
        if ($style !== '') {
            $out .= ' style="' . $e($style) . '"';
        }
        $out .= empty($opt['eager']) ? ' loading="lazy" decoding="async"' : ' fetchpriority="high"';
        return $out . '>';
    }
}

if (!function_exists('fdScopedOrgId')) {
    /**
     * Resolve the org id an org-scoped partial should source from, or 0.
     *
     * Every scoped block/partial (kingdom_* , park_* , _shared/events,
     * _shared/officers, _park_strip) opens with the same gate: the render-time
     * site scope must be the kind this partial requires, otherwise there is no
     * single org to source and the partial renders nothing at all rather than a
     * broken or misleading empty box. This is that test, named once.
     *
     * The scope pair is PASSED IN rather than read here: $SiteNavScopeType /
     * $SiteNavScopeId are template locals from the render scope, not globals, so
     * a function cannot reach them. Callers pass `$SiteNavScopeType ?? ''` and
     * `$SiteNavScopeId ?? 0`.
     *
     * @param mixed  $scopeType the current site scope kind ('kingdom'|'park'|…)
     * @param mixed  $scopeId   the current site scope id
     * @param string $wantKind  the scope kind this partial requires
     * @return int the org id when the scope matches and is positive, else 0
     */
    function fdScopedOrgId($scopeType, $scopeId, $wantKind)
    {
        if ((string) $scopeType !== (string) $wantKind) {
            return 0;
        }
        $id = (int) $scopeId;
        return $id > 0 ? $id : 0;
    }
}

if (!function_exists('fdSoonestParkDay')) {
    /**
     * Pick the soonest park day that has not already happened.
     *
     * Park::CalculateNextParkDay() can hand back a date in the PAST:
     * 'week-of-month' resolves the Nth weekday of the CURRENT month (1st Sunday
     * is 2026-08-02 for the whole of August) and 'monthly' behaves the same way.
     * A plain min() over its output would therefore publish a date that has been
     * and gone AND suppress the park's correct weekly day, which is strictly
     * worse than showing nothing — hence the past-date guard below. It lives at
     * the consumer because the calculator is shared with the CRM side.
     *
     * Both park-scope surfaces call this (park_hero.tpl's "Next game day" line
     * and _park_strip.tpl's sticky when/where strip), so the guard cannot drift.
     *
     * @param array $parkDays the rows from Park::GetParkDays()['ParkDays']
     * @return array|null ['d' => date string, 't' => Time, 'w' => WeekDay], or
     *                    null when no row resolves to a present/future date
     */
    function fdSoonestParkDay(array $parkDays)
    {
        if (!class_exists('Park')) {
            return null;
        }
        $soonest = null;
        $todayTs = strtotime('today');
        foreach ($parkDays as $day) {
            if (!is_array($day)) {
                continue;
            }
            $next = Park::CalculateNextParkDay(
                $day['Recurrence'] ?? '',
                $day['WeekOfMonth'] ?? 0,
                $day['MonthDay'] ?? 0,
                $day['WeekDay'] ?? '',
                null,
                $day['StartDate'] ?? null,
                $day['WeekInterval'] ?? 0
            );
            if (!$next) {
                continue;
            }
            $nextTs = strtotime($next);
            if ($nextTs === false || $nextTs < $todayTs) {
                continue;
            }
            if ($soonest === null || $nextTs < strtotime($soonest['d'])) {
                $soonest = array(
                    'd' => $next,
                    't' => (string) ($day['Time'] ?? ''),
                    'w' => (string) ($day['WeekDay'] ?? ''),
                );
            }
        }
        return $soonest;
    }
}

if (!function_exists('fdSiteInternalHref')) {
    /**
     * Re-point an internal page or news link onto THIS site's own route, at
     * RENDER time: 'Page/view/{slug}' to 'Site/page/{siteSlug}/{slug}',
     * 'Blog/post/{slug}' to 'Site/post/{siteSlug}/{slug}', 'Blog' to
     * 'Site/blog/{siteSlug}'.
     *
     * Why at render time and not at seed time: officers can rename a site's
     * address, and nothing re-visits stored block content, so a baked-in scoped
     * href would be stranded. Seeds store the stable 'Page/view/{slug}' form
     * (CmsSite::_sitePageHref()) and this resolves it against the current slug.
     *
     * The stored link may be written several ways and all of them must work:
     * with no host ('/orkui/index.php?Route=…', how content is stored so it can
     * move between servers), relative, or with the scheme and host of either of
     * our two hostnames (class.HostSplit.php). Comparing against UIR alone
     * missed every form but the one for the current host, which left the starter
     * pages' buttons pointing at the site-wide page route and a 404.
     *
     * render_blocks.tpl runs this over every link in every block, so a block
     * partial never has to call it.
     *
     * @param string $href     the stored/authored href
     * @param string $siteSlug the current site's slug; '' outside a kingdom or
     *                         park site, where the href is returned unchanged
     * @return string the site-scoped href, or $href unchanged
     */
    function fdSiteInternalHref($href, $siteSlug)
    {
        $href     = (string) $href;
        $siteSlug = (string) $siteSlug;
        if ($siteSlug === '' || !preg_match(
            '~^(?:https?://([^/?#]+))?/?(?:orkui/)?(?:index\.php)?\?Route=(Page/view/|Blog/post/|Blog(?:/index)?(?=$|[&\#]))(.*)$~i',
            $href,
            $m
        )) {
            return $href;
        }
        $uir = defined('UIR') ? UIR : 'index.php?Route=';
        if ($m[1] !== '') {
            $own = [parse_url($uir, PHP_URL_HOST), $_SERVER['HTTP_HOST'] ?? ''];
            if (class_exists('HostSplit')) {
                $own[] = HostSplit::appHost();
                $own[] = HostSplit::frontDoorHost();
            }
            $bare = static function ($h) {
                return strtolower((string) preg_replace('/:\d+$/', '', trim((string) $h)));
            };
            if (!in_array($bare($m[1]), array_filter(array_map($bare, $own), 'strlen'), true)) {
                return $href;
            }
        }
        $slug = rawurlencode($siteSlug);
        if (strcasecmp($m[2], 'Page/view/') === 0) {
            return $uir . 'Site/page/' . $slug . '/' . $m[3];
        }
        if (strcasecmp($m[2], 'Blog/post/') === 0) {
            return $uir . 'Site/post/' . $slug . '/' . $m[3];
        }
        return $uir . 'Site/blog/' . $slug . $m[3];
    }
}

if (!function_exists('fdOrgHref')) {
    /**
     * Where a visitor who clicks a kingdom or park should land. One rule for
     * every list, map and card: its own public website when it has a published
     * one, otherwise its ORK profile. Call it outside any block cache, so a site
     * that goes live is linked at once.
     *
     * @param string $type 'kingdom' | 'park'
     * @param int    $id
     * @return array{href:string,site:bool}
     */
    function fdOrgHref($type, $id)
    {
        static $sites = [];
        $type = $type === 'park' ? 'park' : 'kingdom';
        if (!isset($sites[$type])) {
            try {
                $sites[$type] = class_exists('APIModel') ? (new APIModel('CmsSite'))->PublishedSlugMapByScope($type) : [];
            } catch (\Throwable $e) {
                $sites[$type] = [];
            }
        }
        $slug = (string) ($sites[$type][(int) $id] ?? '');
        return [
            'href' => UIR . ($slug !== '' ? 'Site/view/' . rawurlencode($slug) : ($type === 'park' ? 'Park' : 'Kingdom') . '/profile/' . (int) $id),
            'site' => $slug !== '',
        ];
    }
}

if (!function_exists('fdSiteLocalizeFields')) {
    /**
     * fdSiteInternalHref() over every link in a block's fields: whole-string
     * hrefs at any depth (buttons, cards, menus) and href="…" inside rich text.
     *
     * @param mixed  $value    a block's fields, or any value inside them
     * @param string $siteSlug the current site's slug ('' = return unchanged)
     * @return mixed the same shape
     */
    function fdSiteLocalizeFields($value, $siteSlug)
    {
        if ((string) $siteSlug === '') {
            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = fdSiteLocalizeFields($v, $siteSlug);
            }
            return $value;
        }
        if (!is_string($value) || stripos($value, '?Route=') === false) {
            return $value;
        }
        if (strpos($value, '<') === false) {
            return fdSiteInternalHref($value, $siteSlug);
        }
        return (string) preg_replace_callback(
            '~(\shref=)(["\'])(.*?)\2~i',
            static function ($m) use ($siteSlug) {
                $raw = html_entity_decode($m[3], ENT_QUOTES);
                $new = fdSiteInternalHref($raw, $siteSlug);
                return $new === $raw ? $m[0] : $m[1] . $m[2] . htmlspecialchars($new, ENT_QUOTES) . $m[2];
            },
            $value
        );
    }
}

if (!function_exists('fdBlockCache')) {
    /**
     * Read-through GhettoCache wrapper for the DYNAMIC front-door blocks.
     *
     * Presentation-side alias ONLY. The probe/hydrate/store mechanics — and the
     * GhettoCache handle itself — live in CmsRenderCache::Remember(), alongside
     * the namespace/key/TTL definitions they have to stay in step with (a key
     * format that changes there must flush in CmsAjax::clearrendercache). A
     * template does not talk to the cache layer; it calls this, and this forwards.
     *
     * Kept as a function so the seven consuming templates read as
     * fdBlockCache(ns, key, ttl, fn) rather than repeating the lib class name.
     *
     * @param string        $ns      GhettoCache namespace (CmsRenderCache::NS_*)
     * @param string        $key     the key within that namespace
     * @param int           $ttl     seconds a hit stays valid (CmsRenderCache::TTL)
     * @param callable      $build   () => array — runs ONLY on a miss
     * @param callable|null $storeIf (array $built) => bool — optional EXTRA veto on
     *                               WRITING the result. It can only NARROW what gets
     *                               cached: Remember() ANDs it with its own
     *                               empty-payload gate, which always applies on top,
     *                               so no caller can opt back into pinning an empty
     *                               build. kingdoms_teaser uses it to refuse to cache
     *                               an empty list built in a context that never
     *                               injected its source data, which would otherwise
     *                               pin an empty grid on the front door for the TTL.
     * @return mixed the cached payload, or $build()'s value verbatim — including
     *               when there is no cache handle at all
     */
    function fdBlockCache($ns, $key, $ttl, callable $build, ?callable $storeIf = null)
    {
        // Missing lib (or a stripped-down render context) must never turn a public
        // page into an error — fall back to building uncached, exactly as
        // Remember() does when no cache handle is configured.
        if (!class_exists('CmsRenderCache')) {
            return $build();
        }
        return CmsRenderCache::Remember($ns, $key, $ttl, $build, $storeIf);
    }
}

if (!function_exists('fdHeroRenderableSlides')) {
    /**
     * Filter a hero_carousel 'slides' field down to the slides that actually
     * render — those carrying an image src, headline, subcopy or kicker.
     *
     * TWO call sites must agree on this predicate exactly, or a page ships zero
     * <h1>s or two of them: hero_carousel.tpl uses it to decide what to draw
     * (and to give the FIRST surviving slide the page <h1>), and Site_shell.tpl
     * uses it to decide whether a hero block already supplies that <h1> and the
     * fallback page-title heading must therefore be suppressed. It lives here so
     * the two cannot drift.
     *
     * The emptiness test is the concatenate-then-trim form both sites used
     * inline, kept verbatim: a slide survives when ANY of the four fields has
     * non-whitespace content. Non-array entries are dropped.
     *
     * @param array $slides the raw authored slides field
     * @return array re-indexed list of the renderable slides, order preserved
     */
    function fdHeroRenderableSlides(array $slides)
    {
        return array_values(array_filter($slides, static function ($s) {
            if (!is_array($s)) {
                return false;
            }
            $img = is_array($s['image'] ?? null) ? $s['image'] : [];
            return trim(
                (string) ($img['src'] ?? '')
                . (string) ($s['headline'] ?? '')
                . (string) ($s['subcopy'] ?? '')
                . (string) ($s['kicker'] ?? '')
            ) !== '';
        }));
    }
}

if (!function_exists('fdEmptyBlockNotice')) {
    /**
     * Emit the preview-only "this block is empty" note.
     *
     * Six blocks (cta_band, card_grid, hero_carousel, photo_mosaic, rich_text,
     * steps) share one wrapper: when every field is blank they render nothing at
     * all for a public visitor, and a small hint for an author in preview so the
     * empty block is discoverable in the editor instead of a blank stripe. The
     * .fd-empty styling was already shared; this shares the markup too.
     *
     * The per-block emptiness TEST stays in each block — only the note is shared,
     * and each block keeps its own wording, which is passed in.
     *
     * Callers gate this on $fdIsPreview (set by render_blocks.tpl) themselves,
     * exactly as the inlined copies did.
     *
     * @param string $message the block's own note text (a template literal;
     *                        emitted as-is, as the inline copies did)
     * @return void
     */
    function fdEmptyBlockNotice($message)
    {
        echo '<div class="fd-pad fd-empty">' . $message . '</div>';
    }
}

/**
 * Do these blocks already print the page's one <h1>? If not, the shell prints the
 * page title as the heading.
 *
 * Mirrors what the partials really render. park_hero and kingdom_hero print the
 * org's name as <h1> in their own scope and nothing outside it. hero_carousel
 * gives the <h1> to its first renderable slide, and only when that slide has a
 * headline. A heading block can be stored as level 1. A new block type that prints
 * an <h1> must be added here, or its page gets two.
 */
if (! function_exists('fdBlocksHaveH1')) {
    function fdBlocksHaveH1($blocks, $scopeType = '', $scopeId = 0)
    {
        $orgHeroes = ['park_hero' => 'park', 'kingdom_hero' => 'kingdom'];
        foreach ((array) $blocks as $block) {
            if (! is_array($block) || empty($block['enabled'])) {
                continue;
            }
            $type   = (string) ($block['type'] ?? '');
            $fields = is_array($block['fields'] ?? null) ? $block['fields'] : [];
            if (isset($orgHeroes[$type])) {
                if ($scopeType === $orgHeroes[$type] && (int) $scopeId > 0) {
                    return true;
                }
            } elseif ($type === 'hero_carousel') {
                $slides = fdHeroRenderableSlides(is_array($fields['slides'] ?? null) ? $fields['slides'] : []);
                if (! empty($slides) && (string) ($slides[0]['headline'] ?? '') !== '') {
                    return true;
                }
            } elseif ($type === 'heading') {
                if ((int) ($fields['level'] ?? 2) === 1 && trim((string) ($fields['text'] ?? '')) !== '') {
                    return true;
                }
            }
        }
        return false;
    }
}

/**
 * The page title is printed as the page's heading, so a first block that opens
 * with the same words would say it twice. Drop that one repeat: a heading block
 * goes, and any other first block loses only its own title. Starter pages were
 * written before the shell printed the title, so this covers stored pages too.
 */
if (! function_exists('fdDropRepeatedTitle')) {
    function fdDropRepeatedTitle($blocks, $title)
    {
        $norm = function ($text) {
            $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8');
            return mb_strtolower(trim(preg_replace('/[\s\p{P}]+/u', ' ', $text)));
        };
        $want = $norm($title);
        if ($want === '' || ! is_array($blocks)) {
            return $blocks;
        }
        foreach ($blocks as $i => $block) {
            if (! is_array($block) || empty($block['enabled'])) {
                continue;
            }
            $fields = is_array($block['fields'] ?? null) ? $block['fields'] : [];
            if (($block['type'] ?? '') === 'heading') {
                if ($norm($fields['text'] ?? '') === $want) {
                    unset($blocks[$i]);
                }
                break;
            }
            foreach (['heading', 'title'] as $key) {
                if (is_string($fields[$key] ?? null) && $norm($fields[$key]) === $want) {
                    $blocks[$i]['fields'][$key] = '';
                }
            }
            break;
        }
        return array_values($blocks);
    }
}
