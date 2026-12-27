<?php
/**
 * The bare print surface. No ORK chrome — nothing on this page but certificates.
 *
 * Arcanyst suppressed its host page at print time with
 * `@media print { body > * { display:none } }`, which fights the page it lives in.
 * A dedicated route has nothing to hide, so scrollery.css's print block is just
 * @page plus page-break-before between siblings, and bulk printing is a foreach.
 *
 * This is also the seam a future headless-Chrome PDF service attaches to: it
 * fetches this one URL.
 *
 * Rendered directly by Controller_Scrollery::render_bare(), which includes this
 * file with its data extracted into local scope and then exits. It does NOT go
 * through View: View wraps every template in the controller template and then the
 * site theme — nav, GTM, footer — which is exactly what must not appear here.
 * Hence $Scrolls rather than $this->__data['Scrolls'].
 *
 * The <svg>/<foreignObject> frame is kept from Arcanyst: it is what lets the same
 * 2550x3300 markup scale to both a thumbnail preview and a printed page.
 */
$scrollery_css = DIR_TEMPLATE . 'revised-frontend/style/scrollery.css';
$scrollery_fit  = DIR_TEMPLATE . 'revised-frontend/script/scrollery-autofit.js';
$scrollery_tm   = DIR_TEMPLATE . 'revised-frontend/script/scrollery-textmodel.js';
$scrollery_ts   = DIR_TEMPLATE . 'revised-frontend/script/scrollery-typeset.js';
$scrollery_hand = DIR_TEMPLATE . 'revised-frontend/script/scrollery-hand.js';
$fontBase      = HTTP_TEMPLATE . 'revised-frontend/style/fonts/';

/*
 * The hand — &face=.
 *
 * A typeface is a per-PRINT choice rather than part of the composed artwork: the
 * same certificate is legitimately printed in a different hand for a different
 * court, and it changes nothing about what the award IS. So it travels as a page
 * parameter next to &print= and &up=, not as a recipe key, and a shipped reprint
 * URL that omits it keeps drawing exactly what it drew before.
 *
 * The vocabulary moved to scroll-recipes.php ('hands') and Scroll::Hands(), which
 * is where the note that used to sit here said it belonged. It had to: this page
 * held the only copy of the list and that is exactly why it held the only picker.
 * Four surfaces read it now — this one, the composer, `mine` and `bulk`.
 *
 * NormaliseHand() is the allowlist. It is an allowlist rather than a sanitiser
 * because the value lands in an HTML attribute and selects a font: an unknown key
 * falls back to the default hand rather than reaching either.
 */
$scrollery_hands = Scroll::HandChoices();
$scrollery_face  = isset($Face) ? (string) $Face : Scroll::NormaliseHand('');

/*
 * The signature hand — &sig=.
 *
 * How the given-by line is lettered: the same kind of per-print choice as the hand, so
 * it travels the same way (a page parameter, stamped on <body>, never stored on the
 * award). NormaliseSignatureHand() is its allowlist. Its face is preloaded alongside
 * the hand's so the print gate, which waits on document.fonts.ready, has it in hand
 * before the first fit measures the signature.
 */
$scrollery_sigs = Scroll::SignatureHands();
$scrollery_sig  = isset($Sig) ? (string) $Sig : Scroll::NormaliseSignatureHand(null);

$scrollery_preload_fonts = isset($PreloadFonts)
    ? (array) $PreloadFonts
    : array_merge(Scroll::HandFonts($scrollery_face), Scroll::SignatureHandFonts($scrollery_sig));

/*
 * "Each order's own hand" has no face of its own — every certificate letters in its
 * order's (Scroll::ORDER_HANDS), so the faces to preload are the union of the hands
 * of the orders actually on this page. Added here rather than in print_options()
 * because only this page holds the run.
 */
if ($scrollery_face === Scroll::ORDER_HAND) {
    $scrollery_preload_fonts = array_values(array_unique(array_merge(
        Scroll::HandFonts(Scroll::ORDER_HAND, array_map(
            static fn ($scrollery_o) => (string) ($scrollery_o['order'] ?? ''),
            (array) ($Scrolls ?? [])
        )),
        $scrollery_preload_fonts
    )));
}

/*
 * The citation's ruled lines — &lines=0.
 *
 * A per-print presentation choice like the hand, and applied the same way: an
 * attribute the stylesheet reads, never a change to what the certificate emits. The
 * six rules are in the shared text layer that all seventeen orders render, so this
 * works on any award and not only on a composed one.
 */
$scrollery_lines = isset($Lines) ? (bool) $Lines : Scroll::NormaliseShowLines(null);

/*
 * How the top of the certificate is composed — &heading=.
 *
 * Another per-print choice that is not part of the award: `auto` lets the typeset
 * engine pick Classic or Centered for each certificate, and `classic` or `centered`
 * force one. It is stamped on <body> as data-sc-heading, where the engine reads it
 * from any ancestor of a certificate. NormaliseHeading() is the allowlist, so a value
 * that is not one of the three prints `auto` rather than reaching the attribute.
 */
$scrollery_heading = isset($Heading) ? (string) $Heading : Scroll::NormaliseHeading(null);

/*
 * The run's arms — &heraldry=, and whether the options sheet offers it.
 *
 * Unlike the four above it is not stamped on <body>: the arms are drawn server-side,
 * so the controller has already resolved it into every certificate (render() and
 * court() pass HeraldryChoice and the normalised Heraldry; compose() passes neither,
 * because its arms were chosen in the composer). Normalised again here only because
 * this template is also included by the fixture renderer, which passes nothing.
 *
 * The note says how the choice landed on THIS run — how many certificates had no arms
 * from the chosen source and fell back, and how many have none at all — off each
 * scroll's design.heraldrySource, which is the source that was actually drawn.
 */
$scrollery_heraldry_choice = !empty($HeraldryChoice);
// A player reprinting their OWN scrolls with no officer standing behind any of them
// (Model_Scrollery::is_personal_run()). They get "Personalize This Scroll": the hand,
// the heraldry and the version, and none of the officer's signing and typesetting tools.
$scrollery_personal = !empty($Personal);
$scrollery_heraldry        = Scroll::NormaliseRunHeraldry(isset($Heraldry) ? (string) $Heraldry : null);
$scrollery_arms_note       = '';
if ($scrollery_heraldry_choice && $scrollery_heraldry !== Scroll::HERALDRY_AUTO) {
    $scrollery_arms_label = ['kingdom' => 'kingdom arms', 'park' => 'park arms', 'persona' => 'persona arms'][$scrollery_heraldry];
    $scrollery_arms_fell  = (int) ($ArmsNote['Fell'] ?? 0);
    $scrollery_arms_none  = (int) ($ArmsNote['None'] ?? 0);
    $scrollery_arms_total = (int) ($ArmsNote['Total'] ?? count($Scrolls));
    $scrollery_arms_parts = [];
    if ($scrollery_arms_fell > 0) {
        $scrollery_arms_parts[] = $scrollery_arms_total === 1
            ? 'This scroll has no ' . $scrollery_arms_label . ', so it uses the next arms available.'
            : $scrollery_arms_fell . ' of ' . $scrollery_arms_total . ' scrolls have no ' . $scrollery_arms_label
                . ' and use the next arms available.';
    }
    if ($scrollery_arms_none > 0) {
        $scrollery_arms_parts[] = $scrollery_arms_total === 1
            ? 'No arms were found for this scroll from any source.'
            : $scrollery_arms_none . ' ' . ($scrollery_arms_none === 1 ? 'scroll has' : 'scrolls have')
                . ' no arms from any source.';
    }
    $scrollery_arms_note = $scrollery_arms_parts !== []
        ? implode(' ', $scrollery_arms_parts)
        : ($scrollery_arms_total === 1 ? 'This scroll draws ' : 'Every scroll draws ') . $scrollery_arms_label . '.';
}

/*
 * The run's Version — &variant=, offered beside the arms (a reprint or court run,
 * never compose(), whose variant was chosen in the composer) and only when every
 * certificate on the page is the same multi-plate order (Owl, Battle): render() and
 * court() apply one variant to the whole URL, and BuildScroll() ignores it for any
 * order that does not list it, so a mixed page has nothing coherent to offer.
 */
$scrollery_variants    = [];
$scrollery_variant_now = '';
if ($scrollery_heraldry_choice && !empty($Scrolls)) {
    $scrollery_orders_on_page = array_values(array_unique(array_map(
        static fn ($sc): string => (string) ($sc['order'] ?? ''),
        $Scrolls
    )));
    $scrollery_order_def = count($scrollery_orders_on_page) === 1
        ? (Scroll::Orders()[$scrollery_orders_on_page[0]] ?? null)
        : null;
    if (is_array($scrollery_order_def) && count((array) ($scrollery_order_def['variants'] ?? [])) > 1) {
        $scrollery_variants    = array_values(array_map('strval', $scrollery_order_def['variants']));
        $scrollery_variant_now = (string) (reset($Scrolls)['variant'] ?? $scrollery_variants[0]);
    }
}

/*
 * The uploaded signature's run key (scrollery-sig-upload.js): every tab of one
 * batched run shares it, so a signature uploaded in batch 1 is restored in the rest.
 * &sigrun= is minted by the bulk and `mine` pages for each run they open; a court
 * run is keyed by its court, whose batch links are built server-side.
 */
$scrollery_sig_run = '';
if (isset($_GET['sigrun']) && preg_match('/^[a-z0-9]{6,40}$/i', (string) $_GET['sigrun'])) {
    $scrollery_sig_run = (string) $_GET['sigrun'];
} elseif (is_array($PrintLog ?? null) && ($PrintLog['Kind'] ?? '') === 'court' && (int) ($PrintLog['Params']['court'] ?? 0) > 0) {
    $scrollery_sig_run = 'court' . (int) $PrintLog['Params']['court'];
}

/*
 * &configure=1 — open on the options sheet. The Court Planner's print tab arrives this
 * way instead of with &print=1, and an arms reload sets it so the sheet comes back.
 * Closing the sheet takes it off the URL again (replaceState), so a copied link or a
 * refresh opens on the certificates.
 */
$scrollery_configure = isset($_GET['configure']) && (string) $_GET['configure'] === '1';

/*
 * Sheet geometry — &trim=1 and &up=2|4.
 *
 * Both are print-shop and bulk affordances that a normal print must never see, so
 * both are opt-in per URL and both default off. The CSS is in scrollery.css
 * sections 5c and 5d; all this does is decide whether to say so on <body>.
 *
 * &up is read as an int against a fixed set rather than clamped, because 3-up and
 * 8-up are not "nearly 2" — they are layouts that do not exist, and rounding an
 * officer's typo into a layout they did not ask for prints the wrong thing.
 */
$scrollery_trim = isset($_GET['trim']) && (string) $_GET['trim'] === '1';

/*
 * &plain=1 — plain paper: the parchment texture is left off, for printing on
 * specialty paper or saving ink. An attribute the stylesheet reads, like the reason
 * lines, and remembered per browser by the script further down. Only the shared
 * parchment plate goes; a ground with its frame or art painted into it stays.
 */
$scrollery_plain = isset($_GET['plain']) && (string) $_GET['plain'] === '1';
$scrollery_up   = (int) ($_GET['up'] ?? 0);
if (!in_array($scrollery_up, [2, 4], true)) {
    $scrollery_up = 0;
}

/*
 * Where "Back" goes.
 *
 * This page is now reached without auto-print on the module's main paths — the bulk
 * run, the View link on `mine`, and the composer all land here as a preview — so
 * without a way off it a preview is a dead end. The referrer is the right answer
 * when there is one, because it is the list the officer was working through.
 *
 * It is a $_SERVER value, so it is checked rather than trusted: it must start with
 * this installation's own UI root (an open redirect on a page an officer is about to
 * click is exactly the wrong place to be casual), and it must not be another render,
 * compose or court URL, which would only bounce between previews — an arms reload
 * from the options sheet is exactly that, and the sheet's script carries the Back
 * target across it instead.
 *
 * Without a referrer it goes to $BackUrl where the controller names one (court():
 * the planner the print tab was opened from), else the module's landing page.
 */
$scrollery_back = isset($BackUrl) && is_string($BackUrl) && $BackUrl !== '' ? $BackUrl : UIR . 'Scrollery';
$scrollery_ref  = (string) ($_SERVER['HTTP_REFERER'] ?? '');
if ($scrollery_ref !== ''
    && strpos($scrollery_ref, HTTP_UI) === 0
    && strpos($scrollery_ref, 'Scrollery/render') === false
    && strpos($scrollery_ref, 'Scrollery/compose') === false
    && strpos($scrollery_ref, 'Scrollery/court') === false) {
    $scrollery_back = $scrollery_ref;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<script>(function(){var t=null;try{t=localStorage.getItem('ork_theme');}catch(e){}if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}})();</script>
<title><?= scroll_e($PageTitle ?? 'Scroll') ?></title>
<?php foreach ($scrollery_preload_fonts as $f): ?>
<link rel="preload" as="font" type="font/woff2" crossorigin href="<?= $fontBase . $f ?>">
<?php endforeach; ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/scrollery.css?v=<?= filemtime($scrollery_css) ?>">
<?php /* In <head>, before the certificate is drawn: marks WebKit so scrollery.css scales it with CSS. */ ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-webkit.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/scrollery-webkit.js') ?>"></script>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/scrollery-signature.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/scrollery-signature.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/scrollery-hand.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/scrollery-hand.css') ?>">
</head>
<body class="scroll-surface"
      data-scroll-face="<?= scroll_e($scrollery_face) ?>"
      data-sc-heading="<?= scroll_e($scrollery_heading) ?>"
      data-scroll-sig="<?= scroll_e($scrollery_sig) ?>"
      <?php if ($scrollery_configure): ?>data-sc-configure="1"<?php endif; ?>
      <?php if ($scrollery_sig_run !== ''): ?>data-sc-sig-run="<?= scroll_e($scrollery_sig_run) ?>"<?php endif; ?>
      <?php if (!$scrollery_lines): ?>data-scroll-lines="0"<?php endif; ?>
      <?php if ($scrollery_plain): ?>data-scroll-plain="1"<?php endif; ?>
      <?php if ($scrollery_trim): ?>data-scroll-trim="1"<?php endif; ?>
      <?php if ($scrollery_up): ?>data-scroll-up="<?= $scrollery_up ?>"<?php endif; ?>>
<?php /*
    The page-level shared defs: the owl's edge-detect filter and the knotwork
    border's 32-symbol library, emitted once here and referenced by every certificate
    below. Both sit outside every .scroll-page, so neither is caught up in that
    element's page-break-inside: avoid.

    The border defs are asked for FIRST, and told whether this run needs the ~47 KB
    griffon plate. _filters.tpl asks for them too — that is the general seam, shared
    with the composer — but it cannot know what is coming, so it has to assume the
    plate is wanted; this page holds the whole run and can answer honestly. The call
    below is idempotent, so whichever runs first decides and the other costs nothing.

    This is a page-level decision about what is ON the page, never a per-certificate
    one: every certificate's markup is byte-identical either way, which is what keeps
    Scroll::Render()'s cache from baking one page's answer into another page.
*/ ?>
<?php
// Not $s: that is the name every partial binds the certificate to, and the
// certificate loop below uses it. A separate name here keeps the two apart.
$scrollery_needs_griffons = false;
foreach ($Scrolls as $scrollery_scan) {
    if (($scrollery_scan['order'] ?? '') === 'griffon') {
        $scrollery_needs_griffons = true;
        break;
    }
}
?>
<?php scroll_partial('border_defs', ['griffons' => $scrollery_needs_griffons]); ?>
<?php scroll_partial('filters'); ?>
<?php /*
    Back / Configure Scroll Options / Print. Chrome, not content: it sits OUTSIDE
    .scroll-page so it cannot reach a certificate's page-break-inside, and
    scrollery.css hides it under @media print alongside the advisory, so it never
    reaches the paper.

    The per-print choices that used to sit inline here — hand, signature, heading,
    reason lines — are in the options sheet below, with the run's arms beside them.
    Four selects and a checkbox in one sticky row wrapped into three rows on a phone
    and pushed Print off the edge on a narrow window; one button does not.

    The Print button goes through scPrintWhenReady() (the script block before the
    options sheet's), the same gate the sheet's own Print uses: fonts, the autofit
    pass and any hand or signature-face refit still in flight. A click that lands
    before those settle — a fast click on a fresh tab, or straight after a hand
    change — would otherwise print the fallback serif. While it waits the button
    reads "Preparing…" and carries aria-busy.
*/ ?>
<div class="sc-toolbar" role="toolbar" aria-label="Certificate actions">
    <span class="sc-toolbar-title"><?= scroll_e($PageTitle ?? 'Scroll') ?></span>
    <a class="sc-btn" id="sc-back" href="<?= scroll_e($scrollery_back) ?>">&larr; Back</a>
    <?php /* The visible label shortens to "Options" on a phone (scrollery.css); the
             accessible name stays whole, and still contains the visible word. */ ?>
<?php if ($scrollery_personal): ?>
    <?php /* The player's own reprint: one inviting button, an instant tip (data-tip, never
             title — a title waits a second and never shows on touch), and no Upload
             Signature, which is an officer's tool for signing what they grant. The palette
             is inline SVG so the print page loads no icon font for one glyph. */ ?>
    <button type="button" class="sc-btn sc-btn-icon sc-tip" id="sc-configure" aria-haspopup="dialog" aria-controls="sc-sheet"
            aria-expanded="false" aria-label="Personalize This Scroll"
            data-tip="Want to get creative with this reprint? Choose your own font, change up the heraldry, and more!"><svg class="sc-btn-glyph" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 2C6.5 2 2 6.1 2 11.2c0 4.7 3.9 8.6 8.6 8.6h1.6c.9 0 1.6-.7 1.6-1.6 0-.4-.2-.8-.4-1.1-.3-.3-.4-.7-.4-1.1 0-.9.7-1.6 1.6-1.6h1.9c3.1 0 5.5-2.5 5.5-5.5C22 5.9 17.5 2 12 2zM6.5 12.5a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3zm3-4a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3zm5 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3zm3 4a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3z"/></svg><span class="sc-btn-long">Personalize This Scroll</span><span class="sc-btn-short">Personalize</span></button>
<?php else: ?>
    <button type="button" class="sc-btn" id="sc-configure" aria-haspopup="dialog" aria-controls="sc-sheet"
            aria-expanded="false" aria-label="Configure Scroll Options"><span class="sc-btn-long">Configure Scroll </span>Options</button>
    <button type="button" class="sc-btn" id="sc-signature-open" aria-controls="sc-sheet">Upload Signature</button>
<?php endif; ?>
    <button type="button" class="sc-btn sc-btn-primary" id="sc-print">Print</button>
</div>
<?php /*
    The options sheet — a modal on a desktop, a bottom sheet on a phone (scrollery.css
    section 5a). Only choices that make sense for the WHOLE run are in it: every one
    applies to every certificate on the page. &trim= and &up= are print-shop geometry
    and stay URL-only.

    Hidden by default, so a fixture, a sweep screenshot or an auto-print never sees it;
    it opens on the button, or on load when the URL carries &configure=1 (the Court
    Planner's print tab, and every arms reload, which is how the sheet comes back
    after one). It is chrome: scrollery.css hides the layer under @media print.

    It is anchored to the top right on a desktop with a light scrim, rather than centred
    over the certificate, so the hand, signature, heading and lines can be seen
    re-lettering behind it — those four are applied in place, as they always were.
*/ ?>
<div class="sc-sheet-layer" id="sc-sheet-layer" hidden>
    <div class="sc-sheet" id="sc-sheet" role="dialog" aria-modal="true" aria-labelledby="sc-sheet-title" aria-describedby="sc-sheet-sub">
        <div class="sc-sheet-head">
            <div>
                <h2 class="sc-sheet-title" id="sc-sheet-title"><?= $scrollery_personal ? 'Personalize this scroll' : 'Scroll options' ?></h2>
                <p class="sc-sheet-sub" id="sc-sheet-sub"><?= count($Scrolls) === 1 ? 'For the scroll on this page.' : 'For all ' . (int) count($Scrolls) . ' scrolls on this page.' ?></p>
            </div>
            <button type="button" class="sc-sheet-x" data-sc-sheet-close aria-label="Close">&times;</button>
        </div>
        <div class="sc-sheet-body">
            <?php /*
                The hand picker.

                One of four — the composer, `mine` and `bulk` carry the same control off the
                same list. This one is the last chance to change it, with the certificate
                already on screen, which is why it is the only one that re-letters in place
                rather than handing the choice to a page that has not loaded yet.

                Each option is drawn in the face it names, so the list is a specimen sheet
                rather than a list of adjectives. Chrome and Firefox honour font-family on an
                <option>; Safari and the mobile pickers do not, and there the label still
                reads as the font's name, which is the fallback being asked for.

                It changes the attribute rather than reloading. scrollery.css switches hands on
                `[data-scroll-face]` on ANY ancestor (section 1a-ii says so in as many words),
                so swapping it on <body> re-letters the page with no round trip, and the URL is
                rewritten underneath so a copied link still carries the choice.
            */ ?>
            <div class="sc-opt">
                <label class="sc-opt-label" for="sc-face">Lettering hand</label>
                <select id="sc-face" class="sc-select">
                    <?php /* Not $scrollery_hand as the loop variable: that name is the PATH to
                             scrollery-hand.js, and filemtime() on it further down would get a
                             hand definition instead of a file. */ ?>
                    <?php foreach ($scrollery_hands as $scrollery_key => $scrollery_def): ?>
                    <option value="<?= scroll_e($scrollery_key) ?>"<?= $scrollery_def['family'] !== '' ? ' data-face-family="' . scroll_e($scrollery_def['family']) . '"' : '' ?><?= $scrollery_key === $scrollery_face ? ' selected' : '' ?>><?= scroll_e(Scroll::HandOptionLabel((string) $scrollery_key)) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="sc-opt-help">Remembered for your next print. Not stored on the award.</p>
            </div>
            <?php if (!$scrollery_personal): ?>
            <?php /* Officer tools: the signature hand and image, the forced heading and the
                     reason lines. A player personalising their own reprint gets none of them. */ ?>
            <?php /* The signature hand, beside the hand it is a sibling of: how the given-by line is
                     lettered, for a REPRINT where the signer would rather sign in script. Same
                     listbox as the hand (each option drawn in its own face), re-lettered in place
                     like it; "Match the lettering" is the default. */ ?>
            <div class="sc-opt">
                <label class="sc-opt-label" for="sc-sig">Signature hand</label>
                <select id="sc-sig" class="sc-select">
                    <?php foreach ($scrollery_sigs as $scrollery_skey => $scrollery_sdef): ?>
                    <option value="<?= scroll_e($scrollery_skey) ?>"<?= $scrollery_sdef['family'] !== '' ? ' data-face-family="' . scroll_e($scrollery_sdef['family']) . '"' : '' ?><?= $scrollery_skey === $scrollery_sig ? ' selected' : '' ?>><?= scroll_e($scrollery_sdef['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php /* An uploaded signature stands in for the signature hand on this print. The
                     file stays in the browser: see script/scrollery-sig-upload.js. */ ?>
            <div class="sc-opt" id="sc-sigfile-opt">
                <span class="sc-opt-label">Signature image</span>
                <input type="file" id="sc-sigfile" accept="image/png" hidden>
                <button type="button" class="sc-btn" id="sc-sigfile-pick">Upload Signature</button>
                <button type="button" class="sc-btn" id="sc-sigfile-remove" hidden>Remove</button>
                <?php if ($scrollery_sig_run !== ''): ?>
                <p class="sc-opt-help">Use a PNG with a transparent background. It replaces the name on the signature line of <?= count($Scrolls) === 1 ? 'this scroll' : 'all ' . (int) count($Scrolls) . ' scrolls' ?> and is sized to fit. It is never uploaded: it stays in this browser for up to two hours so every batch of this run picks it up, then it is discarded. Remove clears it for the whole run.</p>
                <?php else: ?>
                <p class="sc-opt-help">Use a PNG with a transparent background. It replaces the name on the signature line of <?= count($Scrolls) === 1 ? 'this scroll' : 'all ' . (int) count($Scrolls) . ' scrolls' ?> and is sized to fit. It is not uploaded or permanently stored: it stays in this browser tab, is kept if you change the heraldry, and is discarded when you leave or reload the page.</p>
                <?php endif; ?>
                <p class="sc-opt-help" id="sc-sigfile-status" role="status" hidden></p>
            </div>
            <?php /*
                The heading picker, beside the hand because it is the same kind of choice: how
                this one print is set, not what the award is. The options are
                Scroll::Headings() and the selection is the page's own normalised heading, so a
                stranger in &heading= shows as Automatic, which is what the page rendered.

                Like the hand it re-sets the page in place. The engine reads data-sc-heading off
                any ancestor of a certificate, so changing it on <body> and calling the fit again
                re-composes the top (Classic and Centered are different arrangements of the same
                words) with no round trip. The choice reaches the paper through the attribute it
                leaves on <body>, not through this control.

                Unlike the hand it is not remembered: a forced heading is a rescue for a name that
                sets badly, and would force a name that sets fine on the next certificate.

                The Automatic option names what Automatic chose — "Automatic (Classic)", or
                "(mixed)" on a bulk page whose certificates disagree — because on most
                certificates Automatic and Classic look identical. See ScrolleryHeading in
                script/scrollery-hand.js. What used to be its hover tip is helper text now: a
                tip cannot be read on a phone, which is where the sheet most often opens.
            */ ?>
            <div class="sc-opt">
                <label class="sc-opt-label" for="sc-heading">Heading</label>
                <select id="sc-heading" class="sc-select">
                    <?php foreach (Scroll::Headings() as $scrollery_hkey => $scrollery_hlabel): ?>
                    <option value="<?= scroll_e($scrollery_hkey) ?>"<?= $scrollery_hkey === $scrollery_heading ? ' selected' : '' ?>><?= scroll_e($scrollery_hlabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="sc-opt-help">Automatic sets the classic heading, and switches to centred when a name or place won&rsquo;t fit. A forced Classic that can&rsquo;t fit prints centred. Applies to this print only.</p>
            </div>
            <?php /* The reason-lines switch. Beside the hand because it is the same kind of
                     thing — a per-print presentation choice that changes nothing about the
                     award — and on this page rather than only in the composer because a
                     REPRINT of an existing award is exactly when somebody wants a clean sheet
                     or a ruled one. */ ?>
            <div class="sc-opt">
                <label class="sc-opt-check">
                    <input type="checkbox" id="sc-lines"<?= $scrollery_lines ? ' checked' : '' ?>>
                    <span>Reason lines</span>
                </label>
                <p class="sc-opt-help">The ruled lines behind the citation, for finishing a certificate by hand.</p>
            </div>
            <?php endif; /* officer tools */ ?>
            <?php /* Plain paper. Outside the officer tools on purpose: a player printing
                     their own scroll onto specialty paper is who asked for it. */ ?>
            <div class="sc-opt" id="sc-plain-opt">
                <label class="sc-opt-check">
                    <input type="checkbox" id="sc-plain"<?= $scrollery_plain ? ' checked' : '' ?>>
                    <span>Plain paper (no parchment)</span>
                </label>
                <p class="sc-opt-help" id="sc-plain-help">Leaves the parchment texture off, for printing on specialty paper or saving ink. Flame and tenth-level Warrior keep their fire, and Zodiac keeps only its signs. The Owl cyanotype prints unchanged; its Transparency version is the plain one.</p>
            </div>
            <?php if ($scrollery_heraldry_choice): ?>
            <?php /*
                The run's arms — &heraldry=. Offered on a reprint and a court run only; a
                composed scroll's arms were already chosen in the composer.

                The other four re-letter in place; this one cannot. The arms are a URL the
                server resolved per certificate (Model_Scrollery::run_heraldry()), so a
                change RELOADS the page, without &print and with &configure=1 so the sheet
                comes straight back. Buttons rather than radios or a select on purpose:
                arrowing through a radio group or a closed select fires `change` on every
                step, and here every change is a page load.
            */ ?>
            <div class="sc-opt" role="group" aria-labelledby="sc-arms-label" aria-describedby="sc-arms-help">
                <span class="sc-opt-label" id="sc-arms-label">Heraldry</span>
                <div class="sc-seg" id="sc-arms">
                    <?php foreach ([Scroll::HERALDRY_AUTO => 'Automatic', 'kingdom' => 'Kingdom', 'park' => 'Park', 'persona' => 'Persona arms'] as $scrollery_akey => $scrollery_alabel): ?>
                    <button type="button" class="sc-seg-btn" data-heraldry="<?= scroll_e($scrollery_akey) ?>" aria-pressed="<?= $scrollery_akey === $scrollery_heraldry ? 'true' : 'false' ?>"><?= scroll_e($scrollery_alabel) ?></button>
                    <?php endforeach; ?>
                </div>
                <p class="sc-opt-help" id="sc-arms-help">Automatic keeps the arms these scrolls usually draw. Park is the park that gave the award, or the recipient&rsquo;s home park for an award given by a kingdom. Kingdom is the kingdom the award was given in, or the kingdom whose award it is when the award records no place. A scroll with no arms from the source you pick uses the next one that has some &mdash; park, kingdom, then the recipient&rsquo;s own. Changing this reloads the page.</p>
                <?php if ($scrollery_arms_note !== ''): ?>
                <p class="sc-opt-note" role="status"><?= scroll_e($scrollery_arms_note) ?></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($scrollery_variants !== []): ?>
            <?php /* The run's Version — &variant=. A different plate is different artwork,
                     drawn server-side, so like the arms a change reloads the page (buttons,
                     not a select, for the same reason). See $scrollery_variants above. */ ?>
            <div class="sc-opt" role="group" aria-labelledby="sc-variant-label" aria-describedby="sc-variant-help">
                <span class="sc-opt-label" id="sc-variant-label">Version</span>
                <div class="sc-seg" id="sc-variant">
                    <?php foreach ($scrollery_variants as $scrollery_vkey): ?>
                    <button type="button" class="sc-seg-btn" data-variant="<?= scroll_e($scrollery_vkey) ?>" aria-pressed="<?= $scrollery_vkey === $scrollery_variant_now ? 'true' : 'false' ?>"><?= scroll_e(ucfirst($scrollery_vkey)) ?></button>
                    <?php endforeach; ?>
                </div>
                <p class="sc-opt-help" id="sc-variant-help">Which plate of this order <?= count($Scrolls) === 1 ? 'this scroll prints on' : 'these scrolls print on' ?>. Changing this reloads the page.</p>
            </div>
            <?php endif; ?>
        </div>
        <div class="sc-sheet-foot">
            <button type="button" class="sc-btn" data-sc-sheet-close>Done</button>
            <button type="button" class="sc-btn sc-btn-primary" id="sc-sheet-print">Print</button>
        </div>
    </div>
</div>
<?php /*
    The advisory. Three facts about printing this page that CSS cannot assert, said
    once, quietly. It is dismissible, it never gates the print, and scrollery.css
    hides it under @media print so it cannot reach the paper. It is NOT gated on
    user-agent on purpose — a sniff would hide the warning from the browsers whose
    behaviour it is describing, and browsers change.
*/ ?>
<aside class="sc-advisory" id="sc-advisory" role="note" aria-label="Before you print">
    <button type="button" class="sc-advisory-dismiss" aria-label="Dismiss this notice"
            onclick="var a=document.getElementById('sc-advisory');if(a){a.remove();}try{sessionStorage.setItem('sc-advisory-hidden','1');}catch(e){}">&times;</button>
    <b>Before you print</b>
    <ul>
        <li>Chrome and Edge print <b>headers and footers</b> on by default — they will
            stamp the page URL and today's date into the margin. Turn them off under
            <em>More settings</em> in the print dialog.</li>
        <li>Print from <b>Chrome or Edge</b> if you can. Firefox has a long history of
            flattening or dropping the blend modes and SVG filters these certificates
            are built from, and Safari does not reliably rasterise them at print scale.</li>
        <li>Leave <b>Background graphics</b> on and scale at <b>100%</b>: the parchment,
            the border and the heraldry are all backgrounds, and any "fit to page"
            shrink is applied on top of the layout this page already did.</li>
    </ul>
</aside>
<script>
    /* Honour a dismissal for the rest of the session. Inline and immediate so the
       notice never flashes on a page where it was already dismissed. */
    try {
        if (sessionStorage.getItem('sc-advisory-hidden') === '1') {
            var _a = document.getElementById('sc-advisory');
            if (_a) { _a.remove(); }
        }
    } catch (e) { /* private mode: the notice simply shows again */ }
</script>
<?php if (!empty($Dropped)): ?>
<p class="sc-overflow-notice" role="status">
    Only the first <?= (int) ($MaxRun ?? 0) ?> scrolls of this run are shown.
    <?= (int) $Dropped ?> more were left out — print them in a second run.
</p>
<?php endif; ?>
<?php /*
    The court run's batches (Scrollery/court only, when it holds more than
    Scroll::PRINT_CHUNK certificates): a browser tab survives about that many plates,
    so the run opens one batch per tab, as bulk and `mine` do. The current batch is
    named, not linked. Same class as the overflow notice, so it is screen-only.
    Each link carries the page's query; the script below re-reads the live URL on
    click, so a hand, heading or lines choice made on this page rides along too.
*/ ?>
<?php if (!empty($Batches) && is_array($Batches)): ?>
<nav class="sc-overflow-notice sc-batch-notice" id="sc-batches" aria-label="Print batches">
    Batch <?= (int) ($Batch ?? 1) ?> of <?= (int) count($Batches) ?>. A tab prints at most <?= (int) Scroll::PRINT_CHUNK ?> scrolls; open the rest one at a time:
    <?php foreach ($Batches as $scrollery_b): ?>
        <?php $scrollery_blabel = 'Batch ' . (int) $scrollery_b['Number'] . ' — ' . (int) $scrollery_b['Count'] . ((int) $scrollery_b['Count'] === 1 ? ' scroll' : ' scrolls'); ?>
        <?php if (!empty($scrollery_b['Current'])): ?>
        <span class="sc-btn" aria-current="page"><?= scroll_e($scrollery_blabel) ?></span>
        <?php else: ?>
        <a class="sc-btn" target="_blank" rel="noopener" data-sc-batch="<?= (int) $scrollery_b['Number'] ?>" href="<?= scroll_e($scrollery_b['Url']) ?>"><?= scroll_e($scrollery_blabel) ?></a>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>
<script>
(function () {
    var nav = document.getElementById('sc-batches');
    if (!nav) { return; }
    nav.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[data-sc-batch]') : null;
        if (!a) { return; }
        /* The live query, so choices rewritten into the URL by replaceState travel;
           &print and &configure are this tab's, not the next one's. */
        var s = window.location.search || '?';
        ['batch', 'print', 'configure'].forEach(function (name) {
            s = s.replace(new RegExp('([?&])' + name + '(?:=[^&]*)?(&|$)'), function (m, lead, tail) { return tail ? lead : ''; });
        });
        a.href = window.location.pathname + (s === '' || s === '?' ? '?' : s + '&') + 'batch=' + a.getAttribute('data-sc-batch');
    });
}());
</script>
<?php endif; ?>
<?php /*
    Certificates left out of this run, one item each: ['Label' => …, 'Reason' => why].
    Scrollery/court: a court line ("Persona — Award") that became unprintable after the
    planner's preflight. Scrollery/render: an award record the gate refused while the
    rest of the run printed. Same class as the overflow notice, so scrollery.css hides
    it at print time with the rest of the chrome — it never costs a sheet of paper.
*/ ?>
<?php if (!empty($Skipped) && is_array($Skipped)): ?>
<div class="sc-overflow-notice sc-skipped-notice" role="status">
    <?= count($Skipped) === 1 ? 'One scroll was' : (int) count($Skipped) . ' scrolls were' ?> left out of this run:
    <ul>
        <?php foreach ($Skipped as $skip): ?>
        <li><?= htmlspecialchars((string) ($skip['Label'] ?? ''), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) ($skip['Reason'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
<?php /*
    Citations that still do not fit.

    Emitted empty and hidden; scrollery-autofit.js fills it in after its measured
    pass, because whether a citation fits is not knowable server-side — it depends on
    the face, the sheet layout and the browser's own line breaking. Hidden with the
    `hidden` attribute rather than a class so that a page whose script never runs
    shows nothing rather than an empty box.

    It is chrome, so it sits outside .scroll-page and scrollery.css hides it at print
    time with the toolbar and the advisory. The officer needs it BEFORE the print
    dialog, not on the paper.
*/ ?>
<p class="sc-clip-notice" id="sc-clip-notice" role="status" hidden></p>
<?php /* Filled by scrollery-sig-upload.js when a batched run's signature could not be
         carried into this tab. Screen-only chrome, like the notices above. */ ?>
<p class="sc-overflow-notice" id="sc-sig-run-note" role="status" hidden></p>
<?php if ($scrollery_trim): ?>
<?php /*
    Crop marks. Four corners, each drawing two hairlines with its own
    pseudo-elements — the geometry is entirely in scrollery.css section 5c, which
    is also where they are switched on; on screen and on a non-trim print they are
    display:none.

    Emitted at body level rather than inside a certificate on purpose: they are
    fixed-position furniture that Chromium repeats on every printed sheet, and a
    crop mark inside .scroll-page would be inside that element's
    page-break-inside: avoid, counting as part of the box it is marking.
*/ ?>
<div class="sc-crop" aria-hidden="true"><i class="tl"></i><i class="tr"></i><i class="bl"></i><i class="br"></i></div>
<?php endif; ?>
<?php /*
    The certificate flow.

    A wrapper rather than the certificates sitting straight on <body>, because
    multi-up turns exactly this element into a grid and the toolbar, the advisory
    and the overflow notice must not be cells in it. It also makes
    `.scroll-page:first-child` and `:last-child` mean what they say: on <body>
    those two selectors matched nothing at all, because the toolbar preceded the
    first certificate and the autofit <script> followed the last.
*/ ?>
<div class="scroll-flow">
<?php foreach ($Scrolls as $s): ?>
<div class="scroll-page">
    <?php /* `image-resolution: 300dpi` used to lead this style attribute. No shipping
             browser implements the property — it is removed rather than left to read
             as a print-quality control that is doing something. The certificate is
             2550x3300 CSS px drawn at 8.5x11in, which IS 300dpi; nothing had to
             declare it. */ ?>
    <svg viewBox="0 0 2550 3300"
         style="aspect-ratio:8.5/11;width:100%;height:100%;position:relative;overflow:hidden;"
         data-scroll-frame>
        <foreignObject x="0" y="0" width="2550" height="3300" style="overflow:visible;">
            <?= Scroll::Render($s) ?>
        </foreignObject>
    </svg>
</div>
<?php endforeach; ?>
</div>
<?php /*
    The scripts that set the type, in the order they depend on each other.

    The text model first: the typeset engine tokenises and breaks lines with the same
    rules the server split the issuer with. The typeset engine second: it composes the
    top half (the issuing lines, the name, the order line) and writes the sizes the
    autofit below then takes as given. Neither does any DOM work at parse time.
*/ ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-textmodel.js?v=<?= filemtime($scrollery_tm) ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-typeset.js?v=<?= filemtime($scrollery_ts) ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-arms.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/scrollery-arms.js') ?>"></script>
<?php /*
    The measured autofit. It self-runs once on document.fonts.ready and exposes
    window.ScrolleryAutofit for anything that needs to re-fit after the DOM changes
    (the composer's live preview calls ScrolleryAutofit.fitSoon(mount)).

    Loaded WITHOUT defer/async on purpose: it must have defined window.ScrolleryAutofit
    before the print gate below runs, and it does no DOM work at parse time — its own
    first pass is inside a promise on document.fonts.ready.
*/ ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-autofit.js?v=<?= filemtime($scrollery_fit) ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-hand.js?v=<?= filemtime($scrollery_hand) ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-sig-upload.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/scrollery-sig-upload.js') ?>"></script>
<?php /* After the autofit, whose first pass it waits for: draws each certificate's artwork
         once as a small picture, so a long run prints light. */ ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-print-art.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/scrollery-print-art.js') ?>"></script>
<script>
/*
 * The hand picker's behaviour, on the surface that OWNS the choice.
 *
 * Everything shared with the composer, `mine` and `bulk` is in scrollery-hand.js;
 * this is only the part that is true here — that the certificate is already on the
 * page, so switching re-letters it in place rather than handing the choice to a
 * page that has not loaded yet.
 */
(function () {
    var sel = document.getElementById('sc-face');
    if (!sel || !window.ScrolleryHand) { return; }

    var Hand = window.ScrolleryHand;
    Hand.init(<?= json_encode(array_keys($scrollery_hands)) ?>, <?= json_encode(Scroll::DEFAULT_HAND) ?>);

    /* An explicit &face= in the URL is somebody's stated intent for THIS print and
       always wins over the remembered default — a link shipped to a herald has to
       print what it says. It is not written back to the store either: following
       somebody else's link should not silently change your own preference. */
    var urlFace = (window.location.search.match(/[?&]face=([a-z]+)/i) || [])[1];

    function repaint(face) {
        Hand.apply(document.body, face, document);

        /* Keep the URL honest, so a link copied off this page prints the hand the
           officer is looking at. replaceState, not a navigation: nothing needs
           reloading and a history entry per fiddle with a <select> is noise. */
        try {
            var next = Hand.decorate(window.location.search || '?', face);
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: the attribute swap still worked */ }
    }

    if (urlFace && Hand.known(urlFace)) {
        sel.value = urlFace;
        Hand.paint(sel);
        Hand.armSpecimens(sel);
        /* Enhanced here too, as the signature's URL branch is: beside an enhanced
           signature picker in the options sheet, a native select read as a different
           control, and only the listbox draws every option in its own face on a Mac. */
        Hand.enhance(sel);
        sel.addEventListener('change', function () {
            Hand.paint(sel);
            repaint(Hand.set(sel.value));
        });
        return;
    }

    Hand.bind(sel, repaint);

    /* The remembered hand is applied in place rather than by redirecting on load: a
       page that bounces itself to a different URL before the officer has done
       anything is worse than one that re-letters. It costs the <link rel=preload>,
       which was emitted for the URL's hand — a real cost, paid once, and only by an
       officer who has expressed a preference. */
    var stored = Hand.get();
    if (stored !== document.body.getAttribute('data-scroll-face')) {
        Hand.apply(document.body, stored, document);
    }
}());
</script>
<script>
/*
 * The plain-paper switch. scrollery.css blanks the parchment plate under
 * body[data-scroll-plain="1"]; this keeps the box, the attribute, the URL and the
 * remembered choice in step. Remembered per browser because a batched run opens one
 * tab per batch, and somebody printing on specialty paper wants every tab plain.
 */
(function () {
    var box = document.getElementById('sc-plain');
    if (!box) { return; }
    var KEY = 'sc-plain';
    var body = document.body;

    /* Nothing on this page draws the parchment plate: say so rather than offer a
       switch that changes nothing. */
    if (!document.querySelector('.award-template [data-sc-ground="parchment"], .award-template [data-sc-ground][style*="--sc-plain-art"]')) {
        box.checked = false;
        box.disabled = true;
        body.removeAttribute('data-scroll-plain');
        var help = document.getElementById('sc-plain-help');
        if (help) {
            help.textContent = document.querySelectorAll('.award-template').length === 1
                ? 'This design is painted with its own background, so there is no parchment layer to leave off.'
                : 'These designs are painted with their own backgrounds, so there is no parchment layer to leave off.';
        }
        return;
    }

    function apply(on) {
        if (on) { body.setAttribute('data-scroll-plain', '1'); }
        else { body.removeAttribute('data-scroll-plain'); }
        box.checked = on;
    }

    /* An explicit &plain= is this print's stated intent and beats the remembered
       choice, as &face= and &lines= do. */
    if (!/[?&]plain=/.test(window.location.search)) {
        var remembered = false;
        try { remembered = window.localStorage.getItem(KEY) === '1'; } catch (e) { /* private mode */ }
        apply(remembered);
    }

    box.addEventListener('change', function () {
        var on = box.checked;
        apply(on);
        try { window.localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
        try {
            /* Only ever plain=1 on the URL: absent already means parchment. */
            var next = (window.location.search || '').replace(/([?&])plain=[^&]*&?/, '$1').replace(/[?&]$/, '');
            if (on) { next += (next === '' ? '?' : '&') + 'plain=1'; }
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: the attribute swap still worked */ }
    });
}());
</script>
<script>
/*
 * The reason-lines switch. Its own block for the reason the signature's and heading's
 * are: the hand's block above returns early on an explicit &face=, and the composer
 * always sends one, so a binding inside it never ran on a print opened from there.
 */
(function () {
    var Lines = window.ScrolleryLines;
    if (!Lines) { return; }

    /* The reason lines. Re-letters nothing and re-fits nothing — the rules are out of
       flow, so this is a pure repaint — but the URL is kept honest for the same reason
       the hand's is: this page's link gets copied. */
    var box = document.getElementById('sc-lines');
    /* &lines= is the switch only as 0 or 1. Anything else is an older court link's line
       selection (Scroll::CourtLineIds reads it when &courtLines= is absent). */
    var legacy = /[?&]lines=([^&]*)/.exec(window.location.search);
    var legacyIds = legacy && !/[?&]courtLines=/.test(window.location.search)
        && !/^[01]?$/.test(legacy[1].replace(/^(?:\+|%20)+|(?:\+|%20)+$/g, '')) ? legacy[1] : null;
    var urlLines = !!legacy && legacyIds === null;

    Lines.bind(box, function (on) {
        Lines.apply(document.body, on);
        try {
            var search = window.location.search || '?';
            /* Rewriting lines= would drop that selection, so carry it over first. */
            if (legacyIds !== null) {
                search = search.replace(/([?&])lines=[^&]*/, '$1courtLines=' + legacyIds);
                legacyIds = null;
            }
            var next = Lines.decorate(search, on);
            /* decorate() only ever ADDS lines=0, so turning them back on has to
               clear the parameter rather than set it to 1 — otherwise the URL
               accumulates a value that means "the default" and reads as a choice. */
            if (on) { next = next.replace(/([?&])lines=[^&]*&?/, '$1').replace(/[?&]$/, ''); }
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: the attribute swap still worked */ }
    });

    /* An explicit &lines= in the URL is this print's stated intent and beats the
       remembered default, exactly as &face= does. */
    if (urlLines) {
        if (box) { box.checked = !document.body.hasAttribute('data-scroll-lines'); }
    } else {
        var remembered = Lines.get();
        if (box) { box.checked = remembered; }
        Lines.apply(document.body, remembered);
    }
}());
</script>
<script>
/*
 * The signature hand's behaviour. Its own block for the reason the heading's is: the hand's
 * block above returns early on an explicit &face=.
 *
 * An explicit &sig= in the URL is this print's stated intent and beats the remembered
 * default, and is not written back to the store (following somebody else's link must not
 * change your own preference), exactly as &face= is treated. Without one, the remembered
 * choice is applied in place. Either way the URL is kept honest on a change.
 */
(function () {
    var sel = document.getElementById('sc-sig');
    var Hand = window.ScrolleryHand;
    if (!sel || !Hand || !Hand.sig) { return; }

    var Sig = Hand.sig;
    Sig.init(<?= json_encode(array_keys($scrollery_sigs)) ?>, <?= json_encode(Scroll::DEFAULT_SIGNATURE_HAND) ?>);

    /* Lowercased as the server's NormaliseSignatureHand does, so &sig=GreatVibes counts
       as explicit rather than falling through to the remembered value. */
    var urlSig = ((window.location.search.match(/[?&]sig=([a-z]+)/i) || [])[1] || '').toLowerCase();

    function repaint(key) {
        Sig.apply(document.body, key, document, sel);
        try {
            var next = Sig.decorate(window.location.search || '?', key);
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: the attribute swap still worked */ }
    }

    if (urlSig && Sig.known(urlSig)) {
        sel.value = urlSig;
        Hand.paint(sel);
        Hand.armSpecimens(sel);
        Hand.enhance(sel);
        sel.addEventListener('change', function () {
            Hand.paint(sel);
            repaint(Sig.set(sel.value));
        });
        return;
    }

    Sig.bind(sel, repaint);

    /* Applied in place rather than by redirecting, as the hand's remembered face is. */
    var stored = Sig.get();
    if (stored !== document.body.getAttribute('data-scroll-sig')) {
        Sig.apply(document.body, stored, document, sel);
    }
}());
</script>
<script>
/*
 * The heading picker's behaviour. A separate block from the hand's because that one
 * returns early on an explicit &face=, and the heading has no such branch to skip.
 *
 * It owns the choice outright: the server already selected the page's normalised value,
 * so there is nothing to reconcile on load and nothing remembered. Changing it rewrites
 * data-sc-heading on <body> and fits again, in place.
 */
(function () {
    var sel = document.getElementById('sc-heading');
    if (!sel) { return; }

    /* The fit is idempotent (spec 6.2), so calling it on a page that has already been
       fitted re-composes from the words rather than compounding. It resolves
       ScrolleryAutofit at call time: this block runs before fonts.ready, and a change
       before the first pass has finished is simply covered by that pass. */
    function refit() {
        var A = window.ScrolleryAutofit;
        if (A && typeof A.fit === 'function') { A.fit(document); }
        /* Composition changes which lines clip; the notice has to follow, as it does on
           the hand and signature paths. */
        if (A && typeof A.reportClipping === 'function') { A.reportClipping(document); }
    }

    /* Say what Automatic chose, off the engine's own data-sc-comp report on every
       certificate on the page (a bulk print holds many, hence "mixed"). Watched, so the
       first fit after fonts.ready and every re-fit below update it. */
    if (window.ScrolleryHeading) {
        window.ScrolleryHeading.bind(sel, document.querySelector('.scroll-flow'));
    }

    sel.addEventListener('change', function () {
        document.body.setAttribute('data-sc-heading', sel.value);
        refit();

        /* Keep the URL honest, so a link copied off this page prints the heading the
           officer is looking at. Edited as text, as the hand's is: URLSearchParams
           would re-encode every other parameter. replaceState, not a navigation. */
        try {
            var search = window.location.search || '?';
            var re = /([?&]heading=)[^&]*/;
            var next = re.test(search)
                ? search.replace(re, '$1' + encodeURIComponent(sel.value))
                : search + (search === '?' ? '' : '&') + 'heading=' + encodeURIComponent(sel.value);
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: the attribute swap and the fit still worked */ }
    });
}());
</script>
<?php if (!empty($PrintLog) && is_array($PrintLog)): ?>
<script>
/*
 * The print log's beacon — scLogPrint().
 *
 * The log records PRINTS, not page loads: this page is also every preview, the View
 * link, each batch tab and every arms reload, and the server writes nothing for those.
 * This tells ScrolleryAjax/log_print that the run was sent to the printer, at most
 * once per page load, from three places: the gated Print (scPrintWhenReady, below),
 * auto-print, and `beforeprint` — which also catches Ctrl+P and the browser menu.
 *
 * It carries the run's identity, never a verdict: the endpoint re-runs the same gate
 * this page ran and writes only what passes. sendBeacon so a print that unloads or
 * closes the tab still lands; a keepalive fetch where sendBeacon is missing or
 * refuses. Never blocks the print, and a failure is silent.
 */
(function () {
    var cfg = <?= json_encode($PrintLog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var sent = false;

    window.scLogPrint = function () {
        if (sent || !cfg || !cfg.Url) { return; }
        sent = true;
        try {
            var body = new URLSearchParams();
            body.append('kind', cfg.Kind || '');
            body.append('csrf', cfg.Csrf || '');
            var p = cfg.Params || {};
            Object.keys(p).forEach(function (k) { body.append('p[' + k + ']', p[k]); });

            if (navigator.sendBeacon && navigator.sendBeacon(cfg.Url, body)) { return; }
            if (window.fetch) {
                window.fetch(cfg.Url, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: { 'X-CSRF-Token': cfg.Csrf || '' }
                }).catch(function () {});
            }
        } catch (e) { /* logging never stands between an officer and the print */ }
    };

    window.addEventListener('beforeprint', function () { window.scLogPrint(); });
}());
</script>
<?php endif; ?>
<script>
/*
 * scPrintWhenReady — the one gated print, for the toolbar's Print and the options
 * sheet's. It waits on what ?print=1 waits on (minus `load`, which a person who can
 * see the preview has already had): the fonts and autofit pass, and any hand or
 * signature-face refit still in flight. A failsafe ends that wait regardless, so a
 * hanging font can never leave Print doing nothing.
 *
 * Then the artwork is flattened (scrollery-print-art.js), which usually finished while
 * the officer was looking at the preview. That is outside the failsafe, because cutting
 * it short sends a long run's remaining pages to the printer at full weight. But it is
 * the officer's call: after SKIP_MS the button turns into "Print now", and past CAP_MS
 * the dialog opens regardless. Pages not ready yet print from their original artwork.
 *
 * While it waits the toolbar's Print reads "Preparing…", is aria-disabled and carries
 * aria-busy, so a second click cannot queue a second dialog and a screen reader
 * hears that something is happening.
 */
(function () {
    var FAILSAFE_MS = 10000;
    var SKIP_MS = 5000;
    var CAP_MS = 240000;
    var btn = document.getElementById('sc-print');
    var pending = false;
    var skip = null;        // prints at once; set while that is on offer

    function settled(p) {
        return (p && typeof p.then === 'function')
            ? p.then(function () {}, function () {})
            : Promise.resolve();
    }

    function busy(on) {
        if (!btn) { return; }
        if (on) {
            btn.setAttribute('data-sc-label', btn.textContent);
            btn.textContent = 'Preparing…';
            btn.setAttribute('aria-busy', 'true');
            btn.setAttribute('aria-disabled', 'true'); // not `disabled`: that would drop focus
            btn.style.cursor = 'progress';
        } else {
            btn.textContent = btn.getAttribute('data-sc-label') || 'Print';
            btn.removeAttribute('aria-busy');
            btn.removeAttribute('aria-disabled');
            btn.style.cursor = '';
        }
    }

    window.scPrintWhenReady = function () {
        if (pending) { if (skip) { skip(); } return; }
        pending = true;
        busy(true);
        var fired = false;
        function print() {
            busy(false);
            pending = false;
            if (window.scLogPrint) { window.scLogPrint(); }
            window.print();
        }
        function go() {
            if (fired) { return; }
            fired = true;
            var Art = window.ScrolleryPrintArt;
            if (!Art) { print(); return; }

            var over = false, count = '';
            function label() {
                if (!btn || over) { return; }
                btn.textContent = skip ? 'Print now' + (count ? ' (' + count + ' ready)' : '')
                    : 'Preparing' + (count ? ' ' + count : '') + '…';
            }
            function finish() {
                if (over) { return; }
                over = true;
                skip = null;
                window.clearTimeout(offer);
                window.clearTimeout(cap);
                print();
            }
            var offer = window.setTimeout(function () {
                skip = finish;
                if (btn) { btn.removeAttribute('aria-disabled'); btn.style.cursor = ''; }
                label();
            }, SKIP_MS);
            var cap = window.setTimeout(finish, CAP_MS);
            Art.prepare(function (done, total) {
                if (total > 1) { count = done + ' of ' + total; }
                label();
            }).then(finish, finish);
        }
        var A = window.ScrolleryAutofit, Hand = window.ScrolleryHand, Sig = Hand && Hand.sig;
        Promise.all([
            settled(A ? A.ready : (document.fonts && document.fonts.ready)),
            settled(Hand && Hand.ready ? Hand.ready() : null),
            settled(Sig && Sig.ready ? Sig.ready() : null),
            settled(window.ScrolleryUploadedSig && window.ScrolleryUploadedSig.ready ? window.ScrolleryUploadedSig.ready() : null)
        ]).then(go, go);
        window.setTimeout(go, FAILSAFE_MS);
    };

    if (btn) { btn.addEventListener('click', function () { window.scPrintWhenReady(); }); }
}());
</script>
<script>
/*
 * The options sheet — open, close, focus, and the run's arms.
 *
 * The five controls inside it are bound by the blocks above exactly as they were when
 * they sat in the toolbar (they find their elements by id, and moving the markup moved
 * nothing they depend on). This block only owns the dialog around them, plus the one
 * choice that cannot be applied in place.
 *
 * A dialog by the usual contract: focus moves in on open and back to the button on
 * close; Esc, the scrim and Done close it; Tab is held inside. No native dialogs.
 */
(function () {
    var layer  = document.getElementById('sc-sheet-layer');
    var sheet  = document.getElementById('sc-sheet');
    var opener = document.getElementById('sc-configure');
    if (!layer || !sheet || !opener) { return; }

    /* One query-string edit, done as text for the reason the blocks above give:
       URLSearchParams would re-encode every other parameter, Route's slashes
       included. value === null removes the parameter. */
    function withParam(search, name, value) {
        var re = new RegExp('([?&])' + name + '(?:=[^&]*)?(&|$)');
        var s = search || '';
        while (re.test(s)) {
            s = s.replace(re, function (m, lead, tail) { return tail ? lead : ''; });
        }
        if (value === null) { return s; }
        return (s === '' || s === '?' ? '?' : s + '&') + name + '=' + encodeURIComponent(value);
    }

    function replaceSearch(next) {
        try {
            window.history.replaceState(null, '', window.location.pathname + next + window.location.hash);
        } catch (e) { /* older browser: nothing depends on it */ }
    }

    function isOpen() { return !layer.hidden; }

    /* A hand or signature listbox open inside the sheet. Its own Escape and outside
       click close it, and the first of either must do only that. */
    function menuOpen() { return !!sheet.querySelector('.sc-hand-menu:not([hidden])'); }

    /* Visible, enabled controls in document order. The enhanced <select>s are
       display:none behind their listbox triggers, so offsetParent filters them out. */
    function focusables() {
        var all = sheet.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled])');
        var out = [];
        for (var i = 0; i < all.length; i++) {
            if (all[i].offsetParent !== null) { out.push(all[i]); }
        }
        return out;
    }

    function open() {
        if (isOpen()) { return; }
        layer.hidden = false;
        opener.setAttribute('aria-expanded', 'true');
        /* The first CHOICE, not the header's close button, which comes first in the
           DOM — landing on "Close" invites closing what was just opened. */
        var body = sheet.querySelector('.sc-sheet-body');
        var f = focusables();
        var first = null;
        for (var i = 0; i < f.length && !first; i++) { if (body && body.contains(f[i])) { first = f[i]; } }
        (first || f[0] || sheet).focus();
    }

    function close() {
        if (!isOpen()) { return; }
        /* An open listbox is closed the way scrollery-hand.js closes one on any
           outside press, so its own state does not outlive the sheet. */
        if (menuOpen()) { document.body.dispatchEvent(new Event('pointerdown', { bubbles: true })); }
        layer.hidden = true;
        opener.setAttribute('aria-expanded', 'false');
        /* &configure=1 has done its job; a copied link or a refresh should open on the
           certificates, not on the sheet. */
        replaceSearch(withParam(window.location.search, 'configure', null));
        opener.focus();
    }

    opener.addEventListener('click', open);

    var closers = sheet.querySelectorAll('[data-sc-sheet-close]');
    for (var c = 0; c < closers.length; c++) { closers[c].addEventListener('click', close); }

    /* The scrim. Remembered at pointerdown because scrollery-hand.js closes an open
       listbox on that same press, before the click arrives. */
    var menuWasOpen = false;
    layer.addEventListener('pointerdown', function (e) {
        if (e.target === layer) { menuWasOpen = menuOpen(); }
    });
    layer.addEventListener('click', function (e) {
        if (e.target === layer && !menuWasOpen) { close(); }
        menuWasOpen = false;
    });

    /* Capture on window, so this runs before the listbox's own handlers and can see
       whether a list was open when the key went down. */
    window.addEventListener('keydown', function (e) {
        if (!isOpen()) { return; }
        if (e.key === 'Escape' || e.key === 'Esc') {
            if (menuOpen()) { return; }
            e.preventDefault();
            close();
            return;
        }
        if (e.key !== 'Tab') { return; }
        var f = focusables();
        if (!f.length) { e.preventDefault(); return; }
        var first = f[0], last = f[f.length - 1], at = document.activeElement;
        if (e.shiftKey && (at === first || !sheet.contains(at))) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && (at === last || !sheet.contains(at))) {
            e.preventDefault();
            first.focus();
        }
    }, true);

    /* Focus that escapes anyway (a click on the page behind through a gap, a screen
       reader's own navigation) is brought back. */
    document.addEventListener('focusin', function (e) {
        if (isOpen() && !sheet.contains(e.target)) {
            var f = focusables();
            (f[0] || sheet).focus();
        }
    });

    /* The sheet's own Print: close the sheet, then the same gate as the toolbar's
       (scPrintWhenReady, the block above). The court planner's tab lands here
       straight from a load, so the fonts may well still be in flight. */
    var printBtn = document.getElementById('sc-sheet-print');
    if (printBtn) {
        printBtn.addEventListener('click', function () {
            close();
            if (window.scPrintWhenReady) { window.scPrintWhenReady(); } else { window.print(); }
        });
    }

    /* The run's arms. Drawn server-side, so a change is a reload: &heraldry= set (or
       removed, for Automatic, which is what an absent parameter means), &print dropped
       so the reload does not throw up the print dialog, and &configure=1 so the sheet
       is open again when the page comes back. replace(), not a new history entry, for
       the reason the other four use replaceState.

       Back would lose its target across the reload (the referrer becomes this page,
       which the server refuses as a Back target), so it rides in sessionStorage for
       exactly one load and is taken back off below. */
    var BACK_KEY = 'sc-back-keep';
    var back = document.getElementById('sc-back');
    try {
        var kept = window.sessionStorage.getItem(BACK_KEY);
        if (kept !== null) {
            window.sessionStorage.removeItem(BACK_KEY);
            if (back && kept.indexOf(window.location.origin + '/') === 0) { back.href = kept; }
        }
    } catch (e) { /* private mode: Back falls back to the server's choice */ }

    /* The two server-drawn choices — the arms (&heraldry=) and the Version
       (&variant=) — share one reload path. `fallback` is the value an absent
       parameter already means, so choosing it clears the parameter. */
    function bindReloadGroup(group, attr, param, fallback, noun) {
        if (!group) { return; }
        group.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('[' + attr + ']') : null;
            if (!btn || btn.getAttribute('aria-pressed') === 'true' || group.getAttribute('aria-busy') === 'true') { return; }
            var key = btn.getAttribute(attr);
            var go = function () { reloadWith(group, attr, btn, param, key === fallback ? null : key); };

            /* An uploaded signature lives only in this page. It is carried across the
               reload in sessionStorage (scrollery-sig-upload.js); when that cannot be
               stored — quota, private mode — ask before throwing it away. */
            var Up = window.ScrolleryUploadedSig;
            if (Up && Up.has() && !Up.keepForReload()) {
                var msg = 'Changing the ' + noun + ' reloads the page, and your uploaded signature could not be kept. You will need to upload it again.';
                if (typeof window.orkConfirm === 'function') {
                    window.orkConfirm(msg, go, { title: 'Discard the signature?', okLabel: 'Change ' + noun });
                } else {
                    askInline(group, attr, noun, msg, go);
                }
                return;
            }
            go();
        });
    }

    bindReloadGroup(document.getElementById('sc-arms'), 'data-heraldry', 'heraldry', 'auto', 'heraldry');
    /* No fallback for the Version: every plate is named on the URL, because an absent
       &variant= is the order's FIRST plate only by BuildScroll()'s fallback. */
    bindReloadGroup(document.getElementById('sc-variant'), 'data-variant', 'variant', null, 'version');

    /* This page loads no revised.js, so window.orkConfirm is normally absent; the
       fallback is a note in the group with the two choices, never a native dialog. */
    function askInline(arms, attr, noun, message, onYes) {
        var group = arms.parentNode;
        var old = group.querySelector('.sc-arms-ask');
        if (old) { old.remove(); }
        var box = document.createElement('div');
        box.className = 'sc-opt-note sc-arms-ask';
        box.setAttribute('role', 'alert');
        var text = document.createElement('p');
        text.style.margin = '0 0 8px';
        text.textContent = message;
        var yes = document.createElement('button');
        yes.type = 'button';
        yes.className = 'sc-btn sc-btn-primary';
        yes.textContent = 'Change ' + noun;
        var no = document.createElement('button');
        no.type = 'button';
        no.className = 'sc-btn';
        no.style.marginLeft = '6px';
        no.textContent = 'Keep signature';
        yes.addEventListener('click', function () { box.remove(); onYes(); });
        no.addEventListener('click', function () {
            box.remove();
            var current = arms.querySelector('[aria-pressed="true"]');
            if (current) { current.focus(); }
        });
        box.appendChild(text);
        box.appendChild(yes);
        box.appendChild(no);
        group.appendChild(box);
        no.focus();
    }

    function reloadWith(arms, attr, btn, param, value) {
        var pressed = arms.querySelectorAll('[' + attr + ']');
        for (var i = 0; i < pressed.length; i++) {
            pressed[i].setAttribute('aria-pressed', pressed[i] === btn ? 'true' : 'false');
        }
        arms.setAttribute('aria-busy', 'true');

        try { if (back) { window.sessionStorage.setItem(BACK_KEY, back.href); } } catch (err) { /* see above */ }

        var next = withParam(window.location.search, 'print', null);
        next = withParam(next, param, value);
        next = withParam(next, 'configure', '1');
        window.location.replace(window.location.pathname + next + window.location.hash);
    }

    if (document.body.getAttribute('data-sc-configure') === '1') { open(); }
}());
</script>
<?php if (!empty($AutoPrint)): ?>
<script>
/*
 * Auto-print used to be `window.addEventListener('load', print)`. `load` waits on
 * roughly 4 MB of certificate art and does not wait on a webfont at all, so the
 * print dialog could — and did — open before BlackChancery and Averia arrived. All
 * five faces are font-display:block, so what got printed was Times, or nothing.
 *
 * The gate is now all three things that have to be true: the page loaded, the fonts
 * resolved, and the autofit pass finished (it is itself gated on the fonts, because
 * measuring the fallback serif measures the wrong thing).
 *
 * The failsafe is not optional. A font 404 settles document.fonts.ready, but a
 * hanging image request does not settle `load`, and an old browser may have no
 * FontFaceSet at all — either way this must end at the cue rather than at a page that
 * never gives it.
 *
 * &print=1 no longer opens the print dialog. Every "Print" link in the module and the
 * composer's Print button still arrive with it, but the page now shows the
 * certificate and, once it has finished setting its type, pulses the toolbar's Print
 * button twice to say where printing happens. The officer looks first and prints on
 * purpose. Nothing is logged here: the Print button's own gated path logs the run
 * when it is actually sent to the printer.
 */
(function () {
    var FAILSAFE_MS = 10000;
    var fired = false;

    function go() {
        if (fired) { return; }
        fired = true;
        var btn = document.getElementById('sc-print');
        if (!btn) { return; }
        btn.classList.remove('sc-btn-pulse');
        void btn.offsetWidth; /* restart the animation if the class was already there */
        btn.classList.add('sc-btn-pulse');
        btn.addEventListener('animationend', function () {
            btn.classList.remove('sc-btn-pulse');
        }, { once: true });
        /* Reduced motion has no animation to end it; the static cue clears itself. */
        window.setTimeout(function () { btn.classList.remove('sc-btn-pulse'); }, 4000);
    }

    function settled(p) {
        return (p && typeof p.then === 'function')
            ? p.then(function () {}, function () {})
            : Promise.resolve();
    }

    var loaded = document.readyState === 'complete'
        ? Promise.resolve()
        : new Promise(function (resolve) {
            window.addEventListener('load', resolve, { once: true });
        });

    var fitted = window.ScrolleryAutofit
        ? settled(window.ScrolleryAutofit.ready)
        : settled(document.fonts && document.fonts.ready);

    /* A remembered hand or signature face is applied in place and was not preloaded;
       their refits are the last things that have to finish. */
    var Hand = window.ScrolleryHand;
    var Sig = Hand && Hand.sig;
    var handed = settled(Hand && Hand.ready ? Hand.ready() : null);
    var signed = settled(Sig && Sig.ready ? Sig.ready() : null);
    /* A signature image carried from the composer or an earlier batch (&sigrun=). */
    var Up = window.ScrolleryUploadedSig;
    var imaged = settled(Up && Up.ready ? Up.ready() : null);

    Promise.all([loaded, fitted, handed, signed, imaged]).then(go, go);
    window.setTimeout(go, FAILSAFE_MS);
}());
</script>
<?php endif; ?>
</body>
</html>
