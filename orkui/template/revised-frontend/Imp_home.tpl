<?php
/**
 * Marketing home (Controller_Imp::home): a to-do list, not a dashboard
 * (spec §3.2; shell-design §6.2). Rendered from the one ImpSuite::hub()
 * payload in $Hub. Blocks, in DOM order, each left out when its data is
 * empty or null:
 *
 *   1  Needs-you strip (managers with waiting items)  .imp-hub-strip -> #imp-needs
 *   2  This week (Planner shipped) or Coming up         .imp-hub-week / .imp-hub-coming
 *   3  Quick actions (at most six)                      .imp-hub-actions            side
 *   4  Needs you (managers)                             #imp-needs
 *   5  Your reports (decided takedown reports)          .imp-hub-reports
 *   6  Team review nudge (managers)                     .imp-hub-team               side
 *   7  Getting started checklist                        .imp-hub-checklist          side
 *   8  Events with nothing planned                      #imp-unplanned
 *   9  From your kingdom (shared down)                  .imp-hub-above
 *  10  Our brand                                        .imp-hub-brand              side
 *  11  Recently made                                    .imp-hub-recent
 *
 * Blocks 6-11 are the second wave: hub() leaves each empty or null when it
 * has nothing to say (Brand not shipped, checklist dismissed or done, team
 * review not due, no Planner, no shared rows, nothing made), and the block
 * is then left out. "side" blocks sit in the second column at 900px and up
 * (imp-hub.css); DOM order never changes.
 *
 * A week row has exactly one primary action (its Action link). Only an
 * Overdue row with a Secondary also offers the small "Did this go out? Mark
 * posted" button (data-hub-post); marking posted is never a row's primary
 * action (spec Ruling R42). imp-hub.js runs Mark posted, the two dismiss
 * buttons, swatch copy and "Show n more".
 */
include __DIR__ . '/Imp_header.tpl';

$hubH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$hubR = static fn ($route): string => $hubH(UIR . (is_scalar($route) ? (string) $route : ''));
$hubS = static fn ($v): string => is_scalar($v) ? (string) $v : '';
$hubList = static fn ($v): array => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
$hubJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$hubCssRel = 'revised-frontend/style/imp-hub.css';
// FontAwesome classes from the lib: 'fa-print' gains 'fas'; 'fab fa-instagram' is kept; anything odd falls back.
$hubIcon = static function ($icon, string $fallback = 'fas fa-bullhorn'): string {
    $icon = is_scalar($icon) ? trim((string) $icon) : '';
    if ($icon === '' || !preg_match('/^[a-z0-9 -]+$/', $icon)) {
        return $fallback;
    }
    return strpos($icon, ' ') === false ? 'fas ' . $icon : $icon;
};
// A file URL the lib built (the brand logo): http(s), site-absolute or relative; never another scheme.
$hubUrlOk = static function ($u): bool {
    $u = is_scalar($u) ? trim((string) $u) : '';
    return $u !== '' && (preg_match('#^https?://#i', $u) === 1 || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $u) !== 1);
};
// 'HH:MM' -> '6:00 PM'; '' stays ''.
$hubTime = static function (string $t): string {
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $m)) {
        return '';
    }
    $h = (int) $m[1];
    return (($h + 11) % 12 + 1) . ':' . $m[2] . ($h < 12 ? ' AM' : ' PM');
};
$hubPlural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

$hubScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$hubTok = (string) ($hubScope['token'] ?? 'a');
$hubIsAmtgard = (int) ($hubScope['kingdom_id'] ?? 0) === 0 && (int) ($hubScope['park_id'] ?? 0) === 0;
$hubRole = (string) ($ImpRole ?? 'member');

$hub = is_array($Hub ?? null) ? $Hub : ['Status' => 1, 'Error' => 'The Marketing home page could not be loaded.'];
$hubOk = (int) ($hub['Status'] ?? 1) === 0;
// The gate's role and the hub's must both say manager before a manager block shows.
$hubIsManager = $hubRole === 'manager' && (string) ($hub['Role'] ?? '') === 'manager';

$hubWeek = $hubOk && is_array($hub['Week'] ?? null) ? $hub['Week'] : null;
$hubOverdue = $hubWeek !== null ? $hubList($hubWeek['Overdue'] ?? []) : [];
$hubDays = $hubWeek !== null ? $hubList($hubWeek['Days'] ?? []) : [];
$hubComingUp = $hubOk ? $hubList($hub['ComingUp'] ?? []) : [];
$hubUnplanned = $hubOk ? $hubList($hub['Unplanned'] ?? []) : [];

$hubActions = [];
foreach ($hubOk ? $hubList($hub['Actions'] ?? []) : [] as $hubA) {
    if ($hubS($hubA['Route'] ?? '') !== '' && count($hubActions) < 6) {
        $hubActions[] = $hubA;
    }
}

$hubNeeds = $hubOk && $hubIsManager && is_array($hub['NeedsYou'] ?? null) ? $hub['NeedsYou'] : null;
$hubNeedItems = $hubNeeds !== null ? $hubList($hubNeeds['Items'] ?? []) : [];
$hubNeedTotal = $hubNeeds !== null ? max((int) ($hubNeeds['Total'] ?? 0), count($hubNeedItems)) : 0;
$hubNeedMore = $hubNeeds !== null ? max(0, (int) ($hubNeeds['More'] ?? 0)) : 0;

$hubNews = $hubOk ? $hubList($hub['ReportNews'] ?? []) : [];
$hubTeam = $hubOk && $hubIsManager && is_array($hub['TeamReview'] ?? null) && !empty($hub['TeamReview']['Due']) ? $hub['TeamReview'] : null;
$hubCheck = $hubOk && is_array($hub['Checklist'] ?? null) ? $hub['Checklist'] : null;
$hubSteps = $hubCheck !== null ? $hubList($hubCheck['Steps'] ?? []) : [];
$hubAbove = $hubOk && is_array($hub['FromAbove'] ?? null) ? $hub['FromAbove'] : null;
$hubAboveItems = $hubAbove !== null ? $hubList($hubAbove['Items'] ?? []) : [];
$hubRecent = $hubOk ? array_slice($hubList($hub['Recent'] ?? []), 0, 6) : [];

$hubBrand = $hubOk && is_array($hub['Brand'] ?? null) ? $hub['Brand'] : null;
$hubBrandState = $hubBrand !== null ? $hubS($hubBrand['State'] ?? '') : '';
if ($hubBrandState === 'setup' && (!$hubIsManager || $hubCheck !== null)) {
    // Setting up the brand is a manager's job (a member never sees a dead end), and
    // while the Getting started list is up it already asks for it.
    $hubBrand = null;
}
$hubSwatches = [];
$hubLogo = null;
if ($hubBrand !== null && $hubBrandState === 'ready') {
    foreach ($hubList($hubBrand['Swatches'] ?? []) as $hubSw) {
        $hubHex = $hubS($hubSw['Hex'] ?? '');
        if (preg_match('/^#[0-9a-f]{6}$/i', $hubHex) && count($hubSwatches) < 6) {
            $hubSwatches[] = ['Hex' => strtolower($hubHex), 'Name' => $hubS($hubSw['Name'] ?? '')];
        }
    }
    if (is_array($hubBrand['Logo'] ?? null) && $hubUrlOk($hubBrand['Logo']['Url'] ?? '')) {
        $hubLogo = ['Url' => trim($hubS($hubBrand['Logo']['Url'])), 'Name' => $hubS($hubBrand['Logo']['Name'] ?? '')];
    }
}
$hubFonts = $hubBrand !== null && is_array($hubBrand['Fonts'] ?? null) ? $hubBrand['Fonts'] : [];

// One week row: day, channel, title, owner · status, one primary action, and the Overdue-only Mark posted.
$hubRowHtml = static function (array $r, bool $late, bool $more) use ($hubH, $hubR, $hubS, $hubIcon, $hubTime): string {
    $id = (int) ($r['ItemId'] ?? 0);
    $open = $hubS($r['OpenRoute'] ?? '');
    $a = is_array($r['Action'] ?? null) ? $r['Action'] : [];
    $label = $hubS($a['Label'] ?? '');
    $route = $hubS($a['Route'] ?? '');
    if (($a['Kind'] ?? 'link') !== 'link' || $route === '' || $label === '') {
        // Never a post as the primary action (R42): fall back to opening the item.
        $label = 'See what to do';
        $route = $open;
    }
    $channel = $hubS($r['ChannelLabel'] ?? '');
    if ($channel === '') {
        $channel = ucfirst($hubS($r['Channel'] ?? 'other'));
    }
    $owner = $hubS($r['Owner'] ?? '');
    $status = $hubS($r['StatusLabel'] ?? '');
    $meta = implode(' · ', array_filter([$owner !== '' ? 'Assigned to ' . $owner : 'Not assigned to anyone', $status], 'strlen'));
    $time = $hubTime($hubS($r['Time'] ?? ''));
    $sec = is_array($r['Secondary'] ?? null) && $late && $id > 0 ? $r['Secondary'] : null;

    $cls = 'imp-hub-row' . ($late ? ' imp-hub-row-late' : '') . ($more ? ' imp-hub-row-more' : '');
    $h = '<li class="' . $cls . '" data-item-id="' . $id . '"' . ($open !== '' ? ' data-open="' . $hubR($open) . '"' : '') . '>';
    $h .= '<div class="imp-hub-when">';
    if (!empty($r['IsToday'])) {
        $h .= '<span class="imp-hub-pill imp-hub-pill-today">Today</span>';
    }
    $h .= '<span class="imp-hub-day">' . $hubH($r['DayLabel'] ?? '') . '</span>';
    if ($time !== '') {
        $h .= '<span class="imp-hub-time">' . $hubH($time) . '</span>';
    }
    if ($late) {
        $h .= '<span class="imp-hub-pill imp-hub-pill-late"><i class="fas fa-clock" aria-hidden="true"></i>Past due</span>';
    }
    $h .= '</div>';
    $h .= '<div class="imp-hub-what">';
    $h .= '<i class="' . $hubH($hubIcon($r['ChannelIcon'] ?? '')) . ' imp-hub-channel" aria-hidden="true"></i>';
    $h .= '<span class="rp-sr-only">' . $hubH($channel) . '</span>';
    $h .= '<span class="imp-hub-text"><span class="imp-hub-title">' . $hubH($r['Title'] ?? '') . '</span>';
    if ($meta !== '') {
        $h .= '<span class="imp-hub-meta">' . $hubH($meta) . '</span>';
    }
    $h .= '</span></div>';
    $h .= '<div class="imp-hub-do">';
    if ($route !== '') {
        $h .= '<a class="imp-btn imp-btn-primary" href="' . $hubR($route) . '">' . $hubH($label) . '</a>';
    }
    if ($sec !== null) {
        $h .= '<button type="button" class="imp-btn imp-btn-link imp-hub-posted" data-hub-post="' . $id . '">'
            . $hubH($hubS($sec['Label'] ?? '') !== '' ? $sec['Label'] : 'Did this go out? Mark posted') . '</button>';
    }
    $h .= '</div>';
    // A direct child of the row so a failure message spans its full width.
    $h .= '<p class="imp-hub-row-msg" role="alert" hidden></p>';
    $h .= '</li>';
    return $h;
};

$hubConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $hubTok,
    'scopeName' => (string) ($hubScope['name'] ?? ''),
    'role' => $hubRole,
];
?>
<link rel="stylesheet" href="<?= $hubH(HTTP_TEMPLATE . $hubCssRel . '?v=' . (is_file(DIR_TEMPLATE . $hubCssRel) ? filemtime(DIR_TEMPLATE . $hubCssRel) : 0)) ?>">

    <div class="imp-hub" id="imp-hub">
        <?php if (!$hubOk): ?>
            <div class="imp-msg imp-msg-error" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i><span><?= $hubH(($hub['Error'] ?? '') !== '' ? $hub['Error'] : 'The Marketing home page could not be loaded.') ?></span></div>
        <?php else: ?>

        <?php /* 1. Needs-you strip */ ?>
        <?php if ($hubNeedTotal > 0): ?>
            <a class="imp-hub-strip" href="#imp-needs">
                <i class="fas fa-inbox" aria-hidden="true"></i>
                <span><?= $hubH($hubNeedTotal) ?> waiting for your decision</span>
                <i class="fas fa-arrow-down imp-hub-strip-arrow" aria-hidden="true"></i>
            </a>
        <?php endif; ?>

        <?php /* 2. This week (Planner) */ ?>
        <?php if ($hubWeek !== null): ?>
            <?php
            $hubRows = count($hubOverdue) + count($hubDays);
            $hubExtra = max(0, $hubRows - 3);
            $hubN = 0;
            ?>
            <section class="imp-hub-block imp-hub-week" aria-labelledby="imp-hub-week-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-week-title" tabindex="-1">This week</h2>
                    <?php if ($hubS($hubWeek['PlanRoute'] ?? '') !== ''): ?>
                        <a class="imp-hub-link imp-hub-headlink" href="<?= $hubR($hubWeek['PlanRoute']) ?>">Open the planner <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                    <?php endif; ?>
                </div>
                <p class="imp-hub-status" id="imp-hub-week-status" role="status"></p>
                <?php if ($hubRows === 0): ?>
                    <div class="imp-hub-empty">
                        <p>Nothing planned this week.</p>
                        <div class="imp-hub-empty-actions">
                            <?php if ($hubS($hubWeek['NewRoute'] ?? '') !== ''): ?>
                                <a class="imp-btn imp-btn-primary" href="<?= $hubR($hubWeek['NewRoute']) ?>">Plan a post</a>
                            <?php endif; ?>
                            <?php if ($hubUnplanned !== []): ?>
                                <a class="imp-hub-link" href="#imp-unplanned"><?= $hubH($hubPlural(count($hubUnplanned), 'event', 'events')) ?> coming up with nothing planned</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="imp-hub-week-list" id="imp-hub-week-list">
                        <?php if ($hubOverdue !== []): ?>
                            <h3 class="imp-hub-group imp-hub-group-late"><i class="fas fa-clock" aria-hidden="true"></i>Overdue</h3>
                            <ul class="imp-hub-rows">
                                <?php foreach ($hubOverdue as $hubRow): ?>
                                    <?= $hubRowHtml($hubRow, true, $hubN++ >= 3) ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($hubDays !== []): ?>
                                <h3 class="imp-hub-group imp-hub-group-days<?= $hubN >= 3 ? ' imp-hub-row-more' : '' ?>">Due this week</h3>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($hubDays !== []): ?>
                            <ul class="imp-hub-rows">
                                <?php foreach ($hubDays as $hubRow): ?>
                                    <?= $hubRowHtml($hubRow, false, $hubN++ >= 3) ?>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <?php if ($hubExtra > 0): ?>
                        <button type="button" class="imp-btn imp-btn-link imp-hub-more" id="imp-hub-week-more" aria-expanded="false" aria-controls="imp-hub-week-list">Show <?= $hubExtra ?> more</button>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <?php /* 2. Coming up (no Planner yet): never an empty hub because a module is missing */ ?>
            <section class="imp-hub-block imp-hub-coming" aria-labelledby="imp-hub-coming-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-coming-title" tabindex="-1">Coming up</h2>
                </div>
                <?php if ($hubComingUp === []): ?>
                    <div class="imp-hub-empty">
                        <p>
                            <?php if (!$hubIsAmtgard): ?>No events on the calendar yet.<?php endif; ?>
                            <a class="imp-hub-link" href="<?= $hubR('Imp/index/' . $hubTok) ?>">Start with a photo.</a>
                        </p>
                    </div>
                <?php else: ?>
                    <ul class="imp-hub-rows">
                        <?php foreach ($hubComingUp as $hubE): ?>
                            <li class="imp-hub-row">
                                <div class="imp-hub-when"><span class="imp-hub-day"><?= $hubH($hubE['DayLabel'] ?? '') ?></span></div>
                                <div class="imp-hub-what">
                                    <i class="fas fa-calendar-day imp-hub-channel" aria-hidden="true"></i>
                                    <span class="imp-hub-text">
                                        <span class="imp-hub-title"><?= $hubH($hubE['Name'] ?? '') ?></span>
                                        <?php if ($hubS($hubE['Place'] ?? '') !== ''): ?><span class="imp-hub-meta"><?= $hubH($hubE['Place']) ?></span><?php endif; ?>
                                    </span>
                                </div>
                                <div class="imp-hub-do">
                                    <?php if ($hubS($hubE['Route'] ?? '') !== ''): ?>
                                        <a class="imp-btn imp-btn-primary" href="<?= $hubR($hubE['Route']) ?>">Make a post<span class="rp-sr-only"> for <?= $hubH($hubE['Name'] ?? '') ?></span></a>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php /* 3. Quick actions */ ?>
        <?php if ($hubActions !== []): ?>
            <nav class="imp-hub-actions imp-hub-side" aria-labelledby="imp-hub-make-title">
                <h2 class="imp-hub-actions-h" id="imp-hub-make-title">What do you want to do?</h2>
                <?php foreach ($hubActions as $hubA): ?>
                    <a class="imp-hub-action" href="<?= $hubR($hubA['Route']) ?>"><i class="<?= $hubH($hubIcon($hubA['Icon'] ?? '', 'fas fa-arrow-right')) ?>" aria-hidden="true"></i><span><?= $hubH($hubA['Label'] ?? '') ?></span></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php /* 4. Needs you (managers) */ ?>
        <?php if ($hubNeedTotal > 0): ?>
            <section class="imp-hub-block imp-hub-needs" id="imp-needs" aria-labelledby="imp-needs-title">
                <div class="imp-hub-head">
                    <h2 id="imp-needs-title" tabindex="-1">Needs your decision <span class="imp-count-pill"><?= $hubH($hubNeedTotal) ?></span></h2>
                </div>
                <ul class="imp-hub-list">
                    <?php foreach ($hubNeedItems as $hubI): ?>
                        <?php
                        $hubWho = $hubS($hubI['Who'] ?? '');
                        $hubFrom = $hubWho !== '' ? 'from ' . $hubWho : (($hubI['Kind'] ?? '') === 'takedown' ? 'Reporter hidden' : '');
                        $hubWaited = $hubS($hubI['Waited'] ?? '');
                        $hubLine = implode(' · ', array_filter([$hubFrom, $hubWaited !== '' ? 'waiting ' . $hubWaited : ''], 'strlen'));
                        $hubUrgent = !empty($hubI['Urgent']) && $hubS($hubI['UrgentLabel'] ?? '') !== '';
                        ?>
                        <li class="imp-hub-need<?= $hubUrgent ? ' is-urgent' : '' ?>">
                            <div class="imp-hub-text">
                                <span class="imp-hub-title"><?= $hubH($hubI['What'] ?? '') ?></span>
                                <?php if ($hubS($hubI['Why'] ?? '') !== ''): ?><span class="imp-hub-why"><?= $hubH($hubI['Why']) ?></span><?php endif; ?>
                                <?php if ($hubLine !== ''): ?><span class="imp-hub-meta"><?= $hubH($hubLine) ?></span><?php endif; ?>
                                <?php if ($hubUrgent): ?><span class="imp-hub-pill imp-hub-pill-late"><i class="fas fa-eye-slash" aria-hidden="true"></i><?= $hubH($hubI['UrgentLabel']) ?></span><?php endif; ?>
                            </div>
                            <?php if ($hubS($hubI['Route'] ?? '') !== ''): ?>
                                <a class="imp-btn imp-btn-secondary" href="<?= $hubR($hubI['Route']) ?>">Review<span class="rp-sr-only">: <?= $hubH($hubI['What'] ?? '') ?></span></a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($hubNeedMore > 0): ?>
                    <p class="imp-hub-foot"><a class="imp-hub-link" href="<?= $hubR('Imp/queues/' . $hubTok) ?>">and <?= $hubH($hubNeedMore) ?> more in Approvals <i class="fas fa-arrow-right" aria-hidden="true"></i></a></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php /* 5. Your reports */ ?>
        <?php if ($hubNews !== []): ?>
            <section class="imp-hub-block imp-hub-reports" aria-labelledby="imp-hub-reports-title" data-hub-block="reports">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-reports-title" tabindex="-1">Photos you reported</h2>
                </div>
                <ul class="imp-hub-list">
                    <?php foreach ($hubNews as $hubNw): ?>
                        <li class="imp-hub-news">
                            <span class="imp-hub-title"><?= $hubH($hubNw['Title'] ?? '') ?></span>
                            <span class="imp-hub-news-line">
                                <span class="imp-badge <?= ($hubNw['Status'] ?? '') === 'removed' ? 'imp-badge-ok' : 'imp-badge-opt' ?>"><?= $hubH($hubNw['StatusLabel'] ?? '') ?></span>
                                <span class="imp-hub-meta"><?= $hubH($hubNw['DayLabel'] ?? '') ?></span>
                            </span>
                            <?php if ($hubS($hubNw['Note'] ?? '') !== ''): ?><span class="imp-hub-note"><?= $hubH($hubNw['Note']) ?></span><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div class="imp-hub-block-actions">
                    <button type="button" class="imp-btn imp-btn-secondary" data-hub-dismiss="reports">Got it</button>
                    <a class="imp-hub-link" href="<?= $hubR('Imp/index/' . $hubTok . '&reports=1') ?>">See all the photos I reported</a>
                </div>
                <p class="imp-hub-row-msg" role="alert" hidden></p>
            </section>
        <?php endif; ?>

        <?php /* 6. Team review (managers) */ ?>
        <?php if ($hubTeam !== null): ?>
            <?php
            $hubReason = $hubS($hubTeam['Reason'] ?? '');
            $hubStale = is_array($hubTeam['Stale'] ?? null) ? count($hubTeam['Stale']) : (int) ($hubTeam['Stale'] ?? 0);
            if ($hubReason === 'officers_changed') {
                $hubWhy = $hubStale === 1
                    ? '1 member was added by someone who no longer runs Marketing here.'
                    : $hubStale . ' members were added by people who no longer run Marketing here.';
            } elseif ($hubReason === 'six_months') {
                $hubWhy = 'It has been six months since anyone checked this list.';
            } else {
                $hubWhy = '';
            }
            ?>
            <section class="imp-hub-block imp-hub-team imp-hub-side" aria-labelledby="imp-hub-team-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-team-title" tabindex="-1">Review who has Marketing access</h2>
                </div>
                <?php if ($hubWhy !== ''): ?><p class="imp-hub-lede"><?= $hubH($hubWhy) ?></p><?php endif; ?>
                <?php if ($hubS($hubTeam['Route'] ?? '') !== ''): ?>
                    <a class="imp-btn imp-btn-secondary" href="<?= $hubR($hubTeam['Route']) ?>">Review the team</a>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php /* 7. Getting started */ ?>
        <?php if ($hubSteps !== []): ?>
            <section class="imp-hub-block imp-hub-checklist imp-hub-side" aria-labelledby="imp-hub-check-title" data-hub-block="checklist">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-check-title" tabindex="-1">Getting started</h2>
                    <span class="imp-hub-progress"><?= $hubH((int) ($hubCheck['DoneCount'] ?? 0)) ?> of <?= $hubH((int) ($hubCheck['Total'] ?? count($hubSteps))) ?> done</span>
                    <button type="button" class="imp-btn imp-btn-link imp-hub-dismiss" data-hub-dismiss="checklist" aria-label="Hide this list">Hide</button>
                </div>
                <ol class="imp-hub-steps">
                    <?php foreach ($hubSteps as $hubSt): ?>
                        <?php $hubDone = !empty($hubSt['Done']); ?>
                        <li class="imp-hub-step<?= $hubDone ? ' is-done' : '' ?>">
                            <i class="fas <?= $hubDone ? 'fa-circle-check' : 'fa-circle' ?> imp-hub-step-icon" aria-hidden="true"></i>
                            <span class="rp-sr-only"><?= $hubDone ? 'Done' : 'To do' ?></span>
                            <span class="imp-hub-text">
                                <?php if ($hubS($hubSt['Route'] ?? '') !== ''): ?>
                                    <a class="imp-hub-step-link" href="<?= $hubR($hubSt['Route']) ?>"><?= $hubH($hubSt['Label'] ?? '') ?></a>
                                <?php else: ?>
                                    <span class="imp-hub-step-link"><?= $hubH($hubSt['Label'] ?? '') ?></span>
                                <?php endif; ?>
                                <?php if ($hubS($hubSt['Detail'] ?? '') !== ''): ?><span class="imp-hub-meta"><?= $hubH($hubSt['Detail']) ?></span><?php endif; ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p class="imp-hub-row-msg" role="alert" hidden></p>
            </section>
        <?php endif; ?>

        <?php /* 8. Events with nothing planned */ ?>
        <?php if ($hubUnplanned !== []): ?>
            <section class="imp-hub-block imp-hub-unplanned" id="imp-unplanned" aria-labelledby="imp-hub-unplanned-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-unplanned-title" tabindex="-1">Events with nothing planned</h2>
                </div>
                <ul class="imp-hub-rows">
                    <?php foreach ($hubUnplanned as $hubE): ?>
                        <li class="imp-hub-row">
                            <div class="imp-hub-when"><span class="imp-hub-day"><?= $hubH($hubE['DayLabel'] ?? '') ?></span></div>
                            <div class="imp-hub-what">
                                <i class="fas fa-calendar-day imp-hub-channel" aria-hidden="true"></i>
                                <span class="imp-hub-text">
                                    <span class="imp-hub-title"><?= $hubH($hubE['Name'] ?? '') ?></span>
                                    <?php if ($hubS($hubE['Place'] ?? '') !== ''): ?><span class="imp-hub-meta"><?= $hubH($hubE['Place']) ?></span><?php endif; ?>
                                </span>
                            </div>
                            <div class="imp-hub-do">
                                <?php if ($hubS($hubE['Route'] ?? '') !== ''): ?>
                                    <a class="imp-btn imp-btn-secondary" href="<?= $hubR($hubE['Route']) ?>">Plan promotion<span class="rp-sr-only"> for <?= $hubH($hubE['Name'] ?? '') ?></span></a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php /* 9. From your kingdom */ ?>
        <?php if ($hubAboveItems !== []): ?>
            <section class="imp-hub-block imp-hub-above" aria-labelledby="imp-hub-above-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-above-title" tabindex="-1"><?= $hubH($hubS($hubAbove['Heading'] ?? '') !== '' ? $hubAbove['Heading'] : 'From your kingdom') ?></h2>
                </div>
                <ul class="imp-hub-rows">
                    <?php foreach ($hubAboveItems as $hubU): ?>
                        <li class="imp-hub-row">
                            <div class="imp-hub-when"><span class="imp-hub-day"><?= $hubH($hubU['DayLabel'] ?? '') ?></span></div>
                            <div class="imp-hub-what">
                                <i class="<?= $hubH($hubIcon($hubU['ChannelIcon'] ?? '')) ?> imp-hub-channel" aria-hidden="true"></i>
                                <span class="rp-sr-only"><?= $hubH(ucfirst($hubS($hubU['Channel'] ?? 'other'))) ?></span>
                                <span class="imp-hub-text">
                                    <span class="imp-hub-title"><?= $hubH($hubU['Title'] ?? '') ?></span>
                                    <?php if ($hubS($hubU['SourceName'] ?? '') !== ''): ?><span class="imp-hub-meta"><?= $hubH($hubU['SourceName']) ?></span><?php endif; ?>
                                </span>
                            </div>
                            <div class="imp-hub-do">
                                <?php if ($hubS($hubU['Route'] ?? '') !== ''): ?>
                                    <a class="imp-btn imp-btn-secondary" href="<?= $hubR($hubU['Route']) ?>">Make our version<span class="rp-sr-only"> of <?= $hubH($hubU['Title'] ?? '') ?></span></a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php /* 10. Our brand: the only place a group colour appears on the hub, inside its swatch */ ?>
        <?php if ($hubBrand !== null && ($hubBrandState === 'ready' || $hubBrandState === 'setup')): ?>
            <section class="imp-hub-block imp-hub-brand imp-hub-side" aria-labelledby="imp-hub-brand-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-brand-title" tabindex="-1">Our brand</h2>
                </div>
                <?php if ($hubBrandState === 'setup'): ?>
                    <p class="imp-hub-lede">Choose your colors, fonts and logo once, and every Marketing tool offers them.</p>
                    <?php if ($hubS($hubBrand['Route'] ?? '') !== ''): ?>
                        <a class="imp-btn imp-btn-secondary" href="<?= $hubR($hubBrand['Route']) ?>">Set up your brand</a>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($hubLogo !== null): ?>
                        <div class="imp-hub-logo"><img src="<?= $hubH($hubLogo['Url']) ?>" alt="<?= $hubH($hubLogo['Name']) ?>" loading="lazy"></div>
                    <?php endif; ?>
                    <?php if ($hubSwatches !== []): ?>
                        <div class="imp-hub-swatches">
                            <?php foreach ($hubSwatches as $hubSw): ?>
                                <button type="button" class="imp-hub-swatch" data-hex="<?= $hubH($hubSw['Hex']) ?>" data-tip="Copy <?= $hubH($hubSw['Hex']) ?>" aria-label="Copy <?= $hubH(trim($hubSw['Name'] . ' ' . $hubSw['Hex'])) ?>"><span class="imp-hub-swatch-chip" style="background:<?= $hubH($hubSw['Hex']) ?>" aria-hidden="true"></span><span class="imp-hub-swatch-hex"><?= $hubH($hubSw['Hex']) ?></span></button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php
                    $hubFontTitle = $hubS($hubFonts['Title'] ?? '');
                    $hubFontBody = $hubS($hubFonts['Body'] ?? '');
                    ?>
                    <?php if ($hubFontTitle !== '' || $hubFontBody !== ''): ?>
                        <p class="imp-hub-fonts">
                            <?php if ($hubFontTitle !== ''): ?><span>Titles: <strong><?= $hubH($hubFontTitle) ?></strong></span><?php endif; ?>
                            <?php if ($hubFontBody !== ''): ?><span>Text: <strong><?= $hubH($hubFontBody) ?></strong></span><?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <div class="imp-hub-block-actions">
                        <?php if ($hubLogo !== null): ?>
                            <a class="imp-btn imp-btn-secondary" href="<?= $hubH($hubLogo['Url']) ?>" download><i class="fas fa-download" aria-hidden="true"></i>Download logo</a>
                        <?php endif; ?>
                        <?php if ($hubS($hubBrand['Route'] ?? '') !== ''): ?>
                            <a class="imp-hub-link" href="<?= $hubR($hubBrand['Route']) ?>">Brand guidelines</a>
                        <?php endif; ?>
                    </div>
                    <p class="imp-hub-status" id="imp-hub-brand-status" role="status"></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php /* 11. Recently made */ ?>
        <?php if ($hubRecent !== []): ?>
            <section class="imp-hub-block imp-hub-recent" aria-labelledby="imp-hub-recent-title">
                <div class="imp-hub-head">
                    <h2 id="imp-hub-recent-title" tabindex="-1">Recently made</h2>
                </div>
                <ul class="imp-hub-recent-list">
                    <?php foreach ($hubRecent as $hubM): ?>
                        <?php if ($hubS($hubM['Route'] ?? '') === '') {
                            continue;
                        } ?>
                        <li><a class="imp-hub-recent-link" href="<?= $hubR($hubM['Route']) ?>">
                            <i class="<?= $hubH($hubIcon($hubM['Icon'] ?? '', 'fas fa-file')) ?>" aria-hidden="true"></i>
                            <span class="imp-hub-title"><?= $hubH($hubM['Title'] ?? '') ?></span>
                            <span class="imp-hub-meta"><?= $hubH($hubM['DayLabel'] ?? '') ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php endif; /* $hubOk */ ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($hubConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $hubJs('revised.js') ?>"></script>
<script src="<?= $hubJs('imp/imp-api.js') ?>"></script>
<script src="<?= $hubJs('imp/imp-hub.js') ?>"></script>
