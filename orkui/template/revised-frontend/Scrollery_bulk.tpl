<?php
/**
 * "Print Scrolls in Bulk" — an event's or a date range's awards in one pass.
 *
 * Awards without certificate artwork are listed separately rather than dropped
 * silently, so an officer is never handed fewer scrolls than they selected without
 * being told which and why.
 *
 * Wears the shared .rp-* tool-page shell, like the rest of the module: the search
 * is a sidebar filter card, the results are the table area. That is also the
 * better shape for the form — stacked in a 360px column the four filters read as
 * a list, where the old single flex row wrapped unpredictably.
 */
$scope     = is_array($Scope ?? null) ? $Scope : [];
$events    = is_array($Events ?? null) ? $Events : [];

/*
 * The raw event-id field is a fallback for an event the picker does not list (it holds
 * at most 200). It is prefilled ONLY in that case: refilled with a listed event every
 * run, clearing the picker would still filter to the old event, because the controller
 * falls back to event_id whenever the select is empty.
 */
$eventId       = (int) ($EventId ?? 0);
$eventInPicker = false;
foreach ($events as $e) {
    if ((int) ($e['EventId'] ?? 0) === $eventId) { $eventInPicker = true; break; }
}
$eventFallback = ($eventId > 0 && !$eventInPicker) ? $eventId : 0;
$printable = is_array($Printable ?? null) ? $Printable : [];
$excluded  = is_array($Excluded ?? null) ? $Excluded : [];
$hasRun    = !empty($HasRun);
$error     = (string) ($Error ?? '');
$maxRun    = (int) ($MaxRun ?? 200);
$chunk     = max(1, (int) ($PrintChunk ?? 25));
$base      = UIR . 'Scrollery/bulk/' . ($ScopeType ?? 'park') . '/' . (int) ($ScopeId ?? 0);
$scopeWord = htmlspecialchars((string) ($ScopeType ?? 'park'), ENT_QUOTES, 'UTF-8');

/* The Version column, as on `mine`: drawn only when some row's order ships more than
   one plate (Owl, Battle) — for most selections it would be a column of dashes. */
$hasVariants = false;
foreach ($printable as $r) {
    if (count(is_array($r['Variants'] ?? null) ? $r['Variants'] : []) > 1) {
        $hasVariants = true;
        break;
    }
}

/*
 * Paging. $Total is the TRUE printable count for the filter, not the size of this
 * page — an event with 488 printable awards says 488 even though 200 are listed.
 * $NextCursor is empty on the last page.
 *
 * $Truncated no longer means "the rest was discarded": it means "there is another
 * page", and the banner it drives had to change with it. Nothing is unreachable now.
 */
$total      = (int) ($Total ?? 0);
$shown      = count($printable);
$nextCursor = (string) ($NextCursor ?? '');
$hasMore    = $nextCursor !== '';

/* The filter, minus the cursor — what a "next page" link has to carry forward. */
$pageQuery = static function (string $cursor) use ($base, $EventId, $From, $To): string {
    $qs = [];
    if ((int) ($EventId ?? 0) > 0) { $qs['event'] = (int) $EventId; }
    if ((string) ($From ?? '') !== '') { $qs['from'] = (string) $From; }
    if ((string) ($To ?? '') !== '') { $qs['to'] = (string) $To; }
    if ($cursor !== '') { $qs['cursor'] = $cursor; }

    // "&param=", never "?param=" — the route already carries its own query string.
    return $base . ($qs === [] ? '' : '&' . http_build_query($qs));
};
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/scrollery-list.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/scrollery-list.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/scrollery-hand.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/scrollery-hand.css') ?>">
<style>
.sc-wrap     { max-width: 1300px; margin: 0 auto 60px; }
/* The filters stack in the sidebar; each is a labelled .adm-input / .adm-select. */
.sc-f        { margin-bottom: 11px; }
.sc-f label  { display: block; font-size: 10px; letter-spacing: .05em; text-transform: uppercase;
               color: var(--rp-text-muted); font-weight: 700; margin-bottom: 4px; }
.sc-f-row    { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.sc-submit   { display: flex; gap: 8px; margin-top: 14px; }

/* The recipient's standing, in the SAME chip the composer's own player
   autocomplete draws (scrollery.js render(), and revised.js's canonical kn-ac
   renderer behind it). The declarations are that chip's, moved off the inline
   style and onto a class because this one is emitted in a PHP loop; a second
   visual treatment for the same fact is how two surfaces start disagreeing about
   who is suspended.

   MEASURED, not assumed. "suspended" carries its own ground, so white on #c53030 is
   5.47:1 in either theme and needs nothing. "inactive" is bare text on the table, and
   #e53e3e falls to 3.96:1 against the dark body — so it gets the dark lift every other
   red on this page already has (.sc-warn does the same in scrollery-list.css). #fc8181 is
   6.68:1 there, and is the tone revised.css already uses for dark-mode red text.

   Left alone in LIGHT mode on purpose, at the autocomplete's own #e53e3e — which is
   4.13:1 and therefore short of AA for 10px bold. Changing it here would make the
   bulk table a visibly different red from the composer's dropdown, which is the split
   this class exists to avoid; the fix belongs to the shared chip (revised.js's kn-ac
   renderer and its twin in scrollery.js), and is reported rather than made in one
   table. */
.sc-chip-suspended { margin-left: 6px; background: #c53030; color: #fff; font-size: 10px;
                     font-weight: 600; padding: 1px 5px; border-radius: 3px; }
.sc-chip-inactive  { margin-left: 6px; color: #e53e3e; font-size: 10px; font-weight: 600; }

html[data-theme="dark"] .sc-chip-inactive { color: #fc8181; }

/* "Can't find the event?" — the raw event-id fallback, folded away. */
.sc-event-more > summary { cursor: pointer; font-size: 12px; color: var(--rp-text-muted); margin-bottom: 6px; }
.sc-event-more > summary:hover,
.sc-event-more > summary:focus-visible { color: #2b6cb0; }
.sc-event-more[open] > summary { margin-bottom: 8px; }

/* The per-row Version picker, sized as on `mine`. */
.sc-variant  { font-size: 12px; padding: 3px 24px 3px 6px; min-width: 132px; }
.sc-th-hint  { border-bottom: 1px dotted currentColor; cursor: help; }
html[data-theme="dark"] .sc-event-more > summary:hover,
html[data-theme="dark"] .sc-event-more > summary:focus-visible { color: #90cdf4; }

</style>

<div class="rp-root sc-wrap">

    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fa-solid fa-layer-group rp-header-icon"></i>
                <h1 class="rp-header-title">Print Scrolls in Bulk</h1><button type="button" class="orkdoc-help-btn" data-tip="Learn more about Printing Scrolls as an Officer in the ORK help library." aria-label="Learn more about Printing Scrolls as an Officer in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('officer-scroll-printing')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
            </div>
            <?php /* Scope switcher — see the note on the same block in Scrollery_create.tpl.
                     Every target has already been through the controller's may_issue_for(). */ ?>
            <div class="rp-header-scope">
                <span class="rp-scope-chip">
                    <i class="fa-solid <?= ($ScopeType ?? 'park') === 'kingdom' ? 'fa-crown' : 'fa-shield-halved' ?>"></i>
                    <?= htmlspecialchars((string) ($scope['Display'] ?? trim(($scope['Title'] ?? '') . ' ' . ($scope['Name'] ?? ''))), ENT_QUOTES, 'UTF-8') ?>
                </span>
                <?php foreach (is_array($OtherScopes ?? null) ? $OtherScopes : [] as $s): ?>
                    <a class="rp-scope-chip" href="<?= UIR ?>Scrollery/bulk/<?= $s['Type'] ?>/<?= (int) $s['Id'] ?>">
                        <span class="rp-scope-chip-label">Switch to</span>
                        <i class="fa-solid <?= $s['Type'] === 'kingdom' ? 'fa-crown' : 'fa-shield-halved' ?>"></i>
                        <?= htmlspecialchars($s['Label'], ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="rp-header-actions">
            <a class="rp-btn-ghost" href="<?= UIR ?>Scrollery">
                <i class="fa-solid fa-arrow-left"></i> Back
            </a>
        </div>
    </div>

    <div class="rp-body">
        <div class="rp-sidebar rp-sidebar-wide">
            <div class="rp-filter-card">
                <div class="rp-filter-card-header"><i class="fa-solid fa-filter"></i> Find awards</div>
                <div class="rp-filter-card-body">
                    <form method="get" action="<?= HTTP_UI ?>index.php" id="sc-find">
                        <input type="hidden" name="Route" value="Scrollery/bulk/<?= ($ScopeType ?? 'park') ?>/<?= (int) ($ScopeId ?? 0) ?>">

                        <div class="sc-f">
                            <label for="sc-event-pick">Event</label>
                            <?php if ($events !== []): ?>
                                <select id="sc-event-pick" name="event" class="adm-select">
                                    <option value="">All events in range</option>
                                    <?php foreach ($events as $e): ?>
                                        <option value="<?= (int) $e['EventId'] ?>"<?= (int) $e['EventId'] === (int) ($EventId ?? 0) ? ' selected' : '' ?>>
                                            <?= htmlspecialchars((string) $e['Label'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <select id="sc-event-pick" name="event" class="adm-select" disabled>
                                    <option value="">No events with printable awards in this scope</option>
                                </select>
                            <?php endif; ?>
                        </div>

                        <div class="sc-f-row">
                            <div class="sc-f">
                                <label for="sc-from">From</label>
                                <input type="date" id="sc-from" name="from" class="adm-input"
                                       value="<?= htmlspecialchars((string) ($From ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="sc-f">
                                <label for="sc-to">To</label>
                                <input type="date" id="sc-to" name="to" class="adm-input"
                                       value="<?= htmlspecialchars((string) ($To ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>

                        <?php /* The hand. In the search card because the choice has to be
                                 made before the run is opened — batchUrl() carries it onto
                                 every tab it opens. Same list and same remembered value as
                                 the picker on the print page and the composer; see
                                 script/scrollery-hand.js. */ ?>
                        <div class="sc-f">
                            <label for="sc-face">Hand (lettering)</label>
                            <select id="sc-face" class="adm-select">
                                <?php foreach (Scroll::HandChoices() as $handKey => $handDef): ?>
                                <option value="<?= scroll_e($handKey) ?>" <?= $handDef['family'] !== '' ? 'data-face-family="' . scroll_e($handDef['family']) . '"' : '' ?><?= $handKey === Scroll::DEFAULT_HAND ? ' selected' : '' ?>><?= scroll_e(Scroll::HandOptionLabel((string) $handKey)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php /* Carried onto every tab the run opens. Any award, not only
                                 a composed one. */ ?>
                        <div class="sc-f">
                            <label class="sc-opt-check" for="sc-lines">
                                <input type="checkbox" id="sc-lines" checked> Reason lines
                            </label>
                        </div>

                        <?php /* Behind a disclosure: it is a rescue for an event the picker does
                                 not list, not a second way to pick one. Open on load only when
                                 it is the field doing the filtering. */ ?>
                        <details class="sc-f sc-event-more"<?= $eventFallback > 0 ? ' open' : '' ?>>
                            <summary>Can&rsquo;t find the event?</summary>
                            <label for="sc-event">Event id</label>
                            <input type="number" id="sc-event" name="event_id" min="0" class="adm-input"
                                   value="<?= $eventFallback ?: '' ?>" placeholder="The event's id number">
                            <p class="sc-hint">Used only when no event is chosen in the list above.</p>
                        </details>

                        <div class="sc-submit">
                            <button type="submit" class="adm-btn adm-btn-primary">
                                <i class="fa-solid fa-magnifying-glass"></i> Find awards
                            </button>
                        </div>

                        <p class="sc-hint">
                            Only awards granted by this <?= $scopeWord ?> are listed, whichever
                            filters you use — at a shared event, another <?= $scopeWord ?>'s
                            awards are not included. An event and a date range combine: give
                            both to narrow a large event. Results come <?= $maxRun ?> at a
                            time with a link to the next page, so a large court is reachable
                            in full.
                        </p>
                    </form>
                </div>
            </div>
        </div>

        <div class="rp-table-area">

            <?php if ($error !== ''): ?>
                <div class="sc-alert sc-alert-error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php /* The old banner here said the selection had been "cut off" and told the
                     officer to narrow by date — advice that could not reach row 201 of a
                     488-award court, because the query was capped with no offset. It
                     pages now, so this is a pager and not an apology. */ ?>
            <?php $onLaterPage = (string) ($Cursor ?? '') !== ''; ?>
            <?php if ($hasRun && $error === '' && ($total > $shown || $onLaterPage)): ?>
                <div class="sc-alert" role="status">
                    <?php if ($hasMore): ?>
                        Showing <strong><?= $shown ?></strong> of <strong><?= $total ?></strong>
                        printable award<?= $total === 1 ? '' : 's' ?>.
                        <a href="<?= htmlspecialchars($pageQuery($nextCursor), ENT_QUOTES, 'UTF-8') ?>">
                            Next <?= min($maxRun, max(0, $total - $shown)) ?> &rarr;
                        </a>
                        Each page prints on its own; nothing in this selection is out of reach.
                    <?php else: ?>
                        The last <strong><?= $shown ?></strong> of <strong><?= $total ?></strong>
                        printable award<?= $total === 1 ? '' : 's' ?>.
                        <a href="<?= htmlspecialchars($pageQuery(''), ENT_QUOTES, 'UTF-8') ?>">
                            &larr; Back to the first page
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php /* Kept for the rare row the WHERE cannot reject, but it is now
                     near-always empty: officer positions and the excluded classes are
                     filtered in SQL rather than in PHP. The wording no longer claims
                     "no certificate artwork" as the reason, because for most of what
                     used to land here the reason is policy, not missing art. */ ?>
            <?php if ($hasRun && $excluded !== []): ?>
                <div class="sc-alert">
                    <strong><?= count($excluded) ?></strong>
                    award<?= count($excluded) === 1 ? '' : 's' ?> in this selection
                    <?= count($excluded) === 1 ? 'is' : 'are' ?> not listed below &mdash;
                    Scrollery either has no scroll for
                    <?= count($excluded) === 1 ? 'it' : 'them' ?> or deliberately does not
                    print <?= count($excluded) === 1 ? 'it' : 'them' ?>:
                    <?php
                    $names = array_values(array_unique(array_map(
                        static fn ($r) => (string) $r['Title'],
                        $excluded
                    )));
                    sort($names);
                    echo htmlspecialchars(implode(', ', array_slice($names, 0, 12)), ENT_QUOTES, 'UTF-8');
                    if (count($names) > 12) {
                        echo ' and ' . (count($names) - 12) . ' more';
                    }
                    ?>
                </div>
            <?php endif; ?>

            <?php if (!$hasRun): ?>
                <div class="sc-empty">
                    Pick an event or a date range on the left, then choose
                    <strong>Find awards</strong>.
                </div>
            <?php elseif ($error === ''): ?>
                <?php if ($printable === []): ?>
                    <div class="sc-empty">No awards with scroll artwork matched that selection.</div>
                <?php else: ?>
                    <table class="sc-table">
                        <thead>
                            <tr>
                                <?php /* Unchecked. A date-range search over a busy weekend
                                         legitimately returns 50-100 rows, and "print all of
                                         them" is not a safe default for an action that
                                         commits card stock. */ ?>
                                <th class="sc-check"><input type="checkbox" id="sc-all" aria-label="Select all"></th>
                                <th>Recipient</th>
                                <th>Order</th>
                                <th>Rank</th>
                                <th>Awarded</th>
                                <th>Given by</th>
                                <?php if ($hasVariants): ?><th><span class="sc-th-hint" title="Some orders were drawn in more than one style: Battle in Arcane and Martial, the Owl in Parchment, Cyanotype and Transparency. Pick which one to print. Every other order has one.">Version</span></th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($printable as $r): ?>
                            <?php
                            /*
                             * Standing markers. The row prints the recipient plain
                             * otherwise, while the composer's own autocomplete has
                             * always marked these — so an officer could see that a
                             * name was suspended while choosing it by hand and not
                             * while printing two hundred of them.
                             *
                             * NOT a filter, and NOT unchecked by default: a suspended
                             * member's past award is still theirs and the record is
                             * still true. This is only so the officer sees it before
                             * the paper does.
                             *
                             * Read with array_key_exists rather than a truthiness
                             * test. Absent is a third state: a row shape that does
                             * not carry the columns must draw NO chip, which is not
                             * the same as drawing an "active" one. `Active` in
                             * particular defaults to 1 in the model, so a plain
                             * `(int) ($r['Active'] ?? 1) === 0` would read the same
                             * either way and hide the distinction.
                             */
                            $suspended = array_key_exists('Suspended', $r) && (int) $r['Suspended'] === 1;
                            $inactive  = array_key_exists('Active', $r) && (int) $r['Active'] === 0;
                            ?>
                            <tr>
                                <td class="sc-check">
                                    <input type="checkbox" class="sc-pick" value="<?= (int) $r['AwardsId'] ?>"
                                           aria-label="Print <?= htmlspecialchars((string) $r['Recipient'], ENT_QUOTES, 'UTF-8') ?>">
                                </td>
                                <td>
                                    <?= htmlspecialchars((string) $r['Recipient'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php if ($suspended): ?><span class="sc-chip-suspended">suspended</span><?php endif; ?>
                                    <?php if ($inactive): ?><span class="sc-chip-inactive">inactive</span><?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars((string) $r['Title'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int) $r['Rank'] > 0 ? (int) $r['Rank'] : '&mdash;' ?></td>
                                <td><?= htmlspecialchars((string) $r['PrettyDate'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $r['GivenBy'], ENT_QUOTES, 'UTF-8') ?></td>
                                <?php if ($hasVariants): ?>
                                    <?php $rowVariants = is_array($r['Variants'] ?? null) ? $r['Variants'] : []; ?>
                                    <td>
                                        <?php if (count($rowVariants) > 1): ?>
                                            <?php /* The same control as `mine`. One render URL carries one
                                                     &variant=, so the run opens a batch per version chosen. */ ?>
                                            <label class="rp-sr-only" for="sc-variant-<?= (int) $r['AwardsId'] ?>">
                                                Version of <?= htmlspecialchars((string) $r['Title'], ENT_QUOTES, 'UTF-8') ?> for <?= htmlspecialchars((string) $r['Recipient'], ENT_QUOTES, 'UTF-8') ?>
                                            </label>
                                            <select class="adm-select sc-variant" id="sc-variant-<?= (int) $r['AwardsId'] ?>" data-sc-variant data-sc-order="<?= htmlspecialchars((string) $r['Title'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?php foreach ($rowVariants as $v): ?>
                                                    <option value="<?= htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst((string) $v), ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <span class="sc-hint" title="This award prints in one style only.">One version</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php /* The button says the real number, so "print" is never a leap in
                             the dark. The count is role="status" — it changes on every
                             tick, and an alert would interrupt a screen reader each time.
                             The one thing that IS an alert, the refusal past MAX_RUN (the
                             only feedback the button gives then), has its own node. */ ?>
                    <div class="sc-bar">
                        <button type="button" class="adm-btn adm-btn-primary" id="sc-print-bulk">
                            <i class="fa-solid fa-print"></i> <span id="sc-print-label">Print selected</span>
                        </button>
                        <?php /* "all" is all on THIS PAGE — the only rows that have a
                                 checkbox. The banner above carries the true total, so the
                                 two together never overstate what one click does. */ ?>
                        <button type="button" class="adm-btn adm-btn-ghost" id="sc-select-all">
                            Select all <?= $shown ?> on this page
                        </button>
                        <button type="button" class="adm-btn adm-btn-ghost" id="sc-select-none">
                            Select none
                        </button>
                        <span class="sc-count" id="sc-selected-count" role="status"></span>
                        <span class="sc-count sc-warn" id="sc-run-refusal" role="alert"></span>
                    </div>
                    <?php /* Filled by the print button on every run: a link per batch,
                             the first included, because a blocked popup is otherwise
                             invisible (window.open with noopener returns null whether it
                             opened or not). role="status" because it appears after the
                             officer's own click and tells them where the run went. */ ?>
                    <div class="sc-bar sc-batches" id="sc-batches" role="status"></div>
                    <p class="sc-hint">
                        Tick a row, then shift-click another to select everything between them.
                        Printing opens a preview first &mdash; nothing reaches the printer until
                        you choose Print there. Runs of more than <?= $chunk ?> open in
                        batches of <?= $chunk ?>, one tab each: a full page of scrolls is
                        a large image and browsers stop rendering them past about that many.
                        <?php if ($hasVariants): ?>Rows set to different versions open in
                        separate batches, one version per batch.<?php endif; ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>

        </div>
    </div>
</div>

<?php /* revised.js carries the CRM's own themed confirm (window.orkConfirm) and its
         .ork-confirm-* styles are already in revised.css, which this page links.
         Native confirm() is not an option — it freezes the browser automation. */ ?>
<?php /*
    Date fields.

    Flatpickr with altInput, as on Eventcreate/Eventnew/Kingdomnew/Parknew: the
    officer reads "September 7, 2026" while the hidden real input keeps the Y-m-d
    the route parses. A native <input type="date"> renders as `mm/dd/yyyy` on a US
    locale and `dd/mm/yyyy` elsewhere, which on a form about award DATES is exactly
    the field you do not want ambiguous.

    No time component here, so altFormat is date-only rather than the module's usual
    'F j, Y  h:i K' — an award is granted on a day, not at an hour.

    Guarded on `window.flatpickr`: the CDN is third party, and a date field that
    falls back to the native picker is a cosmetic loss, not a broken form.
*/ ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
(function () {
    if (!window.flatpickr) { return; }
    var opts = {
        dateFormat: 'Y-m-d',
        altInput:   true,
        altFormat:  'F j, Y',
        allowInput: true
    };
    ['#sc-from', '#sc-to'].forEach(function (sel) {
        if (document.querySelector(sel)) { flatpickr(sel, opts); }
    });
}());
</script>
<script>
/* The picker wins: an event chosen in the list empties the raw-id fallback on submit,
   so a stale id can never ride along (and the URL stays clean). */
(function () {
    var form = document.getElementById('sc-find'),
        pick = document.getElementById('sc-event-pick'),
        raw  = document.getElementById('sc-event');
    if (!form || !pick || !raw) { return; }
    form.addEventListener('submit', function () {
        if (pick.value !== '') { raw.value = ''; }
        if (raw.value === '') { raw.disabled = true; }
    });
    /* Back/forward cache: a restored page must not keep the field disabled. */
    window.addEventListener('pageshow', function () { raw.disabled = false; });
}());
</script>
<?php /* The ten display faces, so each <option> in the hand picker draws in the face
         it names. This page does not load scrollery.css and should not — see
         Scroll::HandSpecimenStyles(), which generates these from the same 'hands'
         data the picker reads.

         Inside a <template> so the rules are INERT until scrollery-hand.js adopts
         them on first contact with the control. A plain <style> here would declare
         the families, the options' own font-family would reference them, and Chrome
         would fetch all ten on page load — measured, ~290 KB on a page that is a
         list of awards and has no other use for them. */ ?>
<template id="sc-face-fonts"><style><?= Scroll::HandSpecimenStyles(HTTP_TEMPLATE . 'revised-frontend/style/fonts/') ?></style></template>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/scrollery-hand.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/scrollery-hand.js') ?>"></script>
<script>
/*
 * Nothing on this page is set in a certificate face — it is a search form and a list
 * of checkboxes — so the picker only has to remember the choice and let batchUrl()
 * read it. No re-lettering and no link rewriting: every URL here is built at the
 * moment the run is opened.
 */
(function () {
    if (!window.ScrolleryHand) { return; }
    window.ScrolleryHand.init(<?= json_encode(array_keys(Scroll::HandChoices())) ?>, <?= json_encode(Scroll::DEFAULT_HAND) ?>);
    window.ScrolleryHand.bind(document.getElementById('sc-face'));
    /* No callback: batchUrl() reads the store when the run is opened, so nothing on
       this page needs rebuilding when the box changes. */
    if (window.ScrolleryLines) { window.ScrolleryLines.bind(document.getElementById('sc-lines')); }
}());
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script>
(function () {
    'use strict';
    var MAX_RUN = <?= $maxRun ?>;
    // The browser's own limit, not the server's. One certificate is a 2550x3300
    // plate that decodes to ~33.7 MB of RGBA, so a 50-certificate tab touches
    // 500-840 MB of bitmap and the print rasteriser gives up. Runs are opened in
    // windows of this size.
    var CHUNK = <?= $chunk ?>;
    // Above this many pages, "Print" stops being a click and starts being a
    // decision about a ream of card stock, so it asks first.
    var CONFIRM_OVER = 20;
    // The true count for the filter, which is not the number of rows on this page.
    var TOTAL = <?= $total ?>;
    var all     = document.getElementById('sc-all'),
        btn     = document.getElementById('sc-print-bulk'),
        label   = document.getElementById('sc-print-label'),
        selAll  = document.getElementById('sc-select-all'),
        selNone = document.getElementById('sc-select-none'),
        batchBar = document.getElementById('sc-batches'),
        count   = document.getElementById('sc-selected-count'),
        refusal = document.getElementById('sc-run-refusal');
    if (!btn) { return; }

    var boxes = Array.prototype.slice.call(document.querySelectorAll('.sc-pick'));

    function picks() {
        return boxes.filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
    }

    function plural(n) { return n === 1 ? 'scroll' : 'scrolls'; }

    function sync() {
        var n = picks().length;
        // The button reads the real number rather than "Print selected", so the
        // size of what is about to happen is on the control itself.
        if (label) { label.textContent = n === 0 ? 'Print selected' : 'Print ' + n + ' ' + plural(n); }
        // Both numbers when they differ: how many are on this page, and how many the
        // filter actually matches. Reporting only the page would understate the run.
        var scope = boxes.length + ' on this page'
                  + (TOTAL > boxes.length ? ' of ' + TOTAL + ' matching' : '');
        count.textContent = n > MAX_RUN
            ? n + ' selected — ' + MAX_RUN + ' max per print run'
            : (n === 0 ? '' : n + ' of ' + scope + ' selected');
        count.classList.toggle('sc-warn', n > MAX_RUN);
        // The refusal answered one click; any change of selection retires it.
        if (refusal) { refusal.textContent = ''; }
        btn.disabled = n === 0;
        if (all) {
            all.checked       = n > 0 && n === boxes.length;
            all.indeterminate = n > 0 && n < boxes.length;
        }
    }

    function setAll(state) {
        boxes.forEach(function (c) { c.checked = state; });
        sync();
    }

    if (all)     { all.addEventListener('change', function () { setAll(all.checked); }); }
    if (selAll)  { selAll.addEventListener('click',  function () { setAll(true); }); }
    if (selNone) { selNone.addEventListener('click', function () { setAll(false); }); }

    // Shift-click selects the range between the last box clicked and this one, the
    // way every other checklist does. `click`, not `change`: only a click carries
    // shiftKey, and a keyboard toggle correctly falls through to the plain path.
    var lastIndex = -1;
    boxes.forEach(function (c, i) {
        c.addEventListener('click', function (e) {
            if (e.shiftKey && lastIndex > -1 && lastIndex !== i) {
                var from = Math.min(lastIndex, i), to = Math.max(lastIndex, i);
                for (var j = from; j <= to; j++) { boxes[j].checked = c.checked; }
            }
            lastIndex = i;
            sync();
        });
        c.addEventListener('change', sync);
    });

    /*
     * Open the run, in windows of CHUNK.
     *
     * The server will accept MAX_RUN in one URL, but the browser will not survive it
     * — each certificate is a full 2550x3300 plate and the print rasteriser runs out
     * of decoded bitmap somewhere well below 50. Chunking is per decision item 26.
     *
     * No &print=1 on any of them: the render route is the PREVIEW. Nothing reaches
     * the printer until the officer chooses Print on each tab, which is what makes a
     * long run recoverable when the heraldry turns out to be a placeholder.
     *
     * The render route re-checks permission for every id it is given, so a
     * hand-edited list cannot print someone else's award.
     *
     * &variant= is ONE value per render URL, so the run is split by the Version each
     * row asks for: every batch holds one version, and a batch never mixes them.
     * &sigrun= is the run's key, shared by every batch, so a signature image uploaded
     * in batch 1 is restored in the others (scrollery-sig-upload.js).
     */
    function batchUrl(b, run) {
        var url = <?= json_encode(UIR) ?> + 'Scrollery/render&awards=' + b.ids.join(',')
                + (b.variant ? '&variant=' + encodeURIComponent(b.variant) : '')
                + (run ? '&sigrun=' + run : '');

        /* Read at call time, not captured: the officer may change the hand between
           finding the awards and opening the run. A no-op if the module did not load,
           in which case the render page falls back to its own default. */
        if (window.ScrolleryHand) { url = window.ScrolleryHand.decorate(url, window.ScrolleryHand.get()); }
        if (window.ScrolleryLines) { url = window.ScrolleryLines.decorate(url, window.ScrolleryLines.get()); }
        return url;
    }

    /* The row's Version picker, or null for a row with none to choose. */
    function variantSelFor(id) {
        var box = boxes.filter(function (c) { return c.value === id; })[0];
        return box ? box.closest('tr').querySelector('[data-sc-variant]') : null;
    }

    /* A short random key for this run; letters and digits only, as the render page
       accepts. */
    function newRunKey() {
        return (Math.random().toString(36).slice(2, 10) + Date.now().toString(36)).replace(/[^a-z0-9]/g, '');
    }

    /*
     * Group by version, then chunk each group. BuildScroll() ignores a variant its
     * order does not list and draws the order's FIRST plate, so a row still on its
     * first plate fits any group whose version its order does not offer (an Owl on
     * parchment rides with a Battle on martial), and a row with no version to choose
     * fits any group. Deliberate choices make the groups first, so the defaults
     * cost no extra batch — a plain "select all" opens one run, not one per order.
     */
    function planBatches(ids) {
        var groups = [], defaults = [], plain = [];
        var fits = function (variant, row) {
            return variant === row.v || (row.v === row.plates[0] && row.plates.indexOf(variant) === -1);
        };
        var place = function (row) {
            var g = groups.filter(function (x) { return fits(x.variant, row); })[0];
            if (!g) { g = { variant: row.v, ids: [], orders: [] }; groups.push(g); }
            g.ids.push(row.id);
            // Orders this version actually applies to, for the batch label: a batch also
            // carries other orders on their own default version.
            if (row.plates.indexOf(g.variant) !== -1 && g.orders.indexOf(row.order) === -1) { g.orders.push(row.order); }
        };
        ids.forEach(function (id) {
            var sel = variantSelFor(id);
            if (!sel) { plain.push(id); return; }
            var row = { id: id, v: sel.value, order: sel.getAttribute('data-sc-order') || '', plates: Array.prototype.map.call(sel.options, function (o) { return o.value; }) };
            if (row.v === row.plates[0]) { defaults.push(row); } else { place(row); }
        });
        defaults.forEach(place);
        if (plain.length) {
            if (groups.length) { groups[0].ids = groups[0].ids.concat(plain); } else { groups.push({ variant: '', ids: plain, orders: [] }); }
        }
        var batches = [];
        groups.forEach(function (g) {
            for (var i = 0; i < g.ids.length; i += CHUNK) {
                batches.push({ variant: g.variant, orders: g.orders, ids: g.ids.slice(i, i + CHUNK) });
            }
        });
        return batches;
    }

    function openRun(ids) {
        var batches = planBatches(ids),
            run     = newRunKey();

        // The first batch opens on the click that asked for it. The rest do NOT get
        // opened in the same loop: every browser blocks all but the first popup from
        // one gesture, so a 100-certificate run would silently produce one tab and
        // three swallowed ones. They are offered as links instead — one gesture each,
        // nothing blocked, and the officer can work through them at printer speed.
        window.open(batchUrl(batches[0], run), '_blank', 'noopener');
        renderBatches(batches, run);
    }

    function renderBatches(batches, run) {
        if (!batchBar) { return; }
        batchBar.innerHTML = '';
        if (!batches.length) { return; }

        /* Every batch gets a link, the first included and even for a single batch:
           window.open() with noopener returns null whether or not the popup opened,
           so there is no telling a blocked first tab from an opened one, and the link
           is the way back to it. */
        var intro = document.createElement('span');
        intro.className = 'sc-count';
        intro.textContent = batches.length === 1
            ? 'The preview opened in a new tab. If your browser blocked it:'
            : 'Batch 1 of ' + batches.length + ' opened in a new tab (if your browser blocked it, use its link). Open the rest one at a time:';
        batchBar.appendChild(intro);

        var versions = batches.filter(function (b) { return b.variant; }).length > 0
            && batches.some(function (b) { return b.variant !== batches[0].variant; });
        batches.forEach(function (b, i) {
            var a = document.createElement('a'),
                n = b.ids.length;
            a.className = 'adm-btn adm-btn-ghost';
            a.target = '_blank';
            a.rel = 'noopener';
            a.href = batchUrl(b, run);
            // Name the version only when the run holds more than one.
            a.textContent = (batches.length === 1
                ? 'Open the preview — ' + n + ' ' + plural(n)
                : 'Batch ' + (i + 1) + ' — ' + n + ' ' + plural(n))
                + (versions && b.variant ? ' (' + (b.orders && b.orders.length ? b.orders.join(', ') + ': ' : '')
                    + b.variant.charAt(0).toUpperCase() + b.variant.slice(1) + ')' : '');
            batchBar.appendChild(a);
        });
    }

    btn.addEventListener('click', function () {
        var ids = picks();
        if (!ids.length) { return; }
        // One print run is capped server-side; say so here rather than let the
        // render route silently drop the tail.
        if (ids.length > MAX_RUN) {
            var why = 'Only ' + MAX_RUN + ' can be printed at once. Uncheck ' + (ids.length - MAX_RUN) + '.';
            if (refusal) { refusal.textContent = why; } else { count.textContent = why; }
            return;
        }
        if (refusal) { refusal.textContent = ''; }

        if (ids.length > CONFIRM_OVER && typeof window.orkConfirm === 'function') {
            // planBatches(), not ids / CHUNK: a run with two versions splits sooner.
            var n = planBatches(ids).length;
            window.orkConfirm(
                'This opens a preview of ' + ids.length + ' ' + plural(ids.length) +
                ' — one page each' +
                (n > 1 ? ', in ' + n + ' batches of up to ' + CHUNK + '. The first opens now and '
                       + 'the rest appear as links to open one at a time.'
                       : '. Nothing prints until you choose Print on that page.'),
                function () { openRun(ids); },
                { title: 'Print ' + ids.length + ' ' + plural(ids.length) + '?',
                  okLabel: 'Open preview', danger: false }
            );
            return;
        }
        openRun(ids);
    });

    sync();
}());
</script>
