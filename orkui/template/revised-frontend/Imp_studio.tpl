<?php
/**
 * Posts (Controller_Imp::studio).
 *
 * It starts by asking what the post is for (#imp-stage-empty, with saved posts
 * under it), then shows one on-canvas editor: a filmstrip of the library at
 * the left, the canvas in the middle (its head names the size and holds undo,
 * redo, reset all, New and Save; a rail of every size in the group beside it
 * from 1280px, a strip below), the caption and alt text under it, and the
 * tools in a sticky right sidebar: Words, Size, Layout, Photo, Style (Color,
 * Font, Shield, Look, Border) and Alt text, each opening in place, one at a
 * time, with Download, Download all sizes and Share (then Share now) pinned
 * at its foot. At 900px and under the filmstrip folds into a row above the
 * canvas; on a phone the sidebar becomes a bottom sheet. imp-studio.js draws
 * everything; this template is the frame and the tool panels.
 *
 * Page data: $Photo (ImpPhoto::get payload or null), $EventId, $Badge
 * (root-relative heraldry URL), $UpcomingEvents ([{id, name, date, place}]),
 * $Wordmark (['Rank' => 'Barony of', 'Name' => 'Ambient Forest']), $SizeKey
 * (the &size= to open on, or ''), $EventFacts and $ParkFacts (Print Studio's
 * event and park reads, or null), $SavedPost (Model_Imp::post_get for
 * &design=, ['Missing' => true], or null), and $ImpContext (the plan or photo this
 * post is for, or null; ImpConfig.context carries it in lowerCamel with
 * backUrl = UIR + BackRoute). imp-fonts.js is loaded by the header.
 *
 * Brand (brand-design §8, Ruling R44): window.ImpBrand, when the header's
 * quick-panel partial prints it, sets the fill, title font and mark the studio
 * opens on. ImpBrandCore always reaches the page: from that partial, or loaded
 * here when $ImpBrand is not an array. With no brand object the studio opens
 * in navy: ImpConfig.badge ($Badge: park heraldry, kingdom heraldry,
 * phoenix) is the mark, and ImpConfig.phoenix stays the image-load-error
 * fallback either way. imp-studio-brand.js (pure) loads before imp-studio.js.
 *
 * Planner (suite spec §7.4, Task 68): $PlanHandoff (Model_ImpPlan::item_handoff
 * with BackUrl, or null) is ImpConfig.plan, and only then is imp-plan-link.js
 * loaded (before imp-studio.js) and are the attach buttons printed: the lead
 * one is the export row's one primary (.imp-exports-lead) and Download turns
 * secondary; both start hidden and imp-studio.js shows them. $PlannedCounts
 * ({eventId: n}) is ImpConfig.planned, for "{N} planned posts" on the start
 * screen's events. Without a plan the row is exactly Task 53's.
 */
include __DIR__ . '/Imp_header.tpl';

$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$impPhoto = is_array($Photo ?? null) ? $Photo : null;
$impEvents = is_array($UpcomingEvents ?? null) ? $UpcomingEvents : [];
$impIsAmtgard = (int) $ImpScope['kingdom_id'] === 0 && (int) $ImpScope['park_id'] === 0;
$impPhoenix = (string) parse_url(HTTP_ASSETS . 'images/clippy_large.png', PHP_URL_PATH);
// The plan or photo context in lowerCamel (the shape ImpShell.context() returns), BackRoute as backUrl.
$impCtx = null;
if (is_array($ImpContext ?? null)) {
    $impCtx = [];
    foreach ($ImpContext as $impK => $impV) {
        if ($impK === 'BackRoute') {
            $impCtx['backUrl'] = UIR . (string) $impV;
            continue;
        }
        $impCtx[lcfirst((string) $impK)] = $impV;
    }
}
// What the words can be filled from (Controller_Imp::studioFacts()): the &event='s facts and the park with its days.
$impPlace = static fn (array $a): array => ['name' => (string) ($a['Name'] ?? ''), 'address' => (string) ($a['Address'] ?? ''), 'city' => (string) ($a['City'] ?? ''), 'province' => (string) ($a['Province'] ?? '')];
$impEv0 = is_array($EventFacts ?? null) ? $EventFacts : null;
$impEventFacts = $impEv0 === null ? null : [
    'id' => (int) $impEv0['EventId'], 'name' => (string) $impEv0['Name'], 'start' => (string) $impEv0['Start'], 'end' => (string) $impEv0['End'],
    'time' => (string) $impEv0['StartTime'], 'place' => $impPlace((array) $impEv0['Place']), 'fee' => (float) ($impEv0['Fee'] ?? 0), 'url' => (string) $impEv0['QrUrl'],
];
$impPk0 = is_array($ParkFacts ?? null) ? $ParkFacts : null;
$impPark = $impPk0 === null ? null : $impPlace($impPk0) + ['days' => array_map(static fn (array $d): array => [
    'recurrence' => (string) $d['Recurrence'], 'weekDay' => (string) $d['WeekDay'], 'weekOfMonth' => (int) $d['WeekOfMonth'], 'monthDay' => (int) $d['MonthDay'],
    'weekInterval' => (int) $d['WeekInterval'], 'time' => (string) $d['Time'], 'purpose' => (string) $d['Purpose'], 'online' => (bool) $d['Online'],
    'alternate' => (bool) $d['Alternate'], 'place' => (string) $d['Place'],
], array_values((array) $impPk0['Days']))];
// A saved post (&design=): its words and look, its rev, and its photo when that may still be posted.
$impSv0 = is_array($SavedPost ?? null) && empty($SavedPost['Missing']) ? $SavedPost : null;
$impSavedPhoto = $impSv0 === null || (array) $impSv0['Photos'] === [] ? null : array_values((array) $impSv0['Photos'])[0];
$impSaved = $impSv0 === null ? null : [
    'id' => (int) $impSv0['Design']['DesignId'], 'rev' => (int) $impSv0['Design']['Rev'], 'name' => (string) $impSv0['Design']['Name'],
    'purpose' => (string) $impSv0['Design']['Job'], 'post' => (object) (array) ($impSv0['Doc']['post'] ?? []), 'photoGone' => (array) $impSv0['Dropped'] !== [],
];
if ($impPhoto === null && is_array($impSavedPhoto) && !empty($impSavedPhoto['CanPost'])) {
    $impPhoto = $impSavedPhoto;
}
// The Planner seam (Task 68): the plan item's handoff, or null; the planned-item count per event.
$impPlan = is_array($PlanHandoff ?? null) ? $PlanHandoff : null;
// No plan item yet, but one can be made from here: the new item's defaults.
$impPlanNew = $impPlan === null && is_array($PlanNew ?? null) ? $PlanNew : null;
$impPlanned = [];
foreach ((is_array($PlannedCounts ?? null) ? $PlannedCounts : []) as $impEv => $impN) {
    if ((int) $impEv > 0 && (int) $impN > 0) {
        $impPlanned[(string) (int) $impEv] = (int) $impN;
    }
}
$impPlanSizes = 0;
if ($impPlan !== null) {
    foreach ((array) ($impPlan['Sizes'] ?? []) as $impSz) {
        $impPlanSizes += (is_array($impSz) ? (string) ($impSz['Key'] ?? '') : (string) $impSz) !== '' ? 1 : 0;
    }
}
// With a plan the lead (and the row's one primary) is "Attach all sizes this post
// needs" when it needs more than one size, else "Attach to plan" (Plan Ruling P21).
// Opened from "Replace" it is always "Attach to plan": a replace swaps one image.
$impPlanLeadAll = $impPlanSizes > 1 && (int) ($impPlan['ReplaceAssetId'] ?? 0) === 0;
$impConfig = [
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'scopeName'  => (string) $ImpScope['name'],
    'photo'      => $impPhoto === null ? null : [
        'PhotoId'        => (int) $impPhoto['PhotoId'],
        'Title'          => (string) $impPhoto['Title'],
        'Description'    => (string) ($impPhoto['Description'] ?? ''),
        'Tags'           => array_values(array_map('strval', (array) ($impPhoto['Tags'] ?? []))),
        'Credit'         => (string) $impPhoto['Credit'],
        'CreditRequired' => (bool) $impPhoto['CreditRequired'],
        'FocalX'         => (float) $impPhoto['FocalX'],
        'FocalY'         => (float) $impPhoto['FocalY'],
        'Width'          => (int) $impPhoto['Width'],
        'Height'         => (int) $impPhoto['Height'],
        'Status'         => (string) $impPhoto['Status'],
    ],
    'badge'      => (string) ($Badge ?? $impPhoenix),
    'wordmark'   => [
        'rank' => (string) ($Wordmark['Rank'] ?? ''),
        'name' => (string) ($Wordmark['Name'] ?? $ImpScope['name']),
    ],
    'phoenix'    => $impPhoenix,
    'events'     => $impIsAmtgard ? null : $impEvents,
    'eventId'    => (int) ($EventId ?? 0),
    'event'      => $impEventFacts,
    'park'       => $impPark,
    'saved'      => $impSaved,
    'savedMissing' => !empty($SavedPost['Missing']),
    'uid'        => (int) ($this->__session->user_id ?? 0),
    'fontsUrl'   => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'uploadUrl'  => UIR . 'Imp/upload/' . $ImpScope['token'],
    'studioUrl'  => UIR . 'Imp/studio/' . $ImpScope['token'],
    'context'    => $impCtx,
    'sizeKey'    => (string) ($SizeKey ?? ''),
    'plan'       => $impPlan,
    'planNew'    => $impPlanNew,
    'planned'    => (object) $impPlanned,
];
?>
    <link rel="stylesheet" href="<?= HTTP_TEMPLATE . 'revised-frontend/style/imp-phone.css?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/style/imp-phone.css') ?>">
    <div class="imp-studio is-starting" id="imp-studio">
        <aside class="imp-strip" aria-label="Photos">
            <div class="imp-search imp-strip-search">
                <i class="fas fa-search" aria-hidden="true"></i>
                <label class="rp-sr-only" for="imp-strip-q">Search photos</label>
                <input type="search" class="imp-input" id="imp-strip-q" placeholder="Search photos" autocomplete="off">
            </div>
            <div class="imp-strip-list" id="imp-strip-list" role="list" aria-label="Photos to post"></div>
            <p class="imp-strip-note" id="imp-strip-note" aria-live="polite" hidden></p>
            <a class="imp-btn imp-btn-secondary imp-btn-sm imp-strip-add" data-imp-guard href="<?= $impH($impConfig['uploadUrl']) ?>"><i class="fas fa-plus" aria-hidden="true"></i><span>Add photos</span></a>
        </aside>

        <section class="imp-stage" aria-label="Post">
            <div class="imp-msg imp-msg-error" id="imp-studio-error" role="alert" hidden></div>
            <div class="imp-brand-bar" id="imp-brand-bar"></div>

            <div class="imp-stage-bar" id="imp-stage-bar" hidden>
                <span class="imp-stage-title" id="imp-stage-title"></span>
                <div class="imp-stage-hist" role="group" aria-label="Edit history">
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="imp-shuffle" data-tip="A new layout, shape and font. Your words and colors stay, and Undo brings the last look back."><i class="fas fa-dice" aria-hidden="true"></i><span>Surprise me</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="imp-undo" aria-keyshortcuts="Control+Z Meta+Z" data-tip="Undo (Ctrl or Cmd + Z)" disabled><i class="fas fa-rotate-left" aria-hidden="true"></i><span class="imp-btn-label">Undo</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="imp-redo" aria-keyshortcuts="Control+Shift+Z Meta+Shift+Z" data-tip="Redo (Shift + Ctrl or Cmd + Z)" disabled><i class="fas fa-rotate-right" aria-hidden="true"></i><span class="imp-btn-label">Redo</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="imp-reset-all" aria-label="Reset all" data-tip="Every size back to the default look. Your words stay, and Undo brings it back."><i class="fas fa-eraser" aria-hidden="true"></i><span class="imp-btn-label">Reset all</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="imp-new-post"><i class="fas fa-file-circle-plus" aria-hidden="true"></i><span>New</span></button>
                    <span class="imp-save-state" id="imp-save-state"></span>
                    <button type="button" class="imp-btn imp-btn-save imp-btn-sm" id="imp-save-post"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save</span></button>
                </div>
            </div>

            <div class="imp-canvas-area" id="imp-canvas-area">
                <div class="imp-canvas-box" id="imp-canvas-box" hidden>
                    <canvas id="imp-canvas" tabindex="0" role="application" aria-roledescription="post editor" aria-label="Post preview"
                            aria-describedby="imp-canvas-hint"></canvas>
                    <div class="imp-title-edit" id="imp-title-edit" contenteditable="true" role="textbox"
                         aria-label="Headline" spellcheck="true" hidden></div>
                    <div class="imp-canvas-busy" id="imp-canvas-busy" hidden><i class="fas fa-spinner" aria-hidden="true"></i></div>
                </div>
                <p class="imp-canvas-hint" id="imp-canvas-hint" hidden><span>Tap the headline to type on it.</span><span class="imp-canvas-hint-keys"> Arrow keys move the photo (Shift for bigger steps), + and &minus; zoom, Enter edits the headline.</span></p>
                <div class="imp-start" id="imp-stage-empty">
                    <div id="imp-start-draft" hidden></div>
                    <div id="imp-start-kinds">
                        <h2 class="imp-start-h" id="imp-start-h" tabindex="-1">What is your post for?</h2>
                        <p class="imp-hint" id="imp-start-sub">Each one starts with the right words and layout. You can add a photo now, later, or not at all.</p>
                        <div class="imp-start-grid" id="imp-start-grid" role="group" aria-labelledby="imp-start-h"></div>
                    </div>
                    <div id="imp-start-pick" hidden>
                        <h2 class="imp-start-h" id="imp-start-pick-h" tabindex="-1"></h2>
                        <div class="imp-pop-list" id="imp-event-list" role="group" aria-labelledby="imp-start-pick-h"></div>
                        <div class="imp-start-acts">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-start-back"><i class="fas fa-arrow-left" aria-hidden="true"></i><span>Back</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-start-type"><span>Type it in myself</span></button>
                        </div>
                    </div>
                    <div id="imp-start-saved" hidden>
                        <h2 class="imp-start-h imp-start-h2" id="imp-saved-h">Your saved posts</h2>
                        <div class="imp-search imp-saved-search" hidden><i class="fas fa-search" aria-hidden="true"></i><label class="rp-sr-only" for="imp-saved-q">Search your saved posts</label><input type="search" class="imp-input" id="imp-saved-q" placeholder="Search your posts" autocomplete="off"></div>
                        <p class="imp-hint" id="imp-saved-none" role="status" hidden>No saved posts match.</p>
                        <div class="imp-saved-list" id="imp-saved-list" role="list" aria-labelledby="imp-saved-h"></div>
                        <button type="button" class="imp-btn imp-btn-secondary imp-saved-more" id="imp-saved-more" hidden><i class="fas fa-chevron-down" aria-hidden="true"></i><span>Show all</span></button>
                    </div>
                </div>
            </div>

            <div class="imp-sizes" id="imp-sizes" role="group" aria-labelledby="imp-sizes-h" hidden>
                <p class="imp-sizes-h" id="imp-sizes-h">Every size</p>
                <div class="imp-sizes-row" id="imp-sizes-row"></div>
                <button type="button" class="imp-sizes-all" id="imp-sizes-all"><i class="fas fa-crop-simple" aria-hidden="true"></i><span>All sizes</span></button>
            </div>

            <section class="imp-caption" id="imp-caption" aria-labelledby="imp-caption-h" hidden>
                <div class="imp-msg imp-msg-ok" id="imp-export-ok" hidden></div>
                <div id="imp-caption-credit">
                    <h2 id="imp-caption-h" class="imp-caption-h">Caption for your post</h2>
                    <p class="imp-hint" id="imp-caption-hint"></p>
                    <div class="imp-caption-row imp-caption-row-top">
                        <textarea class="imp-input imp-alt-text" id="imp-caption-text" rows="7" maxlength="2200" aria-labelledby="imp-caption-h" aria-describedby="imp-caption-hint"></textarea>
                        <button type="button" class="imp-btn imp-btn-secondary" id="imp-caption-copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                    </div>
                    <div class="imp-pop-actions" id="imp-hashtags-help"></div>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="imp-caption-auto" hidden><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Write it again</span></button>
                </div>
                <div class="imp-caption-alt">
                    <h2 id="imp-caption-alt-h" class="imp-caption-h">Picture description (alt text)</h2>
                    <p class="imp-hint">For people who can't see the picture. Copy it and paste it where Facebook, Instagram or another site asks for alt text.</p>
                    <div class="imp-caption-row imp-caption-row-top">
                        <textarea class="imp-input imp-alt-text" id="imp-caption-alt" rows="3" maxlength="1000" aria-labelledby="imp-caption-alt-h"></textarea>
                        <button type="button" class="imp-btn imp-btn-secondary" id="imp-caption-alt-copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                    </div>
                </div>
            </section>
            <p class="rp-sr-only" id="imp-studio-status" role="status" aria-live="polite"></p>
        </section>

        <aside class="imp-toolbar imp-side" id="imp-toolbar" aria-label="Post settings">
            <div class="imp-tools">
                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-words" aria-expanded="false" aria-controls="imp-p-words">
                        <i class="fas fa-pen" aria-hidden="true"></i><span class="imp-tool-name">Words</span><span class="imp-tool-val" id="imp-v-words"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-words" role="group" aria-label="Words" hidden>
                        <p class="imp-pop-title">Words</p>
                        <div class="imp-fields" id="imp-fields">
                            <div class="imp-field" id="imp-fill-row" hidden>
                                <label for="imp-fill-from">Fill in from an event or park day</label>
                                <select class="imp-input" id="imp-fill-from"></select>
                            </div>
                            <div class="imp-field" data-field="eyebrow">
                                <label for="imp-f-eyebrow">Small line above the headline</label>
                                <input type="text" class="imp-input" id="imp-f-eyebrow" maxlength="40" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="rank">
                                <label for="imp-f-rank">Their rank or title</label>
                                <input type="text" class="imp-input" id="imp-f-rank" maxlength="60" placeholder="Sir, Dame, Squire&hellip;" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="title">
                                <label for="imp-f-title" id="imp-f-title-l">Headline</label>
                                <input type="text" class="imp-input" id="imp-f-title" maxlength="240" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="when">
                                <label for="imp-f-when">When</label>
                                <input type="text" class="imp-input" id="imp-f-when" maxlength="60" placeholder="Sat, Jun 14 &middot; Noon" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="date">
                                <label for="imp-f-date" id="imp-f-date-l">Date</label>
                                <input type="date" class="imp-input" id="imp-f-date">
                            </div>
                            <div class="imp-field" data-field="place">
                                <label for="imp-f-place">Where</label>
                                <input type="text" class="imp-input" id="imp-f-place" maxlength="120" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="subtitle">
                                <label for="imp-f-subtitle">Line under it</label>
                                <input type="text" class="imp-input" id="imp-f-subtitle" maxlength="100" autocomplete="off">
                            </div>
                            <div class="imp-field" data-field="award">
                                <label for="imp-f-award">Award</label>
                                <input type="text" class="imp-input" id="imp-f-award" maxlength="80" placeholder="Order of the Warrior" autocomplete="off">
                            </div>
                        </div>
                        <p class="imp-hint" id="imp-words-none" hidden>This layout has no words on the photo. Choose another under Layout to add some.</p>
                        <div id="imp-credit-ctl"></div>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-size" aria-expanded="false" aria-controls="imp-p-size">
                        <i class="fas fa-crop-simple" aria-hidden="true"></i><span class="imp-tool-name">Size</span><span class="imp-tool-val" id="imp-v-size"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-size" role="group" aria-label="Size" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Size</legend>
                            <div class="imp-pop-list" id="imp-size-list"></div>
                        </fieldset>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-layout" aria-expanded="false" aria-controls="imp-p-layout">
                        <i class="fas fa-table-cells-large" aria-hidden="true"></i><span class="imp-tool-name">Layout</span><span class="imp-tool-val" id="imp-v-layout"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-layout" role="group" aria-label="Layout" hidden>
                        <button type="button" class="imp-btn imp-btn-secondary imp-shuffle-phone" id="imp-shuffle-phone" aria-describedby="imp-shuffle-hint"><i class="fas fa-dice" aria-hidden="true"></i><span>Surprise me</span></button>
                        <p class="imp-hint imp-shuffle-phone" id="imp-shuffle-hint">A new layout, shape and font. Your words and colors stay.</p>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Layout</legend>
                            <div class="imp-layout-grid" id="imp-layout-grid"></div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-shape-row" hidden>
                            <legend class="imp-pop-sub">Shape</legend>
                            <div class="imp-layout-grid imp-art-grid" id="imp-shape-list"></div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-edge-row" hidden>
                            <legend class="imp-pop-sub">Edge</legend>
                            <div class="imp-layout-grid imp-art-grid" id="imp-edge-list"></div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-pattern-row" hidden>
                            <legend class="imp-pop-sub">Pattern on the color</legend>
                            <div class="imp-layout-grid imp-art-grid" id="imp-pattern-list"></div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-band-row">
                            <legend class="imp-pop-sub">Banner height</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-band" value="S"><span>Small</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-band" value="M" checked><span>Medium</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-band" value="L"><span>Large</span></label>
                            </div>
                        </fieldset>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-photo" aria-expanded="false" aria-controls="imp-p-photo">
                        <i class="fas fa-image" aria-hidden="true"></i><span class="imp-tool-name">Photo</span><span class="imp-tool-val" id="imp-v-photo"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-photo" role="group" aria-label="Photo" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Photo</legend>
                            <p class="imp-pop-sub" id="imp-fit-h">Fit, for this size</p>
                            <div class="imp-segment" role="radiogroup" aria-labelledby="imp-fit-h">
                                <label class="imp-seg"><input type="radio" name="imp-fit" value="fill" checked><span>Fill</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fit" value="blur"><span>Whole, blurred edges</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fit" value="solid"><span>Whole, color edges</span></label>
                            </div>
                        </fieldset>
                        <p class="imp-hint imp-hint-note" id="imp-fit-hint">Fill crops the photo to the size; drag to move it. The whole-photo fits show all of it, edged with a blur of the photo or the banner color.</p>
                        <div class="imp-pop-actions">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-flip" aria-pressed="false"><i class="fas fa-left-right" aria-hidden="true"></i>Flip</button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-rotate"><i class="fas fa-rotate-right" aria-hidden="true"></i>Rotate 90&deg;</button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-reset-crop"><i class="fas fa-crop-simple" aria-hidden="true"></i>Reset crop</button>
                        </div>
                        <p class="imp-hint imp-hint-note">Flip, rotate and the crop apply to this size only. Rotating starts this size's crop again.</p>
                        <button type="button" class="imp-btn imp-btn-secondary imp-pop-reset" id="imp-photo-off">Post without a photo</button>
                    </div>
                </div>

                <div class="imp-tool imp-tool-gap imp-tool-style">
                    <button type="button" class="imp-tool-btn" id="imp-t-style" aria-expanded="false" aria-controls="imp-style-tools">
                        <i class="fas fa-palette" aria-hidden="true"></i><span class="imp-tool-name">Style</span><span class="imp-tool-back rp-sr-only">Back to all tools</span><span class="imp-tool-val">Your brand, or your own</span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="imp-style-tools" id="imp-style-tools" role="group" aria-label="Style" hidden>
                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-color" aria-expanded="false" aria-controls="imp-p-color">
                        <span class="imp-swatch" id="imp-v-swatch" aria-hidden="true"></span><span class="imp-tool-name"><span class="imp-tool-long">Color</span><span class="imp-tool-short">Color</span></span><span class="imp-tool-val" id="imp-v-color"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-color" role="group" aria-label="Banner color" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Banner color</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="solid" checked><span>Solid</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="tone"><span>Two shades of one color</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="fade"><span>Fade into photo</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="custom"><span>Two colors</span></label>
                            </div>
                        </fieldset>
                        <p class="imp-pop-sub" id="imp-brand-h" hidden>Your brand</p>
                        <div class="imp-swatches" id="imp-brand-sw" role="group" aria-labelledby="imp-brand-h" hidden></div>
                        <p class="imp-pop-sub" id="imp-tinct-h">Heraldry colors</p>
                        <div class="imp-swatches" id="imp-tinctures" role="group" aria-labelledby="imp-tinct-h"></div>
                        <p class="imp-pop-sub" id="imp-herald-h" hidden>From your heraldry</p>
                        <div class="imp-swatches" id="imp-heraldry" role="group" aria-labelledby="imp-herald-h" hidden></div>
                        <div class="imp-pop-row">
                            <label for="imp-c1" id="imp-c1-label">Color</label>
                            <input type="color" class="imp-color" id="imp-c1" value="#14285a">
                        </div>
                        <div class="imp-pop-row" id="imp-c2-row" hidden>
                            <label for="imp-c2">To</label>
                            <input type="color" class="imp-color" id="imp-c2" value="#3a6db5">
                        </div>
                        <fieldset class="imp-fieldset" id="imp-dir-row" hidden>
                            <legend class="imp-pop-sub">Direction</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-dir" value="across" checked><span>&rarr; Across</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-dir" value="diagonal"><span>&searr; Diagonal</span></label>
                            </div>
                        </fieldset>
                        <p class="imp-tinct-warn" id="imp-tinct-warn" role="status" hidden></p>
                        <p class="imp-tinct-warn" id="imp-shield-note" role="status" hidden></p>
                        <p class="imp-tinct-warn" id="imp-clear-note" role="status" hidden></p>
                        <button type="button" class="imp-btn imp-btn-secondary imp-pop-reset" id="imp-color-reset">Back to navy</button>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-font" aria-expanded="false" aria-controls="imp-p-font">
                        <i class="fas fa-font" aria-hidden="true"></i><span class="imp-tool-name">Font</span><span class="imp-tool-val" id="imp-v-font"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-font" role="group" aria-label="Font" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Font</legend>
                            <p class="imp-tinct-warn" id="imp-font-note" role="status" hidden></p>
                            <div class="imp-pop-list" id="imp-font-list"></div>
                        </fieldset>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-shield" aria-expanded="false" aria-controls="imp-p-shield">
                        <i class="fas fa-shield-halved" aria-hidden="true"></i><span class="imp-tool-name">Logo</span><span class="imp-tool-val" id="imp-v-shield"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-shield" role="group" aria-label="Logo" hidden>
                        <p class="imp-pop-title">Logo</p>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-sub">Size</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-sh-size" value="S"><span>Small</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-size" value="M" checked><span>Medium</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-size" value="L"><span>Large</span></label>
                            </div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-sh-mark-row" hidden>
                            <legend class="imp-pop-sub">Which logo</legend>
                            <div class="imp-pop-list" id="imp-sh-mark-list"></div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-sh-place-row">
                            <legend class="imp-pop-sub">Placement</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-sh-place" value="band" checked><span>On the color banner</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-place" value="break"><span>Rising above</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-place" value="corner"><span>Corner</span></label>
                            </div>
                        </fieldset>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-sub">Shape behind the logo</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-sh-back" value="none" checked><span>None</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-back" value="ring"><span>Ring</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-back" value="disc"><span>Circle</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-back" value="plate"><span>Box</span></label>
                            </div>
                        </fieldset>
                        <div class="imp-pop-row" id="imp-sh-color-row" hidden>
                            <label for="imp-sh-color">Color of that shape</label>
                            <input type="color" class="imp-color" id="imp-sh-color" value="#ffffff">
                        </div>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-sub">Shadow</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-sh-shadow" value="off"><span>Off</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-sh-shadow" value="soft"><span>Soft</span></label>
                            </div>
                        </fieldset>
                        <div class="imp-pop-sep"></div>
                        <label class="imp-check"><input type="checkbox" id="imp-show-name" checked><span>Show the group name<span class="imp-wordmark-preview" id="imp-wordmark-preview"></span></span></label>
                        <p class="imp-hint imp-hint-after">Turn it off when the heraldry already carries the name.</p>
                        <div class="imp-pop-actions">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-flip-badge"><i class="fas fa-right-left" aria-hidden="true"></i>Move the logo</button>
                        </div>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-look" aria-expanded="false" aria-controls="imp-p-look">
                        <i class="fas fa-swatchbook" aria-hidden="true"></i><span class="imp-tool-name">Look</span><span class="imp-tool-val" id="imp-v-look"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-look" role="group" aria-label="Look" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Look</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-look" value="none" checked><span>Original</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-look" value="sepia"><span>Sepia</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-look" value="bw"><span>Black &amp; white</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-look" value="tint"><span>One-color wash</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-look" value="duotone"><span>Two-color photo</span></label>
                            </div>
                        </fieldset>
                        <p class="imp-hint imp-hint-note" id="imp-duo-hint" hidden>Shadows take the banner color; highlights a warm off-white.</p>
                        <div id="imp-look-brand" hidden>
                            <p class="imp-pop-sub" id="imp-look-brand-h">Your brand</p>
                            <div class="imp-swatches" id="imp-look-brand-sw" role="group" aria-labelledby="imp-look-brand-h"></div>
                        </div>
                        <div class="imp-pop-row" id="imp-tint-row" hidden>
                            <label for="imp-tint">Wash color</label>
                            <input type="color" class="imp-color" id="imp-tint" value="#3a6db5">
                        </div>
                        <div class="imp-range" id="imp-strength-row" hidden>
                            <label for="imp-strength">Strength <output id="imp-strength-out" for="imp-strength">100%</output></label>
                            <input type="range" id="imp-strength" min="0" max="100" step="1" value="100">
                        </div>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-sub">Shade behind the words</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-scrim" value="auto" checked><span>Auto</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-scrim" value="off"><span>Off</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-scrim" value="bottom"><span>Bottom</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-scrim" value="top"><span>Top</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-scrim" value="full"><span>Full</span></label>
                            </div>
                        </fieldset>
                        <p class="imp-hint imp-hint-note">Auto darkens the bottom only when the words sit right on the photo.</p>
                        <div class="imp-range" id="imp-scrim-row">
                            <label for="imp-scrim-amt">How dark <output id="imp-scrim-out" for="imp-scrim-amt">45%</output></label>
                            <input type="range" id="imp-scrim-amt" min="0" max="80" step="1" value="45">
                        </div>
                        <div class="imp-range">
                            <label for="imp-vignette">Darken the edges <output id="imp-vignette-out" for="imp-vignette">0%</output></label>
                            <input type="range" id="imp-vignette" min="0" max="100" step="1" value="0">
                        </div>
                        <div class="imp-range">
                            <label for="imp-warmth">Warmth <output id="imp-warmth-out" for="imp-warmth">0</output></label>
                            <input type="range" id="imp-warmth" min="-50" max="50" step="1" value="0">
                        </div>
                        <div class="imp-range">
                            <label for="imp-sat">Saturation <output id="imp-sat-out" for="imp-sat">0</output></label>
                            <input type="range" id="imp-sat" min="-100" max="100" step="1" value="0">
                        </div>
                        <div class="imp-range">
                            <label for="imp-bright">Brightness <output id="imp-bright-out" for="imp-bright">0</output></label>
                            <input type="range" id="imp-bright" min="-50" max="50" step="1" value="0">
                        </div>
                        <div class="imp-range">
                            <label for="imp-contrast">Contrast <output id="imp-contrast-out" for="imp-contrast">0</output></label>
                            <input type="range" id="imp-contrast" min="-50" max="50" step="1" value="0">
                        </div>
                        <button type="button" class="imp-btn imp-btn-secondary imp-pop-reset" id="imp-look-reset">Reset the look</button>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-border" aria-expanded="false" aria-controls="imp-p-border">
                        <i class="far fa-square" aria-hidden="true"></i><span class="imp-tool-name">Border</span><span class="imp-tool-val" id="imp-v-border"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-border" role="group" aria-label="Border" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Border</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-border" value="none" checked><span>None</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-border" value="keyline"><span>Thin line</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-border" value="double"><span>Double line</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-border" value="mat"><span>Wide edge</span></label>
                            </div>
                        </fieldset>
                        <fieldset class="imp-fieldset" id="imp-border-color-row" hidden>
                            <legend class="imp-pop-sub">Color</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-border-color" value="banner" checked><span>Banner color</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-border-color" value="white"><span>White</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-border-color" value="black"><span>Black</span></label>
                            </div>
                        </fieldset>
                    </div>
                </div>

                </div>

                <div class="imp-tool imp-tool-gap">
                    <button type="button" class="imp-tool-btn" id="imp-t-alt" aria-expanded="false" aria-controls="imp-p-alt">
                        <i class="fas fa-universal-access" aria-hidden="true"></i><span class="imp-tool-name"><span class="imp-tool-long">Picture description</span><span class="imp-tool-short">Describe</span></span><span class="imp-tool-val" id="imp-v-alt"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-alt" role="group" aria-label="Picture description" hidden>
                        <label class="imp-pop-title" for="imp-alt">Picture description (alt text)</label>
                        <p class="imp-hint">Read aloud to people who can't see the picture: what the photo shows, then the words on it. Edit it, then copy it and paste it where the site asks for alt text.</p>
                        <textarea class="imp-input imp-alt-text" id="imp-alt" rows="6" maxlength="1000"></textarea>
                        <div class="imp-pop-actions">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-alt-copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-alt-auto" disabled><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Write it again</span></button>
                        </div>
                    </div>
                </div>

            </div>

            <?php /* The export row. Download is its one primary button. At 600px and under
                     the row is: an optional full-width lead button (.imp-exports-lead),
                     Download, and the in-page More disclosure holding the list; above 600px
                     the list's items sit in the row and More is hidden (Plan Ruling P21). */ ?>
            <div class="imp-exports">
                <?php if ($impPlan !== null) : /* the attach lead; shown by imp-studio.js when the plan context can attach */ ?>
                    <?php if ($impPlanLeadAll) : ?>
                <button type="button" class="imp-btn imp-btn-primary imp-exports-lead" id="imp-plan-attach-all" hidden><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach all sizes this post needs</span></button>
                    <?php else : ?>
                <button type="button" class="imp-btn imp-btn-primary imp-exports-lead" id="imp-plan-attach" hidden><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach to plan</span></button>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-plan-attach-all" hidden><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach all sizes this post needs</span></button>
                    <?php endif; ?>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-dl"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></button>
                <?php else : ?>
                <button type="button" class="imp-btn imp-btn-primary" id="imp-dl"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></button>
                <?php endif; ?>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-exports-more" aria-expanded="false" aria-controls="imp-exports-more-list"><i class="fas fa-ellipsis" aria-hidden="true"></i><span>More</span><i class="fas fa-chevron-down imp-exports-more-chev" aria-hidden="true"></i></button>
                <div class="imp-exports-more-list" id="imp-exports-more-list">
                    <?php if ($impPlanLeadAll) : /* the other attach button: the current size only */ ?>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-plan-attach" hidden><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach to plan</span></button>
                    <?php endif; ?>
                    <?php if ($impPlanNew !== null) : ?>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-plan-add" data-tip="Puts this image and its caption on the Planner as a draft"><i class="fas fa-calendar-plus" aria-hidden="true"></i><span>Add to the plan</span></button>
                    <?php endif; ?>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-dl-all" aria-label="Download all sizes" aria-describedby="imp-dl-all-hint"><i class="fas fa-file-zipper" aria-hidden="true"></i><span class="imp-tool-long">Download all sizes</span><span class="imp-tool-short" aria-hidden="true">All sizes</span></button>
                    <p class="imp-export-hint" id="imp-dl-all-hint"></p>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-share" hidden><i class="fas fa-share-nodes" aria-hidden="true"></i><span>Share</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-share-now" hidden><i class="fas fa-paper-plane" aria-hidden="true"></i><span>Share now</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-copy-caption" id="imp-copy-caption" hidden><i class="fas fa-copy" aria-hidden="true"></i><span>Copy caption</span></button>
                    <?php /* Shown by imp-studio.js when Print Studio is reachable (ImpShell.url('print') is not ''). */ ?>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-make-flyer" hidden><i class="fas fa-print" aria-hidden="true"></i><span>Make a flyer from this</span></button>
                </div>
                <p class="imp-export-note" id="imp-profile-note" hidden></p>
                <?php if ($impPlan !== null || $impPlanNew !== null) : /* ImpPlanLink.done(): "Attached to {Title}" and "Back to the plan" */ ?>
                <p class="imp-export-note imp-plan-done" id="imp-plan-done" role="status" hidden></p>
                <?php endif; ?>
            </div>
        </aside>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<?php /* The house date picker (Flatpickr, altInput) for the Date field; same CDN pair as the other revised-frontend pages. */ ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="<?= $impJs('imp/imp-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-post-words.js') ?>"></script>
<script src="<?= $impJs('imp/imp-post-art.js') ?>"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<?php if (!is_array($ImpBrand ?? null)) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $impJs('imp/imp-brand-core.js') ?>"></script>
<?php endif; ?>
<script src="<?= $impJs('imp/imp-studio-brand.js') ?>"></script>
<script src="<?= $impJs('imp/imp-handoff.js') ?>"></script>
<?php if ($impPlan !== null || $impPlanNew !== null) : ?>
<script src="<?= $impJs('imp/imp-plan-link.js') ?>"></script>
<?php endif; ?>
<script src="<?= $impJs('imp/imp-phone.js') ?>"></script>
<script src="<?= $impJs('imp/imp-file.js') ?>"></script>
<script src="<?= $impJs('imp/imp-studio.js') ?>"></script>
