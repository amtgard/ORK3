<?php
$court       = $Court        ?? [];
$courtAwards = $CourtAwards  ?? [];
$courtNotes  = $CourtNotes   ?? [];
// The running order is the awards and the notes (non-award line items) together,
// by their shared sort_order — an award ahead of a note on a tie, same as the
// client merge in cpApplyServerOrderFull.
$cpLines = array_merge($courtAwards, $courtNotes);
usort($cpLines, function ($a, $b) {
    $an = isset($a['CourtNoteId']);
    $bn = isset($b['CourtNoteId']);
    return [$a['SortOrder'], (int)$an, $an ? $a['CourtNoteId'] : $a['CourtAwardId']]
       <=> [$b['SortOrder'], (int)$bn, $bn ? $b['CourtNoteId'] : $b['CourtAwardId']];
});
$pendingRecs = $PendingRecs  ?? [];
$awardOpts   = $AwardOptions ?? [];
$statusFlow  = $StatusFlow   ?? [];
$canManage   = $CanManage    ?? false;
// Grant / finalize / record over the court's ISSUING scope (Court::canIssueForCourt):
// false for a host-park officer on a Kingdom Court, who may still plan it.
$canIssueAwards = $CanIssueAwards ?? $canManage;
$error       = $Error        ?? '';
$heraldryUrl = $HeraldryUrl  ?? '';
$hasHeraldry = $HasHeraldry  ?? false;

// Stage/finalize planner data (spec §6)
$giverOptions = $GiverOptions ?? ['default' => null, 'pills' => []];
$courtMode    = $CourtMode    ?? 'run';
$stateVersion = $StateVersion ?? '';
$stagedCount  = (int)($StagedCount ?? 0);
$prevSkipped  = $PrevSkipped  ?? [];
$upcomingEvents = $UpcomingEvents ?? [];

$statusLabel = ['draft' => 'Draft', 'published' => 'Published', 'complete' => 'Complete'];
// Class-driven so html[data-theme="dark"] can reach the badge; an inline style could not
// be overridden without !important. Light-mode palette matches the old inline colours.
$statusBadgeClass = ['draft' => 'cp-badge-draft', 'published' => 'cp-badge-published', 'complete' => 'cp-badge-complete'];

$awardStatusLabel = ['planned' => 'Planned', 'announced' => 'Announced', 'staged' => 'Staged', 'given' => 'Given', 'cancelled' => 'Skipped'];
$awardStatusColor = ['planned' => '#4a5568', 'announced' => '#2b6cb0', 'staged' => '#b7791f', 'given' => '#276749', 'cancelled' => '#c53030'];
$awardStatusBg    = ['planned' => '#edf2f7', 'announced' => '#ebf8ff', 'staged' => '#fffbeb', 'given' => '#f0fff4', 'cancelled' => '#fff5f5'];

$courtSt   = $court['Status'] ?? 'draft';
$nextSt    = $statusFlow[$courtSt] ?? null;
// One verb for the terminal action everywhere it appears — the hero button used to
// read "Mark Complete" (a status flag) for the same flow the safeguard bar and
// Record Court both call "Complete Court" (writing every staged grant into the
// player registry). $statusLabel above is also what confirm copy now speaks, so no
// dialog puts a raw status enum in front of an officer.
$nextLabel = ['draft' => 'Publish', 'published' => 'Complete Court'];

// Context back-link
// Court Planner now lives as a subsection inside the Admin Tasks tab (?tab=admin).
$backUrl = ($court['ParkId'] ?? 0) > 0
    ? UIR . 'Park/profile/' . $court['ParkId'] . '?tab=admin'
    : UIR . 'Kingdom/profile/' . $court['KingdomId'] . '?tab=admin';
$backLabel = ($court['ParkId'] ?? 0) > 0
    ? ($court['ParkName'] ?? 'Park') . ' Courts'
    : ($court['KingdomName'] ?? 'Kingdom') . ' Courts';

// The Type column's badge for a court line: [css class, label, tooltip]. Keyed on the
// line's AwardGroup (Court::awardGroupFor); a line without one falls back to the old
// title / ladder / award test. Mirrored by cpTypeBadge() in the page script.
if (!function_exists('cp_type_badge')) {
    function cp_type_badge(array $aw): array
    {
        $map = [
            'Ladder Awards'    => ['cp-type-ladder',     'Ladder',     'Ladder award — given in progressive ranks (Rank 1, 2, 3 …).'],
            'Paragons'         => ['cp-type-paragon',    'Paragon',    'Paragon — the mastery of a class.'],
            'Masterhoods'      => ['cp-type-masterhood', 'Masterhood', 'Masterhood — the top of an order\'s ladder.'],
            'Knighthoods'      => ['cp-type-knighthood', 'Knighthood', 'Knighthood — a peerage.'],
            'Noble Titles'     => ['cp-type-title',      'Title',      'Noble title.'],
            'Associate Titles' => ['cp-type-title',      'Title',      'Associate title — squire, page, man-at-arms or apprentice.'],
            'Custom Title'     => ['cp-type-custom',     'Custom',     'Custom title — named for this grant.'],
            'Custom Award'     => ['cp-type-custom',     'Custom',     'Custom award — named for this grant.'],
        ];
        $group = (string)($aw['AwardGroup'] ?? '');
        if (isset($map[$group])) {
            return $map[$group];
        }
        if ($group === '' && !empty($aw['IsTitle'])) {
            return $map['Noble Titles'];
        }
        if ($group === '' && !empty($aw['IsLadder'])) {
            return $map['Ladder Awards'];
        }

        return ['cp-type-award', 'Award', 'Standard award — a one-off honor, not ranked.'];
    }
}

// The scroll/regalia tracking statuses: ONE definition, Court::trackingStatusDefinitions()
// (the controller passes it as $TrackingStatuses), in display order. The PHP label, chip,
// status bar and About legend below and the JS window.CP_TRACK_DEF all read it; nothing
// else lists the statuses. An entry is {value, label, hint, group}; `group` (pending,
// print, assigned, inprogress, done, notneeded) drives colour (data-group) and grouping.
// Template variables are local to the render, so the definition is loaded once, here.
if (!function_exists('cp_track_def')) {

    function cp_track_def($load = null)
    {
        static $def = ['scroll' => [], 'regalia' => []];
        if (is_array($load)) {
            foreach (['scroll', 'regalia'] as $t) {
                $def[$t] = array_values(is_array($load[$t] ?? null) ? $load[$t] : []);
            }
        }
        return $def;
    }
}
cp_track_def($TrackingStatuses ?? []);
// One status entry for a type; an unknown value reads as the type's Pending entry
// (mirrors the JS cpTrackDef).
if (!function_exists('cp_track_entry')) {
    function cp_track_entry($type, $status)
    {
        $list = cp_track_def()[$type === 'regalia' ? 'regalia' : 'scroll'];
        $s = (int)$status;
        $fallback = null;
        foreach ($list as $e) {
            if ((int)$e['value'] === $s) {
                return $e;
            }
            if ($fallback === null && ($e['group'] ?? '') === 'pending') {
                $fallback = $e;
            }
        }
        return $fallback ?: ($list[0] ?? ['value' => 0, 'label' => '', 'hint' => '', 'group' => 'pending']);
    }
}
// The first entry of a group for a type (mirrors the JS cpTrackValue), e.g. the label
// for the About legend's maker-rule line.
if (!function_exists('cp_track_by_group')) {
    function cp_track_by_group($type, $group)
    {
        foreach (cp_track_def()[$type === 'regalia' ? 'regalia' : 'scroll'] as $e) {
            if (($e['group'] ?? '') === $group) {
                return $e;
            }
        }
        return ['value' => 0, 'label' => '', 'hint' => '', 'group' => $group];
    }
}
// The Scrollery Print value, read from the definition (the print count and the
// hidden Scroll Maker field compare against it).
$cpScrolleryValue = (int)cp_track_by_group('scroll', 'print')['value'];
// One scroll status chip (mirrors the JS cpTrackChipHtml). A real <button>, so it is
// keyboard operable; the click opens the shared status picker (cpOpenTrackMenu).
// data-status is the stored value (what the picker reads); data-group is what the colour
// CSS keys on. The regalia chip has no PHP twin: cpRgPaint() draws it into .cp-rg-slot.
if (!function_exists('cp_scroll_chip')) {
    function cp_scroll_chip($status, $courtAwardId)
    {
        $e   = cp_track_entry('scroll', $status);
        $lbl = (string)$e['label'];
        return '<button type="button" class="cp-chip" data-type="scroll" data-status="' . (int)$e['value'] . '"'
            . ' data-group="' . htmlspecialchars((string)$e['group']) . '"'
            . ' data-caid="' . (int)$courtAwardId . '" aria-haspopup="listbox" aria-expanded="false"'
            . ' aria-label="' . htmlspecialchars('Scroll: ' . $lbl) . '" onclick="cpOpenTrackMenu(event, this)">'
            . '<i class="fas fa-scroll cp-chip-icon" aria-hidden="true"></i>'
            . '<span class="cp-chip-label">' . htmlspecialchars($lbl) . '</span>'
            . '<i class="fas fa-caret-down cp-chip-caret" aria-hidden="true"></i></button>';
    }
}

?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/court-planner.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/court-planner.css') ?>">
<script src="<?= HTTP_TEMPLATE ?>default/script/court-planner.js?v=<?= filemtime(DIR_TEMPLATE . 'default/script/court-planner.js') ?>"></script>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/rank-pill.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/rank-pill.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/rank-filter.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/rank-filter.css') ?>">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<style>


/* Published mode: Grant / Skip */
.cp-grant-actions { display: flex; gap: 6px; justify-content: flex-end; }
.cp-btn-grant { background: #276749; color: #fff; border: none; padding: 5px 12px; border-radius: 5px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: background .1s; }
.cp-btn-grant:hover { background: #22543d; }
.cp-btn-skip  { background: #edf2f7; color: #718096; border: 1px solid #cbd5e0; padding: 5px 10px; border-radius: 5px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: background .1s; }
.cp-btn-skip:hover  { background: #e2e8f0; color: #4a5568; }
.cp-award-row.cp-granted { opacity: .6; }
.cp-award-row.cp-skipped  { opacity: .45; }
.cp-award-row.cp-granted .cp-award-row-main,
.cp-award-row.cp-skipped  .cp-award-row-main { padding-top: 5px; padding-bottom: 5px; }
.cp-award-row.cp-granted .cp-reorder-btns,
.cp-award-row.cp-skipped  .cp-reorder-btns { visibility: hidden; }


/* Section */
.cp-section-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; }

/* Award rows */
/* QW#1a / S3: horizontal scroll so the Grant/Skip columns are reachable on narrow
   viewports (the page <html> is overflow-x:hidden). Below 600px the grid collapses to
   stacked cards (see the mobile @media block) so this scroll only bites at 601–768px. */
.cp-award-list { border: 1px solid #e2e8f0; border-radius: 8px; overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 20px; }
.cp-award-row { background: #fff; border-bottom: 1px solid #edf2f7; }
.cp-award-row:last-child { border-bottom: none; }
.cp-award-row-main { display: flex; align-items: center; gap: 10px; padding: 10px 16px; cursor: pointer; }
.cp-award-row-main:hover { background: #f7fafc; }
.cp-award-drag { color: #cbd5e0; cursor: grab; font-size: 14px; }
.cp-award-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.cp-award-line1 { display: flex; align-items: center; gap: 6px; font-weight: 700; color: #2d3748; font-size: 14px; min-width: 0; }
.cp-award-park { font-weight: 400; color: #718096; font-size: 11px; letter-spacing: .2px; flex-shrink: 0; }
.cp-award-line2 { display: flex; align-items: center; gap: 5px; color: #4a5568; font-size: 13px; min-width: 0; flex-wrap: wrap; }
.cp-award-name-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; flex-shrink: 1; }
.cp-note-btn { background: none; border: none; cursor: pointer; color: #a0aec0; font-size: 12px; padding: 0 2px; flex-shrink: 0; line-height: 1; transition: color .15s; }
.cp-note-btn:hover { color: #4a5568; }
#cp-note-popup { position: fixed; background: #2d3748; color: #e2e8f0; font-size: 12px; line-height: 1.55; border-radius: 6px; padding: 10px 12px; max-width: 280px; z-index: 1200; box-shadow: 0 4px 16px rgba(0,0,0,.3); display: none; }
#cp-note-popup-text { white-space: pre-wrap; word-break: break-word; display: block; }
#cp-note-popup-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
#cp-note-popup-title { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: #a0aec0; }
#cp-note-popup-close { background: none; border: none; color: #718096; cursor: pointer; font-size: 14px; line-height: 1; padding: 0; margin-left: 12px; flex-shrink: 0; }
#cp-note-popup-close:hover { color: #fff; }
.cp-award-rank:not(.ladder-rank) { color: #a0aec0; font-size: 12px; flex-shrink: 0; }
.cp-award-rank.ladder-rank { font-size: 12px; flex-shrink: 0; }
.cp-award-flags { display: inline-flex; gap: 5px; align-items: center; flex-shrink: 0; }
.cp-award-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.cp-flag-local { background: #fff3cd; color: #856404; border: 1px solid #ffc107; width: 20px; height: 20px; border-radius: 50%; font-size: 10px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; cursor: default; }
.cp-flag-rec   { background: #e8f4fd; color: #1a6e9a; border: 1px solid #bee3f8; width: 20px; height: 20px; border-radius: 50%; font-size: 10px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; cursor: default; }
.cp-type-ladder { background: #faf5ff; color: #6b46c1; border: 1px solid #d6bcfa; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-title  { background: #fffff0; color: #975a16; border: 1px solid #f6e05e; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-award  { background: #f0fff4; color: #276749; border: 1px solid #9ae6b4; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-paragon    { background: #e6fffa; color: #234e52; border: 1px solid #81e6d9; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-masterhood { background: #ebf8ff; color: #2c5282; border: 1px solid #90cdf4; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-knighthood { background: #fff5f5; color: #9b2c2c; border: 1px solid #feb2b2; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-custom     { background: #f7fafc; color: #4a5568; border: 1px solid #cbd5e0; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-type-note       { background: #fff; color: #718096; border: 1px dashed #a0aec0; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
.cp-award-row-expand { display: none; padding: 12px 16px 16px 52px; border-top: 1px solid #edf2f7; background: #f7fafc; }
.cp-award-row-expand.open { display: block; }
/* Highlight the main line of the row whose details panel is open, so it's clear
   which row the expanded panel belongs to. Uses an inset left accent (no layout
   shift) plus a subtle tint; the granted/skipped/staged states only alter row
   opacity, so this doesn't fight those tints. */
.cp-award-row-main:has(+ .cp-award-row-expand.open) { background: #ebf4ff; box-shadow: inset 3px 0 0 #4299e1; }
html[data-theme="dark"] .cp-award-row-main:has(+ .cp-award-row-expand.open) { background: rgba(66,153,225,.12); box-shadow: inset 3px 0 0 #4299e1; }
.cp-expand-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; }
.cp-expand-ptl { margin-bottom: 12px; }
.cp-expand-label { font-size: 11px; font-weight: 700; color: #718096; text-transform: uppercase; letter-spacing: .4px; margin-bottom: 3px; }
.cp-expand-val { font-size: 13px; color: #2d3748; }
/* Base font-size for the maker autocompletes; was inline, moved here so the
   pointer:coarse 16px rule can win without an inline style outranking it. */
/* box-sizing, so the maker input actually sits in its grid cell. It
   carries an inline width:100% with 8px side padding and a 1px border, and
   there is no global border-box reset on this page -- .cp-field input and
   .cp-notes-area each set it themselves. */
.cp-maker-ac { font-size: 13px; box-sizing: border-box; }

.cp-notes-area { width: 100%; border: 1px solid #cbd5e0; border-radius: 5px; padding: 7px 10px; font-size: 13px; resize: vertical; min-height: 60px; box-sizing: border-box; }
.cp-pubcomment-wrap .cp-notes-area { border-color: #9ae6b4; box-shadow: 0 0 0 1px rgba(72, 187, 120, .2); }
.cp-notes-area.cp-notes-internal { border-color: #f6e05e; box-shadow: 0 0 0 1px rgba(236, 201, 75, .2); }
button.cp-btn-primary.cp-row-save { background: #3182ce; border-color: #3182ce; color: #fff; }
button.cp-btn-primary.cp-row-save.is-saved { background: #2f855a; border-color: #2f855a; }
.cp-pc-label-row { display: flex; align-items: center; gap: 8px; }
.cp-rec-hint-btn { background: none; border: none; padding: 0; cursor: pointer; font-size: 12px; color: #3182ce; line-height: 1; }
.cp-rec-hint-btn:hover { text-decoration: underline; }
.cp-pubcomment-wrap { position: relative; }
/* No placeholder when the rec-reason ghost text is showing. .cp-rec-hint is an
   absolutely-positioned overlay sitting on the textarea, and the browser paints
   the placeholder on the same empty field, so the two rendered on top of each
   other. The hint is the more useful of the two -- it is the actual wording
   being offered -- so the generic placeholder stands down while it is shown. */
.cp-rec-hint { position: absolute; top: 1px; left: 1px; right: 1px; padding: 7px 38px 7px 10px; font-size: 13px; line-height: 1.35; color: #718096; font-style: italic; white-space: normal; overflow: hidden; pointer-events: none; box-sizing: border-box; max-height: calc(100% - 2px); }
/* Item 4: a DELIBERATELY cleared citation must not look like an untouched one — an
   untouched row still shows the rec text as a ghost hint, a cleared row shows this. */
.cp-pc-cleared { margin-top: 6px; font-size: 11px; line-height: 1.4; color: #744210; background: #fffbeb; border: 1px solid #f6e05e; border-radius: 5px; padding: 6px 8px; }
.cp-pc-cleared i { margin-right: 4px; color: #b7791f; }
.cp-pc-cleared .cp-rec-hint-btn { margin-left: 4px; font-size: 11px; }
/* Monarchy Only rec: its reason is shown to officers for reference but is never a
   citation — no ghost text, no (Start from Rec), nothing that copies it. */
.cp-pc-monarchy { margin-top: 6px; font-size: 11px; line-height: 1.4; color: #553c9a; background: #faf5ff; border: 1px solid #d6bcfa; border-radius: 5px; padding: 6px 8px; }
.cp-pc-monarchy i { margin-right: 4px; color: #6b46c1; }
.cp-pc-monarchy-reason { margin-top: 4px; color: #4a5568; font-style: italic; white-space: pre-wrap; overflow-wrap: anywhere; }
.cp-artisan-row { display: flex; align-items: center; gap: 8px; font-size: 13px; margin-bottom: 4px; }
/* Right-aligned: Save and Remove act on the whole award row, but sitting
   left-aligned directly beneath "Add Artisan" they read as part of the
   artisan block above them. Pushing them to the opposite edge breaks that
   association. The <=600px rule below still gives Remove its own
   margin-left:auto so the destructive button stays away from Save under a
   thumb. */
.cp-expand-actions { display: flex; gap: 8px; margin-top: 10px; flex-wrap: wrap; align-items: center; justify-content: flex-end; }
/* Pass-to-Local: the LABEL carries the hit area (see the coarse-pointer block). */
.cp-ptl-label { display: flex; align-items: center; gap: 8px; cursor: pointer; }
.cp-ptl-check { width: auto; }

/* Reorder arrows */
.cp-reorder-btns { display: flex; flex-direction: column; gap: 1px; }
.cp-reorder-btn { background: none; border: 1px solid #e2e8f0; color: #a0aec0; width: 18px; height: 14px; font-size: 9px; cursor: pointer; border-radius: 2px; display: flex; align-items: center; justify-content: center; padding: 0; }
.cp-reorder-btn:hover { background: #edf2f7; color: #4a5568; }

/* Empty */
.cp-award-empty { text-align: center; padding: 36px 24px; color: #a0aec0; font-size: 14px; }

/* Rank pill picker (ad-hoc Add Award modal) — .cp-rank-pills/.cp-rank-pill live in the
   shared court-planner.css (Task 8 moved them there so Court_record.tpl's rank popover
   reuses the same rule instead of a second copy). */
.cp-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }

/* Rec list */
/* Rec modal redesign */
.cp-rm-search-wrap { position: relative; margin-bottom: 10px; }
.cp-rm-search-wrap i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #a0aec0; font-size: 13px; pointer-events: none; }
.cp-rm-search { width: 100%; padding: 8px 10px 8px 32px; border: 1px solid #cbd5e0; border-radius: 6px; font-size: 13px; box-sizing: border-box; outline: none; }
.cp-rm-search:focus { border-color: #4299e1; box-shadow: 0 0 0 3px rgba(66,153,225,.15); }
.cp-rm-meta { font-size: 12px; color: #718096; margin-bottom: 10px; }
.cp-rm-meta strong { color: #2b6cb0; }
/* A FIXED height, not max-height. The list is the only thing in this modal
   that changes size, so with max-height the whole dialog grew and shrank as
   the filter matched more or fewer rows -- typing a name made it jump under
   the cursor. Pinning the height keeps the dialog, the search box and the
   footer buttons still while the contents scroll. min() rather than a flat
   460px so a short viewport does not end up with the list taller than the
   dialog that holds it (.cp-modal caps at 90vh and .cp-modal-body scrolls,
   which would otherwise give two nested scrollbars). */
.cp-rm-list { height: min(460px, 52vh); overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 8px; }
.cp-rm-row { display: flex; align-items: center; gap: 10px; padding: 7px 12px; border-bottom: 1px solid #edf2f7; cursor: pointer; transition: background .1s; position: relative; }
.cp-rm-row:last-child { border-bottom: none; }
.cp-rm-row:hover:not(.already) { background: #f7fafc; }
.cp-rm-row.selected { background: #ebf8ff; }
.cp-rm-row.selected::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: #2c5282; border-radius: 8px 0 0 8px; }
.cp-rm-row.already { cursor: default; background: #fafafa; }
.cp-rm-avatar { width: 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; color: #fff; flex-shrink: 0; }
.cp-rm-main { flex: 1; min-width: 0; }
/* Header line: persona · award · rank · date — all on one row, bullet-separated */
.cp-rm-head { display: flex; align-items: baseline; gap: 6px; flex-wrap: nowrap; overflow: hidden; line-height: 1.25; }
/* The award name used to be the ONLY shrinkable item in .cp-rm-head -- persona,
   rank, date and the qualified pill were all flex-shrink:0 -- so every squeeze
   landed on it alone and it collapsed to its 60px min ('Order of...'), which is
   the one field you actually need to judge the row. The persona now shrinks
   first (and twice as fast), which costs less: it repeats down the list and is
   usually the same player several rows running. */
.cp-rm-persona { font-weight: 700; font-size: 13px; color: #1a202c; flex-shrink: 2; min-width: 90px; max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cp-rm-park    { font-size: 11px; font-weight: 400; color: #a0aec0; letter-spacing: .2px; flex-shrink: 0; }
.cp-rm-award   { font-size: 12px; color: #4a5568; flex-shrink: 1; min-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cp-rm-rank    { display: inline-block; background: #edf2f7; color: #4a5568; border-radius: 4px; font-size: 10px; font-weight: 700; padding: 1px 6px; flex-shrink: 0; }
.cp-rm-date    { font-size: 11px; color: #a0aec0; white-space: nowrap; flex-shrink: 0; }
.cp-rm-sep     { color: #cbd5e0; font-size: 11px; flex-shrink: 0; user-select: none; }
.cp-rm-reason  { font-size: 11px; color: #718096; line-height: 1.35; margin-top: 2px; display: -webkit-box; -webkit-line-clamp: 1; -webkit-box-orient: vertical; overflow: hidden; font-style: italic; }
.cp-rm-right { display: flex; flex-direction: column; align-items: flex-end; gap: 5px; flex-shrink: 0; }
.cp-rm-in-plan { background: #fefcbf; color: #744210; border: 1px solid #f6e05e; padding: 2px 8px; border-radius: 10px; font-size: 10px; font-weight: 700; white-space: nowrap; }
/* Icon only. The words 'Can't add' cost more width than they earned: this
   badge sits at the right-hand end of a row that was already squeezing the
   award name, and it pushed the green 'Already has' pill out of view. The
   reason now lives entirely in the tooltip and the aria-label, which say
   'Cannot be added: <why>' rather than restating the pill next to it. */
.cp-rm-cantadd { display: inline-flex; align-items: center; justify-content: center; padding: 0; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; }
.cp-rm-check { width: 20px; height: 20px; border-radius: 50%; background: #2c5282; color: #fff; display: none; align-items: center; justify-content: center; font-size: 11px; }
.cp-rm-row.selected .cp-rm-check { display: flex; }
.cp-rm-empty { text-align: center; padding: 28px 16px; color: #a0aec0; font-size: 13px; }
/* A FLEX CHILD, not absolutely positioned. .cp-rm-check is a flex child that
   lands at the right-hand end of the row, so an absolute trash at right:8px
   sat on top of it -- but only on .selected rows, because the check is
   display:none otherwise. Worse than cosmetic: the check won a hover fight it
   should never have been in, so the trash's tooltip could not be triggered at
   all on exactly the rows where both buttons were visible.
   ORDER, not margin-left:auto: the trash is FIRST in the markup (before the
   avatar), and .cp-rm-main is flex:1 so it absorbs the free space -- auto
   margins therefore have nothing to distribute and the trash just stays on the
   left. Explicit order puts the pair at the right-hand end, check then trash,
   without touching the two places that render this row. */
.cp-rm-trash { order: 3; flex: none; position: relative; background: none; border: none; color: #fed7d7; cursor: pointer; font-size: 13px; padding: 3px 5px; border-radius: 4px; opacity: 0; transition: opacity .15s, color .15s; }
.cp-rm-check { order: 2; }
.cp-rm-row:hover .cp-rm-trash { opacity: 1; }
.cp-rm-trash:hover { color: #e53e3e; background: #fff5f5; }
/* Visual spec only -- see the catch-all suppression further down. Nothing here
   paints: cpTipShow() in court-planner.js renders a position:fixed node on
   <body> instead, because .cp-rm-list clips its descendants. */
.cp-rm-trash[data-tip]:hover::after { content: attr(data-tip); position: absolute; right: 0; top: 100%; margin-top: 4px; width: 200px; white-space: normal; background: #2d3748; color: #fff; padding: 6px 8px; border-radius: 4px; font-size: 11px; line-height: 1.35; text-align: left; box-shadow: 0 2px 6px rgba(0,0,0,0.25); z-index: 1001; pointer-events: none; }
html[data-theme="dark"] .cp-rm-trash[data-tip]:hover::after { background: #000; }
.cp-flag-rec[data-tip] { position: relative; }
.cp-flag-rec[data-tip]:hover::after { content: attr(data-tip); position: absolute; top: 100%; right: 0; margin-top: 4px; width: max-content; max-width: 200px; white-space: normal; background: #2d3748; color: #fff; padding: 6px 8px; border-radius: 4px; font-size: 11px; line-height: 1.35; text-align: left; box-shadow: 0 2px 6px rgba(0,0,0,0.25); z-index: 50; pointer-events: none; }
html[data-theme="dark"] .cp-flag-rec[data-tip]:hover::after { background: #000; }
.cp-send-local-btn { position: relative; }
.cp-send-local-btn[data-tip]:hover::after { content: attr(data-tip); position: absolute; top: 100%; left: 0; margin-top: 4px; width: max-content; max-width: 240px; white-space: normal; background: #2d3748; color: #fff; padding: 6px 8px; border-radius: 4px; font-size: 11px; line-height: 1.35; text-align: left; box-shadow: 0 2px 6px rgba(0,0,0,0.25); z-index: 50; pointer-events: none; }
html[data-theme="dark"] .cp-send-local-btn[data-tip]:hover::after { background: #000; }
/* Catch-all: every ::after tooltip on this page is replaced by the .cp-jstip
   node from court-planner.js. The per-element rules above are left in place
   as the visual spec that node copies, but none of them may paint -- they
   are clipped by .cp-award-list / .cp-rm-list / .cp-sidebar-card, which is
   the whole reason for the JS node. !important because several of those
   rules tie on specificity with the suppression in court-planner.css and
   would win on order, this stylesheet being the later one. */
[data-tip]:hover::after { display: none !important; }
.cp-rm-row.dismissing { opacity: 0; transition: opacity .3s; }
.cp-rm-controls { display: flex; align-items: center; gap: 6px; margin-bottom: 10px; flex-wrap: wrap; }
.cp-rm-sort-label { font-size: 11px; font-weight: 600; color: #718096; text-transform: uppercase; letter-spacing: .4px; margin-right: 2px; }
.cp-rm-sort-btn { background: #edf2f7; border: 1px solid #e2e8f0; color: #4a5568; padding: 4px 10px; border-radius: 20px; font-size: 12px; cursor: pointer; font-weight: 600; transition: background .1s, border-color .1s; white-space: nowrap; }
.cp-rm-sort-btn:hover { background: #e2e8f0; }
.cp-rm-sort-btn.active { background: #2c5282; border-color: #2c5282; color: #fff; }

/* View filter (Open / All / Snoozed / Already Qualified) */
.cp-rm-view-btn { background: #edf2f7; border: 1px solid #e2e8f0; color: #4a5568; padding: 4px 12px; border-radius: 20px; font-size: 12px; cursor: pointer; font-weight: 600; transition: background .1s, border-color .1s; white-space: nowrap; }
.cp-rm-view-btn:hover { background: #e2e8f0; }
.cp-rm-view-btn.active { background: #2c5282; border-color: #2c5282; color: #fff; }

/* Rank-range filter (cpRkf*): the shared .rkf-* popover (revised-frontend/style/rank-filter.css).
   Court deltas only: z-index above .cp-overlay (1000), the "10+" stop, and the trigger button.
   .rkf-root supplies the --rkf-* vars; display:contents keeps the wrapper out of layout. */
.rkf-root.cp-rkf-wrap { display: contents; }
#cp-rkf-pop { z-index: 1002; }
#cp-rkf-pop .rkf-num { min-width: 26px; width: auto; }
#cp-rkf-pop .rkf-hint { margin: 8px 0 4px; }
.cp-rkf-note { margin: 0 0 10px; font-size: 12px; color: var(--ork-text-muted); }
.cp-rkf-btn { margin-left: auto; display: inline-flex; align-items: center; gap: 5px; }
.cp-rkf-btn.is-active { background: #2c5282; border-color: #2c5282; color: #fff; }
@media (max-width: 600px) {
    .cp-rkf-btn { min-height: 32px; }
    /* Reset / Done are planner buttons, not .rkf-fbtn, so rank-filter.css's phone
       44px floor does not reach them. */
    #cp-rkf-pop .rkf-foot button { min-height: 44px; }
}

/* Inline metadata chips inside the rec head */
.cp-rm-age-badge { font-size: 10px; font-weight: 700; padding: 1px 6px; border-radius: 4px; letter-spacing: .03em; flex-shrink: 0; }
.cp-age-green   { background: #f0fff4; color: #276749; }
.cp-age-yellow  { background: #fffff0; color: #975a16; }
.cp-age-orange  { background: #fffaf0; color: #c05621; }
.cp-age-red     { background: #fff5f5; color: #c53030; }

.cp-rm-seconds  { display: inline-flex; align-items: center; gap: 3px; font-size: 11px; color: #2f855a; font-weight: 600; flex-shrink: 0; }
.cp-rm-seconds i { font-size: 9px; }

.cp-rm-onother  { display: inline-flex; align-items: center; gap: 3px; font-size: 11px; color: #6b46c1; font-weight: 600; flex-shrink: 0; background: #faf5ff; border: 1px solid #d6bcfa; padding: 0 5px; border-radius: 4px; }
.cp-rm-onother i { font-size: 9px; }

.cp-rm-qualified { display: inline-flex; align-items: center; gap: 3px; font-size: 11px; color: #276749; font-weight: 600; flex-shrink: 0; background: #f0fff4; border: 1px solid #9ae6b4; padding: 0 5px; border-radius: 4px; }
.cp-rm-qualified i { font-size: 9px; }

.cp-rm-snooze-chip { display: inline-flex; align-items: center; gap: 3px; font-size: 11px; color: #4a5568; font-weight: 600; flex-shrink: 0; background: #edf2f7; border: 1px solid #cbd5e0; padding: 0 5px; border-radius: 4px; }
.cp-rm-snooze-chip i { font-size: 9px; }

/* Snoozed rows render with a slight muting */
.cp-rm-row.cp-rm-snoozed:not(.already) { opacity: .8; }


/* Sidebar layout */
.cp-body { display: flex; gap: 20px; align-items: flex-start; }
.cp-sidebar { width: 210px; flex-shrink: 0; }
.cp-main-content { flex: 1; min-width: 0; }
.cp-sidebar-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; margin-bottom: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.04); }
.cp-sidebar-card-header { padding: 9px 14px; background: #f7fafc; border-bottom: 1px solid #e2e8f0; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #718096; display: flex; align-items: center; gap: 6px; }
.cp-sidebar-card-body { padding: 12px 14px; }
.cp-sb-sort-btn { width: 100%; text-align: left; background: #edf2f7; border: 1px solid #e2e8f0; color: #4a5568; padding: 7px 10px; border-radius: 6px; font-size: 12px; cursor: pointer; font-weight: 600; margin-bottom: 6px; display: flex; align-items: center; gap: 6px; transition: background .1s; }
.cp-sb-sort-btn:hover { background: #e2e8f0; }
html[data-theme="dark"] .cp-sb-sort-btn { background: #1f2733; border-color: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-sb-sort-btn:hover { background: #2d3748; }
/* The (?) on a sidebar card header: pushed to the right edge, the header's own muted ink. */
.cp-sb-help { margin-left: auto; cursor: help; font-size: 12px; opacity: .8; }
.cp-sb-help:hover, .cp-sb-help:focus-visible { opacity: 1; }
.cp-rg-head .cp-expand-label { color: #5a6472; }
.cp-about-caret { margin-left: auto; transition: transform .15s; }
#cp-about[open] .cp-about-caret { transform: rotate(180deg); }
@media (prefers-reduced-motion: reduce) { .cp-about-caret { transition: none; } }
.cp-sb-sort-btn:last-child { margin-bottom: 0; }
select.cp-move-select { width: 100%; min-height: 38px; padding: 6px 8px; border: 1px solid #cbd5e0; border-radius: 6px; background: #fff; color: #2d3748; font-size: 14px; }
html[data-theme="dark"] select.cp-move-select { background: #1f2733; border-color: #4a5568; color: #e2e8f0; }
@media (max-width: 600px) { select.cp-move-select { min-height: 44px; font-size: 16px; } }
/* House breakpoint (768px). .cp-body has align-items:flex-start, so once it stacks the
   children are shrink-to-fit in the cross axis — .cp-main-content would size to the
   header button row's max-content and overflow the viewport. Force it to the column. */
@media (max-width: 768px) {
    .cp-body { flex-direction: column; }
    .cp-body .cp-sidebar { width: 100%; }
    .cp-main-content { width: 100%; min-width: 0; }
    /* --- Section header: the nowrap button row keeps a ~707px min-content floor, so the
       four action buttons run off the right edge across the whole stacked range. Wrap. --- */
    .cp-section-header { flex-wrap: wrap; row-gap: 8px; }
    .cp-section-header .cp-view-tabs { flex: 1 1 100%; }
    .cp-section-header .cp-header-actions { flex: 1 1 100%; flex-wrap: wrap; }
    .cp-section-header #cp-script-btn { flex: 0 0 auto; }
}
/* ---- Court Script preview modal ---- */
/* --z-modal sits above the fixed top nav (--ork-z-nav: 9999); at 1000 the nav painted
   over the top of the sheet and the backdrop stopped at the nav's bottom edge. */
.cp-script-overlay { position: fixed; inset: 0; z-index: var(--z-modal, 10100); background: rgba(0,0,0,.5); display: flex; align-items: flex-start; justify-content: center; padding: 30px 16px; overflow: auto; }
.cp-script-overlay[hidden] { display: none; }
.cp-script-modal { background: #fff; color: #1a202c; width: 100%; max-width: 760px; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,.3); overflow: hidden; }
.cp-script-chrome { position: relative; padding: 18px 22px; border-bottom: 1px solid #e2e8f0; }
/* Symmetric gutters: the title is centred, so padding only on the right would
   shift it off centre, and none at all lets a long court name run under the X. */
.cp-script-titlebar { text-align: center; margin-bottom: 12px; padding: 0 40px; }
/* Same size, shape and icon as the report guides' close button (.pe-help-close). */
.cp-script-x {
    position: absolute; top: 10px; right: 12px;
    display: flex; align-items: center; justify-content: center;
    width: 36px; height: 36px; padding: 0;
    border: none; border-radius: 50%; background: none;
    color: #718096; font-size: 20px; line-height: 1; cursor: pointer;
    transition: background .15s, color .15s;
}
.cp-script-x:hover { background: #edf2f7; color: #1a202c; }
.cp-script-x:focus-visible { outline: 2px solid #2c5282; outline-offset: 2px; }
.cp-script-h1 { font-size: 22px; font-weight: 700; margin: 0; background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none; color: #1a202c; }
.cp-script-date { color: #718096; margin: 4px 0 0; font-size: 13px; }
.cp-script-controls { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.cp-script-sheetpick { display: flex; align-items: center; gap: 8px; }
.cp-script-sheetpick-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #718096; }
.cp-script-density { display: inline-flex; border: 1px solid #cbd5e0; border-radius: 6px; overflow: hidden; }
.cp-script-density button { border: none; background: #fff; color: #4a5568; font-size: 13px; font-weight: 600; padding: 6px 14px; cursor: pointer; }
.cp-script-density button + button { border-left: 1px solid #cbd5e0; }
.cp-script-density button.active { background: #2c5282; color: #fff; }
.cp-script-actions { display: flex; gap: 8px; flex: 1 1 100%; justify-content: center; }
.cp-script-body { padding: 20px 24px; font-family: Georgia, serif; max-height: 60vh; overflow: auto; }
.cp-script-empty { color: #718096; text-align: center; padding: 20px; }
/* compact density */
.cp-script-compact { width: 100%; border-collapse: collapse; font-size: 13px; }
.cp-script-compact td { padding: 5px 8px 5px 0; vertical-align: top; border-bottom: 1px solid #eee; line-height: 1.35; }
.cp-script-num { color: #a0aec0; font-size: 11px; width: 26px; white-space: nowrap; font-variant-numeric: tabular-nums; }
.cp-script-check { width: 22px; font-size: 16px; line-height: 1; }
.cp-script-recip { font-weight: 700; white-space: nowrap; width: 38%; }
.cp-script-award { color: #2d3748; }
.cp-script-park { color: #718096; font-weight: 400; font-size: 11px; margin-left: 4px; }
.cp-script-ptl { color: #b7791f; font-size: 11px; font-style: italic; }
/* citation density */
.cp-script-cite { padding: 10px 0; border-bottom: 1px solid #eee; }
.cp-script-cite-head { font-size: 14px; line-height: 1.4; }
.cp-script-cite-num { color: #a0aec0; font-size: 12px; }
.cp-script-cite-recip { font-weight: 700; }
.cp-script-cite-award { color: #2d3748; }
.cp-script-cite-text { margin-top: 4px; color: #2d3748; line-height: 1.5; }
.cp-script-cite-artisans { margin-top: 4px; color: #4a5568; font-size: 13px; }
.cp-script-cite-artisans strong { color: #2d3748; }
/* Grantor on the printed sheets: outline only, in the sheet's own ink. */
.cp-script-cite-grantor { margin-top: 3px; font-size: 13px; color: #4a5568; }
.cp-grantor-pill.cp-script-grantor,
html[data-theme="dark"] .cp-grantor-pill.cp-script-grantor { background: transparent; border-color: currentColor; color: inherit; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 10px; padding: 0 7px; vertical-align: baseline; }
.cp-prep-grantor { font-size: 12px; }
html[data-theme="dark"] .cp-script-cite-grantor { color: #a0aec0; }
/* Item 17: an inherited citation is the RECOMMENDER's wording, not the Crown's — it
   reads on the sheet, but never looks like vetted copy. */
.cp-script-cite-inherited { font-style: italic; color: #4a5568; }
.cp-script-cite-src { font-style: normal; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #b7791f; margin-right: 4px; }
/* skipped rows: struck through, dimmed, marked, on both densities */
.cp-script-skipped { opacity: .65; }
.cp-script-skipped .cp-script-recip,
.cp-script-skipped .cp-script-award,
.cp-script-skipped .cp-script-cite-recip,
.cp-script-skipped .cp-script-cite-award,
.cp-script-skipped .cp-rec-recip,
.cp-script-skipped .cp-rec-award { text-decoration: line-through; }
.cp-script-skipmark { font-size: 11px; font-style: italic; color: #718096; text-decoration: none; }
/* dark mode (on-screen preview only) */
html[data-theme="dark"] .cp-script-modal { background: #161b22; color: #e2e8f0; }
html[data-theme="dark"] .cp-script-chrome { border-color: #2d3748; }
html[data-theme="dark"] #cp-script-title.cp-script-h1 { color: #e2e8f0; background: transparent; border: none; }
html[data-theme="dark"] .cp-script-x { color: #a0aec0; }
html[data-theme="dark"] .cp-script-x:hover { background: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-script-density { border-color: #2d3748; }
html[data-theme="dark"] .cp-script-density button { background: #1f2733; color: #cbd5e0; }
html[data-theme="dark"] .cp-script-density button + button { border-color: #2d3748; }
html[data-theme="dark"] .cp-script-density button.active { background: #2b6cb0; color: #fff; }
html[data-theme="dark"] .cp-script-compact td,
html[data-theme="dark"] .cp-script-cite { border-color: #2d3748; }
/* The packet: all three sheets are always in the DOM (so "Print all 3 sheets" has
   something to print and the printed packet is exactly what was previewed); the
   segmented control only chooses which one is VISIBLE on screen. */
.cp-script-body .cp-sheet { display: none; }
.cp-script-body .cp-sheet.cp-sheet-active { display: block; }
.cp-sheet-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: #718096; margin-bottom: 8px; }
/* Sheet 1 (Order of Court) is read aloud at arm's length — larger than the screen default. */
.cp-sheet-order { font-family: Georgia, 'Times New Roman', serif; }
.cp-sheet-order .cp-script-cite-head { font-size: 16px; line-height: 1.5; }
.cp-sheet-order .cp-script-cite-text { font-size: 14px; line-height: 1.55; margin-top: 4px; }
.cp-sheet-box { font-size: 15px; }
/* Sheet 2 (Court Record) is the instrument the recorder writes on: tabular sans,
   tabular-nums, ruled write-in fields, ~1.6em row height for real pen room. */
.cp-sheet-record { width: 100%; border-collapse: collapse; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 12px; font-variant-numeric: tabular-nums; }
.cp-sheet-record th { text-align: left; font-size: 10px; letter-spacing: .06em; text-transform: uppercase; color: #4a5568; border-bottom: 1.5px solid #333; padding: 4px 6px; }
.cp-sheet-record td { padding: 6px; border-bottom: 1px solid #e2e8f0; height: 1.6em; vertical-align: bottom; }
.cp-rec-num { width: 26px; color: #a0aec0; }
.cp-rec-box { width: 22px; text-align: center; font-size: 14px; }
.cp-rec-rank { width: 46px; }
.cp-rec-recip { font-weight: 700; }
/* The giver is PRE-PRINTED FAINTLY so the common case is a tick, not a write-in.
   The faintness IS the design — solid black would read as fixed rather than default. */
.cp-rec-giver { color: rgba(0,0,0,.6); }
/* Item 16: the faintness means "pre-filled default". A row that carries its OWN
   captured giver is a recorded fact and prints solid, so the recorder can tell the
   two apart at a glance. */
.cp-rec-giver-own { color: inherit; font-style: normal; }
.cp-rule { display: inline-block; width: 100%; border-bottom: 1px solid #999; height: 1.1em; }
.cp-rule-sm { width: 40px; }
.cp-rule-full { width: 88%; }
.cp-rec-sep td { font-size: 10px; letter-spacing: .08em; font-weight: 700; color: #4a5568; border-bottom: 1.5px solid #333; padding-top: 14px; }
.cp-rec-citelabel { font-size: 9px; text-transform: uppercase; letter-spacing: .06em; color: #a0aec0; }
.cp-rec-walkon td, .cp-rec-walkon-cite td { border-bottom: none; height: 1.9em; }
html[data-theme="dark"] .cp-sheet-record th { color: #cbd5e0; border-bottom-color: #cbd5e0; }
html[data-theme="dark"] .cp-sheet-record td { border-bottom-color: #2d3748; }
html[data-theme="dark"] .cp-rec-giver { color: rgba(226,232,240,.6); }
html[data-theme="dark"] .cp-rule { border-bottom-color: #4a5568; }
/* Sheet 3 (Prep Sheet) groups scroll/regalia work BY MAKER — see the "background:
   none; border: none; padding: 0; border-radius: 0" resets below: global h1-h6
   rules in orkui.css give headings a grey pill box, so every heading here has to
   reset it or the sheet prints a grey slab. */
.cp-prep-head { font-size: 13px; text-transform: uppercase; letter-spacing: .08em; color: #4a5568; margin: 16px 0 6px; padding-bottom: 4px; border-bottom: 1.5px solid #333; background: none; border-radius: 0; }
.cp-prep-group { margin-bottom: 12px; break-inside: avoid; }
.cp-prep-group h4 { font-size: 13px; margin: 8px 0 2px; background: none; border: none; padding: 0; border-radius: 0; }
.cp-prep-group h4 span { color: #a0aec0; font-weight: 400; }
.cp-prep-status { color: #718096; font-size: 11px; }
.cp-prep-piece { font-weight: 600; }
.cp-prep-note { font-size: 11px; white-space: pre-line; overflow-wrap: anywhere; }
html[data-theme="dark"] .cp-prep-head { color: #cbd5e0; border-bottom-color: #cbd5e0; background: none; }
html[data-theme="dark"] .cp-prep-group h4 { background: none; }
html[data-theme="dark"] .cp-prep-group h4 span,
html[data-theme="dark"] .cp-prep-status { color: #97a3b4; }
/* The class-only reset above loses the background-color cascade to the global
   html[data-theme="dark"] h1..h6 pill-box rule (equal class-count, higher type-
   selector count breaks the tie in its favor) — these dark-scoped duplicates
   have one more class component and reliably win. Confirmed via computed style:
   without this, both headings print/show the dark #374151 pill box (spec 4). */
/* Court Cards: a 4 x 3.5 in card, six to a Letter page (2 x 3), laid out in physical
   units so the on-screen preview measures exactly as it prints (cpFitCards relies on
   it). Cards are paper in either theme — white, dark ink — like the certificates. */
.cp-cards-hint { font-size: 12px; color: #718096; margin: 0 0 10px; }
.cp-sheet-cards { overflow-x: auto; }
/* Two cards across are 8in; widen the dialog while they are previewed (narrower
   screens scroll the sheet sideways rather than shrinking the cards it measures). */
.cp-script-modal.cp-cards-wide { max-width: calc(8in + 60px); }
.cp-card-page { display: grid; grid-template-columns: repeat(2, 4in); grid-auto-rows: 3.48in; width: 8in; margin: 0 0 18px; }
.cp-card { box-sizing: border-box; display: flex; flex-direction: column; padding: 0.16in 0.2in 0.12in; overflow: hidden;
    background: #fff; color: #1a202c; border: 1px dashed #a0aec0; margin: 0 -1px -1px 0;
    font-family: Georgia, 'Times New Roman', serif; font-size: 10pt; line-height: 1.3; }
.cp-card-head { display: flex; align-items: flex-start; gap: 0.1in; border-bottom: 1.5px solid #2d3748; padding-bottom: 4px; margin-bottom: 5px; }
.cp-card-num { font: 700 22pt/1 -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; min-width: 0.4in; }
.cp-card-meta { display: flex; flex-direction: column; min-width: 0; flex: 1; text-align: right; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
.cp-card-kind { font-size: 8pt; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #2d3748; }
.cp-card-court { font-size: 7.5pt; color: #4a5568; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cp-card-body { flex: 1; min-height: 0; overflow: hidden; }
.cp-card-name { font-size: 15pt; font-weight: 700; line-height: 1.15; }
.cp-card-say { font-size: 10pt; color: #2d3748; margin-top: 1px; }
.cp-card-park { font-size: 9pt; color: #2d3748; margin-top: 2px; }
.cp-card-people { font-size: 10.5pt; font-weight: 700; margin-top: 3px; }
.cp-card-award { font-size: 11.5pt; font-weight: 700; margin-top: 4px; }
.cp-card-award .cp-script-ptl { font-weight: 400; font-size: 9pt; }
.cp-card-reason { margin-top: 3px; overflow: hidden; }
.cp-card-reason-none { color: #718096; font-style: italic; font-size: 9pt; }
.cp-card-fromrec { font: 700 7pt -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; text-transform: uppercase; letter-spacing: .05em; color: #975a16; }
.cp-card-more { font: italic 8pt Georgia, serif; color: #4a5568; margin-top: 1px; }
.cp-card-artisans { font-size: 8.5pt; margin-top: 4px; color: #2d3748; }
.cp-card-label { font: 700 7pt -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; text-transform: uppercase; letter-spacing: .06em; color: #4a5568; margin-right: 3px; }
.cp-card-legend { font: 700 7pt -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; text-transform: uppercase; letter-spacing: .05em; border: 1px solid #4a5568; border-radius: 3px; padding: 0 3px; vertical-align: middle; }
.cp-card-next { border-top: 1px solid #cbd5e0; padding-top: 3px; margin-top: 4px; font-size: 8.5pt; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cp-card-dim { color: #4a5568; }
.cp-card-business .cp-card-head { border-bottom-style: double; border-bottom-width: 3px; }
html[data-theme="dark"] .cp-cards-hint { color: #a0aec0; }
/* Shared chrome (printed stamp + court URL footer) every sheet embeds. */
.cp-sheet-stamp { text-align: right; font-size: 11px; color: #718096; margin-bottom: 6px; }
.cp-sheet-foot { margin-top: 14px; padding-top: 8px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #718096; word-break: break-all; }
html[data-theme="dark"] .cp-sheet-stamp,
html[data-theme="dark"] .cp-sheet-foot { color: #97a3b4; }
html[data-theme="dark"] .cp-sheet-foot { border-top-color: #2d3748; }
html[data-theme="dark"] .cp-script-recip,
html[data-theme="dark"] .cp-script-award,
html[data-theme="dark"] .cp-script-cite-recip,
html[data-theme="dark"] .cp-script-cite-award,
html[data-theme="dark"] .cp-script-cite-text { color: #e2e8f0; }
html[data-theme="dark"] .cp-script-cite-artisans { color: #a0aec0; }
html[data-theme="dark"] .cp-script-cite-artisans strong { color: #e2e8f0; }
html[data-theme="dark"] .cp-script-sheetpick-label { color: #a0aec0; }
html[data-theme="dark"] .cp-sheet-label { color: #a0aec0; }
html[data-theme="dark"] .cp-script-cite-inherited { color: #a0aec0; }
html[data-theme="dark"] .cp-script-cite-src { color: #f6e05e; }
html[data-theme="dark"] .cp-rec-giver-own { color: #e2e8f0; }
/* print: show only the rendered script body, force light, avoid page breaks mid-entry */
@media print {
    html { color-scheme: light; }
    /* No room kept for the site's top bar: it pushed the third row of cards onto a page of its own. */
    html:has(body.cp-script-open) { overflow: visible !important; min-height: 0 !important; height: auto !important; }
    body.cp-script-open { background: #fff !important; color-scheme: light; padding: 0 !important; margin: 0 !important; min-height: 0 !important; height: auto !important; overflow: visible !important; }
    body.cp-script-open > *:not(#cp-script-overlay) { display: none !important; }
    body.cp-script-open #cp-script-overlay { position: static; display: block !important; background: #fff; padding: 0; overflow: visible; }
    body.cp-script-open #cp-script-overlay .cp-script-modal { max-width: none; width: auto; margin: 0; overflow: visible; box-shadow: none; border-radius: 0; background: #fff; color: #000; }
    body.cp-script-open .cp-script-controls { display: none !important; }
    body.cp-script-open .cp-script-x { display: none !important; }
    /* Print scope. Default (Print this sheet) prints exactly the previewed sheet — the
       .cp-sheet-active rule above already does that. body.cp-print-all reveals all three
       and forces a page break between them, so the packet comes off the printer as three
       separate sheets in packet order. */
    body.cp-print-all .cp-script-body .cp-sheet { display: block !important; }
    body.cp-print-all .cp-script-body .cp-sheet + .cp-sheet { break-before: page; page-break-before: always; }
    body.cp-script-open .cp-sheet-label { color: #000; }
    body.cp-script-open .cp-script-cite-inherited { color: #000; }
    body.cp-script-open .cp-script-cite-src { color: #000; }
    /* A row's own captured giver is a recorded fact — solid black, not the faint
       pre-print used for the court default. */
    body.cp-script-open .cp-rec-giver-own { color: #000; }
    body.cp-script-open .cp-script-chrome { border-bottom: 2px solid #333; padding: 0 0 10px; }
    body.cp-script-open .cp-script-body { max-height: none; overflow: visible; padding: 14px 0 0; color: #000; }
    body.cp-script-open .cp-script-cite,
    body.cp-script-open .cp-script-compact tr { break-inside: avoid; }
    body.cp-script-open .cp-script-h1,
    body.cp-script-open .cp-script-recip,
    body.cp-script-open .cp-script-award,
    body.cp-script-open .cp-script-cite-recip,
    body.cp-script-open .cp-script-cite-award,
    body.cp-script-open .cp-script-cite-text { color: #000; }
    body.cp-script-open .cp-script-skipped { opacity: 1; color: #000; }
    body.cp-script-open .cp-script-skipmark { color: #000; }
    body.cp-script-open .cp-sheet-stamp,
    body.cp-script-open .cp-sheet-foot { color: #000; }
    /* Sheet 1 read-aloud sizing: paper is read further away than a screen. */
    body.cp-script-open .cp-sheet-order .cp-script-cite-head { font-size: 13pt; }
    body.cp-script-open .cp-sheet-order .cp-script-cite-text { font-size: 11pt; }
    /* Sheet 2 (Court Record): keep the write-in rules and faint giver legible on paper. */
    body.cp-script-open .cp-sheet-record { font-size: 10pt; }
    body.cp-script-open .cp-sheet-record td { border-bottom-color: #999; }
    body.cp-script-open .cp-rec-giver { color: #666; }   /* faint, but legible on paper */
    body.cp-script-open .cp-rule { border-bottom-color: #000; }
    /* Sheet 3 (Prep Sheet): html[data-theme="dark"] recolors these for on-screen
       legibility against a dark background — force paper contrast instead, or a
       print triggered from dark mode leaves faint text on white (matches the
       cp-sheet-stamp/foot treatment above). Selectors are written to match the
       dark-mode rule's specificity exactly; source order (this block is later)
       breaks the tie in favor of print. */
    body.cp-script-open .cp-prep-head,
    body.cp-script-open .cp-prep-group h4 { color: #000; }
    body.cp-script-open .cp-prep-group h4 span,
    body.cp-script-open .cp-prep-status { color: #444; }
    /* Multi-page records must keep their column labels. */
    body.cp-script-open thead { display: table-header-group; }
    body.cp-script-open tr { break-inside: avoid; }
    /* Court Cards print on their own page box: a quarter-inch margin so three 3.48in
       rows fit, and a page break after every six. Printed alone, no packet title above
       them; in the full packet they follow the Prep Sheet on a fresh page. */
    body.cp-print-cards .cp-script-chrome { display: none !important; }
    body.cp-print-cards .cp-script-body { padding: 0 !important; }
    body.cp-script-open .cp-cards-hint { display: none; }
    body.cp-script-open .cp-sheet-cards { page: cards; overflow: visible; }
    body.cp-script-open .cp-card-page { margin: 0; break-after: page; page-break-after: always; }
    body.cp-script-open .cp-card-page:last-child { break-after: auto; page-break-after: auto; }
    body.cp-script-open .cp-card { break-inside: avoid; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    @page cards { size: letter; margin: 0.25in; }
    @page { margin: 0.6in; }
}

.cp-status-bar { display:flex; align-items:center; gap:6px; flex-wrap:wrap; font-size:13px; color:#4a5568; background:#f7fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px 14px; margin-bottom:14px; }
.cp-status-sep { color:#cbd5e0; }
/* Status-bar tracking counts: coloured by the definition's group, like the chips. */
.cp-stat                           { font-weight: 600; }
.cp-stat[hidden], .cp-stat-none[hidden] { display: none; }
.cp-stat-sep::before               { content: ", "; font-weight: 400; color: #4a5568; white-space: pre; }
.cp-stat-none                      { color: #718096; }
.cp-stat[data-group="pending"]     { color: var(--cp-trk-pending-fg); }
.cp-stat[data-group="print"]       { color: var(--cp-trk-print-fg); }
.cp-stat[data-group="assigned"]    { color: var(--cp-trk-assigned-fg); }
.cp-stat[data-group="inprogress"]  { color: var(--cp-trk-inprogress-fg); }
.cp-stat[data-group="done"]        { color: var(--cp-trk-done-fg); }
.cp-stat[data-group="undecided"]   { color: var(--cp-trk-undecided-fg); font-weight: 400; }
.cp-stat[data-group="notneeded"]   { color: var(--cp-trk-notneeded-fg); font-weight: 400; }
/* Run-mode sticky progress/sync bar — phone only; shown in the ≤600px block. */
.cp-mobile-runbar { display: none; }

/* Award type accent border */
.cp-aw-type-title  { border-left: 4px solid #d69e2e !important; }
.cp-aw-type-ladder { border-left: 4px solid #9f7aea !important; }
.cp-aw-type-award  { border-left: 4px solid #38a169 !important; }

/* Published mode: hide drag column */
.cp-list-published .cp-reorder-btns { visibility: hidden; pointer-events: none; }

/* ============================================================
   SPREADSHEET REDESIGN — Court Planner v2
   ============================================================ */

/* Density tokens — applied at .cp-award-list level */
.cp-density-cozy        { --cp-row-py: 11px; --cp-row-px: 14px; --cp-row-font: 14px; --cp-row-num: 13px; --cp-chip-font: 11px;   --cp-chip-py: 3px; --cp-chip-gap: 4px; }
.cp-density-comfortable { --cp-row-py: 6px;  --cp-row-px: 12px; --cp-row-font: 13px; --cp-row-num: 12px; --cp-chip-font: 10.5px; --cp-chip-py: 2px; --cp-chip-gap: 3px; }
.cp-density-compact     { --cp-row-py: 2px;  --cp-row-px: 10px; --cp-row-font: 12px; --cp-row-num: 11px; --cp-chip-font: 10px;   --cp-chip-py: 1px; --cp-chip-gap: 2px; }

/* Toolbar above the spreadsheet */
.cp-list-toolbar {
    display: flex; align-items: center; gap: 10px;
    padding: 7px 12px;
    background: #f7fafc;
    border: 1px solid #e2e8f0;
    border-bottom: none;
    border-radius: 8px 8px 0 0;
    font-size: 12px;
    color: #4a5568;
    flex-wrap: wrap;
}
.cp-list-toolbar-label {
    font-size: 10px; font-weight: 700; color: #a0aec0;
    text-transform: uppercase; letter-spacing: .08em;
}
.cp-list-toolbar-spacer { flex: 1 1 auto; min-width: 4px; }

/* Density segmented control */
.cp-density-seg {
    display: inline-flex;
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: 2px;
    gap: 1px;
}
.cp-density-seg button {
    background: none; border: none;
    padding: 4px 9px; font-size: 11px; color: #4a5568;
    cursor: pointer; border-radius: 4px;
    font-weight: 600; display: inline-flex; align-items: center; gap: 5px;
    transition: background .12s, color .12s;
    line-height: 1;
}
.cp-density-seg button:hover { background: #f7fafc; }
.cp-density-seg button.active { background: #2c5282; color: #fff; }
.cp-density-seg button.active:hover { background: #2c5282; }
.cp-density-seg button i { font-size: 10px; }
button#cp-expand-all { font-size: 11px; padding: 3px 9px; }
button#cp-expand-all i { font-size: 10px; }

/* When the toolbar is present, the list should square its top corners */
.cp-list-toolbar + .cp-award-list { border-radius: 0 0 8px 8px; border-top: none; }

/* ----- Grid template for header + rows (spreadsheet alignment) -----
   Columns: drag/order | num | recipient | award | type | flags | scroll/regalia chips | status | chevron
*/
.cp-row-grid {
    display: grid;
    grid-template-columns: 28px 32px minmax(110px, 1.3fr) minmax(160px, 1.6fr) 78px 50px 156px 96px 22px;
    align-items: center;
    column-gap: 8px;
}
.cp-list-published .cp-row-grid {
    /* Wider status column to fit Grant / Skip buttons */
    grid-template-columns: 28px 32px minmax(110px, 1.3fr) minmax(160px, 1.6fr) 78px 50px 156px 178px 22px;
}

/* Header row — sticky, label-style */
.cp-list-header {
    background: #f7fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 7px var(--cp-row-px, 12px);
    font-size: 10px; font-weight: 700;
    color: #718096;
    text-transform: uppercase; letter-spacing: .07em;
    position: sticky; top: 0; z-index: 4;
}
.cp-list-header > div {
    white-space: nowrap; overflow: hidden;
    text-overflow: ellipsis;
}
.cp-list-header .cp-hdr-num     { text-align: right; padding-right: 2px; }
.cp-list-header .cp-hdr-status  { text-align: left; }

/* The list itself becomes the spreadsheet container */
.cp-award-list { background: #fff; }
/* Override the old per-row border-bottom — single 1px on row instead */
.cp-award-row { border-bottom: 1px solid #edf2f7; background: #fff; }
.cp-award-row:last-child { border-bottom: none; }

/* Zebra striping (subtle) — light mode */
.cp-award-row:nth-child(even) { background: #fafbfc; }
.cp-density-compact .cp-award-row:nth-child(even) { background: #fbfcfd; }

/* The row's main interactive area becomes a grid */
.cp-award-row-main {
    padding: var(--cp-row-py, 6px) var(--cp-row-px, 12px);
    font-size: var(--cp-row-font, 13px);
    cursor: pointer;
    column-gap: 8px;
    /* Re-declare grid template since this overrides the old flex display */
    display: grid;
}
.cp-award-row-main:hover { background: #edf2f7; }

/* Cells */
.cp-cell { min-width: 0; }
.cp-cell-order  { display: flex; align-items: center; justify-content: flex-start; }
.cp-cell-num    { color: #a0aec0; font-variant-numeric: tabular-nums; font-size: var(--cp-row-num, 12px); text-align: right; padding-right: 2px; font-weight: 600; }
.cp-cell-recipient { display: flex; align-items: baseline; gap: 6px; min-width: 0; font-weight: 700; color: #2d3748; overflow: hidden; }
.cp-cell-recipient .cp-recipient-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.cp-cell-recipient .cp-award-park    { font-weight: 400; color: #718096; font-size: 11px; letter-spacing: .2px; flex-shrink: 0; }
.cp-cell-recipient .cp-note-btn      { background: none; border: none; cursor: pointer; color: #a0aec0; font-size: 11px; padding: 0; flex-shrink: 0; line-height: 1; transition: color .15s; }
.cp-cell-recipient .cp-note-btn:hover { color: #4a5568; }
.cp-cell-award   { color: #4a5568; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: flex; align-items: baseline; gap: 4px; min-width: 0; }
.cp-cell-award .cp-award-name-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.cp-cell-award .cp-award-rank:not(.ladder-rank) { color: #a0aec0; font-size: 11px; flex-shrink: 0; font-weight: 600; }
.cp-cell-award .cp-award-rank.ladder-rank { font-size: 11px; flex-shrink: 0; font-weight: 600; }
/* The award over its grantor pill. The pill takes the line the two status chips
   already give the row, so it costs no height. */
.cp-cell-awardcol { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
.cp-cell-awardcol > * { max-width: 100%; }
.cp-grantor-slot { display: flex; min-width: 0; }
.cp-award-row.cp-skipped .cp-grantor-slot { opacity: .6; }
.cp-hero-meta .cp-grantor-pill { font-size: 12px; padding: 2px 10px; }
/* Choose Grantor modal */
.cp-grantor-group { margin-bottom: 12px; }
.cp-grantor-label { margin-bottom: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #718096; }
html[data-theme="dark"] .cp-grantor-label { color: #97a3b4; }
.cp-grantor-group .cp-giver-pills { margin-bottom: 0; }
.cp-cell-type    { display: flex; align-items: center; }
.cp-cell-type > * { width: 100%; text-align: center; }
.cp-cell-flags   { display: flex; gap: 4px; align-items: center; flex-wrap: nowrap; overflow: hidden; }
.cp-rg-slot { display: contents; }
.cp-cell-tracking { display: flex; flex-direction: column; align-items: flex-start; gap: var(--cp-chip-gap, 3px); }
.cp-cell-status  { display: flex; align-items: center; gap: 6px; flex-wrap: nowrap; }
.cp-cell-chevron { color: #cbd5e0; font-size: 11px; text-align: center; display: flex; align-items: center; justify-content: center; }

/* ----- Scroll / regalia status chips -----
   A chip is a <button>: button.cp-chip (0,1,1) restates every box property so the UA
   and any element-level button rule cannot reshape it. Sized by the density tokens.
   Colour keys on data-group (from the shared definition, never on a status number), one
   colour per group for both types: pending slate, print blue, assigned purple, inprogress
   amber, done green, notneeded pale grey and hatched (so it never reads as Pending). The
   label carries the state; colour only echoes it. The --cp-trk-* tokens (:root, below)
   are the one palette: chip, picker dot and status-bar count all read them. */
button.cp-chip, .cp-chip {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; gap: 4px;
    box-sizing: border-box; max-width: 100%; min-width: 0; min-height: 0;
    margin: 0; padding: var(--cp-chip-py, 2px) 7px var(--cp-chip-py, 2px) 6px;
    border: 1px solid #e2e8f0; border-radius: 10px;
    background: #edf2f7; color: #4a5568; box-shadow: none;
    font-family: inherit; font-size: var(--cp-chip-font, 10.5px); font-weight: 600;
    line-height: 1.25; letter-spacing: 0; text-transform: none; text-align: left;
    white-space: nowrap; cursor: pointer;
    transition: border-color .12s, box-shadow .12s;
}
.cp-chip .cp-chip-icon  { font-size: .95em; opacity: .85; flex-shrink: 0; }
.cp-chip .cp-chip-label { overflow: hidden; text-overflow: ellipsis; min-width: 0; }
.cp-chip .cp-chip-caret { font-size: .85em; opacity: .55; flex-shrink: 0; }
/* Hover outranks every per-status colour rule: (0,4,1) over the light (0,3,0) ones,
   and the dark twin (0,5,2) over html[data-theme="dark"] .cp-chip[..][..] (0,4,1). */
.cp-cell-tracking button.cp-chip[data-status]:hover { border-color: currentColor; }
html[data-theme="dark"] .cp-cell-tracking button.cp-chip[data-status]:hover { border-color: currentColor; }
button.cp-chip:focus-visible, button.cp-chip[aria-expanded="true"] { outline: none; box-shadow: 0 0 0 2px #90cdf4; }
button.cp-chip[aria-busy="true"] { opacity: .6; cursor: progress; }
:root {
    /* Tracking-status palette, per group. -bg/-fg/-bd colour a chip (text >= 4.5:1 on its
       fill); -mark is the solid swatch (picker dot, Resource Planning bar block), checked
       with the dataviz validator against the menu surface. */
    --cp-trk-pending-bg: #edf2f7;     --cp-trk-pending-fg: #4a5568;     --cp-trk-pending-bd: #e2e8f0;     --cp-trk-pending-mark: #718096;
    --cp-trk-print-bg: #ebf4ff;       --cp-trk-print-fg: #2b6cb0;       --cp-trk-print-bd: #bee3f8;       --cp-trk-print-mark: #2b6cb0;
    --cp-trk-assigned-bg: #faf5ff;    --cp-trk-assigned-fg: #6b46c1;    --cp-trk-assigned-bd: #e9d8fd;    --cp-trk-assigned-mark: #9f7aea;
    --cp-trk-inprogress-bg: #fffaf0;  --cp-trk-inprogress-fg: #975a16;  --cp-trk-inprogress-bd: #fbd38d;  --cp-trk-inprogress-mark: #c08419;
    --cp-trk-done-bg: #f0fff4;        --cp-trk-done-fg: #276749;        --cp-trk-done-bd: #c6f6d5;        --cp-trk-done-mark: #2f855a;
    --cp-trk-undecided-bg: #fff;      --cp-trk-undecided-fg: #5a6578;   --cp-trk-undecided-bd: #cbd5e0;
    --cp-trk-notneeded-bg: #f8fafc;   --cp-trk-notneeded-fg: #5a6578;   --cp-trk-notneeded-bd: #cbd5e0;   --cp-trk-notneeded-mark: #e2e8f0;
    --cp-trk-notneeded-stripe: #dfe5ec;
    --cp-trk-notneeded-hatch: repeating-linear-gradient(135deg, var(--cp-trk-notneeded-bg) 0 3px, var(--cp-trk-notneeded-stripe) 3px 6px);
    /* The bar block's fill: the -mark grey hatched with a darker stripe, no border, so it
       reads as hatched (never as a flat Pending grey) and stays the palest block. */
    --cp-trk-notneeded-bar-stripe: #b8c2d0;
    --cp-trk-notneeded-bar: repeating-linear-gradient(135deg, var(--cp-trk-notneeded-mark) 0 3px, var(--cp-trk-notneeded-bar-stripe) 3px 5px);
}
html[data-theme="dark"] {
    --cp-trk-pending-bg: #2d3748;     --cp-trk-pending-fg: #cbd5e0;     --cp-trk-pending-bd: #4a5568;     --cp-trk-pending-mark: #a0aec0;
    --cp-trk-print-bg: rgba(66,153,225,.16);   --cp-trk-print-fg: #90cdf4;   --cp-trk-print-bd: rgba(144,205,244,.35);   --cp-trk-print-mark: #3274c8;
    --cp-trk-assigned-bg: rgba(159,122,234,.18); --cp-trk-assigned-fg: #d6bcfa; --cp-trk-assigned-bd: rgba(214,188,250,.35); --cp-trk-assigned-mark: #9f7aea;
    --cp-trk-inprogress-bg: rgba(237,137,54,.16); --cp-trk-inprogress-fg: #fbd38d; --cp-trk-inprogress-bd: rgba(251,211,141,.35); --cp-trk-inprogress-mark: #c08419;
    --cp-trk-done-bg: rgba(72,187,120,.16);    --cp-trk-done-fg: #9ae6b4;    --cp-trk-done-bd: rgba(154,230,180,.35);    --cp-trk-done-mark: #38a169;
    --cp-trk-undecided-bg: transparent; --cp-trk-undecided-fg: #a9b4c4; --cp-trk-undecided-bd: #4a5568;
    --cp-trk-notneeded-bg: #1a2030;   --cp-trk-notneeded-fg: #9aa5b5;   --cp-trk-notneeded-bd: #3a4558;   --cp-trk-notneeded-mark: #2d3748;
    --cp-trk-notneeded-stripe: #2a3344;
    --cp-trk-notneeded-bar-stripe: #46536a;
}
.cp-chip[data-group="undecided"]  { background: var(--cp-trk-undecided-bg);  color: var(--cp-trk-undecided-fg);  border-color: var(--cp-trk-undecided-bd); }
.cp-chip[data-group="pending"]    { background: var(--cp-trk-pending-bg);    color: var(--cp-trk-pending-fg);    border-color: var(--cp-trk-pending-bd); }
.cp-chip[data-group="print"]      { background: var(--cp-trk-print-bg);      color: var(--cp-trk-print-fg);      border-color: var(--cp-trk-print-bd); }
.cp-chip[data-group="assigned"]   { background: var(--cp-trk-assigned-bg);   color: var(--cp-trk-assigned-fg);   border-color: var(--cp-trk-assigned-bd); }
.cp-chip[data-group="inprogress"] { background: var(--cp-trk-inprogress-bg); color: var(--cp-trk-inprogress-fg); border-color: var(--cp-trk-inprogress-bd); }
.cp-chip[data-group="done"]       { background: var(--cp-trk-done-bg);       color: var(--cp-trk-done-fg);       border-color: var(--cp-trk-done-bd); }
.cp-chip[data-group="notneeded"]  { background: var(--cp-trk-notneeded-hatch); color: var(--cp-trk-notneeded-fg); border-color: var(--cp-trk-notneeded-bd); border-style: dashed; }
html[data-theme="dark"] button.cp-chip, html[data-theme="dark"] .cp-chip { background: #2d3748; color: #cbd5e0; border-color: #4a5568; }
html[data-theme="dark"] button.cp-chip:focus-visible,
html[data-theme="dark"] button.cp-chip[aria-expanded="true"] { box-shadow: 0 0 0 2px #4299e1; }
/* The dark base rule above is (0,2,2); restate the group fills at (0,3,1)+ so they win.
   The tokens already carry the dark values. */
html[data-theme="dark"] .cp-chip[data-group="undecided"]  { background: var(--cp-trk-undecided-bg);  color: var(--cp-trk-undecided-fg);  border-color: var(--cp-trk-undecided-bd); }
html[data-theme="dark"] .cp-chip[data-group="pending"]    { background: var(--cp-trk-pending-bg);    color: var(--cp-trk-pending-fg);    border-color: var(--cp-trk-pending-bd); }
html[data-theme="dark"] .cp-chip[data-group="print"]      { background: var(--cp-trk-print-bg);      color: var(--cp-trk-print-fg);      border-color: var(--cp-trk-print-bd); }
html[data-theme="dark"] .cp-chip[data-group="assigned"]   { background: var(--cp-trk-assigned-bg);   color: var(--cp-trk-assigned-fg);   border-color: var(--cp-trk-assigned-bd); }
html[data-theme="dark"] .cp-chip[data-group="inprogress"] { background: var(--cp-trk-inprogress-bg); color: var(--cp-trk-inprogress-fg); border-color: var(--cp-trk-inprogress-bd); }
html[data-theme="dark"] .cp-chip[data-group="done"]       { background: var(--cp-trk-done-bg);       color: var(--cp-trk-done-fg);       border-color: var(--cp-trk-done-bd); }
html[data-theme="dark"] .cp-chip[data-group="notneeded"]  { background: var(--cp-trk-notneeded-hatch); color: var(--cp-trk-notneeded-fg); border-color: var(--cp-trk-notneeded-bd); }
/* A Scrollery Print line has no scroll maker; its expand panel hides the field. */
.cp-scroll-maker-field[hidden] { display: none; }
/* About-panel legend swatches: the same chip, inert. */
.cp-chip.cp-chip-demo { cursor: default; pointer-events: none; }

/* The one shared status picker. position:fixed and measured from the chip
   (cpOpenTrackMenu), like .cp-ac-dropdown, so the overflow-x:auto award list
   cannot clip it. */
.cp-track-menu {
    position: fixed; z-index: 1100; width: 214px; box-sizing: border-box;
    background: #fff; border: 1px solid #e2e8f0; border-radius: 6px;
    box-shadow: 0 6px 18px rgba(0,0,0,.14); padding: 4px;
    font-size: 12px; color: #2d3748; text-align: left;
}
.cp-track-menu[hidden] { display: none; }
.cp-track-menu-head { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #a0aec0; padding: 4px 8px 2px; }
.cp-track-opt { display: flex; align-items: flex-start; gap: 8px; padding: 6px 8px; border-radius: 4px; cursor: pointer; outline: none; }
.cp-track-opt:hover, .cp-track-opt:focus { background: #edf2f7; }
.cp-track-opt:focus-visible { box-shadow: inset 0 0 0 2px #90cdf4; }
.cp-track-opt-text { flex: 1 1 auto; min-width: 0; }
.cp-track-opt-text small { display: block; color: #718096; font-size: 10.5px; margin-top: 1px; }
.cp-track-opt-current .cp-track-opt-text { font-weight: 700; }
.cp-track-opt-check { color: #2b6cb0; font-size: 11px; margin-top: 2px; visibility: hidden; }
.cp-track-opt-current .cp-track-opt-check { visibility: visible; }
.cp-track-opt[aria-disabled="true"] { opacity: .45; cursor: not-allowed; }
.cp-track-opt[aria-disabled="true"]:hover { background: none; }
.cp-track-dot { width: 9px; height: 9px; border-radius: 50%; margin-top: 3px; flex-shrink: 0; box-sizing: border-box; background: var(--cp-trk-pending-mark); }
/* Not chosen: an empty ring. */
.cp-track-dot[data-group="undecided"]  { background: none; border: 1.5px solid var(--cp-trk-pending-mark); }
.cp-track-dot[data-group="print"]      { background: var(--cp-trk-print-mark); }
.cp-track-dot[data-group="assigned"]   { background: var(--cp-trk-assigned-mark); }
.cp-track-dot[data-group="inprogress"] { background: var(--cp-trk-inprogress-mark); }
.cp-track-dot[data-group="done"]       { background: var(--cp-trk-done-mark); }
/* Not Needed: a hatched ring, so it never reads as the solid slate Pending dot. */
.cp-track-dot[data-group="notneeded"]  { background: var(--cp-trk-notneeded-hatch); border: 1px solid var(--cp-trk-notneeded-bd); }
html[data-theme="dark"] .cp-track-menu { background: #1f2733; border-color: #2d3748; color: #e2e8f0; box-shadow: 0 6px 18px rgba(0,0,0,.5); }
html[data-theme="dark"] .cp-track-menu-head { color: #718096; }
html[data-theme="dark"] .cp-track-opt:hover, html[data-theme="dark"] .cp-track-opt:focus { background: #2d3748; }
html[data-theme="dark"] .cp-track-opt[aria-disabled="true"]:hover { background: none; }
html[data-theme="dark"] .cp-track-opt-text small { color: #a0aec0; }
html[data-theme="dark"] .cp-track-opt-check { color: #90cdf4; }
/* Dark dots: the --cp-trk-*-mark tokens carry the dark steps. */

/* Print Scrollery scrolls (N): sized to sit in the toolbar beside the density control. */
.cp-list-toolbar .cp-scrollery-btn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 10px; font-size: 11px; font-weight: 600; line-height: 1.2;
}
.cp-list-toolbar .cp-scrollery-btn:disabled { opacity: .5; cursor: not-allowed; }
.cp-list-toolbar .cp-scrollery-btn:disabled:hover { background: #fff; }
html[data-theme="dark"] .cp-list-toolbar .cp-scrollery-btn:disabled:hover { background: #1f2733; }

/* The post-print bar: "N Scrollery scrolls opened…" / "K of N printed." · Complete those K? · Not yet */
.cp-print-bar { background: #ebf8ff; border: 1px solid #90cdf4; color: #2c5282; border-radius: 8px; padding: 10px 14px; margin-bottom: 10px; font-size: 13px; }
.cp-print-bar[hidden] { display: none; }
.cp-print-bar-main { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.cp-print-bar-icon { font-size: 16px; color: #2b6cb0; flex-shrink: 0; }
.cp-print-bar-text-wrap { flex: 1 1 200px; min-width: 0; line-height: 1.4; }
.cp-print-bar-text { font-weight: 600; }
.cp-print-bar-progress { display: block; font-size: 12px; font-weight: 500; margin-top: 2px; }
.cp-print-bar-progress:empty { display: none; }
.cp-print-bar-text a { color: inherit; text-decoration: underline; font-weight: 700; margin-left: 4px; }
.cp-print-bar-actions { display: inline-flex; gap: 8px; flex-wrap: wrap; }
.cp-print-bar-actions[hidden], .cp-print-bar-close[hidden] { display: none; }
.cp-print-bar-close { background: none; border: none; color: #4a5568; cursor: pointer; font-size: 18px; line-height: 1; padding: 2px 6px; flex-shrink: 0; }
.cp-print-bar-close:hover { color: #2b6cb0; }
.cp-print-bar-skipped, .cp-print-bar-note { margin-top: 8px; padding-top: 8px; border-top: 1px solid #bee3f8; color: #2d3748; font-size: 12px; line-height: 1.45; }
.cp-print-bar-skipped[hidden], .cp-print-bar-note[hidden] { display: none; }
.cp-print-bar-skipped ul { margin: 4px 0 0; padding-left: 18px; }
.cp-print-bar-skipped li { margin: 1px 0; }
.cp-print-bar-note p { margin: 0; }
.cp-print-bar-note p + p { margin-top: 3px; }
html[data-theme="dark"] .cp-print-bar { background: rgba(99,179,237,.12); border-color: rgba(99,179,237,.4); color: #90cdf4; }
html[data-theme="dark"] .cp-print-bar-icon { color: #90cdf4; }
html[data-theme="dark"] .cp-print-bar-close { color: #a0aec0; }
html[data-theme="dark"] .cp-print-bar-close:hover { color: #90cdf4; }
html[data-theme="dark"] .cp-print-bar-skipped,
html[data-theme="dark"] .cp-print-bar-note { color: #e2e8f0; border-top-color: rgba(99,179,237,.3); }

/* Reorder arrows compact in spreadsheet */
.cp-row-grid .cp-reorder-btns { gap: 0; }
.cp-row-grid .cp-reorder-btn { width: 18px; height: 13px; font-size: 8px; }
.cp-density-compact .cp-row-grid .cp-reorder-btn { height: 11px; }
.cp-density-cozy    .cp-row-grid .cp-reorder-btn { height: 15px; }

/* Type badge — pill in cozy/comfortable, square chip in compact */
.cp-cell-type .cp-type-title,
.cp-cell-type .cp-type-ladder,
.cp-cell-type .cp-type-award,
.cp-cell-type .cp-type-paragon,
.cp-cell-type .cp-type-masterhood,
.cp-cell-type .cp-type-knighthood,
.cp-cell-type .cp-type-custom,
.cp-cell-type .cp-type-note {
    width: 100%; box-sizing: border-box;
    text-align: center; padding: 1px 6px; font-size: 10px;
    letter-spacing: .04em;
}
.cp-density-compact .cp-cell-type .cp-type-title,
.cp-density-compact .cp-cell-type .cp-type-ladder,
.cp-density-compact .cp-cell-type .cp-type-award,
.cp-density-compact .cp-cell-type .cp-type-paragon,
.cp-density-compact .cp-cell-type .cp-type-masterhood,
.cp-density-compact .cp-cell-type .cp-type-knighthood,
.cp-density-compact .cp-cell-type .cp-type-custom,
.cp-density-compact .cp-cell-type .cp-type-note { font-size: 9px; padding: 0 4px; border-radius: 3px; }

/* Status badge sizing by density */
.cp-density-compact .cp-aw-badge { padding: 1px 6px; font-size: 10px; }

/* Cozy mode: allow recipient to wrap park abbrev underneath */
.cp-density-cozy .cp-cell-recipient { flex-direction: column; align-items: flex-start; gap: 1px; }
.cp-density-cozy .cp-cell-recipient .cp-award-park { font-size: 10px; margin-left: 0; }
/* Award name on its own line, then rank and grantor side by side. */
.cp-density-cozy .cp-cell-awardcol { flex-flow: row wrap; align-items: center; gap: 2px 5px; line-height: 1.3; }
.cp-density-cozy .cp-cell-award { display: contents; }
.cp-density-cozy .cp-cell-award .cp-award-name-text { flex: 1 0 100%; color: #4a5568; }
html[data-theme="dark"] .cp-density-cozy .cp-cell-award .cp-award-name-text { color: #a0aec0; }

/* Compact mode: shrink padding aggressively */
.cp-density-compact .cp-cell-recipient { font-size: 12px; }
.cp-density-compact .cp-cell-recipient .cp-award-park { font-size: 10px; }
.cp-density-compact .cp-cell-award      { font-size: 12px; }
.cp-density-compact .cp-cell-awardcol   { gap: 1px; }
.cp-density-compact .cp-grantor-pill    { font-size: 10px; line-height: 1.35; }
.cp-density-compact .cp-flag-local,
.cp-density-compact .cp-flag-rec        { width: 16px; height: 16px; font-size: 8px; }
.cp-density-comfortable .cp-flag-local,
.cp-density-comfortable .cp-flag-rec    { width: 18px; height: 18px; font-size: 9px; }

/* Granted / Skipped rows */
.cp-award-row.cp-granted .cp-award-row-main,
.cp-award-row.cp-skipped .cp-award-row-main { padding-top: 4px; padding-bottom: 4px; }
.cp-density-compact .cp-award-row.cp-granted .cp-award-row-main,
.cp-density-compact .cp-award-row.cp-skipped .cp-award-row-main { padding-top: 2px; padding-bottom: 2px; }

/* Hide the colored left border on rows when in spreadsheet view (type column shows it instead).
   Keep a 3px colored marker on the order cell. */
.cp-award-row.cp-aw-type-title,
.cp-award-row.cp-aw-type-ladder,
.cp-award-row.cp-aw-type-award { border-left: none !important; }
.cp-cell-order { position: relative; }
.cp-award-row.cp-aw-type-title  .cp-cell-order::before,
.cp-award-row.cp-aw-type-ladder .cp-cell-order::before,
.cp-award-row.cp-aw-type-award  .cp-cell-order::before {
    content: ''; position: absolute; left: -12px; top: 0; bottom: 0; width: 3px;
}
.cp-award-row.cp-aw-type-title  .cp-cell-order::before { background: #d69e2e; }
.cp-award-row.cp-aw-type-ladder .cp-cell-order::before { background: #9f7aea; }
.cp-award-row.cp-aw-type-award  .cp-cell-order::before { background: #38a169; }

/* Grant / Skip in published mode — sized to fit status column */
.cp-list-published .cp-grant-actions .cp-btn-grant,
.cp-list-published .cp-grant-actions .cp-btn-skip {
    padding: 3px 8px; font-size: 11px; gap: 4px;
}
.cp-density-compact .cp-list-published .cp-grant-actions .cp-btn-grant,
.cp-density-compact .cp-list-published .cp-grant-actions .cp-btn-skip {
    padding: 2px 6px; font-size: 10px;
}

/* Expand area — match new alignment */
.cp-award-row-expand { padding: 14px 18px 16px; border-top: 1px solid #edf2f7; background: #fafbfc; }
.cp-density-compact .cp-award-row-expand { padding: 10px 14px 12px; }

/* ----- Sidebar collapse ----- */
.cp-sidebar { width: 220px; flex-shrink: 0; transition: width .22s ease; position: relative; }
.cp-sidebar-rail {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 8px; padding: 0 2px;
}
.cp-sidebar-rail-label {
    font-size: 10px; font-weight: 700; color: #a0aec0;
    text-transform: uppercase; letter-spacing: .08em;
}
.cp-sidebar-collapse-btn {
    background: #fff; border: 1px solid #e2e8f0;
    width: 26px; height: 26px; border-radius: 6px;
    cursor: pointer; color: #718096;
    display: flex; align-items: center; justify-content: center;
    transition: color .12s, border-color .12s, background .12s;
}
.cp-sidebar-collapse-btn:hover { color: #2d3748; border-color: #cbd5e0; background: #f7fafc; }
.cp-sidebar-collapse-btn i { font-size: 11px; }

/* Collapsed state */
.cp-body.cp-sidebar-collapsed .cp-sidebar { width: 30px; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-card { display: none; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-rail { justify-content: center; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-rail-label { display: none; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-collapse-btn { width: 30px; height: 30px; }

/* Chevron direction by state */
.cp-sidebar-collapse-btn .cp-side-arrow-collapse { display: inline-block; }
.cp-sidebar-collapse-btn .cp-side-arrow-expand   { display: none; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-collapse-btn .cp-side-arrow-collapse { display: none; }
.cp-body.cp-sidebar-collapsed .cp-sidebar-collapse-btn .cp-side-arrow-expand   { display: inline-block; }

/* ----- Error box + section-header reusable bits ----- */
.cp-h2-icon   { color: #4a5568; margin-right: 6px; }
.cp-count     { font-size: 13px; color: #718096; font-weight: 400; }
.cp-btn-danger-inline { background: #fff5f5 !important; border: 1px solid #fc8181 !important; color: #c53030 !important; }
/* Item 13: a guarded action on a resolved row is DISABLED, not merely dimmed with the
   row. Style the disabled state so it reads as unavailable rather than broken; its
   data-tip (swapped in cpSyncRowGuards) says why. */
.cp-expand-actions button:disabled, .cp-send-local-btn:disabled { opacity: .45; cursor: not-allowed; }

/* ----- About-card pills & legend (light mode defaults) ----- */
.cp-about-body { font-size: 12px; line-height: 1.55; color: #4a5568; }
.cp-about-section { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #a0aec0; margin-bottom: 6px; }
.cp-about-flow { display: flex; align-items: center; gap: 5px; margin-bottom: 12px; flex-wrap: wrap; }
.cp-about-arrow { color: #cbd5e0; font-size: 10px; }
.cp-about-list { margin: 0 0 12px; padding-left: 14px; }
.cp-about-list li { margin-bottom: 4px; }
.cp-about-p { margin: 0 0 12px; }
.cp-about-track-row { display: flex; align-items: flex-start; gap: 8px; margin-bottom: 6px; }
.cp-about-track-type { flex-shrink: 0; min-width: 52px; }
.cp-about-chips { display: flex; flex-wrap: wrap; gap: 4px; }
.cp-about-legend { background: #f7fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; font-size: 11px; color: #718096; margin-top: 4px; }

/* Status pills used in About section (workflow chain + grant/skip examples) */
.cp-pill { display: inline-block; padding: 2px 7px; border-radius: 4px; font-size: 11px; font-weight: 700; }
.cp-pill-draft     { background: #edf2f7; color: #718096; }
.cp-pill-published { background: #ebf8ff; color: #2b6cb0; }
.cp-pill-complete  { background: #f0fff4; color: #276749; }
.cp-pill-grant     { background: #f0fff4; color: #276749; border: 1px solid #9ae6b4; padding: 1px 6px; }
.cp-pill-skip      { background: #edf2f7; color: #718096; border: 1px solid #cbd5e0; padding: 1px 6px; }

/* ----- Dark-mode pre-emptive overrides ----- */
/* New spreadsheet surfaces */
html[data-theme="dark"] .cp-list-toolbar { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-list-toolbar-label,
html[data-theme="dark"] .cp-sidebar-rail-label { color: #718096; }
html[data-theme="dark"] .cp-density-seg { background: #161b22; border-color: #2d3748; }
html[data-theme="dark"] .cp-density-seg button { color: #cbd5e0; }
html[data-theme="dark"] .cp-density-seg button:hover { background: #1f2733; }
html[data-theme="dark"] .cp-list-header { background: #1f2733; color: #a0aec0; border-color: #2d3748; }
html[data-theme="dark"] .cp-award-list { background: #161b22; border-color: #2d3748; }
html[data-theme="dark"] .cp-award-row { background: #161b22; border-color: #1f2733; }
html[data-theme="dark"] .cp-award-row:nth-child(even) { background: #1a2030; }
html[data-theme="dark"] .cp-award-row-main:hover { background: #1f2733; }
html[data-theme="dark"] .cp-cell-recipient { color: #e2e8f0; }
html[data-theme="dark"] .cp-cell-award     { color: #a0aec0; }
html[data-theme="dark"] .cp-cell-num,
html[data-theme="dark"] .cp-cell-chevron   { color: #4a5568; }
html[data-theme="dark"] .cp-award-row-expand { background: #1a2030; border-color: #2d3748; }
html[data-theme="dark"] .cp-sidebar-collapse-btn { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-sidebar-collapse-btn:hover { background: #2d3748; }
/* Collapsed rail: the state rule re-sizes the button at higher specificity, so restate
   the dark palette at that specificity or the chevron reads as a light-grey box. */
html[data-theme="dark"] .cp-body.cp-sidebar-collapsed .cp-sidebar-collapse-btn { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }

/* Status bar + section heading */
html[data-theme="dark"] .cp-status-bar { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-status-sep { color: #4a5568; }
html[data-theme="dark"] .cp-stat-sep::before { color: #cbd5e0; }
html[data-theme="dark"] .cp-stat-none { color: #a0aec0; }
html[data-theme="dark"] #cp-award-count { color: #718096 !important; }

/* Sidebar cards */
html[data-theme="dark"] .cp-sidebar-card { background: #161b22; border-color: #2d3748; box-shadow: none; }
html[data-theme="dark"] .cp-sidebar-card-header { background: #1f2733; border-color: #2d3748; color: #a0aec0; }
html[data-theme="dark"] .cp-sb-sort-btn,
html[data-theme="dark"] .cp-sb-sort-btn:hover,
html[data-theme="dark"] .cp-sidebar-card hr { border-top-color: #2d3748 !important; }

/* About card content */
html[data-theme="dark"] .cp-about-body { color: #cbd5e0; }
html[data-theme="dark"] .cp-about-section { color: #718096; }
html[data-theme="dark"] .cp-about-arrow { color: #4a5568; }
html[data-theme="dark"] .cp-about-legend { background: #1f2733; border-color: #2d3748; color: #a0aec0; }

/* Workflow / pill chips — soften the light pastel backgrounds */
html[data-theme="dark"] .cp-pill-draft     { background: rgba(160,174,192,.15);  color: #cbd5e0; }
html[data-theme="dark"] .cp-pill-published { background: rgba(99,179,237,.18);   color: #90cdf4; }
html[data-theme="dark"] .cp-pill-complete  { background: rgba(72,187,120,.18);   color: #9ae6b4; }
html[data-theme="dark"] .cp-pill-grant     { background: rgba(72,187,120,.18);   color: #9ae6b4; border-color: rgba(72,187,120,.4); }
html[data-theme="dark"] .cp-pill-skip      { background: rgba(160,174,192,.15);  color: #cbd5e0; border-color: rgba(160,174,192,.3); }

/* Type chips in spreadsheet rows — same softening */
html[data-theme="dark"] .cp-type-title  { background: rgba(214,158,46,.18);  color: #f6e05e; border-color: rgba(214,158,46,.4); }
html[data-theme="dark"] .cp-type-ladder { background: rgba(159,122,234,.20); color: #d6bcfa; border-color: rgba(159,122,234,.4); }
html[data-theme="dark"] .cp-type-award  { background: rgba(72,187,120,.18);  color: #9ae6b4; border-color: rgba(72,187,120,.4); }
html[data-theme="dark"] .cp-type-paragon    { background: rgba(56,178,172,.18); color: #81e6d9; border-color: rgba(56,178,172,.4); }
html[data-theme="dark"] .cp-type-masterhood { background: rgba(66,153,225,.18); color: #90cdf4; border-color: rgba(66,153,225,.4); }
html[data-theme="dark"] .cp-type-knighthood { background: rgba(229,62,62,.18);  color: #feb2b2; border-color: rgba(229,62,62,.4); }
html[data-theme="dark"] .cp-type-custom     { background: rgba(160,174,192,.16); color: #cbd5e0; border-color: rgba(160,174,192,.4); }
html[data-theme="dark"] .cp-type-note       { background: transparent; color: #a0aec0; border-color: #4a5568; }

/* Status badge backgrounds use inline styles — apply darker, more readable variants by status class */
html[data-theme="dark"] .cp-award-row[data-status-tone="given"]      .cp-aw-badge,
html[data-theme="dark"] .cp-award-row.cp-granted .cp-aw-badge { background: rgba(72,187,120,.18) !important; color: #9ae6b4 !important; box-shadow: inset 0 0 0 1px rgba(72,187,120,.35); }
html[data-theme="dark"] .cp-award-row.cp-skipped .cp-aw-badge { background: rgba(229,62,62,.16) !important; color: #fc8181 !important; box-shadow: inset 0 0 0 1px rgba(229,62,62,.35); }

/* Flag badges (PtL, From-Rec) */
html[data-theme="dark"] .cp-flag-local { background: rgba(214,158,46,.20); color: #f6e05e; border-color: rgba(214,158,46,.4); }
html[data-theme="dark"] .cp-flag-rec   { background: rgba(99,179,237,.18); color: #90cdf4; border-color: rgba(99,179,237,.4); }

/* Reorder arrows */
html[data-theme="dark"] .cp-reorder-btn { background: #1f2733; border-color: #2d3748; color: #718096; }
html[data-theme="dark"] .cp-reorder-btn:hover { background: #2d3748; color: #cbd5e0; }

/* Note popup is already dark, but ensure consistency on the trigger button */
html[data-theme="dark"] .cp-note-btn { color: #718096; }
html[data-theme="dark"] .cp-note-btn:hover { color: #cbd5e0; }

/* Award park abbreviation */
html[data-theme="dark"] .cp-award-park { color: #718096; }

/* Buttons */
html[data-theme="dark"] .cp-btn-skip   { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-btn-skip:hover { background: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-btn-grant  { background: #276749; color: #fff; }
html[data-theme="dark"] .cp-btn-grant:hover { background: #22543d; }

/* Empty state */
html[data-theme="dark"] .cp-award-empty { color: #4a5568; }

/* .cp-rank-pill-selected dark rule lives in the shared court-planner.css. */

/* Recommendation modal */
html[data-theme="dark"] .cp-rm-search { background: #1f2733; border-color: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-rm-search::placeholder { color: #4a5568; }
html[data-theme="dark"] .cp-rm-search-wrap i { color: #4a5568; }
html[data-theme="dark"] .cp-rm-meta { color: #a0aec0; }
html[data-theme="dark"] .cp-rm-meta strong { color: #90cdf4; }
html[data-theme="dark"] .cp-rm-list { background: #161b22; border-color: #2d3748; }
html[data-theme="dark"] .cp-rm-row { border-bottom-color: #1f2733; }
html[data-theme="dark"] .cp-rm-row:hover:not(.already) { background: #1f2733; }
html[data-theme="dark"] .cp-rm-row.selected { background: rgba(66,153,225,.15); }
html[data-theme="dark"] .cp-rm-row.selected::before { background: #4299e1; }
html[data-theme="dark"] .cp-rm-row.already { background: #161b22; opacity: .55; }
html[data-theme="dark"] .cp-rm-persona { color: #e2e8f0; }
html[data-theme="dark"] .cp-rm-park    { color: #718096; }
html[data-theme="dark"] .cp-rm-award   { color: #cbd5e0; }
html[data-theme="dark"] .cp-rm-reason  { color: #a0aec0; }
html[data-theme="dark"] .cp-rm-date    { color: #718096; }
html[data-theme="dark"] .cp-rm-sep     { color: #4a5568; }
html[data-theme="dark"] .cp-rm-rank    { background: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-rm-in-plan { background: rgba(214,158,46,.18); color: #f6e05e; border-color: rgba(214,158,46,.4); }
html[data-theme="dark"] .cp-rm-empty   { color: #4a5568; }
html[data-theme="dark"] .cp-rm-sort-label { color: #a0aec0; }
html[data-theme="dark"] .cp-rm-sort-btn { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-rm-sort-btn:hover { background: #2d3748; }
html[data-theme="dark"] .cp-rm-sort-btn.active { background: #2b6cb0; border-color: #2b6cb0; color: #fff; }
html[data-theme="dark"] .cp-rm-view-btn { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-rm-view-btn:hover { background: #2d3748; }
html[data-theme="dark"] .cp-rm-view-btn.active { background: #2b6cb0; border-color: #2b6cb0; color: #fff; }
html[data-theme="dark"] .cp-rkf-btn.is-active { background: #63b3ed; border-color: #63b3ed; color: #10161d; }
html[data-theme="dark"] .cp-age-green   { background: rgba(72,187,120,.18); color: #9ae6b4; }
html[data-theme="dark"] .cp-age-yellow  { background: rgba(214,158,46,.18); color: #f6e05e; }
html[data-theme="dark"] .cp-age-orange  { background: rgba(237,137,54,.18); color: #fbd38d; }
html[data-theme="dark"] .cp-age-red     { background: rgba(229,62,62,.16);  color: #fc8181; }
html[data-theme="dark"] .cp-rm-seconds  { color: #9ae6b4; }
html[data-theme="dark"] .cp-rm-onother  { background: rgba(159,122,234,.16); border-color: rgba(159,122,234,.4); color: #d6bcfa; }
html[data-theme="dark"] .cp-rm-qualified { background: rgba(72,187,120,.16); border-color: rgba(72,187,120,.4); color: #9ae6b4; }
html[data-theme="dark"] .cp-rm-snooze-chip { background: rgba(160,174,192,.12); border-color: rgba(160,174,192,.3); color: #cbd5e0; }

/* Expand area inner controls */
html[data-theme="dark"] .cp-expand-label { color: #a0aec0; }
html[data-theme="dark"] .cp-expand-val   { color: #e2e8f0; }
html[data-theme="dark"] .cp-notes-area   { background: #1f2733; border-color: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-notes-area::placeholder { color: #4a5568; }
html[data-theme="dark"] #theme_container .cp-pubcomment-wrap .cp-notes-area { border-color: rgba(72, 187, 120, .6); }
html[data-theme="dark"] #theme_container .cp-notes-area.cp-notes-internal { border-color: rgba(236, 201, 75, .55); }
html[data-theme="dark"] .cp-rec-hint { color: #a0aec0; }
html[data-theme="dark"] .cp-rec-hint-btn { color: #63b3ed; }
html[data-theme="dark"] .cp-pc-cleared { background: rgba(214,158,46,.12); border-color: rgba(214,158,46,.4); color: #f6e05e; }
html[data-theme="dark"] .cp-pc-monarchy { background: rgba(196,181,253,.10); border-color: rgba(196,181,253,.4); color: #d6bcfa; }
html[data-theme="dark"] .cp-pc-monarchy i { color: #c4b5fd; }
html[data-theme="dark"] .cp-pc-monarchy-reason { color: #cbd5e0; }
html[data-theme="dark"] .cp-pc-cleared i { color: #f6e05e; }
html[data-theme="dark"] .cp-artisan-row { color: #cbd5e0; }
html[data-theme="dark"] .cp-maker-ac    { background: #1f2733 !important; border-color: #2d3748 !important; color: #e2e8f0 !important; }
html[data-theme="dark"] .cp-maker-ac::placeholder { color: #4a5568; }



/* Error inline */
html[data-theme="dark"] .cp-h2-icon { color: #a0aec0; }
html[data-theme="dark"] .cp-count   { color: #718096; }
html[data-theme="dark"] .cp-btn-danger-inline { background: rgba(229,62,62,.12) !important; border-color: rgba(229,62,62,.4) !important; color: #fc8181 !important; }

/* ============================================================
   STAGE / FINALIZE — Court Planner v3 (spec §6)
   ============================================================ */



/* Prev-court skipped banner (spec §6.5) */
.cp-prev-banner { display: none; align-items: center; gap: 12px; background: #ebf8ff; border: 1px solid #90cdf4; color: #2c5282; border-radius: 8px; padding: 11px 16px; margin-bottom: 14px; font-size: 13px; }
.cp-prev-banner.show { display: flex; }
.cp-prev-banner i.cp-pb-icon { font-size: 18px; color: #2b6cb0; flex-shrink: 0; }
.cp-prev-banner .cp-pb-text { flex: 1; min-width: 0; line-height: 1.45; }
.cp-prev-banner .cp-pb-btn { background: #2c5282; color: #fff; border: none; padding: 7px 14px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; }
.cp-prev-banner .cp-pb-btn:hover { background: #2a4a7f; }
.cp-prev-banner .cp-pb-dismiss { background: none; border: none; color: #90cdf4; cursor: pointer; font-size: 16px; padding: 2px 4px; flex-shrink: 0; }
.cp-prev-banner .cp-pb-dismiss:hover { color: #2b6cb0; }
html[data-theme="dark"] .cp-prev-banner { background: rgba(99,179,237,.12); border-color: rgba(99,179,237,.4); color: #90cdf4; }
html[data-theme="dark"] .cp-prev-banner i.cp-pb-icon { color: #90cdf4; }
html[data-theme="dark"] .cp-prev-banner .cp-pb-dismiss { color: #4a5568; }
html[data-theme="dark"] .cp-prev-banner .cp-pb-dismiss:hover { color: #90cdf4; }

/* Undo control on staged rows (spec §6.3) */
.cp-btn-undo { background: #fffbeb; color: #b7791f; border: 1px solid #f6e05e; padding: 3px 10px; border-radius: 5px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: background .1s; }
.cp-btn-undo:hover { background: #fef5d7; }
html[data-theme="dark"] .cp-btn-undo { background: rgba(214,158,46,.14); border-color: rgba(214,158,46,.4); color: #f6e05e; }
html[data-theme="dark"] .cp-btn-undo:hover { background: rgba(214,158,46,.24); }

/* Staged rows keep full opacity (active), but tint the badge in dark mode */
html[data-theme="dark"] .cp-award-row.cp-staged .cp-aw-badge { background: rgba(214,158,46,.18) !important; color: #f6e05e !important; box-shadow: inset 0 0 0 1px rgba(214,158,46,.35); }

/* Bulk "Record grants" button (plan mode) */
.cp-btn-record { background: #b7791f; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
.cp-btn-record:hover { background: #975a16; }

/* Drag handle for reorder (spec §6.2) */
.cp-award-drag { color: #cbd5e0; cursor: grab; font-size: 12px; display: flex; align-items: center; justify-content: center; touch-action: none; user-select: none; padding: 2px; }
.cp-award-drag:hover { color: #718096; }
.cp-award-drag:active { cursor: grabbing; }
.cp-list-published .cp-award-drag { display: none; }
.cp-cell-order { flex-direction: column; gap: 2px; }
.cp-award-row.cp-cp-dragging { opacity: .5; background: #ebf8ff !important; }
.cp-award-drop-line { height: 0; border-top: 2px solid #2c5282; margin: -1px 0; }
html[data-theme="dark"] .cp-award-drag { color: #4a5568; }
html[data-theme="dark"] .cp-award-drag:hover { color: #a0aec0; }
html[data-theme="dark"] .cp-award-row.cp-cp-dragging { background: #1f2733 !important; }
html[data-theme="dark"] .cp-award-drop-line { border-top-color: #63b3ed; }

/* Grant modal — giver pills + fields */
.cp-grant-ro { background: #f7fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 9px 12px; font-size: 14px; color: #2d3748; }
.cp-grant-ro .cp-grant-ro-award { color: #4a5568; font-size: 13px; margin-top: 2px; }
/* .cp-giver-pills/.cp-giver-pill (light+dark) live in the shared court-planner.css —
   Task 8 moved them there so Court_record.tpl's giver popover reuses the same rule. */
html[data-theme="dark"] .cp-grant-ro { background: #1f2733; border-color: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-grant-ro .cp-grant-ro-award { color: #a0aec0; }




/* ============================================================
   PHASE 3b — presentation: mobile, tap targets, a11y, un-skip
   ============================================================ */

/* QW#7: inline Un-skip on cancelled/skipped rows (mirrors the staged Undo) */
.cp-btn-unskip { background: #edf2f7; color: #4a5568; border: 1px solid #cbd5e0; padding: 3px 8px; border-radius: 5px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: background .1s; }
.cp-btn-unskip:hover { background: #e2e8f0; color: #2d3748; }
html[data-theme="dark"] .cp-btn-unskip { background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-btn-unskip:hover { background: #2d3748; color: #e2e8f0; }


/* Published-mode "+ Add award" toolbar (QW#6) — compact/inline */
#cp-published-add-tools { align-items: center; }
#cp-published-add-tools .cp-btn-sm { padding: 4px 10px; font-size: 12px; }

/* Presence + honest sync chip (S5) */
.cp-sb-presence { color: #4a5568; font-weight: 600; }
.cp-sb-sync { color: #718096; font-weight: 600; }
.cp-sb-sync[data-state="synced"]       { color: #276749; }
.cp-sb-sync[data-state="reconnecting"] { color: #c05621; }
html[data-theme="dark"] .cp-sb-presence { color: #cbd5e0; }
html[data-theme="dark"] .cp-sb-sync { color: #a0aec0; }
html[data-theme="dark"] .cp-sb-sync[data-state="synced"]       { color: #9ae6b4; }
html[data-theme="dark"] .cp-sb-sync[data-state="reconnecting"] { color: #fbd38d; }

/* QW#8 contrast — retire #a0aec0-on-white for load-bearing small text (row #, rank,
   dates) → ≥ #6b7280; darken muted park/body text → ≥ #5a6472. Dark equivalents kept legible. */
/* :not(.ladder-rank) — a rank is rendered two different ways. Plain text on the
   card background, which is what this contrast fix is for, and the coloured
   ladder pill (class="ladder-rank cp-award-rank"), which carries its own
   saturated background and white text from rank-pill.css. Both selectors are
   (0,2,0), and this inline <style> loads AFTER that stylesheet, so the tie went
   to grey-on-blue and the pill became unreadable in light mode. Dark mode looked
   fine only because its override is (0,3,0) and happened to pick a light colour. */
.cp-cell-num,
.cp-cell-award .cp-award-rank:not(.ladder-rank),
.cp-award-rank:not(.ladder-rank),
.cp-rm-date,
.cp-script-num { color: #6b7280; }
.cp-award-park,
.cp-cell-recipient .cp-award-park,
.cp-rm-park,
.cp-script-park { color: #5a6472; }
html[data-theme="dark"] .cp-cell-num,
html[data-theme="dark"] .cp-cell-award .cp-award-rank:not(.ladder-rank),
html[data-theme="dark"] .cp-award-rank:not(.ladder-rank),
html[data-theme="dark"] .cp-rm-date,
html[data-theme="dark"] .cp-script-num,
html[data-theme="dark"] .cp-award-park,
html[data-theme="dark"] .cp-cell-recipient .cp-award-park,
html[data-theme="dark"] .cp-rm-park,
html[data-theme="dark"] .cp-script-park { color: #97a3b4; }




/* ---- Court notes: non-award line items on the running order ----
   A note shares the list with the award rows but none of their columns, so it gets
   its own narrow grid: the same order + # tracks as .cp-row-grid (so the arrows and
   the note mark line up with the award rows above and below), then the text, then
   its two actions. */
.cp-cn-row { border-bottom: 1px solid #edf2f7; background: #f7fafc; }
.cp-cn-row:last-child { border-bottom: none; }
.cp-cn-main {
    /* The award rows' tracks (.cp-row-grid), so the Note badge sits in the Type column:
       the title spans Recipient + Award, the actions sit at the far end. */
    display: grid; grid-template-columns: 28px 32px minmax(110px, 1.3fr) minmax(160px, 1.6fr) 78px 50px 156px 96px 22px;
    align-items: center; column-gap: 8px;
    padding: var(--cp-row-py, 6px) var(--cp-row-px, 12px);
    font-size: var(--cp-row-font, 13px);
}
.cp-cn-row .cp-cell-order::before { content: ''; position: absolute; left: -12px; top: 0; bottom: 0; width: 3px; background: #a0aec0; }
.cp-cn-main .cp-reorder-btns { gap: 0; }
.cp-cn-main .cp-reorder-btn { width: 18px; height: 13px; font-size: 8px; }
.cp-cn-row .cp-cn-mark { color: #a0aec0; font-size: 12px; text-align: right; padding-right: 2px; }
.cp-cn-body { min-width: 0; padding: 2px 0; grid-column: 3 / 5; }
.cp-cn-type { grid-column: 5; }
.cp-cn-main .cp-cn-actions { grid-column: 6 / -1; justify-content: flex-end; }
.cp-list-published .cp-cn-main { grid-template-columns: 28px 32px minmax(110px, 1.3fr) minmax(160px, 1.6fr) 78px 50px 156px 178px 22px; }
.cp-cn-title { font-weight: 700; color: #2d3748; overflow-wrap: anywhere; }
.cp-cn-people { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin-top: 4px; font-size: 12px; color: #718096; }
.cp-cn-person { display: inline-flex; align-items: center; gap: 4px; background: #edf2f7; color: #2d3748; border-radius: 10px; padding: 1px 8px; font-weight: 600; }
.cp-cn-person-park { color: #718096; font-weight: 400; font-size: 11px; }
/* The note dialog's people field: pills and the search box together in one input-looking box. */
.cp-cn-people-box { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; padding: 4px 6px; border: 1px solid #cbd5e0; border-radius: 5px; background: #fff; cursor: text; min-height: 36px; box-sizing: border-box; }
.cp-cn-people-box:focus-within { border-color: #3182ce; box-shadow: 0 0 0 2px rgba(49,130,206,.2); }
.cp-cn-pills { display: contents; }
.cp-cn-pill { display: inline-flex; align-items: center; gap: 2px; background: #ebf4ff; color: #2c5282; border: 1px solid #bee3f8; border-radius: 12px; padding: 1px 4px 1px 9px; font-size: 12px; font-weight: 600; }
.cp-cn-pill-x { background: none; border: none; color: inherit; cursor: pointer; font-size: 15px; line-height: 1; padding: 0 3px; border-radius: 50%; min-width: 20px; min-height: 20px; }
.cp-cn-pill-x:hover, .cp-cn-pill-x:focus-visible { background: rgba(44,82,130,.15); }
.cp-cn-person-wrap { flex: 1 1 140px; min-width: 140px; }
.cp-cn-people-box input#cp-cn-person { border: none; outline: none; box-shadow: none; width: 100%; padding: 4px 2px; background: transparent; }
.cp-optional { font-weight: 400; color: #a0aec0; }
html[data-theme="dark"] .cp-cn-people { color: #a0aec0; }
html[data-theme="dark"] .cp-cn-person { background: #2d3748; color: #e2e8f0; }
html[data-theme="dark"] .cp-cn-person-park { color: #a0aec0; }
html[data-theme="dark"] .cp-cn-people-box { background: #1a202c; border-color: #4a5568; }
html[data-theme="dark"] .cp-cn-pill-x:hover, html[data-theme="dark"] .cp-cn-pill-x:focus-visible { background: rgba(190,227,248,.2); }
html[data-theme="dark"] .cp-cn-pill { background: rgba(66,153,225,.18); color: #bee3f8; border-color: rgba(66,153,225,.4); }
html[data-theme="dark"] .cp-cn-people-box input#cp-cn-person { color: #e2e8f0; background: transparent; border: none; box-shadow: none; }
.cp-cn-details { margin-top: 2px; font-size: 12px; line-height: 1.45; color: #4a5568; white-space: pre-line; overflow-wrap: anywhere; }
.cp-cn-actions { display: flex; align-items: center; gap: 2px; }
.cp-cn-act { background: none; border: none; border-radius: 4px; width: 26px; height: 26px; color: #a0aec0; font-size: 12px; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0; }
.cp-cn-act:hover { background: #edf2f7; color: #4a5568; }
.cp-cn-act-danger:hover { color: #c53030; }
.cp-cn-row.cp-cp-dragging { opacity: .5; background: #ebf8ff !important; }
#cp-cn-details { resize: vertical; }
/* Three actions in a 420px modal: let them wrap rather than squeeze. */
.cp-cn-footer { flex-wrap: wrap; }
html[data-theme="dark"] .cp-cn-row { background: #1a2030; border-color: #1f2733; }
html[data-theme="dark"] .cp-cn-row .cp-cell-order::before { background: #4a5568; }
html[data-theme="dark"] .cp-cn-row .cp-cn-mark { color: #718096; }
html[data-theme="dark"] .cp-cn-title { color: #e2e8f0; }
html[data-theme="dark"] .cp-cn-details { color: #a0aec0; }
html[data-theme="dark"] .cp-cn-act { color: #718096; }
html[data-theme="dark"] .cp-cn-act:hover { background: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-cn-act-danger:hover { color: #fc8181; }
html[data-theme="dark"] .cp-cn-row.cp-cp-dragging { background: #1f2733 !important; }
/* Order of Court sheet: a note prints in place, unnumbered and without a tick box. */
.cp-script-note-title { font-weight: 700; }
.cp-script-note .cp-script-cite-text { white-space: pre-line; }
html[data-theme="dark"] .cp-script-note-title { color: #e2e8f0; }
@media print {
    body.cp-script-open .cp-script-note-title { color: #000; }
}
@media (max-width: 600px) {
    .cp-cn-main, .cp-list-published .cp-cn-main { grid-template-columns: auto auto minmax(0, 1fr); align-items: start; gap: 6px 8px; padding: 12px 14px; }
    .cp-cn-body { grid-column: auto; }
    .cp-cn-type { display: none; }   /* the sticky-note mark already says it on a phone */
    /* The stacked award card reorders its cells with `order`, which applies to grid
       items too — unset here or the arrows drop below the note's text. */
    .cp-cn-main .cp-cell-order { order: 0; }
    .cp-cn-row .cp-cn-mark { padding-top: 3px; }
    .cp-cn-title { font-size: 15px; }
    .cp-cn-details { font-size: 14px; }
    .cp-cn-main .cp-cn-actions { grid-column: 1 / -1; justify-content: flex-end; gap: 8px; }
    .cp-cn-act { width: 44px; height: 44px; font-size: 15px; }
    .cp-cn-main .cp-reorder-btns { gap: 8px; }
    .cp-cn-main .cp-reorder-btn { width: 44px; height: 36px; font-size: 13px; }
    /* The shared footer stacks column-reverse so a trailing primary lands on top.
       This footer is authored primary-first, so it stacks in source order. */
    .cp-cn-footer { flex-direction: column; }
}

/* QW#1 / S3 — mobile stacked-card award list (also the run-mode touch layout).
   House breakpoint (600px); the module's only other breakpoint is 768px above. */
@media (max-width: 600px) {
    /* Column header makes no sense stacked */
    #cp-list-header { display: none !important; }
    /* Collapse the fixed-px grid into a flowing card */
    .cp-award-row-main.cp-row-grid { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; padding: 12px 14px; }
    .cp-cell { min-width: 0; }
    .cp-cell-num       { order: 1; flex: 0 0 auto; }
    .cp-cell-order     { order: 2; flex: 0 0 auto; }
    .cp-cell-recipient { order: 3; flex: 1 1 auto; font-size: 15px; flex-direction: row; align-items: baseline; }
    .cp-cell-chevron   { order: 4; flex: 0 0 auto; margin-left: auto; }
    .cp-cell-awardcol  { order: 5; flex: 1 1 100%; }
    .cp-cell-award     { font-size: 14px; }
    .cp-cell-type      { order: 6; flex: 0 0 auto; }
    .cp-cell-type > *  { width: auto; }
    .cp-cell-flags     { order: 7; flex: 0 0 auto; }
    /* Scroll/regalia chips get their own full-width row, side by side, each a roomy
       tap target. */
    .cp-cell-tracking  { order: 8; flex: 1 1 100%; flex-direction: row; flex-wrap: wrap; align-items: stretch; gap: 8px; }
    /* Status + actions span the full card width, stacked */
    .cp-cell-status    { order: 10; flex: 1 1 100%; flex-direction: column; align-items: stretch; gap: 8px; }
    .cp-cell-status .cp-aw-badge   { align-self: flex-start; }
    .cp-cell-status .cp-grant-static { align-self: flex-start; }
    .cp-cell-status .cp-grant-actions { display: flex; width: 100%; gap: 8px; justify-content: stretch; }
    .cp-cell-status .cp-grant-actions > button { flex: 1 1 auto; justify-content: center; min-height: 44px; font-size: 14px; padding: 10px 12px; }
    /* Reachable, roomy chips + reorder on the phone. Both were losing to the
       .cp-density-* rules, which are more specific — so drive the density TOKENS, and
       match .cp-density-cozy .cp-row-grid .cp-reorder-btn (0,3,0) for the arrows. */
    .cp-page .cp-award-list { --cp-chip-font: 12px; --cp-chip-py: 0px; }
    .cp-page .cp-row-grid .cp-reorder-btns { gap: 8px; }
    .cp-page .cp-row-grid .cp-reorder-btn { width: 44px; height: 36px; font-size: 13px; min-height: 36px; }
    /* Side by side when both labels fit whole (max-content); on a narrower phone
       they wrap to one full-width chip per line rather than ellipsising. */
    .cp-page .cp-cell-awardcol button.cp-grantor-pill { min-height: 44px; padding: 0 16px; font-size: 13px; }
    .cp-page .cp-cell-tracking button.cp-chip {
        flex: 1 1 0; min-width: max-content; justify-content: center; gap: 6px;
        min-height: 44px; padding: 0 10px; border-radius: 22px;
    }
    /* Compact the toolbar so it doesn't wrap awkwardly */
    .cp-list-toolbar { gap: 6px; }
    /* The print button takes its own full-width row, a real tap target. */
    .cp-list-toolbar .cp-scrollery-btn { order: 10; flex: 1 1 100%; justify-content: center; min-height: 44px; font-size: 13px; }
    /* Post-print bar: the two answers stack full width under the sentence. */
    .cp-print-bar-actions { flex: 1 1 100%; flex-direction: column; }
    .cp-print-bar-actions > button { justify-content: center; min-height: 44px; font-size: 14px; }
    .cp-print-bar-close { min-width: 44px; min-height: 44px; }


    /* --- Expanded award row: the fixed 2-column grid put Pass to Local
       off-screen. One column, and children must be shrinkable. --- */
    .cp-expand-grid { grid-template-columns: 1fr; }
    .cp-expand-grid > * { min-width: 0; }
    .cp-expand-actions { gap: 12px 24px; }
    .cp-expand-actions button { min-height: 44px; }
    /* Push destructive Remove away from Save (mis-tap deletes an award) */
    .cp-expand-actions .cp-btn-danger-inline { margin-left: auto; }

    /* --- Run-mode sticky bar: progress + presence + sync always on screen --- */
    #cp-mobile-runbar { display: flex; position: fixed; left: 0; right: 0; bottom: 0; z-index: 900;
                        align-items: center; gap: 8px; height: 40px; padding: 0 12px; box-sizing: border-box;
                        background: #1a2744; color: rgba(255,255,255,.85); font-size: 12px; line-height: 1;
                        white-space: nowrap; overflow: hidden; box-shadow: 0 -2px 8px rgba(0,0,0,.25); }
    #cp-mobile-runbar .cp-mrb-name { font-weight: 700; color: #fff; overflow: hidden; text-overflow: ellipsis; flex: 0 1 auto; }
    #cp-mobile-runbar .cp-mrb-progress { flex: 0 0 auto; margin-left: auto; }
    #cp-mobile-runbar .cp-mrb-presence,
    #cp-mobile-runbar .cp-mrb-sync { flex: 0 0 auto; color: rgba(255,255,255,.6); }
    #cp-mobile-runbar .cp-mrb-sync[data-state="reconnecting"] { color: #f6ad55; }
    /* Don't let the fixed bar cover the last award row / page footer */
    body:has(#cp-mobile-runbar) { padding-bottom: 48px; }


    /* --- Recommendation rows: .cp-rm-head was nowrap + overflow:hidden with a fixed-width
       tail, so the award name, rank, date and the colour-coded age badge were destroyed off
       the right edge. Stack the meta instead; the bullets become noise once wrapped. --- */
    .cp-rm-head { flex-wrap: wrap; overflow: visible; white-space: normal; row-gap: 3px; align-items: center; }
    .cp-rm-sep { display: none; }
    .cp-rm-persona { flex: 0 1 auto; max-width: 100%; white-space: normal; overflow: visible; text-overflow: clip; font-size: 14px; }
    .cp-rm-award { flex: 1 1 100%; min-width: 0; white-space: normal; overflow: visible; text-overflow: clip; font-size: 13px; }
    .cp-rm-rank, .cp-rm-date, .cp-rm-age-badge { flex-shrink: 1; }

    /* --- Court Script: Close painted over half the Citation toggle on the same row. Put
       each control group on its own centred row so a mis-tap can't dismiss the herald's
       script mid-ceremony, and keep Print away from Close. --- */
    .cp-script-controls { flex-wrap: wrap; row-gap: 8px; justify-content: center; }
    /* Segmented control: it is bordered + overflow:hidden, so centring the buttons would
       leave empty gaps inside the pill. Let the buttons fill it instead. */
    .cp-script-density { display: flex; flex: 1 1 100%; }
    .cp-script-density button { flex: 1 1 auto; }
    /* The sheet picker has four buttons: wrap it and lay them out 2x2 so none clips. */
    .cp-script-sheetpick { flex: 1 1 100%; flex-wrap: wrap; justify-content: center; min-width: 0; }
    .cp-script-sheetpick-label { flex: 1 1 100%; text-align: center; }
    .cp-script-sheetpick .cp-script-density { display: grid; grid-template-columns: 1fr 1fr; }
    .cp-script-sheetpick .cp-script-density button { min-height: 44px; }
    .cp-script-sheetpick .cp-script-density button + button { border-left: 0; }
    .cp-script-sheetpick .cp-script-density button:nth-child(even) { border-left: 1px solid #cbd5e0; }
    .cp-script-sheetpick .cp-script-density button:nth-child(n+3) { border-top: 1px solid #cbd5e0; }
    html[data-theme="dark"] .cp-script-sheetpick .cp-script-density button { border-color: #2d3748; }
    .cp-script-actions { flex: 1 1 100%; justify-content: center; gap: 20px; }
    /* Stack each entry — the 4-column table squeezed the award to ~54px and broke the
       name over five lines. This is the one genuinely on-stage surface: reading scale. */
    .cp-script-compact tr { display: block; padding: 10px 0; border-bottom: 1px solid #eee; }
    .cp-script-compact td { display: block; width: auto; padding: 0; border-bottom: none; }
    .cp-script-compact .cp-script-num   { display: inline-block; width: auto; font-size: 14px; margin-right: 8px; vertical-align: middle; }
    .cp-script-compact .cp-script-check { display: inline-block; width: auto; font-size: 26px; line-height: 1; margin-right: 8px; vertical-align: middle; }
    .cp-script-compact .cp-script-recip { display: inline; white-space: normal; width: auto; font-size: 18px; line-height: 1.45; }
    .cp-script-compact .cp-script-award { font-size: 16px; line-height: 1.45; margin-top: 3px; }
    html[data-theme="dark"] .cp-script-compact tr { border-color: #2d3748; }
}

html[data-theme="dark"] #cp-mobile-runbar { background: #11182a; color: #cbd5e0; box-shadow: 0 -2px 8px rgba(0,0,0,.5); }
html[data-theme="dark"] #cp-mobile-runbar .cp-mrb-name { color: #e2e8f0; }

/* ============================================================
   VIEW TABS — Order of Court | Resource Planning
   ============================================================ */
.cp-view-tabs { display: flex; align-items: flex-end; gap: 2px; min-width: 0; }
/* A real <button>: restate the box so orkui's element-level button rules can't reshape it. */
button.cp-view-tab {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; margin: 0; min-height: 0;
    padding: 6px 12px 7px; border: none; border-radius: 6px 6px 0 0;
    background: none; box-shadow: inset 0 -2px 0 transparent;
    color: #718096; font-family: inherit; font-size: 15px; font-weight: 700;
    line-height: 1.3; letter-spacing: 0; text-transform: none; white-space: nowrap; cursor: pointer;
    transition: color .12s, background .12s, box-shadow .12s;
}
button.cp-view-tab:hover { color: #2d3748; background: #f7fafc; }
button.cp-view-tab[aria-selected="true"] { color: #2d3748; box-shadow: inset 0 -2px 0 #2c5282; }
button.cp-view-tab .cp-count { margin-left: 5px; }
button.cp-view-tab[aria-selected="false"] .cp-h2-icon { color: #a0aec0; }
/* The Order's header actions (adds, Court Script) belong to the Order tab only. They
   carry an inline display:flex, so the hide needs !important to win. */
.cp-main-content[data-cp-view="resources"] .cp-section-header .cp-header-actions,
.cp-main-content[data-cp-view="resources"] .cp-section-header #cp-script-btn { display: none !important; }
.cp-view-panel[hidden] { display: none !important; }
html[data-theme="dark"] button.cp-view-tab { color: #a0aec0; }
html[data-theme="dark"] button.cp-view-tab:hover { color: #e2e8f0; background: #1f2733; }
html[data-theme="dark"] button.cp-view-tab[aria-selected="true"] { color: #e2e8f0; box-shadow: inset 0 -2px 0 #63b3ed; }
html[data-theme="dark"] button.cp-view-tab[aria-selected="false"] .cp-h2-icon { color: #718096; }

/* ============================================================
   RESOURCE PLANNING — status bars, filters and the grid
   One row per award line, in running order. A CSS grid in the list's own language
   (not DataTables: it is a form-control grid). Each row is its own grid on one
   shared column template, so the columns line up; the template narrows in two
   steps (two-line rows below 1280px, cards at phone width).
   ============================================================ */
.cp-rp { margin-bottom: 20px; }
/* The status bars: one row per type, a label and a full-width bar. Each block is one
   status (a button that filters the grid); each slice inside it is one line. The gaps
   between slices (1px) and blocks (2px) are transparent, so they are the card's own
   surface, never a stroke. Block colour is the group's -mark token; Not Needed is a
   paler hatch, last. The active block gets a dark outline. */
.cp-rp-bars {
    --cp-rp-bar-h: 18px;
    --cp-rp-sel: #1a202c;
    display: flex; flex-direction: column; gap: 7px;
    background: #f7fafc; border: 1px solid #e2e8f0; border-radius: 8px;
    padding: 11px 14px 10px; margin-bottom: 10px; font-size: 13px; color: #4a5568;
}
.cp-rp-bar-row { display: flex; align-items: center; gap: 10px; min-width: 0; }
.cp-rp-bar-label {
    flex: 0 0 auto; min-width: 96px; display: flex; align-items: baseline; gap: 5px; white-space: nowrap;
    font-size: 11px; font-weight: 700; color: #4a5568; text-transform: uppercase; letter-spacing: .06em;
}
.cp-rp-bar-label i { color: #718096; width: 13px; text-align: center; }
.cp-rp-bar-label b { font-size: 12px; color: #2d3748; letter-spacing: 0; font-variant-numeric: tabular-nums; }
.cp-rp-bar { flex: 1 1 auto; min-width: 0; display: flex; gap: 2px; height: var(--cp-rp-bar-h); }
.cp-rp-bar-empty {
    align-items: center; justify-content: center; border-radius: 3px;
    background: #edf2f7; color: #718096; font-size: 11px; font-weight: 600;
}
button.cp-rp-blk {
    -webkit-appearance: none; appearance: none;
    position: relative; display: flex; gap: 1px; flex: 1 1 0; min-width: 4px; height: 100%; min-height: 0;
    margin: 0; padding: 0; border: 0; border-radius: 0; background: none; box-shadow: none;
    overflow: hidden; cursor: pointer;
}
/* Dense bars (many lines): slices touch inside a block; the 2px block gaps stay. */
.cp-rp-bar-dense button.cp-rp-blk { gap: 0; }
.cp-rp-slice { flex: 1 1 0; min-width: 0; height: 100%; background: var(--cp-trk-pending-mark); }
.cp-rp-bar .cp-rp-blk:first-child .cp-rp-slice:first-child { border-radius: 3px 0 0 3px; }
.cp-rp-bar .cp-rp-blk:last-child .cp-rp-slice:last-child   { border-radius: 0 3px 3px 0; }
.cp-rp-bar .cp-rp-blk:only-child .cp-rp-slice:only-child   { border-radius: 3px; }
.cp-rp-blk[data-group="print"] .cp-rp-slice,      [data-group="print"] > .cp-rp-swatch      { background: var(--cp-trk-print-mark); }
.cp-rp-blk[data-group="assigned"] .cp-rp-slice,   [data-group="assigned"] > .cp-rp-swatch   { background: var(--cp-trk-assigned-mark); }
.cp-rp-blk[data-group="inprogress"] .cp-rp-slice, [data-group="inprogress"] > .cp-rp-swatch { background: var(--cp-trk-inprogress-mark); }
.cp-rp-blk[data-group="done"] .cp-rp-slice,       [data-group="done"] > .cp-rp-swatch       { background: var(--cp-trk-done-mark); }
.cp-rp-blk[data-group="notneeded"] .cp-rp-slice,  [data-group="notneeded"] > .cp-rp-swatch  { background: var(--cp-trk-notneeded-bar); }
.cp-rp-blk:hover .cp-rp-slice { filter: brightness(1.08) saturate(1.05); }
button.cp-rp-blk.active { z-index: 1; box-shadow: 0 0 0 2px var(--cp-rp-sel); }
button.cp-rp-blk:focus-visible { z-index: 2; outline: 2px solid #3182ce; outline-offset: 3px; }

/* Legend: swatch + label + "scrolls · regalia" counts in text ink (identity is the
   swatch beside it), then the artisan callout, which is a filter. */
.cp-rp-legend { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 14px; padding-top: 2px; font-size: 12px; }
.cp-rp-leg-key { font-size: 10px; font-weight: 700; color: #718096; text-transform: uppercase; letter-spacing: .06em; }
.cp-rp-leg-item { display: inline-flex; align-items: center; gap: 5px; color: #4a5568; white-space: nowrap; }
.cp-rp-leg-item b { color: #2d3748; font-variant-numeric: tabular-nums; }
.cp-rp-swatch { flex-shrink: 0; width: 10px; height: 10px; border-radius: 2px; background: var(--cp-trk-pending-mark); }
button.cp-rp-need-btn {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; gap: 5px; margin: 0 0 0 auto; min-height: 0;
    padding: 3px 10px; border: 1px solid #fbd38d; border-radius: 14px;
    background: #fffaf0; color: #9c4221; box-shadow: none;
    font: inherit; font-size: 12px; font-weight: 600; line-height: 1.3; cursor: pointer; white-space: nowrap;
}
button.cp-rp-need-btn:hover { border-color: #c05621; }
button.cp-rp-need-btn.active { background: #c05621; border-color: #c05621; color: #fff; }
button.cp-rp-need-btn:focus-visible, button.cp-rp-fchip:focus-visible { outline: 2px solid #3182ce; outline-offset: 2px; }
.cp-rp-need-ok { margin-left: auto; display: inline-flex; align-items: center; gap: 5px; color: #4a5568; }
.cp-rp-need-ok i { color: #2f855a; }
.cp-rp-sum-note { font-size: 11px; color: #718096; }
/* Windows High Contrast would flatten every fill to the system background: keep the
   bars' and swatches' own colours (the labels, legend and aria carry them too). */
@media (forced-colors: active) {
    .cp-rp-slice, button.cp-rp-blk, .cp-rp-swatch, .cp-rp-bar-empty { forced-color-adjust: none; }
}
/* Visually hidden, still read aloud (the legend's spoken counts). */
.cp-rp-sr { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
/* Shown while the heartbeat waits on an Order line's open expand panel. */
.cp-rp-paused { margin: 0 0 8px; font-size: 12px; color: #718096; }
.cp-rp-paused[hidden] { display: none; }
.cp-rp-paused i { margin-right: 4px; color: #a0aec0; }
/* The grid root takes programmatic focus (tabIndex -1) when a focused line leaves the
   filter; it should not draw a ring for a mouse user. */
#cp-rp-root:focus:not(:focus-visible) { outline: none; }

/* The filter buttons, then the active bar filter's chip (beside them; on a phone,
   above them — see the 600px block). */
.cp-rp-filterbar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 10px; }
.cp-rp-filters { display: flex; flex-wrap: wrap; gap: 6px; min-width: 0; }
button.cp-rp-filter {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; gap: 6px; margin: 0; min-height: 0;
    padding: 4px 6px 4px 11px; border: 1px solid #e2e8f0; border-radius: 14px;
    background: #fff; box-shadow: none; color: #4a5568;
    font-family: inherit; font-size: 12px; font-weight: 600; line-height: 1.3;
    letter-spacing: 0; text-transform: none; white-space: nowrap; cursor: pointer;
    transition: background .12s, color .12s, border-color .12s;
}
button.cp-rp-filter:hover { background: #f7fafc; border-color: #cbd5e0; }
button.cp-rp-filter.active,
button.cp-rp-filter.active:hover { background: #2c5282; border-color: #2c5282; color: #fff; }
.cp-rp-filter-n { min-width: 18px; padding: 0 6px; border-radius: 9px; background: #edf2f7; color: #4a5568; font-size: 11px; text-align: center; font-variant-numeric: tabular-nums; }
button.cp-rp-filter.active .cp-rp-filter-n { background: rgba(255,255,255,.22); color: #fff; }
/* The active bar filter, as a removable chip: "Regalia · In Progress ×". */
button.cp-rp-fchip {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; gap: 6px; margin: 0 0 0 4px; min-height: 0;
    padding: 4px 10px 4px 9px; border: 1px solid #2d3748; border-radius: 16px;
    background: #fff; color: #1a202c; box-shadow: none;
    font: inherit; font-size: 12px; font-weight: 600; line-height: 1.3; cursor: pointer; white-space: nowrap;
}
button.cp-rp-fchip i { font-size: 11px; color: #718096; }
button.cp-rp-fchip:hover { background: #edf2f7; }
button.cp-rp-fchip:hover i { color: #c53030; }

.cp-rp-grid {
    --cp-rp-cols: 30px minmax(0, 1fr) minmax(0, 1.1fr) 116px minmax(0, .9fr) minmax(0, 3fr);
    --cp-rp-areas: "num who award scroll smaker regalia";
    border: 1px solid #e2e8f0; border-radius: 8px; background: #fff;
}
.cp-rp-head, .cp-rp-row {
    display: grid; grid-template-columns: var(--cp-rp-cols); grid-template-areas: var(--cp-rp-areas);
    align-items: center; column-gap: 8px;
}
.cp-rp-num    { grid-area: num; }
.cp-rp-who    { grid-area: who; }
.cp-rp-award  { grid-area: award; }
.cp-rp-scroll { grid-area: scroll; }
.cp-rp-smaker { grid-area: smaker; }
.cp-rp-regalia { grid-area: regalia; }
.cp-rp-c { min-width: 0; }
/* Sticky under the fixed 48px top nav (#newmenu). No ancestor scrolls, so it pins to
   the viewport for the length of the grid. */
.cp-rp-head {
    position: sticky; top: 48px; z-index: 4;
    background: #f7fafc; border-bottom: 1px solid #e2e8f0; border-radius: 8px 8px 0 0;
    padding: 7px var(--cp-row-px, 12px);
    font-size: 10px; font-weight: 700; color: #718096; text-transform: uppercase; letter-spacing: .07em;
}
.cp-rp-head > div { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cp-rp-head .cp-rp-num { text-align: right; padding-right: 2px; }
.cp-rp-row {
    padding: var(--cp-row-py, 6px) var(--cp-row-px, 12px);
    font-size: var(--cp-row-font, 13px);
    background: #fff; border-bottom: 1px solid #edf2f7;
}
.cp-rp-row:nth-child(odd) { background: #fafbfc; }
.cp-rp-row:last-child { border-bottom: none; border-radius: 0 0 8px 8px; }
/* Gaps first: a line still waiting on an artisan carries a left-edge accent. */
.cp-rp-row.cp-rp-needs { box-shadow: inset 3px 0 0 #dd6b20; }
/* Skipped lines stay in place, dimmed — as on the Order. */
.cp-rp-row.cp-rp-skipped { opacity: .5; }
.cp-rp-row .cp-rp-num { color: #6b7280; font-variant-numeric: tabular-nums; font-size: var(--cp-row-num, 12px); text-align: right; padding-right: 2px; font-weight: 600; }
.cp-rp-row .cp-rp-who { display: flex; align-items: baseline; gap: 6px; overflow: hidden; }
.cp-rp-persona { font-weight: 700; color: #2d3748; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.cp-rp-park { font-size: 11px; color: #5a6472; flex-shrink: 0; }
.cp-rp-row .cp-rp-award { display: flex; align-items: baseline; gap: 4px; overflow: hidden; color: #4a5568; }
.cp-rp-award-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.cp-rp-award .cp-award-rank.ladder-rank { font-size: 11px; flex-shrink: 0; font-weight: 600; }
.cp-rp-row .cp-rp-scroll { display: flex; }
/* A line's regalia: one sub-row per piece (name, chip, maker, then sizes and sending
   under them), or the choices of a line with nothing chosen. */
.cp-rp-row .cp-rp-regalia { display: flex; flex-direction: column; align-items: stretch; gap: 6px; }
.cp-rp-regalia > .cp-chip { align-self: flex-start; }
.cp-rp-item { display: grid; grid-template-columns: minmax(0, 1fr) 114px minmax(0, 1.7fr); align-items: center; column-gap: 8px; }
.cp-rp-item + .cp-rp-item { border-top: 1px solid #e2e8f0; padding-top: 6px; }
.cp-rp-item > .cp-chip { justify-self: start; max-width: 100%; }
.cp-rp-piece, .cp-rp-imaker { display: flex; align-items: center; gap: 2px; min-width: 0; }
.cp-rp-note { font-size: 12px; line-height: 1.4; color: #5a6578; overflow-wrap: anywhere; }
.cp-rp-item > .cp-rp-note { grid-column: 1 / -1; }
.cp-rp-undecided { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; }
button.cp-rp-goto {
    -webkit-appearance: none; appearance: none;
    min-width: 0; max-width: 100%; margin: 0; padding: 2px 0; border: 0; background: none; box-shadow: none;
    color: #2d3748; font: inherit; font-weight: 600; line-height: 1.35; text-align: left; cursor: pointer;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
button.cp-rp-goto:hover { text-decoration: underline; }
button.cp-rp-goto:focus-visible { outline: 2px solid #3182ce; outline-offset: 1px; border-radius: 3px; }
.cp-rp-bulk { margin-bottom: 10px; }
html[data-theme="dark"] .cp-rp-item + .cp-rp-item { border-color: #2d3748; }
html[data-theme="dark"] .cp-rp-note { color: #a9b4c4; }
html[data-theme="dark"] button.cp-rp-goto { color: #e2e8f0; }
.cp-rp-grid button.cp-chip[data-status]:hover { border-color: currentColor; }
html[data-theme="dark"] .cp-rp-grid button.cp-chip[data-status]:hover { border-color: currentColor; }

/* Maker cell: a persona, a muted "Assign…", or the Scrollery's own line. */
button.cp-rp-maker {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; gap: 5px; max-width: 100%; min-width: 0; min-height: 0;
    margin: 0; padding: 2px 7px; border: 1px solid transparent; border-radius: 5px;
    background: none; box-shadow: none; color: #2d3748;
    font-family: inherit; font-size: 12px; font-weight: 600; line-height: 1.35;
    letter-spacing: 0; text-transform: none; text-align: left; cursor: pointer;
}
button.cp-rp-maker:not(:disabled):hover { background: #edf2f7; border-color: #cbd5e0; }
.cp-rp-maker-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.cp-rp-maker-icon { font-size: 10px; color: #9f7aea; flex-shrink: 0; }
/* Unassigned is quiet where no artisan is needed; where one is, it is the gap to fill. */
button.cp-rp-maker[data-state="empty"] { color: #a0aec0; font-weight: 500; border-style: dashed; }
button.cp-rp-maker.cp-rp-maker-need { color: #c05621; border-color: #f6ad55; }
button.cp-rp-maker[data-state="auto"] { color: #a0aec0; font-weight: 400; font-style: italic; padding-left: 0; cursor: default; }
/* A pick or clear on its way to the server. */
button.cp-rp-maker.cp-rp-maker-busy { opacity: .6; cursor: progress; }
.cp-rp-row .cp-rp-smaker { display: flex; align-items: center; gap: 2px; }
button.cp-rp-maker-clear {
    -webkit-appearance: none; appearance: none;
    display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
    width: 20px; height: 20px; min-height: 0; margin: 0; padding: 0;
    border: 1px solid transparent; border-radius: 50%; background: none; box-shadow: none;
    color: #a0aec0; font-size: 10px; line-height: 1; cursor: pointer;
}
button.cp-rp-maker-clear:hover, button.cp-rp-maker-clear:focus-visible { background: #fed7d7; border-color: #feb2b2; color: #c53030; }
/* The inline search that replaces the maker button while it is open. */
.cp-rp-maker-edit { display: block; flex: 1 1 auto; width: 100%; min-width: 0; }
.cp-rp-grid input.cp-rp-maker-input {
    display: block; box-sizing: border-box; width: 100%; height: auto; min-height: 0; margin: 0;
    padding: 3px 7px; border: 1px solid #63b3ed; border-radius: 5px;
    background: #fff; box-shadow: 0 0 0 2px rgba(66,153,225,.2); color: #2d3748;
    font-family: inherit; font-size: 12px; font-weight: 500; line-height: 1.35;
}
.cp-rp-grid input.cp-rp-maker-input:focus { outline: none; border-color: #3182ce; }
.cp-rp-grid input.cp-rp-maker-input::placeholder { color: #a0aec0; }
/* The results list is sized to its input; a narrow maker column needs more room for
   a persona and its kingdom:park. cpPositionAc clamps it to the viewport. */
#cp-rp-root .cp-ac-dropdown { min-width: 240px; }
.cp-rp-row.cp-rp-skipped.cp-rp-editing { opacity: 1; }
/* Touch tablets keep the desktop grid; the clear needs a real target there too. The
   phone card layout below raises it to 44px. */
@media (pointer: coarse) {
    button.cp-rp-maker-clear { width: 28px; height: 28px; font-size: 12px; }
}

.cp-rp-nomatch { text-align: center; padding: 36px 24px; color: #5a6472; font-size: 14px; }
.cp-rp-nomatch .cp-rg-btn { margin: 4px 0 0 6px; }

html[data-theme="dark"] .cp-rp-bars { --cp-rp-sel: #edf2f7; background: #1f2733; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] .cp-rp-bar-label,
html[data-theme="dark"] .cp-rp-leg-item { color: #cbd5e0; }
html[data-theme="dark"] .cp-rp-bar-label i,
html[data-theme="dark"] .cp-rp-leg-key,
html[data-theme="dark"] .cp-rp-sum-note { color: #a0aec0; }
html[data-theme="dark"] .cp-rp-bar-label b,
html[data-theme="dark"] .cp-rp-leg-item b { color: #edf2f7; }
html[data-theme="dark"] .cp-rp-bar-empty { background: #2d3748; color: #a0aec0; }
html[data-theme="dark"] button.cp-rp-blk:focus-visible,
html[data-theme="dark"] button.cp-rp-need-btn:focus-visible,
html[data-theme="dark"] button.cp-rp-fchip:focus-visible { outline-color: #63b3ed; }
html[data-theme="dark"] button.cp-rp-need-btn { background: rgba(246,173,85,.12); border-color: rgba(246,173,85,.45); color: #fbd38d; }
html[data-theme="dark"] button.cp-rp-need-btn:hover { border-color: #f6ad55; }
html[data-theme="dark"] button.cp-rp-need-btn.active { background: #c05621; border-color: #c05621; color: #fff; }
html[data-theme="dark"] .cp-rp-need-ok { color: #cbd5e0; }
html[data-theme="dark"] .cp-rp-need-ok i { color: #68d391; }
html[data-theme="dark"] button.cp-rp-fchip { background: #161b22; border-color: #a0aec0; color: #edf2f7; }
html[data-theme="dark"] button.cp-rp-fchip:hover { background: #2d3748; }
html[data-theme="dark"] button.cp-rp-fchip i { color: #a0aec0; }
html[data-theme="dark"] button.cp-rp-fchip:hover i { color: #feb2b2; }
html[data-theme="dark"] .cp-rp-paused { color: #a0aec0; }
html[data-theme="dark"] .cp-rp-paused i { color: #718096; }
html[data-theme="dark"] button.cp-rp-filter { background: #161b22; border-color: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] button.cp-rp-filter:hover { background: #1f2733; border-color: #4a5568; }
html[data-theme="dark"] button.cp-rp-filter.active,
html[data-theme="dark"] button.cp-rp-filter.active:hover { background: #2b6cb0; border-color: #2b6cb0; color: #fff; }
html[data-theme="dark"] .cp-rp-filter-n { background: #2d3748; color: #cbd5e0; }
html[data-theme="dark"] button.cp-rp-filter.active .cp-rp-filter-n { background: rgba(255,255,255,.2); color: #fff; }
html[data-theme="dark"] .cp-rp-grid { background: #161b22; border-color: #2d3748; }
html[data-theme="dark"] .cp-rp-head { background: #1f2733; border-color: #2d3748; color: #a0aec0; }
html[data-theme="dark"] .cp-rp-row { background: #161b22; border-color: #1f2733; }
html[data-theme="dark"] .cp-rp-row:nth-child(odd) { background: #1a2030; }
html[data-theme="dark"] .cp-rp-row.cp-rp-needs { box-shadow: inset 3px 0 0 #f6ad55; }
html[data-theme="dark"] .cp-rp-row .cp-rp-num,
html[data-theme="dark"] .cp-rp-park { color: #97a3b4; }
html[data-theme="dark"] .cp-rp-persona { color: #e2e8f0; }
html[data-theme="dark"] .cp-rp-row .cp-rp-award { color: #a0aec0; }
html[data-theme="dark"] button.cp-rp-maker { color: #e2e8f0; }
html[data-theme="dark"] button.cp-rp-maker:not(:disabled):hover { background: #2d3748; border-color: #4a5568; }
html[data-theme="dark"] .cp-rp-maker-icon { color: #b794f4; }
html[data-theme="dark"] button.cp-rp-maker[data-state="empty"] { color: #718096; }
html[data-theme="dark"] button.cp-rp-maker.cp-rp-maker-need { color: #fbd38d; border-color: rgba(246,173,85,.55); }
html[data-theme="dark"] button.cp-rp-maker[data-state="auto"] { color: #718096; }
html[data-theme="dark"] button.cp-rp-maker-clear { color: #718096; }
html[data-theme="dark"] button.cp-rp-maker-clear:hover,
html[data-theme="dark"] button.cp-rp-maker-clear:focus-visible { background: rgba(197,48,48,.25); border-color: rgba(252,129,129,.5); color: #feb2b2; }
html[data-theme="dark"] .cp-rp-grid input.cp-rp-maker-input { background: #1f2733; border-color: #4299e1; box-shadow: 0 0 0 2px rgba(66,153,225,.25); color: #e2e8f0; }
html[data-theme="dark"] .cp-rp-grid input.cp-rp-maker-input::placeholder { color: #718096; }
html[data-theme="dark"] .cp-rp-nomatch { color: #a0aec0; }

/* Below 1280px the columns no longer fit beside the sidebar: recipient over award, the
   scroll chip over its maker, and the regalia across the full width under them. */
@media (max-width: 1279px) {
    .cp-rp-grid {
        --cp-rp-cols: 30px minmax(0, 1.4fr) minmax(122px, 1fr);
        --cp-rp-areas: "num who scroll" "num award smaker" "num regalia regalia";
    }
    .cp-rp-head, .cp-rp-row { row-gap: 3px; }
    .cp-rp-row .cp-rp-regalia { padding-top: 4px; }
    .cp-rp-row .cp-rp-num { align-self: start; padding-top: 3px; }
}

/* Phone: each line is a card — recipient and award on top, then Scroll (chip + maker)
   and one block per piece of regalia. The filters wrap. */
@media (max-width: 600px) {
    .cp-view-tabs { gap: 0; }
    button.cp-view-tab { flex: 1 1 auto; justify-content: center; min-height: 44px; padding: 6px 8px; font-size: 14px; }
    button.cp-view-tab .cp-h2-icon { display: none; }
    /* Taller bars to tap; the label sits above its bar, and the legend wraps. */
    .cp-rp-bars { --cp-rp-bar-h: 30px; padding: 10px 12px; }
    .cp-rp-bar-row { flex-wrap: wrap; gap: 4px; }
    .cp-rp-bar-label { flex: 1 1 100%; }
    .cp-rp-bar { flex-basis: 100%; }
    .cp-rp-legend { gap: 6px 12px; }
    .cp-rp-leg-key { flex: 1 1 100%; }
    button.cp-rp-need-btn, .cp-rp-need-ok { margin-left: 0; }
    button.cp-rp-need-btn, button.cp-rp-fchip { min-height: 36px; }
    .cp-rp-bar-dense-sm button.cp-rp-blk { gap: 0; }
    /* The chip takes its own row above the buttons. */
    .cp-rp-filterbar { flex-direction: column; align-items: flex-start; }
    button.cp-rp-fchip { order: -1; margin: 0; max-width: 100%; white-space: normal; text-align: left; }
    .cp-rp-filters { align-self: stretch; max-width: 100%; box-sizing: border-box; }
    button.cp-rp-filter { flex: 0 0 auto; min-height: 40px; }
    .cp-rp-grid {
        --cp-rp-cols: 22px auto minmax(0, 1fr);
        --cp-rp-areas: "num who who" "num award award" ". scroll smaker" ". regalia regalia";
    }
    .cp-rp-head { display: none; }
    .cp-rp-row { row-gap: 6px; padding: 12px 14px; }
    .cp-rp-head + .cp-rp-row { border-radius: 8px 8px 0 0; }
    .cp-rp-persona { font-size: 15px; }
    .cp-rp-award { font-size: 14px; }
    .cp-rp-grid button.cp-chip { flex: 1 1 auto; justify-content: center; min-height: 44px; padding: 0 12px; border-radius: 22px; font-size: 12px; gap: 6px; }
    button.cp-rp-maker { min-height: 44px; width: 100%; font-size: 13px; padding: 0 10px; }
    button.cp-rp-maker[data-state="auto"] { padding-left: 4px; }
    .cp-rp-row .cp-rp-smaker, .cp-rp-imaker { gap: 4px; }
    .cp-rp-row .cp-rp-regalia { padding-top: 0; gap: 10px; }
    .cp-rp-item { grid-template-columns: minmax(0, 1fr) auto; row-gap: 4px; border-top: 1px solid #e2e8f0; padding-top: 6px; }
    .cp-rp-item > .cp-rp-imaker { grid-column: 1 / -1; }
    button.cp-rp-goto { min-height: 44px; font-size: 14px; }
    .cp-rp-regalia > .cp-chip { align-self: stretch; }
    html[data-theme="dark"] .cp-rp-item { border-color: #2d3748; }
    button.cp-rp-maker-clear { width: 44px; height: 44px; font-size: 13px; }
    /* 16px keeps iOS from zooming the viewport on focus. */
    .cp-rp-grid input.cp-rp-maker-input { min-height: 44px; font-size: 16px; padding: 0 10px; }
}

</style>

<?php if ($error): ?>
<div style="padding:24px">
    <div class="cp-error-box">
        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?>
    </div>
</div>
<?php else: ?>

<!-- Hero -->
<div class="cp-hero" id="cp-hero">
    <?php if ($heraldryUrl): ?>
    <div class="cp-hero-bg" style="background-image:url('<?= htmlspecialchars($heraldryUrl) ?>')"></div>
    <?php endif; ?>
    <div class="cp-hero-content">
        <!-- Heraldry -->
        <?php if ($hasHeraldry): ?>
        <div class="cp-heraldry-wrap">
            <div class="cp-heraldry-frame">
                <img src="<?= htmlspecialchars($heraldryUrl) ?>"
                     alt="heraldry" crossorigin="anonymous"
                     id="cp-hero-img" onload="if (window.cpApplyHeroColor) cpApplyHeroColor(this)">
            </div>
        </div>
        <?php else: ?>
        <div class="cp-hero-heraldry-placeholder"><i class="fas fa-gavel"></i></div>
        <?php endif; ?>

        <!-- Info -->
        <div class="cp-hero-info">
            <div class="cp-hero-supertitle">
                <?php if ($court['ParkId'] > 0 && $court['ParkName']): ?>
                <a href="<?= UIR ?>Park/profile/<?= (int)$court['ParkId'] ?>">
                    <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($court['ParkName']) ?>
                </a>
                &nbsp;&bull;&nbsp;
                <?php endif; ?>
                <a href="<?= UIR ?>Kingdom/profile/<?= (int)$court['KingdomId'] ?>">
                    <i class="fas fa-crown"></i> <?= htmlspecialchars($court['KingdomName']) ?>
                </a>
                <?php if ($court['ParkId'] > 0 && !empty($court['IsKingdomCourt'])): ?>
                &nbsp;&bull;&nbsp; Kingdom Court
                <?php endif; ?>
            </div>
            <h1 class="cp-hero-name"><?= htmlspecialchars($court['Name']) ?></h1>
            <div class="cp-hero-meta">
                <?php if ($court['CourtDate']): ?>
                <span><i class="fas fa-calendar"></i><?= date('l, F j, Y', strtotime($court['CourtDate'])) ?></span>
                <?php endif; ?>
                <?php if ($court['EventName']): ?>
                <span><i class="fas fa-flag"></i><?= htmlspecialchars($court['EventName']) ?></span>
                <?php endif; ?>
                <?php if (!empty($court['RecorderPersona'])): ?>
                <span><i class="fas fa-user-check"></i>Recorder: <?= htmlspecialchars($court['RecorderPersona']) ?></span>
                <?php endif; ?>
                <!-- Painted by cpPaintCourtGrantor(), like every award row's .cp-grantor-slot -->
                <span id="cp-court-grantor"></span>
            </div>
        </div>

        <!-- Status + actions -->
        <div class="cp-hero-actions">
            <div style="display:flex;align-items:center;gap:8px">
                <span class="cp-badge <?= $statusBadgeClass[$courtSt] ?? 'cp-badge-draft' ?>" id="cp-status-badge">
                    <?= $statusLabel[$courtSt] ?? $courtSt ?>
                </span>
                <?php if (in_array($courtSt, ['published', 'complete'])): ?>
                <span class="cp-mode-badge <?= $courtMode === 'plan' ? 'cp-mode-plan' : 'cp-mode-run' ?>" id="cp-mode-badge">
                    <i class="fas fa-<?= $courtMode === 'plan' ? 'clipboard-list' : 'bullhorn' ?>"></i>
                    <?= $courtMode === 'plan' ? 'Plan' : 'Run at Court' ?>
                </span>
                <?php endif; ?>
            </div>
            <?php if ($courtSt !== 'complete'): ?>
            <button class="cp-btn-outline" style="margin-top:5px" onclick="cpOpenCourtMetaModal()" data-tip="Edit the court's name, date, and event link">
                <i class="fas fa-pen"></i> Edit Details
            </button>
            <?php endif; ?>
            <?php if ($nextSt): ?>
            <button class="cp-btn-primary" onclick="cpAdvanceStatus('<?= $nextSt ?>')">
                <?= $nextLabel[$courtSt] ?? 'Advance' ?> <i class="fas fa-arrow-right"></i>
            </button>
            <?php endif; ?>
            <?php if ($courtSt === 'published' && $canIssueAwards): ?>
            <a class="cp-btn-primary" style="margin-top:5px" href="<?= UIR ?>Court/record/<?= (int)$court['CourtId'] ?>">
                <i class="fas fa-clipboard-check"></i> Record Court
            </a>
            <?php endif; ?>
            <?php if ($courtSt === 'published'): ?>
            <button class="cp-btn-outline" style="margin-top: 5px;" onclick="cpReturnToPlanning('draft')">
                <i class="fas fa-arrow-left"></i> Return to Planning
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!$error): ?>
<div class="cp-page" style="padding-top:0;padding-bottom:0;margin-bottom:0">
    <!-- Unfinalized-staged safeguard indicator (spec §5.3) -->
    <div class="cp-staged-indicator<?= ($stagedCount > 0 && $courtSt !== 'complete') ? ' show' : '' ?>" id="cp-staged-indicator" role="status" aria-live="polite">
        <i class="fas fa-hourglass-half cp-si-icon"></i>
        <span class="cp-si-text"><strong><span id="cp-staged-count-n"><?= $stagedCount ?></span> grant<span id="cp-staged-count-s"><?= $stagedCount === 1 ? '' : 's' ?></span> staged</strong>, not yet finalized — Finalize to record them in the player registry.</span>
        <button class="cp-si-btn" onclick="cpOpenCompleteModal()"><i class="fas fa-stamp"></i> Finalize &amp; Complete</button>
    </div>

    <?php if ($courtSt === 'draft' && !empty($prevSkipped)): ?>
    <!-- Prepopulate skipped-from-last-court banner (spec §6.5) -->
    <div class="cp-prev-banner show" id="cp-prev-banner">
        <i class="fas fa-history cp-pb-icon"></i>
        <span class="cp-pb-text"><strong><?= count($prevSkipped) ?> award<?= count($prevSkipped) === 1 ? '' : 's' ?></strong> <?= count($prevSkipped) === 1 ? 'was' : 'were' ?> skipped at the most recent previous court and <?= count($prevSkipped) === 1 ? 'has' : 'have' ?> not been granted yet. Prepopulate <?= count($prevSkipped) === 1 ? 'it' : 'those' ?> onto this court?</span>
        <button class="cp-pb-btn" id="cp-prev-btn" onclick="cpPrepopulate()"><i class="fas fa-plus"></i> Prepopulate</button>
        <button class="cp-pb-dismiss" onclick="cpDismissPrevBanner()" data-tip="Dismiss" aria-label="Dismiss">&times;</button>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php
// The status bar's tracking counts: a slot per status of the shared definition, in its
// display order. cpRefreshStatusBar() fills them from the model, at load and after every change.
$_total_awards = count($courtAwards ?? []);
$_stat_html = function ($type) {
    $html = '';
    foreach (cp_track_def()[$type] as $_e) {
        $html .= '<span class="cp-stat" hidden data-group="' . htmlspecialchars((string)$_e['group']) . '"><span data-sb="' . $type . '-' . (int)$_e['value'] . '">0</span> '
            . htmlspecialchars((string)$_e['label']) . '</span>';
    }
    if ($type === 'regalia') {
        $html .= '<span class="cp-stat" hidden data-group="undecided"><span data-sb="regalia-undecided">0</span> not chosen</span>';
    }
    return $html . '<span class="cp-stat-none">none</span>';
};
?>

<?php if (!$error): ?>
<div class="cp-page" style="padding-top:0;padding-bottom:0;margin-bottom:0">
<div class="cp-status-bar">
    <span id="cp-sb-total"><?= $_total_awards ?> award<?= $_total_awards !== 1 ? 's' : '' ?></span>
    <span class="cp-status-sep"> &middot; </span>
    <span class="cp-sb-scroll">Scrolls: <?= $_stat_html('scroll') ?></span>
    <span class="cp-status-sep"> &middot; </span>
    <span class="cp-sb-regalia">Regalia: <?= $_stat_html('regalia') ?></span>
    <?php if (in_array($courtSt, ['published','complete'])): ?>
    <span class="cp-status-sep"> &middot; </span>
    <span class="cp-sb-progress" id="cp-sb-progress"></span>
    <?php endif; ?>
    <?php if (in_array($courtSt, ['draft', 'published'])): ?>
    <!-- S5 presence + honest sync state (populated by the heartbeat, which runs on
         draft and published courts) -->
    <span class="cp-status-sep"> &middot; </span>
    <span class="cp-sb-presence" id="cp-presence-chip" data-tip="Officers currently viewing this court"><i class="fas fa-users" style="margin-right:4px"></i>1 viewing</span>
    <span class="cp-status-sep"> &middot; </span>
    <span class="cp-sb-sync" id="cp-sync-indicator" aria-live="polite"><i class="fas fa-circle-notch" style="margin-right:4px;opacity:.5"></i>Connecting…</span>
    <?php endif; ?>
</div>
</div>
<?php if ($courtSt === 'published'): ?>
<!-- Run mode only: one-line sticky progress/sync/presence bar for phones (shown in the
     ≤600px block). The existing progress + heartbeat updaters mirror into these spans. -->
<div class="cp-mobile-runbar" id="cp-mobile-runbar">
    <span class="cp-mrb-name"><?= htmlspecialchars($court['Name']) ?></span>
    <span class="cp-mrb-progress" id="cp-mini-progress">0 of <?= $_total_awards ?> granted</span>
    <span class="cp-mrb-presence" id="cp-mini-presence">1 viewing</span>
    <span class="cp-mrb-sync" id="cp-mini-sync">Connecting…</span>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="cp-page"><div class="cp-body" id="cp-body">

    <!-- Sidebar -->
    <div class="cp-sidebar">
        <div class="cp-sidebar-rail">
            <span class="cp-sidebar-rail-label">Tools</span>
            <button class="cp-sidebar-collapse-btn" id="cp-sidebar-collapse-btn"
                    onclick="cpToggleSidebar()" type="button"
                    data-tip="Collapse sidebar" aria-label="Collapse sidebar">
                <i class="fas fa-chevron-left cp-side-arrow-collapse"></i>
                <i class="fas fa-chevron-right cp-side-arrow-expand"></i>
            </button>
        </div>
        <?php if ($courtSt === 'draft'): ?>
        <div class="cp-sidebar-card">
            <div class="cp-sidebar-card-header"><i class="fas fa-sort" aria-hidden="true"></i> Sort Order
                <i class="fas fa-circle-question cp-sb-help" tabindex="0" role="img"
                   aria-label="About sorting: You can pre-sort this court plan into different arrangements. Hover over each sort option to see what it does. Your kingdom's precedence and preferences may vary, so feel free to rearrange the court plan after the ORK sorts it!"
                   data-tip="You can pre-sort this court plan into different arrangements. Hover over each sort option to see what it does. Your kingdom's precedence and preferences may vary, so feel free to rearrange the court plan after the ORK sorts it!"></i>
            </div>
            <div class="cp-sidebar-card-body">
                <button class="cp-sb-sort-btn" onclick="cpSortByPrecedence()"
                        data-tip="Orders the court the way it is read: plain awards first, then ladder awards by rank, then titles, then peerages. A recipient's lines stay together, placed by their highest honor.">
                    <i class="fas fa-sort-amount-down-alt" aria-hidden="true"></i> By Precedence
                </button>
                <button class="cp-sb-sort-btn" onclick="cpSortByType()"
                        data-tip="Groups every award of a kind together: ladders, then paragons, titles (noble and custom), masterhoods and knighthoods. Each award's lines sit together, by rank.">
                    <i class="fas fa-layer-group" aria-hidden="true"></i> By Type
                </button>
                <button class="cp-sb-sort-btn" onclick="cpSortByRecipient()"
                        data-tip="Recipients in alphabetical order, each with their awards in precedence order: ladders by rank, then titles, then peerages.">
                    <i class="fas fa-sort-alpha-down" aria-hidden="true"></i> By Recipient
                </button>
            </div>
        </div>
        <?php endif; ?>
        <div class="cp-sidebar-card">
            <details open id="cp-about">
                <summary class="cp-sidebar-card-header" style="cursor:pointer;list-style:none;display:flex"><i class="fas fa-info-circle"></i> About This Tool <i class="fas fa-chevron-down cp-about-caret" aria-hidden="true"></i></summary>
                <div class="cp-sidebar-card-body cp-about-body">

                    <div class="cp-about-section">Workflow</div>
                    <div class="cp-about-flow">
                        <span class="cp-pill cp-pill-draft">Draft</span>
                        <i class="fas fa-arrow-right cp-about-arrow"></i>
                        <span class="cp-pill cp-pill-published">Published</span>
                        <i class="fas fa-arrow-right cp-about-arrow"></i>
                        <span class="cp-pill cp-pill-complete">Complete</span>
                    </div>

                    <div class="cp-about-section">Building Your List</div>
                    <ul class="cp-about-list">
                        <li>Pull awards from <strong>Add from Recs</strong>, or use <strong>+ Award</strong> and <strong>+ Title</strong> for anyone. <strong>+ Note</strong> puts non-award business on the order, such as announcements or an officer changeover, and can name the people it is about.</li>
                        <li>The <strong>Sort Order</strong> buttons set a reading order in one click: <strong>By Precedence</strong>, <strong>By Type</strong> or <strong>By Recipient</strong>. Then drag a row by <i class="fas fa-grip-vertical cp-about-arrow"></i> or use its <i class="fas fa-arrow-up cp-about-arrow"></i><i class="fas fa-arrow-down cp-about-arrow"></i> arrows.</li>
                        <li>Expand a row, or use <strong>Expand all</strong>, for the <strong>Public Comment</strong> (published on the Court Report), <strong>Internal Notes</strong>, <strong>Pass to Local</strong> and the <strong>artisans</strong> to thank. Changes save themselves a few seconds after you stop.</li>
                        <li>The <span class="cp-grantor-pill"><i class="fas fa-hand-holding-heart" aria-hidden="true"></i><span class="cp-grantor-seat"><i class="fas fa-crown" aria-hidden="true"></i> Monarch</span></span> pill is the <strong>grantor</strong>: who gives the award. Click the one under the court&rsquo;s name to choose for the whole court, or the one on an award to change just that award. A crown is a kingdom officer, a tree is a park officer.</li>
                        <li>On a court held at a park, <strong>Edit Details</strong> sets the <strong>Court Type</strong>: a Kingdom Court gives its awards from the kingdom.</li>
                    </ul>

                    <div class="cp-about-section">Running Court</div>
                    <p class="cp-about-p">Click <strong>Publish</strong> when the list is final. Then either switch to <strong>Run at Court</strong> and use <span class="cp-pill cp-pill-grant"><i class="fas fa-check"></i> Grant</span> and <span class="cp-pill cp-pill-skip"><i class="fas fa-forward"></i> Skip</span> as each award is called, or work from paper and type it in afterwards with <strong>Record Court</strong>. Nothing reaches a player&rsquo;s record until <strong>Complete Court</strong>.</p>

                    <div class="cp-about-section">Printing</div>
                    <ul class="cp-about-list">
                        <li><strong>Print Court Docs</strong> prints the <strong>Order of Court</strong> for the herald, the <strong>Court Record</strong> for the recorder and the <strong>Prep Sheet</strong> for scribes and regalia makers.</li>
                        <li>It also prints <strong>Court Cards</strong>: one card per award or item of business, six to a page, cut apart so the herald holds a stack instead of sheets.</li>
                        <li>Lines whose scroll is set to <strong>Scrollery Print</strong> print together with <strong>Print Scrollery scrolls</strong>, in running order.</li>
                    </ul>

                    <div class="cp-about-section">Resource Planning</div>
                    <p class="cp-about-p">The <strong>Resource Planning</strong> tab lists every scroll and piece of regalia this court needs, with status bars for each and a place to assign who makes it. The <strong>Regalia not chosen</strong> filter settles many awards at once.</p>

                    <div class="cp-about-section">Scroll &amp; Regalia Tracking</div>
                    <p class="cp-about-p" style="margin-bottom:8px">Each row has two status chips. Click one to choose its state:</p>
                    <?php foreach (cp_track_def() as $_lgType => $_lgStates): ?>
                    <div class="cp-about-track-row">
                        <span class="cp-about-track-type"><strong><?= $_lgType === 'scroll' ? 'Scroll' : 'Regalia' ?></strong></span>
                        <span class="cp-about-chips">
                            <?php if ($_lgType === 'regalia'): ?>
                            <span class="cp-chip cp-chip-demo" data-group="undecided"><i class="fas fa-medal cp-chip-icon" aria-hidden="true"></i><span class="cp-chip-label">Not chosen</span></span>
                            <?php endif; ?>
                            <?php foreach ($_lgStates as $_lgE): ?>
                            <span class="cp-chip cp-chip-demo" data-type="<?= $_lgType ?>" data-status="<?= (int)$_lgE['value'] ?>" data-group="<?= htmlspecialchars((string)$_lgE['group']) ?>"><i class="fas <?= $_lgType === 'scroll' ? 'fa-scroll' : 'fa-medal' ?> cp-chip-icon" aria-hidden="true"></i><span class="cp-chip-label"><?= htmlspecialchars((string)$_lgE['label']) ?></span></span>
                            <?php endforeach; ?>
                        </span>
                    </div>
                    <?php endforeach; ?>
                    <div class="cp-about-legend">
                        <?php foreach (cp_track_def()['scroll'] as $_lgE): if (($_lgE['hint'] ?? '') === '') continue; ?>
                        <div><strong><?= htmlspecialchars((string)$_lgE['label']) ?></strong>: <?= htmlspecialchars((string)$_lgE['hint']) ?>.</div>
                        <?php endforeach; ?>
                        <div style="margin-top:4px">Assigning an artisan moves a <strong><?= htmlspecialchars((string)cp_track_by_group('scroll', 'pending')['label']) ?></strong> item to <strong><?= htmlspecialchars((string)cp_track_by_group('scroll', 'assigned')['label']) ?></strong>; clearing the artisan moves it back.</div>
                    </div>

                    <div class="cp-about-section" style="margin-top:14px">Pieces of Regalia</div>
                    <ul class="cp-about-list">
                        <li>Open an award to choose its regalia: a hood, a belt, a circlet or any other piece. Each piece has its own maker, status and note. An award starts as <strong>Not chosen</strong>, with the usual piece one press away; choose <strong>Not needed</strong> when there is nothing to make.</li>
                        <li><strong>Send to maker</strong> puts the piece on the maker&rsquo;s work list and lets them see the recipient&rsquo;s sizes for that piece for six months. Naming a maker does not share anything until you send it. Only an officer or regalia coordinator over the recipient can send.</li>
                    </ul>

                </div>
            </details>
            <?php /* On a phone the guide would push the awards several screens down. */ ?>
            <script>if (window.matchMedia('(max-width: 768px)').matches) document.getElementById('cp-about').open = false;</script>
        </div>
    </div>

    <?php
    // Two views of the same lines: the Order of Court list and the Resource Planning
    // grid (JS-rendered from window.courtAwards). The view is in the URL (?view=) so a
    // reload or a shared link returns to it; the controller resolves it (CpView), and
    // it is rendered server-side so the page never flashes the wrong panel.
    $cpView = ($CpView ?? 'order') === 'resources' ? 'resources' : 'order';
    ?>
    <!-- Main content -->
    <div class="cp-main-content" id="cp-main-content" data-cp-view="<?= $cpView ?>">

    <!-- View tabs + the Order's header actions (shown on the Order tab only) -->
    <div class="cp-section-header">
        <div class="cp-view-tabs" role="tablist" aria-label="Court Planner views" id="cp-view-tabs">
            <button type="button" class="cp-view-tab" role="tab" id="cp-tab-order" data-view="order"
                    aria-controls="cp-panel-order" aria-selected="<?= $cpView === 'order' ? 'true' : 'false' ?>"
                    tabindex="<?= $cpView === 'order' ? '0' : '-1' ?>">
                <i class="fas fa-award cp-h2-icon" aria-hidden="true"></i>Order of Court <span id="cp-award-count" class="cp-count">(<?= count($courtAwards) ?>)</span>
            </button>
            <button type="button" class="cp-view-tab" role="tab" id="cp-tab-resources" data-view="resources"
                    aria-controls="cp-panel-resources" aria-selected="<?= $cpView === 'resources' ? 'true' : 'false' ?>"
                    tabindex="<?= $cpView === 'resources' ? '0' : '-1' ?>">
                <i class="fas fa-paint-brush cp-h2-icon" aria-hidden="true"></i>Resource Planning
            </button>
        </div>
        <?php if ($courtSt === 'draft'): ?>
        <div class="cp-header-actions" style="display:flex;gap:8px">
            <?php if (!empty($pendingRecs)): ?>
            <button class="cp-btn-outline cp-btn-sm" onclick="cpOpenRecModal()">
                <i class="fas fa-star"></i> Add from Recs
            </button>
            <?php endif; ?>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpOpenAdhocModal('award')" aria-label="Add award">
                <i class="fas fa-plus" aria-hidden="true"></i> Award
            </button>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpOpenAdhocModal('title')" aria-label="Add title">
                <i class="fas fa-plus" aria-hidden="true"></i> Title
            </button>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpCnOpen()" aria-label="Add note" data-tip="Put a non-award line item on the order, such as autocrat announcements, officer changeover, etc.">
                <i class="fas fa-plus" aria-hidden="true"></i> Note
            </button>
        </div>
        <?php elseif ($courtSt === 'published'): ?>
        <!-- QW#6: walk-on adds while published — new rows insert as 'planned' at the end. -->
        <div class="cp-header-actions" style="display:flex;gap:8px" id="cp-published-add-tools">
            <?php if (!empty($pendingRecs)): ?>
            <button class="cp-btn-outline cp-btn-sm" onclick="cpOpenRecModal()" data-tip="Add a walk-on recipient from recommendations">
                <i class="fas fa-star"></i> Add from Rec
            </button>
            <?php endif; ?>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpOpenAdhocModal('award')" aria-label="Add award" data-tip="Add a walk-on award (inserts as Planned)">
                <i class="fas fa-plus" aria-hidden="true"></i> Award
            </button>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpOpenAdhocModal('title')" aria-label="Add title" data-tip="Add a walk-on title (inserts as Planned)">
                <i class="fas fa-plus" aria-hidden="true"></i> Title
            </button>
            <button class="cp-btn-primary cp-btn-sm" onclick="cpCnOpen()" aria-label="Add note" data-tip="Put a non-award line item on the order, such as autocrat announcements, officer changeover, etc.">
                <i class="fas fa-plus" aria-hidden="true"></i> Note
            </button>
        </div>
        <?php endif; ?>
        <button class="cp-btn cp-btn-outline" id="cp-script-btn" onclick="cpOpenScript()"
                data-tip="Order of Court, Court Record, Prep Sheet and Court Cards">
            <i class="fas fa-print" aria-hidden="true"></i> Print Court Docs
        </button>
    </div>

    <!-- Order of Court panel: the print bar, toolbar and award list -->
    <div class="cp-view-panel" id="cp-panel-order" role="tabpanel" aria-labelledby="cp-tab-order"<?= $cpView === 'order' ? '' : ' hidden' ?>>

    <?php if ($courtSt !== 'complete'): ?>
    <!-- After a Scrollery print run: "K of N printed. Complete those K?" (cpShowPrintBar).
         The bar acts only on the preflighted lines the print log shows printed since
         the run started (cpPrintProgressPoll). -->
    <div class="cp-print-bar" id="cp-print-bar" role="region" aria-label="Scrollery print" hidden>
        <div class="cp-print-bar-main">
            <i class="fas fa-print cp-print-bar-icon" aria-hidden="true"></i>
            <span class="cp-print-bar-text-wrap">
                <span class="cp-print-bar-text" id="cp-print-bar-text"></span>
                <span class="cp-print-bar-progress" id="cp-print-bar-progress" role="status" aria-live="polite"></span>
            </span>
            <span class="cp-print-bar-actions" id="cp-print-bar-actions">
                <button type="button" class="cp-btn-primary cp-btn-sm" id="cp-print-bar-yes" onclick="cpCompletePrinted()" disabled><i class="fas fa-check" aria-hidden="true"></i> <span id="cp-print-bar-yes-label">Complete printed scrolls</span></button>
                <button type="button" class="cp-btn-outline cp-btn-sm" id="cp-print-bar-no" onclick="cpDismissPrintBar()">Not yet</button>
            </span>
            <button type="button" class="cp-print-bar-close" id="cp-print-bar-close" onclick="cpDismissPrintBar()" aria-label="Dismiss" data-tip="Dismiss" hidden>&times;</button>
        </div>
        <div class="cp-print-bar-skipped" id="cp-print-bar-skipped" hidden></div>
        <div class="cp-print-bar-note" id="cp-print-bar-note" hidden></div>
    </div>
    <?php endif; ?>

    <!-- Spreadsheet toolbar -->
    <div class="cp-list-toolbar">
        <span class="cp-list-toolbar-label"><i class="fas fa-th-large" style="margin-right:5px"></i>View</span>
        <div class="cp-density-seg" id="cp-density-seg" role="group" aria-label="Row density">
            <button type="button" data-density="cozy"        onclick="cpSetDensity('cozy')"        data-tip="Cozy — extra spacing"><i class="fas fa-bars"></i> Cozy</button>
            <button type="button" data-density="comfortable" onclick="cpSetDensity('comfortable')" data-tip="Comfortable — balanced spacing"><i class="fas fa-grip-lines"></i> Comfortable</button>
            <button type="button" data-density="compact"     onclick="cpSetDensity('compact')"     data-tip="Compact — dense rows"><i class="fas fa-minus"></i> Compact</button>
        </div>
        <button type="button" class="cp-btn-sm cp-btn-outline" id="cp-expand-all" onclick="cpToggleAllAwards()"><i class="fas fa-angle-double-down"></i> Expand all</button>
        <span class="cp-list-toolbar-spacer"></span>
        <?php if ($courtSt !== 'complete'):
            // Mirrors window.cpScrolleryCount(): Scrollery Print lines that aren't skipped.
            $_scrolleryN = 0;
            foreach ($courtAwards ?? [] as $_ca) {
                if (($_ca['Status'] ?? '') !== 'cancelled' && (int)($_ca['ScrollStatus'] ?? 0) === $cpScrolleryValue) $_scrolleryN++;
            }
        ?>
        <?php
            // A viewer who manages but cannot issue (host park of a Kingdom Court)
            // keeps the count but never the button; cpRefreshScrolleryButton leaves it.
            if (empty($CanIssueScrolls)) {
                $_scrolleryAttrs = ' disabled data-cannot-issue="1" data-tip="'
                    . (!empty($court['IsKingdomCourt'])
                        ? 'Kingdom Court scrolls are printed by kingdom officers.'
                        : 'Only officers who can issue awards for this park can print its scrolls.')
                    . '"';
            } else {
                $_scrolleryAttrs = $_scrolleryN ? '' : ' disabled data-tip="Set a scroll chip to Scrollery Print to add it here."';
            }
        ?>
        <button type="button" class="cp-btn-outline cp-btn-sm cp-scrollery-btn" id="cp-scrollery-print-btn" onclick="cpPrintScrollery()"<?= $_scrolleryAttrs ?>>
            <i class="fas fa-print" aria-hidden="true"></i><span>Print Scrollery scrolls (<span id="cp-scrollery-print-n"><?= $_scrolleryN ?></span>)</span>
        </button>
        <?php endif; ?>
        <span class="cp-list-toolbar-label" id="cp-list-toolbar-count"><?= count($courtAwards) ?> award<?= count($courtAwards) !== 1 ? 's' : '' ?></span>
    </div>

    <div class="cp-award-list<?= in_array($courtSt, ['published','complete']) ? ' cp-list-published' : '' ?>" id="cp-award-list">
        <!-- Column header -->
        <div class="cp-list-header cp-row-grid" id="cp-list-header">
            <div class="cp-hdr-order"></div>
            <div class="cp-hdr-num">#</div>
            <div class="cp-hdr-recipient">Recipient</div>
            <div class="cp-hdr-award">Award</div>
            <div class="cp-hdr-type">Type</div>
            <div class="cp-hdr-flags">Flags</div>
            <div class="cp-hdr-tracking">Scroll / Regalia</div>
            <div class="cp-hdr-status">Status</div>
            <div class="cp-hdr-chev"></div>
        </div>

        <?php if (empty($cpLines)): ?>
        <div class="cp-award-empty" id="cp-award-empty">
            <i class="fas fa-award" style="font-size:28px;opacity:.3;margin-bottom:10px;display:block"></i>
            No awards planned yet. Add from recommendations or create an ad-hoc entry.
        </div>
        <?php else: ?>
        <?php $_rowIndex = 0; foreach ($cpLines as $cpLine): ?>
        <?php if (isset($cpLine['CourtNoteId'])): $cnId = (int)$cpLine['CourtNoteId']; ?>
        <?php /* A note: a non-award line item. Mirrors the JS twin cpCnRowHtml. */ ?>
        <div class="cp-cn-row" id="cp-cn-<?= $cnId ?>" data-court-note-id="<?= $cnId ?>">
            <div class="cp-cn-main">
                <div class="cp-cell cp-cell-order">
                    <?php if ($courtSt === 'draft'): ?>
                    <span class="cp-award-drag" data-tip="Drag to reorder" aria-label="Drag to reorder"><i class="fas fa-grip-vertical"></i></span>
                    <?php endif; ?>
                    <div class="cp-reorder-btns">
                        <button class="cp-reorder-btn" data-tip="Move up" aria-label="Move note up" onclick="cpCnMove(<?= $cnId ?>,-1)">&#9650;</button>
                        <button class="cp-reorder-btn" data-tip="Move down" aria-label="Move note down" onclick="cpCnMove(<?= $cnId ?>,1)">&#9660;</button>
                    </div>
                </div>
                <div class="cp-cell cp-cn-mark" data-tip="Note — a line on the order that is not an award"><i class="fas fa-sticky-note"></i></div>
                <div class="cp-cn-body">
                    <div class="cp-cn-title"><?= htmlspecialchars($cpLine['Title']) ?></div>
                    <?php if ($cpLine['Details'] !== ''): ?><div class="cp-cn-details"><?= htmlspecialchars($cpLine['Details']) ?></div><?php endif; ?>
                    <?php if (!empty($cpLine['People'])): ?>
                    <div class="cp-cn-people"><i class="fas fa-user-friends" aria-hidden="true"></i>
                        <?php foreach ($cpLine['People'] as $cnP): ?><span class="cp-cn-person"><?= htmlspecialchars($cnP['Persona']) ?><?php if ($cnP['ParkAbbrev'] !== ''): ?> <span class="cp-cn-person-park"><?= htmlspecialchars($cnP['ParkAbbrev']) ?></span><?php endif; ?></span><?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="cp-cell cp-cell-type cp-cn-type"><span class="cp-type-note" data-tip="Note — a line on the order that is not an award, such as an announcement.">Note</span></div>
                <?php if ($courtSt !== 'complete'): ?>
                <div class="cp-cn-actions">
                    <button class="cp-cn-act" data-tip="Edit note" aria-label="Edit note" onclick="cpCnOpen(<?= $cnId ?>)"><i class="fas fa-pen"></i></button>
                    <button class="cp-cn-act cp-cn-act-danger" data-tip="Remove note" aria-label="Remove note" onclick="cpCnRemove(<?= $cnId ?>)"><i class="fas fa-trash"></i></button>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php continue; endif; $aw = $cpLine; $_rowIndex++; ?>
        <?php
            $ast  = $aw['Status'];
            // Cycle 2 MUST FIX 1: one string for BOTH guarded-row tooltips (Pass to Local
            // and Remove). It was duplicated inline, one copy htmlspecialchars()'d and one
            // not, so the escaped copy printed a literal "&mdash;" through
            // content: attr(data-tip). Literal em-dash character, hoisted so the two
            // tooltips on a row cannot diverge again. Mirrors the JS twin CP_GUARD_TIP.
            $cpGuardTip = "Already recorded in the player registry \u{2014} this line can no longer be removed from the court.";
            // Spec S2: Run mode shows a granted row as Given with an Undo, and hides the
            // "staged" vocabulary entirely — the row really is only staged underneath
            // (nothing reaches the permanent record until finalize), but the officer
            // running a live ceremony is told the award was given, which is what the
            // one-tap-confirmation flow promises. Plan mode keeps the explicit staged
            // framing. Display only: $ast stays the true lifecycle value.
            $adisp = ($ast === 'staged' && $courtMode === 'run') ? 'given' : $ast;
            $albl = $awardStatusLabel[$adisp] ?? $adisp;
            $aclr = $awardStatusColor[$adisp] ?? '#4a5568';
            $abg  = $awardStatusBg[$adisp]    ?? '#edf2f7';
            // Type badge: the award's kind (AwardGroup, Award::OptionGroupLabelFor), in
            // the same words as the By Type sort. cpTypeBadge() in the script mirrors it.
            [$typeClass, $typeLabel, $typeTip] = cp_type_badge($aw);
        ?>
        <div class="cp-award-row<?= $adisp === 'given' ? ' cp-granted' : ($adisp === 'cancelled' ? ' cp-skipped' : ($adisp === 'staged' ? ' cp-staged' : '')) ?> cp-aw-type-<?= $aw['IsTitle'] ? 'title' : ($aw['IsLadder'] ? 'ladder' : 'award') ?>"
             id="cp-aw-<?= (int)$aw['CourtAwardId'] ?>"
             data-court-award-id="<?= (int)$aw['CourtAwardId'] ?>"
             data-rowversion="<?= (int)($aw['RowVersion'] ?? 0) ?>"
             data-sort="<?= (int)$aw['SortOrder'] ?>">
            <div class="cp-award-row-main cp-row-grid" onclick="cpToggleAward(<?= (int)$aw['CourtAwardId'] ?>)">
                <div class="cp-cell cp-cell-order">
                    <?php if ($courtSt === 'draft'): ?>
                    <span class="cp-award-drag" data-tip="Drag to reorder" aria-label="Drag to reorder" onclick="event.stopPropagation()"><i class="fas fa-grip-vertical"></i></span>
                    <?php endif; ?>
                    <div class="cp-reorder-btns">
                        <button class="cp-reorder-btn" data-tip="Move up" aria-label="Move award up" onclick="event.stopPropagation();cpMoveAward(<?= (int)$aw['CourtAwardId'] ?>,-1)">&#9650;</button>
                        <button class="cp-reorder-btn" data-tip="Move down" aria-label="Move award down" onclick="event.stopPropagation();cpMoveAward(<?= (int)$aw['CourtAwardId'] ?>,1)">&#9660;</button>
                    </div>
                </div>
                <div class="cp-cell cp-cell-num"><?= $_rowIndex ?></div>
                <div class="cp-cell cp-cell-recipient cp-award-name">
                    <span class="cp-recipient-name"><?= htmlspecialchars($aw['Persona']) ?></span><?php if (!empty($aw['IsLegend'])): ?> <span class="legend-pill">Legend</span><?php endif; ?>
                    <?php if (!empty($aw['ParkAbbrev'])): ?><span class="cp-award-park"><?= htmlspecialchars($aw['ParkAbbrev']) ?></span><?php endif; ?>
                    <?php if (!empty($aw['Notes'])): ?><button class="cp-note-btn" data-note="<?= htmlspecialchars($aw['Notes']) ?>" onclick="event.stopPropagation();cpShowNote(this)" data-tip="View note" aria-label="View internal note"><i class="fas fa-comment-alt"></i></button><?php endif; ?>
                </div>
                <div class="cp-cell cp-cell-awardcol">
                    <div class="cp-cell-award">
                    <span class="cp-award-name-text"><?= htmlspecialchars($aw['AwardName']) ?></span>
                    <?php if ($aw['IsLadder'] && $aw['Rank'] > 0): ?><span class="ladder-rank cp-award-rank" data-lvl="<?= min((int)$aw['Rank'], 10) ?>">Rank <?= (int)$aw['Rank'] ?></span><?php elseif ($aw['IsLadder']): ?><span class="ladder-rank ladder-rank-unset cp-award-rank" data-tip="Ladder award — the rank is chosen when this line is granted.">Rank at grant</span><?php endif; ?>
                    </div>
                    <span class="cp-grantor-slot"></span>
                </div>
                <div class="cp-cell cp-cell-type">
                    <span class="<?= $typeClass ?>" data-tip="<?= htmlspecialchars($typeTip) ?>"><?= $typeLabel ?></span>
                </div>
                <div class="cp-cell cp-cell-flags cp-award-flags">
                    <?php if ($aw['PassToLocal']): ?><span class="cp-flag-local" data-tip="Pass to Local — this award will be handed down to the recipient's home park to grant at their court."><i class="fas fa-arrow-down"></i></span><?php endif; ?>
                    <?php if ($aw['RecommendationsId']): ?><span class="cp-flag-rec" data-tip="This award came from a submitted recommendation."><i class="fas fa-star"></i></span><?php endif; ?>
                </div>
                <div class="cp-cell cp-cell-tracking">
                    <?= cp_scroll_chip($aw['ScrollStatus'], $aw['CourtAwardId']) ?>
                    <span class="cp-rg-slot"></span>
                </div>
                <div class="cp-cell cp-cell-status">
                    <span class="cp-aw-badge" style="background:<?= $abg ?>;color:<?= $aclr ?>"><?= $albl ?></span>
                    <?php if ($courtSt === 'published' && $ast === 'staged'): ?>
                    <div class="cp-grant-actions" onclick="event.stopPropagation()">
                        <?php if ($courtMode === 'run'): ?>
                        <span class="cp-grant-static" style="font-size:12px;color:#276749;font-weight:700"><i class="fas fa-check-circle"></i> Given</span>
                        <button class="cp-btn-undo" onclick="cpUnstageAward(<?= (int)$aw['CourtAwardId'] ?>)" data-tip="Undo this grant"><i class="fas fa-undo"></i> Undo</button>
                        <?php else: ?>
                        <button class="cp-btn-undo" onclick="cpUnstageAward(<?= (int)$aw['CourtAwardId'] ?>)" data-tip="Un-stage — return to planned (nothing is recorded until finalize)"><i class="fas fa-undo"></i> Undo</button>
                        <?php endif; ?>
                    </div>
                    <?php elseif ($courtSt === 'published' && !in_array($ast, ['given','cancelled'])): ?>
                    <div class="cp-grant-actions" onclick="event.stopPropagation()">
                        <button class="cp-btn-grant" onclick="cpGrantAward(<?= (int)$aw['CourtAwardId'] ?>)"><i class="fas fa-check"></i> Grant</button>
                        <button class="cp-btn-skip" onclick="cpSkipAward(<?= (int)$aw['CourtAwardId'] ?>)"><i class="fas fa-forward"></i> Skip</button>
                    </div>
                    <?php elseif ($courtSt === 'published' && $ast === 'cancelled'): ?>
                    <!-- QW#7: inline un-skip returns a skipped row to planned (guarded server-side). -->
                    <div class="cp-grant-actions" onclick="event.stopPropagation()">
                        <span class="cp-grant-static" style="font-size:12px;color:#718096;font-weight:700"><i class="fas fa-forward"></i> Skipped</span>
                        <button class="cp-btn-unskip" onclick="cpUnskipAward(<?= (int)$aw['CourtAwardId'] ?>)" data-tip="Un-skip — return this award to planned" aria-label="Un-skip award, return to planned"><i class="fas fa-undo"></i> Un-skip</button>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="cp-cell cp-cell-chevron"><i class="fas fa-chevron-down"></i></div>
            </div>
            <div class="cp-award-row-expand" id="cp-aw-expand-<?= (int)$aw['CourtAwardId'] ?>">
                <div class="cp-expand-grid">
                    <div>
                        <?php
                        $pcRecReason = $aw['RecReason'] ?? '';
                        $pcSaved     = $aw['PublicComment'] ?? '';
                        $pcTriggered = $pcRecReason !== '' && $pcSaved === '';
                        $pcCaid      = (int)$aw['CourtAwardId'];
                        // Item 4 (round trip): public_comment_cleared is now a persisted
                        // column, so the officer's explicit "(Clear)" must come back on a
                        // reload instead of reverting to the untouched state. Render the
                        // cleared end-state the JS clear path produces — marker shown, rec
                        // hint hidden, hint buttons withdrawn, no rehydrating onfocus.
                        $pcCleared   = $pcTriggered && !empty($aw['PublicCommentCleared']);
                        // Monarchy Only rec: the reason is officer-only and is never the
                        // public citation, so none of the inherit/restore affordances exist.
                        $pcMonarchy  = !empty($aw['RecMonarchyOnly']);
                        ?>
                        <?php if ($pcMonarchy): ?>
                        <div class="cp-pc-label-row">
                            <span class="cp-expand-label" style="margin-bottom:0">Public Comment</span>
                        </div>
                        <?php /* data-rec-cleared carries the line's PERSISTED flag (the officer's
                                 own "(Clear)"), so a save posts it back unchanged. The hidden rec's
                                 reason is withheld by RecMonarchyOnly, never by forcing this flag:
                                 a forced 1 outlived an unhide and stopped the line inheriting. */ ?>
                        <div class="cp-pubcomment-wrap" id="cp-pcwrap-<?= $pcCaid ?>" data-rec-engaged="1" data-rec-cleared="<?= !empty($aw['PublicCommentCleared']) ? '1' : '0' ?>" data-rec-monarchy="1">
                            <div class="cp-fieldbox cp-fieldbox-public">
                                <textarea class="cp-notes-area" id="cp-pubcomment-<?= $pcCaid ?>"
                                          aria-label="Public comment (shown on the Court Report)"
                                          placeholder="Shown on the public Court Report…"><?= htmlspecialchars($pcSaved) ?></textarea>
                                <i class="fas fa-bullhorn cp-fieldbox-icon" aria-hidden="true"></i>
                            </div>
                            <div class="cp-pc-monarchy" id="cp-pc-monarchy-<?= $pcCaid ?>"><i class="fas fa-eye-slash" aria-hidden="true"></i> Monarchy Only recommendation &mdash; its reason is never published. Type a public comment above if you want one.<?php if ($pcRecReason !== ''): ?><div class="cp-pc-monarchy-reason">Officers only: <?= htmlspecialchars($pcRecReason) ?></div><?php else: ?><div class="cp-pc-monarchy-reason">Its reason is visible only to officers at the recommendation&rsquo;s level.</div><?php endif; ?></div>
                        </div>
                        <?php else: ?>
                        <div class="cp-pc-label-row">
                            <span class="cp-expand-label" style="margin-bottom:0">Public Comment</span>
                            <?php if ($pcTriggered && !$pcCleared): ?>
                            <button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(<?= $pcCaid ?>,'start')">(Start from Rec)</button>
                            <button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(<?= $pcCaid ?>,'clear')">(Clear)</button>
                            <?php endif; ?>
                        </div>
                        <div class="cp-pubcomment-wrap" id="cp-pcwrap-<?= $pcCaid ?>"
                             data-rec-engaged="<?= $pcCleared ? '1' : '0' ?>"
                             data-rec-cleared="<?= $pcCleared ? '1' : '0' ?>"
                             <?= $pcCleared ? 'data-rec-text="' . htmlspecialchars($pcRecReason) . '"' : '' ?>>
                            <?php /* see the .cp-rec-hint note in the stylesheet: the ghost text and
                                     the placeholder both paint on an empty textarea, so only one is emitted */ ?>
                            <div class="cp-fieldbox cp-fieldbox-public">
                                <textarea class="cp-notes-area" id="cp-pubcomment-<?= $pcCaid ?>"
                                          aria-label="Public comment (shown on the Court Report)"
                                          <?= ($pcTriggered && !$pcCleared) ? '' : 'placeholder="Shown on the public Court Report…"' ?><?= ($pcTriggered && !$pcCleared) ? ' onfocus="cpRecHintFocus(' . $pcCaid . ')"' : '' ?>><?= htmlspecialchars($pcSaved) ?></textarea>
                                <i class="fas fa-bullhorn cp-fieldbox-icon" aria-hidden="true"></i>
                            </div>
                            <?php if ($pcTriggered): ?>
                            <div class="cp-rec-hint" id="cp-rec-hint-<?= $pcCaid ?>"<?= $pcCleared ? ' style="display:none"' : '' ?>><?= htmlspecialchars($pcRecReason) ?></div>
                            <?php endif; ?>
                            <?php if ($pcCleared): ?>
                            <div class="cp-pc-cleared" id="cp-pc-cleared-<?= $pcCaid ?>"><i class="fas fa-eye-slash"></i> Marked as cleared &mdash; this row is flagged not to inherit the recommendation&rsquo;s wording. <button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(<?= $pcCaid ?>,'restore')">(Undo clear)</button></div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="cp-expand-label">Internal Notes</div>
                        <div class="cp-fieldbox cp-fieldbox-internal">
                            <textarea class="cp-notes-area cp-notes-internal" id="cp-notes-<?= (int)$aw['CourtAwardId'] ?>"
                                      aria-label="Internal notes (not public)"
                                      placeholder="Monarchy notes (not public)…"><?= htmlspecialchars($aw['Notes']) ?></textarea>
                            <i class="fas fa-eye-slash cp-fieldbox-icon" aria-hidden="true"></i>
                        </div>
                    </div>
                </div>
                <?php if (empty($court['IsKingdomCourt']) || $aw['RecommendationsId']): ?>
                <div class="cp-expand-ptl">
                        <?php if (!empty($court['IsKingdomCourt'])): ?>
                            <?php if ($aw['RecommendationsId']): ?>
                            <div class="cp-expand-label">Pass to Local</div>
                            <?php
                            // Item 13: both of this row's one-shot write actions are guarded
                            // server-side against a resolved ('given') row — pass-to-local goes
                            // through removeAward, which refuses. Dimming the row was never a
                            // gate: the button stayed live, the request still ran, and (finding
                            // 10) pass_award_to_local had already flagged the recommendation by
                            // the time the guard fired. Disable them, and say why.
                            // Gate on the REAL status, never $adisp: a 'staged' row DISPLAYS as
                            // Given in run mode but nothing is in the registry yet, removeAward
                            // still accepts it, and the officer can still Undo it.
                            $awLocked  = $ast === 'given';
                            $awLockTip = $cpGuardTip;
                            $awPtlTip  = 'Would you rather this award be given by their local park? Click here to remove from this Court and send to the local monarchy.';
                            ?>
                            <button type="button" class="cp-btn-sm cp-btn-outline cp-send-local-btn" style="margin-top:4px"
                                    data-cp-guarded="given" <?= $awLocked ? 'disabled' : '' ?>
                                    data-cp-tip-open="<?= htmlspecialchars($awPtlTip) ?>"
                                    data-tip="<?= $awLocked ? htmlspecialchars($awLockTip) : htmlspecialchars($awPtlTip) ?>"
                                    onclick="cpSendToLocal(<?= (int)$aw['CourtAwardId'] ?>)"><i class="fas fa-arrow-down"></i> Send to Local Park</button>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="cp-expand-label">Pass to Local</div>
                            <label class="cp-ptl-label" style="margin-top:4px">
                                <input type="checkbox" class="cp-ptl-check" id="cp-ptl-<?= (int)$aw['CourtAwardId'] ?>"
                                       <?= $aw['PassToLocal'] ? 'checked' : '' ?>>
                                <span style="font-size:13px;color:#4a5568">Kingdom approves — Park to give</span>
                            </label>
                        <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Scroll Maker -->
                <div class="cp-expand-grid" style="margin-top:8px">
                    <?php /* Hidden while the line is Scrollery Print: the system prints it, so
                             there is no maker (the server clears scroll_maker_id). */ ?>
                    <div class="cp-scroll-maker-field" id="cp-scroll-maker-field-<?= (int)$aw['CourtAwardId'] ?>"<?= (int)$aw['ScrollStatus'] === $cpScrolleryValue ? ' hidden' : '' ?>>
                        <div class="cp-expand-label">Scroll Maker</div>
                        <div style="position:relative">
                            <input type="text" id="cp-scroll-maker-text-<?= (int)$aw['CourtAwardId'] ?>"
                                   class="cp-maker-ac" data-drop="cp-scroll-drop-<?= (int)$aw['CourtAwardId'] ?>" data-hidden="cp-scroll-maker-id-<?= (int)$aw['CourtAwardId'] ?>"
                                   aria-label="Scroll maker — search by persona"
                                   placeholder="Search by persona…"
                                   value="<?= htmlspecialchars($aw['ScrollMakerPersona'] ?? '') ?>"
                                   autocomplete="off"
                                   style="width:100%;padding:5px 8px;border:1px solid #cbd5e0;border-radius:5px">
                            <input type="hidden" id="cp-scroll-maker-id-<?= (int)$aw['CourtAwardId'] ?>" value="<?= (int)($aw['ScrollMakerId'] ?? 0) ?>">
                            <div id="cp-scroll-drop-<?= (int)$aw['CourtAwardId'] ?>" class="cp-ac-dropdown" style="display:none;position:fixed;z-index:1000;background:#fff;border:1px solid #e2e8f0;border-radius:5px;box-shadow:0 4px 12px rgba(0,0,0,.12);max-height:200px;overflow-y:auto"></div>
                        </div>
                    </div>
                </div>
                <!-- The pieces of regalia: drawn by cpRgDraw() when the row is opened. -->
                <div class="cp-rg" id="cp-rg-<?= (int)$aw['CourtAwardId'] ?>" data-caid="<?= (int)$aw['CourtAwardId'] ?>"></div>

                <!-- Artisans -->
                <div style="margin-bottom:10px">
                    <div class="cp-expand-label" style="margin-bottom:6px">Contributing Artisans</div>
                    <?php // The rows are the same markup as cpArtisanRowHtml() in the script below — keep the two in step. ?>
                    <div id="cp-artisans-<?= (int)$aw['CourtAwardId'] ?>"><?php foreach ($aw['Artisans'] as $art): ?><div class="cp-artisan-row" id="cp-art-<?= (int)$art['CourtAwardArtisanId'] ?>"><i class="fas fa-paint-brush" style="color:#9f7aea"></i><strong><?= htmlspecialchars($art['Persona'] ?? '') ?></strong><?php if (!empty($art['IsLegend'])): ?> <span class="legend-pill">Legend</span><?php endif; ?><?php if ((string)($art['Contribution'] ?? '') !== ''): ?><span style="color:#718096">— <?= htmlspecialchars($art['Contribution']) ?></span><?php endif; ?><button class="cp-btn-danger-sm" data-tip="Remove artisan" aria-label="Remove artisan" onclick="cpRemoveArtisan(<?= (int)$art['CourtAwardArtisanId'] ?>)"><i class="fas fa-times"></i></button></div><?php endforeach; ?></div>
                    <button class="cp-btn-sm cp-btn-outline" style="margin-top:6px"
                            onclick="cpOpenArtisanModal(<?= (int)$aw['CourtAwardId'] ?>)">
                        <i class="fas fa-plus"></i> Add Artisan
                    </button>
                </div>

                <div class="cp-expand-actions">
                    <?php if (!empty($MoveTargets) && in_array($ast, ['planned', 'announced'], true)): ?>
                    <button type="button" class="cp-btn-sm cp-btn-outline cp-move-court-btn"
                            data-tip="Move this award to another court"
                            onclick="cpMoveToCourt(<?= (int)$aw['CourtAwardId'] ?>)">
                        <i class="fas fa-exchange-alt"></i> Move to Another Court
                    </button>
                    <?php endif; ?>
                    <button class="cp-btn-primary cp-btn-sm cp-row-save is-saved" onclick="cpSaveAward(<?= (int)$aw['CourtAwardId'] ?>)">
                        <i class="fas fa-check"></i> Saved
                    </button>
                    <button class="cp-btn-sm cp-btn-danger-inline"
                            data-cp-guarded="given" <?= $ast === 'given' ? 'disabled' : '' ?>
                            data-cp-tip-open="Remove this award line from the court"
                            data-tip="<?= $ast === 'given' ? htmlspecialchars($cpGuardTip) : 'Remove this award line from the court' ?>"
                            onclick="cpRemoveAward(<?= (int)$aw['CourtAwardId'] ?>)">
                        <i class="fas fa-trash"></i> Remove
                    </button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    </div><!-- /cp-panel-order -->

    <!-- Resource Planning panel: scrolls, regalia and artisans per line. Rendered by
         cpRpRender() from window.courtAwards only, so there is no PHP twin to drift. -->
    <div class="cp-view-panel" id="cp-panel-resources" role="tabpanel" aria-labelledby="cp-tab-resources"<?= $cpView === 'resources' ? '' : ' hidden' ?>>
        <p class="cp-rp-paused" id="cp-rp-paused" role="status" hidden><i class="fas fa-pause-circle" aria-hidden="true"></i> Live updates paused while a line is open on Order of Court.</p>
        <div class="cp-rp" id="cp-rp-root"></div>
    </div>

    </div><!-- /cp-main-content -->
</div><!-- /cp-body -->
</div><!-- /cp-page -->
<?php endif; // end error check ?>

<!-- Add from Recommendations Modal -->
<div class="cp-overlay" id="cp-rec-modal">
    <div class="cp-modal" style="max-width:660px" role="dialog" aria-modal="true" aria-labelledby="cp-rec-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-rec-modal-title"><i class="fas fa-star" style="color:#d69e2e;margin-right:8px"></i>Add from Recommendations</h3>
            <button class="cp-modal-close" onclick="cpCloseRecModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body" style="padding-bottom:8px">
            <div class="cp-rm-search-wrap">
                <i class="fas fa-search"></i>
                <input class="cp-rm-search" id="cp-rm-filter" type="text" placeholder="Filter by persona or award…" oninput="cpRmFilter()" autocomplete="off">
            </div>
            <div class="cp-rm-controls">
                <span class="cp-rm-sort-label">View:</span>
                <button class="cp-rm-view-btn active" data-view="open"     onclick="cpRmView('open')"     data-tip="Open recs ready to grant (hides already-qualified and snoozed)">Open</button>
                <button class="cp-rm-view-btn"        data-view="all"      onclick="cpRmView('all')"      data-tip="Every eligible rec for this kingdom/park">All</button>
                <button class="cp-rm-view-btn"        data-view="snoozed"  onclick="cpRmView('snoozed')"  data-tip="Recs the monarchy has set aside for this regnum">Snoozed</button>
                <button class="cp-rm-view-btn"        data-view="already"  onclick="cpRmView('already')"  data-tip="Player already has this award at or above the recommended rank">Already Has</button>
                <?php
                // Rank range (the Recs Manager's popover, filtered client-side here): only
                // worth showing when some pending rec is for a ladder award.
                $cpRecsHasLadder = false;
                foreach ($pendingRecs as $_r) { if (!empty($_r['IsLadderAward'])) { $cpRecsHasLadder = true; break; } }
                if ($cpRecsHasLadder): ?>
                <button type="button" class="cp-rm-view-btn cp-rkf-btn" id="cp-rkf-btn" onclick="cpRkfToggle()" aria-haspopup="dialog" aria-expanded="false" aria-controls="cp-rkf-pop" aria-label="Filter by rank: all ranks"><i class="fas fa-filter" aria-hidden="true"></i> Rank: <span id="cp-rkf-sum">All</span></button>
                <?php endif; ?>
            </div>
            <?php if ($cpRecsHasLadder): ?>
            <div class="rkf-root cp-rkf-wrap">
            <div class="rkf-pop" id="cp-rkf-pop" role="dialog" aria-label="Filter by rank" hidden>
                <div class="rkf-head">
                    <span class="rkf-title">Show ranks</span>
                    <span class="rkf-status" id="cp-rkf-status">All ranks</span>
                </div>
                <div class="rkf-stops" id="cp-rkf-stops" role="group" aria-label="Rank range: pick a start, then an end">
                    <span class="rkf-pill" id="cp-rkf-pill" aria-hidden="true" hidden></span>
                    <?php for ($st = 1; $st <= 10; $st++): ?>
                    <button type="button" class="rkf-stop" data-stop="<?= $st ?>" tabindex="<?= $st === 1 ? '0' : '-1' ?>"<?= $st === 10 ? ' aria-label="10 and above"' : '' ?>><span class="rkf-num"><?= $st === 10 ? '10+' : $st ?></span></button>
                    <?php endfor; ?>
                </div>
                <p class="rkf-hint" id="cp-rkf-hint" aria-live="polite">Tap a start rank, then an end rank.</p>
                <p class="cp-rkf-note">Non-ladder awards (knighthoods, titles&hellip;) always show.</p>
                <div class="rkf-foot">
                    <button type="button" class="cp-btn-outline cp-btn-sm" onclick="cpRkfReset()">Reset</button>
                    <button type="button" class="cp-btn-primary cp-btn-sm" onclick="cpRkfClose(true)">Done</button>
                </div>
            </div>
            </div>
            <?php endif; ?>
            <div class="cp-rm-controls">
                <span class="cp-rm-sort-label">Sort:</span>
                <button class="cp-rm-sort-btn active" id="cp-rm-s-az"   onclick="cpRmSort('az')"  >A → Z</button>
                <button class="cp-rm-sort-btn"        id="cp-rm-s-za"   onclick="cpRmSort('za')"  >Z → A</button>
                <button class="cp-rm-sort-btn"        id="cp-rm-s-old"  onclick="cpRmSort('old')" >Oldest First</button>
                <button class="cp-rm-sort-btn"        id="cp-rm-s-new"  onclick="cpRmSort('new')" >Newest First</button>
            </div>
            <div class="cp-rm-meta" id="cp-rm-meta"><?php
                $total      = count($pendingRecs);
                $alreadyQ   = count(array_filter($pendingRecs, fn($r) => !empty($r['AlreadyHas'])));
                $snoozedCt  = count(array_filter($pendingRecs, fn($r) => !empty($r['IsSnoozed'])));
                $open       = $total - $alreadyQ - $snoozedCt;
                echo '<strong>' . $open . '</strong> open'
                   . ' &nbsp;·&nbsp; ' . $alreadyQ . ' already has'
                   . ' &nbsp;·&nbsp; ' . $snoozedCt . ' snoozed';
            ?></div>
            <div class="cp-rm-list" id="cp-rec-list">
                <?php
                $avatarColors = ['#3182ce','#2f855a','#c05621','#6b46c1','#b7791f','#2c7a7b','#c53030','#276749','#553c9a','#2b6cb0'];
                foreach ($pendingRecs as $rec):
                    $alreadyHas    = !empty($rec['AlreadyHas']);
                    $isSnoozed     = !empty($rec['IsSnoozed']);
                    $isOnOther     = !empty($rec['IsOnOtherCourt']);
                    $coveredMaster = !empty($rec['CoveredByMaster']);
                    // Disable selection only when player already has the award (snoozed/other-court are still selectable).
                    $disabled      = $alreadyHas;
                    // Default-hidden if NOT in the "open" bucket (already-qualified or snoozed).
                    $defaultBucket = $alreadyHas ? 'already' : ($isSnoozed ? 'snoozed' : 'open');
                    $initial = mb_strtoupper(mb_substr($rec['Persona'], 0, 1));
                    $colorIdx = abs(crc32($rec['Persona'])) % count($avatarColors);
                    $avatarBg = $disabled ? '#a0aec0' : $avatarColors[$colorIdx];
                    $reason = $rec['Reason'] ? mb_substr($rec['Reason'], 0, 120) . (mb_strlen($rec['Reason']) > 120 ? '…' : '') : '';

                    // Age badge bucket (matches Kingdom Recs colors)
                    $d = (int)($rec['AgeDays'] ?? 0);
                    if      ($d < 1)   { $ageLbl = 'today'; $ageCls = 'cp-age-green'; }
                    elseif  ($d < 30)  { $ageLbl = $d . 'd';                            $ageCls = 'cp-age-green'; }
                    elseif  ($d < 90)  { $ageLbl = round($d/30) . 'mo';                 $ageCls = 'cp-age-yellow'; }
                    elseif  ($d < 180) { $ageLbl = round($d/30) . 'mo';                 $ageCls = 'cp-age-orange'; }
                    else               { $ageLbl = round($d/365) . 'y+';                $ageCls = 'cp-age-red'; }

                    // Already-qualified inline reason. NOT htmlspecialchars'd here --
                    // every use site escapes on output, and escaping twice turned a
                    // date's characters into entities.
                    $cantAddTip = '';
                    if ($alreadyHas) {
                        if ($coveredMaster) {
                            $qualifiedTip = 'Covered by a Master peerage';
                        } elseif ((int)($rec['CurrentRank'] ?? 0) > 0) {
                            $qualifiedTip = 'Held at Rank ' . (int)$rec['CurrentRank']
                                . (!empty($rec['CurrentRankDate']) ? ' since ' . $rec['CurrentRankDate'] : '');
                        } else {
                            $qualifiedTip = 'Already granted';
                        }
                        // The right-hand slot says what you cannot do; it has to carry the
                        // reason itself rather than leaning on the green pill beside it,
                        // because the two are read independently.
                        $cantAddTip = 'Cannot be added: ' . $qualifiedTip;
                    }
                ?>
                <div class="cp-rm-row<?= $disabled ? ' already' : '' ?><?= $isSnoozed ? ' cp-rm-snoozed' : '' ?>"
                     id="cp-rec-<?= (int)$rec['RecommendationsId'] ?>"
                     data-rec-id="<?= (int)$rec['RecommendationsId'] ?>"
                     data-mundane-id="<?= (int)$rec['MundaneId'] ?>"
                     data-ka-id="<?= (int)$rec['KingdomAwardId'] ?>"
                     data-rank="<?= (int)$rec['Rank'] ?>"
                     data-ladder="<?= !empty($rec['IsLadderAward']) ? '1' : '0' ?>"
                     data-persona="<?= htmlspecialchars($rec['Persona'], ENT_QUOTES) ?>"
                     data-award="<?= htmlspecialchars($rec['AwardName'], ENT_QUOTES) ?>"
                     data-date="<?= $rec['DateRecommended'] ? date('Y-m-d', strtotime($rec['DateRecommended'])) : '' ?>"
                     data-search="<?= htmlspecialchars(strtolower($rec['Persona'] . ' ' . $rec['AwardName']), ENT_QUOTES) ?>"
                     data-bucket="<?= $defaultBucket ?>"
                     data-already-has="<?= $alreadyHas ? '1' : '0' ?>"
                     data-snoozed="<?= $isSnoozed ? '1' : '0' ?>"
                     data-on-other-court="<?= $isOnOther ? '1' : '0' ?>"
                     onclick="<?= $disabled ? '' : 'cpToggleRec(this)' ?>">
                    <?php if (!$disabled): ?>
                    <button class="cp-rm-trash" data-tip="Already given out previously? No plans to award this? You can dismiss this rec." aria-label="Dismiss" onclick="event.stopPropagation();cpDismissRec(this,<?= (int)$rec['RecommendationsId'] ?>)"><i class="fas fa-trash-alt"></i></button>
                    <?php endif; ?>
                    <div class="cp-rm-avatar" style="background:<?= $avatarBg ?>"><?= htmlspecialchars($initial) ?></div>
                    <div class="cp-rm-main">
                        <div class="cp-rm-head">
                            <span class="cp-rm-persona"><?= htmlspecialchars($rec['Persona']) ?></span><?php if (!empty($rec['IsLegend'])): ?> <span class="legend-pill">Legend</span><?php endif; ?>
                            <?php if (!empty($rec['ParkAbbrev'])): ?><span class="cp-rm-park"><?= htmlspecialchars($rec['ParkAbbrev']) ?></span><?php endif; ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-award" data-tip="<?= htmlspecialchars($rec['AwardName']) ?>"><?= htmlspecialchars($rec['AwardName']) ?></span>
                            <?php if ($rec['IsLadder'] && $rec['Rank'] > 0): ?><span class="cp-rm-rank">Rank <?= (int)$rec['Rank'] ?></span><?php endif; ?>
                            <?php if ($rec['DateRecommended']): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-date"><?= date('M j, Y', strtotime($rec['DateRecommended'])) ?></span>
                            <span class="cp-rm-age-badge <?= $ageCls ?>" data-tip="Age of this recommendation"><?= $ageLbl ?></span>
                            <?php endif; ?>
                            <?php if (!empty($rec['SecondsCount'])): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-seconds" data-tip="<?= (int)$rec['SecondsCount'] ?> supporting <?= (int)$rec['SecondsCount'] === 1 ? 'second' : 'seconds' ?>"><i class="fas fa-thumbs-up"></i><?= (int)$rec['SecondsCount'] ?></span>
                            <?php endif; ?>
                            <?php if ((int)($rec['SupportCount'] ?? 1) > 1): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-seconds" data-tip="<?= (int)$rec['SupportCount'] ?> separate people recommended this same award. Adding it once records the honor once."><i class="fas fa-users"></i><?= (int)$rec['SupportCount'] ?> recs</span>
                            <?php endif; ?>
                            <?php if ($isOnOther): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-onother" data-tip="This recommendation is on another court plan"><i class="fas fa-scroll"></i> On another court</span>
                            <?php endif; ?>
                            <?php if ($alreadyHas): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-qualified" data-tip="<?= htmlspecialchars($qualifiedTip) ?>"><i class="fas fa-check-circle"></i> <?= $coveredMaster ? 'Covered by Master' : 'Already has' ?></span>
                            <?php endif; ?>
                            <?php if ($isSnoozed): ?>
                            <span class="cp-rm-sep">&middot;</span>
                            <span class="cp-rm-snooze-chip" data-tip="Snoozed for the current regnum"><i class="fas fa-bell-slash"></i> Snoozed</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($reason): ?>
                        <div class="cp-rm-reason"><?= htmlspecialchars($reason) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="cp-rm-right">
                        <?php if ($alreadyHas): ?>
                        <?php /* "Can't add", not "Already Has": this slot replaces the selection
                                 checkmark and answers "can I tick this?". The green .cp-rm-qualified
                                 pill to its left already states that the player holds the honour, so
                                 repeating it here said the same thing twice in two colours. */ ?>
                        <span class="cp-rm-in-plan cp-rm-cantadd" role="img" data-tip="<?= htmlspecialchars($cantAddTip) ?>" aria-label="<?= htmlspecialchars($cantAddTip) ?>"><i class="fas fa-ban"></i></span>
                        <?php else: ?>
                        <div class="cp-rm-check"><i class="fas fa-check"></i></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="cp-rm-empty" id="cp-rm-empty" style="display:none">No recommendations match your filter.</div>
            </div>
            <div class="cp-error" id="cp-rec-error" style="margin-top:10px"></div>
        </div>
        <div class="cp-modal-footer" style="align-items:center">
            <button class="cp-btn-outline" onclick="cpCloseRecModal()">Cancel</button>
            <button class="cp-btn-primary" id="cp-rm-add-btn" onclick="cpSubmitRecs()" disabled>
                <i class="fas fa-plus"></i> <span id="cp-rm-add-label">Add Selected</span>
            </button>
        </div>
    </div>
</div>

<!-- Add Ad-hoc Award Modal -->
<div class="cp-overlay" id="cp-adhoc-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-adhoc-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-adhoc-modal-title"><i class="fas fa-award" style="margin-right:8px;color:#4a5568"></i>Add Award to Court</h3>
            <button class="cp-modal-close" onclick="cpCloseAdhocModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <div class="cp-field">
                <label for="cp-adhoc-persona">Recipient <span style="color:#e53e3e">*</span></label>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-adhoc-persona" placeholder="Search player name…" autocomplete="off" aria-required="true" oninput="cpAcSearch(this,'cp-adhoc-ac','cp-adhoc-mundane-id',cpAdhocRecipientPicked,true)">
                    <div class="cp-ac-dropdown" id="cp-adhoc-ac"></div>
                </div>
                <input type="hidden" id="cp-adhoc-mundane-id">
            </div>
            <div class="cp-field">
                <label for="cp-adhoc-award-search" id="cp-adhoc-award-label">Award <span style="color:#e53e3e">*</span></label>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-adhoc-award-search" placeholder="Search awards &amp; titles…" autocomplete="off" aria-required="true" data-ladder="0" oninput="cpAwardSearch()" onfocus="cpAwardSearch()">
                    <div class="cp-ac-dropdown" id="cp-adhoc-award-ac"></div>
                </div>
                <input type="hidden" id="cp-adhoc-award-id">
            </div>
            <div class="cp-field" id="cp-adhoc-rank-wrap" style="display:none">
                <label>Rank <span id="cp-adhoc-rank-hint" style="color:#a0aec0;font-weight:400;font-size:11px;text-transform:none;letter-spacing:0">— select the rank being awarded</span></label>
                <div class="cp-rank-pills" id="cp-adhoc-rank-pills"></div>
                <input type="hidden" id="cp-adhoc-rank-val" value="">
            </div>
            <div class="cp-field">
                <label for="cp-adhoc-pubcomment">Public Comment</label>
                <div class="cp-fieldbox cp-fieldbox-public">
                    <textarea id="cp-adhoc-pubcomment" rows="3" placeholder="Shown on the public Court Report…" style="width:100%;border:1px solid #cbd5e0;border-radius:5px;resize:vertical;box-sizing:border-box"></textarea>
                    <i class="fas fa-bullhorn cp-fieldbox-icon" aria-hidden="true"></i>
                </div>
            </div>
            <div class="cp-field">
                <label for="cp-adhoc-notes">Internal Notes</label>
                <div class="cp-fieldbox cp-fieldbox-internal">
                    <textarea id="cp-adhoc-notes" rows="3" placeholder="Monarchy notes (not public)…" style="width:100%;border:1px solid #cbd5e0;border-radius:5px;resize:vertical;box-sizing:border-box"></textarea>
                    <i class="fas fa-eye-slash cp-fieldbox-icon" aria-hidden="true"></i>
                </div>
            </div>
            <label class="cp-ptl-label" style="font-size:13px;color:#4a5568;margin-bottom:12px">
                <input type="checkbox" class="cp-ptl-check" id="cp-adhoc-ptl">
                Pass to Local (Kingdom approves, Park to give)
            </label>
            <div class="cp-error" id="cp-adhoc-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseAdhocModal()">Cancel</button>
            <button class="cp-btn-primary" id="cp-adhoc-save" onclick="cpSubmitAdhoc()">
                <i class="fas fa-plus"></i> Add to Plan
            </button>
        </div>
    </div>
</div>

<!-- Edit Court Details Modal (spec 0.1) -->
<div class="cp-overlay" id="cp-courtmeta-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-courtmeta-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-courtmeta-modal-title"><i class="fas fa-pen" style="margin-right:8px;color:#4a5568"></i>Edit Court Details</h3>
            <button class="cp-modal-close" onclick="cpCloseCourtMetaModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <div class="cp-field">
                <label for="cp-cm-name">Court Name <span style="color:#e53e3e">*</span></label>
                <input type="text" id="cp-cm-name" placeholder="Summer Coronation Court, Crown Quals Court…" autocomplete="off">
            </div>
            <?php if (!empty($CanSetIssuedBy)): ?>
            <div class="cp-field">
                <label id="cp-cm-issued-label">Court Type <span class="cp-optional">— who gives these awards</span></label>
                <div class="cp-script-density" id="cp-cm-issued-by" role="radiogroup" aria-labelledby="cp-cm-issued-label">
                    <button type="button" role="radio" data-issued="kingdom" onclick="cpSetCourtIssuedBy('kingdom')">Kingdom Court</button>
                    <button type="button" role="radio" data-issued="local" onclick="cpSetCourtIssuedBy('local')">Local Court</button>
                </div>
            </div>
            <?php endif; ?>
            <div class="cp-field">
                <label for="cp-cm-date">Date</label>
                <input type="text" id="cp-cm-date" placeholder="Select a date…" autocomplete="off">
            </div>
            <?php if (!empty($upcomingEvents)): ?>
            <div class="cp-field" id="cp-cm-event-wrap">
                <label for="cp-cm-event">Link to Event (optional)</label>
                <select id="cp-cm-event">
                    <option value="0" data-start="">&mdash; None &mdash;</option>
                    <?php foreach ($upcomingEvents as $ev): ?>
                    <option value="<?= (int)$ev['EventCalendarDetailId'] ?>" data-start="<?= $ev['EventStart'] ? date('Y-m-d', strtotime($ev['EventStart'])) : '' ?>">
                        <?= htmlspecialchars($ev['Name']) ?><?= $ev['EventStart'] ? ' (' . date('M j', strtotime($ev['EventStart'])) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="cp-field">
                <label for="cp-cm-recorder-text">Recorder <span style="font-weight:400;color:#a0aec0">— who records this court's grants; defaults to the Prime Minister</span></label>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-cm-recorder-text" placeholder="Search player name…" autocomplete="off"
                           oninput="cpAcSearch(this,'cp-cm-recorder-ac','cp-cm-recorder-id')">
                    <div class="cp-ac-dropdown" id="cp-cm-recorder-ac"></div>
                </div>
                <input type="hidden" id="cp-cm-recorder-id">
            </div>
            <div class="cp-error" id="cp-cm-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseCourtMetaModal()">Cancel</button>
            <button class="cp-btn-primary" id="cp-cm-save" onclick="cpSubmitCourtMeta()">
                <i class="fas fa-check"></i> Save Changes
            </button>
        </div>
    </div>
</div>

<!-- Choose Grantor Modal — one for the court and for a single award -->
<div class="cp-overlay" id="cp-grantor-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-grantor-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-grantor-modal-title"><i class="fas fa-hand-holding-heart" style="color:#b83280;margin-right:8px"></i><span id="cp-grantor-title-text"></span></h3>
            <button class="cp-modal-close" onclick="cpCloseGrantorModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <p id="cp-grantor-for" style="margin:0 0 12px;font-size:13px"></p>
            <div id="cp-grantor-groups"></div>
            <div class="cp-field">
                <label for="cp-grantor-text">Other</label>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-grantor-text" placeholder="Search for any player…" autocomplete="off" oninput="cpGrantorSearchInput(this)">
                    <div class="cp-ac-dropdown" id="cp-grantor-ac"></div>
                </div>
                <input type="hidden" id="cp-grantor-id">
            </div>
            <div class="cp-error" id="cp-grantor-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseGrantorModal()">Cancel</button>
            <button class="cp-btn-primary" id="cp-grantor-save" onclick="cpSubmitGrantor()"><i class="fas fa-check"></i> Save</button>
        </div>
    </div>
</div>

<!-- Add Artisan Modal -->
<div class="cp-overlay" id="cp-artisan-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-artisan-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-artisan-modal-title"><i class="fas fa-paint-brush" style="color:#9f7aea;margin-right:8px"></i>Add Artisan</h3>
            <button class="cp-modal-close" onclick="cpCloseArtisanModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <div class="cp-field">
                <label for="cp-art-persona">Artisan <span style="color:#e53e3e">*</span></label>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-art-persona" placeholder="Search player name…" autocomplete="off" aria-required="true" oninput="cpAcSearch(this,'cp-art-ac','cp-art-mundane-id',null,true)">
                    <div class="cp-ac-dropdown" id="cp-art-ac"></div>
                </div>
                <input type="hidden" id="cp-art-mundane-id">
            </div>
            <div class="cp-field">
                <label for="cp-art-contribution">Contribution</label>
                <input type="text" id="cp-art-contribution" placeholder="What they made or contributed…" autocomplete="off">
            </div>
            <div class="cp-error" id="cp-art-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseArtisanModal()">Cancel</button>
            <button class="cp-btn-primary" onclick="cpSubmitArtisan()">
                <i class="fas fa-plus"></i> Add
            </button>
        </div>
    </div>
</div>

<!-- Add / Edit Note Modal — a non-award line item on the running order -->
<div class="cp-overlay" id="cp-cn-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-cn-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-cn-modal-title"><i class="fas fa-sticky-note" style="margin-right:8px;color:#4a5568"></i><span id="cp-cn-modal-title-text">Add Note to Court</span></h3>
            <button class="cp-modal-close" onclick="cpCnClose()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <div class="cp-field">
                <label for="cp-cn-title">Note Title <span style="color:#e53e3e">*</span></label>
                <input type="text" id="cp-cn-title" maxlength="150" placeholder="Autocrat announcements, officer changeover…" autocomplete="off" aria-required="true">
            </div>
            <div class="cp-field">
                <label for="cp-cn-details">Note Details</label>
                <textarea id="cp-cn-details" rows="4" placeholder="What happens at this point in court…"></textarea>
            </div>
            <?php /* Who the note is about — the outgoing and incoming champion, the autocrat.
                     Picked people show as pills inside the box; the search is the planner's
                     own (cpAcSearch), so it floats this kingdom's players to the top. */ ?>
            <div class="cp-field">
                <label for="cp-cn-person">Associated Person(s) <span class="cp-optional">(optional)</span></label>
                <div class="cp-cn-people-box" onclick="if(event.target===this)document.getElementById('cp-cn-person').focus()">
                    <span class="cp-cn-pills" id="cp-cn-pills"></span>
                    <span class="cp-ac-wrap cp-cn-person-wrap">
                        <input type="text" id="cp-cn-person" placeholder="Search player name…" autocomplete="off"
                               oninput="cpAcSearch(this,'cp-cn-person-ac','cp-cn-person-id',cpCnAddPerson,true)"
                               onkeydown="cpCnPersonKey(event)">
                        <div class="cp-ac-dropdown" id="cp-cn-person-ac"></div>
                    </span>
                </div>
                <input type="hidden" id="cp-cn-person-id">
            </div>
            <div class="cp-error" id="cp-cn-error"></div>
        </div>
        <div class="cp-modal-footer cp-cn-footer">
            <button class="cp-btn-primary cp-cn-add" onclick="cpCnSubmit('top')"><i class="fas fa-arrow-up"></i> Add to Top</button>
            <button class="cp-btn-primary cp-cn-add" onclick="cpCnSubmit('bottom')"><i class="fas fa-arrow-down"></i> Add to Bottom</button>
            <button class="cp-btn-primary" id="cp-cn-save" onclick="cpCnSubmit()"><i class="fas fa-save"></i> Save</button>
            <button class="cp-btn-outline" onclick="cpCnClose()">Cancel</button>
        </div>
    </div>
</div>

<!-- Grant Award Modal (stage on confirm — spec §6.1) -->
<div class="cp-overlay" id="cp-grant-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-grant-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-grant-modal-title"><i class="fas fa-check-circle" style="margin-right:8px;color:#276749"></i>Grant Award</h3>
            <button class="cp-modal-close" onclick="cpCloseGrantModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <input type="hidden" id="cp-grant-caid">
            <div class="cp-field">
                <label>Recipient</label>
                <div class="cp-grant-ro">
                    <div id="cp-grant-recipient"></div>
                    <div class="cp-grant-ro-award" id="cp-grant-award"></div>
                </div>
            </div>
            <!-- Rank gets its own full-width row: ten pills do not fit in half the
                 modal, and the ad-hoc Add Award modal already lays it out this way. -->
            <div class="cp-field" id="cp-grant-rank-wrap">
                <label>Rank <span id="cp-grant-rank-hint" style="color:#a0aec0;font-weight:400;font-size:11px;text-transform:none;letter-spacing:0">&mdash; select the rank being awarded</span></label>
                <div class="cp-rank-pills" id="cp-grant-rank-pills"></div>
                <!-- Informational only. Fires when the recipient holds the same ladder
                     in another kingdom (e.g. a principality's own row vs its parent's).
                     It suggests nothing and changes no default -- the officer decides. -->
                <div class="cp-grant-related" id="cp-grant-rank-related" style="display:none"></div>
                <!-- Kept as #cp-grant-rank so cpSubmitGrant reads the value exactly as
                     it did when this was a number input. -->
                <input type="hidden" id="cp-grant-rank" value="1">
            </div>
            <div class="cp-field">
                <label for="cp-grant-date">Date</label>
                <input type="text" id="cp-grant-date" readonly>
            </div>
            <div class="cp-field">
                <label for="cp-grant-giver-text">Given By <span style="color:#e53e3e">*</span></label>
                <div class="cp-giver-pills" id="cp-grant-giver-pills"></div>
                <div class="cp-ac-wrap">
                    <input type="text" id="cp-grant-giver-text" placeholder="Search for another giver…" autocomplete="off"
                           aria-required="true" oninput="cpGiverSearchInput(this)">
                    <div class="cp-ac-dropdown" id="cp-grant-giver-ac"></div>
                </div>
                <input type="hidden" id="cp-grant-giver-id">
            </div>
            <div class="cp-field">
                <label for="cp-grant-reason">Reason / Citation</label>
                <div class="cp-fieldbox cp-fieldbox-public">
                    <textarea id="cp-grant-reason" rows="3" placeholder="Citation shown on the public Court Report…" style="width:100%;border:1px solid #cbd5e0;border-radius:5px;resize:vertical;box-sizing:border-box"></textarea>
                    <i class="fas fa-bullhorn cp-fieldbox-icon" aria-hidden="true"></i>
                </div>
            </div>
            <div class="cp-error" id="cp-grant-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseGrantModal()">Cancel</button>
            <button class="cp-btn-primary" id="cp-grant-confirm" onclick="cpGrantConfirm()" style="background:#276749">
                <i class="fas fa-check"></i> Stage Grant
            </button>
        </div>
    </div>
</div>

<!-- Publish choice: Run vs Plan (spec §5.2) -->
<div class="cp-overlay" id="cp-publish-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-publish-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-publish-modal-title"><i class="fas fa-bullhorn" style="margin-right:8px;color:#2b6cb0"></i>Publish Court</h3>
            <button class="cp-modal-close" onclick="cpClosePublishModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <p class="cp-modal-lead">How will this court be run? You can switch modes at any time after publishing.</p>
            <div class="cp-complete-opts">
                <div class="cp-complete-opt cp-co-run" onclick="cpDoPublish('run')">
                    <i class="fas fa-bullhorn"></i>
                    <div>
                        <div class="cp-co-title">Run at Court</div>
                        <div class="cp-co-desc">Live ceremony — grant or skip each award as the herald calls it. Multiple officers can run court together and stay in sync automatically.</div>
                    </div>
                </div>
                <div class="cp-complete-opt cp-co-plan" onclick="cpDoPublish('plan')">
                    <i class="fas fa-clipboard-list"></i>
                    <div>
                        <div class="cp-co-title">Lock as Plan</div>
                        <div class="cp-co-desc">Print the order of court now; a different officer records the grants later with one bulk action.</div>
                    </div>
                </div>
            </div>
            <div class="cp-error" id="cp-publish-error" style="margin-top:10px"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpClosePublishModal()">Cancel</button>
        </div>
    </div>
</div>

<!-- Complete-court modal (spec §6.6) -->
<div class="cp-overlay" id="cp-complete-modal">
    <div class="cp-modal cp-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cp-complete-modal-title">
        <div class="cp-modal-header">
            <h3 id="cp-complete-modal-title"><i class="fas fa-stamp" style="margin-right:8px;color:#276749"></i>Complete Court</h3>
            <button class="cp-modal-close" onclick="cpCloseCompleteModal()" aria-label="Close">&times;</button>
        </div>
        <div class="cp-modal-body">
            <p class="cp-modal-lead" id="cp-complete-lead"></p>
            <div class="cp-complete-opts" id="cp-complete-opts"></div>
            <div class="cp-complete-fail" id="cp-complete-fail"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseCompleteModal()">Go Back</button>
        </div>
    </div>
</div>

<div id="cp-note-popup" style="position:fixed">
    <div id="cp-note-popup-header">
        <span id="cp-note-popup-title">Monarchy Note</span>
        <button id="cp-note-popup-close" onclick="cpDismissNote()" data-tip="Close" aria-label="Close note">&times;</button>
    </div>
    <span id="cp-note-popup-text"></span>
</div>

<script>
// The one tracking-status definition (Court::trackingStatusDefinitions, display order),
// the same data the PHP cp_track_* helpers read. cpTrackDef/cpTrackLabel/CP_TRACK_STATES
// and every count, sheet and picker below derive from it. A failed encode emits an empty
// definition rather than "= ;", so the script still parses.
window.CP_TRACK_DEF = <?= json_encode(cp_track_def(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{"scroll":[],"regalia":[]}' ?>;
// Every piece of regalia, {Piece, Name, Label, Group, Common}, for the drop-downs.
window.CP_RG_PIECES = <?= json_encode($RegaliaPieces ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]' ?>;
</script>
<script>
(function() {
    var uir      = '<?= UIR ?>';
    var courtId     = <?= (int)($court['CourtId'] ?? 0) ?>;
    var courtIsKingdom = <?= !empty($court['IsKingdomCourt']) ? 'true' : 'false' ?>;
    // Server-decided (Court::canIssueForCourt); CourtAjax enforces it on every grant.
    var cpCanIssueAwards = <?= $canIssueAwards ? 'true' : 'false' ?>;
    var CP_NOT_ISSUER_MSG = 'This is a Kingdom Court: its awards are granted and finalized by kingdom officers.';
    var kidId       = <?= (int)($court['KingdomId'] ?? 0) ?>;

    // Config for the shared scoped player-search autocomplete (court-planner.js).
    // Read at call time, so this can be set anywhere before the first keystroke.
    window.cpAcConfig = { uir: uir, kingdomId: kidId };
    var courtStatus = <?= json_encode($court['Status'] ?? 'draft') ?>;
    var courtAwards = window.courtAwards = <?= json_encode($courtAwards) ?>;
    // Non-award line items. They share the running order with courtAwards (one
    // SortOrder number space) but never enter the grant pipeline.
    var courtNotes  = window.courtNotes  = <?= json_encode($courtNotes) ?>;
    var courtMeta   = window.courtMeta   = {
        name: <?= json_encode($court['Name'] ?? '') ?>,
        date: <?= json_encode($court['CourtDate'] ?? '') ?>,
        heldBeforeToday: <?= json_encode(!empty($court['HeldBeforeToday'])) ?>,
        eventId: <?= (int)($court['EventCalendarDetailId'] ?? 0) ?>,
        eventName: <?= json_encode($court['EventName'] ?? '') ?>,
        recorderId: <?= (int)($court['RecorderMundaneId'] ?? 0) ?>,
        recorderPersona: <?= json_encode($court['RecorderPersona'] ?? '') ?>,
        issuedBy: <?= json_encode($court['IssuedBy'] ?? 'local') ?>
    };
    var currentArtisanCourtAwardId = 0;

    // Ad-hoc "Add Award to Court" picker options (typeable autocomplete). Emitted
    // once from Model_Award::fetch_award_option_groups() — the SAME grouping the
    // player Add Award modal uses. Flattened to {id,name,ladder,title,group},
    // preserving canonical group + within-group order; the search renders these
    // under .cp-ac-group headers per the modal's mode (award vs title).
    var cpAwardOptions = <?= json_encode((function ($groups, $pseudoIds) {
        $flat = [];
        foreach (($groups ?? []) as $g) {
            foreach (($g['options'] ?? []) as $o) {
                $flat[] = [
                    'id'     => (int)$o['KingdomAwardId'],
                    // The ledger's held-rank map is keyed by the BASE award_id for
                    // ordinary awards, so the pill painter needs both ids.
                    'awardId' => (int)($o['AwardId'] ?? 0),
                    // Kingdom-original ladders are keyed "k<KingdomAwardId>" in the
                    // held-rank map instead. Membership of the pseudo-ladder list is
                    // the only reliable test: most carry AwardId 94 ("Custom Award"),
                    // NOT 0, so awardId alone would read a stranger's Custom Award rank.
                    'pseudo' => in_array((int)$o['KingdomAwardId'], $pseudoIds, true),
                    'name'   => $o['Name'],
                    'ladder' => (bool)$o['IsLadder'],
                    'title'  => (bool)$o['IsTitle'],
                    'group'  => $g['label'],
                ];
            }
        }
        return $flat;
    })($awardOpts, is_array($PseudoLadderKingdomAwardIds ?? null) ? $PseudoLadderKingdomAwardIds : [])) ?>;
    // Kingdom-original ladder ids. The Grant modal needs these to pick the right
    // key into the held-ranks map: those awards are keyed "k<KingdomAwardId>", and
    // membership of this list is the only reliable test -- most of them carry
    // AwardId 94 ("Custom Award"), so "has no catalog row" does not identify them.
    var cpPseudoLadderIds = <?= json_encode(array_map('intval', is_array($PseudoLadderKingdomAwardIds ?? null) ? $PseudoLadderKingdomAwardIds : [])) ?>;
    // kaid -> {Slug, Name, Kingdom} for the same awards, so the Grant modal can say
    // what the recipient holds on the equivalent ladder elsewhere.
    var cpPseudoLadderInfo = <?= json_encode(is_array($PseudoLadderSiblings ?? null) ? $PseudoLadderSiblings : (object)[]) ?>;
    // Group sets per modal mode, in canonical display order (skip-empty at render).
    var CP_AWARD_GROUPS = ['Ladder Awards', 'Other', 'Custom Award'];
    var CP_TITLE_GROUPS = ['Knighthoods', 'Masterhoods', 'Paragons', 'Noble Titles', 'Associate Titles', 'Custom Title'];

    // ---- Stage/finalize planner state (spec §6) ----
    var cpGiverOptions = window.cpGiverOptions = <?= json_encode($giverOptions) ?>;
    var cpMode         = window.cpMode         = <?= json_encode($courtMode) ?>;
    var cpStagedCount  = window.cpStagedCount  = <?= (int)$stagedCount ?>;
    <?php /* No cpPrevSkipped dump: nothing in the client read it, and it carried the
             previous court's raw rows. The banner above uses count($prevSkipped). */ ?>
    var cpStateVersion = <?= json_encode($stateVersion) ?>;
    // Human-readable court date for the grant modal (F j, Y).
    var cpCourtDateHuman = <?= json_encode($court['CourtDate'] ? date('F j, Y', strtotime($court['CourtDate'])) : '') ?>;

    // Per-status badge appearance, mirrored from the PHP $awardStatus* maps.
    var CP_AW_BADGE = {
        planned:   { bg: '#edf2f7', color: '#4a5568', label: 'Planned' },
        announced: { bg: '#ebf8ff', color: '#2b6cb0', label: 'Announced' },
        staged:    { bg: '#fffbeb', color: '#b7791f', label: 'Staged' },
        given:     { bg: '#f0fff4', color: '#276749', label: 'Given' },
        cancelled: { bg: '#fff5f5', color: '#c53030', label: 'Skipped' }
    };

    // Spec S2 display mapping, mirroring the PHP above: in Run mode a 'staged' row
    // reads as Given. The underlying status is untouched — Undo still un-stages, and
    // nothing reaches the permanent record until finalize.
    function cpDisplayStatus(status) {
        return (status === 'staged' && cpMode === 'run') ? 'given' : status;
    }

    // ---- Utilities ----
    function esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    window.esc = esc;
    // cpTrackLabel (defined below) is the single source of scroll/regalia status
    // labels; the Court Packet sheet builders live outside this IIFE (see below)
    // and need it too — export rather than duplicate the status-label mapping.
    window.cpTrackLabel = cpTrackLabel;
    // The Court Packet sheet builders (cpSheetChrome et al.) live outside this
    // IIFE and need the court id for the print-stamp footer + mark_printed POST.
    window.courtId = courtId;
    function gid(id) { return document.getElementById(id); }

    // Transient error toast — the shared failure surface for AJAX/network problems.
    function cpGlobalError(msg) {
        var t = document.createElement('div');
        t.className = 'cp-toast';
        // QW#8: errors are assertive so screen readers announce them immediately.
        t.setAttribute('role', 'alert');
        t.setAttribute('aria-live', 'assertive');
        t.textContent = msg || 'Something went wrong. Please try again.';
        document.body.appendChild(t);
        setTimeout(function() { t.remove(); }, 5000);
    }
    window.cpGlobalError = cpGlobalError;

    // ---- Non-blocking dialogs (no native alert()/confirm()/prompt() anywhere) ----
    // cpAlert/cpConfirm are now thin aliases over the app-wide orkAlert/orkConfirm in
    // orkui.js — one implementation (Promise-returning, focus-trapping, focus-restoring)
    // instead of the three hand-rolled copies this module and the Recs Manager grew, and
    // it makes the house rule greppable: `confirm(` with no ork/cp prefix is a violation.
    // The tnConfirm and cpFallbackConfirm branches below stay as a defensive ladder —
    // this page must never lose its confirm dialog because orkui.js is stale in a cache.
    function cpAlert(msg, title) {
        if (typeof window.orkAlert === 'function') { window.orkAlert({ title: title || 'Court Planner', body: msg, confirmLabel: 'OK' }); return; }
        if (typeof tnConfirm === 'function') tnConfirm({ title: title || 'Court Planner', body: msg, confirmLabel: 'OK' });
        else cpGlobalError(msg);
    }
    window.cpAlert = cpAlert;

    function cpConfirm(opts) {
        opts = opts || {};
        if (typeof window.orkConfirm === 'function') {
            // orkConfirm resolves true/false; every call site here passes an onConfirm
            // callback, so the two shapes are bridged once, here, instead of at ~20 sites.
            // onConfirm is withheld from the options handed over so a shared helper that
            // also honours it cannot fire the callback twice.
            var passed = {};
            Object.keys(opts).forEach(function(k) { if (k !== 'onConfirm') passed[k] = opts[k]; });
            var p = window.orkConfirm(passed);
            if (p && typeof p.then === 'function') {
                p.then(function(ok) { if (ok && typeof opts.onConfirm === 'function') opts.onConfirm(); });
            }
            return p;
        }
        if (typeof tnConfirm === 'function') tnConfirm(opts);
        else cpFallbackConfirm(opts);
    }

    // QW#9: non-blocking confirm used when tnConfirm isn't loaded on this page. Native
    // confirm() freezes the in-app browser, so we build a lightweight overlay dialog that
    // reuses the .cp-overlay/.cp-modal styling. No window.confirm/alert/prompt anywhere.
    function cpFallbackConfirm(opts) {
        opts = opts || {};
        var ov = document.createElement('div');
        ov.className = 'cp-overlay';
        ov.style.display = 'flex';
        ov.setAttribute('role', 'dialog');
        ov.setAttribute('aria-modal', 'true');
        ov.innerHTML =
            '<div class="cp-modal cp-modal-sm">' +
              '<div class="cp-modal-header"><h3>' + esc(opts.title || 'Confirm') + '</h3>' +
                '<button class="cp-modal-close" type="button" aria-label="Close" data-cp-cancel>&times;</button></div>' +
              '<div class="cp-modal-body"><p class="cp-modal-lead">' + esc(opts.body || '') + '</p></div>' +
              '<div class="cp-modal-footer">' +
                '<button class="cp-btn-outline" type="button" data-cp-cancel>' + esc(opts.cancelLabel || 'Cancel') + '</button>' +
                '<button class="cp-btn-primary" type="button" data-cp-ok' + (opts.danger ? ' style="background:#c53030"' : '') + '>' + esc(opts.confirmLabel || 'OK') + '</button>' +
              '</div>' +
            '</div>';
        function close() { ov.remove(); }
        ov.addEventListener('click', function(e) {
            if (e.target === ov || e.target.closest('[data-cp-cancel]')) { close(); return; }
            if (e.target.closest('[data-cp-ok]')) { close(); if (typeof opts.onConfirm === 'function') opts.onConfirm(); }
        });
        document.body.appendChild(ov);
        var okBtn = ov.querySelector('[data-cp-ok]');
        if (okBtn) setTimeout(function() { okBtn.focus(); }, 30);
    }

    // `silent` (S5): background polls (the heartbeat) pass true so a transient
    // network blip never raises the red error toast — only user-initiated actions do.
    // Every POST except the heartbeat's own read counts as a local write: the heartbeat
    // drops a payload read while one was in flight (see cpHeartbeatPoll), because it
    // can predate the write and would wind the screen back — a just-added note removed,
    // a just-moved line put back, a line's RowVersion lowered under its next write.
    var cpWritesInFlight = 0, cpWriteSeq = 0;
    var cpPageLeaving = false;
    function post(url, fd, silent) {
        var isWrite = url !== 'CourtAjax/court_state';
        if (isWrite) { cpWritesInFlight++; cpWriteSeq++; }
        return fetch(uir + url, {
            method: 'POST', body: fd, keepalive: cpPageLeaving,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function(r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }).catch(function(err) {
            // Surface fetch/JSON failures instead of silently no-op'ing, and resolve to a
            // sentinel so callers' .then handlers still run (and Promise.all doesn't hang).
            if (!silent) cpGlobalError('Could not reach the server. Please check your connection and try again.');
            return { status: -1, error: 'Request failed. Please try again.', _postFailed: true };
        }).then(function(d) {
            // Settled before the caller's .then runs, so a forced poll it starts (cpStale)
            // is not mistaken for one that raced this write.
            if (isWrite) { cpWritesInFlight--; cpFlushOwedPoll(); }
            return d;
        });
    }

    // Neutral (non-error) toast — used by the optimistic-lock reload path so a stale
    // row never looks like a failure. Shares the .cp-toast base; .cp-toast-info is a
    // Phase-3b styling hook (falls back to the base toast look until then).
    function cpNotice(msg) {
        var t = document.createElement('div');
        t.className = 'cp-toast cp-toast-info';
        // QW#8: informational, so polite (never interrupts, but is announced).
        t.setAttribute('role', 'status');
        t.setAttribute('aria-live', 'polite');
        t.textContent = msg || '';
        document.body.appendChild(t);
        setTimeout(function() { t.remove(); }, 4000);
    }

    // ---- Optimistic-lock (S5) row_version helpers ----
    // Every mutating write bumps ork_court_award.row_version; the client threads its
    // last-known token on guarded POSTs so a stale edit is rejected (status 9) instead
    // of clobbering a newer change.
    function cpGetRowVersion(caid) {
        var row = gid('cp-aw-' + caid);
        if (row && row.dataset.rowversion !== undefined && row.dataset.rowversion !== '') {
            return parseInt(row.dataset.rowversion, 10) || 0;
        }
        var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
        return a && a.RowVersion != null ? (parseInt(a.RowVersion, 10) || 0) : 0;
    }
    function cpSetRowVersion(caid, v) {
        v = parseInt(v, 10) || 0;
        var row = gid('cp-aw-' + caid);
        if (row) row.dataset.rowversion = v;
        var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
        if (a) a.RowVersion = v;
    }
    // After a successful guarded write we hold the winning token, so the server row is
    // now exactly old+1. Bump locally to stay fresh (the heartbeat also reconciles it).
    function cpBumpRowVersion(caid) { cpSetRowVersion(caid, cpGetRowVersion(caid) + 1); }

    // status===9 handler: a guarded write was rejected because our token was stale.
    // Do NOT apply the optimistic change; tell the user softly and refetch the truth.
    function cpStale(caid) {
        cpNotice('This row changed — reloading…');
        cpHeartbeatPoll(true);
    }

    // ---- Court status ----
    // The same human labels the page renders — confirm copy must never show an officer
    // a raw status enum ('Mark this court as "published"?').
    var CP_STATUS_LABEL = <?= json_encode($statusLabel) ?>;
    function cpStatusLabel(st) { return CP_STATUS_LABEL[st] || st; }

    window.cpAdvanceStatus = function(newStatus) {
        // Leaving draft → choose run/plan (spec §5.2); completing → finalize flow (spec §6.6).
        if (newStatus === 'published') { cpOpenPublishModal(); return; }
        if (newStatus === 'complete')  { cpOpenCompleteModal(); return; }
        cpConfirm({
            title: 'Update court status',
            body: 'Mark this court as ' + cpStatusLabel(newStatus) + '?',
            confirmLabel: 'Confirm',
            onConfirm: function() {
                var fd = new FormData();
                fd.append('CourtId', courtId);
                fd.append('Status',  newStatus);
                post('CourtAjax/update_court_status', fd).then(function(d) {
                    if (d.status === 0) location.reload();
                    else if (!d._postFailed) cpAlert(d.error || 'Could not update status.');
                });
            }
        });
    };

    window.cpReturnToPlanning = function(newStatus) {
        cpConfirm({
            title: 'Return to planning',
            body: 'Return this court to ' + cpStatusLabel(newStatus) + '?',
            confirmLabel: 'Confirm',
            onConfirm: function() {
                var fd = new FormData();
                fd.append('CourtId', courtId);
                fd.append('Status',  newStatus);
                post('CourtAjax/update_court_status', fd).then(function(d) {
                    if (d.status === 0) location.reload();
                    else if (!d._postFailed) cpAlert(d.error || 'Could not update status.');
                });
            }
        });
    };

    // ---- Edit court details (spec 0.1: name/date/event editable after creation) ----
    var cpCmFp = null;
    window.cpOpenCourtMetaModal = function() {
        gid('cp-cm-name').value = courtMeta.name || '';
        if (!cpCmFp) {
            cpCmFp = flatpickr('#cp-cm-date', { dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y', allowInput: true });
        }
        cpCmFp.setDate(courtMeta.date || null, false);

        // Preselect the court's currently-linked event. controller.Court.php::detail()
        // guarantees it is present as an <option> even if it fell outside the "upcoming"
        // window, so this always finds a match when the select exists.
        var evEl = gid('cp-cm-event');
        if (evEl) evEl.value = String(courtMeta.eventId || 0);

        gid('cp-cm-recorder-text').value = courtMeta.recorderPersona || '';
        gid('cp-cm-recorder-id').value = courtMeta.recorderId || 0;
        cpSetCourtIssuedBy(courtMeta.issuedBy);

        gid('cp-cm-error').style.display = 'none';
        gid('cp-courtmeta-modal').style.display = 'flex';
        cpSyncScrollLock();
        setTimeout(function() { gid('cp-cm-name').focus(); }, 50);
    };

    var cpCmIssuedBy = courtMeta.issuedBy;
    window.cpSetCourtIssuedBy = function(issuedBy) {
        cpCmIssuedBy = issuedBy;
        document.querySelectorAll('#cp-cm-issued-by button').forEach(function(b) {
            var on = b.dataset.issued === issuedBy;
            b.classList.toggle('active', on);
            b.setAttribute('aria-checked', on ? 'true' : 'false');
        });
    };

    window.cpCloseCourtMetaModal = function() {
        gid('cp-courtmeta-modal').style.display = 'none';
        cpSyncScrollLock();
        // Item 38 follow-up: the backdrop and Escape paths restored focus, but the
        // explicit x / Cancel closers (the commonest way out) did not, so those still
        // dropped focus to <body>.
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };

    window.cpSubmitCourtMeta = function() {
        var name  = gid('cp-cm-name').value.trim();
        var errEl = gid('cp-cm-error');
        if (!name) {
            errEl.textContent = 'Please enter a court name.';
            errEl.style.display = 'block';
            return;
        }
        errEl.style.display = 'none';

        var dateVal = (cpCmFp && cpCmFp.selectedDates.length)
            ? cpCmFp.formatDate(cpCmFp.selectedDates[0], 'Y-m-d')
            : '';

        var fd = new FormData();
        fd.append('CourtId',   courtId);
        fd.append('Name',      name);
        fd.append('CourtDate', dateVal);
        // Present whenever the kingdom has at least one upcoming event (or the court's
        // own current event, which detail() always injects) — absent only when there is
        // truly nothing to pick from, in which case the event link is left untouched.
        var evEl = gid('cp-cm-event');
        if (evEl) {
            fd.append('EventCalendarDetailId', evEl.value);
        }
        // cpAcSearch clears the hidden id on EVERY keystroke, so an officer who
        // merely touches the prefilled Recorder box and then saves the date fix
        // they came for would post 0 and NULL the recorder — and the
        // publish-time re-default only runs on publish, so it never came back.
        // Omitting the key entirely leaves the stored recorder alone (the
        // endpoint is partial), so post it only when we actually mean something:
        // a picked id, or a deliberately emptied box.
        var cmRecId  = gid('cp-cm-recorder-id').value;
        var cmRecTxt = gid('cp-cm-recorder-text').value.trim();
        if (cmRecId) {
            fd.append('RecorderMundaneId', cmRecId);
        } else if (!cmRecTxt) {
            fd.append('RecorderMundaneId', 0); // box cleared on purpose
        }
        // else: typed-but-unpicked — leave the recorder untouched.
        // Only a real change: the server drops the stored giver roster when this moves.
        if (gid('cp-cm-issued-by') && cpCmIssuedBy !== courtMeta.issuedBy) {
            fd.append('IssuedBy', cpCmIssuedBy);
        }

        var btn = gid('cp-cm-save');
        btn.disabled = true;
        post('CourtAjax/update_court', fd).then(function(d) {
            btn.disabled = false;
            if (d.status === 0) { location.reload(); return; }
            if (!d._postFailed) {
                errEl.textContent = d.error || 'Could not save changes.';
                errEl.style.display = 'block';
            }
        });
    };

    // ---- Toggle award expand ----
    window.cpToggleAward = function(caid) {
        var el = gid('cp-aw-expand-' + caid);
        if (!el) return;
        el.classList.toggle('open');
        var chevron = el.previousElementSibling.querySelector('.fa-chevron-down,.fa-chevron-up');
        if (chevron) {
            chevron.classList.toggle('fa-chevron-down');
            chevron.classList.toggle('fa-chevron-up');
        }
        cpRgDraw(caid);
        cpRpSyncPausedNote();
        cpSyncExpandAll();
    };

    function cpAwardPanels() {
        return Array.prototype.slice.call(document.querySelectorAll('#cp-award-list .cp-award-row-expand'));
    }

    function cpAllAwardsOpen(panels) {
        return panels.length > 0 && panels.every(function(p) { return p.classList.contains('open'); });
    }

    function cpSyncExpandAll() {
        var btn = gid('cp-expand-all');
        if (!btn) return;
        var allOpen = cpAllAwardsOpen(cpAwardPanels());
        btn.innerHTML = '<i class="fas fa-angle-double-' + (allOpen ? 'up' : 'down') + '"></i> ' + (allOpen ? 'Collapse all' : 'Expand all');
    }

    // Through cpToggleAward, so each row's chevron and the live-update pause stay right.
    window.cpToggleAllAwards = function() {
        var panels = cpAwardPanels();
        var open = !cpAllAwardsOpen(panels);
        panels.forEach(function(p) {
            if (p.classList.contains('open') !== open) cpToggleAward(parseInt(p.id.replace('cp-aw-expand-', ''), 10));
        });
    };

    // ---- Density toggle (Cozy / Comfortable / Compact) ----
    var CP_DENSITY_KEY     = 'cp.density';
    var CP_SIDEBAR_KEY     = 'cp.sidebarCollapsed';
    var CP_VALID_DENSITIES = ['cozy', 'comfortable', 'compact'];
    function cpReadDensity() {
        try {
            var v = localStorage.getItem(CP_DENSITY_KEY);
            return CP_VALID_DENSITIES.indexOf(v) >= 0 ? v : 'comfortable';
        } catch (e) { return 'comfortable'; }
    }
    window.cpSetDensity = function(d) {
        if (CP_VALID_DENSITIES.indexOf(d) < 0) d = 'comfortable';
        var list = gid('cp-award-list');
        if (!list) return;
        // The Resource Planning grid reads the same density tokens as the list.
        [list, gid('cp-rp-root')].forEach(function(el) {
            if (!el) return;
            CP_VALID_DENSITIES.forEach(function(name) { el.classList.remove('cp-density-' + name); });
            el.classList.add('cp-density-' + d);
        });
        // Toolbar segmented control state
        var seg = gid('cp-density-seg');
        if (seg) {
            seg.querySelectorAll('button').forEach(function(b) {
                b.classList.toggle('active', b.dataset.density === d);
            });
        }
        try { localStorage.setItem(CP_DENSITY_KEY, d); } catch (e) {}
    };

    // ---- Sidebar collapse ----
    window.cpToggleSidebar = function() {
        var body = gid('cp-body');
        if (!body) return;
        var collapsed = body.classList.toggle('cp-sidebar-collapsed');
        var btn = gid('cp-sidebar-collapse-btn');
        if (btn) {
            var sbLabel = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
            btn.dataset.tip = sbLabel;
            btn.setAttribute('aria-label', sbLabel);
        }
        try { localStorage.setItem(CP_SIDEBAR_KEY, collapsed ? '1' : '0'); } catch (e) {}
    };
    function cpInitSidebar() {
        var collapsed = false;
        try { collapsed = localStorage.getItem(CP_SIDEBAR_KEY) === '1'; } catch (e) {}
        if (collapsed) {
            var body = gid('cp-body');
            if (body) body.classList.add('cp-sidebar-collapsed');
            var btn = gid('cp-sidebar-collapse-btn');
            if (btn) {
                btn.dataset.tip = 'Expand sidebar';
                btn.setAttribute('aria-label', 'Expand sidebar');
            }
        }
    }

    // Renumber the # column after reorder / sort / add / remove
    window.cpRenumberRows = function() {
        var list = gid('cp-award-list');
        if (!list) return;
        var n = 0;
        list.querySelectorAll('.cp-award-row').forEach(function(row) {
            n++;
            var cell = row.querySelector('.cp-cell-num');
            if (cell) cell.textContent = n;
        });
        var ttCount = gid('cp-list-toolbar-count');
        if (ttCount) ttCount.textContent = n + ' award' + (n === 1 ? '' : 's');
    };

    // Apply density immediately so the page paints with the saved choice
    cpSetDensity(cpReadDensity());
    cpInitSidebar();

    // ---- Lines: an award row or a note row ----
    // The running order is the awards and the notes together. A line's key is what
    // reorder_awards takes on the wire: the integer court_award_id for an award, the
    // string 'n<court_note_id>' for a note.
    var CP_LINE_SEL = '.cp-award-row, .cp-cn-row';
    function cpLineRows() {
        var list = gid('cp-award-list');
        return list ? Array.from(list.querySelectorAll(CP_LINE_SEL)) : [];
    }
    function cpIsNoteRow(row) { return row.classList.contains('cp-cn-row'); }
    function cpLineKey(row) {
        return cpIsNoteRow(row) ? 'n' + row.dataset.courtNoteId : parseInt(row.dataset.courtAwardId, 10);
    }
    function cpLineRow(key) {
        return (typeof key === 'string' && key.charAt(0) === 'n') ? gid('cp-cn-' + key.slice(1)) : gid('cp-aw-' + key);
    }
    // Re-lay the list with the award rows in the given order while every note row
    // keeps the line position it already holds: a note that was the third line is
    // still the third line, and the awards fill the slots around it. This is what
    // lets a sort rearrange the awards without dragging the announcements along.
    // Award rows the caller does not name keep their relative order at the end.
    function cpLayAwardsAroundNotes(awardRows) {
        var list  = gid('cp-award-list');
        var lines = cpLineRows();
        var named = awardRows.filter(function(r) { return r && lines.indexOf(r) !== -1; });
        lines.forEach(function(r) { if (!cpIsNoteRow(r) && named.indexOf(r) === -1) named.push(r); });
        var next = 0;
        lines.map(function(r) { return cpIsNoteRow(r) ? r : named[next++]; })
             .forEach(function(r) { list.appendChild(r); });
    }

    // ---- Reorder ----
    function cpMoveLine(row, dir) {
        if (!row) return;
        var rows = cpLineRows();
        var idx  = rows.indexOf(row);
        var swap = idx + dir;
        if (idx < 0 || swap < 0 || swap >= rows.length) return;
        if (dir === -1) rows[swap].before(rows[idx]);
        else            rows[idx].before(rows[swap]);
        cpSaveOrder();
        cpRenumberRows();
    }
    window.cpMoveAward = function(caid, dir) { cpMoveLine(gid('cp-aw-' + caid), dir); };
    window.cpCnMove    = function(noteId, dir) { cpMoveLine(gid('cp-cn-' + noteId), dir); };

    // ---- Precedence sort (one button; replaces "Orders Low → High" + "Titles Last") ----
    // The old sort compared bare Rank across DIFFERENT awards, so a Dragon 3 outranked a
    // Lion 1 for no reason, and every non-ladder award, title and peerage carries Rank 0
    // — which sorted a knighting to the very front, the inverse of how court is read.
    // "Titles Last" only partly compensated and discarded the rank ordering it never
    // recomputed. One key instead: plain award → ladder award by rank → title → peerage.
    // Recipients still keep their lines together (a person is called up once) and are
    // placed by their HIGHEST honor, so the ceremony builds to its peak.
    //
    // TODO: when the Order of Precedence project lands its per-kingdom ordering table,
    // key this on that table rather than on the tier + rank integer below.
    function cpPrecedenceTier(aw) {
        var peerage = aw.Peerage || aw.PeerageName || '';
        if (peerage && peerage !== 'None') return 3;   // peerage
        if (aw.IsTitle) return 2;                      // title
        if (cpIsLadder(aw)) return 1;                  // ladder award, ordered by rank
        return 0;                                      // plain award
    }
    function cpPrecedenceKey(aw) {
        var tier = cpPrecedenceTier(aw);
        return tier * 1000 + (tier === 1 ? Math.min(parseInt(aw.Rank, 10) || 0, 999) : 0);
    }

    window.cpSortByPrecedence = function() {
        var byMundane = {};
        var order = [];
        courtAwards.forEach(function(aw) {
            var k = aw.MundaneId;
            if (!byMundane[k]) { byMundane[k] = { awards: [], top: -1 }; order.push(k); }
            byMundane[k].awards.push(aw);
            var key = cpPrecedenceKey(aw);
            if (key > byMundane[k].top) byMundane[k].top = key;
        });
        // Stable within equal precedence: Array.prototype.sort is stable in every engine
        // this app supports, and `order` preserves the court's current running order, so
        // an equal-precedence group is never reshuffled arbitrarily.
        var people = order.map(function(k) { return byMundane[k]; });
        people.sort(function(a, b) { return a.top - b.top; });

        var sorted = [];
        people.forEach(function(person) {
            person.awards.slice().sort(function(a, b) { return cpPrecedenceKey(a) - cpPrecedenceKey(b); })
                .forEach(function(aw) { sorted.push(gid('cp-aw-' + aw.CourtAwardId)); });
        });
        // Notes are not awards and have no precedence: each stays on the line it was on.
        cpLayAwardsAroundNotes(sorted);
        cpSaveOrder();
        cpRenumberRows();
    };

    // ---- By Type: every award of a kind together ----
    // Ladders first, then Paragons, Titles (noble and custom), Masterhoods and
    // Knighthoods, so the ceremony climbs to its peerages. The two kinds the request
    // did not name sit where they read best: other awards (offices, Custom Award,
    // Weaponmaster…) right after the ladders, and the associate belts (Squire, Page,
    // Man-at-Arms, Apprentice) just before the Knighthoods they serve.
    // The kind is the server's (AwardGroup, by Award::OptionGroupLabelFor — the rule
    // every award dropdown groups by); a line added since the page loaded is
    // classified here by the same rule's main branches.
    var CP_TYPE_ORDER = ['Ladder Awards', 'Other', 'Custom Award', 'Paragons',
                         'Noble Titles', 'Custom Title', 'Masterhoods', 'Associate Titles', 'Knighthoods'];
    var CP_TYPE_RANK  = { 'Custom Award': 1, 'Custom Title': 4 };   // fold into their neighbours
    function cpAwardGroup(aw) {
        if (aw.AwardGroup) return aw.AwardGroup;
        var peerage = aw.Peerage || '';
        if (cpIsLadder(aw)) return 'Ladder Awards';
        if (peerage === 'Knight')  return 'Knighthoods';
        if (peerage === 'Paragon') return 'Paragons';
        if (peerage === 'Master' || (aw.IsTitle && (parseInt(aw.TitleClass, 10) || 0) === 10)) return 'Masterhoods';
        if (['Squire', 'Man-At-Arms', 'Page', 'Lords-Page'].indexOf(peerage) !== -1) return 'Associate Titles';
        if (aw.IsTitle) return 'Noble Titles';
        return 'Other';
    }
    function cpTypeIndex(aw) {
        var g = cpAwardGroup(aw);
        if (CP_TYPE_RANK[g] !== undefined) return CP_TYPE_RANK[g];
        var i = CP_TYPE_ORDER.indexOf(g);
        return i === -1 ? 1 : i;   // an unknown kind reads as Other
    }
    // The Type column's badge — mirrors cp_type_badge() in PHP, from the same kind.
    window.cpTypeBadge = function(aw) {
        var map = {
            'Ladder Awards':    ['cp-type-ladder',     'Ladder',     'Ladder award — given in progressive ranks (Rank 1, 2, 3 …).'],
            'Paragons':         ['cp-type-paragon',    'Paragon',    'Paragon — the mastery of a class.'],
            'Masterhoods':      ['cp-type-masterhood', 'Masterhood', 'Masterhood — the top of an order\'s ladder.'],
            'Knighthoods':      ['cp-type-knighthood', 'Knighthood', 'Knighthood — a peerage.'],
            'Noble Titles':     ['cp-type-title',      'Title',      'Noble title.'],
            'Associate Titles': ['cp-type-title',      'Title',      'Associate title — squire, page, man-at-arms or apprentice.'],
            'Custom Title':     ['cp-type-custom',     'Custom',     'Custom title — named for this grant.'],
            'Custom Award':     ['cp-type-custom',     'Custom',     'Custom award — named for this grant.']
        };
        return map[cpAwardGroup(aw)] || ['cp-type-award', 'Award', 'Standard award — a one-off honor, not ranked.'];
    };
    window.cpSortByType = function() {
        var pos = {};
        courtAwards.forEach(function(aw, i) { pos[aw.CourtAwardId] = i; });
        var sorted = courtAwards.slice().sort(function(a, b) {
            var d = cpTypeIndex(a) - cpTypeIndex(b);
            if (d) return d;
            // Within a kind: titles climb by rank of title, every award's lines sit
            // together, and a ladder climbs by rank; else the current running order.
            d = (parseInt(a.TitleClass, 10) || 0) - (parseInt(b.TitleClass, 10) || 0);
            if (d && a.IsTitle && b.IsTitle) return d;
            d = String(a.AwardName || '').localeCompare(String(b.AwardName || ''), undefined, { sensitivity: 'base' });
            if (d) return d;
            d = (parseInt(a.Rank, 10) || 0) - (parseInt(b.Rank, 10) || 0);
            return d || (pos[a.CourtAwardId] - pos[b.CourtAwardId]);
        });
        cpLayAwardsAroundNotes(sorted.map(function(aw) { return gid('cp-aw-' + aw.CourtAwardId); }));
        cpSaveOrder();
        cpRenumberRows();
    };

    // ---- By Recipient: people alphabetically, each one's awards by precedence ----
    window.cpSortByRecipient = function() {
        var pos = {};
        courtAwards.forEach(function(aw, i) { pos[aw.CourtAwardId] = i; });
        var sorted = courtAwards.slice().sort(function(a, b) {
            var d = String(a.Persona || '').localeCompare(String(b.Persona || ''), undefined, { sensitivity: 'base', numeric: true });
            if (d) return d;
            // Two players with the same persona stay apart, never interleaved.
            d = (parseInt(a.MundaneId, 10) || 0) - (parseInt(b.MundaneId, 10) || 0);
            if (d) return d;
            d = cpPrecedenceKey(a) - cpPrecedenceKey(b);
            return d || (pos[a.CourtAwardId] - pos[b.CourtAwardId]);
        });
        cpLayAwardsAroundNotes(sorted.map(function(aw) { return gid('cp-aw-' + aw.CourtAwardId); }));
        cpSaveOrder();
        cpRenumberRows();
    };

    // ---- Tracking statuses: everything reads window.CP_TRACK_DEF ----
    // {scroll:[{value,label,hint,group}, ...], regalia:[...]}, in display order. A new
    // status is one entry in Court::trackingStatusDefinitions(); nothing here lists them.
    // Read from window (set by the script block above) rather than a local var, so a
    // reader called earlier in this IIFE's start-up than this point still finds it.
    function cpTrackList(type) {
        var d = window.CP_TRACK_DEF || {};
        var l = d[type === 'regalia' ? 'regalia' : 'scroll'];
        return Array.isArray(l) ? l : [];
    }
    // The entry for a stored value; an unknown value reads as the type's Pending entry
    // (mirrors PHP cp_track_entry).
    function cpTrackDef(type, value) {
        var list = cpTrackList(type), s = parseInt(value, 10) || 0, pend = null;
        for (var i = 0; i < list.length; i++) {
            if ((parseInt(list[i].value, 10) || 0) === s) return list[i];
            if (!pend && list[i].group === 'pending') pend = list[i];
        }
        return pend || list[0] || { value: 0, label: '', hint: '', group: 'pending', needsMaker: true, finished: false };
    }
    function cpTrackGroup(type, value) { return cpTrackDef(type, value).group; }
    // The status label.
    function cpTrackLabel(type, value) { return cpTrackDef(type, value).label; }
    // The first value in a group, e.g. cpTrackValue('scroll', 'assigned') -> 1.
    function cpTrackValue(type, group) {
        var list = cpTrackList(type);
        for (var i = 0; i < list.length; i++) if (list[i].group === group) return parseInt(list[i].value, 10) || 0;
        return null;
    }
    // The picker's states per type, in display order.
    var CP_TRACK_STATES = {
        scroll:  cpTrackList('scroll').map(function(e) { return parseInt(e.value, 10) || 0; }),
        regalia: cpTrackList('regalia').map(function(e) { return parseInt(e.value, 10) || 0; })
    };
    // "Needs an artisan": the status is flagged needsMaker (Court::trackingStatusDefinitions),
    // there is no maker, and the line is not skipped. For regalia, any one piece will do.
    function cpNeedsArtisan(a, type) {
        if (!a || a.Status === 'cancelled') return false;
        if (type === 'regalia') return cpRgItems(a).some(function(it) { return cpRgNeedsMaker(a, it); });
        return !!cpTrackDef('scroll', a.ScrollStatus).needsMaker && !(parseInt(a.ScrollMakerId, 10) > 0);
    }
    // A line is complete when its scroll is finished and so is all of its regalia.
    function cpLineComplete(a) {
        if (!a) return false;
        return !!cpTrackDef('scroll', a.ScrollStatus).finished && !!cpTrackDef('regalia', cpRgStatus(a)).finished;
    }
    window.cpTrackDef = cpTrackDef;
    window.cpTrackGroup = cpTrackGroup;
    window.cpNeedsArtisan = cpNeedsArtisan;
    window.cpLineComplete = cpLineComplete;
    var CP_SCROLLERY_NO_PRINT = "Scrollery can't print this award";

    function cpTrackNoun(type) { return type === 'scroll' ? 'Scroll' : 'Regalia'; }

    // One status chip. e: {value, label, group}. A regalia chip in Resource Planning
    // belongs to one piece (itemId).
    function cpChipHtml(type, e, caid, itemId) {
        return '<button type="button" class="cp-chip" data-type="' + type + '" data-status="' + (parseInt(e.value, 10) || 0) + '"' +
            ' data-group="' + esc(e.group) + '" data-caid="' + (parseInt(caid, 10) || 0) + '"' + (itemId ? ' data-item-id="' + itemId + '"' : '') +
            ' aria-haspopup="listbox" aria-expanded="false" aria-label="' + esc(cpTrackNoun(type) + ': ' + e.label) + '" onclick="cpOpenTrackMenu(event, this)">' +
            '<i class="fas ' + (type === 'scroll' ? 'fa-scroll' : 'fa-medal') + ' cp-chip-icon" aria-hidden="true"></i>' +
            '<span class="cp-chip-label">' + esc(e.label) + '</span>' +
            '<i class="fas fa-caret-down cp-chip-caret" aria-hidden="true"></i></button>';
    }
    // By status alone (mirrors PHP cp_scroll_chip).
    function cpTrackChipHtml(type, status, caid) { return cpChipHtml(type, cpTrackDef(type, status), caid); }

    // Single writer for a chip element: status + group + visible label + aria-label, so
    // neither the text nor the colour can drift from the state. cpSetScrollStatus() is
    // the line-level writer for scrolls, cpRgPaint() for regalia.
    function cpPaintChip(el, type, e) {
        el.dataset.status = parseInt(e.value, 10) || 0;
        el.dataset.group  = e.group;
        el.setAttribute('aria-label', cpTrackNoun(type) + ': ' + e.label);
        el.querySelector('.cp-chip-label').textContent = e.label;
    }

    // A Scrollery Print line has no scroll maker (the server clears scroll_maker_id), so
    // the expand panel hides the field and clears it locally — a later Save cannot post
    // the old maker back. Any other state shows it again.
    function cpSyncScrollMakerField(caid, status) {
        var isScrollery = cpTrackGroup('scroll', status) === 'print';
        var field = gid('cp-scroll-maker-field-' + caid);
        if (field) field.hidden = isScrollery;
        if (!isScrollery) return;
        var t = gid('cp-scroll-maker-text-' + caid); if (t) t.value = '';
        var h = gid('cp-scroll-maker-id-' + caid);   if (h) h.value = '0';
        var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
        if (a) { a.ScrollMakerId = null; a.ScrollMakerPersona = ''; }
        cpRpInvalidate();
    }

    // Line-level writer for a saved scroll status: chip, client model, RowVersion (when
    // given), Scroll Maker field and status bar. The picker uses it on success; any other
    // write that moves a line's scroll status should go through it too.
    function cpSetScrollStatus(caid, status, rowVersion) {
        var s    = parseInt(status, 10) || 0;
        var row  = gid('cp-aw-' + caid);
        var chip = row && row.querySelector('.cp-chip[data-type="scroll"]');
        if (chip) cpPaintChip(chip, 'scroll', cpTrackDef('scroll', s));
        var a = cpRpFind(caid);
        if (a) a.ScrollStatus = s;
        if (rowVersion != null) cpSetRowVersion(caid, rowVersion);
        cpSyncScrollMakerField(caid, s);
        cpRefreshStatusBar();
        cpRpInvalidate();   // the Resource Planning chip and counts follow the model
    }

    // ---- Regalia: the pieces on a line ----
    // A line holds a list of pieces, each with its own maker, status and note:
    // a.Regalia = {Status, Items} as every CourtAjax regalia write and the heartbeat
    // answer it, or null when the server could not read it. This block owns that list:
    // the chip's words, the list in the expand panel and the three choices of a line
    // with nothing chosen (which Resource Planning draws too). Everything is drawn from
    // the model; the page prints only empty containers.
    var CP_RG_MAX = 12;
    var CP_RG_NOT_CHOSEN = { value: 0, label: 'Not chosen', group: 'undecided' };
    var CP_RG_OFF = 'Regalia could not be loaded just now.';
    var cpRgAdd   = {};   // caid -> {piece, label}: the open "add a piece" form
    var cpRgOpen  = {};   // item id -> 'send' | 'remove': the question open in that item
    var cpRgMsg   = {};   // item id, or 'l<caid>' -> {text, bad, retry}
    var cpRgBusy  = {};   // the same keys -> writes queued or in flight
    var cpRgOwed  = {};   // caid -> own: a redraw held back while the pointer is down
    var cpRgReady = {};   // caid -> {piece: Readiness}, for the add form

    function cpRgPiece(key) {
        return (window.CP_RG_PIECES || []).find(function(p) { return p.Piece === key; }) || { Piece: key, Name: key, Label: key };
    }
    function cpRgItems(a) { return a && a.Regalia && Array.isArray(a.Regalia.Items) ? a.Regalia.Items : []; }
    function cpRgItem(a, itemId) {
        return cpRgItems(a).find(function(it) { return String(it.ItemId) === String(itemId); }) || null;
    }
    // The line's status: the least advanced piece's (the server's mirror).
    function cpRgStatus(a) { return parseInt(a.Regalia ? a.Regalia.Status : a.RegaliaStatus, 10) || 0; }
    function cpRgUndecided(a) {
        return !!(a && a.Regalia) && !cpRgItems(a).length && cpTrackGroup('regalia', cpRgStatus(a)) === 'pending';
    }
    function cpRgNeedsMaker(a, it) {
        return a.Status !== 'cancelled' && !!cpTrackDef('regalia', it.Status).needsMaker && !(it.MakerId > 0);
    }
    function cpRgWho(it) { return it.MakerPersona || 'Player #' + it.MakerId; }
    // A name inside a sentence: a catalog piece is lower case, an officer's own words are kept.
    function cpRgLower(it) { return it.Piece === 'other' && it.Label ? it.Label : String(it.Name || 'Regalia').toLowerCase(); }
    function cpRgDate(ymd) {
        var p = String(ymd || '').split('-');
        return p.length === 3 ? new Date(+p[0], p[1] - 1, +p[2]).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
    }
    window.cpRgItems = cpRgItems;
    window.cpRgLower = cpRgLower;
    window.cpRgUndecided = cpRgUndecided;

    // What a line's chip says: "Not chosen", "Not Needed", "Hood · Assigned", "2 pieces · Assigned".
    function cpRgLineState(a) {
        if (!a.Regalia) return { value: 0, label: 'Not loaded', group: 'undecided' };
        if (cpRgUndecided(a)) return CP_RG_NOT_CHOSEN;
        var e = cpTrackDef('regalia', cpRgStatus(a)), items = cpRgItems(a);
        var name = items.length === 1 ? items[0].Name + ' · ' : items.length ? items.length + ' pieces · ' : '';
        return { value: e.value, label: name + e.label, group: e.group };
    }

    // Draw a line's chip and, when its panel is open, its list. `own`: after this
    // officer's own action, so a drop-down they still have focus in is redrawn too.
    function cpRgPaint(caid, own) {
        var a = cpRpFind(caid), row = gid('cp-aw-' + caid);
        if (!a || !row) return;
        var chip = row.querySelector('.cp-chip[data-type="regalia"]'), e = cpRgLineState(a);
        if (chip) cpPaintChip(chip, 'regalia', e);
        else row.querySelector('.cp-rg-slot').innerHTML = cpChipHtml('regalia', e, caid);
        cpRgDraw(caid, own);
    }

    // The regalia the server answered. A read that failed leaves what is on screen.
    function cpRgTake(caid, regalia, own) {
        var a = cpRpFind(caid);
        if (!a || (!regalia && a.Regalia)) return;
        a.Regalia = regalia || null;
        if (regalia) a.RegaliaStatus = regalia.Status;
        cpRgPaint(caid, own);
    }

    // ---- Drawing the list ----
    function cpRgPieceOptions(a, chosen) {
        var s = a.Suggested || {}, left = (window.CP_RG_PIECES || []).slice(), html = '';
        function group(label, take) {
            var list = left.filter(take);
            left = left.filter(function(p) { return !take(p); });
            if (!list.length) return;
            html += '<optgroup label="' + esc(label) + '">' + list.map(function(p) {
                return '<option value="' + esc(p.Piece) + '"' + (p.Piece === chosen ? ' selected' : '') + '>' + esc(p.Label) + '</option>';
            }).join('') + '</optgroup>';
        }
        // Suggested keeps the award's own order: what it calls for, then what else fits.
        (s.Pieces || []).concat(s.Also || []).slice().reverse().forEach(function(key) {
            var i = left.findIndex(function(p) { return p.Piece === key; });
            if (i > 0) left.unshift(left.splice(i, 1)[0]);
        });
        var suggested = (s.Pieces || []).concat(s.Also || []);
        group('Suggested', function(p) { return suggested.indexOf(p.Piece) >= 0; });
        group('Common', function(p) { return p.Common; });
        while (left.length) (function(g) { group(g, function(p) { return p.Group === g; }); })(left[0].Group);
        return html;
    }

    function cpRgBtn(act, label, opts) {
        opts = opts || {};
        return '<button type="button" class="cp-btn-sm ' + (opts.primary ? 'cp-btn-primary' : opts.danger ? 'cp-rg-danger' : 'cp-btn-outline') +
            ' cp-rg-btn' + (opts.cls ? ' ' + opts.cls : '') + '" data-rg="' + act + '"' +
            (opts.key ? ' data-rgk="' + esc(opts.key) + '"' : '') + (opts.piece ? ' data-piece="' + esc(opts.piece) + '"' : '') + (opts.maker ? ' data-maker-id="' + esc(opts.maker) + '"' : '') +
            (opts.disabled ? ' disabled' : '') + (opts.label ? ' aria-label="' + esc(opts.label) + '"' : '') + '>' + label + '</button>';
    }

    // Measurement names inside a sentence: "head, base of neck".
    function cpRgNames(list) {
        return (list || []).map(function(n) { return n.charAt(0).toLowerCase() + n.slice(1); }).join(', ');
    }
    function cpRgSizesText(r) {
        if (!r) return '';
        if (r.State === 'fits_anyone') return 'No sizes needed';
        return r.State === 'ready' ? 'Sizes ready' : 'Missing ' + r.Missing.length + ': ' + cpRgNames(r.Missing);
    }

    // Whether this piece can go to its maker, and what has happened so far. Send is
    // offered only where the server would accept it.
    function cpRgJobHtml(a, it) {
        if (!(it.MakerId > 0)) return '';
        var id = it.ItemId, who = esc(cpRgWho(it)), group = cpTrackGroup('regalia', it.Status);
        var over = group === 'done' || group === 'notneeded', sizes = (it.WillSee || []).length > 0;
        function say(text, buttons) {
            return (text ? '<span class="cp-rg-state-text">' + text + '</span>' : '') + (buttons || '');
        }
        function send(label) { return cpRgBtn('send', label, { cls: 'cp-rg-send', key: 'i' + id + '-send' }); }

        if (it.Sent === undefined) {
            return over || a.Status === 'cancelled' ? '' : say('An officer or regalia coordinator over this player can send this to the maker.');
        }
        if (a.Status === 'cancelled') return it.Sent === 'ended' ? say('No longer shared: this award was skipped.') : '';
        if (it.Mine && (it.Sent === 'self' || it.Sent === 'open')) {
            return say('On your work list.', cpRgBtn('stop', 'Take it off', { key: 'i' + id + '-stop' }));
        }
        if (it.Sent === 'open') {
            return say('Sent. ' + who + ' can see ' + (sizes ? 'these sizes' : 'colors, materials and notes') + ' until ' + cpRgDate(it.SentUntil) + '.',
                cpRgBtn('stop', 'Stop sharing', { key: 'i' + id + '-stop' }));
        }
        if (over) return '';
        if (it.Mine) {
            return say('You are making this.' + (sizes ? ' You can already see these sizes.' : ' No sizes are needed.'),
                cpRgBtn('own', 'Add to my work list', { key: 'i' + id + '-send', maker: it.MakerId, piece: it.Piece }));
        }
        if (a.IsLegend) return say('This player is a Legend, so their sizes can no longer be shared.');
        if (String(it.MakerId) === String(a.MundaneId)) return say(who + ' is making their own, so there is nothing to send.');
        if (it.Piece === 'other' && !it.Label) return say('Say what this piece is before you send it.');
        if (cpRgOpen[id] === 'send') {
            var extra = 'colors, materials and notes';
            return '<div class="cp-rg-ask" role="group" aria-label="' + esc('Send to ' + cpRgWho(it)) + '">' +
                (sizes
                    ? '<p><strong>' + who + ' will see:</strong> ' + esc(cpRgNames(it.WillSee)) + ', ' + extra + ', plus the award, court date and your note.</p>' +
                      (it.Readiness && it.Readiness.State === 'missing'
                          ? '<p><strong>Missing:</strong> ' + esc(cpRgNames(it.Readiness.Missing)) + '. ' + who + ' can still start.</p>' : '')
                    : '<p>No sizes needed. ' + who + ' will see ' + extra + ', plus the award, court date and your note.</p>') +
                '<p>Access lasts 6 months. The recipient is not told.</p>' +
                '<div class="cp-rg-btns">' +
                cpRgBtn('send-go', sizes ? 'Send job and share sizes' : 'Send job', { primary: true, cls: 'cp-rg-send-go', key: 'i' + id + '-go', maker: it.MakerId, piece: it.Piece }) +
                cpRgBtn('close', 'Cancel') + '</div></div>';
        }
        if (it.Sent === 'self') return say('On ' + who + '&rsquo;s own work list.', send('Send to ' + who));
        if (it.Sent === 'expired') return say(who + '&rsquo;s access ran out on ' + cpRgDate(it.SentUntil) + '.', send('Send again'));
        if (it.Sent === 'ended') return say(who + ' can no longer see ' + (sizes ? 'these sizes' : 'this job') + '.', send('Send again'));
        return send('Send to ' + who);
    }

    // What removing a piece throws away, or '' when it holds nothing yet.
    function cpRgLoss(it) {
        var lost = [], group = cpTrackGroup('regalia', it.Status);
        if (it.MakerId > 0) lost.push('its maker (' + cpRgWho(it) + ')');
        if (group !== 'pending' && group !== 'notneeded') lost.push('its status (' + cpTrackLabel('regalia', it.Status) + ')');
        if (it.Notes) lost.push('the note');
        if (!lost.length) return '';
        return 'This also deletes ' + cpAndList(lost) + '.' + (it.Sent === 'open' && !it.Mine ? ' ' + cpRgWho(it) + ' can no longer see the sizes.' : '');
    }
    // The same for a whole line, for the Remove and Send to Local prompts.
    function cpRgLineLoss(a) {
        var items = cpRgItems(a);
        if (!items.some(function(it) { return it.MakerId > 0 || ['assigned', 'inprogress', 'done'].indexOf(cpTrackGroup('regalia', it.Status)) >= 0; })) return '';
        var done = items.filter(function(it) { return cpTrackGroup('regalia', it.Status) === 'done'; }).length;
        return ' ' + items.length + (items.length === 1 ? ' piece of regalia is' : ' pieces of regalia are') + ' listed here' +
            (done ? ', ' + done + ' already finished' : '') + '. This list is deleted with the award.';
    }
    function cpAndList(list) {
        return list.length < 2 ? list.join('') : list.slice(0, -1).join(', ') + ' and ' + list[list.length - 1];
    }
    window.cpAndList = cpAndList;

    function cpRgMsgHtml(key) {
        var m = cpRgMsg[key];
        return !m ? '' : '<span' + (m.bad ? ' class="cp-rg-bad"' : '') + '>' + esc(m.text) + '</span>' + (m.retry ? cpRgBtn('retry', 'Save again') : '');
    }

    function cpRgItemHtml(a, it) {
        var id = it.ItemId, k = 'i' + id + '-', finished = courtStatus === 'complete';
        var sizes = cpRgSizesText(it.Readiness);
        return '<div class="cp-rg-item" data-item-id="' + id + '" role="group" aria-label="' + esc(it.Name) + '"' + (cpRgBusy[id] ? ' aria-busy="true"' : '') + '>' +
            '<div class="cp-rg-fields">' +
                '<label class="cp-rg-f cp-rg-f-piece"><span class="cp-rg-lbl">Piece</span>' +
                    '<select class="cp-rg-in" data-rg-field="Piece" data-rgk="' + k + 'piece">' + cpRgPieceOptions(a, it.Piece) + '</select></label>' +
                (it.Piece === 'other'
                    ? '<label class="cp-rg-f cp-rg-f-name"><span class="cp-rg-lbl">' + (finished ? 'Name' : 'What is it?') + '</span>' +
                      '<input type="text" class="cp-rg-in" data-rg-field="Label" data-rgk="' + k + 'name" maxlength="60" autocomplete="off"' +
                      ' placeholder="' + (finished ? 'Regalia' : 'Such as: a tooled leather pouch') + '" value="' + esc(it.Label) + '"></label>' : '') +
                '<div class="cp-rg-f cp-rg-f-maker"><label class="cp-rg-lbl" for="cp-rg-mk-' + id + '">Maker</label>' +
                    '<span class="cp-rg-maker-wrap"><input type="text" class="cp-rg-in cp-rg-maker" id="cp-rg-mk-' + id + '" data-rgk="' + k + 'maker"' +
                    ' placeholder="Search by persona…" autocomplete="off" aria-autocomplete="list" aria-controls="cp-rg-drop-' + id + '" value="' + esc(it.MakerId > 0 ? cpRgWho(it) : '') + '">' +
                    (it.MakerId > 0 ? '<button type="button" class="cp-rg-clear" data-rg="unmake" data-tip="Clear the maker" aria-label="' + esc('Clear the maker, ' + cpRgWho(it)) + '"><i class="fas fa-times" aria-hidden="true"></i></button>' : '') +
                    '<input type="hidden" id="cp-rg-mkid-' + id + '"><div class="cp-ac-dropdown cp-rg-drop" id="cp-rg-drop-' + id + '" role="listbox"></div></span></div>' +
                '<label class="cp-rg-f cp-rg-f-status"><span class="cp-rg-lbl">Status</span>' +
                    '<select class="cp-rg-in" data-rg-field="Status" data-rgk="' + k + 'status">' + cpTrackList('regalia').map(function(e) {
                        return '<option value="' + e.value + '"' + (parseInt(e.value, 10) === it.Status ? ' selected' : '') + '>' + esc(e.label) + '</option>';
                    }).join('') + '</select></label>' +
                cpRgBtn('remove', 'Remove', { cls: 'cp-rg-remove', key: k + 'remove', label: 'Remove ' + it.Name }) +
            '</div>' +
            (cpRgOpen[id] === 'remove'
                ? '<div class="cp-rg-ask" role="group" aria-label="' + esc('Remove ' + it.Name) + '"><p><strong>' + esc('Remove ' + cpRgLower(it) + '?') + '</strong> ' + esc(cpRgLoss(it)) + '</p>' +
                  '<div class="cp-rg-btns">' + cpRgBtn('remove-go', 'Remove', { danger: true, key: k + 'remove-go' }) + cpRgBtn('close', 'Keep it') + '</div></div>' : '') +
            (sizes ? '<div class="cp-rg-sizes" data-state="' + esc(it.Readiness.State) + '">' + esc(sizes) + '</div>' : '') +
            // The parser drops a textarea's first newline, so one is given to it.
            '<label class="cp-rg-f"><span class="cp-rg-lbl">Note for the maker</span>' +
                '<textarea class="cp-rg-in cp-rg-note" rows="1" maxlength="500" data-rg-field="Notes" data-rgk="' + k + 'note" placeholder="Colors, devices, a deadline…">\n' + esc(it.Notes) + '</textarea></label>' +
            '<div class="cp-rg-state" data-sent="' + esc(it.Sent || '') + '" tabindex="-1">' + cpRgJobHtml(a, it) + '</div>' +
            '<div class="cp-rg-msg" role="status">' + cpRgMsgHtml(id) + '</div>' +
            '</div>';
    }

    // Under the list: "+ Add regalia"; on a line with nothing chosen, its three
    // choices; or the add form. Nothing is saved until one of them is pressed.
    function cpRgFootHtml(a) {
        var caid = a.CourtAwardId, k = 'a' + caid + '-', items = cpRgItems(a), add = cpRgAdd[caid];
        var html;
        if (add) {
            var r = cpRgReady[caid] && cpRgReady[caid][add.piece];
            html = '<div class="cp-rg-form">' +
                '<label class="cp-rg-f"><span class="cp-rg-lbl">Piece</span><select class="cp-rg-in" data-rg="form-piece" data-rgk="' + k + 'piece">' +
                    '<option value=""' + (add.piece ? '' : ' selected') + '>Choose a piece…</option>' + cpRgPieceOptions(a, add.piece) + '</select></label>' +
                '<label class="cp-rg-f cp-rg-form-name"' + (add.piece === 'other' ? '' : ' hidden') + '><span class="cp-rg-lbl">What is it?</span>' +
                    '<input type="text" class="cp-rg-in" data-rg="form-name" data-rgk="' + k + 'name" maxlength="60" autocomplete="off" value="' + esc(add.label) + '"></label>' +
                '<div class="cp-rg-btns">' + cpRgBtn('form-save', 'Add', { primary: true, key: k + 'save', disabled: !add.piece }) + cpRgBtn('form-close', 'Cancel') + '</div>' +
                '<span class="cp-rg-form-sizes">' + esc(cpRgSizesText(r)) + '</span></div>';
        } else if (items.length) {
            html = items.length < CP_RG_MAX
                ? cpRgBtn('form', '<i class="fas fa-plus" aria-hidden="true"></i> Add regalia', { cls: 'cp-rg-add', key: k + 'add' })
                : '<span class="cp-rg-state-text">A line holds up to ' + CP_RG_MAX + ' pieces.</span>';
        } else {
            var undecided = cpRgUndecided(a);
            html = (undecided ? ((a.Suggested || {}).Pieces || []).map(function(p) {
                    return cpRgBtn('suggest', '<i class="fas fa-plus" aria-hidden="true"></i> ' + esc(cpRgPiece(p).Name), { cls: 'cp-rg-suggest', key: k + p, piece: p });
                }).join('') : '') +
                cpRgBtn('form', 'Choose a piece', { cls: 'cp-rg-add', key: k + 'add' }) +
                (undecided ? cpRgBtn('none', 'Not needed', { key: k + 'none' })
                    : cpTrackGroup('regalia', cpRgStatus(a)) === 'notneeded' ? cpRgBtn('undecide', 'Back to not chosen', { key: k + 'none' }) : '');
        }
        return '<div class="cp-rg-foot' + (add ? '' : ' cp-rg-btns') + '" data-caid="' + caid + '">' + html + '</div>';
    }

    // An item somebody is part way through is left alone: unsaved text, an open maker
    // search, or (for a change that came from elsewhere) a drop-down with focus.
    function cpRgDirty(el) {
        return Array.prototype.some.call(el.querySelectorAll('textarea, input[type="text"]'), function(f) { return f.value !== f.defaultValue; });
    }
    function cpRgHeld(el, own) {
        var act = document.activeElement;
        return cpRgDirty(el) || (!!window.cpAcOpenDrop && el.contains(window.cpAcOpenDrop)) ||
            (!own && !!act && act.tagName === 'SELECT' && el.contains(act));
    }

    function cpRgDraw(caid, own) {
        var box = gid('cp-rg-' + caid), a = cpRpFind(caid);
        if (!box || !a || !box.closest('.cp-award-row-expand.open')) return;   // drawn when the row opens
        // Under a held button a redraw would replace the thing being pressed.
        if (cpRpPointerHeld) { cpRgOwed[caid] = own || cpRgOwed[caid] || false; return; }
        var act = document.activeElement, inside = !!act && box.contains(act);
        var key = inside ? act.dataset.rgk : null, actItem = inside && act.closest('.cp-rg-item');
        if (!box.firstChild) box.innerHTML = '<div class="cp-rg-head"></div><div class="cp-rg-list"></div><div class="cp-rg-under"></div>';
        var items = cpRgItems(a), list = box.querySelector('.cp-rg-list'), under = box.querySelector('.cp-rg-under');
        var st = cpRgLineState(a);
        box.querySelector('.cp-rg-head').innerHTML = '<span class="cp-expand-label">Regalia</span>' +
            (a.Regalia ? '<span class="cp-rg-sum">' + (items.length ? items.length + (items.length === 1 ? ' piece · ' : ' pieces · ') + esc(cpTrackLabel('regalia', st.value)) : esc(st.label)) + '</span>' : '');
        if (!a.Regalia) {
            list.innerHTML = '';
            under.innerHTML = '<p class="cp-rg-state-text">' + CP_RG_OFF + '</p>';
            return;
        }
        var live = {};
        Array.prototype.forEach.call(list.children, function(el) { live[el.dataset.itemId] = el; });
        items.forEach(function(it) {
            var el = live[it.ItemId];
            delete live[it.ItemId];
            if (el && cpRgHeld(el, own)) { el.dataset.stale = '1'; return; }
            var t = document.createElement('div');
            t.innerHTML = cpRgItemHtml(a, it);
            if (el) el.replaceWith(t.firstChild); else list.appendChild(t.firstChild);
        });
        Object.keys(live).forEach(function(id) {
            if (!own && cpRgDirty(live[id])) cpNotice('Another officer removed the regalia you were editing.');
            live[id].remove();
        });
        var typing = under.contains(act) && /^(SELECT|INPUT)$/.test(act.tagName);
        if (own || !typing) {
            under.innerHTML = cpRgFootHtml(a) + '<div class="cp-rg-msg" role="status">' + cpRgMsgHtml('l' + caid) + '</div>';
        }
        if (inside && !box.contains(document.activeElement)) {
            var again = (key && box.querySelector('[data-rgk="' + key + '"]:not([disabled])')) ||
                (actItem && list.querySelector('.cp-rg-item[data-item-id="' + actItem.dataset.itemId + '"] :is(.cp-rg-ask [data-rgk], .cp-rg-state)')) ||
                box.querySelector('.cp-rg-add');
            if (again) again.focus({ preventScroll: true });
        }
    }

    // Redraw a line in both places after a click on one of its own controls.
    function cpRgRefresh(caid, focusKey) {
        cpRgDraw(caid, true);
        if (cpRpView === 'resources') cpRpRender();
        if (!focusKey) return;
        var el = (cpRpView === 'resources' ? gid('cp-rp-root') : gid('cp-rg-' + caid)).querySelector('[data-rgk="' + focusKey + '"]');
        if (el) el.focus({ preventScroll: true });
    }

    // Is this line's list on screen, to carry a message?
    function cpRgShown(caid) {
        var box = gid('cp-rg-' + caid);
        return cpRpView === 'order' && !!box && !!box.closest('.cp-award-row-expand.open');
    }
    function cpRgSay(caid, key, msg) {
        if (!cpRgShown(caid)) {
            if (msg.bad) cpAlert(msg.text); else cpNotice(msg.text);
            return;
        }
        cpRgMsg[key] = msg;
        var el = gid('cp-rg-' + caid).querySelector(String(key).charAt(0) === 'l'
            ? '.cp-rg-under .cp-rg-msg' : '.cp-rg-item[data-item-id="' + key + '"] .cp-rg-msg');
        if (el) el.innerHTML = cpRgMsgHtml(key);
    }

    // ---- Writing ----
    // Every regalia write takes its turn on the line's queue and reads the RowVersion
    // when that turn comes. The answer is the line's whole regalia state. opts: itemId;
    // draft: the field being saved, kept on screen if the save fails; quiet: the redrawn
    // state already says what the server's message does.
    function cpRgWrite(caid, url, fields, opts) {
        opts = opts || {};
        caid = parseInt(caid, 10) || 0;
        var key = opts.itemId || 'l' + caid;
        delete cpRgMsg[key];
        cpRgBusy[key] = (cpRgBusy[key] || 0) + 1;
        var el = opts.itemId && document.querySelector('.cp-rg-item[data-item-id="' + opts.itemId + '"]');
        if (el) { el.setAttribute('aria-busy', 'true'); el.querySelector('.cp-rg-msg').innerHTML = ''; }
        var done = function() { cpRgBusy[key]--; if (!cpRgBusy[key]) delete cpRgBusy[key]; };
        return cpQueueLine(caid, function() {
            if (!cpRpFind(caid)) { done(); return null; }   // removed while this waited its turn
            var fd = new FormData();
            Object.keys(fields).forEach(function(f) { fd.append(f, fields[f]); });
            var sentRv = cpGetRowVersion(caid);
            fd.append('RowVersion', sentRv);
            return post(url, fd).then(function(d) {
                done();
                if (d && d.status === 0) {
                    if (opts.draft) opts.draft.el.defaultValue = opts.draft.sent;
                    if (opts.ok) opts.ok();
                    if (d.RowVersion != null) {
                        cpPendingRunAdvance(caid, sentRv, d.RowVersion);
                        cpSetRowVersion(caid, Math.max(cpGetRowVersion(caid), d.RowVersion));
                    }
                    cpRgTake(caid, d.Regalia, true);
                    cpRefreshStatusBar();
                    cpRpInvalidate();
                    if (d.message && !opts.quiet) cpRgSay(caid, key, { text: d.message });
                    return d;
                }
                // Refused: the controls go back to what is stored; typed text stays.
                cpRgPaint(caid, true);
                cpRpInvalidate();
                var stale = !!d && d.status === 9;
                if (opts.draft) {
                    cpRgSay(caid, key, { text: stale ? 'Not saved: this award changed meanwhile.' : (d && d.error) || 'Not saved.', bad: true, retry: true });
                } else if (!stale || opts.quiet) {
                    cpRgSay(caid, key, { text: (d && d.error) || 'That could not be saved.', bad: true });
                }
                if (stale) cpStale(caid);
                return d;
            });
        });
    }
    function cpRgSetItem(caid, itemId, changes, opts) {
        opts = opts || {};
        opts.itemId = itemId;
        return cpRgWrite(caid, 'CourtAjax/regalia_item_update', Object.assign({ ItemId: itemId }, changes), opts);
    }
    function cpRgAddPiece(caid, piece, label) {
        return cpRgWrite(caid, 'CourtAjax/regalia_item_add', { CourtAwardId: caid, Piece: piece, Label: label || '' }, { ok: function() { delete cpRgAdd[caid]; } });
    }
    function cpRgSetLine(caid, group) {
        return cpRgWrite(caid, 'CourtAjax/set_award_tracking_status', { CourtAwardId: caid, Type: 'regalia', Status: cpTrackValue('regalia', group) });
    }

    // Open the add form on the suggestion, unless the line already has that piece.
    function cpRgOpenForm(caid) {
        var a = cpRpFind(caid);
        if (!a || !a.Regalia) return;
        var has = cpRgItems(a).map(function(it) { return it.Piece; });
        cpRgAdd[caid] = { piece: ((a.Suggested || {}).Pieces || []).filter(function(p) { return has.indexOf(p) < 0; })[0] || '', label: '' };
        cpRgRefresh(caid, 'a' + caid + '-piece');
        if (cpRgReady[caid]) return;
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        post('CourtAjax/regalia_piece_options', fd, true).then(function(d) {
            if (!d || d.status !== 0) return;   // the hint beside the drop-down is all this adds
            cpRgReady[caid] = {};
            (d.Pieces || []).forEach(function(p) { cpRgReady[caid][p.Piece] = p.Readiness; });
            cpRgFormSync(caid);
        });
    }
    // The form's own parts, without redrawing the drop-down under the officer.
    function cpRgFormSync(caid) {
        var add = cpRgAdd[caid];
        if (!add) return;
        document.querySelectorAll('.cp-rg-foot[data-caid="' + caid + '"] .cp-rg-form').forEach(function(form) {
            form.querySelector('.cp-rg-form-name').hidden = add.piece !== 'other';
            form.querySelector('[data-rg="form-save"]').disabled = !add.piece;
            form.querySelector('.cp-rg-form-sizes').textContent = cpRgSizesText(cpRgReady[caid] && cpRgReady[caid][add.piece]);
        });
    }

    // Go to a line's list on the Order tab, at one piece or at its add form.
    function cpRgOpenAt(caid, itemId, form) {
        if (cpRpView !== 'order') window.cpSetView('order');
        var panel = gid('cp-aw-expand-' + caid);
        if (!panel) return;
        if (!panel.classList.contains('open')) window.cpToggleAward(caid);
        if (form) cpRgOpenForm(caid);
        var box = gid('cp-rg-' + caid);
        var to = (itemId && box.querySelector('.cp-rg-item[data-item-id="' + itemId + '"]')) || box;
        to.scrollIntoView({ block: 'center' });
        var focus = form ? box.querySelector('.cp-rg-form select') : to.querySelector('.cp-rg-in, .cp-rg-btn');
        if (focus) focus.focus({ preventScroll: true });
    }

    // A text field that was left, or "Save again".
    function cpRgSaveText(field) {
        var item = field.closest('.cp-rg-item'), value = field.value;
        if (value === field.defaultValue || field.dataset.sending === value) return;
        field.dataset.sending = value;
        var changes = {};
        changes[field.dataset.rgField] = value;
        cpRgSetItem(field.closest('.cp-rg').dataset.caid, item.dataset.itemId, changes, { draft: { el: field, sent: value } })
            .then(function() { delete field.dataset.sending; });
    }

    function cpRgClick(btn) {
        var foot = btn.closest('.cp-rg-foot'), item = btn.closest('.cp-rg-item'), act = btn.dataset.rg;
        var caid = parseInt((foot || btn.closest('[data-caid]')).dataset.caid, 10), a = cpRpFind(caid);
        if (!a) return;
        if (!item) {
            if (cpRgBusy['l' + caid] && act !== 'goto') return;   // a second press while the first is saving
            if (act === 'suggest')         cpRgAddPiece(caid, btn.dataset.piece);
            else if (act === 'none')       cpRgSetLine(caid, 'notneeded');
            else if (act === 'undecide')   cpRgSetLine(caid, 'pending');
            else if (act === 'form')       cpRgOpenForm(caid);
            else if (act === 'form-save' && cpRgAdd[caid] && cpRgAdd[caid].piece) cpRgAddPiece(caid, cpRgAdd[caid].piece, cpRgAdd[caid].piece === 'other' ? cpRgAdd[caid].label : '');
            else if (act === 'form-close') { delete cpRgAdd[caid]; cpRgRefresh(caid, 'a' + caid + '-add'); }
            else if (act === 'goto')       cpRgOpenAt(caid, btn.dataset.itemId);
            return;
        }
        var id = item.dataset.itemId, it = cpRgItem(a, id), k = 'i' + id + '-';
        if (!it) return;
        if (act === 'retry') {
            item.querySelectorAll('textarea, input[data-rg-field]').forEach(cpRgSaveText);
        } else if (act === 'unmake') {
            cpRgSetItem(caid, id, { MakerId: 0 });
        } else if (act === 'send' || (act === 'remove' && cpRgLoss(it))) {
            cpRgOpen[id] = act;
            cpRgRefresh(caid, k + (act === 'send' ? 'go' : 'remove-go'));
        } else if (act === 'close') {
            var was = cpRgOpen[id];
            delete cpRgOpen[id];
            cpRgRefresh(caid, k + was);
        } else if (act === 'remove' || act === 'remove-go') {
            cpRgWrite(caid, 'CourtAjax/regalia_item_remove', { ItemId: id }, { itemId: id, ok: function() { delete cpRgOpen[id]; } });
        } else if (act === 'send-go' || act === 'own') {
            // The maker and piece the button was drawn for. The model may already hold a
            // peer's change that a half-edited piece does not show, and the server
            // refuses if either has moved.
            cpRgWrite(caid, 'RegaliaAjax/send/' + id, { MakerId: btn.dataset.makerId, Piece: btn.dataset.piece }, { itemId: id, quiet: true })
                .then(function() { delete cpRgOpen[id]; cpRgDraw(caid, true); });
        } else if (act === 'stop') {
            cpRgWrite(caid, 'RegaliaAjax/stopsharing/' + id, {}, { itemId: id, quiet: true });
        }
    }

    document.addEventListener('click', function(e) {
        var btn = e.target.closest && e.target.closest('[data-rg]');
        if (btn && btn.tagName === 'BUTTON' && !btn.disabled) cpRgClick(btn);
    });
    document.addEventListener('change', function(e) {
        var el = e.target;
        if (el.tagName !== 'SELECT') return;
        var item = el.closest('.cp-rg-item'), foot = el.closest('.cp-rg-foot');
        if (item && el.dataset.rgField) {
            var changes = {};
            changes[el.dataset.rgField] = el.value;
            cpRgSetItem(el.closest('.cp-rg').dataset.caid, item.dataset.itemId, changes);
        } else if (foot && cpRgAdd[foot.dataset.caid]) {
            cpRgAdd[foot.dataset.caid].piece = el.value;
            cpRgFormSync(foot.dataset.caid);
        }
    });
    document.addEventListener('input', function(e) {
        var el = e.target;
        if (el.dataset && el.dataset.rg === 'form-name') {
            var add = cpRgAdd[el.closest('.cp-rg-foot').dataset.caid];
            if (add) add.label = el.value;
            return;
        }
        if (!el.classList || !el.classList.contains('cp-rg-maker')) return;
        var id = el.closest('.cp-rg-item').dataset.itemId, caid = el.closest('.cp-rg').dataset.caid;
        // Legends included, as for scroll makers: the server allows one on a court already held.
        cpAcSearch(el, 'cp-rg-drop-' + id, 'cp-rg-mkid-' + id, function(p) {
            var it = cpRgItem(cpRpFind(caid), id);
            el.defaultValue = el.value;   // picked: nothing half-typed is left here
            if (it && parseInt(p.MundaneId, 10) !== it.MakerId) cpRgSetItem(caid, id, { MakerId: p.MundaneId });
        }, true);
    });
    // Picking from the results must not take focus from the search first.
    document.addEventListener('mousedown', function(e) {
        if (e.target.closest && e.target.closest('.cp-rg-drop')) e.preventDefault();
    });
    document.addEventListener('focusout', function(e) {
        var el = e.target, item = el.closest && el.closest('.cp-rg-item');
        if (!item) return;
        var caid = item.closest('.cp-rg').dataset.caid;
        if (el.classList.contains('cp-rg-maker')) {
            if (window.cpAcOpenDrop && item.contains(window.cpAcOpenDrop)) { window.cpAcOpenDrop.style.display = 'none'; window.cpAcUnbind(); }
            if (el.value.trim() === '' && el.defaultValue !== '') {
                el.defaultValue = el.value = '';
                cpRgSetItem(caid, item.dataset.itemId, { MakerId: 0 });
            } else {
                el.value = el.defaultValue;   // typed but never picked
            }
        } else if (el.dataset.rgField === 'Notes' || el.dataset.rgField === 'Label') {
            cpRgSaveText(el);
        }
        // What a peer changed while this item was being edited.
        if (item.dataset.stale) setTimeout(function() { cpRgDraw(caid, false); }, 0);
    });
    document.addEventListener('keydown', function(e) {
        var el = e.target;
        if (e.defaultPrevented || !el.closest) return;
        if (e.key === 'Escape') {
            var box = el.closest('.cp-rg-ask, .cp-rg-form'), out = box && box.querySelector('[data-rg="close"], [data-rg="form-close"]');
            if (out) { e.preventDefault(); cpRgClick(out); }
            else if (el.matches('.cp-rg-item textarea, .cp-rg-item input[type="text"]')) { el.value = el.defaultValue; }
        } else if (e.key === 'Enter' && el.matches('.cp-rg-item input[data-rg-field]')) {
            e.preventDefault();
            cpRgSaveText(el);
        } else if (e.key === 'Enter' && el.dataset.rg === 'form-name') {
            e.preventDefault();
            var save = el.closest('.cp-rg-form').querySelector('[data-rg="form-save"]');
            save.focus();   // Resource Planning will not redraw under a focused field
            cpRgClick(save);
        }
    });

    // Lines (not skipped) set to Scrollery Print — what the bulk print would take.
    window.cpScrolleryCount = function() {
        return courtAwards.filter(function(a) {
            return a.Status !== 'cancelled' && cpTrackGroup('scroll', a.ScrollStatus) === 'print';
        }).length;
    };

    // ---- Print Scrollery scrolls (N) and "K of N printed. Complete those K?" ----
    // The toolbar count follows the model: cpRefreshStatusBar (every chip write and
    // every heartbeat reconcile), a skip/unskip and a removal all call this.
    var CP_SCROLLERY_EMPTY_TIP = 'Set a scroll chip to Scrollery Print to add it here.';
    function cpRefreshScrolleryButton() {
        var btn = gid('cp-scrollery-print-btn');
        if (!btn) return;
        var n = window.cpScrolleryCount();
        var nEl = gid('cp-scrollery-print-n');
        if (nEl) nEl.textContent = n;
        if (btn.hasAttribute('data-cannot-issue')) return;   // server-decided: never enabled
        if (cpPrintBusy) return;   // the preflight owns the disabled state until it answers
        btn.disabled = n === 0;
        if (n === 0) btn.setAttribute('data-tip', CP_SCROLLERY_EMPTY_TIP);
        else btn.removeAttribute('data-tip');
    }

    // The run the officer just printed: [{CourtAwardId, RowVersion}] from the
    // preflight, exactly as printed. Yes completes the ones of these the print log
    // shows printed since cpPendingRunStart (the server's stamp from the preflight),
    // and no others.
    var cpPendingRun = null;
    var cpPendingRunStart = '';
    var cpPrintedCount = 0;
    var cpPrintBusy  = false;

    // The officer's own guarded write to a printed line moves its row_version, and
    // Yes would then read the line as "changed since printing". Every guarded writer
    // calls this on success: the run follows the line only when the write was sent
    // with the run's own token, so a peer's change in between still reads as stale.
    // A line this officer moved off Scrollery Print is still refused by the server.
    function cpPendingRunAdvance(caid, sentRv, newRv) {
        if (!cpPendingRun) return;
        var id = parseInt(caid, 10) || 0;
        for (var i = 0; i < cpPendingRun.length; i++) {
            var l = cpPendingRun[i];
            if (l.CourtAwardId === id) {
                if (l.RowVersion === (parseInt(sentRv, 10) || 0)) l.RowVersion = parseInt(newRv, 10) || 0;
                return;
            }
        }
    }

    function cpPlural(n, one, many) { return n === 1 ? one : many; }
    function cpSkippedItem(s) {
        return (s.Persona || 'Unknown player') + ' — ' + (s.AwardName || 'Unknown award') + ': ' + (s.Reason || '');
    }

    window.cpPrintScrollery = function() {
        var btn = gid('cp-scrollery-print-btn');
        if (!btn || btn.disabled || cpPrintBusy) return;
        // Open the tab now, inside the click, so a popup blocker lets it through; it is
        // pointed at the print once the preflight says which lines will print.
        var tab = null;
        try { tab = window.open('', '_blank'); } catch (e) { tab = null; }
        if (tab) {
            try {
                tab.document.title = 'Preparing scrolls…';
                tab.document.body.innerHTML = '<p style="font:15px system-ui,sans-serif;padding:32px;color:#4a5568">Preparing the Scrollery scrolls…</p>';
            } catch (e) {}
        }
        cpPrintBusy = true;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        var fd = new FormData();
        fd.append('CourtId', courtId);
        post('CourtAjax/scrollery_print_plan', fd).then(function(d) {
            cpPrintBusy = false;
            btn.removeAttribute('aria-busy');
            cpRefreshScrolleryButton();
            if (!d || d.status !== 0) {
                if (tab) try { tab.close(); } catch (e) {}
                if (!d || !d._postFailed) cpAlert((d && d.error) || 'Could not prepare the Scrollery print.');
                return;
            }
            var printable = Array.isArray(d.Printable) ? d.Printable : [];
            var skipped   = Array.isArray(d.Skipped) ? d.Skipped : [];
            if (!printable.length) {
                if (tab) try { tab.close(); } catch (e) {}
                var msg = skipped.length
                    ? 'None of the Scrollery Print lines can print:\n\n' + skipped.map(function(s) { return '• ' + cpSkippedItem(s); }).join('\n')
                    : 'No lines are set to Scrollery Print.';
                cpAlert(msg, 'Print Scrollery scrolls');
                return;
            }
            var ids = printable.map(function(p) { return parseInt(p.CourtAwardId, 10) || 0; });
            // &courtLines=, not &lines=: the render page owns &lines= as its Reason-lines
            // switch and rewrites it when that box is toggled.
            // &configure=1, not &print=1: the tab opens on the render page's options sheet
            // (hand, signature, heading, reason lines, arms) and the officer prints from
            // there, so nothing prints before the run's options have been seen.
            var url = uir + 'Scrollery/court/' + courtId + '&courtLines=' + ids.join(',') + '&configure=1';
            var opened = false;
            if (tab && !tab.closed) {
                try { tab.location.href = url; opened = true; } catch (e) {}
            }
            cpPendingRun = printable.map(function(p) {
                return { CourtAwardId: parseInt(p.CourtAwardId, 10) || 0, RowVersion: parseInt(p.RowVersion, 10) || 0 };
            });
            cpPendingRunStart = String(d.RunStart || '');
            cpShowPrintBar(printable.length, skipped, parseInt(d.Dropped, 10) || 0, opened ? '' : url);
        });
    };

    // printUrl is set only when the tab could not be opened (a blocked popup): the bar
    // then carries a link, and following a link is never blocked.
    // The tab no longer prints on load — it opens on its options sheet — so the bar says
    // where the scrolls went rather than claiming they printed; the complete prompt
    // stays, for after the officer has printed them there.
    function cpShowPrintBar(n, skipped, dropped, printUrl) {
        var bar = gid('cp-print-bar');
        if (!bar) return;
        var text = gid('cp-print-bar-text');
        var what = n + ' Scrollery ' + cpPlural(n, 'scroll', 'scrolls');
        text.textContent = printUrl
            ? what + ' ready to print.'
            : what + ' opened in a new tab — choose the options and print there.';
        if (printUrl) {
            var a = document.createElement('a');
            a.href = printUrl; a.target = '_blank'; a.rel = 'noopener';
            a.textContent = 'Open the print';
            text.appendChild(document.createTextNode(' '));
            text.appendChild(a);
        }
        gid('cp-print-bar-actions').hidden = false;
        gid('cp-print-bar-close').hidden = true;
        // Nothing has printed yet: Yes waits for the print log (cpPrintProgressPoll).
        cpSetPrintProgress(0);

        var sk = gid('cp-print-bar-skipped');
        sk.innerHTML = '';
        if (skipped.length) {
            var head = document.createElement('div');
            head.textContent = skipped.length + ' ' + cpPlural(skipped.length, "line isn't in the print:", "lines aren't in the print:");
            var ul = document.createElement('ul');
            skipped.forEach(function(s) {
                var li = document.createElement('li');
                li.textContent = cpSkippedItem(s);
                ul.appendChild(li);
            });
            sk.appendChild(head);
            sk.appendChild(ul);
        }
        sk.hidden = !skipped.length;

        var note = gid('cp-print-bar-note');
        note.innerHTML = '';
        if (dropped > 0) {
            var p = document.createElement('p');
            p.textContent = dropped + ' more ' + cpPlural(dropped, "wasn't", "weren't") + ' included — print again after completing these.';
            note.appendChild(p);
        }
        note.hidden = !note.childNodes.length;
        bar.hidden = false;
        cpStartPrintProgress();
    }

    // "K of N printed." and Yes = "Complete those K?", enabled only once K >= 1.
    var CP_PRINT_WAIT_TIP = 'Nothing from this run has printed yet. This updates when the scrolls are printed.';
    function cpSetPrintProgress(k) {
        cpPrintedCount = k;
        var n = cpPendingRun ? cpPendingRun.length : 0;
        var prog = gid('cp-print-bar-progress');
        if (prog) prog.textContent = k + ' of ' + n + ' printed.';
        var yes = gid('cp-print-bar-yes');
        var label = gid('cp-print-bar-yes-label');
        if (label) label.textContent = k > 0 ? 'Complete ' + cpPlural(k, 'that one', 'those ' + k) + '?' : 'Complete printed scrolls';
        if (yes) {
            yes.disabled = k < 1;
            if (k < 1) yes.setAttribute('data-tip', CP_PRINT_WAIT_TIP);
            else yes.removeAttribute('data-tip');
        }
    }

    // Re-read K from the print log while the bar is open: on returning to this tab
    // (focus / visibilitychange — Chrome pauses timers in hidden tabs, so those are
    // what catch the officer coming back from the print tab) and on a light interval.
    // A direct fetch rather than post(): post() counts every call as a write, which
    // would make the heartbeat drop its reads while this one is in flight.
    var cpPrintPollTimer = null, cpPrintPollBusy = false;
    function cpPrintProgressPoll() {
        var run = cpPendingRun;
        if (!run || !run.length || cpPrintPollBusy || document.hidden) return;
        cpPrintPollBusy = true;
        var fd = new FormData();
        fd.append('CourtId', courtId);
        fd.append('Lines', JSON.stringify(run));
        fd.append('RunStart', cpPendingRunStart);
        fd.append('DryRun', '1');
        fetch(uir + 'CourtAjax/complete_printed_scrolls', {
            method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function(r) { return r.ok ? r.json() : null; }).catch(function() { return null; }).then(function(d) {
            cpPrintPollBusy = false;
            // Ignore an answer for a run that has since been completed or dismissed.
            if (run !== cpPendingRun || !d || d.status !== 0 || !Array.isArray(d.Printed)) return;
            var yes = gid('cp-print-bar-yes');
            if (yes && yes.getAttribute('aria-busy') === 'true') return;
            cpSetPrintProgress(d.Printed.length);
        });
    }
    function cpStartPrintProgress() {
        cpStopPrintProgress();
        cpPrintPollTimer = setInterval(cpPrintProgressPoll, 5000);
    }
    function cpStopPrintProgress() {
        if (cpPrintPollTimer) { clearInterval(cpPrintPollTimer); cpPrintPollTimer = null; }
    }
    window.addEventListener('focus', cpPrintProgressPoll);
    document.addEventListener('visibilitychange', function() { if (!document.hidden) cpPrintProgressPoll(); });

    window.cpDismissPrintBar = function() {
        cpPendingRun = null;
        cpPendingRunStart = '';
        cpStopPrintProgress();
        var bar = gid('cp-print-bar');
        if (bar) bar.hidden = true;
    };

    window.cpCompletePrinted = function() {
        var run = cpPendingRun;
        var yes = gid('cp-print-bar-yes');
        if (!run || !run.length || cpPrintedCount < 1 || (yes && yes.disabled)) return;
        if (yes) { yes.disabled = true; yes.setAttribute('aria-busy', 'true'); }
        var fd = new FormData();
        fd.append('CourtId', courtId);
        fd.append('Lines', JSON.stringify(run));
        fd.append('RunStart', cpPendingRunStart);
        post('CourtAjax/complete_printed_scrolls', fd).then(function(d) {
            if (yes) yes.removeAttribute('aria-busy');
            if (!d || d.status !== 0) {
                if (yes) yes.disabled = false;
                if (!d || !d._postFailed) cpAlert((d && d.error) || 'Could not set the scrolls to complete.');
                return;
            }
            var done  = Array.isArray(d.Completed) ? d.Completed : [];
            var stale = Array.isArray(d.Stale) ? d.Stale : [];
            var notPrinted = Array.isArray(d.NotPrinted) ? d.NotPrinted.map(function(x) { return parseInt(x, 10) || 0; }) : [];
            // Lines not yet printed stay in the run, so printing the rest and pressing
            // Yes again still completes them; everything else leaves it.
            var remaining = run.filter(function(l) { return notPrinted.indexOf(l.CourtAwardId) !== -1; });
            cpPendingRun = remaining.length ? remaining : null;
            // A line completes only when its row_version still matched the printed one,
            // and the write bumps it by exactly one, so the new token is printed + 1.
            var printedRv = {};
            run.forEach(function(l) { printedRv[String(l.CourtAwardId)] = l.RowVersion; });
            done.forEach(function(caid) {
                var rv = printedRv[String(caid)];
                cpSetScrollStatus(caid, 2, rv != null ? rv + 1 : cpGetRowVersion(caid) + 1);
            });
            var doneMsg = done.length + ' ' + cpPlural(done.length, 'scroll', 'scrolls') + ' set to Complete.';
            if (!stale.length && !cpPendingRun) {
                cpDismissPrintBar();
                cpNotice(doneMsg);
                return;
            }
            if (!stale.length) {
                // Some of the run is still unprinted: keep the bar on those.
                cpNotice(doneMsg);
                var m = cpPendingRun.length;
                gid('cp-print-bar-text').textContent = m + ' Scrollery ' + cpPlural(m, 'scroll', 'scrolls') + ' from this run ' + cpPlural(m, "hasn't", "haven't") + ' printed yet.';
                cpSetPrintProgress(0);
                cpPrintProgressPoll();
                return;
            }
            // Report what was left alone; the heartbeat brings those lines up to date.
            var unprinted = cpPendingRun ? cpPendingRun.length : 0;
            cpPendingRun = null;
            cpStopPrintProgress();
            gid('cp-print-bar-text').textContent = doneMsg;
            gid('cp-print-bar-progress').textContent = '';
            gid('cp-print-bar-actions').hidden = true;
            gid('cp-print-bar-close').hidden = false;
            gid('cp-print-bar-skipped').hidden = true;
            var note = gid('cp-print-bar-note');
            note.innerHTML = '';
            var p = document.createElement('p');
            p.textContent = stale.length + ' ' + cpPlural(stale.length,
                'line changed since printing and was left as it was.',
                'lines changed since printing and were left as they were.');
            note.appendChild(p);
            if (unprinted) {
                var p2 = document.createElement('p');
                p2.textContent = unprinted + ' ' + cpPlural(unprinted, "line hadn't", "lines hadn't") + ' printed yet and ' + cpPlural(unprinted, 'was', 'were') + ' left as ' + cpPlural(unprinted, 'it was.', 'they were.');
                note.appendChild(p2);
            }
            note.hidden = false;
            cpHeartbeatPoll(true);
        });
    };

    // ---- Scroll / regalia status picker ----
    // One shared popover for every chip. position:fixed and measured from the chip, so
    // the overflow-x:auto award list cannot clip it; a scroll or resize closes it rather
    // than leaving it stranded. It lives inside .cp-page so the disabled option's
    // data-tip renders (court-planner.js only tips inside .cp-page).
    var cpTrackMenu = null;
    var cpTrackMenuChip = null;
    var cpTrackSpaceHold = null;   // chip whose picking Space key is still down

    function cpTrackMenuEl() {
        if (cpTrackMenu) return cpTrackMenu;
        cpTrackMenu = document.createElement('div');
        cpTrackMenu.className = 'cp-track-menu';
        cpTrackMenu.id = 'cp-track-menu';
        cpTrackMenu.setAttribute('role', 'listbox');
        cpTrackMenu.hidden = true;
        var list = gid('cp-award-list');
        ((list && list.closest('.cp-page')) || document.body).appendChild(cpTrackMenu);
        cpTrackMenu.addEventListener('click', function(e) {
            var opt = e.target.closest('.cp-track-opt');
            if (opt) cpPickTrackOpt(opt);
        });
        cpTrackMenu.addEventListener('keydown', cpTrackMenuKey);
        return cpTrackMenu;
    }

    function cpPositionTrackMenu(chip, menu) {
        var vv = window.visualViewport;
        var vh = vv ? vv.height : window.innerHeight;
        var vw = vv ? vv.width  : window.innerWidth;
        var r  = chip.getBoundingClientRect();
        var mh = menu.offsetHeight, mw = menu.offsetWidth;
        var top = r.bottom + 4;
        if (top + mh > vh - 8) top = r.top - mh - 4;   // no room below: open upward
        var left = r.left;
        if (left + mw > vw - 8) left = vw - mw - 8;
        menu.style.top  = Math.max(8, top)  + 'px';
        menu.style.left = Math.max(8, left) + 'px';
    }

    window.cpOpenTrackMenu = function(event, chip) {
        if (event) event.stopPropagation();   // a chip click never toggles the row's expand
        if (!chip || chip.getAttribute('aria-busy') === 'true') return;
        if (cpTrackSpaceHold === chip) return;   // the Space that just picked, released
        if (cpTrackMenuChip === chip) { cpCloseTrackMenu(true); return; }
        cpCloseTrackMenu(false);

        var type = chip.dataset.type === 'regalia' ? 'regalia' : 'scroll';
        var cur  = parseInt(chip.dataset.status, 10) || 0;
        var caid = chip.dataset.caid;
        var a    = cpRpFind(caid);
        var printable = !!(a && a.ScrolleryPrintable);
        var items = type === 'regalia' ? cpRgItems(a) : [];
        // Several pieces have several statuses, so the list is where they are set. Regalia
        // that could not be loaded has nothing to set; the open row says so.
        if (type === 'regalia' && !chip.dataset.itemId && (!a || !a.Regalia || items.length > 1)) { cpRgOpenAt(caid); return; }
        var bare = type === 'regalia' && !items.length;

        var menu = cpTrackMenuEl();
        menu.setAttribute('aria-label', cpTrackNoun(type) + ' status');
        function option(act, st, e, on, disabled, hint, piece) {
            return '<div class="cp-track-opt' + (on ? ' cp-track-opt-current' : '') + '" role="option" tabindex="-1"' +
                ' data-act="' + act + '" data-status="' + st + '"' + (piece ? ' data-piece="' + esc(piece) + '"' : '') + ' aria-selected="' + (on ? 'true' : 'false') + '"' +
                (disabled ? ' aria-disabled="true" data-tip="' + esc(CP_SCROLLERY_NO_PRINT) + '"' : '') + '>' +
                '<span class="cp-track-dot" data-type="' + type + '" data-group="' + esc(e.group) + '" aria-hidden="true"></span>' +
                '<span class="cp-track-opt-text">' + esc(e.label) + (hint ? '<small>' + esc(hint) + '</small>' : '') + '</span>' +
                '<i class="fas fa-check cp-track-opt-check" aria-hidden="true"></i></div>';
        }
        var one = chip.dataset.itemId ? cpRgItem(a, chip.dataset.itemId) : items[0];
        var html = '<div class="cp-track-menu-head" aria-hidden="true">' + esc(one ? one.Name : cpTrackNoun(type)) + '</div>';
        if (bare) {
            // No piece yet: what the award suggests, any other piece, or none at all.
            var undecided = cpRgUndecided(a);
            html += (undecided ? option('status', cur, CP_RG_NOT_CHOSEN, true) : option('status', cpTrackValue('regalia', 'pending'), CP_RG_NOT_CHOSEN, false)) +
                ((a.Suggested || {}).Pieces || []).map(function(p) {
                    return option('add', '', { label: 'Add ' + cpRgPiece(p).Name.toLowerCase(), group: 'pending' }, false, false, 'Suggested for this award', p);
                }).join('') +
                option('pick', '', { label: 'Choose a piece', group: 'pending' }, false) +
                option('status', cpTrackValue('regalia', 'notneeded'), cpTrackDef('regalia', cpTrackValue('regalia', 'notneeded')), !undecided && chip.dataset.group === 'notneeded');
        } else {
            CP_TRACK_STATES[type].forEach(function(st) {
                // Scrollery Print is offered only where Scrollery can print the award — but
                // stays enabled on a line already at it, so the officer can move it off.
                var e = cpTrackDef(type, st);
                var disabled = type === 'scroll' && e.group === 'print' && !printable && cur !== st;
                html += option('status', st, e, st === cur, disabled, disabled ? CP_SCROLLERY_NO_PRINT : e.hint);
            });
        }
        menu.innerHTML = html;
        menu.hidden = false;
        cpTrackMenuChip = chip;
        chip.setAttribute('aria-expanded', 'true');
        cpPositionTrackMenu(chip, menu);
        var first = menu.querySelector('.cp-track-opt-current') || menu.querySelector('.cp-track-opt:not([aria-disabled="true"])');
        if (first) first.focus({ preventScroll: true });   // a focus scroll would close it

        window.addEventListener('scroll', cpTrackMenuDismiss, true);
        window.addEventListener('resize', cpTrackMenuDismiss);
        document.addEventListener('pointerdown', cpTrackMenuOutside, true);
    };

    function cpCloseTrackMenu(returnFocus) {
        if (!cpTrackMenuChip) return;
        var chip = cpTrackMenuChip;
        cpTrackMenuChip = null;
        window.removeEventListener('scroll', cpTrackMenuDismiss, true);
        window.removeEventListener('resize', cpTrackMenuDismiss);
        document.removeEventListener('pointerdown', cpTrackMenuOutside, true);
        chip.setAttribute('aria-expanded', 'false');
        if (cpTrackMenu) { cpTrackMenu.hidden = true; cpTrackMenu.innerHTML = ''; }
        if (returnFocus) {
            // A Resource Planning re-render replaces its chips; hand focus to the twin, or,
            // when the line has left the active filter, to that filter (else the grid root).
            var target = document.body.contains(chip) ? chip : (cpRpTwin(chip) || cpRpFocusFallback(chip));
            if (target) target.focus({ preventScroll: true });
        }
        // A Resource Planning render held back while its chip's picker was open.
        if (cpRpDirty) cpRpInvalidate();
    }
    function cpTrackMenuDismiss() { cpCloseTrackMenu(true); }
    function cpTrackMenuOutside(e) {
        if (!cpTrackMenuChip) return;
        if (cpTrackMenu && cpTrackMenu.contains(e.target)) return;
        if (cpTrackMenuChip.contains(e.target)) return;   // the chip's own click closes it
        cpCloseTrackMenu(false);
    }

    function cpTrackMenuKey(e) {
        var opts = Array.prototype.slice.call(cpTrackMenu.querySelectorAll('.cp-track-opt:not([aria-disabled="true"])'));
        var i = opts.indexOf(document.activeElement);
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!opts.length) return;
            var n = e.key === 'ArrowDown' ? (i + 1) % opts.length : (i <= 0 ? opts.length - 1 : i - 1);
            opts[n].focus({ preventScroll: true });
        } else if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
            e.preventDefault();
            // Picking returns focus to the chip on keydown; a browser that activates a
            // button on Space keyup would then re-open the picker. Ignore the chip until
            // that key is released.
            if (e.key !== 'Enter' && cpTrackMenuChip) {
                cpTrackSpaceHold = cpTrackMenuChip;
                document.addEventListener('keyup', function release() {
                    document.removeEventListener('keyup', release, true);
                    setTimeout(function() { cpTrackSpaceHold = null; }, 0);
                }, true);
            }
            if (i >= 0) cpPickTrackOpt(opts[i]);
        } else if (e.key === 'Escape' || e.key === 'Esc') {
            e.preventDefault();
            e.stopPropagation();
            cpCloseTrackMenu(true);
        } else if (e.key === 'Tab') {
            e.preventDefault();
            cpCloseTrackMenu(true);
        }
    }

    // Save the picked state through the explicit-value endpoint, guarded by the line's
    // RowVersion. The chip changes only on success; a stale line reloads (cpStale).
    function cpPickTrackOpt(opt) {
        var chip = cpTrackMenuChip;
        if (!chip || !opt || opt.getAttribute('aria-disabled') === 'true') return;
        var type = chip.dataset.type === 'regalia' ? 'regalia' : 'scroll';
        var st   = parseInt(opt.dataset.status, 10) || 0;
        var caid = parseInt(chip.dataset.caid, 10) || 0;
        var act  = opt.dataset.act, piece = opt.dataset.piece, same = opt.classList.contains('cp-track-opt-current');
        cpCloseTrackMenu(true);
        if (act === 'pick') { cpRgOpenAt(caid, null, true); return; }
        if (same) return;

        chip.setAttribute('aria-busy', 'true');
        var run;
        if (type === 'regalia') {
            var a = cpRpFind(caid), it = chip.dataset.itemId ? cpRgItem(a, chip.dataset.itemId) : cpRgItems(a)[0];
            run = act === 'add' ? cpRgAddPiece(caid, piece)
                : it ? cpRgSetItem(caid, it.ItemId, { Status: st })
                : cpRgSetLine(caid, cpTrackGroup('regalia', st));
        } else {
            run = cpQueueLine(caid, function() {
                var fd = new FormData();
                fd.append('CourtAwardId', caid);
                fd.append('Type', type);
                fd.append('Status', st);
                var sentRv = cpGetRowVersion(caid);
                fd.append('RowVersion', sentRv);
                return post('CourtAjax/set_award_tracking_status', fd).then(function(d) {
                    if (d && d.status === 0) {
                        cpPendingRunAdvance(caid, sentRv, d.RowVersion);
                        cpSetScrollStatus(caid, d.newStatus, d.RowVersion);
                        return;
                    }
                    if (d && d.status === 9) { cpStale(caid); return; }
                    if (!d || !d._postFailed) cpAlert((d && d.error) || 'Could not update tracking status.');
                });
            });
        }
        var rest = function() { chip.removeAttribute('aria-busy'); };
        run.then(rest, rest);
    }

    // ---- One queue per line ----
    // Every write to a line (its chips, makers, pieces, notes, grantor) shares one
    // RowVersion, so they run one after the other: each reads the token the one before
    // it returned instead of racing it. fn runs when the line's turn comes.
    var cpLineWrites = {};   // caid -> the line's last queued write
    var cpLineBusy   = {};   // caid -> true while one of them is on its way
    function cpQueueLine(caid, fn) {
        var run = (cpLineWrites[caid] || Promise.resolve()).catch(function() {}).then(function() {
            cpLineBusy[caid] = true;
            return fn();
        });
        cpLineWrites[caid] = run;
        var settle = function() {
            delete cpLineBusy[caid];
            if (cpLineWrites[caid] === run) delete cpLineWrites[caid];
        };
        run.then(settle, settle);
        return run;
    }

    // ---- Maker rule (scrolls; both tabs) ----
    // The server owns the rule (Court::applyMakerTrackingRule, run by update_award):
    // assigning a maker to a Pending scroll makes it Assigned; clearing the maker from an
    // Assigned one makes it Pending. When it moved the status, update_award answers with
    // ScrollStatus and the line's RowVersion; this applies them. savedRv is the token the
    // maker write itself left the line at (sent + 1).
    function cpApplyMakerTracking(caid, savedRv, d) {
        if (!d || d.RowVersion == null) return;
        var rv = parseInt(d.RowVersion, 10) || 0;
        cpPendingRunAdvance(caid, savedRv, rv);
        cpSetScrollStatus(caid, d.ScrollStatus, Math.max(cpGetRowVersion(caid), rv));
    }

    // Recompute the status bar's tracking counts from the model. Scrolls are counted by
    // line, regalia by piece; a line marked Not Needed with no pieces counts once, and
    // "not chosen" is the lines nobody has settled, skipped ones aside.
    function cpRefreshStatusBar() {
        var counts = { scroll: {}, regalia: { undecided: 0 } };
        function add(type, status) {
            var st = parseInt(cpTrackDef(type, status).value, 10) || 0;   // unknown -> Pending
            counts[type][st] = (counts[type][st] || 0) + 1;
        }
        courtAwards.forEach(function(a) {
            add('scroll', a.ScrollStatus);
            var items = cpRgItems(a);
            items.forEach(function(it) { add('regalia', it.Status); });
            if (items.length || !a.Regalia) return;
            if (!cpRgUndecided(a)) add('regalia', cpRgStatus(a));
            else if (a.Status !== 'cancelled') counts.regalia.undecided++;
        });
        document.querySelectorAll('.cp-status-bar [data-sb]').forEach(function(el) {
            var k = String(el.dataset.sb).split('-');
            var n = (counts[k[0]] && counts[k[0]][k[1]]) || 0;
            el.textContent = n;
            if (el.parentNode) el.parentNode.hidden = !n;   // zero counts stay out of the bar
        });
        // Separators: every shown status but the first in its group gets the leading comma;
        // "none" stands in when the whole group is zero.
        ['scroll', 'regalia'].forEach(function(t) {
            var wrap = document.querySelector('.cp-status-bar .cp-sb-' + t);
            if (!wrap) return;
            var first = true;
            wrap.querySelectorAll('.cp-stat').forEach(function(sp) {
                var show = !sp.hidden;
                sp.classList.toggle('cp-stat-sep', show && !first);
                if (show) first = false;
            });
            var none = wrap.querySelector('.cp-stat-none');
            if (none) none.hidden = !first;
        });
        cpRefreshScrolleryButton();
    }

    function cpRefreshProgress() {
        var prog = document.getElementById('cp-sb-progress');
        if (!prog) return;
        var rows = document.querySelectorAll('#cp-award-list .cp-award-row');
        var granted = 0, skipped = 0, total = 0;
        rows.forEach(function(row) {
            total++;
            if (row.classList.contains('cp-granted')) granted++;
            else if (row.classList.contains('cp-skipped')) skipped++;
        });
        var remaining = total - granted - skipped;
        prog.innerHTML =
            '<span style="color:#276749;font-weight:600"><i class="fas fa-check-circle"></i> ' + granted + ' granted</span>' +
            (skipped > 0 ? ' &nbsp;<span style="color:#718096">' + skipped + ' skipped</span>' : '') +
            ' &nbsp;<span style="color:#4a5568">' + remaining + ' remaining</span>';
        // Mirror into the phone sticky run bar (mobile-only element).
        var mini = document.getElementById('cp-mini-progress');
        if (mini) mini.textContent = granted + ' of ' + total + ' granted';
    }
    // Initialise progress counter on page load
    if (document.querySelector('#cp-sb-progress')) cpRefreshProgress();

    // Drop an award from the client model when its DOM row is removed. Removing only the
    // row left the entry in window.courtAwards, so the Court Script sheets — which read
    // the model, not the DOM — kept printing an award the officer had already removed.
    // Spliced in place so the bare `courtAwards` reference elsewhere sees it too.
    function cpDropAwardFromModel(caid) {
        var awards = window.courtAwards;
        if (!Array.isArray(awards)) return;
        for (var i = awards.length - 1; i >= 0; i--) {
            if (String(awards[i].CourtAwardId) === String(caid)) awards.splice(i, 1);
        }
        delete cpRowEdits[caid];   // nothing left to autosave: its fields are gone
        cpRefreshStatusBar();   // the row is gone: recount the bar and the print button
        cpRpInvalidate();
    }

    // Re-sort the client model (window.courtAwards) into the given DOM id order and
    // restamp SortOrder. Every reorder path (drag, the up/down arrows, the two sort
    // buttons) funnels through cpSaveOrder(), so doing this here keeps the model in
    // step with the screen for all of them at once. Without it the Court Script sheet
    // builders — which read window.courtAwards via cpScriptActiveAwards() — would print
    // the original server order after an unreloaded reorder. The heartbeat reconcile
    // paths call it too, so a peer whose rows the server moves also prints in step.
    // Called BEFORE the POST, not in .then(): on a failed save the DOM has already
    // moved, and leaving the model behind would recreate exactly the screen-vs-paper
    // mismatch this guards against. The existing failure path tells the officer to
    // refresh, which reloads DOM and model together from the server's canonical order.
    //
    // `order` is the whole running order as line keys (see cpLineKey), notes included.
    // SortOrder is restamped by position in THAT list for awards and notes alike, so
    // the two models stay in one number space and the Order of Court sheet can merge
    // them. A caller that left the notes out would strand them on stale numbers.
    function cpSyncAwardOrder(order) {
        var awards = window.courtAwards;
        if (!Array.isArray(awards)) return;
        var byId = {};
        awards.forEach(function(a) { byId[String(a.CourtAwardId)] = a; });
        var noteByKey = {};
        (window.courtNotes || []).forEach(function(n) { noteByKey['n' + n.CourtNoteId] = n; });
        var ordered = [];
        var pos = 0;
        order.forEach(function(id) {
            pos++;
            var n = noteByKey[String(id)];
            if (n) { n.SortOrder = pos; return; }
            var a = byId[String(id)];
            if (a && ordered.indexOf(a) === -1) { a.SortOrder = pos; ordered.push(a); }
        });
        // Anything the caller's id list does not name keeps its relative order at the
        // end. Both removal paths (cpDoRemoveAward and cpRemoveAwardRow/Send-to-Local)
        // now splice the model alongside the DOM row, so a removed award never lands
        // here. What can still reach it is the legacy light reconcile payload, which
        // has no removal handling of its own.
        awards.forEach(function(a) { if (ordered.indexOf(a) === -1) { a.SortOrder = ++pos; ordered.push(a); } });
        awards.length = 0;
        Array.prototype.push.apply(awards, ordered);
        cpRpInvalidate();   // every reorder path lands here: Resource Planning follows
    }

    function cpSaveOrder() {
        var order = cpLineRows().map(cpLineKey);
        cpSyncAwardOrder(order);
        var fd    = new FormData();
        fd.append('CourtId', courtId);
        fd.append('Order',   JSON.stringify(order));
        post('CourtAjax/reorder_awards', fd).then(function(d) {
            // Report server-side reorder failures; network failures already toast via post().
            if (d && d.status !== 0 && !d._postFailed) {
                cpAlert(d.error || 'Could not save the new order. Please refresh and try again.');
            }
        });
    }

    // ---- Row autosave ----
    // A row saves CP_AUTOSAVE_MS after the last activity inside it. Each edit bumps
    // rev; a save records the rev it sent, so an edit made while it is in flight leaves
    // the row pending and arms another save. One save at a time per row: update_award
    // is optimistically locked, and a second post would race the first's row_version.
    var CP_AUTOSAVE_MS = 3000;
    var cpRowEdits = {};

    function cpRowEdit(caid) {
        return cpRowEdits[caid] || (cpRowEdits[caid] = { rev: 0, savedRev: 0, timer: 0, saving: false });
    }

    function cpRowPending(edit) {
        return edit.rev !== edit.savedRev;
    }

    function cpSyncRowSave(caid) {
        var btn = document.querySelector('#cp-aw-expand-' + caid + ' .cp-row-save');
        if (!btn) return;
        var pending = cpRowPending(cpRowEdit(caid));
        btn.classList.toggle('is-saved', !pending);
        btn.innerHTML = pending ? '<i class="fas fa-save"></i> Save' : '<i class="fas fa-check"></i> Saved';
    }

    // cpAcSearch blanks the hidden id on every keystroke, so a half-typed maker search
    // reads as "no maker". Saving then would clear the real one (and its tracking
    // status), so the row waits for a pick.
    function cpMakerPickPending(caid) {
        var text = gid('cp-scroll-maker-text-' + caid);
        var id   = gid('cp-scroll-maker-id-' + caid);
        return !!text && !!id && text.value.trim() !== '' && !(parseInt(id.value, 10) > 0);
    }

    function cpRowArm(caid) {
        var edit = cpRowEdit(caid);
        clearTimeout(edit.timer);
        edit.timer = setTimeout(function() {
            if (gid('cp-notes-' + caid) && cpRowPending(edit) && !edit.saving && !cpMakerPickPending(caid)) {
                cpSaveAward(caid);
            }
        }, CP_AUTOSAVE_MS);
    }

    window.cpRowMarkDirty = function(caid) {
        cpRowEdit(caid).rev++;
        cpSyncRowSave(caid);
        cpRowArm(caid);
    };

    function cpRowCaid(el) {
        var panel = el.closest('.cp-award-row-expand');
        return panel ? parseInt(panel.id.replace('cp-aw-expand-', ''), 10) : 0;
    }

    gid('cp-award-list').addEventListener('input', function(e) {
        var caid = cpRowCaid(e.target);
        // Regalia saves piece by piece (cpRgWrite), not with the row.
        if (caid && !e.target.closest('.cp-rg')) cpRowMarkDirty(caid);
    });
    ['keydown', 'pointerdown'].forEach(function(type) {
        gid('cp-award-list').addEventListener(type, function(e) {
            var caid = cpRowCaid(e.target);
            if (caid && cpRowPending(cpRowEdit(caid))) cpRowArm(caid);
        });
    });

    // Leaving the page inside the three seconds must not lose the edit. Nothing queued
    // gets its turn once the page is gone, so what is unsent goes out now, each write
    // guarded by the RowVersion the ones before it will leave.
    window.addEventListener('pagehide', function() {
        cpPageLeaving = true;
        var next = {};
        function version(caid) {
            if (next[caid] == null) next[caid] = cpGetRowVersion(caid) + (cpLineBusy[caid] ? 1 : 0);
            return next[caid]++;
        }
        Object.keys(cpRowEdits).forEach(function(caid) {
            var edit = cpRowEdits[caid];
            if (cpRowPending(edit) && !edit.sending && !cpMakerPickPending(caid)) cpSendAward(caid, edit, version(caid));
        });
        document.querySelectorAll('.cp-rg-item [data-rg-field]').forEach(function(el) {
            if (el.tagName === 'SELECT' || el.value === el.defaultValue) return;
            var fd = new FormData();
            fd.append('ItemId', el.closest('.cp-rg-item').dataset.itemId);
            fd.append(el.dataset.rgField, el.value);
            fd.append('RowVersion', version(el.closest('.cp-rg').dataset.caid));
            post('CourtAjax/regalia_item_update', fd, true);
        });
    });

    // ---- Save award (notes, pass_to_local, scroll maker) ----
    // It waits its turn on the line's queue; the fields are read when that turn comes.
    window.cpSaveAward = function(caid) {
        var edit = cpRowEdit(caid);
        if (edit.saving) return edit.run;
        clearTimeout(edit.timer);
        edit.saving = true;
        // An edit made while it was on its way arms another save; a refused one does not.
        var over = function() { edit.saving = false; if (edit.rev !== edit.sentRev) cpRowArm(caid); };
        edit.run = cpQueueLine(caid, function() { return gid('cp-notes-' + caid) ? cpSendAward(caid, edit) : null; });
        edit.run.then(over, over);
        return edit.run;
    };

    function cpSendAward(caid, edit, rowVersion) {
        edit.sending = true;
        var sentEdit = edit.sentRev = edit.rev;
        var notes          = gid('cp-notes-' + caid).value;
        var pubCommentEl    = gid('cp-pubcomment-' + caid);
        var publicComment   = pubCommentEl ? pubCommentEl.value : '';
        var ptlEl          = gid('cp-ptl-' + caid);
        var ptl            = ptlEl ? (ptlEl.checked ? 1 : 0) : 0;
        var scrollMakerEl  = gid('cp-scroll-maker-id-'  + caid);
        var fd     = new FormData();
        fd.append('CourtAwardId',  caid);
        fd.append('Notes',         notes);
        fd.append('PublicComment', publicComment);
        // Item 4 (UI half): an empty Public Comment is ambiguous on its own — the server
        // publishes the recommendation's PRIVATE reason as the public citation when this
        // field is empty, which is right for "never touched" and wrong for "the officer
        // pressed (Clear)". The client is the only place that knows which happened, so it
        // says so explicitly instead of leaving the server to guess from ''. An older
        // server simply ignores the extra key.
        // Send it on every save of a row that has the field, not only when set: an
        // omitted key means "leave alone" server-side, so a 1-only post made (Undo
        // clear) unable to un-clear a row the server had already flagged.
        var pcWrap = gid('cp-pcwrap-' + caid);
        if (pcWrap) {
            fd.append('PublicCommentCleared', (pcWrap.dataset.recCleared === '1' && publicComment === '') ? 1 : 0);
        }
        // The cp-ptl checkbox only renders on a PARK court. On a kingdom court
        // the element is absent, and posting the fallback 0 blind-cleared a flag
        // the kingdom UI never shows. Now that an omitted key means "leave
        // alone", simply not sending it is the whole fix.
        if (ptlEl) { fd.append('PassToLocal', ptl); }
        // QW#4: update_award writes FIELDS only — never status (the server ignores it
        // now). Lifecycle moves solely through grant/skip/stage/set-status, so a stale
        // field-save can no longer drag a row's status backward.
        fd.append('ScrollMakerId',  scrollMakerEl  ? (parseInt(scrollMakerEl.value,  10) || 0) : 0);
        // S5 optimistic lock: thread our last-known row_version so a stale save is rejected.
        var sentRv = rowVersion != null ? rowVersion : cpGetRowVersion(caid);
        fd.append('RowVersion',    sentRv);
        // The maker and persona text this save posts, captured at the same moment: the
        // .then below uses these, not a re-read of the hidden inputs, which a later pick
        // may have changed by the time the answer lands.
        var smId = scrollMakerEl  ? (parseInt(scrollMakerEl.value,  10) || 0) : 0;
        var smTxEl = gid('cp-scroll-maker-text-'  + caid);
        var smTxVal = smTxEl ? smTxEl.value : '';
        return post('CourtAjax/update_award', fd).then(function(d) {
            edit.sending = false;
            if (d && d.status === 9) { cpStale(caid); return; }
            if (d.status === 0) {
                edit.savedRev = sentEdit;
                cpSyncRowSave(caid);
                // Guarded write won: the server row is now old+1. update_award returns a
                // token only when the maker rule moved a status, so bump locally (the heartbeat also reconciles it).
                cpBumpRowVersion(caid);
                cpPendingRunAdvance(caid, sentRv, sentRv + 1);
                // The maker this save posted is now the line's maker: write it to
                // the model so Resource Planning (which reads only the model) shows them.
                // A persona is read from the text box only when the id changed (a pick):
                // with the same id, typed-but-unpicked text must not rename the maker.
                var sa = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
                if (sa) {
                    sa.Notes         = notes;
                    sa.PublicComment = publicComment;
                    if (pcWrap) sa.PublicCommentCleared = fd.get('PublicCommentCleared') === '1';
                    if (ptlEl)  sa.PassToLocal = !!ptl;
                    var smWas = parseInt(sa.ScrollMakerId, 10)  || 0;
                    sa.ScrollMakerPersona  = !smId ? '' : (smId !== smWas && smTxEl ? smTxVal : (sa.ScrollMakerPersona || ''));
                    sa.ScrollMakerId       = smId || null;
                }
                // Maker rules ran server-side; apply any status they moved.
                cpApplyMakerTracking(caid, sentRv + 1, d);
                cpRpInvalidate();
                // Update Pass-to-Local badge in row header — but ONLY when this
                // save actually carried the flag. On a kingdom court the checkbox
                // does not render, so ptl is a meaningless 0; syncing on it would
                // strip a badge whose flag the server (correctly) left untouched.
                var flagsEl = ptlEl ? document.querySelector('#cp-aw-' + caid + ' .cp-award-flags') : null;
                if (flagsEl) {
                    var existing = flagsEl.querySelector('.cp-flag-local');
                    if (ptl && !existing) {
                        var span = document.createElement('span');
                        span.className = 'cp-flag-local';
                        span.dataset.tip = 'Pass to Local — this award will be handed down to the recipient\'s home park to grant at their court.';
                        span.innerHTML = '<i class="fas fa-arrow-down"></i>';
                        flagsEl.insertBefore(span, flagsEl.firstChild);
                    } else if (!ptl && existing) {
                        existing.remove();
                    }
                }
                // Update note bubble
                var nameEl = document.querySelector('#cp-aw-' + caid + ' .cp-award-name');
                if (nameEl) {
                    var existingNoteBtn = nameEl.querySelector('.cp-note-btn');
                    if (notes) {
                        if (!existingNoteBtn) {
                            var nb = document.createElement('button');
                            nb.className = 'cp-note-btn';
                            nb.dataset.tip = 'View note';
                            nb.innerHTML = '<i class="fas fa-comment-alt"></i>';
                            nb.dataset.note = notes;
                            nb.addEventListener('click', function(e) { e.stopPropagation(); cpShowNote(this); });
                            nameEl.appendChild(nb);
                        } else {
                            existingNoteBtn.dataset.note = notes;
                        }
                    } else if (existingNoteBtn) {
                        existingNoteBtn.remove();
                    }
                }
            } else if (!d._postFailed) {
                cpAlert(d.error || 'Could not save.');
            }
        });
    }

    // ---- Pass to Local control + Send-to-Local action (kingdom/principality courts) ----
    function cpPtlControlHtml(caid, recId, passToLocal) {
        if (courtIsKingdom) {
            if (!recId) return '';
            return '<div class="cp-expand-label">Pass to Local</div>' +
                '<button type="button" class="cp-btn-sm cp-btn-outline cp-send-local-btn" style="margin-top:4px" ' +
                'data-cp-guarded="given" ' +
                'data-cp-tip-open="Would you rather this award be given by their local park? Click here to remove from this Court and send to the local monarchy." ' +
                'data-tip="Would you rather this award be given by their local park? Click here to remove from this Court and send to the local monarchy." ' +
                'onclick="cpSendToLocal(' + caid + ')"><i class="fas fa-arrow-down"></i> Send to Local Park</button>';
        }
        return '<div class="cp-expand-label">Pass to Local</div>' +
            '<label class="cp-ptl-label" style="margin-top:4px">' +
            '<input type="checkbox" class="cp-ptl-check" id="cp-ptl-' + caid + '"' + (passToLocal ? ' checked' : '') + '>' +
            '<span style="font-size:13px;color:#4a5568">Kingdom approves — Park to give</span></label>';
    }

    function cpPtlBlockHtml(caid, recId, passToLocal) {
        var control = cpPtlControlHtml(caid, recId, passToLocal);
        return control ? '<div class="cp-expand-ptl">' + control + '</div>' : '';
    }

    // The "No awards planned yet" placeholder shows only while the list has no lines
    // at all — a court holding nothing but notes is not empty.
    function cpSyncEmptyState() {
        var empty = gid('cp-award-empty');
        if (cpLineRows().length > 0) { if (empty) empty.remove(); return; }
        if (empty) return;
        empty = document.createElement('div');
        empty.className = 'cp-award-empty';
        empty.id = 'cp-award-empty';
        empty.innerHTML = '<i class="fas fa-award" style="font-size:28px;opacity:.3;margin-bottom:10px;display:block"></i>No awards planned yet.';
        gid('cp-award-list').appendChild(empty);
    }

    function cpRemoveAwardRow(caid) {
        var row = gid('cp-aw-' + caid);
        if (row) row.remove();
        cpDropAwardFromModel(caid);
        var remaining = document.querySelectorAll('#cp-award-list .cp-award-row').length;
        cpSyncEmptyState();
        var cnt = gid('cp-award-count');
        if (cnt) cnt.textContent = '(' + remaining + ')';
        if (typeof cpRenumberRows === 'function') cpRenumberRows();
    }

    // Save what a row still holds unsaved; resolves true when nothing is left waiting.
    function cpRowFlush(caid) {
        var edit = cpRowEdit(caid), rg = gid('cp-rg-' + caid);
        return Promise.resolve(edit.saving ? edit.run : null).then(function() {
            return cpRowPending(edit) && !cpMakerPickPending(caid) ? cpSaveAward(caid) : null;
        }).then(function() { return cpLineWrites[caid]; }).then(function() {
            return !cpRowPending(edit) && !(rg && cpRgDirty(rg));
        });
    }

    // ---- Move an open award to another court of the kingdom ----
    var cpMoveTargets = <?= json_encode($MoveTargets ?? []) ?>;
    window.cpMoveToCourt = function(caid) {
        var ov = document.createElement('div');
        ov.className = 'cp-overlay';
        ov.style.display = 'flex';
        ov.setAttribute('role', 'dialog');
        ov.setAttribute('aria-modal', 'true');
        var opts = cpMoveTargets.map(function(t) {
            return '<option value="' + t.CourtId + '">' + esc(t.Label) + '</option>';
        }).join('');
        ov.innerHTML =
            '<div class="cp-modal cp-modal-sm">' +
              '<div class="cp-modal-header"><h3>Move to another court</h3>' +
                '<button class="cp-modal-close" type="button" aria-label="Close" data-cp-cancel>&times;</button></div>' +
              '<div class="cp-modal-body"><p class="cp-modal-lead">This removes the award from this court and adds it to the end of the court you pick.</p>' +
                '<label for="cp-move-target" class="cp-expand-label">Destination court</label>' +
                '<select id="cp-move-target" class="cp-move-select">' + opts + '</select></div>' +
              '<div class="cp-modal-footer">' +
                '<button class="cp-btn-outline" type="button" data-cp-cancel>Cancel</button>' +
                '<button class="cp-btn-primary" type="button" data-cp-ok>Move</button>' +
              '</div>' +
            '</div>';
        function close() { ov.remove(); }
        ov.addEventListener('click', function(e) {
            if (e.target === ov || e.target.closest('[data-cp-cancel]')) { close(); return; }
            if (!e.target.closest('[data-cp-ok]')) return;
            var target = parseInt(ov.querySelector('#cp-move-target').value, 10);
            if (!target) return;
            close();
            var fd = new FormData();
            fd.append('CourtAwardId', caid);
            fd.append('TargetCourtId', target);
            // The line keeps its makers, pieces and notes on the other court, so an edit
            // still waiting to autosave goes with it.
            cpRowFlush(caid).then(function(saved) {
                if (!saved) {
                    cpAlert('This award has changes that are not saved. Save them, then move it.', 'Could not move award');
                    return;
                }
                return post('CourtAjax/move_award', fd).then(function(d) {
                    if (d.status === 0) {
                        cpRemoveAwardRow(caid);
                    } else if (!d._postFailed) {
                        cpAlert(d.error || 'Could not move the award.', 'Could not move award');
                    }
                });
            });
        });
        document.body.appendChild(ov);
        var sel = ov.querySelector('#cp-move-target');
        if (sel) setTimeout(function() { sel.focus(); }, 30);
    };

    window.cpSendToLocal = function(caid) {
        var body = 'Would you rather this award be given by their local park? This removes it from this Court and sends it to the local monarchy.' + cpRgLineLoss(cpRpFind(caid));
        function doSend() {
            var fd = new FormData();
            fd.append('CourtAwardId', caid);
            post('CourtAjax/pass_award_to_local', fd).then(function(d) {
                if (d.status === 0) {
                    cpRemoveAwardRow(caid);
                } else if (!d._postFailed) {
                    // QW#9: no native alert — route through the app's non-blocking dialog.
                    cpAlert(d.error || 'Could not send to local.', 'Could not send to local');
                }
            });
        }
        // QW#9: cpConfirm prefers tnConfirm and falls back to a DOM dialog — never confirm().
        cpConfirm({ title: 'Send to local park?', body: body, confirmLabel: 'Send to Local', danger: true, onConfirm: doSend });
    };

    // ---- Public Comment: rec-reason helper text ----
    // Mirrors the server-rendered field, all three states: untouched (rec text as a
    // ghost hint + Start/Clear), cleared (marker + Undo), and Monarchy Only (the rec's
    // reason is officer-only reference text and nothing offers it as the citation).
    // The officer-only line under a Monarchy Only row's notice. A caller who may not see
    // the rec (e.g. a park officer on a kingdom-level hide) gets no reason from the server.
    // Plain text (callers escape it), so the reconcile can compare it to textContent.
    function cpMonarchyReasonText(recReason) {
        return recReason ? 'Officers only: ' + recReason : 'Its reason is visible only to officers at the recommendation\u2019s level.';
    }

    // Corner-iconed box marking a textarea as public or internal (court-planner.css).
    function cpFieldBoxHtml(kind, textareaHtml) {
        return '<div class="cp-fieldbox cp-fieldbox-' + kind + '">' + textareaHtml +
            '<i class="fas ' + (kind === 'public' ? 'fa-bullhorn' : 'fa-eye-slash') + ' cp-fieldbox-icon" aria-hidden="true"></i></div>';
    }

    function cpPubCommentFieldHtml(caid, recReason, publicComment, cleared, recMonarchyOnly) {
        recReason     = recReason || '';
        publicComment = publicComment || '';
        var label = '<div class="cp-pc-label-row"><span class="cp-expand-label" style="margin-bottom:0">Public Comment</span>';
        if (recMonarchyOnly) {
            // data-rec-cleared is the line's persisted flag, posted back unchanged on save;
            // the hidden reason is withheld by RecMonarchyOnly, not by forcing it to 1.
            return label + '</div>' +
                '<div class="cp-pubcomment-wrap" id="cp-pcwrap-' + caid + '" data-rec-engaged="1" data-rec-cleared="' + (cleared ? '1' : '0') + '" data-rec-monarchy="1">' +
                cpFieldBoxHtml('public', '<textarea class="cp-notes-area" id="cp-pubcomment-' + caid + '" aria-label="Public comment (shown on the Court Report)" placeholder="Shown on the public Court Report…">' + esc(publicComment) + '</textarea>') +
                '<div class="cp-pc-monarchy" id="cp-pc-monarchy-' + caid + '"><i class="fas fa-eye-slash" aria-hidden="true"></i> Monarchy Only recommendation \u2014 its reason is never published. Type a public comment above if you want one.' +
                '<div class="cp-pc-monarchy-reason">' + esc(cpMonarchyReasonText(recReason)) + '</div>' +
                '</div></div>';
        }
        var triggered = recReason !== '' && publicComment === '';
        var isCleared = triggered && !!cleared;
        if (isCleared) {
            return label + '</div>' +
                '<div class="cp-pubcomment-wrap" id="cp-pcwrap-' + caid + '" data-rec-engaged="1" data-rec-cleared="1" data-rec-text="' + esc(recReason) + '">' +
                cpFieldBoxHtml('public', '<textarea class="cp-notes-area" id="cp-pubcomment-' + caid + '" placeholder="Shown on the public Court Report…"></textarea>') +
                '<div class="cp-rec-hint" id="cp-rec-hint-' + caid + '" style="display:none">' + esc(recReason) + '</div>' +
                '<div class="cp-pc-cleared" id="cp-pc-cleared-' + caid + '"><i class="fas fa-eye-slash"></i> Marked as cleared \u2014 this row is ' +
                'flagged not to inherit the recommendation\u2019s wording. ' +
                '<button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(' + caid + ',\'restore\')">(Undo clear)</button></div></div>';
        }
        var buttons = triggered
            ? '<button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(' + caid + ',\'start\')">(Start from Rec)</button>' +
              '<button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(' + caid + ',\'clear\')">(Clear)</button>'
            : '';
        var taFocus = triggered ? ' onfocus="cpRecHintFocus(' + caid + ')"' : '';
        var hint = triggered
            ? '<div class="cp-rec-hint" id="cp-rec-hint-' + caid + '">' + esc(recReason) + '</div>'
            : '';
        return label + buttons + '</div>' +
            // data-rec-cleared must be present (not undefined) on every row: the save
            // predicate and the reconcile sync both read dataset.recCleared, and an
            // absent attribute reads as undefined rather than '0'.
            '<div class="cp-pubcomment-wrap" id="cp-pcwrap-' + caid + '" data-rec-engaged="0" data-rec-cleared="0">' +
            cpFieldBoxHtml('public', '<textarea class="cp-notes-area" id="cp-pubcomment-' + caid + '"' + (triggered ? '' : ' placeholder="Shown on the public Court Report…"') + taFocus + '>' + esc(publicComment) + '</textarea>') +
            hint + '</div>';
    }

    function cpRecHintEngage(caid) {
        var wrap = gid('cp-pcwrap-' + caid);
        var hint = gid('cp-rec-hint-' + caid);
        var ta   = gid('cp-pubcomment-' + caid);
        var labelRow = wrap ? wrap.previousElementSibling : null;
        if (labelRow && labelRow.classList.contains('cp-pc-label-row')) {
            labelRow.querySelectorAll('.cp-rec-hint-btn').forEach(function(b) { b.style.display = 'none'; });
        }
        if (ta) ta.removeAttribute('onfocus');
        if (wrap) wrap.dataset.recEngaged = '1';
        if (hint) hint.style.display = 'none';
    }

    window.cpRecHintFocus = function(caid) {
        var wrap = gid('cp-pcwrap-' + caid);
        if (!wrap || wrap.dataset.recEngaged === '1' || wrap.dataset.recMonarchy === '1') return;
        var ta   = gid('cp-pubcomment-' + caid);
        var hint = gid('cp-rec-hint-' + caid);
        if (ta && hint && !ta.value) ta.value = hint.textContent;
        cpRecHintEngage(caid);
    };

    window.cpRecHintAction = function(caid, action) {
        var ta   = gid('cp-pubcomment-' + caid);
        var hint = gid('cp-rec-hint-' + caid);
        if (!ta) return;
        var mw = gid('cp-pcwrap-' + caid);
        if (mw && mw.dataset.recMonarchy === '1') return; // a hidden rec's reason is never offered
        if (action === 'start') {
            if (hint) ta.value = hint.textContent;
            cpRecHintEngage(caid);
            ta.focus();
            ta.setSelectionRange(ta.value.length, ta.value.length);
        } else if (action === 'clear') {
            var wrap = gid('cp-pcwrap-' + caid);
            var text = hint ? hint.textContent : '';
            cpRecHintEngage(caid);
            ta.value = '';
            // "Never touched" and "deliberately cleared" must not look the same. An
            // untouched row still shows the rec text as a hint with its two buttons; a
            // cleared row shows this marker and an explicit way back, and its save posts
            // PublicCommentCleared.
            // The flag now round-trips: ork_court_award.public_comment_cleared persists
            // it, commitStagedAward honors it, getCourtAwards returns it, and the row
            // markup above re-renders this same cleared state on reload.
            if (wrap) {
                wrap.dataset.recCleared = '1';
                if (text) wrap.dataset.recText = text;
                var mark = gid('cp-pc-cleared-' + caid);
                if (!mark) {
                    mark = document.createElement('div');
                    mark.className = 'cp-pc-cleared';
                    mark.id = 'cp-pc-cleared-' + caid;
                    mark.innerHTML = '<i class="fas fa-eye-slash"></i> Marked as cleared \u2014 this row is ' +
                        'flagged not to inherit the recommendation\u2019s wording. ' +
                        '<button type="button" class="cp-rec-hint-btn" onclick="cpRecHintAction(' + caid + ',\'restore\')">(Undo clear)</button>';
                    wrap.appendChild(mark);
                }
                mark.style.display = '';
            }
            ta.focus();
        } else if (action === 'restore') {
            // Back to the untouched state: the rec text returns as a hint, and the save
            // stops sending the cleared flag.
            var w2 = gid('cp-pcwrap-' + caid);
            if (w2) {
                w2.dataset.recCleared = '0';
                var m2 = gid('cp-pc-cleared-' + caid);
                if (m2) m2.style.display = 'none';
                if (hint && w2.dataset.recText) { hint.textContent = w2.dataset.recText; hint.style.display = ''; }
            }
            ta.focus();
        }
        cpRowMarkDirty(caid);
    };

    // ---- Shared row-status renderer (keeps DOM, badge, and model in sync) ----
    // Rebuilds the published-mode action controls for a row from its status.
    function cpStatusActionsHtml(caid, status) {
        if (status === 'staged') {
            if (cpMode === 'run') {
                return '<div class="cp-grant-actions" onclick="event.stopPropagation()">' +
                    '<span class="cp-grant-static" style="font-size:12px;color:#276749;font-weight:700"><i class="fas fa-check-circle"></i> Given</span>' +
                    '<button class="cp-btn-undo" onclick="cpUnstageAward(' + caid + ')" data-tip="Undo this grant"><i class="fas fa-undo"></i> Undo</button></div>';
            }
            return '<div class="cp-grant-actions" onclick="event.stopPropagation()">' +
                '<button class="cp-btn-undo" onclick="cpUnstageAward(' + caid + ')" data-tip="Un-stage — return to planned (nothing is recorded until finalize)"><i class="fas fa-undo"></i> Undo</button></div>';
        }
        if (status === 'given') {
            return '<span class="cp-grant-static" style="font-size:12px;color:#276749;font-weight:700"><i class="fas fa-check-circle"></i> Granted</span>';
        }
        if (status === 'cancelled') {
            // QW#7: inline Un-skip returns the row to planned (server-guarded vs given rows).
            return '<div class="cp-grant-actions" onclick="event.stopPropagation()">' +
                '<span class="cp-grant-static" style="font-size:12px;color:#718096;font-weight:700"><i class="fas fa-forward"></i> Skipped</span>' +
                '<button class="cp-btn-unskip" onclick="cpUnskipAward(' + caid + ')" data-tip="Un-skip — return this award to planned" aria-label="Un-skip award, return to planned"><i class="fas fa-undo"></i> Un-skip</button></div>';
        }
        // planned / announced
        return '<div class="cp-grant-actions" onclick="event.stopPropagation()">' +
            '<button class="cp-btn-grant" onclick="cpGrantAward(' + caid + ')"><i class="fas fa-check"></i> Grant</button>' +
            '<button class="cp-btn-skip" onclick="cpSkipAward(' + caid + ')"><i class="fas fa-forward"></i> Skip</button></div>';
    }

    // Item 13: every row action whose server call is guarded against a resolved status
    // carries data-cp-guarded="given". Reorder was the only control actually locked once
    // a row reached 'given'; the rest of the expand panel rendered live and relied on the
    // server refusing — which is exactly how finding 10 happened (the refusal came AFTER
    // an earlier side-effecting step had already run). Disable them for real, and say why
    // in the tooltip (data-tip, never native title=). Mirrors the disabled-chip pattern
    // Court_record.tpl's cpRecSetRowUi already uses.
    var CP_GUARD_TIP = 'Already recorded in the player registry \u2014 this line can no longer be removed from the court.';
    function cpSyncRowGuards(caid, status) {
        var row = gid('cp-aw-' + caid);
        if (!row) return;
        // The REAL status, not the run-mode display status: a 'staged' row reads as
        // Given on screen but is still removable (and still undoable) until finalize.
        var lock = (status === 'given');
        row.querySelectorAll('[data-cp-guarded="given"]').forEach(function(el) {
            el.disabled = lock;
            el.setAttribute('data-tip', lock ? CP_GUARD_TIP : (el.dataset.cpTipOpen || ''));
        });
    }

    window.cpSetRowStatus = function(caid, status) {
        var row = gid('cp-aw-' + caid);
        if (row) {
            var disp = cpDisplayStatus(status);
            row.classList.remove('cp-granted', 'cp-skipped', 'cp-staged');
            if (disp === 'given')          row.classList.add('cp-granted');
            else if (disp === 'cancelled') row.classList.add('cp-skipped');
            else if (disp === 'staged')    row.classList.add('cp-staged');
            var badge = row.querySelector('.cp-aw-badge');
            var b = CP_AW_BADGE[disp] || CP_AW_BADGE.planned;
            if (badge) { badge.style.background = b.bg; badge.style.color = b.color; badge.textContent = b.label; }
            var statusCell = row.querySelector('.cp-cell-status');
            if (statusCell) {
                statusCell.querySelectorAll('.cp-grant-actions, .cp-grant-static').forEach(function(e) { e.remove(); });
                if (courtStatus === 'published') statusCell.insertAdjacentHTML('beforeend', cpStatusActionsHtml(caid, status));
            }
        }
        var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
        if (a) a.Status = status;
        cpPaintGrantor(caid);
        cpSyncRowGuards(caid, status);
        cpRefreshProgress();
        cpRgDraw(caid, true);         // a skipped line's regalia cannot be sent
        cpRefreshStatusBar();         // a skipped line leaves the print count and "not chosen"
        cpRpInvalidate();             // grant/skip/unskip/stage/unstage all land here
    };

    // ---- Staged-not-finalized safeguard indicator (spec §5.3) ----
    // S2: wording follows the mode. Run mode hides the "staged" vocabulary ("N to record
    // on Complete"); plan mode keeps the explicit finalize framing. Either way the button
    // opens the complete flow, which commits via finalize_court.
    window.cpUpdateStagedIndicator = function(count) {
        cpStagedCount = window.cpStagedCount = count;
        var ind = gid('cp-staged-indicator');
        if (!ind) return;
        var txt = ind.querySelector('.cp-si-text');
        var btn = ind.querySelector('.cp-si-btn');
        var plural = count === 1 ? '' : 's';
        if (txt) {
            if (cpMode === 'plan') {
                txt.innerHTML = '<strong>' + count + ' grant' + plural + ' staged</strong>, not yet finalized — ' +
                    'Finalize to record them in the player registry.';
            } else {
                txt.innerHTML = '<strong>' + count + ' award' + plural + ' to record on Complete</strong> — ' +
                    'these grants are written to the player registry when you complete this court.';
            }
        }
        if (btn) {
            btn.innerHTML = cpMode === 'plan'
                ? '<i class="fas fa-stamp"></i> Finalize &amp; Complete'
                : '<i class="fas fa-check"></i> Complete Court';
        }
        ind.classList.toggle('show', count > 0 && courtStatus !== 'complete');
    };

    // ---- Grant modal (spec §6.1) — stages on confirm, does NOT commit ----
    window.cpGrantAward = function(caid) {
        if (!cpCanIssueAwards) { cpAlert(CP_NOT_ISSUER_MSG, 'Grant award'); return; }
        cpOpenGrantModal(caid);
    };

    function cpBuildGiverPills() {
        var wrap = gid('cp-grant-giver-pills');
        if (!wrap) return;
        wrap.innerHTML = '';
        var list = [];
        if (cpGiverOptions && cpGiverOptions.default) list.push(cpGiverOptions.default);
        if (cpGiverOptions && cpGiverOptions.pills) cpGiverOptions.pills.forEach(function(p) { list.push(p); });
        if (!list.length) { wrap.style.display = 'none'; return; }
        wrap.style.display = 'flex';
        list.forEach(function(g) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cp-giver-pill';
            btn.dataset.mundaneId = g.mundane_id;
            btn.innerHTML = esc(g.persona) + ' <span class="cp-giver-role">' + cpGrantorSeatHtml(g) + '</span>';
            btn.onclick = function() { cpGrantPickGiver(g.mundane_id, g.persona); };
            wrap.appendChild(btn);
        });
    }

    function cpMarkActiveGiverPill(mundaneId) {
        var wrap = gid('cp-grant-giver-pills');
        if (!wrap) return;
        wrap.querySelectorAll('.cp-giver-pill').forEach(function(b) {
            b.classList.toggle('active', String(b.dataset.mundaneId) === String(mundaneId));
        });
    }

    window.cpGrantPickGiver = function(mundaneId, persona) {
        gid('cp-grant-giver-text').value = persona;
        gid('cp-grant-giver-id').value = mundaneId;
        cpMarkActiveGiverPill(mundaneId);
        var drop = gid('cp-grant-giver-ac');
        if (drop) { drop.style.display = 'none'; drop.innerHTML = ''; }
    };

    // Wrapper for the giver player-search input: de-highlights the pills when the
    // user types a custom giver, then defers to the shared scoped autocomplete.
    window.cpGiverSearchInput = function(input) {
        cpMarkActiveGiverPill(-1);
        cpAcSearch(input, 'cp-grant-giver-ac', 'cp-grant-giver-id', null, courtMeta.heldBeforeToday);
    };

    // Item 5: "is this a ladder award?" is a PER-KINGDOM question — a kingdom that
    // defines its own ladder award carries the flag on ork_kingdomaward, not on the base
    // award, and reading the base flag alone meant no rank pills, a rank-0 ork_awards
    // row and an em-dash on the printed Court Record. The lib now returns the effective
    // flag (either side says so) under the same IsLadder / ladder key; this reads it
    // through one helper, and still honours an explicit per-kingdom key if a payload
    // ever carries both separately.
    function cpIsLadder(o) {
        if (!o) return false;
        if (o.KingdomIsLadder != null) return !!Number(o.KingdomIsLadder);
        if (o.IsLadder != null) return !!Number(o.IsLadder);
        return !!Number(o.ladder);
    }
    window.cpIsLadder = cpIsLadder;

    function cpOpenGrantModal(caid) {
        var aw = courtAwards.find(function(a) { return String(a.CourtAwardId) === String(caid); });
        if (!aw) return;
        var isLadder = cpIsLadder(aw);
        gid('cp-grant-caid').value = caid;
        gid('cp-grant-recipient').textContent = aw.Persona + (aw.ParkAbbrev ? ' (' + aw.ParkAbbrev + ')' : '');
        gid('cp-grant-award').textContent = aw.AwardName + (isLadder && aw.Rank ? ' — Rank ' + aw.Rank : '');
        var rankWrap = gid('cp-grant-rank-wrap');
        if (isLadder) {
            rankWrap.style.display = '';
            cpBuildGrantRankPills(aw);
        } else {
            rankWrap.style.display = 'none';
            gid('cp-grant-rank').value = aw.Rank || 0;
            gid('cp-grant-rank-pills').innerHTML = '';
        }
        gid('cp-grant-date').value = cpCourtDateHuman || 'Today';
        // Reason precedence: saved public comment → originating rec reason → blank.
        // Precedence must mirror commitStagedAward: an explicitly CLEARED line inherits
        // nothing. Prefilling the recommendation's reason here would write it to
        // public_comment via stageAward, and commit then takes the PublicComment!==''
        // branch and never re-reads the flag — publishing permanently, on the primary
        // Run-mode path, exactly the text the officer suppressed.
        // A Monarchy Only rec's reason is officer-only: never pre-fill it, whatever the
        // line's cleared flag says (the rec may have been hidden after it was added).
        gid('cp-grant-reason').value = aw.PublicComment || ((aw.PublicCommentCleared || aw.RecMonarchyOnly) ? '' : (aw.RecReason || ''));
        cpBuildGiverPills();
        var def = cpLineGrantor(aw, cpGiverOptions);
        if (def) {
            gid('cp-grant-giver-text').value = def.persona;
            gid('cp-grant-giver-id').value = def.mundane_id;
            cpMarkActiveGiverPill(def.mundane_id);
        } else {
            gid('cp-grant-giver-text').value = '';
            gid('cp-grant-giver-id').value = '';
        }
        gid('cp-grant-error').style.display = 'none';
        // S2: run mode says "Grant" (the stage happens under the hood + auto-finalizes on
        // Complete); plan mode keeps the explicit "Stage Grant" verb.
        var confirmBtn = gid('cp-grant-confirm');
        if (confirmBtn) {
            confirmBtn.innerHTML = cpMode === 'plan'
                ? '<i class="fas fa-check"></i> Stage Grant'
                : '<i class="fas fa-check"></i> Grant';
        }
        gid('cp-grant-modal').style.display = 'flex';
        cpSyncScrollLock();
        // QW#8: move focus into the dialog on open (giver input, else the confirm button).
        setTimeout(function() {
            var gi = gid('cp-grant-giver-text') || gid('cp-grant-confirm');
            if (gi) gi.focus();
        }, 40);
    }

    window.cpCloseGrantModal = function() {
        var m = gid('cp-grant-modal');
        if (m) m.style.display = 'none';
        cpHideAcDropdowns();
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };

    window.cpGrantConfirm = function() {
        var caid    = gid('cp-grant-caid').value;
        var giverId = parseInt(gid('cp-grant-giver-id').value, 10) || 0;
        var reason  = gid('cp-grant-reason').value.trim();
        var rankWrap = gid('cp-grant-rank-wrap');
        var rank    = rankWrap.style.display !== 'none' ? (parseInt(gid('cp-grant-rank').value, 10) || 0) : 0;
        var giver   = gid('cp-grant-giver-text').value.trim();
        var err     = gid('cp-grant-error');
        if (!giverId) { err.textContent = 'Please choose who is granting this award.'; err.style.display = 'block'; return; }
        err.style.display = 'none';
        var btn = gid('cp-grant-confirm');
        btn.disabled = true;
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        fd.append('GivenById',     giverId);
        fd.append('PublicComment', reason);
        fd.append('Rank',          rank);
        // S5 optimistic lock: thread our last-known row_version.
        // Read when the line's turn comes: a note left by this very click may be saving.
        var sentRv;
        cpQueueLine(caid, function() {
            sentRv = cpGetRowVersion(caid);
            fd.append('RowVersion', sentRv);
            return post('CourtAjax/grant_award', fd);
        }).then(function(d) {
            btn.disabled = false;
            if (d && d.status === 9) { cpStale(caid); cpCloseGrantModal(); return; }
            if (d.status === 0) {
                var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
                if (a) { a.PublicComment = reason; a.Rank = rank; a.GivenByMundaneId = giverId; a.GivenByPersona = giver; }
                cpBumpRowVersion(caid);
                cpPendingRunAdvance(caid, sentRv, sentRv + 1);
                cpSetRowStatus(caid, 'staged');
                if (typeof d.staged_count !== 'undefined') cpUpdateStagedIndicator(d.staged_count);
                cpCloseGrantModal();
            } else if (!d._postFailed) {
                err.textContent = d.error || 'Could not stage the grant.';
                err.style.display = 'block';
            }
        });
    };

    // ---- Undo a staged grant (spec §6.3) ----
    window.cpUnstageAward = function(caid) {
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        post('CourtAjax/unstage_award', fd).then(function(d) {
            if (d.status === 0) {
                // The server withdrew the giver with the grant; the planned grantor stands.
                var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
                if (a) { a.GivenByMundaneId = 0; a.GivenByPersona = ''; }
                cpBumpRowVersion(caid);
                cpSetRowStatus(caid, 'planned');
                if (typeof d.staged_count !== 'undefined') cpUpdateStagedIndicator(d.staged_count);
            } else if (!d._postFailed) {
                cpAlert(d.error || 'Could not undo the grant.');
            }
        });
    };

    // ---- Skip (published mode) ----
    window.cpSkipAward = function(caid) {
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        // S5 optimistic lock: thread our last-known row_version.
        // Read when the line's turn comes: a note left by this very click may be saving.
        var sentRv;
        cpQueueLine(caid, function() {
            sentRv = cpGetRowVersion(caid);
            fd.append('RowVersion', sentRv);
            return post('CourtAjax/skip_award', fd);
        }).then(function(d) {
            if (d && d.status === 9) { cpStale(caid); return; }
            if (d.status === 0) {
                cpBumpRowVersion(caid);
                cpPendingRunAdvance(caid, sentRv, sentRv + 1);
                // The server ended this line's jobs with it.
                cpRgItems(cpRpFind(caid)).forEach(function(it) { if (it.Sent === 'open') it.Sent = 'ended'; else if (it.Sent === 'self') it.Sent = 'none'; });
                cpSetRowStatus(caid, 'cancelled');
            } else if (!d._postFailed) {
                cpAlert(d.error || 'Could not skip award.');
            }
        });
    };

    // ---- Un-skip (QW#7) — return a cancelled/skipped row to planned ----
    // set_award_status guards committed ('given') rows and honors the row_version token
    // (stale → status 9 → cpStale non-destructive reload).
    window.cpUnskipAward = function(caid) {
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        fd.append('Status', 'planned');
        // Read when the line's turn comes: a note left by this very click may be saving.
        var sentRv;
        cpQueueLine(caid, function() {
            sentRv = cpGetRowVersion(caid);
            fd.append('RowVersion', sentRv);
            return post('CourtAjax/set_award_status', fd);
        }).then(function(d) {
            if (d && d.status === 9) { cpStale(caid); return; }
            if (d.status === 0) {
                cpBumpRowVersion(caid);
                cpPendingRunAdvance(caid, sentRv, sentRv + 1);
                cpSetRowStatus(caid, 'planned');
            } else if (!d._postFailed) {
                cpAlert(d.error || 'Could not un-skip the award.');
            }
        });
    };

    // ---- Remove award ----
    window.cpRemoveAward = function(caid) {
        cpConfirm({
            title: 'Remove award',
            body: 'Remove this award from the court plan?' + cpRgLineLoss(cpRpFind(caid)),
            confirmLabel: 'Remove',
            danger: true,
            onConfirm: function() { cpDoRemoveAward(caid); }
        });
    };

    function cpDoRemoveAward(caid) {
        var fd = new FormData();
        fd.append('CourtAwardId', caid);
        post('CourtAjax/remove_award', fd).then(function(d) {
            if (d.status === 0) {
                var row = gid('cp-aw-' + caid);
                if (row) row.remove();
                cpDropAwardFromModel(caid);
                var remaining = document.querySelectorAll('#cp-award-list .cp-award-row').length;
                cpSyncEmptyState();
                var cnt = gid('cp-award-count');
                if (cnt) cnt.textContent = '(' + remaining + ')';
                cpRenumberRows();
            } else if (!d._postFailed) {
                cpAlert(d.error || 'Could not remove.');
            }
        });
    }

    // ---- Rec modal ----
    var selectedRecs = [];

    // The button is the only place the count appears -- a separate "N selected"
    // label beside a button reading "Add N" said the same thing twice. It is
    // also disabled at zero: "Add Selected" with nothing selected was clickable
    // and submitted an empty list.
    function cpRmUpdateCount() {
        var n = selectedRecs.length;
        var labelEl = gid('cp-rm-add-label');
        var btnEl   = gid('cp-rm-add-btn');
        if (labelEl) labelEl.textContent = n > 0 ? 'Add ' + n : 'Add Selected';
        if (btnEl)   btnEl.disabled = (n === 0);
    }

    var cpRmCurrentSort = 'az';

    window.cpRmSort = function(mode) {
        cpRmCurrentSort = mode;
        // Update button states
        ['az','za','old','new'].forEach(function(m) {
            var btn = gid('cp-rm-s-' + m);
            if (btn) btn.classList.toggle('active', m === mode);
        });
        var list = gid('cp-rec-list');
        if (!list) return;
        var rows = Array.from(list.querySelectorAll('.cp-rm-row'));
        rows.sort(function(a, b) {
            if (mode === 'az' || mode === 'za') {
                var pa = (a.dataset.persona || '').toLowerCase();
                var pb = (b.dataset.persona || '').toLowerCase();
                return mode === 'az' ? pa.localeCompare(pb) : pb.localeCompare(pa);
            } else {
                var da = a.dataset.date || '';
                var db = b.dataset.date || '';
                if (!da && !db) return 0;
                if (!da) return 1;
                if (!db) return -1;
                return mode === 'old' ? da.localeCompare(db) : db.localeCompare(da);
            }
        });
        var empty = gid('cp-rm-empty');
        rows.forEach(function(row) { list.insertBefore(row, empty); });
    };

    var cpRmCurrentView = 'open';

    function cpRmViewMatch(row, view) {
        var already = row.dataset.alreadyHas === '1';
        var snoozed = row.dataset.snoozed     === '1';
        switch (view) {
            case 'open':    return !already && !snoozed;
            case 'snoozed': return snoozed;
            case 'already': return already;
            case 'all':     return true;
        }
        return true;
    }

    window.cpRmView = function(view) {
        cpRmCurrentView = view;
        document.querySelectorAll('.cp-rm-view-btn').forEach(function(b) {
            b.classList.toggle('active', b.dataset.view === view);
        });
        cpRmFilter();
    };

    // ---- Add from Recs: rank-range filter (the Recs Manager's popover UX) ----
    // Stops 1..10 are ladder ranks, 10 = rank 10 and above. The range is contiguous:
    // the first tap sets the start, the second the end (the same stop twice = one
    // rank). Non-ladder recs always pass; a ladder rec follows
    // Report::sqlRankRangePredicate (a rank below an open bottom end is out).
    var CP_RKF_TOP = 10;
    var cpRkf = { min: 1, max: CP_RKF_TOP }, cpRkfAnchor = null;
    function cpRkfIsDefault() { return cpRkf.min === 1 && cpRkf.max === CP_RKF_TOP; }
    function cpRkfLab(n) { return n === CP_RKF_TOP ? CP_RKF_TOP + '+' : String(n); }
    function cpRkfRangeText() { return cpRkf.min === cpRkf.max ? cpRkfLab(cpRkf.min) : cpRkfLab(cpRkf.min) + '–' + cpRkfLab(cpRkf.max); }
    function cpRkfMatch(row) {
        if (cpRkfIsDefault() || row.dataset.ladder !== '1') return true;
        var rank = parseInt(row.dataset.rank, 10) || 0;
        if (cpRkf.min > 1 && rank < cpRkf.min) return false;
        if (cpRkf.max < CP_RKF_TOP && rank > cpRkf.max) return false;
        return true;
    }
    function cpRkfStops() { var p = gid('cp-rkf-pop'); return p ? [].slice.call(p.querySelectorAll('.rkf-stop')) : []; }
    function cpRkfPaint() {
        var btn = gid('cp-rkf-btn');
        if (!btn) return;
        var stops = cpRkfStops(), pending = cpRkfAnchor !== null;
        stops.forEach(function(b) {
            var n = +b.getAttribute('data-stop');
            var inR = pending ? n === cpRkfAnchor : (n >= cpRkf.min && n <= cpRkf.max);
            b.classList.toggle('is-in', inR);
            b.classList.toggle('is-end', !pending && (n === cpRkf.min || n === cpRkf.max));
            b.classList.toggle('is-anchor', pending && n === cpRkfAnchor);
            b.setAttribute('aria-pressed', inR ? 'true' : 'false');
        });
        // One capsule from the start stop's centre to the end stop's, padded by half a cap.
        var pill = gid('cp-rkf-pill');
        var a = pending ? cpRkfAnchor : cpRkf.min, z = pending ? cpRkfAnchor : cpRkf.max;
        var sa = stops[a - 1], sz = stops[z - 1];
        if (pill && sa && sz && sa.offsetWidth) {
            var CAP = 15;
            var c1 = sa.offsetLeft + sa.offsetWidth / 2, c2 = sz.offsetLeft + sz.offsetWidth / 2;
            pill.style.left = (c1 - CAP) + 'px';
            pill.style.width = (c2 - c1 + 2 * CAP) + 'px';
            pill.hidden = false;
        }
        var active = !cpRkfIsDefault();
        var d = active ? 'Ranks ' + cpRkfRangeText() + ', plus non-ladder' : 'All ranks';
        gid('cp-rkf-status').textContent = d;
        gid('cp-rkf-sum').textContent = active ? cpRkfRangeText() : 'All';
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-label', 'Filter by rank: ' + d);
        gid('cp-rkf-hint').textContent = pending
            ? 'Start ' + cpRkfLab(cpRkfAnchor) + ' — now tap the end rank (or the same one again).'
            : 'Tap a start rank, then an end rank.';
    }
    function cpRkfPlace() {
        var pop = gid('cp-rkf-pop'), btn = gid('cp-rkf-btn');
        if (!pop || pop.hidden || !btn) return;
        var r = btn.getBoundingClientRect();
        var vw = document.documentElement.clientWidth, vh = window.innerHeight;
        var w = pop.offsetWidth, h = pop.offsetHeight;
        var top = r.bottom + 6;
        if (top + h > vh - 8 && r.top - h - 6 > 8) top = r.top - h - 6;
        pop.style.left = Math.min(Math.max(8, r.right - w), Math.max(8, vw - w - 8)) + 'px';
        pop.style.top = Math.max(8, top) + 'px';
    }
    function cpRkfOpen() {
        var pop = gid('cp-rkf-pop'), btn = gid('cp-rkf-btn');
        if (!pop || !btn) return;
        cpRkfAnchor = null;
        pop.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        cpRkfPaint();
        cpRkfPlace();
        var stops = cpRkfStops();
        var first = pop.querySelector('.rkf-stop.is-end') || stops[0];
        stops.forEach(function(b) { b.tabIndex = b === first ? 0 : -1; });
        if (first) first.focus();
    }
    window.cpRkfClose = function(returnFocus) {
        var pop = gid('cp-rkf-pop'), btn = gid('cp-rkf-btn');
        if (!pop || pop.hidden) return;
        // Closing mid-pick keeps the single stop that was tapped.
        if (cpRkfAnchor !== null) { cpRkf.min = cpRkf.max = cpRkfAnchor; cpRkfAnchor = null; }
        pop.hidden = true;
        if (btn) btn.setAttribute('aria-expanded', 'false');
        cpRkfPaint();
        cpRmFilter();
        if (returnFocus && btn) btn.focus();
    };
    window.cpRkfToggle = function() {
        var pop = gid('cp-rkf-pop');
        if (!pop) return;
        if (pop.hidden) cpRkfOpen(); else cpRkfClose(true);
    };
    window.cpRkfReset = function() {
        cpRkfAnchor = null; cpRkf.min = 1; cpRkf.max = CP_RKF_TOP;
        cpRkfPaint();
        cpRmFilter();
    };
    (function() {
        var pop = gid('cp-rkf-pop');
        if (!pop) return;
        var stops = cpRkfStops();
        stops.forEach(function(b, i) {
            b.addEventListener('click', function() {
                var n = +b.getAttribute('data-stop');
                if (cpRkfAnchor === null) { cpRkfAnchor = n; cpRkfPaint(); return; }
                cpRkf.min = Math.min(cpRkfAnchor, n); cpRkf.max = Math.max(cpRkfAnchor, n);
                cpRkfAnchor = null;
                cpRkfPaint();
                cpRmFilter();
            });
            // Roving tabindex: one Tab stop for the scale, arrows move along it.
            b.addEventListener('keydown', function(e) {
                var j = null;
                if (e.key === 'ArrowRight' || e.key === 'ArrowUp') j = Math.min(stops.length - 1, i + 1);
                else if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') j = Math.max(0, i - 1);
                else if (e.key === 'Home') j = 0;
                else if (e.key === 'End') j = stops.length - 1;
                if (j === null) return;
                e.preventDefault();
                stops.forEach(function(s) { s.tabIndex = -1; });
                stops[j].tabIndex = 0; stops[j].focus();
            });
        });
        document.addEventListener('pointerdown', function(e) {
            if (pop.hidden) return;
            var btn = gid('cp-rkf-btn');
            if (pop.contains(e.target) || (btn && btn.contains(e.target))) return;
            cpRkfClose(false);
        }, true);
        // Capture phase, ahead of the page's Escape handler, so Escape closes only the
        // popover and not the whole Add from Recs modal.
        document.addEventListener('keydown', function(e) {
            if ((e.key === 'Escape' || e.key === 'Esc') && !pop.hidden) {
                e.stopPropagation();
                cpRkfClose(true);
            }
        }, true);
        window.addEventListener('resize', function() { if (!pop.hidden) { cpRkfPaint(); cpRkfPlace(); } });
        window.addEventListener('scroll', cpRkfPlace, true);
    })();

    window.cpRmFilter = function() {
        var q = (gid('cp-rm-filter').value || '').toLowerCase().trim();
        // EVERY whitespace-separated term must appear, in any order, rather than
        // the whole query having to occur as one contiguous run. data-search is
        // "persona awardname", so a single indexOf meant "augustus crown" found
        // nothing even though both words are there -- the user had to know which
        // order they were concatenated in. NOTE data-search is built from Persona
        // and AwardName only, so a username or real name still will not match;
        // that needs a field adding upstream in Report::PlayerAwardRecommendations.
        var terms = q ? q.split(/\s+/) : [];
        var rows = document.querySelectorAll('#cp-rec-list .cp-rm-row');
        var visible = 0;
        rows.forEach(function(row) {
            var inView = cpRmViewMatch(row, cpRmCurrentView);
            var hay    = row.dataset.search || '';
            var match  = inView && cpRkfMatch(row) && (!terms.length || terms.every(function(t) { return hay.indexOf(t) !== -1; }));
            row.style.display = match ? '' : 'none';
            if (match) visible++;
        });
        var empty = gid('cp-rm-empty');
        if (empty) {
            if (visible === 0) {
                empty.textContent = (q || !cpRkfIsDefault()) ? 'No recommendations match your filter.'
                                     : (cpRmCurrentView === 'open'    ? 'No open recommendations. Try a different view.'
                                     :  cpRmCurrentView === 'snoozed' ? 'Nothing snoozed.'
                                     :  cpRmCurrentView === 'already' ? 'No one already has this award.'
                                     :  'No recommendations.');
                empty.style.display = '';
            } else {
                empty.style.display = 'none';
            }
        }
    };

    window.cpOpenRecModal = function() {
        selectedRecs = [];
        document.querySelectorAll('.cp-rm-row:not(.already)').forEach(function(el) { el.classList.remove('selected'); });
        var fi = gid('cp-rm-filter'); if (fi) { fi.value = ''; }
        cpRmCurrentView = 'open';
        document.querySelectorAll('.cp-rm-view-btn').forEach(function(b) {
            b.classList.toggle('active', b.dataset.view === 'open');
        });
        // A fresh open starts unfiltered, like the search box and view above.
        cpRkfAnchor = null; cpRkf.min = 1; cpRkf.max = CP_RKF_TOP;
        var rkfPop = gid('cp-rkf-pop');
        if (rkfPop) { rkfPop.hidden = true; gid('cp-rkf-btn').setAttribute('aria-expanded', 'false'); }
        cpRkfPaint();
        cpRmSort(cpRmCurrentSort);
        cpRmFilter();
        cpRmUpdateCount();
        gid('cp-rec-error').style.display = 'none';
        gid('cp-rec-modal').style.display = 'flex';
        cpSyncScrollLock();
        setTimeout(function() { var fi = gid('cp-rm-filter'); if (fi) fi.focus(); }, 50);
    };
    window.cpCloseRecModal = function() { gid('cp-rec-modal').style.display = 'none'; cpHideAcDropdowns(); cpSyncScrollLock(); if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus(); };

    window.cpDismissRec = function(btn, recId) {
        var row = document.getElementById('cp-rec-' + recId);
        function doDismiss() {
            var fd = new FormData();
            fd.append('RecommendationsId', recId);
            fetch(uir + 'KingdomAjax/kingdom/' + kidId + '/dismissrecommendation', { method: 'POST', body: fd })
                .then(function(r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(function(d) {
                    if (d.status === 0) {
                        if (row) {
                            row.classList.add('dismissing');
                            setTimeout(function() { row.remove(); cpRmFilter(); }, 320);
                        }
                    } else {
                        cpAlert(d.error || 'Failed to dismiss recommendation.');
                    }
                })
                .catch(function() {
                    cpGlobalError('Could not dismiss the recommendation. Please try again.');
                });
        }
        // QW#9: in-product confirm only — cpConfirm falls back to a DOM dialog, never confirm().
        // The body says where it goes, not just what the button is called. Dismissing
        // is a soft delete on the recommendation itself, so it leaves the kingdom's
        // list for everyone rather than only this court -- and the way back is on a
        // different page entirely, which nobody would guess from here. Plain text:
        // both orkConfirm and cpFallbackConfirm run the body through esc().
        cpConfirm({
            title: 'Dismiss this recommendation?',
            body: 'It will be removed from the kingdom\'s recommendation list for everyone, not just from this court. '
                + 'Nothing is deleted permanently \u2014 to bring it back later, open the Kingdom page, go to the '
                + 'Recommendations tab and expand "Show Dismissed Recommendations", then choose Restore.',
            confirmLabel: 'Dismiss',
            danger: true,
            onConfirm: doDismiss
        });
    };

    window.cpToggleRec = function(el) {
        var rid = parseInt(el.dataset.recId, 10);
        var idx = selectedRecs.indexOf(rid);
        if (idx === -1) { selectedRecs.push(rid); el.classList.add('selected'); }
        else { selectedRecs.splice(idx, 1); el.classList.remove('selected'); }
        cpRmUpdateCount();
    };

    // Show a recommendation-modal error so it cannot be missed: the box sits below
    // a height-capped scroll list, so it is scrolled into view rather than just shown.
    function cpRmShowError(msg) {
        var box = gid('cp-rec-error');
        if (!box) return;
        box.textContent = msg;
        box.style.display = 'block';
        if (box.scrollIntoView) { box.scrollIntoView({ block: 'nearest' }); }
    }

    window.cpSubmitRecs = function() {
        if (selectedRecs.length === 0) {
            gid('cp-rec-error').textContent = 'Select at least one recommendation.';
            gid('cp-rec-error').style.display = 'block';
            return;
        }
        gid('cp-rec-error').style.display = 'none';
        // Lock the button for the duration of the in-flight POSTs. Without this a
        // double-click runs the whole batch twice against the same selectedRecs, and
        // add_award has no per-court dedup, so one recommendation ends up on two
        // court lines — each of which finalizes independently into ork_awards.
        var addBtn = gid('cp-rm-add-btn');
        if (addBtn) {
            if (addBtn.disabled) return;
            addBtn.disabled = true;
        }
        var cpRecsDone = function() { if (addBtn) addBtn.disabled = false; };
        // Keep each rec id paired with its result so we only mark successful adds as "In Plan".
        var promises = selectedRecs.map(function(rid) {
            var el = gid('cp-rec-' + rid);
            var fd = new FormData();
            fd.append('CourtId',           courtId);
            fd.append('MundaneId',         el.dataset.mundaneId);
            fd.append('KingdomAwardId',    el.dataset.kaId);
            fd.append('Rank',              el.dataset.rank);
            fd.append('RecommendationsId', rid);
            fd.append('PassToLocal',       0);
            fd.append('Notes',             '');
            return post('CourtAjax/add_award', fd).then(function(d) { return { rid: rid, d: d }; });
        });
        Promise.all(promises).then(function(results) {
            cpRecsDone();
            var succeeded = results.filter(function(x) { return x.d.status === 0; });
            var failed    = results.filter(function(x) { return x.d.status !== 0; });
            // Append rows and mark ONLY the successful recs as already planned.
            succeeded.forEach(function(x) {
                cpAppendAwardRow(x.d.award);
                var el = gid('cp-rec-' + x.rid);
                if (el) {
                    el.classList.add('already');
                    el.classList.remove('selected');
                    el.setAttribute('onclick','');
                    var checkEl = el.querySelector('.cp-rm-check');
                    if (checkEl) checkEl.style.display = 'none';
                    var rightEl = el.querySelector('.cp-rm-right');
                    if (rightEl) rightEl.innerHTML = '<span class="cp-rm-in-plan"><i class="fas fa-check" style="margin-right:3px"></i>In Plan</span>';
                }
            });
            // Failed recs stay selectable so the user can retry them.
            selectedRecs = failed.map(function(x) { return x.rid; });
            cpRmUpdateCount();
            if (failed.length) {
                // Say how many, not just the first reason: adding five and having two
                // refused used to render one line of 13px red text under a 460px
                // scroll list, which reads as "the button did nothing".
                var msg = failed[0].d.error || 'Some awards could not be added.';
                if (failed.length !== results.length) {
                    msg = failed.length + ' of ' + results.length + ' could not be added. ' + msg;
                }
                cpRmShowError(msg);
            } else {
                cpCloseRecModal();
            }
        }).catch(function(err) {
            // Never swallow: a throw in here (a render failure on an appended row,
            // say) left the modal untouched and silent while the adds had already
            // been written server-side.
            cpRecsDone();
            cpRmShowError('Something went wrong while adding. Some lines may have been added — close this and check the Order of Court before retrying.');
        });
    };

    // ---- Ad-hoc award modal ----
    var cpAdhocMode = 'award';  // 'award' | 'title' — set by the two toolbar buttons
    window.cpOpenAdhocModal = function(mode) {
        cpAdhocMode = (mode === 'title') ? 'title' : 'award';
        var isTitle = cpAdhocMode === 'title';
        cpHideAcDropdowns();   // mirror of the close path — never reopen over stale results
        // Retitle the shared modal shell + award field for the chosen type.
        gid('cp-adhoc-modal-title').innerHTML = '<i class="fas fa-award" style="margin-right:8px;color:#4a5568"></i>Add ' + (isTitle ? 'Title' : 'Award') + ' to Court';
        gid('cp-adhoc-award-label').firstChild.textContent = (isTitle ? 'Title ' : 'Award ');
        var awSearch = gid('cp-adhoc-award-search');
        awSearch.placeholder = isTitle ? 'Search titles…' : 'Search awards…';
        gid('cp-adhoc-persona').value = '';
        gid('cp-adhoc-mundane-id').value = '';
        awSearch.value = '';
        awSearch.dataset.ladder = '0';
        gid('cp-adhoc-award-id').value = '';
        var awDrop = gid('cp-adhoc-award-ac');
        awDrop.innerHTML = '';
        awDrop.style.display = 'none';
        gid('cp-adhoc-rank-val').value    = '0';
        gid('cp-adhoc-rank-pills').innerHTML = '';
        gid('cp-adhoc-notes').value  = '';
        gid('cp-adhoc-pubcomment').value = '';
        gid('cp-adhoc-ptl').checked  = false;
        gid('cp-adhoc-rank-wrap').style.display = 'none';
        gid('cp-adhoc-error').style.display     = 'none';
        gid('cp-adhoc-modal').style.display     = 'flex';
        cpSyncScrollLock();
        setTimeout(function() { gid('cp-adhoc-persona').focus(); }, 50);
    };
    window.cpCloseAdhocModal = function() {
        gid('cp-adhoc-modal').style.display = 'none';
        // Add Award and Add Title share this shell, so a leftover recipient list would
        // float over the next (blank) field — clear the hidden MundaneId with it.
        cpHideAcDropdowns();
        gid('cp-adhoc-mundane-id').value = '';
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };

    // Typeable autocomplete for the ad-hoc modal. Scoped to the current mode —
    // 'award' shows the award-type groups, 'title' shows the title-type groups —
    // and rendered UNDER .cp-ac-group headers in canonical order (skipping empty
    // groups), exactly like the player Add Award modal. Options within a group are
    // filtered by case-insensitive substring; an empty query shows all, so it
    // doubles as a browsable, grouped dropdown. Group + within-group order from
    // cpAwardOptions is preserved.
    window.cpAwardSearch = function() {
        var input = gid('cp-adhoc-award-search');
        var drop  = gid('cp-adhoc-award-ac');
        var q     = (input.value || '').trim().toLowerCase();
        // Drop a previous selection as soon as the text stops matching it. Without
        // this, picking "Order of the Rose" and then editing the box to something
        // else still submits the ROSE id — the visible text and the posted award
        // disagree and the wrong award lands on the court plan. Compared against the
        // remembered name rather than cleared unconditionally because this handler is
        // also wired to onfocus, where the selection must survive. cpAcSearch (the
        // player field) already clears its hidden id the same way.
        if ((input.value || '').trim() !== (input.dataset.selectedName || '')) {
            gid('cp-adhoc-award-id').value = '';
            input.dataset.selectedName = '';
        }
        var wantTitle  = cpAdhocMode === 'title';
        var groupOrder = wantTitle ? CP_TITLE_GROUPS : CP_AWARD_GROUPS;

        drop.innerHTML = '';
        var any = false;
        for (var g = 0; g < groupOrder.length; g++) {
            var label = groupOrder[g];
            var items = [];
            for (var i = 0; i < cpAwardOptions.length; i++) {
                var o = cpAwardOptions[i];
                if (o.group !== label) continue;
                if (q && String(o.name).toLowerCase().indexOf(q) === -1) continue;
                items.push(o);
            }
            if (!items.length) continue;
            any = true;
            var hdr = document.createElement('div');
            hdr.className = 'cp-ac-group';
            hdr.textContent = label;
            drop.appendChild(hdr);
            for (var j = 0; j < items.length; j++) {
                (function(o) {
                    var div = document.createElement('div');
                    div.className = 'cp-ac-item';
                    div.textContent = o.name;
                    div.addEventListener('mousedown', function(e) { e.preventDefault(); });
                    div.addEventListener('click', function(e) {
                        e.stopPropagation();
                        cpSelectAdhocAward(o);
                    });
                    drop.appendChild(div);
                })(items[j]);
            }
        }
        if (!any) {
            drop.innerHTML = '<div class="cp-ac-item" style="color:#a0aec0;cursor:default">No ' + (wantTitle ? 'titles' : 'awards') + ' found</div>';
        }
        cpPositionAc(input, drop);
        drop.style.display = 'block';
    };

    // Commit an award/title selection from the autocomplete and drive the rank UI.
    window.cpSelectAdhocAward = function(o) {
        var input = gid('cp-adhoc-award-search');
        input.value = o.name;
        input.dataset.selectedName = o.name;
        // Item 5: same effective-flag read as the grant modal — a kingdom-defined ladder
        // award must get the rank pills here too, or it stages at rank 0.
        input.dataset.ladder = cpIsLadder(o) ? '1' : '0';
        gid('cp-adhoc-award-id').value = o.id;
        input.dataset.awardId = o.awardId || 0;
        input.dataset.pseudo  = o.pseudo ? '1' : '0';
        var drop = gid('cp-adhoc-award-ac');
        drop.style.display = 'none';
        drop.innerHTML = '';
        if (cpAcOpenDrop === drop) cpAcUnbind();
        cpAdhocAwardChange();
    };

    // Toggle the rank-pills field based on the currently selected award.
    window.cpAdhocAwardChange = function() {
        var input = gid('cp-adhoc-award-search');
        var wrap  = gid('cp-adhoc-rank-wrap');
        if (gid('cp-adhoc-award-id').value && input.dataset.ladder === '1') {
            wrap.style.display = '';
            cpBuildAdhocRankPills(input.value);
        } else {
            wrap.style.display = 'none';
            gid('cp-adhoc-rank-pills').innerHTML = '';
            gid('cp-adhoc-rank-val').value = '0';
        }
    };

    // ---- What the recipient already holds ------------------------------------
    // Two different "already has" answers matter here and they do not agree:
    //   ledger  - ranks granted in the past, from PlayerAjax/{id}/awardranks
    //             (keyed by BASE award_id, hence cpAwardOptions.awardId)
    //   planned - ranks already sitting on THIS court, unfinalised, which the
    //             ledger cannot know about. Without it, adding a second Crown to
    //             a player who is queued for rank 9 would again suggest 9.
    // Neither blocks anything: a court may legitimately record a rank out of
    // order, backfill history, or correct a mistake. They only inform.
    var cpAdhocHeldRanks = {};   // mundaneId -> { awardId: maxRank }
    window.cpAdhocRecipientPicked = function(p) {
        var id = p && p.MundaneId ? String(p.MundaneId) : '';
        if (!id || cpAdhocHeldRanks[id]) { cpAdhocAwardChange(); return; }
        // PlayerAjax/player/{id}/{action} -- the id is $parts[0] of player($p),
        // so the 'player/' segment is required. Without it the route never reaches
        // the awardranks branch and every rank comes back unheld.
        fetch(uir + 'PlayerAjax/player/' + id + '/awardranks')
            .then(function(r) { return r.json(); })
            .then(function(d) { cpAdhocHeldRanks[id] = d || {}; cpAdhocAwardChange(); })
            .catch(function() { cpAdhocHeldRanks[id] = {}; cpAdhocAwardChange(); });
    };
    function cpAdhocLedgerRank() {
        var mid = gid('cp-adhoc-mundane-id').value;
        var input = gid('cp-adhoc-award-search');
        if (!mid || !input) { return 0; }
        // Kingdom-original ladders are keyed "k<KingdomAwardId>" (see
        // Player::GetAwardMaxRanks); everything else by base award_id. No
        // falling back between the two: most of these carry AwardId 94
        // ("Custom Award"), so a miss would read the player's Custom Award rank.
        var key;
        if (input.dataset.pseudo === '1') {
            key = 'k' + (gid('cp-adhoc-award-id').value || 0);
        } else {
            var awardId = input.dataset.awardId || 0;
            if (!awardId || awardId === '0') { return 0; }
            key = String(awardId);
        }
        var map = cpAdhocHeldRanks[String(mid)] || {};
        return parseInt(map[key], 10) || 0;
    }
    // Highest rank of this same award already queued on this court for this player.
    function cpAdhocPlannedRank() {
        var mid = parseInt(gid('cp-adhoc-mundane-id').value, 10) || 0;
        var kaId = parseInt(gid('cp-adhoc-award-id').value, 10) || 0;
        if (!mid || !kaId || !window.courtAwards) { return 0; }
        var best = 0;
        window.courtAwards.forEach(function(aw) {
            if (parseInt(aw.MundaneId, 10) === mid && parseInt(aw.KingdomAwardId, 10) === kaId) {
                best = Math.max(best, parseInt(aw.Rank, 10) || 0);
            }
        });
        return best;
    }

    // Build clickable rank pills (1..maxRank) using the shared .ladder-rank
    // component for colour; maxRank follows the standard Add Award modal's
    // zodiac heuristic. Ranks the recipient already holds, or is already queued
    // for on this court, are marked, and the first unclaimed rank is preselected.
    window.cpBuildAdhocRankPills = function(awardName) {
        var maxRank = /zodiac/i.test(awardName || '') ? 12 : 10;
        var held    = cpAdhocLedgerRank();
        var planned = cpAdhocPlannedRank();
        var html = '';
        for (var i = 1; i <= maxRank; i++) {
            var cls = 'ladder-rank cp-rank-pill';
            var tip = '';
            if (i <= held)         { cls += ' cp-rank-pill-held';    tip = ' data-tip="Already awarded"'; }
            else if (i <= planned) { cls += ' cp-rank-pill-planned'; tip = ' data-tip="Already on this court"'; }
            html += '<button type="button" class="' + cls + '" data-lvl="' + Math.min(i, 10) + '" data-rank="' + i + '"' + tip + ' onclick="cpSelectAdhocRank(' + i + ')">' + i + '</button>';
        }
        gid('cp-adhoc-rank-pills').innerHTML = html;
        var hint = gid('cp-adhoc-rank-hint');
        if (hint) {
            if (held || planned) {
                hint.textContent = held && planned
                    ? '\u2014 green: already awarded (to ' + held + '). amber: already on this court (to ' + planned + ').'
                    : (held ? '\u2014 green ranks have already been awarded (to ' + held + ').'
                            : '\u2014 amber ranks are already on this court (to ' + planned + ').');
            } else {
                hint.textContent = '\u2014 select the rank being awarded';
            }
        }
        // Land on the first rank not already held or queued, but never past the end.
        cpSelectAdhocRank(Math.min(Math.max(held, planned) + 1, maxRank));
    };

    // ---- Grant modal rank pills -------------------------------------------
    // Same control as the ad-hoc Add Award modal, for the same reason: a bare
    // number input asks the officer to remember what the recipient already holds.
    // It was also the only ladder control in the Court Planner that did not show
    // it, which is how a rank-less ladder line defaulted silently to Rank 1.
    //
    // Held ranks come from the same PlayerAjax/player/{id}/awardranks map the
    // ad-hoc modal uses, via the shared cpAdhocHeldRanks cache. "Planned" has no
    // meaning here -- this line is already on the court, it is the thing being
    // granted -- so only the held shading applies.
    window.cpBuildGrantRankPills = function(aw) {
        var maxRank = /zodiac/i.test(aw.AwardName || '') ? 12 : 10;
        var mid     = String(aw.MundaneId || '');
        var held    = cpGrantHeldRank(aw);
        var current = parseInt(aw.Rank, 10) || 0;
        var html = '';
        for (var i = 1; i <= maxRank; i++) {
            var cls = 'ladder-rank cp-rank-pill';
            var tip = '';
            if (i <= held) { cls += ' cp-rank-pill-held'; tip = ' data-tip="Already awarded"'; }
            html += '<button type="button" class="' + cls + '" data-lvl="' + Math.min(i, 10) + '" data-rank="' + i + '"' + tip + ' onclick="cpSelectGrantRank(' + i + ')">' + i + '</button>';
        }
        gid('cp-grant-rank-pills').innerHTML = html;
        var hint = gid('cp-grant-rank-hint');
        if (hint) {
            hint.innerHTML = held
                ? '\u2014 green ranks have already been awarded (to ' + held + ').'
                : '\u2014 select the rank being awarded';
        }
        cpShowRelatedLadders(aw);
        // An existing rank on the line is the officer's own earlier choice, so keep
        // it. Otherwise land on the first rank not already held.
        cpSelectGrantRank(current > 0 ? Math.min(current, maxRank) : Math.min(held + 1, maxRank));
        // Held ranks are fetched once per recipient; repaint when they land.
        if (mid && !cpAdhocHeldRanks[mid]) {
            fetch(uir + 'PlayerAjax/player/' + mid + '/awardranks')
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    cpAdhocHeldRanks[mid] = d || {};
                    // Only repaint if this is still the award on screen.
                    if (String(gid('cp-grant-caid').value) === String(aw.CourtAwardId)) { cpBuildGrantRankPills(aw); }
                })
                .catch(function() { cpAdhocHeldRanks[mid] = {}; });
        }
    };

    // Mirrors cpAdhocLedgerRank's key rules: kingdom-original ladders have no
    // catalog row, so they are keyed "k<KingdomAwardId>"; everything else by base
    // award_id. No falling back between the two -- most kingdom-original ladders
    // carry AwardId 94 ("Custom Award"), so a miss would read the player's
    // Custom Award rank and shade ranks they never earned.
    function cpGrantHeldRank(aw) {
        var mid = String(aw.MundaneId || '');
        var map = cpAdhocHeldRanks[mid];
        if (!map) { return 0; }
        var key = (!aw.AwardId || cpPseudoLadderIds.indexOf(Number(aw.KingdomAwardId)) !== -1)
            ? 'k' + (aw.KingdomAwardId || 0)
            : String(aw.AwardId);
        return parseInt(map[key], 10) || 0;
    }

    // What the recipient holds on the SAME ladder in another kingdom.
    //
    // Held ranks are keyed "k<kingdomaward_id>", so a principality's row of a ladder
    // and its parent kingdom's row are separate buckets, while the State of Amtgard
    // grid merges them by slug. Rather than merge the buckets -- which would change
    // suggested ranks for every split-off principality to fix a handful of cases --
    // this just states the fact and leaves the decision alone. Deliberately NOT
    // limited to the parent chain: a player who transferred between unrelated
    // kingdoms is worth mentioning too, and mentioning is all this does.
    function cpShowRelatedLadders(aw) {
        var box = gid('cp-grant-rank-related');
        if (!box) { return; }
        box.style.display = 'none';
        box.textContent = '';
        var meta = cpPseudoLadderInfo && cpPseudoLadderInfo[String(aw.KingdomAwardId)];
        if (!meta || !meta.Slug) { return; }          // not a kingdom-original ladder
        var map = cpAdhocHeldRanks[String(aw.MundaneId || '')];
        if (!map) { return; }                          // held ranks not fetched yet
        var found = [];
        for (var kaid in cpPseudoLadderInfo) {
            if (!Object.prototype.hasOwnProperty.call(cpPseudoLadderInfo, kaid)) { continue; }
            if (String(kaid) === String(aw.KingdomAwardId)) { continue; }
            var sib = cpPseudoLadderInfo[kaid];
            if (!sib || sib.Slug !== meta.Slug) { continue; }
            var r = parseInt(map['k' + kaid], 10) || 0;
            if (r > 0) { found.push({ name: sib.Name, kingdom: sib.Kingdom, rank: r }); }
        }
        if (!found.length) { return; }
        found.sort(function(a, b) { return b.rank - a.rank; });
        var parts = found.map(function(f) {
            return esc(f.name) + (f.kingdom ? ' (' + esc(f.kingdom) + ')' : '') + ' at rank ' + f.rank;
        });
        box.innerHTML = '<i class="fas fa-circle-info" style="margin-right:6px"></i>Also holds ' + parts.join('; ')
            + '. This is a separate ladder in the ORK &mdash; shown in case the ranks should continue.';
        box.style.display = '';
    }

    window.cpSelectGrantRank = function(rank) {
        gid('cp-grant-rank').value = rank;
        var pills = gid('cp-grant-rank-pills').querySelectorAll('.cp-rank-pill');
        for (var i = 0; i < pills.length; i++) {
            pills[i].classList.toggle('cp-rank-pill-selected', String(pills[i].dataset.rank) === String(rank));
        }
    };

    window.cpSelectAdhocRank = function(rank) {
        gid('cp-adhoc-rank-val').value = rank;
        var pills = gid('cp-adhoc-rank-pills').querySelectorAll('.cp-rank-pill');
        for (var i = 0; i < pills.length; i++) {
            pills[i].classList.toggle('cp-rank-pill-selected', String(pills[i].dataset.rank) === String(rank));
        }
    };

    window.cpSubmitAdhoc = function() {
        var mundaneId = gid('cp-adhoc-mundane-id').value;
        var kaId      = gid('cp-adhoc-award-id').value;
        var rank      = gid('cp-adhoc-rank-wrap').style.display !== 'none' ? (parseInt(gid('cp-adhoc-rank-val').value, 10) || 0) : 0;
        var notes     = gid('cp-adhoc-notes').value.trim();
        var pubComment = gid('cp-adhoc-pubcomment').value.trim();
        var ptl       = gid('cp-adhoc-ptl').checked ? 1 : 0;
        var errEl     = gid('cp-adhoc-error');

        if (!mundaneId) { errEl.textContent = 'Please select a recipient.'; errEl.style.display = 'block'; return; }
        if (!kaId)      { errEl.textContent = 'Please select an award.';    errEl.style.display = 'block'; return; }
        errEl.style.display = 'none';

        var fd = new FormData();
        fd.append('CourtId',        courtId);
        fd.append('MundaneId',      mundaneId);
        fd.append('KingdomAwardId', kaId);
        fd.append('Rank',           rank);
        fd.append('PassToLocal',    ptl);
        fd.append('Notes',          notes);
        fd.append('PublicComment',  pubComment);

        var btn = gid('cp-adhoc-save');
        btn.disabled = true;
        post('CourtAjax/add_award', fd).then(function(d) {
            btn.disabled = false;
            if (d.status === 0) {
                cpAppendAwardRow(d.award);
                cpCloseAdhocModal();
            } else {
                errEl.textContent = d.error || 'Could not add award.';
                errEl.style.display = 'block';
            }
        }).catch(function(e) { btn.disabled = false; errEl.textContent = 'Request failed.'; errEl.style.display = 'block'; });
    };

    // ---- Append a new award row to the list ----
    // A line's rank pill, as the Order row and Resource Planning show it. Mirror of the
    // server-rendered row: a ladder line with no rank yet gets a placeholder chip, not
    // blank -- blank made it read as a one-off award.
    function cpRankPillHtml(aw) {
        if (!cpIsLadder(aw)) return '';
        var rank = parseInt(aw.Rank, 10) || 0;
        return rank > 0
            ? '<span class="ladder-rank cp-award-rank" data-lvl="' + Math.min(rank, 10) + '">Rank ' + rank + '</span>'
            : '<span class="ladder-rank ladder-rank-unset cp-award-rank" data-tip="Ladder award — the rank is chosen when this line is granted.">Rank at grant</span>';
    }

    function cpAppendAwardRow(aw) {
        var empty = gid('cp-award-empty');
        if (empty) empty.remove();
        // Never render the same court line twice. add_award is idempotent for a
        // recommendation-backed line (a repeat add returns the EXISTING row with
        // AlreadyOnCourt), and the delta-sync/heartbeat can also replay an add another
        // officer already put on screen. Without this guard those paths paint a second
        // DOM row for one court_award_id, and the duplicate's buttons act on a row the
        // officer thinks is separate.
        if (gid('cp-aw-' + aw.CourtAwardId)) { return; }
        // Register in the client model so grant/skip/reconcile can find the row (walk-on
        // adds must be grantable without a reload). Idempotent.
        if (!courtAwards.some(function(x) { return String(x.CourtAwardId) === String(aw.CourtAwardId); })) {
            courtAwards.push(aw);
        }
        var ptlBadge = aw.PassToLocal ? '<span class="cp-flag-local" data-tip="Pass to Local — this award will be handed down to the recipient\'s home park to grant at their court."><i class="fas fa-arrow-down"></i></span>' : '';
        var recBadge = aw.RecommendationsId ? '<span class="cp-flag-rec" data-tip="This award came from a submitted recommendation."><i class="fas fa-star"></i></span>' : '';
        var rankStr  = cpRankPillHtml(aw);
        var noteBtn  = aw.Notes ? '<button class="cp-note-btn" data-note="' + esc(aw.Notes) + '" onclick="event.stopPropagation();cpShowNote(this)" data-tip="View note" aria-label="View internal note"><i class="fas fa-comment-alt"></i></button>' : '';
        var typeBadge = window.cpTypeBadge(aw);
        var typeClass = typeBadge[0], typeLabel = typeBadge[1], typeTip = typeBadge[2];
        var typeRow   = aw.IsTitle ? 'title'  : (aw.IsLadder ? 'ladder' : 'award');
        var html = '<div class="cp-award-row cp-aw-type-' + typeRow + '" id="cp-aw-' + aw.CourtAwardId + '" data-court-award-id="' + aw.CourtAwardId + '" data-rowversion="' + (aw.RowVersion || 0) + '" data-sort="' + aw.SortOrder + '">' +
            '<div class="cp-award-row-main cp-row-grid" onclick="cpToggleAward(' + aw.CourtAwardId + ')">' +
            '<div class="cp-cell cp-cell-order">' +
            // The drag handle the server row has (draft only). It was missing here, so
            // every award added without a reload -- ad-hoc, artisan, walk-on, or one
            // another officer added that arrived through the poll -- could only be
            // moved with the arrows until the page was reloaded.
            (courtStatus === 'draft' ? '<span class="cp-award-drag" data-tip="Drag to reorder" aria-label="Drag to reorder" onclick="event.stopPropagation()"><i class="fas fa-grip-vertical"></i></span>' : '') +
            '<div class="cp-reorder-btns">' +
            '<button class="cp-reorder-btn" data-tip="Move up" aria-label="Move award up" onclick="event.stopPropagation();cpMoveAward(' + aw.CourtAwardId + ',-1)">&#9650;</button>' +
            '<button class="cp-reorder-btn" data-tip="Move down" aria-label="Move award down" onclick="event.stopPropagation();cpMoveAward(' + aw.CourtAwardId + ',1)">&#9660;</button>' +
            '</div></div>' +
            '<div class="cp-cell cp-cell-num"></div>' +
            '<div class="cp-cell cp-cell-recipient cp-award-name">' +
                '<span class="cp-recipient-name">' + esc(aw.Persona) + '</span>' + (aw.IsLegend ? ' <span class="legend-pill">Legend</span>' : '') +
                (aw.ParkAbbrev ? '<span class="cp-award-park">' + esc(aw.ParkAbbrev) + '</span>' : '') +
                noteBtn +
            '</div>' +
            '<div class="cp-cell cp-cell-awardcol"><div class="cp-cell-award">' +
                '<span class="cp-award-name-text">' + esc(aw.AwardName) + '</span>' + rankStr +
            '</div><span class="cp-grantor-slot"></span></div>' +
            '<div class="cp-cell cp-cell-type"><span class="' + typeClass + '" data-tip="' + esc(typeTip) + '">' + typeLabel + '</span></div>' +
            '<div class="cp-cell cp-cell-flags cp-award-flags">' + ptlBadge + recBadge + '</div>' +
            '<div class="cp-cell cp-cell-tracking">' + cpTrackChipHtml('scroll', aw.ScrollStatus, aw.CourtAwardId) + '<span class="cp-rg-slot"></span>' + '</div>' +
            '<div class="cp-cell cp-cell-status"><span class="cp-aw-badge" style="background:#edf2f7;color:#4a5568">Planned</span></div>' +
            '<div class="cp-cell cp-cell-chevron"><i class="fas fa-chevron-down"></i></div>' +
            '</div>' +
            '<div class="cp-award-row-expand" id="cp-aw-expand-' + aw.CourtAwardId + '">' +
            '<div class="cp-expand-grid">' +
            '<div>' + cpPubCommentFieldHtml(aw.CourtAwardId, aw.RecReason, aw.PublicComment, aw.PublicCommentCleared, aw.RecMonarchyOnly) + '</div>' +
            '<div><div class="cp-expand-label">Internal Notes</div>' + cpFieldBoxHtml('internal', '<textarea class="cp-notes-area cp-notes-internal" id="cp-notes-' + aw.CourtAwardId + '" placeholder="Monarchy notes…">' + esc(aw.Notes || '') + '</textarea>') + '</div>' +
            '</div>' +
            cpPtlBlockHtml(aw.CourtAwardId, aw.RecommendationsId, aw.PassToLocal) +
            '<div class="cp-expand-grid" style="margin-top:8px">' +
            '<div class="cp-scroll-maker-field" id="cp-scroll-maker-field-' + aw.CourtAwardId + '"' + (cpTrackGroup('scroll', aw.ScrollStatus) === 'print' ? ' hidden' : '') + '><div class="cp-expand-label">Scroll Maker</div><div style="position:relative"><input type="text" id="cp-scroll-maker-text-' + aw.CourtAwardId + '" class="cp-maker-ac" data-drop="cp-scroll-drop-' + aw.CourtAwardId + '" data-hidden="cp-scroll-maker-id-' + aw.CourtAwardId + '" placeholder="Search by persona…" autocomplete="off" style="width:100%;padding:5px 8px;border:1px solid #cbd5e0;border-radius:5px"><input type="hidden" id="cp-scroll-maker-id-' + aw.CourtAwardId + '" value="0"><div id="cp-scroll-drop-' + aw.CourtAwardId + '" class="cp-ac-dropdown" style="display:none;position:fixed;z-index:1000;background:#fff;border:1px solid #e2e8f0;border-radius:5px;box-shadow:0 4px 12px rgba(0,0,0,.12);max-height:200px;overflow-y:auto"></div></div></div>' +
            '</div>' +
            '<div class="cp-rg" id="cp-rg-' + aw.CourtAwardId + '" data-caid="' + aw.CourtAwardId + '"></div>' +
            '<div style="margin-bottom:10px"><div class="cp-expand-label" style="margin-bottom:6px">Contributing Artisans</div><div id="cp-artisans-' + aw.CourtAwardId + '">' + (Array.isArray(aw.Artisans) ? aw.Artisans.map(cpArtisanRowHtml).join('') : '') + '</div>' +
            '<button class="cp-btn-sm cp-btn-outline" style="margin-top:6px" onclick="cpOpenArtisanModal(' + aw.CourtAwardId + ')"><i class="fas fa-plus"></i> Add Artisan</button></div>' +
            '<div class="cp-expand-actions">' +
            (cpMoveTargets.length ? '<button type="button" class="cp-btn-sm cp-btn-outline cp-move-court-btn" data-tip="Move this award to another court" onclick="cpMoveToCourt(' + aw.CourtAwardId + ')"><i class="fas fa-exchange-alt"></i> Move to Another Court</button>' : '') +
            '<button class="cp-btn-primary cp-btn-sm cp-row-save is-saved" onclick="cpSaveAward(' + aw.CourtAwardId + ')"><i class="fas fa-check"></i> Saved</button>' +
            '<button class="cp-btn-sm cp-btn-danger-inline" data-cp-guarded="given" data-cp-tip-open="Remove this award line from the court" data-tip="Remove this award line from the court" onclick="cpRemoveAward(' + aw.CourtAwardId + ')"><i class="fas fa-trash"></i> Remove</button>' +
            '</div></div></div>';
        gid('cp-award-list').insertAdjacentHTML('beforeend', html);
        // Published-mode walk-on: render the Grant/Skip lifecycle actions for the new row
        // (cpSetRowStatus builds them only when courtStatus === 'published').
        if (courtStatus === 'published') cpSetRowStatus(aw.CourtAwardId, aw.Status || 'planned');
        cpPaintGrantor(aw.CourtAwardId);
        cpRgPaint(aw.CourtAwardId);
        cpRefreshStatusBar();
        var cnt = gid('cp-award-count');
        if (cnt) cnt.textContent = '(' + document.querySelectorAll('#cp-award-list .cp-award-row').length + ')';
        cpRenumberRows();
        cpRpInvalidate();
        cpSyncExpandAll();
    }

    // ---- Court notes: non-award line items on the running order ----
    function cpCnFind(noteId) {
        for (var i = 0; i < courtNotes.length; i++) {
            if (String(courtNotes[i].CourtNoteId) === String(noteId)) return courtNotes[i];
        }
        return null;
    }
    function cpCnBodyHtml(n) {
        return '<div class="cp-cn-title">' + esc(n.Title || '') + '</div>' +
            (n.Details ? '<div class="cp-cn-details">' + esc(n.Details) + '</div>' : '') +
            cpCnPeopleHtml(n);
    }
    // A note's associated people on its row: small pills, as picked. Mirrors the PHP row.
    function cpCnPeopleHtml(n) {
        var people = Array.isArray(n.People) ? n.People : [];
        if (!people.length) return '';
        return '<div class="cp-cn-people"><i class="fas fa-user-friends" aria-hidden="true"></i> ' +
            people.map(function(p) {
                return '<span class="cp-cn-person">' + esc(p.Persona || '') +
                    (p.ParkAbbrev ? ' <span class="cp-cn-person-park">' + esc(p.ParkAbbrev) + '</span>' : '') + '</span>';
            }).join('') + '</div>';
    }
    function cpCnPeopleKey(n) {
        return (Array.isArray(n.People) ? n.People : []).map(function(p) { return p.MundaneId; }).join(',');
    }
    // JS twin of the PHP note row. Only ever called on a draft or published court
    // (a complete court refuses note writes and does not poll), so the actions
    // always render; the drag handle is draft-only, as it is for award rows.
    function cpCnRowHtml(n) {
        var id = parseInt(n.CourtNoteId, 10);
        return '<div class="cp-cn-row" id="cp-cn-' + id + '" data-court-note-id="' + id + '">' +
            '<div class="cp-cn-main">' +
                '<div class="cp-cell cp-cell-order">' +
                    (courtStatus === 'draft' ? '<span class="cp-award-drag" data-tip="Drag to reorder" aria-label="Drag to reorder"><i class="fas fa-grip-vertical"></i></span>' : '') +
                    '<div class="cp-reorder-btns">' +
                        '<button class="cp-reorder-btn" data-tip="Move up" aria-label="Move note up" onclick="cpCnMove(' + id + ',-1)">&#9650;</button>' +
                        '<button class="cp-reorder-btn" data-tip="Move down" aria-label="Move note down" onclick="cpCnMove(' + id + ',1)">&#9660;</button>' +
                    '</div>' +
                '</div>' +
                '<div class="cp-cell cp-cn-mark" data-tip="Note — a line on the order that is not an award"><i class="fas fa-sticky-note"></i></div>' +
                '<div class="cp-cn-body">' + cpCnBodyHtml(n) + '</div>' +
                '<div class="cp-cell cp-cell-type cp-cn-type"><span class="cp-type-note" data-tip="Note — a line on the order that is not an award, such as an announcement.">Note</span></div>' +
                '<div class="cp-cn-actions">' +
                    '<button class="cp-cn-act" data-tip="Edit note" aria-label="Edit note" onclick="cpCnOpen(' + id + ')"><i class="fas fa-pen"></i></button>' +
                    '<button class="cp-cn-act cp-cn-act-danger" data-tip="Remove note" aria-label="Remove note" onclick="cpCnRemove(' + id + ')"><i class="fas fa-trash"></i></button>' +
                '</div>' +
            '</div>' +
        '</div>';
    }
    // Put a note row on screen at the top or bottom of the running order. Idempotent,
    // like cpAppendAwardRow: the heartbeat can replay an add this officer just made.
    function cpCnInsertRow(n, position) {
        if (gid('cp-cn-' + n.CourtNoteId)) return;
        var first = position === 'top' ? cpLineRows()[0] : null;
        if (first) first.insertAdjacentHTML('beforebegin', cpCnRowHtml(n));
        else       gid('cp-award-list').insertAdjacentHTML('beforeend', cpCnRowHtml(n));
        cpSyncEmptyState();
    }
    function cpCnRemoveRow(noteId) {
        var row = gid('cp-cn-' + noteId);
        if (row) row.remove();
        for (var i = courtNotes.length - 1; i >= 0; i--) {
            if (String(courtNotes[i].CourtNoteId) === String(noteId)) courtNotes.splice(i, 1);
        }
        cpSyncEmptyState();
    }
    // Heartbeat: bring the note rows in line with the server's list. Placement is
    // left to cpApplyServerOrderFull, which runs straight after.
    function cpCnReconcile(serverNotes) {
        var seen = {};
        serverNotes.forEach(function(sn) {
            seen[String(sn.CourtNoteId)] = true;
            var n = cpCnFind(sn.CourtNoteId);
            if (!n) {
                courtNotes.push({ CourtNoteId: sn.CourtNoteId, Title: sn.Title, Details: sn.Details || '', SortOrder: sn.SortOrder, People: sn.People || [] });
                cpCnInsertRow(sn, 'bottom');
                return;
            }
            if (n.Title !== sn.Title || n.Details !== (sn.Details || '') || cpCnPeopleKey(n) !== cpCnPeopleKey(sn)) {
                n.Title = sn.Title;
                n.Details = sn.Details || '';
                n.People = sn.People || [];
                var body = document.querySelector('#cp-cn-' + sn.CourtNoteId + ' .cp-cn-body');
                if (body) body.innerHTML = cpCnBodyHtml(n);
            }
            n.SortOrder = sn.SortOrder;
        });
        courtNotes.slice().forEach(function(n) {
            if (!seen[String(n.CourtNoteId)]) cpCnRemoveRow(n.CourtNoteId);
        });
    }

    var cpCnEditingId = 0;   // 0 = adding a new note
    // The note dialog's associated people: [{MundaneId, Persona, ParkAbbrev, IsLegend}],
    // in the order they were picked. Shown as pills; sent as People=<ids> on save.
    var cpCnPeople = [];
    function cpCnRenderPills() {
        var box = gid('cp-cn-pills');
        if (!box) return;
        box.innerHTML = cpCnPeople.map(function(p, i) {
            return '<span class="cp-cn-pill">' + esc(p.Persona || '') +
                '<button type="button" class="cp-cn-pill-x" aria-label="Remove ' + esc(p.Persona || '') + '"' +
                ' onclick="cpCnRemovePerson(' + i + ')">&times;</button></span>';
        }).join('');
    }
    // onPick from cpAcSearch: add the player (once) and clear the box for the next.
    window.cpCnAddPerson = function(p) {
        var id = parseInt(p.MundaneId, 10) || 0;
        var input = gid('cp-cn-person');
        if (id && !cpCnPeople.some(function(x) { return parseInt(x.MundaneId, 10) === id; })) {
            cpCnPeople.push({ MundaneId: id, Persona: p.Persona || '', ParkAbbrev: p.PAbbr || '', IsLegend: !!p.Legend });
            cpCnRenderPills();
        }
        input.value = '';
        gid('cp-cn-person-id').value = '';
        input.focus();
    };
    window.cpCnRemovePerson = function(i) {
        cpCnPeople.splice(i, 1);
        cpCnRenderPills();
        gid('cp-cn-person').focus();
    };
    // Backspace in an empty search box takes off the last pill, as tag fields do.
    window.cpCnPersonKey = function(e) {
        if (e.key === 'Backspace' && !e.target.value && cpCnPeople.length) {
            cpCnPeople.pop();
            cpCnRenderPills();
        }
    };
    window.cpCnOpen = function(noteId) {
        var n = noteId ? cpCnFind(noteId) : null;
        cpCnEditingId = n ? n.CourtNoteId : 0;
        gid('cp-cn-modal-title-text').textContent = n ? 'Edit Note' : 'Add Note to Court';
        gid('cp-cn-title').value   = n ? n.Title : '';
        gid('cp-cn-details').value = n ? n.Details : '';
        cpCnPeople = n && Array.isArray(n.People) ? n.People.slice() : [];
        gid('cp-cn-person').value = '';
        cpCnRenderPills();
        // Adding offers the two ends of the order; editing leaves the note where it is.
        document.querySelectorAll('#cp-cn-modal .cp-cn-add').forEach(function(b) { b.style.display = n ? 'none' : ''; });
        gid('cp-cn-save').style.display  = n ? '' : 'none';
        gid('cp-cn-error').style.display = 'none';
        gid('cp-cn-modal').style.display = 'flex';
        cpSyncScrollLock();
        setTimeout(function() { gid('cp-cn-title').focus(); }, 50);
    };
    window.cpCnClose = function() {
        gid('cp-cn-modal').style.display = 'none';
        cpHideAcDropdowns();
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };
    // position: 'top' | 'bottom' when adding; ignored when saving an edit.
    window.cpCnSubmit = function(position) {
        var errEl   = gid('cp-cn-error');
        var title   = gid('cp-cn-title').value.trim();
        var details = gid('cp-cn-details').value.trim();
        if (!title) {
            errEl.textContent = 'Give the note a title.';
            errEl.style.display = 'block';
            gid('cp-cn-title').focus();
            return;
        }
        var buttons = document.querySelectorAll('#cp-cn-modal .cp-modal-footer button');
        function lock(on) { buttons.forEach(function(b) { b.disabled = on; }); }
        var editingId = cpCnEditingId;
        var fd = new FormData();
        fd.append('Title', title);
        fd.append('Details', details);
        var people = cpCnPeople.slice();
        fd.append('People', people.map(function(p) { return p.MundaneId; }).join(','));
        if (editingId) {
            fd.append('CourtNoteId', editingId);
        } else {
            fd.append('CourtId', courtId);
            fd.append('Position', position === 'top' ? 'top' : 'bottom');
        }
        lock(true);
        post('CourtAjax/' + (editingId ? 'update_note' : 'add_note'), fd).then(function(d) {
            lock(false);
            if (!d || d._postFailed) return;
            if (d.status !== 0) {
                errEl.textContent = d.error || 'Could not save the note.';
                errEl.style.display = 'block';
                return;
            }
            if (editingId) {
                var n = cpCnFind(editingId);
                if (n) {
                    n.Title = title;
                    n.Details = details;
                    n.People = people;
                    var body = document.querySelector('#cp-cn-' + editingId + ' .cp-cn-body');
                    if (body) body.innerHTML = cpCnBodyHtml(n);
                }
            } else {
                // Stamp the new note against the CLIENT's numbers, not the server's:
                // a local reorder restamps every line 1..N, so the server's sort_order
                // for the new row is not comparable until the next full reconcile.
                var sorts = courtAwards.concat(courtNotes).map(function(l) { return l.SortOrder; });
                var note  = d.note;
                if (sorts.length) {
                    note.SortOrder = position === 'top' ? Math.min.apply(null, sorts) - 1 : Math.max.apply(null, sorts) + 1;
                }
                courtNotes.push(note);
                cpCnInsertRow(note, position === 'top' ? 'top' : 'bottom');
            }
            cpCnClose();
        });
    };
    window.cpCnRemove = function(noteId) {
        cpConfirm({
            title: 'Remove note',
            body: 'Remove this note from the court plan?',
            confirmLabel: 'Remove',
            danger: true,
            onConfirm: function() {
                var fd = new FormData();
                fd.append('CourtNoteId', noteId);
                post('CourtAjax/remove_note', fd).then(function(d) {
                    if (d.status === 0) cpCnRemoveRow(noteId);
                    else if (!d._postFailed) cpAlert(d.error || 'Could not remove the note.');
                });
            }
        });
    };

    // ---- Artisan modal ----
    window.cpOpenArtisanModal = function(caid) {
        currentArtisanCourtAwardId = caid;
        gid('cp-art-persona').value       = '';
        gid('cp-art-mundane-id').value    = '';
        gid('cp-art-contribution').value  = '';
        gid('cp-art-error').style.display = 'none';
        gid('cp-artisan-modal').style.display = 'flex';
        cpSyncScrollLock();
        setTimeout(function() { gid('cp-art-persona').focus(); }, 50);
    };
    window.cpCloseArtisanModal = function() {
        gid('cp-artisan-modal').style.display = 'none';
        cpHideAcDropdowns();
        gid('cp-art-mundane-id').value = '';
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };

    // One artisan line in an Order row's "Contributing Artisans" list. The PHP render of
    // #cp-artisans-<id> produces the same markup; cpRemoveArtisan reads the persona from
    // <strong> and the contribution from <span>.
    function cpArtisanRowHtml(art) {
        var id = parseInt(art.CourtAwardArtisanId, 10) || 0;
        return '<div class="cp-artisan-row" id="cp-art-' + id + '">' +
            '<i class="fas fa-paint-brush" style="color:#9f7aea"></i>' +
            '<strong>' + esc(art.Persona || '') + '</strong>' + (art.IsLegend ? ' <span class="legend-pill">Legend</span>' : '') +
            (art.Contribution ? '<span style="color:#718096">— ' + esc(art.Contribution) + '</span>' : '') +
            '<button class="cp-btn-danger-sm" data-tip="Remove artisan" aria-label="Remove artisan" onclick="cpRemoveArtisan(' + id + ')"><i class="fas fa-times"></i></button>' +
            '</div>';
    }
    function cpArtisanIds(list) {
        return (list || []).map(function(r) { return String(parseInt(r.CourtAwardArtisanId, 10) || 0); }).join(',');
    }
    // Rebuild a line's Order artisan list from the server's when the two differ (a
    // peer's add or remove), so a removed artisan never keeps a live ×.
    function cpSyncArtisanList(caid, list) {
        var box = gid('cp-artisans-' + caid);
        if (!box) return;
        var shown = Array.prototype.map.call(box.querySelectorAll('.cp-artisan-row'), function(el) {
            return String(parseInt(el.id.replace('cp-art-', ''), 10) || 0);
        }).join(',');
        if (shown === cpArtisanIds(list)) return;
        box.innerHTML = (list || []).map(cpArtisanRowHtml).join('');
    }

    window.cpSubmitArtisan = function() {
        var artCaid      = currentArtisanCourtAwardId;
        var mundaneId    = gid('cp-art-mundane-id').value;
        var contribution = gid('cp-art-contribution').value.trim();
        var errEl        = gid('cp-art-error');

        if (!mundaneId) { errEl.textContent = 'Please select an artisan.'; errEl.style.display = 'block'; return; }
        errEl.style.display = 'none';

        var fd = new FormData();
        fd.append('CourtAwardId',  currentArtisanCourtAwardId);
        fd.append('MundaneId',     mundaneId);
        fd.append('Contribution',  contribution);

        post('CourtAjax/add_artisan', fd).then(function(d) {
            if (d.status === 0) {
                var a   = d.artisan;
                var box = gid('cp-artisans-' + artCaid);
                if (box) box.insertAdjacentHTML('beforeend', cpArtisanRowHtml(a));
                var am = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(artCaid); });
                if (am) {
                    if (!Array.isArray(am.Artisans)) am.Artisans = [];
                    am.Artisans.push({ CourtAwardArtisanId: a.CourtAwardArtisanId, MundaneId: a.MundaneId, Persona: a.Persona, IsLegend: a.IsLegend, Contribution: a.Contribution });
                }
                cpCloseArtisanModal();
                // After the close, so the focus it hands back to the Resource Planning
                // "+" is the one the re-render then carries over to the new "+".
                cpRpInvalidate();
            } else {
                errEl.textContent = d.error || 'Could not add artisan.';
                errEl.style.display = 'block';
            }
        });
    };

    window.cpRemoveArtisan = function(artId) {
        // Name who is being removed, and what they did. "Remove this artisan?"
        // restated the button and told the user nothing -- with several artisans
        // on one award there was no way to tell from the dialog which row the X
        // belonged to. Both facts are already in the row, so read them from the
        // DOM rather than threading them through every call site; the markup is
        // identical whether the row came from PHP or from cpAddArtisan().
        var row  = gid('cp-art-' + artId);
        var who  = row && row.querySelector('strong') ? row.querySelector('strong').textContent.trim() : '';
        var what = row && row.querySelector('span') ? row.querySelector('span').textContent.replace(/^\s*[\u2014-]\s*/, '').trim() : '';
        var body;
        if (who && what) {
            body = 'Remove ' + who + ' (' + what + ') from this award\u2019s artisans? They will no longer be credited on the court report.';
        } else if (who) {
            body = 'Remove ' + who + ' from this award\u2019s artisans? They will no longer be credited on the court report.';
        } else {
            body = 'Remove this artisan? They will no longer be credited on the court report.';
        }
        cpConfirm({
            title: 'Remove artisan',
            body: body,
            confirmLabel: 'Remove',
            danger: true,
            onConfirm: function() { cpDoRemoveArtisan(artId); }
        });
    };

    function cpDoRemoveArtisan(artId) {
        var fd = new FormData();
        fd.append('CourtAwardArtisanId', artId);
        post('CourtAjax/remove_artisan', fd).then(function(d) {
            if (d.status === 0) {
                var el = gid('cp-art-' + artId); if (el) el.remove();
                courtAwards.forEach(function(x) {
                    if (!Array.isArray(x.Artisans)) return;
                    x.Artisans = x.Artisans.filter(function(r) { return String(r.CourtAwardArtisanId) !== String(artId); });
                });
                cpRpInvalidate();
            }
            else if (!d._postFailed) cpAlert(d.error || 'Could not remove.');
        });
    };

    // ---- Maker autocomplete (delegated) ----
    document.addEventListener('input', function(e) {
        var el = e.target;
        if (!el.classList.contains('cp-maker-ac')) return;
        var caid      = cpRowCaid(el);
        cpAcSearch(el, el.dataset.drop, el.dataset.hidden, function() {
            if (!caid) return;
            cpRowMarkDirty(caid);
        }, true);
    });

    // ---- Autocomplete ----
    // cpPositionAc / cpAcBind / cpAcUnbind / cpAcDismiss / cpHideAcDropdowns / cpAcSearch
    // now live in the shared default/script/court-planner.js (linked at the top of this
    // template) — Court_record.tpl carried a near-verbatim second copy of all six. The
    // shared module reads window.cpAcConfig (set below) for the UIR and the COURT's
    // kingdom id, keeps the scoped `&q=` call, and still publishes cpAcOpenDrop on
    // window so the `if (cpAcOpenDrop === drop) cpAcUnbind();` checks below keep working.

    // Scroll lock, derived from the DOM rather than a counter so it cannot desync across
    // the six open paths + the shared backdrop/Escape closers. It must go on <html>, NOT
    // <body>: orkui.css sets html{overflow-x:hidden}, so the root is the scroll container
    // and overflow no longer propagates from body — a body lock would do nothing to the
    // page behind the modal while making body its own scroll container (which suspends
    // the sticky list header). Restores the PREVIOUS inline value, not ''.
    var cpPrevRootOverflow = null;
    function cpSyncScrollLock() {
        var open = false;
        document.querySelectorAll('.cp-overlay[id]').forEach(function(o) {
            if (o.style.display === 'flex') open = true;
        });
        var root = document.documentElement;
        if (open) {
            if (cpPrevRootOverflow === null) {
                cpPrevRootOverflow = root.style.overflowY;
                root.style.overflowY = 'hidden';
            }
        } else if (cpPrevRootOverflow !== null) {
            root.style.overflowY = cpPrevRootOverflow;
            cpPrevRootOverflow = null;
        }
    }

    // ---- Note popup ----
    window.cpShowNote = function(btn) {
        var popup = gid('cp-note-popup');
        gid('cp-note-popup-text').textContent = btn.dataset.note || '';
        popup.style.display = 'block';
        var r  = btn.getBoundingClientRect();
        var pw = popup.offsetWidth;
        var ph = popup.offsetHeight;
        var top = r.bottom + 6;
        if (top + ph > window.innerHeight - 10) top = r.top - ph - 6;
        var left = r.left;
        if (left + pw > window.innerWidth - 10) left = window.innerWidth - pw - 10;
        popup.style.top  = Math.max(10, top)  + 'px';
        popup.style.left = Math.max(10, left) + 'px';
    };
    window.cpDismissNote = function() {
        var popup = gid('cp-note-popup');
        if (popup) popup.style.display = 'none';
    };

    // ---- Publish choice: Run vs Plan (spec §5.2) ----
    window.cpOpenPublishModal = function() {
        var e = gid('cp-publish-error'); if (e) e.style.display = 'none';
        gid('cp-publish-modal').style.display = 'flex';
        cpSyncScrollLock();
    };
    window.cpClosePublishModal = function() {
        var m = gid('cp-publish-modal'); if (m) m.style.display = 'none';
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };
    window.cpDoPublish = function(mode) {
        var fd = new FormData();
        fd.append('CourtId', courtId);
        fd.append('Status', 'published');
        fd.append('Mode', mode === 'plan' ? 'plan' : 'run');
        post('CourtAjax/update_court_status', fd).then(function(d) {
            if (d.status === 0) { location.reload(); }
            else if (!d._postFailed) {
                var e = gid('cp-publish-error');
                e.textContent = d.error || 'Could not publish.';
                e.style.display = 'block';
            }
        });
    };

    // ---- Prepopulate skipped-from-last-court (spec §6.5) ----
    window.cpPrepopulate = function() {
        var btn = gid('cp-prev-btn');
        if (btn) btn.disabled = true;
        var fd = new FormData();
        fd.append('CourtId', courtId);
        post('CourtAjax/prepopulate_from_last_court', fd).then(function(d) {
            if (d.status === 0) { location.reload(); }
            else { if (btn) btn.disabled = false; if (!d._postFailed) cpAlert(d.error || 'Could not prepopulate.'); }
        });
    };
    window.cpDismissPrevBanner = function() {
        var b = gid('cp-prev-banner');
        if (b) b.classList.remove('show');
        try { sessionStorage.setItem('cp.prevBannerDismissed.' + courtId, '1'); } catch (e) {}
    };

    // ---- Complete-court modal (spec §6.6) ----
    // Completing is one-way in this release: a complete court closes Edit Details,
    // Record Court, Return to Planning and every guarded write, and there is no amend
    // or void path yet. Say so BEFORE the officer commits rather than letting them
    // discover it afterwards — the two routine post-court events (a line the reeve
    // never marked, a line finalized against the wrong recipient) have no home.
    var CP_ONE_WAY_NOTE = '<span class="cp-one-way-note"><i class="fas fa-exclamation-triangle"></i> ' +
        'Completing is final — a complete court cannot be reopened, edited or re-recorded, ' +
        'and grants written to the registry can only be corrected by revoking the award on ' +
        'the player\u2019s record. Resolve anything questionable first.</span>';

    // Item 4: the citation each staged line is about to PUBLISH. ork_awards.note shows
    // on the recipient's public profile and the login-free Court Report, and finalize
    // falls back to the originating recommendation's reason when the officer wrote no
    // public comment — reasons written in confidence, often by anonymous recommenders.
    // The Complete modal is the last screen before that becomes permanent, so it counts
    // them out loud instead of letting the fallback happen silently.
    function cpCitationNote(rows) {
        var inherited = 0, none = 0;
        rows.forEach(function(a) {
            if ((a.PublicComment || '') !== '') return;
            if ((a.RecReason || '') !== '' && !a.PublicCommentCleared && !a.RecMonarchyOnly) inherited++;
            else none++;
        });
        if (!inherited && !none) return '';
        var parts = [];
        if (inherited) {
            parts.push('<strong>' + inherited + '</strong> will publish the originating ' +
                'recommendation\u2019s reason as its public citation, unedited');
        }
        if (none) {
            parts.push('<strong>' + none + '</strong> will publish with no citation at all');
        }
        return '<span class="cp-cite-note"><i class="fas fa-quote-left"></i> Citations: ' +
            parts.join(', and ') + '. Public comments are editable on each award row until this court is completed.</span>';
    }

    window.cpOpenCompleteModal = function() {
        if (!cpCanIssueAwards) { cpAlert(CP_NOT_ISSUER_MSG, 'Complete Court'); return; }
        var unresolved = 0, staged = 0, given = 0, stagedRows = [];
        courtAwards.forEach(function(a) {
            if (a.Status === 'planned' || a.Status === 'announced') unresolved++;
            else if (a.Status === 'staged') { staged++; stagedRows.push(a); }
            else if (a.Status === 'given') given++;
        });
        var lead = gid('cp-complete-lead');
        var opts = gid('cp-complete-opts');
        var fail = gid('cp-complete-fail');
        fail.style.display = 'none'; fail.innerHTML = '';
        opts.innerHTML = '';
        if (unresolved > 0 && staged === 0 && given === 0) {
            // Nothing has been marked Given on this court. Closing now would grant
            // nothing — an officer who read "Lock as Plan" as the bulk grant lands
            // here (court 63, Dec 2026). Say so and point at Record Court first.
            lead.innerHTML = '<strong>Nothing has been recorded yet.</strong> All <strong>' + unresolved + '</strong> award' +
                (unresolved === 1 ? ' is' : 's are') + ' still planned and none ' + (unresolved === 1 ? 'is' : 'are') +
                ' marked Given. Completing now closes this court <strong>without granting anything</strong>. ' +
                'To grant them, go to Record Court and use “Mark all remaining Given”, then Finalize.' + CP_ONE_WAY_NOTE;
            opts.innerHTML =
                '<a class="cp-complete-opt cp-co-primary" href="' + uir + 'Court/record/' + courtId + '" style="text-decoration:none"><i class="fas fa-clipboard-check"></i><div>' +
                    '<div class="cp-co-title">Record Court first</div>' +
                    '<div class="cp-co-desc">Mark the awards Given (one by one, or all at once), then come back to finalize.</div></div></a>' +
                '<div class="cp-complete-opt cp-co-danger" onclick="cpDoFinalize(1)"><i class="fas fa-forward"></i><div>' +
                    '<div class="cp-co-title">Skip All and Close</div>' +
                    '<div class="cp-co-desc">Mark all ' + unresolved + ' as skipped and complete. Nothing is granted.</div></div></div>' +
                '<div class="cp-complete-opt cp-co-danger" onclick="cpDoFinalize(0)"><i class="fas fa-times"></i><div>' +
                    '<div class="cp-co-title">Close Without Granting</div>' +
                    '<div class="cp-co-desc">Complete with nothing granted. The planned awards resurface on the next court.</div></div></div>';
        } else if (unresolved > 0) {
            lead.innerHTML = '<strong>' + unresolved + '</strong> award' + (unresolved === 1 ? ' is' : 's are') +
                ' still unresolved (not granted or skipped)' +
                (staged > 0 ? ', and <strong>' + staged + '</strong> grant' + (staged === 1 ? ' is' : 's are') + ' staged to finalize' : '') +
                '. How would you like to complete this court?' + cpCitationNote(stagedRows) + CP_ONE_WAY_NOTE;
            opts.innerHTML =
                '<div class="cp-complete-opt cp-co-danger" onclick="cpDoFinalize(1)"><i class="fas fa-forward"></i><div>' +
                    '<div class="cp-co-title">Skip Remaining Awards</div>' +
                    '<div class="cp-co-desc">Mark the ' + unresolved + ' unresolved award' + (unresolved === 1 ? '' : 's') + ' as skipped, then finalize the staged grants and complete.</div></div></div>' +
                '<div class="cp-complete-opt cp-co-neutral" onclick="cpDoFinalize(0)"><i class="fas fa-check"></i><div>' +
                    '<div class="cp-co-title">Leave As-Is and Close</div>' +
                    '<div class="cp-co-desc">Finalize the staged grants and complete. Unresolved awards are left untouched and resurface on the next court.</div></div></div>';
        } else if (staged > 0) {
            lead.innerHTML = 'Finalize <strong>' + staged + '</strong> staged grant' + (staged === 1 ? '' : 's') +
                ' and complete this court? This records ' + (staged === 1 ? 'it' : 'them') + ' in the player registry.';
            lead.innerHTML += cpCitationNote(stagedRows) + CP_ONE_WAY_NOTE;
            opts.innerHTML =
                '<div class="cp-complete-opt cp-co-primary" onclick="cpDoFinalize(0)"><i class="fas fa-stamp"></i><div>' +
                    '<div class="cp-co-title">Finalize &amp; Complete</div>' +
                    '<div class="cp-co-desc">Commit ' + staged + ' staged grant' + (staged === 1 ? '' : 's') + ' to the permanent record and mark the court complete.</div></div></div>';
        } else {
            lead.innerHTML = 'There are no staged grants or unresolved awards. Mark this court complete?';
            lead.innerHTML += CP_ONE_WAY_NOTE;
            opts.innerHTML =
                '<div class="cp-complete-opt cp-co-primary" onclick="cpDoFinalize(0)"><i class="fas fa-check"></i><div>' +
                    '<div class="cp-co-title">Complete Court</div>' +
                    '<div class="cp-co-desc">Close out this court.</div></div></div>';
        }
        gid('cp-complete-modal').style.display = 'flex';
        cpSyncScrollLock();
    };
    window.cpCloseCompleteModal = function() {
        var m = gid('cp-complete-modal'); if (m) m.style.display = 'none';
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };
    window.cpDoFinalize = function(skipRemaining) {
        var opts = gid('cp-complete-opts');
        function lockOpts(on) {
            opts.querySelectorAll('.cp-complete-opt').forEach(function(o) {
                o.style.pointerEvents = on ? 'none' : '';
                o.style.opacity = on ? '.6' : '';
            });
        }
        lockOpts(true);
        var fd = new FormData();
        fd.append('CourtId', courtId);
        fd.append('SkipRemaining', skipRemaining ? 1 : 0);
        post('CourtAjax/finalize_court', fd).then(function(d) {
            if (d._postFailed) { lockOpts(false); return; }
            if (d.status !== 0) {
                var f = gid('cp-complete-fail');
                f.textContent = d.error || 'Could not finalize.';
                f.style.display = 'block';
                lockOpts(false);
                return;
            }
            var dupes = (d.duplicates || []).length;
            if (d.completed) {
                // A duplicate line is cancelled, not committed, so without this the
                // officer just finds an unexplained "Skipped" row after the reload.
                if (dupes) {
                    cpAlert(dupes + ' award line' + (dupes === 1 ? ' was' : 's were') +
                        ' skipped because the same recipient, award and rank had already been ' +
                        'granted by another line in this court — the honor is recorded once.',
                        'Duplicate lines skipped');
                }
                location.reload();
                return;
            }
            // Partial failure: committed some, others stay staged. Surface which and stay put.
            var f = gid('cp-complete-fail');
            var msg = '<strong>' + (d.committed || 0) + ' grant' + (d.committed === 1 ? '' : 's') + ' recorded</strong>' +
                (dupes ? ', ' + dupes + ' duplicate line' + (dupes === 1 ? '' : 's') + ' skipped' : '') + ', but ' +
                (d.failed ? d.failed.length : 0) + ' could not be committed and remain staged:';
            msg += '<ul style="margin:6px 0 0;padding-left:18px">';
            (d.failed || []).forEach(function(fl) {
                var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(fl.court_award_id); });
                var who = a ? (a.Persona + ' — ' + a.AwardName) : ('Award #' + fl.court_award_id);
                msg += '<li>' + esc(who) + ': ' + esc(fl.error || 'error') + '</li>';
            });
            msg += '</ul>';
            f.innerHTML = msg;
            f.style.display = 'block';
            lockOpts(false);
            // Reflect the rows that DID commit (now 'given') and refresh the staged count.
            cpHeartbeatPoll(true);
        });
    };

    // ---- Resource Planning tab ----
    // A second view of the same award lines, for whoever runs the court's logistics:
    // which scrolls and regalia are needed, and who is making them. It reads ONLY the
    // client model (window.courtAwards) and writes through the Order's own line-level
    // writers (cpSetScrollStatus, cpRgWrite), so there is one source
    // of truth. Every model writer calls cpRpInvalidate(); the grid re-renders from the
    // model once per frame while its tab is visible, and on show otherwise.
    var cpRpView   = gid('cp-main-content') && gid('cp-main-content').dataset.cpView === 'resources' ? 'resources' : 'order';
    var cpRpDirty  = true;    // the model moved since the last render
    var cpRpFrame  = 0;       // pending requestAnimationFrame id
    var cpRpFilter = 'all';   // survives re-renders
    // Set by the inline maker search while it is open; the render waits
    // while it is true, and the search calls cpRpInvalidate() once it clears it.
    window.cpRpEditing = false;
    // 'scroll:<caid>' / 'item:<ItemId>' -> {id, persona} while that maker's write is
    // queued or in flight; the cell shows it (aria-busy) until the write settles.
    var cpRpMakerPending = {};
    // True when a render was skipped because the maker search was open: only then does
    // closing the search need a render (it already restored its own cell from the model).
    var cpRpEditDeferred = false;

    // The standing filters. A status filter comes from a bar block instead, keyed
    // '<type>:<value>' ('regalia:4'), so no status has a button of its own.
    var CP_RP_FILTERS = [
        { key: 'all',       label: 'All' },
        { key: 'needs',     label: 'Needs an artisan' },
        { key: 'undecided', label: 'Regalia not chosen' },
        { key: 'complete',  label: 'Complete lines' }
    ];
    // The two bars, top to bottom.
    var CP_RP_TYPES = [
        { type: 'scroll',  title: 'Scrolls', icon: 'fa-scroll' },
        { type: 'regalia', title: 'Regalia', icon: 'fa-medal' }
    ];

    function cpRpInt(v) { return parseInt(v, 10) || 0; }
    // The stored value as the definition reads it: a value it does not hold is Pending
    // (cpTrackDef), so a status added to the definition is counted as itself.
    function cpRpTrackVal(type, v) { return cpRpInt(cpTrackDef(type, v).value); }
    function cpRpScroll(a)  { return cpRpTrackVal('scroll', a.ScrollStatus); }
    // What the regalia bar counts on a line: its pieces, or the line itself where it is
    // marked Not Needed with none. A line with nothing chosen has its own filter instead.
    function cpRpRegalia(a) {
        var items = cpRgItems(a);
        return items.length || !a.Regalia || cpRgUndecided(a) ? items : [{ Status: cpRgStatus(a), Name: cpTrackLabel('regalia', cpRgStatus(a)) }];
    }
    // Its scroll or any piece needs an artisan (cpNeedsArtisan: Pending, Assigned or In
    // Progress with no maker, on a line that isn't skipped).
    function cpRpNeedsArtisan(a) { return cpNeedsArtisan(a, 'scroll') || cpNeedsArtisan(a, 'regalia'); }

    // A bar block's filter key -> {type, value}, or null. Only a value the type's own
    // definition holds is a status filter, so 'regalia:3' (no Scrollery Print) is not one.
    function cpRpStatusFilter(key) {
        var m = /^(scroll|regalia):(\d+)$/.exec(String(key || ''));
        if (!m) return null;
        var v = parseInt(m[2], 10);
        return CP_TRACK_STATES[m[1]].indexOf(v) >= 0 ? { type: m[1], value: v } : null;
    }
    function cpRpValidFilter(key) {
        return CP_RP_FILTERS.some(function(f) { return f.key === key; }) || !!cpRpStatusFilter(key);
    }

    // Filter membership. Skipped lines appear only under All, the same way the bars
    // leave them out, so every count agrees with the bars above it.
    function cpRpMatches(a, key) {
        if (key === 'all') return true;
        if (a.Status === 'cancelled') return false;
        if (key === 'needs')    return cpRpNeedsArtisan(a);
        if (key === 'complete') return cpLineComplete(a);   // each item Complete or Not Needed
        if (key === 'undecided') return cpRgUndecided(a);
        var sf = cpRpStatusFilter(key);
        if (!sf) return false;
        if (sf.type === 'scroll') return cpRpScroll(a) === sf.value;
        return cpRpRegalia(a).some(function(it) { return cpRpTrackVal('regalia', it.Status) === sf.value; });
    }

    // One pass over the model for the bars, the legend and the filter counts. Each status
    // holds its {a, it} entries (running order), which become that block's slices.
    function cpRpCounts() {
        var c = { scroll: {}, regalia: {}, n: { scroll: 0, regalia: 0 }, lines: 0, need: 0, undecided: 0, complete: 0, skipped: 0, all: courtAwards.length };
        ['scroll', 'regalia'].forEach(function(t) { CP_TRACK_STATES[t].forEach(function(st) { c[t][st] = []; }); });
        courtAwards.forEach(function(a) {
            if (a.Status === 'cancelled') { c.skipped++; return; }
            c.lines++;
            // A bucket is made on first use too, so a value outside CP_TRACK_STATES (an
            // empty definition, say) cannot throw.
            function count(type, v, it) { (c[type][v] || (c[type][v] = [])).push({ a: a, it: it }); c.n[type]++; }
            count('scroll', cpRpScroll(a));
            cpRpRegalia(a).forEach(function(it) { count('regalia', cpRpTrackVal('regalia', it.Status), it); });
            if (cpRpNeedsArtisan(a)) c.need++;
            if (cpRgUndecided(a))    c.undecided++;
            if (cpLineComplete(a))   c.complete++;
        });
        return c;
    }
    function cpRpFilterCount(c, key) {
        return key === 'needs' ? c.need : key === 'complete' ? c.complete : key === 'undecided' ? c.undecided : c.all;
    }

    // A type's statuses in bar order: the definition's display order, Not Needed last.
    function cpRpBarOrder(type) {
        var list = cpTrackList(type);
        return list.filter(function(e) { return e.group !== 'notneeded'; })
            .concat(list.filter(function(e) { return e.group === 'notneeded'; }));
    }
    // A slice's tooltip: "Recipient — Award (Rank n) · Maker", or "Recipient · Hood · Maker".
    function cpRpSliceTip(e) {
        var a = e.a, who = a.Persona || 'Unknown player';
        if (e.it) return who + ' · ' + e.it.Name + (e.it.MakerId > 0 ? ' · ' + cpRgWho(e.it) : '');
        var rank = cpIsLadder(a) ? cpRpInt(a.Rank) : 0, mid = cpRpInt(a.ScrollMakerId);
        return who + ' — ' + (a.AwardName || 'Award') + (rank > 0 ? ' (Rank ' + rank + ')' : '') +
            (mid > 0 ? ' · ' + (a.ScrollMakerPersona || 'Player #' + mid) : '');
    }
    // One bar: a block per status present, each a focusable button that filters the grid
    // to its lines; inside it, one slice per scroll or piece. Widths are the counts (flex-grow).
    function cpRpBarHtml(t, c) {
        var total = c.n[t.type];
        var label = '<div class="cp-rp-bar-label"><i class="fas ' + t.icon + '" aria-hidden="true"></i>' +
            '<span>' + t.title + '</span> <b>' + total + '</b></div>';
        if (!total) {
            return '<div class="cp-rp-bar-row">' + label +
                '<div class="cp-rp-bar cp-rp-bar-empty">' + (c.lines ? 'No pieces chosen yet' : c.all ? 'Every line is skipped' : 'No awards yet') + '</div></div>';
        }
        var blocks = cpRpBarOrder(t.type).map(function(e) {
            var v = cpRpInt(e.value), items = c[t.type][v] || [];
            if (!items.length) return '';
            var key = t.type + ':' + v, on = cpRpFilter === key;
            var slices = items.map(function(e) {
                return '<span class="cp-rp-slice" data-tip="' + esc(cpRpSliceTip(e)) + '"></span>';
            }).join('');
            return '<button type="button" class="cp-rp-blk' + (on ? ' active' : '') + '" data-group="' + esc(e.group) + '"' +
                ' data-rp-filter="' + key + '" style="flex-grow:' + items.length + '" aria-pressed="' + (on ? 'true' : 'false') + '"' +
                ' aria-label="' + esc(t.title + ': ' + e.label + ', ' + items.length + ' of ' + total) + '"' +
                ' onclick="cpRpToggleFilter(\'' + key + '\')">' + slices + '</button>';
        }).join('');
        // Past ~90 entries a phone-width slice is thinner than its gap, past ~300 a desktop
        // one is: dense bars drop the gaps between slices (blocks keep theirs).
        var dense = total > 300 ? ' cp-rp-bar-dense' : total > 90 ? ' cp-rp-bar-dense-sm' : '';
        return '<div class="cp-rp-bar-row">' + label +
            '<div class="cp-rp-bar' + dense + '" role="group" aria-label="' + t.title + ' by status">' + blocks + '</div></div>';
    }
    // The legend: every status present in either bar, with its swatch and its counts as
    // "scrolls · regalia" (– where the type has no such status), then the artisan callout.
    function cpRpLegendHtml(c) {
        var seen = {}, entries = [];
        ['scroll', 'regalia'].forEach(function(t) {
            cpRpBarOrder(t).forEach(function(e) {
                var v = cpRpInt(e.value);
                if (!seen[v]) { seen[v] = 1; entries.push(e); }
            });
        });
        var items = entries.map(function(e) {
            var v = cpRpInt(e.value);
            // A type without this status shows "–" (Scrollery Print on regalia).
            var s = CP_TRACK_STATES.scroll.indexOf(v) >= 0, r = CP_TRACK_STATES.regalia.indexOf(v) >= 0;
            var sn = (c.scroll[v] || []).length, rn = (c.regalia[v] || []).length;
            if (!sn && !rn) return '';
            var spoken = e.label + ': ' + (s ? sn + ' scroll' + (sn === 1 ? '' : 's') : 'no scrolls') + ', ' + (r ? rn + ' regalia' : 'no regalia');
            return '<span class="cp-rp-leg-item" data-group="' + esc(e.group) + '">' +
                '<span class="cp-rp-swatch" aria-hidden="true"></span>' +
                '<span aria-hidden="true">' + esc(e.label) + ' <b>' + (s ? sn : '–') + ' · ' + (r ? rn : '–') + '</b></span>' +
                '<span class="cp-rp-sr">' + esc(spoken) + '</span></span>';
        }).join('');
        var need = c.need
            ? '<button type="button" class="cp-rp-need-btn' + (cpRpFilter === 'needs' ? ' active' : '') + '" data-rp-filter="needs"' +
                ' aria-pressed="' + (cpRpFilter === 'needs' ? 'true' : 'false') + '" onclick="cpRpToggleFilter(\'needs\')">' +
                '<i class="fas fa-user-plus" aria-hidden="true"></i><b>' + c.need + '</b> need' + (c.need === 1 ? 's' : '') + ' an artisan</button>'
            : (c.lines ? '<span class="cp-rp-need-ok"><i class="fas fa-check" aria-hidden="true"></i>Every item has an artisan or needs none</span>' : '');
        if (!items && !need) return '';
        return '<div class="cp-rp-legend">' +
            (items ? '<span class="cp-rp-leg-key" aria-hidden="true">Scrolls · Regalia</span>' + items : '') + need + '</div>';
    }
    // The bars, replacing the old summary strip.
    function cpRpBarsHtml(c) {
        return '<div class="cp-rp-bars">' +
            CP_RP_TYPES.map(function(t) { return cpRpBarHtml(t, c); }).join('') +
            cpRpLegendHtml(c) +
            (c.skipped ? '<div class="cp-rp-sum-note">' + c.skipped + ' skipped line' + (c.skipped === 1 ? ' is' : 's are') + ' not counted.</div>' : '') +
            '</div>';
    }

    // The filter buttons, then — while a bar block filters the grid — its
    // removable chip ("Regalia · In Progress ×"). The chip sits outside the buttons'
    // group: on a phone the chip takes its own row above it.
    function cpRpFiltersHtml(c) {
        var sf = cpRpStatusFilter(cpRpFilter), chip = '';
        if (sf) {
            var e = cpTrackDef(sf.type, sf.value);
            var name = (sf.type === 'regalia' ? 'Regalia' : 'Scroll') + ' · ' + e.label;
            chip = '<button type="button" class="cp-rp-fchip" data-group="' + esc(e.group) + '" onclick="cpRpSetFilter(\'all\')"' +
                ' aria-label="' + esc('Clear the filter ' + name) + '">' +
                '<span class="cp-rp-swatch" aria-hidden="true"></span>' + esc(name) +
                ' <i class="fas fa-times" aria-hidden="true"></i></button>';
        }
        return '<div class="cp-rp-filterbar">' +
            '<div class="cp-rp-filters" role="group" aria-label="Filter lines">' +
            CP_RP_FILTERS.map(function(f) {
                var on = f.key === cpRpFilter;
                return '<button type="button" class="cp-rp-filter' + (on ? ' active' : '') + '" data-rp-filter="' + f.key + '"' +
                    ' aria-pressed="' + (on ? 'true' : 'false') + '" onclick="cpRpSetFilter(\'' + f.key + '\')">' +
                    esc(f.label) + ' <span class="cp-rp-filter-n">' + cpRpFilterCount(c, f.key) + '</span></button>';
            }).join('') +
            '</div>' + chip + '</div>' + (cpRpFilter === 'undecided' ? cpRpBulkHtml() : '');
    }

    // ---- Regalia not chosen: settle many lines at once ----
    // Each button says how many lines it changes and asks once, in place. The counts are
    // this page's; the server decides again line by line and answers what it changed.
    var cpRpBulkAsk = '';    // the action being asked about
    var cpRpBulkBusy = false;
    var CP_RP_BULK = [
        { act: 'add_suggested',   label: 'Add suggested pieces',     ask: 'Add the suggested regalia to',  note: 'You can change or remove any piece afterwards.' },
        { act: 'rest_not_needed', label: 'Mark the rest not needed', ask: 'Mark regalia not needed on',    note: 'Their awards suggest no piece. You can still choose one later.' }
    ];
    function cpRpBulkLines(act) {
        return courtAwards.filter(function(a) {
            return cpRgUndecided(a) && a.Status !== 'cancelled' && a.Status !== 'given' &&
                (act === 'add_suggested') === !!((a.Suggested || {}).Pieces || []).length;
        }).length;
    }
    function cpRpLinesText(n) { return n + (n === 1 ? ' line' : ' lines'); }
    function cpRpBulkHtml() {
        var ask = CP_RP_BULK.find(function(b) { return b.act === cpRpBulkAsk; }), n = ask ? cpRpBulkLines(ask.act) : 0;
        if (ask && n) {
            return '<div class="cp-rg-ask cp-rp-bulk" role="group" aria-label="' + esc(ask.label) + '"><p><strong>' + ask.ask + ' ' + cpRpLinesText(n) + '?</strong> ' + ask.note + '</p>' +
                '<div class="cp-rg-btns"><button type="button" class="cp-btn-sm cp-btn-primary cp-rg-btn" data-rgk="bulk-go" onclick="cpRpBulk(\'' + ask.act + '\', true)"' + (cpRpBulkBusy ? ' disabled' : '') + '>' + ask.label + '</button>' +
                '<button type="button" class="cp-btn-sm cp-btn-outline cp-rg-btn" onclick="cpRpBulk(\'\')">Cancel</button></div></div>';
        }
        if (!CP_RP_BULK.some(function(b) { return cpRpBulkLines(b.act); })) return '';
        return '<div class="cp-rg-btns cp-rp-bulk">' + CP_RP_BULK.map(function(b) {
            var lines = cpRpBulkLines(b.act);
            return '<button type="button" class="cp-btn-sm cp-btn-outline cp-rg-btn" data-rgk="bulk-' + b.act + '" onclick="cpRpBulk(\'' + b.act + '\')"' + (lines ? '' : ' disabled') + '>' +
                b.label + ' <span class="cp-rp-filter-n">' + cpRpLinesText(lines) + '</span></button>';
        }).join('') + '</div>';
    }
    window.cpRpBulk = function(act, go) {
        if (cpRpBulkBusy) return;
        if (!go) {
            var was = cpRpBulkAsk;
            cpRpBulkAsk = act;
            cpRpRender();
            var to = gid('cp-rp-root').querySelector('[data-rgk="' + (act ? 'bulk-go' : 'bulk-' + was) + '"]');
            if (to) to.focus({ preventScroll: true });
            return;
        }
        cpRpBulkBusy = true;
        // After any write still queued on a line: it may settle that line itself.
        Promise.all(Object.keys(cpLineWrites).map(function(k) { return cpLineWrites[k].catch(function() {}); })).then(function() {
            var fd = new FormData();
            fd.append('CourtId', courtId);
            fd.append('Action', act);
            return post('CourtAjax/regalia_bulk', fd);
        }).then(function(d) {
            cpRpBulkBusy = false;
            cpRpBulkAsk = '';
            if (d && d.status === 0) {
                cpNotice(d.Changed ? 'Regalia settled on ' + cpRpLinesText(d.Changed) + '.' : 'Nothing was left to change.');
                cpHeartbeatPoll(true);
            } else if (!d || !d._postFailed) {
                cpAlert((d && d.error) || 'That could not be saved.');
            }
            cpRpInvalidate();
        });
    };

    // A maker cell: the maker button (click, Enter or Space opens the inline search) and,
    // when a maker is set, a small × that clears it. data-state: "set" (a persona),
    // "empty" (Assign…), "auto" (Printed by Scrollery — never editable). While a pick or
    // clear is still being saved the cell shows the value on its way, marked aria-busy.
    // `it` is the piece, for kind 'item'; a scroll has none.
    function cpRpMakerHtml(kind, a, it) {
        var caid = cpRpInt(a.CourtAwardId);
        var noun = it ? 'Maker of the ' + cpRgLower(it) : 'Scroll maker';
        var pend = cpRpMakerPending[it ? 'item:' + it.ItemId : 'scroll:' + caid];
        var id   = pend ? pend.id : cpRpInt(it ? it.MakerId : a.ScrollMakerId);
        // An item that needs an artisan stands out.
        var need = !pend && (it ? cpRgNeedsMaker(a, it) : cpNeedsArtisan(a, 'scroll'));
        var cls  = 'cp-rp-maker' + (need ? ' cp-rp-maker-need' : '') + (pend ? ' cp-rp-maker-busy' : '');
        var data = ' data-kind="' + kind + '" data-caid="' + caid + '"' + (it ? ' data-item-id="' + it.ItemId + '"' : '');
        var base = 'type="button" class="' + cls + '"' + data + (pend ? ' aria-busy="true"' : '');
        if (kind === 'scroll' && cpTrackGroup('scroll', a.ScrollStatus) === 'print') {
            // The Scrollery prints it, so there is no maker (the Order hides the field).
            return '<button ' + base + ' data-state="auto" disabled aria-label="' + noun + ': printed by Scrollery">' +
                '<span class="cp-rp-maker-text">Printed by Scrollery</span></button>';
        }
        var persona = pend ? pend.persona : ((it ? it.MakerPersona : a.ScrollMakerPersona) || '');
        if (id > 0) {
            persona = persona || 'Player #' + id;
            return '<button ' + base + ' data-state="set" data-maker-id="' + id + '" aria-label="' + esc(noun + ': ' + persona) + '">' +
                '<i class="fas fa-user-edit cp-rp-maker-icon" aria-hidden="true"></i><span class="cp-rp-maker-text">' + esc(persona) + '</span></button>' +
                (pend ? '' : '<button type="button" class="cp-rp-maker-clear"' + data +
                    ' data-tip="Clear the maker" aria-label="' + esc('Clear the ' + noun.charAt(0).toLowerCase() + noun.slice(1) + ', ' + persona) + '">' +
                    '<i class="fas fa-times" aria-hidden="true"></i></button>');
        }
        // The accessible name carries the visible text, and the gap when there is one.
        var shown = pend ? 'Clearing…' : 'Assign…';
        return '<button ' + base + ' data-state="empty" aria-label="' + esc(noun + ': unassigned — ' + shown + (need ? ', needs an artisan' : '')) + '">' +
            '<span class="cp-rp-maker-text">' + shown + '</span></button>';
    }

    // Under a piece: its sizes and whether it was sent, for a viewer who may send it.
    function cpRpItemNote(a, it) {
        var parts = [], who = cpRgWho(it);
        if (it.Piece === 'other' && !it.Label && courtStatus !== 'complete') parts.push('Not named yet');
        if (it.Readiness) parts.push(cpRgSizesText(it.Readiness));
        if (it.MakerId > 0 && it.Sent !== undefined) {
            var over = ['done', 'notneeded'].indexOf(cpTrackGroup('regalia', it.Status)) >= 0;
            if (it.Mine) parts.push(it.Sent === 'self' || it.Sent === 'open' ? 'On your work list' : 'You are making this');
            else if (it.Sent === 'open') parts.push('Sent, until ' + cpRgDate(it.SentUntil));
            else if (it.Sent === 'self') parts.push('On ' + who + "'s own work list");
            else if (!over) parts.push(it.Sent === 'expired' ? 'Access ran out ' + cpRgDate(it.SentUntil) : it.Sent === 'ended' ? 'No longer shared' : 'Not sent');
        }
        return parts.join(' · ');
    }
    // A line's regalia: one sub-row per piece, or the same choices the Order row offers.
    function cpRpRegaliaHtml(a) {
        var items = cpRgItems(a), caid = cpRpInt(a.CourtAwardId);
        if (!a.Regalia) return '<span class="cp-rp-note">' + CP_RG_OFF + '</span>';
        if (!items.length) {
            return cpRgUndecided(a)
                ? '<div class="cp-rp-undecided"><span class="cp-rp-note">Not chosen</span>' + cpRgFootHtml(a) + '</div>'
                : cpChipHtml('regalia', cpRgLineState(a), caid);
        }
        return items.map(function(it) {
            var note = cpRpItemNote(a, it);
            return '<div class="cp-rp-item" data-item-id="' + it.ItemId + '" role="group" aria-label="' + esc(it.Name) + '">' +
                '<span class="cp-rg-foot cp-rp-piece" data-caid="' + caid + '"><button type="button" class="cp-rp-goto" data-rg="goto" data-item-id="' + it.ItemId + '" data-rgk="g' + it.ItemId + '"' +
                    ' data-tip="Open on Order of Court" aria-label="' + esc(it.Name + ': open on Order of Court') + '">' + esc(it.Name) + '</button></span>' +
                cpChipHtml('regalia', cpTrackDef('regalia', it.Status), caid, it.ItemId) +
                '<span class="cp-rp-imaker">' + cpRpMakerHtml('item', a, it) + '</span>' +
                (note ? '<span class="cp-rp-note">' + esc(note) + '</span>' : '') + '</div>';
        }).join('');
    }

    // Award name + rank, as the Order row shows it.
    function cpRpAwardHtml(a) {
        return '<span class="cp-rp-award-name">' + esc(a.AwardName || '') + '</span>' + cpRankPillHtml(a);
    }

    function cpRpRowHtml(a, num) {
        var caid = cpRpInt(a.CourtAwardId);
        var needs = a.Status !== 'cancelled' && cpRpNeedsArtisan(a);
        return '<div class="cp-rp-row' + (a.Status === 'cancelled' ? ' cp-rp-skipped' : '') + (needs ? ' cp-rp-needs' : '') + '"' +
                ' role="row" data-caid="' + caid + '">' +
            '<div class="cp-rp-c cp-rp-num" role="cell">' + num + '</div>' +
            '<div class="cp-rp-c cp-rp-who" role="cell"><span class="cp-rp-persona">' + esc(a.Persona || '') + '</span>' +
                (a.ParkAbbrev ? '<span class="cp-rp-park">' + esc(a.ParkAbbrev) + '</span>' : '') + '</div>' +
            '<div class="cp-rp-c cp-rp-award" role="cell">' + cpRpAwardHtml(a) + '</div>' +
            '<div class="cp-rp-c cp-rp-scroll" role="cell">' + cpTrackChipHtml('scroll', a.ScrollStatus, caid) + '</div>' +
            '<div class="cp-rp-c cp-rp-smaker" role="cell">' + cpRpMakerHtml('scroll', a) + '</div>' +
            '<div class="cp-rp-c cp-rp-regalia" role="cell">' + cpRpRegaliaHtml(a) + '</div>' +
            '</div>';
    }

    // The selector that finds an element's counterpart after a re-render, so focus
    // survives it (a chip the officer just used, a filter or a maker cell).
    function cpRpFocusSel(el) {
        if (!el || !el.classList) return null;
        if (el.dataset && el.dataset.rgk) return '[data-rgk="' + el.dataset.rgk + '"]';
        var of = '[data-caid="' + cpRpInt(el.dataset && el.dataset.caid) + '"]' + (el.dataset && el.dataset.itemId ? '[data-item-id="' + cpRpInt(el.dataset.itemId) + '"]' : '');
        if (el.classList.contains('cp-chip')) return '.cp-chip[data-type="' + el.dataset.type + '"]' + of;
        if (el.classList.contains('cp-rp-maker')) return '.cp-rp-maker[data-kind="' + el.dataset.kind + '"]' + of;
        if (el.classList.contains('cp-rp-maker-clear')) return '.cp-rp-maker-clear[data-kind="' + el.dataset.kind + '"]' + of;
        // A filter button, a bar block or the artisan callout: the class too, since the
        // callout and the "Needs an artisan" button share a key.
        if (el.dataset && el.dataset.rpFilter) {
            var kind = el.classList.contains('cp-rp-blk') ? '.cp-rp-blk' : el.classList.contains('cp-rp-need-btn') ? '.cp-rp-need-btn' : '.cp-rp-filter';
            return kind + '[data-rp-filter="' + el.dataset.rpFilter + '"]';
        }
        if (el.classList.contains('cp-rp-fchip')) return '.cp-rp-fchip';
        return null;
    }
    // The live Resource Planning counterpart of a (possibly detached) element.
    function cpRpTwin(el) {
        var root = gid('cp-rp-root');
        var sel  = cpRpFocusSel(el);
        return (root && sel) ? root.querySelector(sel) : null;
    }
    // Where focus goes when an RP element has no twin (its line left the active filter,
    // its bar block emptied, its chip was cleared): the active filter button or status
    // chip, else the grid root. Only for an element of RP's own (closest() still works
    // inside a detached row or bar); an Order element is not ours.
    function cpRpFocusFallback(el) {
        var root = gid('cp-rp-root');
        if (!root || !el || !el.closest || !el.closest('#cp-rp-root, .cp-rp-row, .cp-rp-bars, .cp-rp-filterbar, .cp-rp-bulk') || cpRpView !== 'resources') return null;
        var f = root.querySelector('.cp-rp-filter.active, .cp-rp-fchip');
        if (f) return f;
        root.tabIndex = -1;
        return root;
    }

    function cpRpRender() {
        var root = gid('cp-rp-root');
        if (!root) return;
        // Never re-render under an open edit: the inline maker search, the add form's
        // fields, or the shared picker anchored to one of this grid's chips. Each calls
        // cpRpInvalidate() when it ends, and the render runs then.
        var held = document.activeElement;
        if (window.cpRpEditing || (/^(SELECT|INPUT)$/.test(held.tagName) && root.contains(held) && held.closest('.cp-rg-form')) || (cpTrackMenuChip && root.contains(cpTrackMenuChip))) {
            cpRpDirty = true;
            if (window.cpRpEditing) cpRpEditDeferred = true;   // the editor's close renders it
            return;
        }
        cpRpDirty = false;
        cpRpEditDeferred = false;

        var act = document.activeElement;
        var focusEl  = (act && act !== root && root.contains(act)) ? act : null;
        var focusSel = focusEl ? cpRpFocusSel(focusEl) : null;

        var html;
        var c = cpRpCounts();
        if (!courtAwards.length) {
            // The bars' "No awards yet" tracks are the whole empty state.
            html = cpRpBarsHtml(c);
        } else {
            var rows = '';
            courtAwards.forEach(function(a, i) {
                // i + 1 is the Order's "#": the model is kept in running order (notes
                // are a separate list) and cpRenumberRows counts award rows the same way.
                if (cpRpMatches(a, cpRpFilter)) rows += cpRpRowHtml(a, i + 1);
            });
            if (!rows) rows = '<div class="cp-rp-nomatch" role="row"><div role="cell">' +
                (cpRpFilter === 'undecided'
                    ? 'Regalia is settled on every line. <button type="button" class="cp-btn-sm cp-btn-outline cp-rg-btn" onclick="cpRpSetFilter(\'all\')">Show all lines</button>'
                    : 'No lines match this filter.') + '</div></div>';
            html = cpRpBarsHtml(c) + cpRpFiltersHtml(c) +
                '<div class="cp-rp-grid" role="table" aria-label="Resource planning">' +
                    '<div class="cp-rp-head" role="row">' +
                        '<div class="cp-rp-c cp-rp-num" role="columnheader">#</div>' +
                        '<div class="cp-rp-c cp-rp-who" role="columnheader">Recipient</div>' +
                        '<div class="cp-rp-c cp-rp-award" role="columnheader">Award</div>' +
                        '<div class="cp-rp-c cp-rp-scroll" role="columnheader">Scroll</div>' +
                        '<div class="cp-rp-c cp-rp-smaker" role="columnheader">Scroll Maker</div>' +
                        '<div class="cp-rp-c cp-rp-regalia" role="columnheader">Regalia</div>' +
                    '</div>' + rows +
                '</div>';
        }
        root.innerHTML = html;
        if (focusEl) {
            // The same control again, or — when its line just left the active filter
            // (e.g. an In Progress scroll set to Complete under "Scroll · In Progress") — the filter.
            var again = (focusSel && root.querySelector(focusSel)) || cpRpFocusFallback(focusEl);
            if (again) again.focus({ preventScroll: true });
        }
    }
    window.cpRpRender = cpRpRender;

    // The one hook every model writer calls. Coalesces to one render per frame while
    // the tab is visible; while hidden it only marks the grid dirty for the next show.
    function cpRpInvalidate() {
        cpRpDirty = true;
        if (cpRpView !== 'resources' || cpRpFrame) return;
        var raf = window.requestAnimationFrame || function(fn) { return setTimeout(fn, 16); };
        cpRpFrame = raf(function() {
            cpRpFrame = 0;
            if (cpRpView !== 'resources' || !cpRpDirty) return;
            // Never re-render under a held button, whatever asked for the render (a write
            // settling, a heartbeat, the editor closing): it would replace the node under
            // the pointer and the click would never land. cpRpPointerUp renders it after.
            if (cpRpPointerHeld) { cpRpRenderAfterPointer = true; return; }
            cpRpRender();
        });
    }
    window.cpRpInvalidate = cpRpInvalidate;

    // The heartbeat holds every reconcile while an Order line's expand panel is open
    // (cpAnyModalOpen). From Resource Planning that panel is out of sight, so say why
    // a peer's changes are not arriving. Re-checked on every tick, view switch and
    // expand toggle. (A modal opened from this tab covers the page and speaks for itself.)
    function cpRpSyncPausedNote() {
        var el = gid('cp-rp-paused');
        if (!el) return;
        var paused = !!cpHeartbeatOn && cpRpView === 'resources' && !!document.querySelector('.cp-award-row-expand.open');
        if (el.hidden === paused) el.hidden = !paused;
    }

    window.cpRpSetFilter = function(key) {
        cpRpFilter = cpRpValidFilter(key) ? key : 'all';
        cpRpRender();
    };
    // A bar block or the artisan callout: applies its filter, or clears it when it is
    // already the active one.
    window.cpRpToggleFilter = function(key) {
        window.cpRpSetFilter(cpRpFilter === key ? 'all' : key);
    };

    // ---- Resource Planning: inline maker assignment ----
    function cpRpFind(caid) {
        return courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); }) || null;
    }

    // A saved scroll maker reaches the model AND the Order's expand inputs, so a later
    // Order Save posts this maker rather than the one its hidden input still held.
    function cpRpApplyMaker(caid, id, persona) {
        var a = cpRpFind(caid);
        if (a) { a.ScrollMakerId = id || null; a.ScrollMakerPersona = id ? persona : ''; }
        var t = gid('cp-scroll-maker-text-' + caid); if (t) t.value = id ? persona : '';
        var h = gid('cp-scroll-maker-id-' + caid);   if (h) h.value = id || 0;
    }

    // The one writer for a maker from Resource Planning, queued on the line. A piece of
    // regalia saves as it does on the Order (cpRgSetItem). For a scroll, update_award is
    // partial: only the maker's column and the RowVersion are posted. The maker rules
    // (Pending -> Assigned on assign, Assigned -> Pending on clear) run server-side in
    // the same request; cpApplyMakerTracking applies what they moved.
    window.cpRpSetMaker = function(caid, itemId, mundaneId, persona) {
        caid = cpRpInt(caid);
        var id = cpRpInt(mundaneId);
        persona = id > 0 ? String(persona || '') : '';
        if (!caid || !cpRpFind(caid)) return Promise.resolve();
        var key  = itemId ? 'item:' + itemId : 'scroll:' + caid;
        var mine = { id: id, persona: persona };
        cpRpMakerPending[key] = mine;
        cpRpInvalidate();

        var run = itemId ? cpRgSetItem(caid, itemId, { MakerId: id }) : cpQueueLine(caid, function() {
            var a = cpRpFind(caid);
            if (!a) return;   // the line left the court while this waited its turn
            // A peer (or this officer's queued chip write) may have moved the scroll to
            // Scrollery Print meanwhile: it has no maker, so nothing is posted.
            // A clear needs nothing more: the line already has no maker.
            if (cpTrackGroup('scroll', a.ScrollStatus) === 'print') {
                if (id > 0) cpAlert('This scroll is now set to Scrollery Print, so it has no scroll maker.');
                return;
            }
            var fd = new FormData();
            fd.append('CourtAwardId', caid);
            fd.append('ScrollMakerId', id);
            var sentRv = cpGetRowVersion(caid);
            fd.append('RowVersion', sentRv);
            return post('CourtAjax/update_award', fd).then(function(d) {
                if (d && d.status === 0) {
                    // update_award returns no token unless the maker rule moved a status;
                    // the guarded write won, so the server row is sent+1 (cpSaveAward's convention). A heartbeat that already
                    // brought a newer token in the meantime is kept, never wound back.
                    var newRv = sentRv + 1;
                    cpSetRowVersion(caid, Math.max(cpGetRowVersion(caid), newRv));
                    cpPendingRunAdvance(caid, sentRv, newRv);
                    cpRpApplyMaker(caid, id, persona);
                    cpApplyMakerTracking(caid, newRv, d);
                    return;
                }
                if (d && d.status === 9) { cpStale(caid); return; }
                if (!d || !d._postFailed) cpAlert((d && d.error) || 'Could not save the scroll maker.');
            });
        });
        var settle = function() {
            if (cpRpMakerPending[key] === mine) delete cpRpMakerPending[key];
            cpRpInvalidate();
        };
        run.then(settle, settle);
        return run;
    };

    // Swap a maker button for a search input. One editor at a time; while it is open
    // the grid does not re-render (cpRpEditing), so a heartbeat cannot destroy it.
    var cpRpEditor = null;
    function cpRpOpenMakerEdit(btn) {
        if (!btn || btn.disabled || btn.getAttribute('aria-busy') === 'true') return;
        if (cpRpEditor) cpRpEditor.close(false);
        var caid = cpRpInt(btn.dataset.caid);
        var itemId = cpRpInt(btn.dataset.itemId);
        var a    = cpRpFind(caid);
        var it   = itemId ? cpRgItem(a, itemId) : null;
        var cell = btn.parentNode;
        if (!a || !cell || (itemId && !it)) return;
        var noun   = it ? 'Maker of the ' + cpRgLower(it) : 'Scroll maker';
        var sfx    = it ? 'item-' + itemId : 'scroll-' + caid;
        var dropId = 'cp-rp-mk-drop-' + sfx, hidId = 'cp-rp-mk-id-' + sfx;
        var cur    = btn.dataset.state === 'set' ? (it ? it.MakerPersona : a.ScrollMakerPersona) || '' : '';

        cell.innerHTML =
            '<span class="cp-rp-maker-edit">' +
                '<input type="text" class="cp-rp-maker-input" id="cp-rp-mk-text-' + sfx + '" value="' + esc(cur) + '"' +
                    ' placeholder="Search by persona…" autocomplete="off" aria-autocomplete="list" aria-controls="' + dropId + '"' +
                    ' aria-label="' + esc(noun + ' — search by persona. Escape cancels.') + '">' +
                '<input type="hidden" id="' + hidId + '" value="">' +
                '<div class="cp-ac-dropdown" id="' + dropId + '" role="listbox"></div>' +
            '</span>';
        var input = cell.querySelector('.cp-rp-maker-input');
        var drop  = gid(dropId);
        // A skipped row is dimmed; the open search (and its results list) is not.
        var rowEl = cell.closest('.cp-rp-row');
        if (rowEl) rowEl.classList.add('cp-rp-editing');
        window.cpRpEditing = true;

        var ed = {};
        ed.close = function(refocus) {
            if (cpRpEditor !== ed) return;
            cpRpEditor = null;
            if (window.cpAcOpenDrop === drop && typeof window.cpAcUnbind === 'function') window.cpAcUnbind();
            // A search still debouncing or in flight resolves against this detached list;
            // the shared module skips a list that has left the document.
            drop.removeAttribute('id');
            if (rowEl) rowEl.classList.remove('cp-rp-editing');
            if (cell.isConnected) {
                var row = cpRpFind(caid);
                var now = row && itemId ? cpRgItem(row, itemId) : null;
                if (row && (now || !itemId)) cell.innerHTML = cpRpMakerHtml(itemId ? 'item' : 'scroll', row, now);
                var again = cell.querySelector('.cp-rp-maker');
                if (refocus && again) again.focus({ preventScroll: true });
            }
            window.cpRpEditing = false;
            // Render only what the open search held back. A blur from a click elsewhere
            // closes this while the button is still down; cpRpInvalidate waits for the
            // pointer to come up, so that click still lands.
            if (cpRpEditDeferred) {
                cpRpEditDeferred = false;
                cpRpInvalidate();
            }
        };
        cpRpEditor = ed;

        // Picking from the list must not blur the input first (that would cancel).
        drop.addEventListener('mousedown', function(e) { e.preventDefault(); });
        input.addEventListener('input', function() {
            cpAcSearch(input, dropId, hidId, function(p) {
                var pid = cpRpInt(p && p.MundaneId);
                if (cpRpEditor !== ed || !pid) return;
                var a2 = cpRpFind(caid);
                var was = cpRpInt(itemId ? (cpRgItem(a2, itemId) || {}).MakerId : (a2 || {}).ScrollMakerId);
                if (pid !== was) window.cpRpSetMaker(caid, itemId, pid, p.Persona || '');
                ed.close(true);
            }, !!itemId);
        });
        input.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); ed.close(true); }
        });
        input.addEventListener('blur', function() {
            // Deferred a tick: focus may be moving into the results list.
            setTimeout(function() {
                if (cpRpEditor !== ed) return;
                if (document.activeElement === input || (drop && drop.contains(document.activeElement))) return;
                ed.close(false);
            }, 0);
        });
        input.focus({ preventScroll: true });
        if (cur) input.select();
    }

    // Is the primary button down right now? (see cpRpInvalidate) Only the primary
    // button produces the click a render could swallow; a secondary press can lose its
    // pointerup to the context menu, which would hold every render back.
    var cpRpPointerHeld = false, cpRpRenderAfterPointer = false;
    document.addEventListener('pointerdown', function(e) { if (e.button === 0) cpRpPointerHeld = true; }, true);
    function cpRpPointerUp() {
        cpRpPointerHeld = false;
        // The Order's regalia lists wait for the pointer too (cpRgDraw).
        Object.keys(cpRgOwed).forEach(function(caid) {
            var own = cpRgOwed[caid];
            delete cpRgOwed[caid];
            setTimeout(function() { cpRgDraw(caid, own); }, 0);
        });
        if (!cpRpRenderAfterPointer) return;
        cpRpRenderAfterPointer = false;
        setTimeout(cpRpInvalidate, 0);   // after the click this pointerup produces
    }
    document.addEventListener('pointerup', cpRpPointerUp, true);
    document.addEventListener('pointercancel', cpRpPointerUp, true);
    // A press that ends outside the page (a native drag, a switch of window) may never
    // send its pointerup here; the deferred render must not wait on it forever.
    document.addEventListener('dragend', cpRpPointerUp, true);
    window.addEventListener('blur', cpRpPointerUp);

    var cpRpRootEl = gid('cp-rp-root');
    if (cpRpRootEl) cpRpRootEl.addEventListener('click', function(e) {
        var clr = e.target.closest('button.cp-rp-maker-clear');
        if (clr && cpRpRootEl.contains(clr)) {
            // Focus the maker button first: the × is gone once the clear renders.
            var mk = clr.parentNode && clr.parentNode.querySelector('.cp-rp-maker');
            if (mk) mk.focus({ preventScroll: true });
            window.cpRpSetMaker(clr.dataset.caid, cpRpInt(clr.dataset.itemId), 0, '');
            return;
        }
        var btn = e.target.closest('button.cp-rp-maker');
        if (btn && cpRpRootEl.contains(btn)) cpRpOpenMakerEdit(btn);
    });
    // A render the add form's fields held back.
    if (cpRpRootEl) cpRpRootEl.addEventListener('focusout', function(e) {
        if (cpRpDirty && e.target.closest('.cp-rg-form')) cpRpInvalidate();
    });

    // ---- View tabs: Order of Court | Resource Planning ----
    // The URL keeps the view (?view=resources) so a reload or shared link returns to it.
    // Built by hand rather than with URLSearchParams, which would re-encode the Route
    // value (Court/detail/21 -> Court%2Fdetail%2F21).
    function cpViewUrl(view) {
        var q = location.search.replace(/^\?/, '').split('&').filter(function(p) {
            return p !== '' && p.split('=')[0] !== 'view';
        });
        if (view === 'resources') q.push('view=resources');
        return location.pathname + (q.length ? '?' + q.join('&') : '') + location.hash;
    }

    window.cpSetView = function(view, focusTab) {
        view = view === 'resources' ? 'resources' : 'order';
        cpRpView = view;
        var main = gid('cp-main-content');
        if (main) main.dataset.cpView = view;   // CSS hides the Order's header actions on RP
        document.querySelectorAll('#cp-view-tabs .cp-view-tab').forEach(function(t) {
            var on = t.dataset.view === view;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            if (on && focusTab) t.focus();
        });
        var po = gid('cp-panel-order'), pr = gid('cp-panel-resources');
        if (po) po.hidden = view !== 'order';
        if (pr) pr.hidden = view !== 'resources';
        try { history.replaceState(history.state, '', cpViewUrl(view)); } catch (e) {}
        if (view === 'resources' && cpRpDirty) cpRpRender();
        cpRpSyncPausedNote();
    };

    (function cpInitViewTabs() {
        var tabs = gid('cp-view-tabs');
        if (!tabs) return;
        tabs.addEventListener('click', function(e) {
            var t = e.target.closest('.cp-view-tab');
            if (t) window.cpSetView(t.dataset.view);
        });
        // Arrow keys move between the tabs (and select, since a panel switch is instant).
        tabs.addEventListener('keydown', function(e) {
            var all = Array.prototype.slice.call(tabs.querySelectorAll('.cp-view-tab'));
            var i = all.indexOf(document.activeElement);
            if (i < 0) return;
            var n = -1;
            if (e.key === 'ArrowRight') n = (i + 1) % all.length;
            else if (e.key === 'ArrowLeft') n = (i - 1 + all.length) % all.length;
            else if (e.key === 'Home') n = 0;
            else if (e.key === 'End') n = all.length - 1;
            if (n < 0) return;
            e.preventDefault();
            window.cpSetView(all[n].dataset.view, true);
        });
    })();

    // ---- Live heartbeat (spec §6.4) ----
    // Is anything open that a reconcile would disturb? `butRows`: an open award row aside.
    function cpAnyModalOpen(butRows) {
        var ids = ['cp-rec-modal', 'cp-adhoc-modal', 'cp-artisan-modal', 'cp-cn-modal', 'cp-courtmeta-modal', 'cp-grantor-modal', 'cp-grant-modal', 'cp-publish-modal', 'cp-complete-modal'];
        for (var i = 0; i < ids.length; i++) {
            var e = gid(ids[i]);
            if (e && e.style.display && e.style.display !== 'none') return true;
        }
        var so = gid('cp-script-overlay');
        if (so && !so.hidden) return true;
        if (!butRows && document.querySelector('.cp-award-row-expand.open')) return true;
        if (cpTrackMenuChip) return true;   // the scroll/regalia picker is open
        if (cpDrag) return true;            // a drag-reorder is moving a row
        if (document.querySelector('.ork-dialog-overlay')) return true;   // a confirm (remove note/award/artisan)
        return false;
    }
    function cpUpdateModeBadge(mode) {
        var b = gid('cp-mode-badge');
        if (!b) return;
        if (mode === 'plan') { b.className = 'cp-mode-badge cp-mode-plan'; b.innerHTML = '<i class="fas fa-clipboard-list"></i> Plan'; }
        else                 { b.className = 'cp-mode-badge cp-mode-run';  b.innerHTML = '<i class="fas fa-bullhorn"></i> Run at Court'; }
    }
    // Reorder DOM rows to match the server sort (full-payload PascalCase fields).
    // Awards and notes are merged on their shared sort_order, an award ahead of a
    // note on a tie — the same rule the PHP render uses.
    function cpApplyServerOrderFull(full, notes) {
        var list = gid('cp-award-list');
        if (!list) return;
        var lines = full.map(function(sa) {
            return { key: sa.CourtAwardId, sort: sa.SortOrder, kind: 0, id: sa.CourtAwardId };
        }).concat((notes || []).map(function(sn) {
            return { key: 'n' + sn.CourtNoteId, sort: sn.SortOrder, kind: 1, id: sn.CourtNoteId };
        }));
        lines.sort(function(a, b) { return (a.sort - b.sort) || (a.kind - b.kind) || (a.id - b.id); });
        lines.forEach(function(l) {
            var row = cpLineRow(l.key);
            if (row) list.appendChild(row);
        });
        // The sheet builders number by array index, so the model has to follow the
        // canonical order too — otherwise an officer who did not perform the reorder
        // sees the new DOM order on screen but prints the stale one.
        cpSyncAwardOrder(lines.map(function(l) { return l.key; }));
        cpRenumberRows();
    }

    // Push a server row's editable fields into the DOM. Safe because the heartbeat is
    // paused whenever a row is expanded (cpAnyModalOpen checks .cp-award-row-expand.open),
    // so we never overwrite an in-progress edit.
    function cpApplyRowFields(caid, sa) {
        var row = gid('cp-aw-' + caid);
        if (!row) return;
        // Internal notes textarea + header note button.
        var notesEl = gid('cp-notes-' + caid);
        if (notesEl && notesEl.value !== (sa.Notes || '')) notesEl.value = sa.Notes || '';
        var nameEl = row.querySelector('.cp-award-name');
        if (nameEl) {
            var noteBtn = nameEl.querySelector('.cp-note-btn');
            if (sa.Notes) {
                if (!noteBtn) {
                    var nb = document.createElement('button');
                    nb.className = 'cp-note-btn';
                    nb.dataset.tip = 'View note';
                    nb.dataset.note = sa.Notes;
                    nb.innerHTML = '<i class="fas fa-comment-alt"></i>';
                    nb.addEventListener('click', function(e) { e.stopPropagation(); cpShowNote(this); });
                    nameEl.appendChild(nb);
                } else { noteBtn.dataset.note = sa.Notes; }
            } else if (noteBtn) { noteBtn.remove(); }
        }
        // Public comment textarea.
        var pcEl = gid('cp-pubcomment-' + caid);
        if (pcEl && pcEl.value !== (sa.PublicComment || '')) pcEl.value = sa.PublicComment || '';
        // Pass-to-local: park-court checkbox + header flag.
        var ptlEl = gid('cp-ptl-' + caid);
        if (ptlEl) ptlEl.checked = !!sa.PassToLocal;
        // The cleared-citation marker MUST track the server, not just this tab. Without
        // it a peer's clear is invisible here, and this tab's next save of any unrelated
        // field posts PublicCommentCleared=0 under a matching RowVersion — wiping their
        // clear and republishing the confidential recommendation reason at Finalize.
        var pcWrapSync = row.querySelector('[data-rec-cleared]');
        // The rec's Monarchy Only state is read live, so the field follows it both ways:
        // hidden after this row rendered -> Monarchy Only form (no (Start from Rec) or
        // ghost text left on screen); unhidden -> the ordinary inherit form again. A
        // Monarchy Only row also rebuilds when its officer-only reference text changes
        // (e.g. a pass-down made the reason visible to this officer).
        if (pcWrapSync) {
            var wasMonarchy = pcWrapSync.dataset.recMonarchy === '1';
            var moReasonEl  = wasMonarchy ? pcWrapSync.querySelector('.cp-pc-monarchy-reason') : null;
            var reasonMoved = wasMonarchy && sa.RecMonarchyOnly && moReasonEl
                && moReasonEl.textContent !== cpMonarchyReasonText(sa.RecReason || '');
            if (wasMonarchy !== !!sa.RecMonarchyOnly || reasonMoved) {
                var pcLabel = pcWrapSync.previousElementSibling;
                var holder = document.createElement('div');
                holder.innerHTML = cpPubCommentFieldHtml(caid, sa.RecReason, pcEl ? pcEl.value : (sa.PublicComment || ''), !!sa.PublicCommentCleared, !!sa.RecMonarchyOnly);
                while (holder.firstChild) pcWrapSync.parentNode.insertBefore(holder.firstChild, pcWrapSync);
                if (pcLabel && pcLabel.classList.contains('cp-pc-label-row')) pcLabel.remove();
                pcWrapSync.remove();
                pcWrapSync = gid('cp-pcwrap-' + caid);
            }
        }
        if (pcWrapSync) pcWrapSync.dataset.recCleared = sa.PublicCommentCleared ? '1' : '0';
        var flagsEl = row.querySelector('.cp-award-flags');
        if (flagsEl) {
            var localFlag = flagsEl.querySelector('.cp-flag-local');
            if (sa.PassToLocal && !localFlag) {
                var span = document.createElement('span');
                span.className = 'cp-flag-local';
                span.dataset.tip = 'Pass to Local — this award will be handed down to the recipient\'s home park to grant at their court.';
                span.innerHTML = '<i class="fas fa-arrow-down"></i>';
                flagsEl.insertBefore(span, flagsEl.firstChild);
            } else if (!sa.PassToLocal && localFlag) { localFlag.remove(); }
        }
        // Scroll maker (visible label + hidden id).
        var smText = gid('cp-scroll-maker-text-' + caid);
        var smId   = gid('cp-scroll-maker-id-' + caid);
        if (smText) smText.value = sa.ScrollMakerPersona || '';
        if (smId)   smId.value   = sa.ScrollMakerId || 0;
        // Scroll status chip, and the Scroll Maker field that follows it (hidden at
        // Scrollery Print). Regalia is cpRgTake()'s.
        var sc = row.querySelector('.cp-chip[data-type="scroll"]');
        if (sc) cpPaintChip(sc, 'scroll', cpTrackDef('scroll', sa.ScrollStatus));
        cpSyncScrollMakerField(caid, sa.ScrollStatus);
        cpRpInvalidate();
    }

    // ---- Grantor: who gives the award ----
    // Two levels. The court has one (cpGiverOptions.default: its Monarch until an officer
    // chooses someone else) and an award may name its own; cpLineGrantor() settles it.
    // Everything that names a giver reads that: the pills, the Grant window's default,
    // Mark all Given, and every printed sheet.
    function cpGrantorPill(g, editCall, own, what) {
        var tip  = what + ': ' + cpGrantorLabel(g) + (own ? ' (this award only)' : '') + (editCall ? '. Click to change.' : '');
        var tag  = editCall ? 'button' : 'span';
        return '<' + tag + (editCall ? ' type="button" onclick="event.stopPropagation();' + editCall + '"' : '') +
            ' class="cp-grantor-pill' + (own ? ' cp-grantor-own' : '') + '" data-tip="' + esc(tip) + '" aria-label="' + esc(tip) + '">' +
            cpGrantorPillHtml(g) + '</' + tag + '>';
    }
    // Unchanged markup is left alone. A repainted pill keeps the focus its old button had,
    // or was about to be handed back by the closing dialog.
    function cpSwapGrantorPill(el, html) {
        if (el._cpHtml === html) return;
        var focused = el.contains(document.activeElement), owed = cpFocusReturn && el.contains(cpFocusReturn);
        el.innerHTML = el._cpHtml = html;
        var btn = el.querySelector('button');
        if (btn && owed) cpFocusReturn = btn;
        if (btn && focused) btn.focus();
    }
    function cpPaintGrantor(caid) {
        var row  = gid('cp-aw-' + caid);
        var slot = row && row.querySelector('.cp-grantor-slot');
        var a    = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
        if (!slot || !a) return;
        // Once granted, the pill is a record of who gave it; Undo makes it a plan again.
        var open = courtStatus !== 'complete' && (a.Status === 'planned' || a.Status === 'announced');
        var html = cpGrantorPill(cpLineGrantor(a, cpGiverOptions),
            open ? 'cpOpenGrantorModal(' + (parseInt(caid, 10) || 0) + ')' : '',
            (parseInt(a.GrantorMundaneId, 10) || 0) > 0 && !(parseInt(a.GivenByMundaneId, 10) > 0), 'Grantor');
        cpSwapGrantorPill(slot, html);
    }
    function cpPaintCourtGrantor() {
        var el = gid('cp-court-grantor');
        var g  = cpGiverOptions && cpGiverOptions.default;
        if (!el) return;
        var html = cpGrantorPill(g, courtStatus !== 'complete' ? 'cpOpenGrantorModal(0)' : '', false, 'Grantor for this court') +
            (g && g.scope !== 'other' ? ' ' + esc(g.persona) : '');
        cpSwapGrantorPill(el, html);
    }
    function cpPaintGrantors() {
        cpPaintCourtGrantor();
        courtAwards.forEach(function(a) { cpPaintGrantor(a.CourtAwardId); });
    }
    function cpSetGiverOptions(o) {
        if (o) { cpGiverOptions = window.cpGiverOptions = o; }
        cpPaintGrantors();
    }

    // The choice as the server reads it (Court::resolveGrantor). '' = the default.
    function cpGrantorSpec(g) {
        return g.scope === 'other' ? 'other:' + g.mundane_id : g.scope + ':' + g.mundane_id + ':' + g.title;
    }
    var cpGrantorCaid = 0, cpGrantorPicked = null, cpGrantorWas = '';
    function cpPickGrantor(spec, g) {
        cpGrantorPicked = spec === null ? null : { spec: spec, giver: g };
        document.querySelectorAll('#cp-grantor-groups .cp-giver-pill').forEach(function(b) {
            var on = b.dataset.spec === spec;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        gid('cp-grantor-error').style.display = 'none';
    }
    window.cpOpenGrantorModal = function(caid) {
        var a   = caid ? courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); }) : null;
        if (caid && !a) return;
        var o   = cpGiverOptions || {};
        // The choice standing now: the award's own grantor, or the court's designated one.
        var cur = a ? ((parseInt(a.GrantorMundaneId, 10) || 0) > 0
                        ? cpGrantorEntry(a.GrantorMundaneId, a.GrantorPersona, a.GrantorScope, a.GrantorTitle) : null)
                    : (o.designated ? o.default : null);
        cpGrantorCaid = caid;
        cpGrantorWas  = cur ? cpGrantorSpec(cur) : '';

        gid('cp-grantor-title-text').textContent = a ? 'Grantor for This Award' : 'Grantor for This Court';
        gid('cp-grantor-for').textContent = a
            ? a.Persona + ' \u2014 ' + a.AwardName
            : 'Gives every award at this court, except awards with a grantor of their own.';

        var wrap = gid('cp-grantor-groups');
        wrap.innerHTML = '';
        function group(label, list) {
            if (!list.length) return;
            var box = document.createElement('div');
            box.className = 'cp-grantor-group';
            box.innerHTML = '<div class="cp-grantor-label">' + esc(label) + '</div><div class="cp-giver-pills"></div>';
            list.forEach(function(it) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cp-giver-pill';
                btn.dataset.spec = it.spec;
                btn.innerHTML = it.giver
                    ? esc(it.giver.persona) + ' <span class="cp-giver-role">' + cpGrantorSeatHtml(it.giver) + '</span>'
                    : 'Monarch (vacant)';
                btn.onclick = function() {
                    gid('cp-grantor-text').value = '';
                    gid('cp-grantor-id').value = '';
                    cpHideAcDropdowns();
                    cpPickGrantor(it.spec, it.giver);
                };
                box.lastChild.appendChild(btn);
            });
            wrap.appendChild(box);
        }
        var fallback = a ? (o.default || null) : (o.monarch || null);
        function seats(scope) {
            return (o.officers || []).filter(function(g) {
                // On the court's own list its Monarch is already the Default pill.
                return g.scope === scope && (a || !o.monarch || cpGrantorSpec(g) !== cpGrantorSpec(o.monarch));
            }).map(function(g) { return { spec: cpGrantorSpec(g), giver: g }; });
        }
        group(a ? 'Same as the court' : 'Default', [{ spec: '', giver: fallback }]);
        var order = (o.officers || []).length && o.officers[0].scope === 'park' ? ['park', 'kingdom'] : ['kingdom', 'park'];
        order.forEach(function(scope) { group(scope === 'park' ? 'Park officers' : 'Kingdom officers', seats(scope)); });
        // Chosen from a seat that has since changed hands: still the grantor, so show it.
        if (cur && cur.scope !== 'other' && !wrap.querySelector('[data-spec="' + CSS.escape(cpGrantorWas) + '"]')) {
            group('Chosen earlier', [{ spec: cpGrantorWas, giver: cur }]);
        }

        gid('cp-grantor-text').value = cur && cur.scope === 'other' ? cur.persona : '';
        gid('cp-grantor-id').value   = cur && cur.scope === 'other' ? cur.mundane_id : '';
        cpPickGrantor(cpGrantorWas, cur);
        gid('cp-grantor-modal').style.display = 'flex';
        cpSyncScrollLock();
        setTimeout(function() {
            var on = wrap.querySelector('.cp-giver-pill.active') || gid('cp-grantor-text');
            if (on) on.focus();
        }, 40);
    };
    window.cpGrantorSearchInput = function(input) {
        cpPickGrantor(null);
        cpAcSearch(input, 'cp-grantor-ac', 'cp-grantor-id', function(p) {
            var g = cpGrantorEntry(p.MundaneId, p.Persona, 'other', '');
            cpPickGrantor(cpGrantorSpec(g), g);
        }, courtMeta.heldBeforeToday);
    };
    window.cpCloseGrantorModal = function() {
        gid('cp-grantor-modal').style.display = 'none';
        cpHideAcDropdowns();
        cpSyncScrollLock();
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    };
    window.cpSubmitGrantor = function() {
        var err = gid('cp-grantor-error'), btn = gid('cp-grantor-save');
        var picked = cpGrantorPicked, caid = cpGrantorCaid;
        function fail(msg) { err.textContent = msg; err.style.display = 'block'; }
        if (!picked) { fail('Choose an officer, or pick a player from the search results.'); return; }
        if (picked.spec === cpGrantorWas) { cpCloseGrantorModal(); return; }
        btn.disabled = true;
        var fd = new FormData();
        fd.append('Grantor', picked.spec);

        if (!caid) {
            fd.append('CourtId', courtId);
            post('CourtAjax/update_court', fd).then(function(d) {
                btn.disabled = false;
                if (d.status === 0) { cpSetGiverOptions(d.giver_options); cpCloseGrantorModal(); return; }
                fail(d.error || 'Could not change the grantor.');
            });
            return;
        }
        // Behind any write already queued on this line, which moves its RowVersion.
        cpQueueLine(caid, function() {
            var sentRv = cpGetRowVersion(caid);
            fd.append('CourtAwardId', caid);
            fd.append('RowVersion', sentRv);
            return post('CourtAjax/update_award', fd).then(function(d) {
                btn.disabled = false;
                if (d && d.status === 9) { cpCloseGrantorModal(); cpStale(caid); return; }
                if (!d || d.status !== 0) { fail((d && d.error) || 'Could not change the grantor.'); return; }
                var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
                var g = picked.spec === '' ? null : picked.giver;
                if (a) {
                    a.GrantorMundaneId = g ? g.mundane_id : 0;
                    a.GrantorPersona   = g ? g.persona : '';
                    a.GrantorScope     = g ? g.scope : '';
                    a.GrantorTitle     = g && g.scope !== 'other' ? g.title : '';
                }
                cpBumpRowVersion(caid);
                cpPendingRunAdvance(caid, sentRv, sentRv + 1);
                cpPaintGrantor(caid);
                cpCloseGrantorModal();
            });
        });
    };
    cpPaintGrantors();
    courtAwards.forEach(function(a) { cpRgPaint(a.CourtAwardId); });
    cpRefreshStatusBar();

    // Full-field reconcile (S5): drive the row set from awards_full — status, giver,
    // sort_order, row_version AND notes/public_comment/pass_to_local/makers — plus add
    // rows another officer created and remove rows that disappeared.
    function cpReconcileState(d) {
        var full = d.awards_full;
        if (!Array.isArray(full)) { cpReconcileLight(d); return; }
        // given_by lives only on the light payload; map it for the model.
        var givenByMap = {};
        (d.awards || []).forEach(function(la) { givenByMap[String(la.court_award_id)] = la.given_by_mundane_id; });

        var serverIds = {};
        var staged = 0;
        full.forEach(function(sa) {
            var caid = sa.CourtAwardId;
            serverIds[String(caid)] = true;
            if (sa.Status === 'staged') staged++;
            var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
            if (!a) {
                // Row added by another officer — insert it (cpAppendAwardRow registers it in the model).
                cpAppendAwardRow(sa);
                a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
            }
            if (a && a.Status !== sa.Status) cpSetRowStatus(caid, sa.Status);
            cpSetRowVersion(caid, sa.RowVersion);
            cpApplyRowFields(caid, sa);
            if (a) {
                a.Status = sa.Status;
                a.SortOrder = sa.SortOrder;
                a.Notes = sa.Notes || '';
                a.PublicComment = sa.PublicComment || '';
                a.PublicCommentCleared = !!sa.PublicCommentCleared;
                a.RecMonarchyOnly = !!sa.RecMonarchyOnly;
                a.RecReason = sa.RecReason || '';
                a.PassToLocal = sa.PassToLocal;
                a.ScrollMakerId = sa.ScrollMakerId || null;
                a.ScrollMakerPersona = sa.ScrollMakerPersona || '';
                a.ScrollStatus = sa.ScrollStatus;
                a.Suggested = sa.Suggested;
                cpRgTake(caid, sa.Regalia, false);
                a.ScrolleryPrintable = !!sa.ScrolleryPrintable;
                // awards_full carries each line's artisans; Resource Planning reads them
                // from the model, so a peer's add or remove shows up on the next poll.
                if (Array.isArray(sa.Artisans)) { a.Artisans = sa.Artisans; cpSyncArtisanList(caid, sa.Artisans); }
                if (givenByMap[String(caid)] !== undefined) a.GivenByMundaneId = givenByMap[String(caid)];
                a.GivenByPersona   = sa.GivenByPersona || '';
                a.GrantorMundaneId = sa.GrantorMundaneId || 0;
                a.GrantorPersona   = sa.GrantorPersona || '';
                a.GrantorScope     = sa.GrantorScope || '';
                a.GrantorTitle     = sa.GrantorTitle || '';
            }
        });
        // Remove rows that disappeared (removed / passed-to-local by another officer).
        for (var i = courtAwards.length - 1; i >= 0; i--) {
            var id = courtAwards[i].CourtAwardId;
            if (!serverIds[String(id)]) {
                var gone = gid('cp-aw-' + id);
                if (gone) gone.remove();
                courtAwards.splice(i, 1);
            }
        }
        // Notes another officer added, edited or removed — before the order is
        // applied, so a new note row exists to be placed.
        var notesFull = Array.isArray(d.notes_full) ? d.notes_full : courtNotes.slice();
        cpCnReconcile(notesFull);
        cpApplyServerOrderFull(full, notesFull);
        cpSetGiverOptions(d.giver_options);
        cpSyncEmptyState();
        if (d.mode && d.mode !== cpMode) { cpMode = window.cpMode = d.mode; cpUpdateModeBadge(d.mode); }
        cpUpdateStagedIndicator(staged);
        // Keep the header/toolbar/status-bar counts honest after add/remove.
        var n = courtAwards.length;
        var cnt = gid('cp-award-count');            if (cnt) cnt.textContent = '(' + n + ')';
        var tcnt = gid('cp-list-toolbar-count');    if (tcnt) tcnt.textContent = n + ' award' + (n !== 1 ? 's' : '');
        var sbt = gid('cp-sb-total');               if (sbt) sbt.textContent = n + ' award' + (n !== 1 ? 's' : '');
        cpRefreshStatusBar();
        cpRefreshProgress();
        cpRpInvalidate();
    }

    // While a row is open for editing the reconcile waits, except for regalia: a peer's
    // pieces are drawn at once, around whatever is being edited (cpRgDraw). The row's
    // RowVersion follows only when nothing but regalia moved, so a peer's change to the
    // row's own fields still stops a save made over it.
    function cpReconcileRegalia(full) {
        full.forEach(function(sa) {
            var caid = sa.CourtAwardId, a = cpRpFind(caid);
            if (!a) return;
            if (sa.Regalia && JSON.stringify(sa.Regalia) !== JSON.stringify(a.Regalia)) cpRgTake(caid, sa.Regalia, false);
            var same = ['Status', 'Notes', 'PublicComment', 'PublicCommentCleared', 'PassToLocal', 'Rank', 'ScrollStatus', 'ScrollMakerId', 'GrantorMundaneId'].every(function(f) {
                return String(a[f] || '') === String(sa[f] || '');
            });
            if (same) cpSetRowVersion(caid, Math.max(cpGetRowVersion(caid), cpRpInt(sa.RowVersion)));
        });
        cpRefreshStatusBar();
        cpRpInvalidate();
    }

    // Fallback for an older server that only sends the light `awards` array.
    function cpReconcileLight(d) {
        var list = gid('cp-award-list');
        var staged = 0;
        (d.awards || []).forEach(function(sa) {
            var caid = sa.court_award_id;
            var a = courtAwards.find(function(x) { return String(x.CourtAwardId) === String(caid); });
            if (sa.status === 'staged') staged++;
            if (a && a.Status !== sa.status) cpSetRowStatus(caid, sa.status);
            if (sa.row_version != null) cpSetRowVersion(caid, sa.row_version);
            if (a) { a.GivenByMundaneId = sa.given_by_mundane_id; a.SortOrder = sa.sort_order; }
        });
        if (list) {
            var ordered = (d.awards || []).slice().sort(function(a, b) {
                return (a.sort_order - b.sort_order) || (a.court_award_id - b.court_award_id);
            });
            // The light payload carries no notes, so they hold their lines.
            cpLayAwardsAroundNotes(ordered.map(function(sa) { return gid('cp-aw-' + sa.court_award_id); }));
            // Keep the model in step with the DOM — the sheet builders read array order.
            cpSyncAwardOrder(cpLineRows().map(cpLineKey));
            cpRenumberRows();
        }
        cpUpdateStagedIndicator(staged);
        if (d.mode && d.mode !== cpMode) { cpMode = window.cpMode = d.mode; cpUpdateModeBadge(d.mode); }
        cpRefreshProgress();
        cpRpInvalidate();
    }

    // ---- Presence + honest sync state (S5) ----
    function cpRenderPresence(list) {
        var chip = gid('cp-presence-chip');
        if (!chip) return;
        var n = (list && list.length) ? list.length : 1;
        chip.innerHTML = '<i class="fas fa-users" style="margin-right:4px"></i>' + n + ' viewing';
        var mini = gid('cp-mini-presence');
        if (mini) mini.textContent = n + ' viewing';
        if (list && list.length) {
            chip.dataset.tip = list.map(function(o) { return o.name || ('Officer #' + o.uid); }).join(', ');
        }
    }
    var cpLastSyncAt = 0;
    function cpSetSyncState(ok) {
        var el = gid('cp-sync-indicator');
        if (!el) return;
        if (ok) { cpLastSyncAt = Date.now(); el.dataset.state = 'synced'; cpRenderSync(); }
        else    {
            el.dataset.state = 'reconnecting'; el.innerHTML = '<i class="fas fa-exclamation-triangle" style="margin-right:4px;color:#dd6b20"></i>Reconnecting…';
            var miniErr = gid('cp-mini-sync');
            if (miniErr) { miniErr.textContent = 'Reconnecting…'; miniErr.dataset.state = 'reconnecting'; }
        }
    }
    function cpRenderSync() {
        var el = gid('cp-sync-indicator');
        if (!el || el.dataset.state !== 'synced' || !cpLastSyncAt) return;
        var secs = Math.max(0, Math.round((Date.now() - cpLastSyncAt) / 1000));
        var ago  = secs < 5 ? 'just now' : (secs + 's ago');
        el.innerHTML = '<i class="fas fa-check-circle" style="margin-right:4px;color:#38a169"></i>Synced ' + ago;
        var mini = gid('cp-mini-sync');
        if (mini) { mini.textContent = 'Synced ' + ago; mini.dataset.state = 'synced'; }
    }

    // A forced poll (stale reload / post-finalize) that could not apply because a local
    // write or a drag was under way runs again as soon as both are done.
    var cpRowsVersion = null;   // the state whose regalia an open row already shows
    var cpPollOwed = false, cpCourtStatusNoted = false;
    function cpFlushOwedPoll() {
        if (!cpPollOwed || cpWritesInFlight > 0 || cpDrag) return;
        cpPollOwed = false;
        setTimeout(function() { cpHeartbeatPoll(true); }, 0);
    }

    window.cpHeartbeatPoll = function(force) {
        // Pause reconcile while a modal/expand is open so we never yank the UI out from
        // under an edit — but a forced poll (stale reload / post-finalize) always runs.
        // An open row alone lets regalia through (cpReconcileRegalia).
        cpRpSyncPausedNote();
        if (!force && cpAnyModalOpen(true)) return;
        var since = !force && cpAnyModalOpen() && cpRowsVersion != null ? cpRowsVersion : cpStateVersion;
        var seq = cpWriteSeq;
        var fd = new FormData();
        fd.append('CourtId', courtId);
        // Send the version stamp we already hold. court_state computes the cheap stamp
        // first and, when it matches, returns {version, mode, court_status, presence}
        // without running the 8-join get_court_awards + artisan batch — three reeves
        // idling on an open planner for a two-hour event were costing ~1440 full-join
        // executions to learn nothing changed. The client-side comparison below stays:
        // the endpoint works with or without SinceVersion, and a server that ignores it
        // still returns the full payload, which we then discard exactly as before.
        fd.append('SinceVersion', since == null ? '' : since);
        // Silent: a background poll failure must NOT raise the red error toast (only the
        // "Reconnecting…" chip). User-initiated actions keep their loud error path.
        post('CourtAjax/court_state', fd, true).then(function(d) {
            if (!d || d._postFailed || d.status !== 0) { cpSetSyncState(false); return; }
            cpSetSyncState(true);
            cpRenderPresence(d.presence);
            // Version-stamp short-circuit: skip the (heavier) reconcile when nothing changed.
            if (d.version === since) return;
            // The payload may predate a local write made while it was in flight (or one
            // still in flight), and an edit may have opened since the poll was sent.
            // Drop it without taking its version, so the next poll fetches it fresh.
            // A drag is never interrupted, even by a forced poll.
            if (cpWritesInFlight > 0 || seq !== cpWriteSeq || cpDrag) {
                if (force) { cpPollOwed = true; cpFlushOwedPoll(); }
                return;
            }
            if (!force && cpAnyModalOpen()) {
                if (!cpAnyModalOpen(true) && Array.isArray(d.awards_full)) { cpRowsVersion = d.version; cpReconcileRegalia(d.awards_full); }
                cpRpSyncPausedNote();
                return;
            }
            cpStateVersion = d.version;
            cpRowsVersion = null;
            // A peer published (or returned to planning) a court this tab still shows in
            // its old state: the lines keep syncing, but the page's controls do not
            // change shape until a reload. Say so once.
            if (d.court_status && d.court_status !== courtStatus && !cpCourtStatusNoted) {
                cpCourtStatusNoted = true;
                cpNotice('Another officer changed this court to ' + cpStatusLabel(d.court_status) + '. Reload the page to continue.');
            }
            cpReconcileState(d);
        });
    };

    // ---- Drag-and-drop reorder (spec §6.2) — draft only, one POST on drop ----
    var cpDrag = null;
    function cpInitDrag() {
        if (courtStatus !== 'draft') return;
        var list = gid('cp-award-list');
        if (!list) return;
        list.addEventListener('pointerdown', function(e) {
            var handle = e.target.closest('.cp-award-drag');
            if (!handle) return;
            var row = handle.closest(CP_LINE_SEL);
            if (!row) return;
            e.preventDefault();
            cpDrag = { row: row, list: list, pointerId: e.pointerId, handle: handle, moved: false };
            row.classList.add('cp-cp-dragging');
            try { handle.setPointerCapture(e.pointerId); } catch (err) {}
        });
        list.addEventListener('pointermove', function(e) {
            if (!cpDrag || e.pointerId !== cpDrag.pointerId) return;
            cpDrag.moved = true;
            var rows = cpLineRows().filter(function(r) { return !r.classList.contains('cp-cp-dragging'); });
            var after = null;
            for (var i = 0; i < rows.length; i++) {
                var rect = rows[i].getBoundingClientRect();
                if (e.clientY < rect.top + rect.height / 2) { after = rows[i]; break; }
            }
            if (after) list.insertBefore(cpDrag.row, after);
            else       list.appendChild(cpDrag.row);
        });
        function endDrag() {
            if (!cpDrag) return;
            var moved = cpDrag.moved;
            cpDrag.row.classList.remove('cp-cp-dragging');
            try { cpDrag.handle.releasePointerCapture(cpDrag.pointerId); } catch (err) {}
            cpDrag = null;
            if (moved) { cpSaveOrder(); cpRenumberRows(); }
            cpFlushOwedPoll();
        }
        list.addEventListener('pointerup', endDrag);
        list.addEventListener('pointercancel', endDrag);
    }

    // ---- Init: drag, heartbeat, prev-banner session-dismiss ----
    cpInitDrag();
    // The controller resolved ?view= and the server rendered that panel (data-cp-view).
    if (cpRpView === 'resources') window.cpSetView('resources');
    // S2: normalize the staged-safeguard banner to the current mode's wording on load
    // (the server render defaults to plan phrasing).
    cpUpdateStagedIndicator(cpStagedCount);
    // Draft courts poll too: resource planning happens before publish, so officers
    // planning together must see each other's chips, makers and artisans. A complete
    // court is read-only and does not poll.
    var cpHeartbeatOn = courtStatus === 'published' || courtStatus === 'draft';
    if (cpHeartbeatOn) {
        cpHeartbeatPoll(false);                                  // populate presence/sync immediately
        setInterval(function() { cpHeartbeatPoll(false); }, 15000);
        setInterval(cpRenderSync, 5000);                         // tick "Synced Ns ago"
    }
    try {
        if (sessionStorage.getItem('cp.prevBannerDismissed.' + courtId) === '1') {
            var _pb = gid('cp-prev-banner');
            if (_pb) _pb.classList.remove('show');
        }
    } catch (e) {}

    // Close dropdowns and note popup on outside click
    document.addEventListener('click', function(e) {
        cpHideAcDropdowns(e.target);
        var popup = gid('cp-note-popup');
        if (popup && popup.style.display !== 'none' && !popup.contains(e.target) && !e.target.closest('.cp-note-btn')) {
            popup.style.display = 'none';
        }
    });

    // ---- Focus return for the overlays (QW a11y) ----
    // None of the cp-*-modal overlays or the script overlay remembered the control that
    // opened them, so every close dropped focus on <body> — back at the top of the page,
    // in the middle of a live ceremony. Track the last focused control OUTSIDE any
    // overlay and hand focus back to it from the shared close paths.
    var cpFocusReturn = null;
    document.addEventListener('focusin', function(e) {
        var t = e.target;
        if (!t || !t.closest) return;
        if (t.closest('.cp-overlay, #cp-script-overlay, .ork-dialog-overlay, #cp-track-menu')) return;
        cpFocusReturn = t;
    });
    function cpRestoreFocus() {
        if (cpFocusReturn && document.contains(cpFocusReturn) && typeof cpFocusReturn.focus === 'function') {
            try { cpFocusReturn.focus(); } catch (err) {}
        }
    }
    window.cpRestoreFocus = cpRestoreFocus;

    // Close modals on backdrop / Escape
    ['cp-rec-modal','cp-adhoc-modal','cp-artisan-modal','cp-cn-modal','cp-grantor-modal','cp-grant-modal','cp-publish-modal','cp-complete-modal'].forEach(function(id) {
        var el = gid(id);
        if (el) el.addEventListener('click', function(e) {
            if (e.target !== this) return;
            this.style.display = 'none';
            cpHideAcDropdowns();
            cpSyncScrollLock();
            cpRestoreFocus();
        });
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            cpCloseTrackMenu(true);
            cpDismissNote();
            ['cp-rec-modal','cp-adhoc-modal','cp-artisan-modal','cp-cn-modal','cp-grantor-modal','cp-grant-modal','cp-publish-modal','cp-complete-modal'].forEach(function(id) {
                var el = gid(id); if (el) el.style.display = 'none';
            });
            cpHideAcDropdowns();
            cpSyncScrollLock();
            var cpso = gid('cp-script-overlay'); if (cpso && !cpso.hidden) cpCloseScript();
            cpRestoreFocus();
        }
    });
})();

// Hero dominant-color extraction (mirrors Park/Kingdom pattern)
window.cpApplyHeroColor = function(img) {
        try {
            var canvas = document.createElement('canvas');
            canvas.width = 60; canvas.height = 60;
            var ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, 60, 60);
            var data = ctx.getImageData(0, 0, 60, 60).data;
            var r = 0, g = 0, b = 0, count = 0;
            for (var i = 0; i < data.length; i += 16) {
                if (data[i+3] < 64) continue;
                r += data[i]; g += data[i+1]; b += data[i+2]; count++;
            }
            if (!count) return;
            r = Math.round(r/count); g = Math.round(g/count); b = Math.round(b/count);
            // Convert to HSL, clamp lightness to 18% for dark hero
            var rn=r/255, gn=g/255, bn=b/255;
            var max=Math.max(rn,gn,bn), min=Math.min(rn,gn,bn), h=0, s=0, l=(max+min)/2;
            if (max!==min) {
                var d=max-min; s=l>.5?d/(2-max-min):d/(max+min);
                if (max===rn) h=((gn-bn)/d+(gn<bn?6:0))/6;
                else if (max===gn) h=((bn-rn)/d+2)/6;
                else h=((rn-gn)/d+4)/6;
            }
            l = 0.18;
            var hero = document.getElementById('cp-hero');
            if (hero) hero.style.backgroundColor = 'hsl('+(h*360).toFixed(0)+','+(s*100).toFixed(0)+'%,'+(l*100).toFixed(0)+'%)';
        } catch(e) {}
};
// A cached image can load before this script does.
(function() {
    var img = document.getElementById('cp-hero-img');
    if (img && img.complete && img.naturalWidth) cpApplyHeroColor(img);
})();


    // ---- Court Script ----
    // Skipped rows stay on the sheet, struck through: a reprint that silently
    // dropped them would remove the only prompt to reconsider them (spec 0.3).
    function cpScriptActiveAwards() {
        return (window.courtAwards || []);
    }
    function cpScriptAwardLabel(a) {
        var s = esc(a.AwardName || '');
        if (a.IsLadder && a.Rank) s += ' (Rank ' + a.Rank + ')';
        return s;
    }
    function cpScriptRecipient(a) {
        var s = esc(a.Persona || '');
        if (a.ParkAbbrev) s += ' <span class="cp-script-park">' + esc(a.ParkAbbrev) + '</span>';
        return s;
    }
    function cpScriptPtlMark(a) {
        return a.PassToLocal ? ' <span class="cp-script-ptl">(pass to local)</span>' : '';
    }
    // A note's associated people for the printed sheets: "People: A, B (PK)".
    function cpScriptNotePeople(n, cls) {
        var people = Array.isArray(n.People) ? n.People : [];
        if (!people.length) return '';
        return '<div class="' + cls + '"><strong>People:</strong> ' + people.map(function(p) {
            return esc(p.Persona || '') + (p.ParkAbbrev ? ' <span class="cp-script-park">' + esc(p.ParkAbbrev) + '</span>' : '');
        }).join(', ') + '</div>';
    }
    // Who made a line's regalia, for paper: [{maker, pieces: ['hood', 'circlet']}], a maker
    // of several once. Not Needed pieces are left out; sizes and sending never print.
    function cpSheetRegalia(a) {
        var by = [];
        window.cpRgItems(a).forEach(function (it) {
            if (!(it.MakerId > 0) || window.cpTrackGroup('regalia', it.Status) === 'notneeded') return;
            var m = by.find(function (x) { return x.id === it.MakerId; });
            if (!m) by.push(m = { id: it.MakerId, maker: it.MakerPersona || 'Player #' + it.MakerId, pieces: [] });
            m.pieces.push(window.cpRgLower(it));
        });
        return by;
    }
    function cpScriptArtisans(a) {
        var parts = [];
        if (a.ScrollMakerPersona)  parts.push(esc(a.ScrollMakerPersona) + ' (scroll)');
        cpSheetRegalia(a).forEach(function (m) { parts.push(esc(m.maker) + ' (' + esc(cpAndList(m.pieces)) + ')'); });
        (a.Artisans || []).forEach(function (art) {
            var p = esc(art.Persona || '');
            if (art.Contribution) p += ' (' + esc(art.Contribution) + ')';
            if (p) parts.push(p);
        });
        return parts.join(', ');
    }
    // ---- Court Packet sheet selector (spec §4) ----
    // Three sheets share one printed page: Order of Court (Task 3), Court Record
    // (Task 4), Prep Sheet (Task 5).
    var cpSheet = 'order';

    // Shared header/footer every sheet embeds. The URL is what lets whoever is
    // holding the paper reach the right screen without hunting (spec 0.7).
    function cpSheetChrome() {
        var printed = new Date().toLocaleString(undefined, {
            year: 'numeric', month: 'short', day: 'numeric',
            hour: 'numeric', minute: '2-digit'
        });
        // UIR is already an absolute URL (protocol + host + /orkui/index.php?Route=),
        // so it is NOT combined with window.location.origin here — doing so
        // double-prepends the origin (http://hosthttp://host/...).
        var url = '<?= UIR ?>' + 'Court/record/' + window.courtId;
        return {
            head: '<div class="cp-sheet-stamp">printed ' + esc(printed) + '</div>',
            foot: '<div class="cp-sheet-foot">Record this court at: ' + esc(url) + '</div>'
        };
    }

    // The three sheets, in packet order. cpRenderSheet() builds ALL of them into the
    // print DOM every time; the segmented control only chooses which one is visible on
    // screen (see cpSyncSheetPreview + the .cp-sheet rules), so "Print all three sheets"
    // has something to print and can never emit a packet the officer never previewed.
    var CP_SHEETS = [
        { key: 'order',  label: 'Order of Court' },
        { key: 'record', label: 'Court Record' },
        { key: 'prep',   label: 'Prep Sheet' }
    ];

    function cpSyncSheetPreview() {
        document.querySelectorAll('#cp-script-body .cp-sheet').forEach(function (sec) {
            sec.classList.toggle('cp-sheet-active', sec.getAttribute('data-sheet') === cpSheet);
        });
        document.querySelectorAll('.cp-script-density button').forEach(function (b) {
            var on = b.getAttribute('data-sheet') === cpSheet;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        // Court Cards are their own print, not part of the three-sheet packet: say so on
        // the one-sheet button, and fit the cards now that they can be measured.
        // The one-sheet button names the sheet it prints, so Print's scope reads off the
        // button itself rather than off the preview switcher above it.
        var one = document.getElementById('cp-script-print-one');
        if (one) {
            var cards = cpSheet === 'cards';
            var names = { order: 'Print order of court', record: 'Print court record', prep: 'Print prep sheet', cards: 'Print court cards' };
            one.innerHTML = '<i class="fas fa-print" aria-hidden="true"></i> ' + (names[cpSheet] || names.order);
            one.setAttribute('data-tip', cards
                ? 'Prints one card per award and item of business, six to a page. The court is not marked printed.'
                : 'Prints only this sheet. The court is not marked printed.');
            var modal = document.querySelector('#cp-script-overlay .cp-script-modal');
            if (modal) modal.classList.toggle('cp-cards-wide', cards);
            if (cards) cpFitCards();
        }
    }

    function cpSetSheet(name) {
        cpSheet = (name === 'record' || name === 'prep' || name === 'cards') ? name : 'order';
        // Item 15 follow-up: a tab switch used to rebuild the packet from courtAwards.
        // Once cpRenderSheet() moved to cpOpenScript() only, a line another reeve granted
        // while the packet was open was never picked up. Rebuild on the switch (which
        // also runs cpSyncSheetPreview at the end) so the sheets stay current.
        if (typeof cpRenderSheet === 'function') { cpRenderSheet(); } else { cpSyncSheetPreview(); }
    }

    // Who gives the award, on every sheet: the same pill as the screen, and the name.
    function cpScriptGrantor(a) {
        var g = cpLineGrantor(a, cpGiverOptions);
        if (!g) return '';
        return '<span class="cp-grantor-pill cp-script-grantor">' + cpGrantorPillHtml(g) + '</span>' +
            (g.scope === 'other' ? '' : ' ' + esc(g.persona));
    }

    // Sheet 1 — Order of Court: what the herald reads aloud, standing, at arm's
    // length. Existing citation density plus the checkbox it dropped, and skipped
    // rows stay struck through and marked rather than omitted (spec 0.3).
    function cpSheetOrder(awards) {
        // Notes print here and only here: this is the sheet read from, start to
        // finish, so it carries the announcements between the awards. They take no
        // number and no tick box — an award's number is its row on Sheet 2 and in
        // Record Court, and a numbered note would push every later award off by one.
        var lines = awards.map(function (a, i) { return { award: a, num: i, sort: a.SortOrder, kind: 0 }; })
            .concat((window.courtNotes || []).map(function (n) {
                return { note: n, num: n.CourtNoteId, sort: n.SortOrder, kind: 1 };
            }));
        lines.sort(function (x, y) { return (x.sort - y.sort) || (x.kind - y.kind) || (x.num - y.num); });
        if (!lines.length) return '<p class="cp-script-empty">No awards to present.</p>';
        return '<div class="cp-sheet-order">' + lines.map(function (line) {
            if (line.note) {
                return '<div class="cp-script-cite cp-script-note">' +
                    '<div class="cp-script-cite-head"><span class="cp-script-note-title">' + esc(line.note.Title || '') + '</span></div>' +
                    (line.note.Details ? '<div class="cp-script-cite-text">' + esc(line.note.Details) + '</div>' : '') +
                    cpScriptNotePeople(line.note, 'cp-script-cite-artisans') +
                    '</div>';
            }
            var a = line.award, i = line.num;
            var skipped = a.Status === 'cancelled';
            var html = '<div class="cp-script-cite' + (skipped ? ' cp-script-skipped' : '') + '">' +
                '<div class="cp-script-cite-head">' +
                    '<span class="cp-script-cite-num">' + (i + 1) + '.</span> ' +
                    '<span class="cp-sheet-box">' + (a.Status === 'given' || a.Status === 'staged' ? '&#9745;' : '&#9744;') + '</span> ' +
                    '<span class="cp-script-cite-recip">' + cpScriptRecipient(a) + '</span> ' +
                    '<span class="cp-script-cite-award">' + cpScriptAwardLabel(a) + cpScriptPtlMark(a) + '</span>' +
                    (skipped ? ' <span class="cp-script-skipmark">(skipped)</span>' : '') +
                '</div>';
            var grantor = cpScriptGrantor(a);
            if (grantor) html += '<div class="cp-script-cite-grantor">' + grantor + '</div>';
            // Item 17: one precedence rule for "what is the citation?" across all three
            // surfaces. Finalize publishes PublicComment ?: RecReason, and the Record view
            // already shows the inherited text and warns it will be published — but Sheet 1
            // printed nothing on an inherited row, so the herald had nothing to read for
            // exactly the rows whose citation goes public. Print it, marked as inherited
            // and unvetted so the herald can see it is the recommender's wording, not the
            // Crown's.
            if (a.PublicComment) {
                html += '<div class="cp-script-cite-text">' + esc(a.PublicComment) + '</div>';
            } else if (a.RecReason && !a.PublicCommentCleared && !a.RecMonarchyOnly) {
                html += '<div class="cp-script-cite-text cp-script-cite-inherited">' +
                        '<span class="cp-script-cite-src">from recommendation \u2014 unvetted</span> ' +
                        esc(a.RecReason) + '</div>';
            }
            var art = cpScriptArtisans(a);
            // cpScriptArtisans() already esc()s each persona/contribution before joining
            // (see above); esc()-ing the joined string again would double-encode entities.
            if (art) html += '<div class="cp-script-cite-artisans"><strong>Artisans to thank:</strong> ' + art + '</div>';
            return html + '</div>';
        }).join('') + '</div>';
    }
    // Sheet 2 — Court Record: the instrument the recorder writes on. Every column
    // exists because something has to be typed back in afterwards (spec §4).
    function cpSheetRecord(awards) {
        var rows = awards.map(function (a, i) {
            var skipped = a.Status === 'cancelled';
            var given   = a.Status === 'given' || a.Status === 'staged';
            // Item 16: a row that has its OWN captured giver prints that giver, solid;
            // only a row with no giver of its own gets its planned grantor, pre-printed
            // faintly as a pre-fill. Hoisting the default onto every line printed a court
            // where the Regent conferred some awards as if the Monarch gave everything —
            // and the recorder transcribing that paper confirms it into the permanent
            // record. Same hasOwn test Court_record.tpl uses on screen.
            var hasOwnGiver = (parseInt(a.GivenByMundaneId, 10) || 0) > 0 && a.GivenByPersona;
            var giverCell   = cpScriptGrantor(a);
            return '<tr' + (skipped ? ' class="cp-script-skipped"' : '') + '>' +
                '<td class="cp-rec-num">' + (i + 1) + '</td>' +
                '<td class="cp-rec-box">' + (given ? '&#9745;' : '&#9744;') + '</td>' +
                '<td class="cp-rec-box">' + (skipped ? '&#9745;' : '&#9744;') + '</td>' +
                '<td class="cp-rec-recip">' + cpScriptRecipient(a) + '</td>' +
                '<td class="cp-rec-award">' + esc(a.AwardName || '') +
                    (skipped ? ' <span class="cp-script-skipmark">(skipped)</span>' : '') + '</td>' +
                '<td class="cp-rec-rank">' + (a.IsLadder && a.Rank ? a.Rank : '&mdash;') + '</td>' +
                '<td class="cp-rec-giver' + (hasOwnGiver ? ' cp-rec-giver-own' : '') + '">' + giverCell + '</td>' +
                '<td class="cp-rec-box">' + (a.PassToLocal ? '&#9745;' : '&#9744;') + '</td>' +
                '</tr>';
        }).join('');

        // Blank numbered rows for awards added spontaneously at court. A walk-on has
        // no recommendation and no planned citation, so if it is not written here it
        // gets invented at a keyboard days later — hence the citation rule.
        var walkons = '';
        for (var w = 0; w < 6; w++) {
            var n = awards.length + w + 1;
            walkons +=
                '<tr class="cp-rec-walkon">' +
                '<td class="cp-rec-num">' + n + '</td>' +
                '<td class="cp-rec-box">&#9744;</td>' +
                '<td class="cp-rec-box">&#9744;</td>' +
                '<td class="cp-rec-recip"><span class="cp-rule"></span></td>' +
                '<td class="cp-rec-award"><span class="cp-rule"></span></td>' +
                '<td class="cp-rec-rank"><span class="cp-rule cp-rule-sm"></span></td>' +
                '<td class="cp-rec-giver"><span class="cp-rule"></span></td>' +
                '<td class="cp-rec-box">&#9744;</td>' +
                '</tr>' +
                '<tr class="cp-rec-walkon-cite"><td></td><td colspan="7">' +
                '<span class="cp-rec-citelabel">citation</span> <span class="cp-rule cp-rule-full"></span>' +
                '</td></tr>';
        }

        return '<table class="cp-sheet-record">' +
            '<thead><tr>' +
            '<th class="cp-rec-num">#</th><th class="cp-rec-box">&#10003;</th><th class="cp-rec-box">&#10007;</th>' +
            '<th>Recipient</th><th>Award</th><th class="cp-rec-rank">Rank</th><th>Given by</th><th class="cp-rec-box">PTL</th>' +
            '</tr></thead><tbody>' + rows +
            '<tr class="cp-rec-sep"><td colspan="8">WALK-ONS</td></tr>' + walkons +
            '</tbody></table>';
    }
    // Sheet 3 — Prep Sheet: pre-court production tracking for scribes and regalia
    // crafters. Grouped BY MAKER, because the scribe who made eight scrolls is one
    // person and wants one list — not eight rows scattered through the order of
    // court. Client-side from data already on the page — no new query is needed,
    // and adding one would duplicate getCourtAwards (spec §4).
    // Statuses come from the shared definition (window.cpTrackDef): each maker's items
    // are grouped by status in display order (work to do, then Complete), and a Not
    // Needed item is left off — nothing is to be made for it.
    function cpSheetPrep(awards) {
        var order = { scroll: {}, regalia: {} };
        ['scroll', 'regalia'].forEach(function (kind) {
            ((window.CP_TRACK_DEF || {})[kind] || []).forEach(function (e, i) { order[kind][parseInt(e.value, 10) || 0] = i; });
        });
        function group(kind) {
            var by = {};
            function add(a, idx, status, maker, piece) {
                var e = window.cpTrackDef(kind, status);
                if (e.group === 'notneeded') return;
                // A Scrollery Print scroll is made by the bulk print, not a maker.
                var who = e.group === 'print' ? 'Scrollery' : maker || '(unassigned)';
                (by[who] = by[who] || []).push({ a: a, e: e, idx: idx, piece: piece });
            }
            awards.forEach(function (a, idx) {
                if (a.Status === 'cancelled') return;
                if (kind === 'scroll') add(a, idx, a.ScrollStatus, a.ScrollMakerPersona);
                else window.cpRgItems(a).forEach(function (it) { add(a, idx, it.Status, it.MakerPersona, it); });
            });
            var names = Object.keys(by).sort(function (x, y) {
                if (x === '(unassigned)') return 1;
                if (y === '(unassigned)') return -1;
                return x.localeCompare(y);
            });
            if (!names.length) return '';
            return names.map(function (who) {
                var list = by[who].slice().sort(function (x, y) {
                    var ox = order[kind][parseInt(x.e.value, 10) || 0], oy = order[kind][parseInt(y.e.value, 10) || 0];
                    return (ox - oy) || (x.idx - y.idx);   // status display order, then running order
                });
                var items = list.map(function (it) {
                    return '<tr>' +
                        '<td class="cp-rec-box">' + (it.e.group === 'done' ? '&#9745;' : '&#9744;') + '</td>' +
                        (it.piece ? '<td class="cp-prep-piece">' + esc(it.piece.Name) + '</td>' : '') +
                        '<td>' + cpScriptRecipient(it.a) + '</td>' +
                        '<td>' + cpScriptAwardLabel(it.a) +
                            (it.piece && it.piece.Notes ? '<div class="cp-prep-note">' + esc(it.piece.Notes) + '</div>' : '') + '</td>' +
                        // The scribe letters this name and leaves room for their signature.
                        '<td class="cp-prep-grantor">' + cpScriptGrantor(it.a) + '</td>' +
                        '<td class="cp-prep-status">' + esc(it.e.label) + '</td>' +
                        '</tr>';
                }).join('');
                return '<div class="cp-prep-group"><h4>' + esc(who) + ' <span>(' + list.length + ')</span></h4>' +
                    '<table class="cp-sheet-record"><tbody>' + items + '</tbody></table></div>';
            }).join('');
        }

        var scroll  = group('scroll');
        var regalia = group('regalia');
        // Lines nobody has settled: nothing to make yet, but somebody has to say so.
        var open = awards.filter(function (a) { return a.Status !== 'cancelled' && window.cpRgUndecided(a); }).map(function (a) {
            return '<tr><td>' + cpScriptRecipient(a) + '</td><td>' + cpScriptAwardLabel(a) + '</td></tr>';
        }).join('');
        if (!scroll && !regalia && !open) return '<p class="cp-script-empty">No scrolls or regalia to make for this court.</p>';

        return (scroll  ? '<h3 class="cp-prep-head">Scrolls</h3>' + scroll   : '') +
               (regalia ? '<h3 class="cp-prep-head">Regalia</h3>' + regalia : '') +
               (open ? '<div class="cp-prep-group"><h3 class="cp-prep-head">Regalia not chosen yet</h3><table class="cp-sheet-record"><tbody>' + open + '</tbody></table></div>' : '');
    }

    // ---- Court Cards ----
    // The herald's hand-held stack: one card per item of court, six to a US Letter page,
    // cut along the dashed lines. Every line the Order of Court reads from gets a card —
    // awards AND court business — in the same running order, so the stack IS the order
    // of court. A skipped award gets no card: nobody is going to call it. Each card says
    // what comes next, so a herald who loses their place in the stack finds it again.
    //
    // Two numbers, on purpose. The big one is the item's place in the court (business
    // included), which is how the stack is ordered and how a herald says "we're on 12".
    // An award also carries its Record number — its row on the Court Record sheet and in
    // Record Court — which skips business, so the recorder can match card to row.
    function cpCardLines(awards) {
        var lines = awards.map(function (a, i) { return { award: a, rec: i + 1, sort: a.SortOrder, kind: 0, num: i }; })
            .concat((window.courtNotes || []).map(function (n) {
                return { note: n, sort: n.SortOrder, kind: 1, num: n.CourtNoteId };
            }));
        lines.sort(function (x, y) { return (x.sort - y.sort) || (x.kind - y.kind) || (x.num - y.num); });
        return lines.filter(function (l) { return !(l.award && l.award.Status === 'cancelled'); });
    }

    // Who made it, by role. A Scrollery Print scroll has no maker to thank, and a Not
    // Needed one has nothing to thank anyone for.
    function cpCardArtisans(a) {
        var rows = [];
        var def = typeof window.cpTrackDef === 'function' ? window.cpTrackDef : function () { return {}; };
        var se = def('scroll', a.ScrollStatus) || {};
        if (se.group === 'print') {
            rows.push(['Scroll', 'printed with the Scrollery']);
        } else if (a.ScrollMakerPersona && se.group !== 'notneeded') {
            rows.push(['Scroll', esc(a.ScrollMakerPersona)]);
        }
        // "Hood and circlet by Rowan; belt by Kess"
        var regalia = cpSheetRegalia(a).map(function (m) { return cpAndList(m.pieces) + ' by ' + m.maker; }).join('; ');
        if (regalia) rows.push(['Regalia', esc(regalia.charAt(0).toUpperCase() + regalia.slice(1))]);
        var also = (a.Artisans || []).map(function (art) {
            var p = esc(art.Persona || '');
            return p && art.Contribution ? p + ' (' + esc(art.Contribution) + ')' : p;
        }).filter(Boolean);
        if (also.length) rows.push(['Contributing', also.join(', ')]);
        if (!rows.length) return '';
        return '<div class="cp-card-artisans">' + rows.map(function (r) {
            return '<div><span class="cp-card-label">' + r[0] + '</span> ' + r[1] + '</div>';
        }).join('') + '</div>';
    }

    // The citation, by the Order of Court's own precedence rule (Item 17): the court's
    // public comment, else the recommendation's reason marked "From Rec" — never a
    // cleared or Monarchy Only one.
    function cpCardReason(a) {
        if (a.PublicComment) return '<div class="cp-card-reason">' + esc(a.PublicComment) + '</div>';
        if (a.RecReason && !a.PublicCommentCleared && !a.RecMonarchyOnly) {
            return '<div class="cp-card-reason"><span class="cp-card-fromrec">From Rec</span> ' +
                esc(a.RecReason) + '</div>';
        }
        return '<div class="cp-card-reason cp-card-reason-none">No citation written.</div>';
    }

    function cpCardNext(next, nextPos) {
        if (!next) return '<span class="cp-card-label">Next up</span> End of court';
        if (next.note) {
            return '<span class="cp-card-label">Next up</span> <b>' + nextPos + '.</b> ' +
                esc(next.note.Title || 'Court business') + ' <span class="cp-card-dim">(business)</span>';
        }
        return '<span class="cp-card-label">Next up</span> <b>' + nextPos + '.</b> ' +
            esc(next.award.Persona || '') + ' <span class="cp-card-dim">&middot; ' + cpScriptAwardLabel(next.award) + '</span>';
    }

    function cpSheetCards(awards) {
        var lines = cpCardLines(awards);
        if (!lines.length) return '<p class="cp-script-empty">No awards or court business to put on cards.</p>';
        var court = esc(courtMeta.name || 'Court');
        var total = lines.length;
        var cards = lines.map(function (line, k) {
            var pos  = k + 1;
            var head = '<div class="cp-card-head"><span class="cp-card-num">' + pos + '</span>' +
                '<span class="cp-card-meta"><span class="cp-card-kind">' +
                    (line.note ? 'Court business' : 'Award &middot; Record #' + line.rec) + '</span>' +
                    '<span class="cp-card-court">' + court + ' &middot; ' + pos + ' of ' + total + '</span></span></div>';
            var body;
            if (line.note) {
                var people = Array.isArray(line.note.People) ? line.note.People : [];
                body = '<div class="cp-card-name">' + esc(line.note.Title || 'Court business') + '</div>' +
                    (people.length ? '<div class="cp-card-people"><span class="cp-card-label">People</span> ' +
                        people.map(function (p) { return esc(p.Persona || ''); }).join(' &middot; ') + '</div>' : '') +
                    (line.note.Details ? '<div class="cp-card-reason">' + esc(line.note.Details) + '</div>' : '');
            } else {
                var a = line.award;
                var say = [];
                if (a.Pronunciation) say.push('<i>&ldquo;' + esc(a.Pronunciation) + '&rdquo;</i>');
                if (a.Pronouns) say.push(esc(a.Pronouns));
                var park = a.ParkName || a.ParkAbbrev;
                body = '<div class="cp-card-name">' + esc(a.Persona || '') +
                        (a.IsLegend ? ' <span class="cp-card-legend">Legend</span>' : '') + '</div>' +
                    (say.length ? '<div class="cp-card-say">' + say.join(' &middot; ') + '</div>' : '') +
                    (park ? '<div class="cp-card-park"><span class="cp-card-label">Home park</span> ' + esc(park) + '</div>' : '') +
                    '<div class="cp-card-award">' + cpScriptAwardLabel(a) + cpScriptPtlMark(a) + '</div>' +
                    (cpLineGrantor(a, cpGiverOptions) ? '<div class="cp-card-park"><span class="cp-card-label">Grantor</span> ' + cpScriptGrantor(a) + '</div>' : '') +
                    cpCardReason(a) + cpCardArtisans(a);
            }
            return '<article class="cp-card' + (line.note ? ' cp-card-business' : '') + '">' + head +
                '<div class="cp-card-body">' + body + '</div>' +
                '<div class="cp-card-next">' + cpCardNext(lines[k + 1], pos + 1) + '</div>' +
                '</article>';
        });
        var pages = [];
        for (var i = 0; i < cards.length; i += 6) {
            pages.push('<div class="cp-card-page">' + cards.slice(i, i + 6).join('') + '</div>');
        }
        var skipped = awards.filter(function (a) { return a.Status === 'cancelled'; }).length;
        return '<p class="cp-cards-hint">' + total + ' card' + (total === 1 ? '' : 's') + ', six to a page. ' +
            'Cut along the dashed lines.' + (skipped ? ' Skipped awards (' + skipped + ') get no card.' : '') + '</p>' +
            '<div class="cp-sheet-cards">' + pages.join('') + '</div>';
    }

    // A card is a fixed 4 x 3.5 inch box, and a long citation does not fit one at the
    // default size. Step the citation down until the card's body holds it, and only if
    // the smallest legible size still overflows, cut it and point at the Order of Court,
    // which always prints it in full. Measured on screen: the cards are laid out in
    // physical units, so what fits here fits on paper. Needs the sheet visible.
    function cpFitCards() {
        // A hidden sheet has no layout to measure. When the cards are not the sheet on
        // screen (a full-packet print from another tab), lay them out unseen for the fit.
        var sheet = document.querySelector('#cp-script-body .cp-sheet[data-sheet="cards"]');
        var unseen = sheet && !sheet.classList.contains('cp-sheet-active');
        if (unseen) { sheet.style.cssText = 'display:block;position:absolute;left:-10000px;top:0;visibility:hidden'; }
        document.querySelectorAll('#cp-script-body .cp-card').forEach(function (card) {
            var body = card.querySelector('.cp-card-body');
            var reason = body && body.querySelector('.cp-card-reason');
            if (!body || !reason) return;
            var more = reason.querySelector('.cp-card-more');
            if (more) more.remove();
            reason.style.maxHeight = '';
            reason.classList.remove('cp-card-cut');
            var size = 10;
            reason.style.fontSize = size + 'pt';
            while (body.scrollHeight > body.clientHeight + 1 && size > 7) {
                size -= 0.5;
                reason.style.fontSize = size + 'pt';
            }
            if (body.scrollHeight > body.clientHeight + 1) {
                var over = body.scrollHeight - body.clientHeight;
                // Whole lines only: a cut through the middle of a line prints half a row
                // of letters above the "continued" note.
                var lh = parseFloat(getComputedStyle(reason).lineHeight) || 13;
                var room = reason.clientHeight - over - 16;
                reason.style.maxHeight = Math.max(lh, Math.floor(room / lh) * lh) + 'px';
                reason.classList.add('cp-card-cut');
                var note = document.createElement('div');
                note.className = 'cp-card-more';
                note.textContent = 'Continued on the Order of Court';
                reason.insertAdjacentElement('afterend', note);
            }
        });
        if (unseen) { sheet.style.cssText = ''; }
    }

    function cpBuildSheet(key, awards) {
        return key === 'record' ? cpSheetRecord(awards)
             : key === 'prep'   ? cpSheetPrep(awards)
             :                    cpSheetOrder(awards);
    }

    // Every sheet is rendered, always. Print used to emit only the SELECTED sheet while
    // still stamping the whole court printed — so an officer could walk into a ceremony
    // holding the herald's Order of Court and no Court Record: the sheet that gets
    // written on, and the entire input to Record Court. Now the packet exists in the DOM
    // and the two Print buttons decide how much of it goes to paper.
    function cpRenderSheet() {
        var body = document.getElementById('cp-script-body');
        if (!body) return;
        var awards = cpScriptActiveAwards();
        var chrome = cpSheetChrome();
        body.innerHTML = CP_SHEETS.map(function (sh, i) {
            // Each sheet carries its own identifying line: on paper these are three
            // separate pages that get separated, handed around, and written on.
            var label = '<div class="cp-sheet-label">Sheet ' + (i + 1) + ' of ' + (CP_SHEETS.length + 1) +
                        ' &middot; ' + esc(sh.label) + '</div>';
            return '<section class="cp-sheet" data-sheet="' + sh.key + '" aria-label="' + esc(sh.label) + '">' +
                   label + chrome.head + cpBuildSheet(sh.key, awards) + chrome.foot +
                   '</section>';
        }).join('') +
            // Court Cards: the packet's fourth sheet. Built here rather than in CP_SHEETS
            // because it carries no sheet label, stamp or URL footer — every inch of a
            // card is the card — and it prints on its own page box (@page cards).
            '<section class="cp-sheet" data-sheet="cards" aria-label="Court Cards">' + cpSheetCards(awards) + '</section>';
        cpSyncSheetPreview();
    }

    function cpOpenScript() {
        var overlay = document.getElementById('cp-script-overlay');
        if (!overlay) return;
        var titleEl = document.getElementById('cp-script-title');
        var dateEl  = document.getElementById('cp-script-date');
        if (titleEl) titleEl.textContent = courtMeta.name || 'Court';
        if (dateEl) {
            if (courtMeta.date) {
                var d = new Date(courtMeta.date + 'T00:00:00');
                dateEl.textContent = d.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
            } else {
                dateEl.textContent = '';
            }
        }
        cpRenderSheet();
        // Move overlay to be a direct child of <body> so the print selector
        // (body.cp-script-open > *:not(#cp-script-overlay)) hides everything else.
        document.body.appendChild(overlay);
        document.body.classList.add('cp-script-open');
        overlay.hidden = false;
        // The overlay is a dialog (role/aria-modal/aria-labelledby on the element) and
        // opening it used to leave focus on BODY — a keyboard user landed nowhere.
        var first = overlay.querySelector('.cp-script-density button');
        if (first) setTimeout(function () { try { first.focus(); } catch (e) {} }, 30);
    }
    function cpCloseScript() {
        var overlay = document.getElementById('cp-script-overlay');
        if (overlay) overlay.hidden = true;
        document.body.classList.remove('cp-script-open');
        document.body.classList.remove('cp-print-all');
        document.body.classList.remove('cp-print-cards');
        // Hand focus back to whatever opened it (the Court Script button), not <body>.
        if (typeof window.cpRestoreFocus === 'function') window.cpRestoreFocus();
    }
    // `all` = the full three-sheet packet. mark_printed is what arms the drift warning
    // ("this court was printed, and has changed since"), and that warning is only true of
    // a packet the officer is actually holding — so it is POSTed for the full packet
    // only, never for a one-sheet preview print.
    function cpPrintScript(all) {
        var body = document.body;
        body.classList.toggle('cp-print-all', !!all);
        // Cards print on their own page geometry with no packet chrome above them.
        body.classList.toggle('cp-print-cards', !all && cpSheet === 'cards');
        if (all || cpSheet === 'cards') cpFitCards();
        if (all) {
            // Fire-and-forget: a failed stamp must never block printing.
            try {
                var fd = new FormData();
                fd.append('CourtId', window.courtId);
                fetch('<?= UIR ?>' + 'CourtAjax/mark_printed', {
                    method: 'POST', body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).catch(function() {});
            } catch (e) {}
        }
        function clear() { body.classList.remove('cp-print-all'); body.classList.remove('cp-print-cards'); }
        // afterprint is the correct hook; the timeout is the belt for engines that never
        // fire it (and it is harmless if afterprint already cleared the class).
        window.addEventListener('afterprint', clear, { once: true });
        window.print();
        setTimeout(clear, 1000);
    }
</script>

<div id="cp-script-overlay" class="cp-script-overlay" hidden role="dialog" aria-modal="true"
     aria-labelledby="cp-script-title" onclick="if(event.target===this)cpCloseScript()">
    <div class="cp-script-modal">
        <div class="cp-script-chrome">
            <!-- There is a Close button among the actions below, but it sits in a row of
                 print buttons and reads as one of them; people look for the corner X and,
                 not finding one, clicked the backdrop. Esc closes it too, which the title
                 makes discoverable. -->
            <button type="button" class="cp-script-x" aria-label="Close" title="Close (Esc)"
                    onclick="cpCloseScript()"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            <div class="cp-script-titlebar">
                <h1 id="cp-script-title" class="cp-script-h1"></h1>
                <p id="cp-script-date" class="cp-script-date"></p>
            </div>
            <div class="cp-script-controls">
                <!-- The segmented control is a PREVIEW switcher, not a print scope. It said
                     nothing about which of those it was, while Print emitted only the
                     selected sheet — the visible legend is what makes Print's scope
                     legible from the control itself. -->
                <div class="cp-script-sheetpick">
                    <span class="cp-script-sheetpick-label" id="cp-script-sheet-legend">Preview sheet:</span>
                    <div class="cp-script-density" role="group" aria-labelledby="cp-script-sheet-legend">
                        <button type="button" data-sheet="order"  class="active" aria-pressed="true"  onclick="cpSetSheet('order')">Order of Court</button>
                        <button type="button" data-sheet="record"           aria-pressed="false" onclick="cpSetSheet('record')">Court Record</button>
                        <button type="button" data-sheet="prep"             aria-pressed="false" onclick="cpSetSheet('prep')">Prep Sheet</button>
                        <button type="button" data-sheet="cards"            aria-pressed="false" onclick="cpSetSheet('cards')">Court Cards</button>
                    </div>
                </div>
                <div class="cp-script-actions">
                    <!-- No Close here: the corner X and Esc close the dialog, and a Close in
                         this row read as one of the print buttons. -->
                    <button type="button" class="cp-btn cp-btn-outline cp-btn-sm" id="cp-script-print-one" onclick="cpPrintScript(false)"
                            data-tip="Prints only this sheet. The court is not marked printed."><i class="fas fa-print" aria-hidden="true"></i> Print order of court</button>
                    <button type="button" class="cp-btn cp-btn-primary cp-btn-sm" id="cp-script-print-all" onclick="cpPrintScript(true)"
                            data-tip="Prints the full packet — Order of Court, Court Record, Prep Sheet and Court Cards — and marks this court printed."><i class="fas fa-print" aria-hidden="true"></i> Print all 4 sheets</button>
                </div>
            </div>
        </div>
        <div id="cp-script-body" class="cp-script-body"></div>
    </div>
</div>
