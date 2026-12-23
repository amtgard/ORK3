<?php
/**
 * Scrollery landing — the three doors.
 *
 * The officer doors are drawn only for a viewer who holds edit authority over
 * some park or kingdom. That is a display decision only: each door re-checks
 * authority against the specific park or kingdom it is given, and the render
 * route checks again against its own URL parameters.
 */
$mundaneId = (int) ($MundaneId ?? 0);
/*
 * The scopes the viewer may ACTUALLY issue for, named and ordered by the
 * controller's viewer_scopes() — which runs the same may_issue_for() gate the
 * doors themselves run, so a door can never lead to Scrollery_denied.tpl.
 *
 * This used to be guessed here from $this->__session->park_id, which is
 * Controller_Admin's "which park am I editing" scratch value: unset for every
 * normal login (so the officer doors appeared for nobody) and, once set, taken in
 * preference to the kingdom even when only the KINGDOM check had passed.
 */
$scopes    = is_array($OfficerScope ?? null) ? $OfficerScope : [];
$isOfficer = !empty($IsOfficer) && $scopes !== [];
$multi     = count($scopes) > 1;
/* A global admin: no office of their own to draw a door for, but entitled everywhere. */
$isOrkAdmin = !empty($IsOrkAdmin);

/* One scope: the card's button goes straight there. More than one: the card
   carries a chooser, because picking for the officer is what caused the bug. */
$doorPath = static function (string $route, array $scope): string {
    return UIR . 'Scrollery/' . $route . '/' . $scope['Type'] . '/' . (int) $scope['Id'];
};
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">
<style>
.sc-wrap      { max-width: 1100px; margin: 0 auto 60px; }
/* .rp-context supplies the surface, border, size and colour; this only adds the
   gap before the doors and the reading width the shell has no opinion about. */
.sc-lede      { margin-bottom: 16px; border-radius: 0 0 8px 8px; flex-direction: column; gap: 0; }
.sc-lede p    { margin: 0 0 8px; text-align: left; }
.sc-lede p:last-child { margin-bottom: 0; }
.sc-doors     { display: grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap: 16px; }
/* The doors are .rp-filter-card so they carry the shell's own card surface,
   border and dark mode; only the link behaviour and inner rhythm are local. */
/* A door is a plain card and its button is the only link. The card itself used to be
   the link as well, with a button drawn inside it: two things that looked clickable,
   one target. Every door now works the way the multi-scope chooser always has. */
.sc-door      { display: flex; flex-direction: column; padding: 20px; margin-bottom: 0; }
/* The theme underlines links on hover; a button's label should not be. */
#theme_container .sc-door a.adm-btn,
#theme_container .sc-door a.adm-btn:hover,
#theme_container .sc-admin a.adm-btn:hover { text-decoration: none; }
/* The theme's dark link tint is an id selector and would turn the label blue. */
html[data-theme="dark"] #theme_container .sc-door a.adm-btn-primary,
html[data-theme="dark"] #theme_container .sc-door a.adm-btn-primary:hover { color: #fff; }
.sc-door h2   { font-size: 15px; margin: 0 0 6px; background: none; border: 0; padding: 0;
                color: var(--rp-text); }
.sc-door p    { font-size: 12.5px; color: var(--rp-text-muted); line-height: 1.5; margin: 0 0 16px;
                flex: 1; text-align: left; }
.sc-door-icon { font-size: 20px; color: var(--rp-accent); margin-bottom: 10px; }
/* The door is a flex COLUMN, so its default stretch would blow the button out to
   the full card width — it should read as a button, not a bar. */
.sc-door .adm-btn { align-self: flex-start; }
/* The scope chooser, drawn only for a viewer who holds more than one scope. It is
   a flex ROW inside the column, so the buttons stop stretching and wrap instead. */
.sc-door-scopes       { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; align-self: stretch; }
.sc-door-scopes .adm-btn { align-self: auto; }
.sc-door-scopes-label { font-size: 10px; letter-spacing: .05em; text-transform: uppercase;
                        font-weight: 700; color: var(--rp-text-muted); width: 100%; }
.sc-credit    { margin-top: 26px; font-size: 11px; color: var(--rp-text-muted); line-height: 1.6;
                text-align: left; }
/* The ORK Admin panel. Set apart from the doors above it on purpose (its own row, a
   dashed amber edge, a badge): an admin has to be able to tell at a glance that this
   is theirs by role, and that an officer looking at the same page does not have it. */
.sc-admin        { margin-top: 16px; padding: 20px; border: 1.5px dashed #b7791f; }
.sc-admin-badge  { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px;
                   background: #b7791f; color: #fff; font-size: 11px; font-weight: 700;
                   letter-spacing: .05em; text-transform: uppercase; }
.sc-admin h2     { font-size: 15px; margin: 10px 0 6px; background: none; border: 0; padding: 0;
                   color: var(--rp-text); }
.sc-admin p      { font-size: 12.5px; color: var(--rp-text-muted); line-height: 1.5; margin: 0 0 12px; text-align: left; }
.sc-admin label  { display: block; margin-bottom: 4px; }
.sc-admin-search { width: 100%; max-width: 420px; box-sizing: border-box; padding: 8px 10px; font: inherit;
                   font-size: 14px; border: 1px solid var(--rp-border, #cbd5e0); border-radius: 6px;
                   background: var(--rp-surface, #fff); color: var(--rp-text); }
.sc-admin-results { list-style: none; margin: 10px 0 0; padding: 0; max-width: 720px; }
.sc-admin-results li { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 8px 0;
                   border-top: 1px solid var(--rp-border, #e2e8f0); font-size: 13.5px; color: var(--rp-text); }
.sc-admin-results .sc-admin-name { flex: 1 1 220px; min-width: 0; }
.sc-admin-results .sc-admin-sub  { color: var(--rp-text-muted); font-size: 12px; }
.sc-admin-none   { color: var(--rp-text-muted); font-size: 12.5px; margin: 10px 0 0; }
html[data-theme="dark"] .sc-admin h2 { color: var(--ork-text); background: none;
                                       border: 0; padding: 0; border-radius: 0; }
html[data-theme="dark"] .sc-admin        { border-color: #d69e2e; }
html[data-theme="dark"] .sc-admin-badge  { background: #d69e2e; color: #1a202c; }
html[data-theme="dark"] .sc-admin-search { background: var(--ork-input-bg, #1f2733); color: var(--ork-text); border-color: var(--ork-border, #3a4557); }
/* The theme's dark link tint is an id selector and would turn these labels blue. */
html[data-theme="dark"] #theme_container .sc-admin-results a.adm-btn-primary,
html[data-theme="dark"] #theme_container .sc-admin-results a.adm-btn-primary:hover { color: #fff; }
html[data-theme="dark"] .sc-door h2 { color: var(--ork-text); background: none;
                                      border: 0; padding: 0; border-radius: 0; }
</style>

<div class="rp-root sc-wrap">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fa-solid fa-scroll rp-header-icon"></i>
                <h1 class="rp-header-title">Scrollery</h1><button type="button" class="orkdoc-help-btn" data-tip="Learn more about The Scrollery in the ORK help library." aria-label="Learn more about The Scrollery in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('scrollery')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
            </div>
        </div>
    </div>

    <?php /* This paragraph is the module's only statement of what it covers, so it
             names both halves of the scope rather than only the flattering one. It
             said "Artwork exists for the ladder orders and the Order of the Flame",
             which was written for phase 1 and is now wrong in both directions: the
             Flame is one of the ladders, and the two custom entries print as well.
             The exclusions are named because the alternative is a knight looking for
             a Print button that policy removed and concluding the tool is broken. */ ?>
    <?php /* Three short paragraphs, as on Print My Scrolls: what it does, what it
             prints, what it leaves out. It was one run of eleven lines, which a player
             reported as hard to read beside that page. .sc-lede stacks them, because
             .rp-context is a flex row (icon + text). */ ?>
    <div class="rp-context sc-lede">
        <p>
            Print award scrolls straight from the record. The recipient, rank, date,
            giver and issuing park all come from the award itself, so nothing is typed twice.
        </p>
        <p>
            Scrollery prints the <strong>ladder orders</strong> — Battle, Crown, Dragon, Flame,
            Garber, Griffin, Hydra, Jovius, Lion, Mask, Owl, Rose, Smith, Warrior, Zodiac and
            archery — and a kingdom's own <strong>Custom Award</strong> and
            <strong>Custom Title</strong>, which take a composed scroll you design here.
        </p>
        <p>
            Nothing else prints. Knighthoods, masterhoods, paragons, associate titles and
            noble titles are deliberately left to a scribe, and officer positions are jobs
            rather than honours. An award with no Print button is one of those, not a fault.
        </p>
    </div>

    <div class="sc-doors">
        <div class="rp-filter-card sc-door">
            <div class="sc-door-icon"><i class="fa-solid fa-scroll"></i></div>
            <h2>Print My Scrolls <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Print My Scrolls in the ORK help library." aria-label="Learn more about Print My Scrolls in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('print-my-scrolls')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h2>
            <p>Print a scroll for any award on your own record.</p>
            <a class="adm-btn adm-btn-primary" href="<?= UIR ?>Scrollery/mine">My Scrolls</a>
        </div>

        <?php if ($isOfficer): ?>
            <?php
            $officerDoors = [
                ['create', 'fa-feather-pointed', 'Print a Scroll',
                    'Compose and print one scroll while granting an award.', 'New Scroll'],
                ['bulk', 'fa-layer-group', 'Print Scrolls in Bulk',
                    'Print every scroll for an event or a date range in one pass.', 'Bulk Print'],
            ];
            foreach ($officerDoors as [$route, $icon, $heading, $blurb, $cta]):
                ?>
                <?php if (!$multi): ?>
                    <div class="rp-filter-card sc-door">
                        <div class="sc-door-icon"><i class="fa-solid <?= $icon ?>"></i></div>
                        <h2><?= $heading ?></h2>
                        <p><?= $blurb ?></p>
                        <a class="adm-btn adm-btn-ghost" href="<?= $doorPath($route, $scopes[0]) ?>"><?= $cta ?></a>
                    </div>
                <?php else: ?>
                    <?php /* A chooser, not a guess: the viewer holds both, and which one a
                             certificate is issued under is a real decision — the issuing
                             body's name and heraldry print on it. */ ?>
                    <div class="rp-filter-card sc-door">
                        <div class="sc-door-icon"><i class="fa-solid <?= $icon ?>"></i></div>
                        <h2 id="sc-door-<?= $route ?>"><?= $heading ?></h2>
                        <p><?= $blurb ?></p>
                        <div class="sc-door-scopes" role="group" aria-labelledby="sc-door-<?= $route ?>">
                            <span class="sc-door-scopes-label">Issue for</span>
                            <?php foreach ($scopes as $s): ?>
                                <a class="adm-btn adm-btn-ghost" href="<?= $doorPath($route, $s) ?>">
                                    <i class="fa-solid <?= $s['Type'] === 'kingdom' ? 'fa-crown' : 'fa-shield-halved' ?>"></i>
                                    <?= htmlspecialchars($s['Label'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if ($isOrkAdmin): ?>
    <?php /*
        ORK Admins only. The doors above are drawn from the offices a viewer holds; a
        global admin holds none, so until this panel they had no way in but the address
        bar. Listing every kingdom and park would be hundreds of doors, so it is a
        search: SearchAjax/universal, the site's own header search, which already
        answers with kingdoms and parks. Each result links to the same two routes the
        officer doors use, and each of those re-checks authority itself.
    */ ?>
    <section class="rp-filter-card sc-admin" aria-labelledby="sc-admin-title">
        <span class="sc-admin-badge"><i class="fa-solid fa-user-shield"></i> ORK Admin</span>
        <h2 id="sc-admin-title">Open Scrollery for any kingdom or park</h2>
        <p>You are seeing this because you are an ORK Admin. Officers only see the kingdoms and parks they hold office in; an admin can print for any of them, so search for one here.</p>
        <label class="sc-door-scopes-label" for="sc-admin-search">Kingdom or park</label>
        <input type="search" id="sc-admin-search" class="sc-admin-search" placeholder="Start typing a name&hellip;" autocomplete="off">
        <ul class="sc-admin-results" id="sc-admin-results" aria-live="polite"></ul>
        <p class="sc-admin-none" id="sc-admin-none" hidden>No kingdom or park matches that.</p>
    </section>
    <script>
    (function () {
        var input = document.getElementById('sc-admin-search');
        var list  = document.getElementById('sc-admin-results');
        var none  = document.getElementById('sc-admin-none');
        if (!input || !list) { return; }
        var UIR = <?= json_encode(UIR) ?>;
        var timer = null, latest = 0;

        function esc(s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function row(type, id, name, sub) {
            var base = UIR + 'Scrollery/';
            var tail = '/' + type + '/' + parseInt(id, 10);
            return '<li><span class="sc-admin-name"><i class="fa-solid ' + (type === 'kingdom' ? 'fa-crown' : 'fa-shield-halved') + '"></i> '
                + esc(name) + (sub ? ' <span class="sc-admin-sub">' + esc(sub) + '</span>' : '') + '</span>'
                + '<a class="adm-btn adm-btn-primary" href="' + base + 'create' + tail + '">New Scroll</a>'
                + '<a class="adm-btn adm-btn-ghost" href="' + base + 'bulk' + tail + '">Bulk Print</a></li>';
        }

        function search(term) {
            var mine = ++latest;
            fetch(UIR + 'SearchAjax/universal&q=' + encodeURIComponent(term), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (mine !== latest) { return; }   /* a slower, older answer */
                    var html = '';
                    (d.kingdoms || []).forEach(function (k) { html += row('kingdom', k.id, k.name, 'Kingdom'); });
                    (d.parks || []).forEach(function (p) { html += row('park', p.id, p.name, p.kingdom ? 'Park in ' + p.kingdom : 'Park'); });
                    list.innerHTML = html;
                    none.hidden = html !== '';
                })
                .catch(function () { if (mine === latest) { list.innerHTML = ''; none.hidden = false; } });
        }

        input.addEventListener('input', function () {
            var term = input.value.trim();
            clearTimeout(timer);
            if (term.length < 2) { latest++; list.innerHTML = ''; none.hidden = true; return; }
            timer = setTimeout(function () { search(term); }, 250);
        });
    }());
    </script>
    <?php endif; ?>

    <p class="sc-credit">
        Certificates derive from the
        <a href="https://github.com/ValoryFox/Arcanyst" target="_blank" rel="noopener">Arcanyst Scroll Generator</a>,
        originally created, along with its initial artwork, by Valory Fox (aka Ash).
        Flavour text credited in Arcanyst to Kisa (Shelly Alexandra).
    </p>
</div>
