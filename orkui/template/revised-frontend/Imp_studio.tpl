<?php
/**
 * IMP post studio (Controller_Imp::studio).
 *
 * One on-canvas editor: a filmstrip of the library at the left, the canvas in
 * the middle, and the editing tools in a sticky right sidebar (Size, Look,
 * Frame, Font, Banner color and, for kingdoms and parks, "Make a post for…",
 * each opening in place, one at a time) with Download, Download all sizes and
 * Share pinned at its foot. Under 960px the filmstrip folds into a row above
 * the canvas; on a phone the sidebar becomes a bottom sheet. imp-studio.js
 * draws everything; this template is the frame and the tool panels.
 *
 * Page data: $Photo (ImpPhoto::get payload or null), $EventId, $Badge
 * (root-relative heraldry URL), $UpcomingEvents ([{id, name, date}]).
 */
$impTab = 'studio';
include __DIR__ . '/Imp_header.tpl';

$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$impPhoto = is_array($Photo ?? null) ? $Photo : null;
$impEvents = is_array($UpcomingEvents ?? null) ? $UpcomingEvents : [];
$impIsAmtgard = (int) $ImpScope['kingdom_id'] === 0 && (int) $ImpScope['park_id'] === 0;
$impPhoenix = (string) parse_url(HTTP_ASSETS . 'images/clippy_large.png', PHP_URL_PATH);
$impConfig = [
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'scopeName'  => (string) $ImpScope['name'],
    'photo'      => $impPhoto === null ? null : [
        'PhotoId'        => (int) $impPhoto['PhotoId'],
        'Title'          => (string) $impPhoto['Title'],
        'Credit'         => (string) $impPhoto['Credit'],
        'CreditRequired' => (bool) $impPhoto['CreditRequired'],
        'FocalX'         => (float) $impPhoto['FocalX'],
        'FocalY'         => (float) $impPhoto['FocalY'],
        'Width'          => (int) $impPhoto['Width'],
        'Height'         => (int) $impPhoto['Height'],
        'Status'         => (string) $impPhoto['Status'],
    ],
    'badge'      => (string) ($Badge ?? $impPhoenix),
    'phoenix'    => $impPhoenix,
    'events'     => $impIsAmtgard ? null : $impEvents,
    'eventId'    => (int) ($EventId ?? 0),
    'fontsUrl'   => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'uploadUrl'  => UIR . 'Imp/upload/' . $ImpScope['token'],
    'studioUrl'  => UIR . 'Imp/studio/' . $ImpScope['token'],
];
?>
    <div class="imp-studio" id="imp-studio">
        <aside class="imp-strip" aria-label="Photos">
            <div class="imp-search imp-strip-search">
                <i class="fas fa-search" aria-hidden="true"></i>
                <label class="imp-sr" for="imp-strip-q">Search photos</label>
                <input type="search" class="imp-input" id="imp-strip-q" placeholder="Search photos" autocomplete="off">
            </div>
            <div class="imp-strip-list" id="imp-strip-list" role="list" aria-label="Photos to post"></div>
            <p class="imp-strip-note" id="imp-strip-note" aria-live="polite" hidden></p>
        </aside>

        <section class="imp-stage" aria-label="Post">
            <div class="imp-msg imp-msg-error" id="imp-studio-error" role="alert" hidden></div>

            <div class="imp-canvas-area" id="imp-canvas-area">
                <div class="imp-canvas-box" id="imp-canvas-box" hidden>
                    <canvas id="imp-canvas" tabindex="0" role="img" aria-label="Post preview"
                            aria-describedby="imp-canvas-hint"></canvas>
                    <div class="imp-title-edit" id="imp-title-edit" contenteditable="true" role="textbox"
                         aria-label="Banner title" spellcheck="true" hidden></div>
                    <div class="imp-canvas-busy" id="imp-canvas-busy" hidden><i class="fas fa-spinner" aria-hidden="true"></i></div>
                </div>
                <p class="imp-canvas-hint" id="imp-canvas-hint" hidden>Drag to move the photo, scroll or pinch to zoom. Tap the title to change it, or the badge to move it to the other side.</p>
                <div class="imp-empty" id="imp-stage-empty">
                    <i class="fas fa-image" aria-hidden="true"></i>
                    <p>Pick a photo from the strip to start your post.</p>
                </div>
            </div>

            <section class="imp-caption" id="imp-caption" aria-labelledby="imp-caption-h" hidden>
                <h2 id="imp-caption-h" class="imp-caption-h">Caption for your post</h2>
                <p class="imp-hint">Paste it with the image so the photographer is credited.</p>
                <div class="imp-caption-row">
                    <input type="text" class="imp-input" id="imp-caption-text" readonly aria-labelledby="imp-caption-h">
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-caption-copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                </div>
            </section>
            <p class="imp-sr" id="imp-studio-status" role="status" aria-live="polite"></p>
        </section>

        <aside class="imp-toolbar imp-side" id="imp-toolbar" aria-label="Post settings">
            <div class="imp-tools">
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
                                <label class="imp-seg"><input type="radio" name="imp-look" value="tint"><span>Tint</span></label>
                            </div>
                        </fieldset>
                        <div class="imp-pop-row" id="imp-tint-row" hidden>
                            <label for="imp-tint">Tint color</label>
                            <input type="color" class="imp-color" id="imp-tint" value="#3a6db5">
                        </div>
                        <div class="imp-range" id="imp-strength-row" hidden>
                            <label for="imp-strength">Strength <output id="imp-strength-out" for="imp-strength">100%</output></label>
                            <input type="range" id="imp-strength" min="0" max="100" step="1" value="100">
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
                    <button type="button" class="imp-tool-btn" id="imp-t-frame" aria-expanded="false" aria-controls="imp-p-frame">
                        <i class="fas fa-panorama" aria-hidden="true"></i><span class="imp-tool-name">Frame</span><span class="imp-tool-val" id="imp-v-frame"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-frame" role="group" aria-label="Frame" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Frame</legend>
                            <label class="imp-check"><input type="radio" name="imp-frame" value="banner_left" checked><span>Banner, badge on the left</span></label>
                            <label class="imp-check"><input type="radio" name="imp-frame" value="banner_crest_right"><span>Banner, crest rising on the right</span></label>
                            <label class="imp-check"><input type="radio" name="imp-frame" value="watermark"><span>Badge watermark</span></label>
                            <label class="imp-check"><input type="radio" name="imp-frame" value="none"><span>No frame</span></label>
                        </fieldset>
                        <div class="imp-pop-sep"></div>
                        <div id="imp-credit-ctl"></div>
                        <div class="imp-pop-actions">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-edit-title"><i class="fas fa-pen" aria-hidden="true"></i>Edit the title</button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-flip-badge"><i class="fas fa-right-left" aria-hidden="true"></i>Move the badge</button>
                        </div>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-font" aria-expanded="false" aria-controls="imp-p-font">
                        <i class="fas fa-font" aria-hidden="true"></i><span class="imp-tool-name">Font</span><span class="imp-tool-val" id="imp-v-font"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-font" role="group" aria-label="Font" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Font</legend>
                            <div class="imp-pop-list" id="imp-font-list"></div>
                        </fieldset>
                    </div>
                </div>

                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-color" aria-expanded="false" aria-controls="imp-p-color">
                        <span class="imp-swatch" id="imp-v-swatch" aria-hidden="true"></span><span class="imp-tool-name"><span class="imp-tool-long">Banner color</span><span class="imp-tool-short">Color</span></span><span class="imp-tool-val" id="imp-v-color"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-color" role="group" aria-label="Banner color" hidden>
                        <fieldset class="imp-fieldset">
                            <legend class="imp-pop-title">Banner color</legend>
                            <div class="imp-segment">
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="solid" checked><span>Solid</span></label>
                                <label class="imp-seg"><input type="radio" name="imp-fill" value="gradient"><span>Gradient</span></label>
                            </div>
                        </fieldset>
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
                        <button type="button" class="imp-btn imp-btn-secondary imp-pop-reset" id="imp-color-reset">Back to navy</button>
                    </div>
                </div>

                <?php if (!$impIsAmtgard): ?>
                <div class="imp-tool">
                    <button type="button" class="imp-tool-btn" id="imp-t-event" aria-expanded="false" aria-controls="imp-p-event">
                        <i class="fas fa-calendar-day" aria-hidden="true"></i><span class="imp-tool-name"><span class="imp-tool-long">Make a post for&hellip;</span><span class="imp-tool-short">Event</span></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                    </button>
                    <div class="imp-pop" id="imp-p-event" role="group" aria-label="Make a post for an event" hidden>
                        <p class="imp-pop-title">Make a post for&hellip;</p>
                        <p class="imp-hint">Puts the event and its date in the banner title.</p>
                        <div class="imp-pop-list" id="imp-event-list"></div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <div class="imp-exports">
                <button type="button" class="imp-btn imp-btn-primary" id="imp-dl"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></button>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-dl-all" aria-label="Download all sizes" aria-describedby="imp-dl-all-hint"><i class="fas fa-file-zipper" aria-hidden="true"></i><span class="imp-tool-long">Download all sizes</span><span class="imp-tool-short" aria-hidden="true">All sizes</span></button>
                <p class="imp-export-hint" id="imp-dl-all-hint"></p>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-share" hidden><i class="fas fa-share-nodes" aria-hidden="true"></i><span>Share</span></button>
            </div>
        </aside>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="<?= $impJs('imp/imp-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-studio.js') ?>"></script>
