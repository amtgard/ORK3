<?php
/**
 * IMP photo library (Controller_Imp::index).
 *
 * The grid, filters and the inline detail panel are drawn by imp-library.js
 * from ImpAjax search/photo; this template is the frame. &photo={id} in the
 * URL opens that photo's panel on load (the upload page lands here), and
 * &reports=1 opens My reports (ImpConfig.reportsOpen). imp-press-library.js
 * adds the Press block (Press Use, Add to press kit) to the photo panel.
 */
// The header's one action is Upload; My reports is the small link under the filters
// (imp-library.js opens #imp-myreports in place; &reports=1 opens it on load).
$impHeaderActions = empty($ImpScope['enabled']) ? '' : '<a class="imp-btn imp-btn-primary imp-header-btn" href="'
    . htmlspecialchars(UIR . 'Imp/upload/' . $ImpScope['token'], ENT_QUOTES, 'UTF-8')
    . '"><i class="fas fa-upload" aria-hidden="true"></i><span class="imp-header-btn-label">Upload</span></a>';
include __DIR__ . '/Imp_header.tpl';

$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$impConfig = [
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'scopeName'  => (string) $ImpScope['name'],
    'role'       => (string) $ImpRole,
    'isAdmin'    => !empty($ImpIsAdmin),
    'releaseUrl' => UIR . 'Imp/release',
    // '' while Marketing is off (an ORK admin looking after the photos): nothing new goes in.
    'uploadUrl'  => empty($ImpScope['enabled']) ? '' : UIR . 'Imp/upload/' . $ImpScope['token'],
    'studioUrl'  => UIR . 'Imp/studio/' . $ImpScope['token'],
    'libraryUrl' => UIR . 'Imp/index/' . $ImpScope['token'],
    'downloadUrl' => UIR . 'Imp/download/',
    'reportsOpen' => !empty($_GET['reports']),
];
?>
    <section class="imp-myreports" id="imp-myreports" aria-labelledby="imp-myreports-title" hidden>
        <h2 id="imp-myreports-title">Photos I reported</h2>
        <div id="imp-myreports-body"><p class="imp-muted">Loading your reports&hellip;</p></div>
    </section>

    <div class="rp-body imp-lib">
        <button type="button" class="imp-btn imp-btn-secondary imp-filters-toggle" id="imp-filters-toggle"
                aria-expanded="false" aria-controls="imp-filters">
            <i class="fas fa-sliders" aria-hidden="true"></i>Filters<span class="imp-filters-n" id="imp-filters-n"></span>
        </button>
        <aside class="rp-sidebar imp-filters" id="imp-filters" aria-label="Filters">
            <div class="rp-filter-card">
                <div class="rp-filter-card-header"><i class="fas fa-filter" aria-hidden="true"></i>Filters</div>
                <div class="rp-filter-card-body">
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">Tags</div>
                        <label class="rp-sr-only" for="imp-filter-tags">Filter by tag</label>
                        <input type="text" id="imp-filter-tags" placeholder="Type a tag&hellip;">
                        <p class="imp-hint">Photos must have every tag you pick.</p>
                    </div>
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">People</div>
                        <label class="rp-sr-only" for="imp-filter-people">Filter by the players in the photo</label>
                        <input type="text" id="imp-filter-people" placeholder="Type a player&rsquo;s persona">
                    </div>
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">Shape</div>
                        <fieldset class="imp-segment imp-segment-2">
                            <legend class="rp-sr-only">Shape</legend>
                            <label class="imp-seg"><input type="radio" name="imp-shape" value="" checked><span>Any shape</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-shape" value="landscape"><span>Landscape</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-shape" value="portrait"><span>Portrait</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-shape" value="square"><span>Square</span></label>
                        </fieldset>
                    </div>
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">Photographer’s credit</div>
                        <fieldset class="imp-segment imp-segment-3">
                            <legend class="rp-sr-only">Photographer’s credit</legend>
                            <label class="imp-seg"><input type="radio" name="imp-credit" value="" checked><span>Any</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-credit" value="required"><span>Must be shown</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-credit" value="optional"><span>Optional</span></label>
                        </fieldset>
                    </div>
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">Uploaded by</div>
                        <fieldset class="imp-segment imp-segment-2">
                            <legend class="rp-sr-only">Owner level</legend>
                            <label class="imp-seg"><input type="radio" name="imp-level" value="" checked><span>Any group</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-level" value="amtgard"><span>Amtgard</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-level" value="kingdom"><span>Kingdoms</span></label>
                            <label class="imp-seg"><input type="radio" name="imp-level" value="park"><span>Parks</span></label>
                        </fieldset>
                        <label class="imp-check imp-check-mine">
                            <input type="checkbox" id="imp-filter-mine">
                            <span>Only photos I uploaded</span>
                        </label>
                    </div>
                    <div class="imp-filter-group">
                        <div class="imp-label" aria-hidden="true">News media</div>
                        <label class="imp-check imp-check-mine">
                            <input type="checkbox" id="imp-filter-press">
                            <span>News media may use it</span>
                        </label>
                        <p class="imp-hint">Newspapers, TV and websites. The person who uploaded the photo agreed.</p>
                    </div>
                </div>
            </div>
            <a class="imp-link imp-reports-link" data-imp-page="reports" href="<?= $impH(UIR . 'Imp/index/' . $ImpScope['token'] . '&reports=1') ?>">Photos I reported</a>
        </aside>

        <section class="rp-table-area" aria-label="Photos">
            <div class="imp-lib-bar">
                <div class="imp-search">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <label class="rp-sr-only" for="imp-q">Search photos</label>
                    <input type="search" class="imp-input" id="imp-q" placeholder="Search titles, people, tags and credits" autocomplete="off">
                </div>
                <div class="imp-results-bar">
                    <span class="imp-count" id="imp-count" aria-live="polite"></span>
                    <button type="button" class="imp-btn imp-btn-link" id="imp-clear" hidden>Clear filters</button>
                    <label class="rp-sr-only" for="imp-sort">Sort by</label>
                    <select class="imp-input imp-sort" id="imp-sort">
                        <option value="">Newest first</option>
                        <option value="oldest">Oldest first</option>
                        <option value="title">Title A to Z</option>
                    </select>
                    <button type="button" class="imp-btn imp-btn-secondary" id="imp-select" aria-pressed="false">Select</button>
                </div>
            </div>
            <section class="imp-albums" id="imp-albums" aria-labelledby="imp-albums-h" hidden>
                <div class="imp-albums-head">
                    <h2 id="imp-albums-h">Albums</h2>
                    <button type="button" class="imp-btn imp-btn-link" id="imp-albums-all" aria-expanded="false" aria-controls="imp-albums-list" hidden></button>
                </div>
                <ul class="imp-albums-list" id="imp-albums-list"></ul>
            </section>
            <div class="imp-album-head" id="imp-album-head" hidden></div>
            <div class="imp-msg imp-msg-error" id="imp-lib-error" role="alert" hidden></div>
            <div class="imp-msg imp-msg-ok" id="imp-lib-status" role="status" hidden></div>
            <div class="imp-grid" id="imp-grid"></div>
            <div class="imp-empty" id="imp-empty" hidden></div>
            <div class="imp-more" id="imp-more" hidden>
                <button type="button" class="imp-btn imp-btn-secondary" id="imp-more-btn">Load more</button>
            </div>
            <div class="imp-selbar" id="imp-selbar" role="region" aria-label="Selected photos" hidden></div>
        </section>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="<?= $impJs('imp/imp-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-tags.js') ?>"></script>
<script src="<?= $impJs('imp/imp-people.js') ?>"></script>
<script src="<?= $impJs('imp/imp-press-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-press-library.js') ?>"></script>
<script src="<?= $impJs('imp/imp-library.js') ?>"></script>
