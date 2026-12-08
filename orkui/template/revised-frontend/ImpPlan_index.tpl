<?php
/**
 * Planner calendar (Controller_ImpPlan::index, page 'plan'; planner-design
 * §8.1, §8.2; spec §5.7 PL-M1, PL-M4, PL-M5, PL-M12, PL-M15).
 *
 * The shell draws the header, the suite nav and the Planner sub-nav (Plan ·
 * Campaigns · Channels for managers); this page adds no sub-nav and no banner
 * of its own, and shows no no-minors line (nothing here places a photo; the
 * item page does).
 *
 * Regions (ids are the contract for imp-plan-calendar.js):
 *   #imp-plan-status / #imp-plan-error   the page's live messages
 *   #imp-plan-confirm                    the in-page confirm bar (never a native dialog)
 *   toolbar                              Prev / Today / Next, the period label, the view
 *                                        switch (Month · Week · List), the roll-up toggle
 *                                        #imp-plan-rollup and the Group filter (only where
 *                                        the scope has children), Add an item, Print, CSV
 *   #imp-plan-filters                    the list view's filters and bulk "Add to campaign"
 *   #imp-plan-upnext                     "Up next": yours, nobody's, waiting for an OK
 *   onboarding / no-channels cards       server-rendered, when they apply
 *   #imp-plan-cal                        the calendar (month grid, week, or list table)
 *   #imp-plan-agenda                     the selected day's agenda (phone month view)
 *   #imp-plan-anchor                     the event side sheet: facts, Plan promotion,
 *                                        Shift N items, Skip remaining, cancellation notice
 *   #imp-plan-day                        the day sheet ("+N more", Enter on a day)
 *   #imp-plan-menu                       the chip menu (statuses, Mark posted, Move to…,
 *                                        Open, Duplicate to next week)
 *
 * Data: the shell data of ImpPage::impGate() and $PlanBoot (Controller_ImpPlan::
 * index: Token, View, Date, From, To, Rollup, CanRollup, Calendar, UpNext,
 * Settings, Channels, People, Campaigns, Platforms, Onboarding, Anchor,
 * AnchorPanel, Promote, NewItem, OpenItem, Filters, IsManager, Uid, Modules).
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, plan: null,
 * planner: {view, date, from, to, rollup, canRollup, anchor, anchorPanel,
 * promote, newItem, openItem, token, isManager, uid, channels, itemUrl, tz,
 * calendar, upNext, settings, people, campaigns, filters, modules,
 * channelsUrl, campaignsUrl}}. Script-safe: JSON_HEX_TAG and invalid UTF-8
 * substituted. `view` is '' when the URL named none: the script picks List
 * under 768px and Month otherwise.
 */
$impShowRule = false;
include __DIR__ . '/Imp_header.tpl';

$plH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// Cache-busted asset URLs; a file not on disk still gets its tag (v=0).
$plJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$plCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$plFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$plScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$plToken = (string) ($plScope['token'] ?? 'a');
$plRole = (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member';
$plBoot = is_array($PlanBoot ?? null) ? $PlanBoot : [];
$plArr = static fn ($v): array => is_array($v) ? $v : [];

$plView = in_array((string) ($plBoot['View'] ?? ''), ['month', 'week', 'list'], true) ? (string) $plBoot['View'] : '';
$plDate = (string) ($plBoot['Date'] ?? date('Y-m-d'));
$plCanRollup = !empty($plBoot['CanRollup']);
$plRollup = $plCanRollup && !empty($plBoot['Rollup']);
$plIsManager = !empty($plBoot['IsManager']) || $plRole === 'manager';
$plLevel = (int) ($plScope['park_id'] ?? 0) > 0 ? 'park' : ((int) ($plScope['kingdom_id'] ?? 0) > 0 ? 'kingdom' : 'amtgard');
$plRollupLabel = $plLevel === 'amtgard' ? 'Include kingdoms' : 'Include our parks';
$plChannels = array_values(array_filter($plArr($plBoot['Channels'] ?? null), static fn ($c): bool => is_array($c) && ($c['Active'] ?? true)));
$plItemUrl = UIR . 'ImpPlan/item/' . $plToken;

// Sibling Planner pages come from the shell's sub-nav (never a hardcoded route).
$plSubnav = is_array($ImpShell ?? null) && is_array($ImpShell['Subnav'] ?? null) ? $ImpShell['Subnav'] : [];
$plPageUrl = static function (string $key) use ($plSubnav): string {
    foreach ($plSubnav as $row) {
        if (is_array($row) && (string) ($row['key'] ?? '') === $key && (string) ($row['route'] ?? '') !== '') {
            return UIR . (string) $row['route'];
        }
    }
    return '';
};

$plConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $plToken,
    'scopeName' => (string) ($plScope['name'] ?? ''),
    'role' => $plRole,
    'plan' => null,
    'planner' => [
        'view' => $plView,
        'date' => $plDate,
        'from' => (string) ($plBoot['From'] ?? ''),
        'to' => (string) ($plBoot['To'] ?? ''),
        'rollup' => $plRollup,
        'canRollup' => $plCanRollup,
        'anchor' => (int) ($plBoot['Anchor'] ?? 0),
        'anchorPanel' => is_array($plBoot['AnchorPanel'] ?? null) ? $plBoot['AnchorPanel'] : null,
        'promote' => !empty($plBoot['Promote']),
        'newItem' => !empty($plBoot['NewItem']),
        'openItem' => (int) ($plBoot['OpenItem'] ?? 0),
        'token' => $plToken,
        'isManager' => $plIsManager,
        'uid' => (int) ($plBoot['Uid'] ?? 0),
        'channels' => $plChannels,
        'itemUrl' => $plItemUrl,
        'tz' => date_default_timezone_get(),
        'calendar' => is_array($plBoot['Calendar'] ?? null) ? $plBoot['Calendar'] : null,
        'upNext' => is_array($plBoot['UpNext'] ?? null) ? $plBoot['UpNext'] : null,
        'settings' => is_array($plBoot['Settings'] ?? null) ? $plBoot['Settings'] : null,
        'people' => $plArr($plBoot['People'] ?? null),
        'campaigns' => $plArr($plBoot['Campaigns'] ?? null),
        'filters' => $plArr($plBoot['Filters'] ?? null),
        'modules' => (object) $plArr($plBoot['Modules'] ?? null),
        'channelsUrl' => $plIsManager ? $plPageUrl('channels') : '',
        'campaignsUrl' => $plPageUrl('campaigns'),
    ],
];

$plOnboarding = is_array($plBoot['Onboarding'] ?? null) ? $plArr($plBoot['Onboarding']['Events'] ?? null) : [];
$plFmtDay = static function (string $dt): string {
    $ts = strtotime(substr($dt, 0, 10));
    return $ts === false ? '' : date('D, M j', $ts);
};
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= $plH($plCss('revised-frontend/style/imp-plan.css')) ?>">

    <div class="impl" id="impl-root" data-level="<?= $plH($plLevel) ?>">
        <div class="imp-msg imp-msg-ok impl-msg" id="imp-plan-status" role="status" aria-live="polite" hidden></div>
        <div class="imp-msg imp-msg-error impl-msg" id="imp-plan-error" role="alert" hidden></div>

        <div class="impl-confirm" id="imp-plan-confirm" role="alertdialog" aria-modal="false" aria-labelledby="imp-plan-confirm-text" hidden>
            <p id="imp-plan-confirm-text"></p>
            <div class="impl-actions">
                <button type="button" class="imp-btn imp-btn-danger impl-btn" id="imp-plan-confirm-yes">Delete</button>
                <button type="button" class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-confirm-no">Keep</button>
            </div>
        </div>

        <div class="impl-toolbar" role="toolbar" aria-label="Calendar controls">
            <div class="impl-period">
                <button type="button" class="imp-btn imp-btn-secondary impl-btn impl-icon-btn" id="imp-plan-prev" aria-label="Previous" data-tip="Previous"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
                <button type="button" class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-today">Today</button>
                <button type="button" class="imp-btn imp-btn-secondary impl-btn impl-icon-btn" id="imp-plan-next" aria-label="Next" data-tip="Next"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
                <h2 class="impl-label" id="imp-plan-label" aria-live="polite"></h2>
            </div>
            <div class="impl-views" role="group" aria-label="Calendar view">
                <button type="button" class="impl-view" data-view="month" aria-pressed="false"><i class="fas fa-calendar" aria-hidden="true"></i><span>Month</span></button>
                <button type="button" class="impl-view" data-view="week" aria-pressed="false"><i class="fas fa-calendar-week" aria-hidden="true"></i><span>Week</span></button>
                <button type="button" class="impl-view" data-view="list" aria-pressed="false"><i class="fas fa-list" aria-hidden="true"></i><span>List</span></button>
            </div>
            <?php if ($plCanRollup) : ?>
                <div class="impl-rollup-row">
                    <label class="impl-check">
                        <input type="checkbox" id="imp-plan-rollup"<?= $plRollup ? ' checked' : '' ?>>
                        <span><?= $plH($plRollupLabel) ?></span>
                    </label>
                    <label class="impl-field impl-group" id="imp-plan-group-wrap"<?= $plRollup ? '' : ' hidden' ?>>
                        <span>Group</span>
                        <select class="imp-input" id="imp-plan-group"><option value="">Every group</option></select>
                    </label>
                </div>
            <?php endif; ?>
            <div class="impl-actions impl-toolbar-actions">
                <a class="imp-btn imp-btn-primary impl-btn" id="imp-plan-add" href="<?= $plH($plItemUrl . '&new=1') ?>"><i class="fas fa-plus" aria-hidden="true"></i><span>Add an item</span></a>
                <button type="button" class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-print" data-tip="Print this view"><i class="fas fa-print" aria-hidden="true"></i><span>Print</span></button>
                <button type="button" class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-csv" data-tip="Download this view as a spreadsheet (CSV)"><i class="fas fa-file-csv" aria-hidden="true"></i><span>CSV</span></button>
            </div>
        </div>

        <div class="impl-filters" id="imp-plan-filters" hidden>
            <label class="impl-field"><span>Status</span><select class="imp-input" id="imp-plan-f-status"></select></label>
            <label class="impl-field"><span>Type</span><select class="imp-input" id="imp-plan-f-type"></select></label>
            <label class="impl-field"><span>Channel</span><select class="imp-input" id="imp-plan-f-channel"></select></label>
            <label class="impl-field"><span>Assigned to</span><select class="imp-input" id="imp-plan-f-assignee"></select></label>
            <label class="impl-field"><span>Campaign</span><select class="imp-input" id="imp-plan-f-campaign"></select></label>
            <div class="impl-bulk" id="imp-plan-bulk" hidden>
                <span class="impl-bulk-n" id="imp-plan-bulk-n" aria-live="polite"></span>
                <label class="impl-field"><span>Add to campaign</span><select class="imp-input" id="imp-plan-bulk-campaign"></select></label>
                <button type="button" class="imp-btn imp-btn-primary impl-btn" id="imp-plan-bulk-go">Add to campaign</button>
            </div>
        </div>

        <?php if ($plOnboarding !== []) : ?>
            <section class="imp-section impl-card impl-onboarding" id="imp-plan-onboarding" aria-labelledby="imp-plan-onboarding-title">
                <h2 id="imp-plan-onboarding-title"><i class="fas fa-seedling" aria-hidden="true"></i> Get started: your events are coming up</h2>
                <p class="impl-lede">Nothing is planned yet. Pick an event and the Planner suggests a promotion timeline you can tick through.</p>
                <ul class="impl-onboarding-list">
                    <?php foreach (array_slice($plOnboarding, 0, 5) as $plEv) : ?>
                        <?php if (!is_array($plEv)) {
                            continue;
                        } ?>
                        <li>
                            <span class="impl-onboarding-name"><strong><?= $plH($plEv['Name'] ?? '') ?></strong> · <?= $plH($plFmtDay((string) ($plEv['Start'] ?? ''))) ?></span>
                            <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="promote" data-detail="<?= (int) ($plEv['DetailId'] ?? 0) ?>"><i class="fas fa-bullhorn" aria-hidden="true"></i><span>Plan promotion</span></button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($plChannels === []) : ?>
            <section class="imp-section impl-card impl-nochannels" id="imp-plan-nochannels">
                <?php if ($plIsManager && $plConfig['planner']['channelsUrl'] !== '') : ?>
                    <p><i class="fas fa-share-nodes" aria-hidden="true"></i> Add the places your group posts (your Facebook group, Instagram, Discord…) so the plan can say where each post goes.</p>
                    <a class="imp-btn imp-btn-primary impl-btn" data-imp-guard href="<?= $plH($plConfig['planner']['channelsUrl']) ?>"><i class="fas fa-plus" aria-hidden="true"></i><span>Add channels</span></a>
                <?php else : ?>
                    <p><i class="fas fa-share-nodes" aria-hidden="true"></i> No channels yet — ask an officer to add your group's accounts. You can still plan.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="impl-layout">
            <div class="impl-main">
                <div class="impl-empty" id="imp-plan-empty" hidden></div>
                <p class="impl-note" id="imp-plan-truncated" hidden>This range has more items than the calendar can show. Narrow it with the week view or the list filters.</p>
                <div class="impl-cadence" id="imp-plan-cadence" hidden></div>
                <div class="impl-cal" id="imp-plan-cal" aria-busy="true">
                    <p class="impl-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading the plan…</p>
                </div>
                <section class="impl-agenda" id="imp-plan-agenda" aria-live="polite" aria-label="The selected day"></section>
            </div>

            <aside class="imp-section impl-upnext" id="imp-plan-upnext" aria-labelledby="imp-plan-upnext-title">
                <h2 id="imp-plan-upnext-title"><i class="fas fa-list-check" aria-hidden="true"></i> Up next</h2>
                <div id="imp-plan-upnext-body"></div>
            </aside>
        </div>

        <aside class="impl-sheet" id="imp-plan-anchor" role="dialog" aria-modal="false" aria-labelledby="imp-plan-anchor-title" hidden>
            <div class="impl-sheet-head">
                <h2 id="imp-plan-anchor-title">Event</h2>
                <button type="button" class="impl-sheet-close" data-act="close-sheet" aria-label="Close the event panel"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="impl-sheet-body" id="imp-plan-anchor-body"></div>
        </aside>

        <aside class="impl-sheet" id="imp-plan-day" role="dialog" aria-modal="false" aria-labelledby="imp-plan-day-title" hidden>
            <div class="impl-sheet-head">
                <h2 id="imp-plan-day-title">Day</h2>
                <button type="button" class="impl-sheet-close" data-act="close-sheet" aria-label="Close the day panel"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="impl-sheet-body" id="imp-plan-day-body"></div>
        </aside>

        <div class="impl-menu" id="imp-plan-menu" role="menu" aria-label="Item actions" hidden></div>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($plConfig, $plFlags) ?: 'null') ?>;</script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $plH($plJs('revised.js')) ?>"></script>
<script src="<?= $plH($plJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $plH($plJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $plH($plJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $plH($plJs('imp/imp-plan-calendar.js')) ?>"></script>
