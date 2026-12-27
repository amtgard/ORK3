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
 *   #imp-plan-print-head                 the printed page's heading (group · period; print only)
 *   #imp-plan-csv                        a link to ImpPlan/csv/{s}&from=&to= for the period shown
 *   #imp-plan-upnext                     "Up next": yours, nobody's; for managers the sign-off
 *                                        queue #imp-plan-ok ("Waiting for your OK", PL-S7) and,
 *                                        for everyone, the calendar feed #imp-plan-feed (PL-S6)
 *   #imp-plan-onboarding                 getting started (PL-S15), with Put this away
 *   #imp-plan-nochannels                 the no-channels card
 *   #imp-plan-asks                       "From {group}" asks to share (PL-S1): Add to our
 *                                        plan / Dismiss; hidden (not absent) when there are none
 *   #imp-plan-quiet                      quiet groups (PL-S8), only when the roll-up sends them
 *   #imp-plan-cadence                    the cadence hint (PL-S8), drawn by the script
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
 * AnchorPanel, Promote, NewItem, OpenItem, Filters, IsManager, Uid, Modules,
 * Quiet, Feed; Calendar carries Asks and Cadence).
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, plan: null,
 * planner: {view, date, from, to, rollup, canRollup, anchor, anchorPanel,
 * promote, newItem, openItem, token, isManager, uid, channels, itemUrl, tz,
 * calendar, upNext, settings, people, campaigns, filters, modules,
 * channelsUrl, campaignsUrl, csvUrl, quiet, feed}}. `feed` is this group's
 * feed {On, Url}; `quiet` is null unless the roll-up sent it. Script-safe: JSON_HEX_TAG and invalid UTF-8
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

// Second wave (PL-S1, -S6, -S7, -S8, -S13, -S15).
$plCal = is_array($plBoot['Calendar'] ?? null) ? $plBoot['Calendar'] : [];
$plAsks = array_values(array_filter($plArr($plCal['Asks'] ?? null), 'is_array'));
$plUpNext = is_array($plBoot['UpNext'] ?? null) ? $plBoot['UpNext'] : [];
$plAwaiting = array_values(array_filter($plArr($plUpNext['AwaitingOk'] ?? null), 'is_array'));
$plQuiet = $plCanRollup && is_array($plBoot['Quiet'] ?? null) ? $plBoot['Quiet'] : null;
$plFeedAll = is_array($plBoot['Feed'] ?? null) ? $plBoot['Feed'] : [];
$plFeed = is_array($plFeedAll['Scope'] ?? null) ? $plFeedAll['Scope'] : [];
$plFeed = ['On' => !empty($plFeed['On']), 'Url' => (string) ($plFeed['Url'] ?? '')];
if ($plFeed['Url'] === '') {
    $plFeed['On'] = false;
}
// The month being shown (the CSV link's range; the script keeps it in step with the view).
$plMonthTs = strtotime(substr($plDate, 0, 7) . '-01') ?: time();
$plMonthFrom = date('Y-m-01', $plMonthTs);
$plMonthTo = date('Y-m-t', $plMonthTs);
$plCsvBase = UIR . 'ImpPlan/csv/' . $plToken;
$plCsvUrl = $plCsvBase . '&from=' . $plMonthFrom . '&to=' . $plMonthTo;
$plScopeName = (string) ($plScope['name'] ?? '');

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
        'csvUrl' => $plCsvBase,
        'quiet' => $plQuiet,
        'feed' => $plFeed,
    ],
];

$plOnboarding = is_array($plBoot['Onboarding'] ?? null) ? $plArr($plBoot['Onboarding']['Events'] ?? null) : [];
$plFmtDay = static function (string $dt): string {
    $ts = strtotime(substr($dt, 0, 10));
    return $ts === false ? '' : date('D, M j', $ts);
};
$plPlural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

// Asks to share from the scopes above (PL-S1): "From {name}" when they all come from one place.
$plAskFrom = array_values(array_unique(array_map(static fn (array $a): string => (string) ($a['FromName'] ?? ''), $plAsks)));
$plAskMixed = count($plAskFrom) > 1;
$plAskHeading = count($plAskFrom) === 1 && $plAskFrom[0] !== '' ? 'From ' . $plAskFrom[0] : 'From the groups above';

// Sign-off (PL-S7), managers only.
$plOkCount = count($plAwaiting);
$plOkLine = $plOkCount === 0 ? 'Nothing is waiting for your OK.'
    : ($plOkCount === 1 ? '1 item is waiting for your OK.' : $plOkCount . ' items are waiting for your OK.');

// The printed page's heading (PL-S13); the script keeps the period in step with the view.
$plPrintHead = ($plScopeName !== '' ? $plScopeName . ' · ' : '') . 'Marketing plan · ' . date('F Y', $plMonthTs);
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= $plH($plCss('revised-frontend/style/imp-plan.css')) ?>">

    <div class="impl" id="impl-root" data-level="<?= $plH($plLevel) ?>">
        <p class="impl-print-head" id="imp-plan-print-head"><?= $plH($plPrintHead) ?></p>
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
                <button type="button" class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-print" data-tip="Print this view"><i class="fas fa-print" aria-hidden="true"></i><span class="imp-btn-label">Print</span></button>
                <a class="imp-btn imp-btn-secondary impl-btn" id="imp-plan-csv" href="<?= $plH($plCsvUrl) ?>" download data-tip="Download this period as a spreadsheet (CSV)"><i class="fas fa-file-csv" aria-hidden="true"></i><span class="imp-btn-label">Spreadsheet</span></a>
                <a class="imp-btn imp-btn-primary impl-btn" id="imp-plan-add" href="<?= $plH($plItemUrl . '&new=1') ?>"><i class="fas fa-plus" aria-hidden="true"></i><span>Add an item</span></a>
            </div>
        </div>

        <div class="impl-filters" id="imp-plan-filters" hidden>
            <label class="impl-field impl-f-search"><span class="rp-sr-only">Filter this list</span><input type="search" class="imp-input" id="imp-plan-f-search" placeholder="Search this list…"></label>
            <button type="button" class="imp-btn imp-btn-secondary impl-btn impl-f-toggle" id="imp-plan-f-toggle" aria-expanded="false" aria-controls="imp-plan-filters"><i class="fas fa-filter" aria-hidden="true"></i><span>Filters</span></button>
            <label class="impl-field"><span class="rp-sr-only">Status</span><select class="imp-input" id="imp-plan-f-status"></select></label>
            <label class="impl-field"><span class="rp-sr-only">Type</span><select class="imp-input" id="imp-plan-f-type"></select></label>
            <label class="impl-field"><span class="rp-sr-only">Channel</span><select class="imp-input" id="imp-plan-f-channel"></select></label>
            <label class="impl-field"><span class="rp-sr-only">Assigned to</span><select class="imp-input" id="imp-plan-f-assignee"></select></label>
            <label class="impl-field"><span class="rp-sr-only">Campaign</span><select class="imp-input" id="imp-plan-f-campaign"></select></label>
            <div class="impl-bulk" id="imp-plan-bulk" hidden>
                <span class="impl-bulk-n" id="imp-plan-bulk-n" aria-live="polite"></span>
                <label class="impl-field"><span>Add to campaign</span><select class="imp-input" id="imp-plan-bulk-campaign"></select></label>
                <button type="button" class="imp-btn imp-btn-primary impl-btn" id="imp-plan-bulk-go">Add to campaign</button>
            </div>
        </div>

        <?php if ($plOnboarding !== []) : ?>
            <?php $plOnN = count($plOnboarding); ?>
            <section class="imp-section impl-card impl-onboarding" id="imp-plan-onboarding" aria-labelledby="imp-plan-onboarding-title">
                <div class="impl-card-head">
                    <h2 id="imp-plan-onboarding-title"><i class="fas fa-seedling" aria-hidden="true"></i> Getting started</h2>
                    <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="onboarding-dismiss" data-tip="Hide this card. The Planner works the same without it."><i class="fas fa-xmark" aria-hidden="true"></i><span>Hide this</span></button>
                </div>
                <p class="impl-lede"><?= $plH('You have ' . $plPlural($plOnN, 'event', 'events') . ' coming up. Plan promotion for ' . ($plOnN === 1 ? 'it' : 'them') . '?') ?></p>
                <p class="impl-note">Pick an event and the Planner suggests what to post and when. Tick the ones you want; nothing is added until you choose.</p>
                <ul class="impl-onboarding-list">
                    <?php foreach (array_slice($plOnboarding, 0, 5) as $plEv) : ?>
                        <?php if (!is_array($plEv)) {
                            continue;
                        } ?>
                        <li>
                            <span class="impl-onboarding-name"><strong><?= $plH($plEv['Name'] ?? '') ?></strong> · <?= $plH($plFmtDay((string) ($plEv['Start'] ?? ''))) ?></span>
                            <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm impl-btn" data-act="promote" data-detail="<?= (int) ($plEv['DetailId'] ?? 0) ?>"><i class="fas fa-bullhorn" aria-hidden="true"></i><span>Plan promotion</span></button>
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

        <section class="imp-section impl-card impl-asks" id="imp-plan-asks" aria-labelledby="imp-plan-asks-title"<?= $plAsks === [] ? ' hidden' : '' ?>>
            <h2 id="imp-plan-asks-title"><i class="fas fa-share-from-square" aria-hidden="true"></i> <span id="imp-plan-asks-from"><?= $plH($plAskHeading) ?></span></h2>
            <p class="impl-note">They'd like you to post these too. Add one to your plan as a draft you can change, or dismiss it.</p>
            <ul class="impl-asks-list" id="imp-plan-asks-list">
                <?php foreach ($plAsks as $plAsk) : ?>
                    <li class="impl-ask" data-source="<?= (int) ($plAsk['SourceItemId'] ?? 0) ?>">
                        <div class="impl-ask-main">
                            <strong class="impl-ask-title"><?= $plH($plAsk['Title'] ?? '') ?></strong>
                            <span class="impl-ask-meta">
                                <span><i class="fas fa-calendar" aria-hidden="true"></i> <?= $plH($plFmtDay((string) ($plAsk['Date'] ?? ''))) ?></span>
                                <?php if ($plAskMixed) : ?><span><?= $plH('From ' . (string) ($plAsk['FromName'] ?? '')) ?></span><?php endif; ?>
                                <?php if (!empty($plAsk['HasImage'])) : ?><span><i class="fas fa-image" aria-hidden="true"></i> Image included</span><?php endif; ?>
                            </span>
                            <?php if ((string) ($plAsk['Note'] ?? '') !== '') : ?><p class="impl-ask-note"><?= $plH($plAsk['Note']) ?></p><?php endif; ?>
                        </div>
                        <div class="impl-actions">
                            <button type="button" class="imp-btn imp-btn-primary impl-btn" data-ask="adopt"><i class="fas fa-plus" aria-hidden="true"></i><span>Add to our plan</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-ask="dismiss">Dismiss</button>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <?php if ($plQuiet !== null) : ?>
            <?php
            $plQuietList = array_values(array_filter($plArr($plQuiet['Quiet'] ?? null), 'is_array'));
            $plNoPlan = array_values(array_filter($plArr($plQuiet['EventNoPlan'] ?? null), 'is_array'));
            $plNotUsing = (int) ($plQuiet['NotUsing'] ?? 0);
            ?>
            <section class="imp-section impl-card impl-quiet" id="imp-plan-quiet" aria-labelledby="imp-plan-quiet-title"<?= $plRollup ? '' : ' hidden' ?>>
                <h2 id="imp-plan-quiet-title"><i class="fas fa-bell-slash" aria-hidden="true"></i> Groups that may need a hand</h2>
                <?php if ($plQuietList === [] && $plNoPlan === [] && $plNotUsing === 0) : ?>
                    <p class="impl-note">Every group using the Planner has something planned for the next two weeks.</p>
                <?php endif; ?>
                <?php if ($plQuietList !== []) : ?>
                    <h3 class="impl-up-h">Nothing planned in the next two weeks</h3>
                    <ul class="impl-quiet-list">
                        <?php foreach ($plQuietList as $plQ) : ?>
                            <li><strong><?= $plH($plQ['Name'] ?? '') ?></strong>
                                <span class="impl-quiet-meta"><?= (string) ($plQ['LastItemDate'] ?? '') !== '' ? $plH('Last item ' . $plFmtDay((string) $plQ['LastItemDate'])) : 'No items yet' ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($plNoPlan !== []) : ?>
                    <h3 class="impl-up-h">Events coming up with no plan</h3>
                    <ul class="impl-quiet-list">
                        <?php foreach ($plNoPlan as $plQ) : ?>
                            <li><strong><?= $plH($plQ['Name'] ?? '') ?></strong>
                                <span class="impl-quiet-meta"><?= $plH((string) ($plQ['EventName'] ?? '') . ' · ' . $plFmtDay((string) ($plQ['Start'] ?? ''))) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($plNotUsing > 0) : ?>
                    <p class="impl-note"><?= $plH($plPlural($plNotUsing, 'group hasn’t', 'groups haven’t') . ' started using the Planner yet.') ?></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="impl-layout">
            <div class="impl-main">
                <div class="impl-empty" id="imp-plan-empty" hidden></div>
                <p class="impl-note" id="imp-plan-truncated" hidden>This range has more items than the calendar can show. Narrow it with the week view or the list filters.</p>
                <div class="impl-cal" id="imp-plan-cal" aria-busy="true">
                    <p class="impl-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading the plan…</p>
                </div>
                <details class="impl-key" id="imp-plan-key">
                    <summary><i class="fas fa-circle-question" aria-hidden="true"></i> What the colors and icons mean</summary>
                    <div id="imp-plan-key-body"></div>
                </details>
                <section class="impl-agenda" id="imp-plan-agenda" aria-live="polite" aria-label="The selected day"></section>
            </div>

            <aside class="imp-section impl-upnext" id="imp-plan-upnext" aria-labelledby="imp-plan-upnext-title">
                <h2 id="imp-plan-upnext-title"><button type="button" class="impl-upnext-toggle" id="imp-plan-upnext-toggle" aria-expanded="true" aria-controls="imp-plan-upnext-panel"><i class="fas fa-list-check" aria-hidden="true"></i> Up next <span class="imp-count-pill" id="imp-plan-upnext-n"></span><i class="fas fa-chevron-down impl-upnext-caret" aria-hidden="true"></i></button></h2>
                <div class="impl-upnext-panel" id="imp-plan-upnext-panel">
                    <div id="imp-plan-upnext-body"></div>
                    <?php if ($plIsManager) : ?>
                        <section class="impl-ok" id="imp-plan-ok" aria-labelledby="imp-plan-ok-title">
                            <h3 class="impl-up-h" id="imp-plan-ok-title">Waiting for your OK</h3>
                            <p class="impl-note" id="imp-plan-ok-count" aria-live="polite"><?= $plH($plOkLine) ?></p>
                            <ul class="impl-up-list" id="imp-plan-ok-list"></ul>
                        </section>
                    <?php endif; ?>
                    <div class="impl-cadence" id="imp-plan-cadence" hidden></div>
                    <details class="impl-feed" id="imp-plan-feed">
                        <summary><i class="fas fa-rss" aria-hidden="true"></i> See this plan in your calendar app</summary>
                        <p class="impl-note">Get a link to add to Google Calendar, Apple Calendar or Outlook. New items show up there by themselves. Anyone with the link can read the titles and times, so keep it to the team.</p>
                        <div id="imp-plan-feed-body">
                            <?php if ($plFeed['On']) : ?>
                                <label class="impl-field"><span>Calendar link</span><input type="text" class="imp-input" id="imp-plan-feed-url" readonly value="<?= $plH($plFeed['Url']) ?>"></label>
                                <div class="impl-actions">
                                    <button type="button" class="imp-btn imp-btn-primary impl-btn" data-feed="copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy link</span></button>
                                    <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="reset">Make a new link</button>
                                    <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="disable">Turn off</button>
                                </div>
                            <?php else : ?>
                                <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="enable"><i class="fas fa-rss" aria-hidden="true"></i><span>Get the calendar link</span></button>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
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
