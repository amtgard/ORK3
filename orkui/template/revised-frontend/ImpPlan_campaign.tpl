<?php
/**
 * One Planner campaign (Controller_ImpPlan::campaign, page 'campaigns'; spec
 * PL-M9; planner-design §8.1).
 *
 * Top to bottom:
 *   #impla-head      the header. With Access 'edit' it is edited in place (no
 *                    side inspector): name, goal, target and its unit, start
 *                    and end (Flatpickr, altInput), color (the brand's palette
 *                    first; imp-plan-campaign.js fills the swatches), hashtags,
 *                    owner, linked events; Save (and Ctrl/Cmd+S); the conflict
 *                    bar #impla-conflict "… Reload their version / Keep mine".
 *                    With Access 'read' (an ancestor scope) it reads only.
 *   #impla-counts    "12 planned · 7 posted · 1 skipped".
 *   #impla-timeline  the mini-timeline over the range (items, events, gaps),
 *                    and #impla-items-list, both drawn by the script from the
 *                    config through ImpPlanCore (status = icon + word + color).
 *   #impla-mix       the channel mix.
 *   #impla-gaps      runs of 7+ quiet days, each with "+ Add a post here".
 *   #impla-results   "What the ORK saw" (PL-S9), counts only, never names:
 *                    sign-ins at the linked events and, for a park or a
 *                    kingdom, first-time players against the same dates a
 *                    year earlier. Absent when $Results is null (refused).
 *   #impla-retro     after the end: "How did it go?" (the note and the result
 *                    against the target) while it is due; the saved answer
 *                    afterwards, with Edit.
 *   #impla-copy      Copy campaign (a new start and name; this campaign's
 *                    notes are shown to whoever copies it).
 *   #impla-delete    for the creator or a manager, behind an in-page confirm.
 *
 * Data: the shell data of ImpPage::impGate() and $Campaign (ImpPlanCampaign::
 * get), $Access ('edit' | 'read'), $Results (ImpPlanCampaign::results
 * without Status/Error: {Started, Attendance, FirstTimers,
 * FirstTimersLastYear, Through}, or null),
 * $People, $Events (anchors around the range), $IsManager.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, planner: {page:
 * 'campaign', campaign, access, people: [{MundaneId, Persona}], events,
 * isManager}}; script-safe (JSON_HEX_TAG, invalid UTF-8 substituted). The
 * brand reaches the swatches only as window.ImpBrand (R10).
 */
include __DIR__ . '/Imp_header.tpl';

$cpH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cpJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$cpCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$cpFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$cpScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$cpScopeToken = (string) ($cpScope['token'] ?? 'a');
$cpC = is_array($Campaign ?? null) ? $Campaign : [];
$cpEdit = (string) ($Access ?? '') === 'edit';
$cpId = (int) ($cpC['CampaignId'] ?? 0);
$cpToken = (string) ($cpC['Token'] ?? $cpScopeToken);
$cpName = (string) ($cpC['Name'] ?? '');
$cpStart = (string) ($cpC['StartDate'] ?? '');
$cpEnd = (string) ($cpC['EndDate'] ?? '');
$cpColor = is_string($cpC['Color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $cpC['Color']) ? strtolower($cpC['Color']) : '#14285a';
$cpTarget = (int) ($cpC['TargetValue'] ?? 0);
$cpUnit = (string) ($cpC['TargetUnit'] ?? '');
$cpTags = array_values(array_filter(is_array($cpC['Hashtags'] ?? null) ? $cpC['Hashtags'] : [], 'is_string'));
$cpCounts = is_array($cpC['Counts'] ?? null) ? $cpC['Counts'] : [];
$cpMix = array_values(array_filter(is_array($cpC['ChannelMix'] ?? null) ? $cpC['ChannelMix'] : [], 'is_array'));
$cpGaps = array_values(array_filter(is_array($cpC['Gaps'] ?? null) ? $cpC['Gaps'] : [], 'is_array'));
$cpLinked = array_values(array_filter(is_array($cpC['Events'] ?? null) ? $cpC['Events'] : [], 'is_array'));
$cpRetroNote = (string) ($cpC['RetroNote'] ?? '');
$cpResult = isset($cpC['ResultValue']) && is_numeric($cpC['ResultValue']) ? (int) $cpC['ResultValue'] : null;
$cpToday = date('Y-m-d');
$cpEnded = $cpEnd !== '' && $cpToday > $cpEnd;
$cpRetroDue = !empty($cpC['RetroDue']);
$cpRetroSaved = $cpRetroNote !== '' || $cpResult !== null;

$cpPeople = [];
foreach (is_array($People ?? null) ? $People : [] as $cpP) {
    if (is_array($cpP) && (int) ($cpP['MundaneId'] ?? 0) > 0) {
        $cpPeople[] = ['MundaneId' => (int) $cpP['MundaneId'], 'Persona' => (string) ($cpP['Persona'] ?? '')];
    }
}
$cpOwner = (int) ($cpC['OwnerId'] ?? 0);
$cpOwnerPersona = (string) ($cpC['OwnerPersona'] ?? '');

// The events a person can link: the anchors around the range, plus any already linked.
$cpEventRows = [];
foreach (array_merge($cpLinked, is_array($Events ?? null) ? array_values(array_filter($Events, 'is_array')) : []) as $cpE) {
    $cpD = (int) ($cpE['DetailId'] ?? 0);
    if ($cpD > 0 && !isset($cpEventRows[$cpD])) {
        $cpEventRows[$cpD] = ['DetailId' => $cpD, 'Name' => (string) ($cpE['Name'] ?? ''), 'Start' => (string) ($cpE['Start'] ?? '')];
    }
}
uasort($cpEventRows, static fn (array $a, array $b): int => [$a['Start'], $a['DetailId']] <=> [$b['Start'], $b['DetailId']]);
$cpLinkedIds = array_map(static fn (array $e): int => (int) ($e['DetailId'] ?? 0), $cpLinked);

$cpDate = static function (string $s, string $fmt): string {
    $t = $s !== '' ? strtotime($s) : false;
    return $t === false ? '' : date($fmt, $t);
};
/** 'Apr 5 – Apr 14' (no year: the campaign's range already says it). */
$cpSpan = static fn (string $a, string $b): string => $a === $b ? $cpDate($a, 'M j') : $cpDate($a, 'M j') . ' – ' . $cpDate($b, 'M j');
$cpRange = $cpDate($cpStart, 'Y') === $cpDate($cpEnd, 'Y')
    ? $cpDate($cpStart, 'M j') . ' – ' . $cpDate($cpEnd, 'M j, Y')
    : $cpDate($cpStart, 'M j, Y') . ' – ' . $cpDate($cpEnd, 'M j, Y');
$cpCountsLine = (int) ($cpCounts['Planned'] ?? 0) . ' planned · ' . (int) ($cpCounts['Posted'] ?? 0) . ' posted · ' . (int) ($cpCounts['Skipped'] ?? 0) . ' skipped';
$cpTargetText = $cpTarget > 0 ? $cpTarget . ($cpUnit !== '' ? ' ' . $cpUnit : '') : '';
$cpItemBase = UIR . 'ImpPlan/item/' . $cpToken . '&new=1';
// A new item lands on the first day still ahead inside the range.
$cpAddDate = $cpStart >= $cpToday ? $cpStart : ($cpToday <= $cpEnd ? $cpToday : $cpStart);
$cpRes = is_array($Results ?? null) ? $Results : null;
$cpResStarted = $cpRes !== null && !empty($cpRes['Started']);
$cpResN = static fn ($v): ?int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
$cpResThrough = $cpRes !== null ? (string) ($cpRes['Through'] ?? '') : '';
$cpMixMax = max(1, ...array_map(static fn (array $m): int => (int) ($m['Count'] ?? 0), $cpMix ?: [['Count' => 1]]));

$cpConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $cpScopeToken,
    'scopeName' => (string) ($cpScope['name'] ?? ''),
    'role' => (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member',
    'planner' => [
        'page' => 'campaign',
        'campaign' => $cpC,
        'access' => $cpEdit ? 'edit' : 'read',
        'people' => $cpPeople,
        'events' => array_values($cpEventRows),
        'isManager' => !empty($IsManager),
    ],
];
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="<?= $cpH($cpCss('revised-frontend/style/imp-plan.css')) ?>">
<link rel="stylesheet" href="<?= $cpH($cpCss('revised-frontend/style/imp-plan-admin.css')) ?>">

    <div class="impla impla-campaign" id="impla-campaign-root">
        <div class="imp-msg imp-msg-ok" id="impla-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="impla-error" role="alert" hidden></div>

        <p class="impla-back"><a href="<?= $cpH(UIR . 'ImpPlan/campaigns/' . $cpScopeToken) ?>" data-imp-guard><i class="fas fa-arrow-left" aria-hidden="true"></i><span>All campaigns</span></a></p>

        <?php if ($cpEdit) : ?>
        <form class="imp-card impla-card impla-head" id="impla-head" novalidate>
            <div class="impla-band" id="impla-band" style="background-color: <?= $cpColor ?>" aria-hidden="true"></div>
            <label class="imp-label" for="impla-name">Campaign name</label>
            <input type="text" class="impla-title-input" id="impla-name" value="<?= $cpH($cpName) ?>" maxlength="120" autocomplete="off" required>
            <label class="imp-label" for="impla-goal">Goal</label>
            <input type="text" class="impla-goal-input" id="impla-goal" value="<?= $cpH($cpC['Goal'] ?? '') ?>" maxlength="200" autocomplete="off" placeholder="One sentence: what should this campaign achieve?">

            <div class="impla-fields impla-head-fields">
                <div class="imp-field">
                    <label class="imp-label" for="impla-start">Starts</label>
                    <input type="text" class="imp-input" id="impla-start" value="<?= $cpH($cpStart) ?>" autocomplete="off" required>
                </div>
                <div class="imp-field">
                    <label class="imp-label" for="impla-end">Ends</label>
                    <input type="text" class="imp-input" id="impla-end" value="<?= $cpH($cpEnd) ?>" autocomplete="off" required>
                </div>
                <div class="imp-field impla-f-target">
                    <label class="imp-label" for="impla-target">Aiming for <span class="imp-label-opt">(optional)</span></label>
                    <div class="impla-target-row">
                        <input type="number" class="imp-input" id="impla-target" value="<?= $cpTarget > 0 ? $cpTarget : '' ?>" min="0" step="1" inputmode="numeric" placeholder="15">
                        <label class="rp-sr-only" for="impla-unit">Of what</label>
                        <input type="text" class="imp-input" id="impla-unit" value="<?= $cpH($cpUnit) ?>" maxlength="40" autocomplete="off" placeholder="new players">
                    </div>
                    <p class="imp-hint">A number and what you're counting, like 15 new players.</p>
                </div>
                <div class="imp-field impla-f-owner">
                    <label class="imp-label" for="impla-owner">Led by</label>
                    <select class="imp-input" id="impla-owner">
                        <option value="0"<?= $cpOwner === 0 ? ' selected' : '' ?>>No one yet</option>
                        <?php $cpOwnerListed = false;
                        foreach ($cpPeople as $cpP) :
                            $cpSel = $cpP['MundaneId'] === $cpOwner;
                            $cpOwnerListed = $cpOwnerListed || $cpSel;
                            ?>
                            <option value="<?= $cpP['MundaneId'] ?>"<?= $cpSel ? ' selected' : '' ?>><?= $cpH($cpP['Persona']) ?></option>
                        <?php endforeach; ?>
                        <?php if ($cpOwner > 0 && !$cpOwnerListed) : ?>
                            <option value="<?= $cpOwner ?>" selected><?= $cpH($cpOwnerPersona !== '' ? $cpOwnerPersona : 'Someone') ?> (no Marketing access now)</option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="imp-field impla-f-tags">
                    <label class="imp-label" for="impla-hashtags">Hashtags <span class="imp-label-opt">(up to 10)</span></label>
                    <input type="text" class="imp-input" id="impla-hashtags" value="<?= $cpH(implode(' ', array_map(static fn (string $t): string => '#' . $t, $cpTags))) ?>" autocomplete="off" placeholder="#SpringRecruitment #Amtgard">
                    <p class="imp-hint">When you write a post for this campaign, they're under Add details.</p>
                </div>
                <div class="imp-field impla-f-color">
                    <span class="imp-label" id="impla-color-label">Color</span>
                    <div class="impla-swatches" id="impla-swatches">
                        <input type="hidden" id="impla-color" data-field="color" value="<?= $cpColor ?>">
                        <div class="impla-swatch-list" role="radiogroup" aria-labelledby="impla-color-label">
                            <button type="button" class="impla-swatch" role="radio" aria-checked="true" data-hex="<?= $cpColor ?>" aria-label="Color <?= $cpH(strtoupper($cpColor)) ?>"><span class="impla-swatch-chip" style="background-color: <?= $cpColor ?>"></span></button>
                        </div>
                        <label class="impla-swatch-custom"><span>Any color</span><input type="color" class="imp-color" data-field="custom-color" value="<?= $cpColor ?>"></label>
                    </div>
                    <p class="imp-hint">Your brand's colors come first. The color marks this campaign on the calendar.</p>
                </div>
            </div>

            <fieldset class="impla-events">
                <legend class="imp-label">Events it promotes <span class="imp-label-opt">(up to 20)</span></legend>
                <?php if ($cpEventRows === []) : ?>
                    <p class="imp-hint">No events within a month of these dates.</p>
                <?php else : ?>
                    <ul class="impla-event-list">
                        <?php foreach ($cpEventRows as $cpE) : ?>
                            <li><label class="imp-check"><input type="checkbox" name="event" value="<?= (int) $cpE['DetailId'] ?>"<?= in_array((int) $cpE['DetailId'], $cpLinkedIds, true) ? ' checked' : '' ?>><span><?= $cpH($cpE['Name']) ?> <span class="imp-muted"><?= $cpH($cpDate($cpE['Start'], 'D, M j, Y')) ?></span></span></label></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </fieldset>

            <div class="imp-msg imp-msg-warning impla-conflict" id="impla-conflict" role="alert" hidden>
                <i class="fas fa-code-branch" aria-hidden="true"></i>
                <span data-fill="conflict">Someone else changed this campaign.</span>
                <span class="impla-conflict-actions">
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="reload">Reload their version</button>
                    <button type="button" class="imp-btn imp-btn-primary" data-act="keep">Keep mine</button>
                </span>
            </div>
            <div class="imp-form-actions impla-save-row">
                <button type="submit" class="imp-btn imp-btn-save" id="impla-save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save</span></button>
            </div>
        </form>
        <?php else : ?>
        <div class="imp-card impla-card impla-head impla-head-read" id="impla-head">
            <div class="impla-band" style="background-color: <?= $cpColor ?>" aria-hidden="true"></div>
            <h2 class="impla-title"><?= $cpH($cpName) ?></h2>
            <?php if ((string) ($cpC['Goal'] ?? '') !== '') : ?><p class="impla-goal"><?= $cpH($cpC['Goal']) ?></p><?php endif; ?>
            <dl class="impla-facts">
                <div><dt>Dates</dt><dd><?= $cpH($cpRange) ?></dd></div>
                <?php if ($cpTargetText !== '') : ?><div><dt>Aiming for</dt><dd><?= $cpH($cpTargetText) ?></dd></div><?php endif; ?>
                <div><dt>Led by</dt><dd><?= $cpOwnerPersona !== '' ? $cpH($cpOwnerPersona) : 'No one yet' ?></dd></div>
                <?php if ($cpTags !== []) : ?><div><dt>Hashtags</dt><dd><?= $cpH(implode(' ', array_map(static fn (string $t): string => '#' . $t, $cpTags))) ?></dd></div><?php endif; ?>
                <?php if ($cpLinked !== []) : ?><div><dt>Events</dt><dd><?= $cpH(implode(', ', array_map(static fn (array $e): string => (string) ($e['Name'] ?? ''), $cpLinked))) ?></dd></div><?php endif; ?>
            </dl>
            <p class="imp-msg imp-msg-info impla-readonly"><i class="fas fa-eye" aria-hidden="true"></i><span>View only: this campaign belongs to another group's plan.</span></p>
        </div>
        <?php endif; ?>

        <?php if ((int) ($cpC['CopiedFromId'] ?? 0) > 0) : ?>
            <div class="imp-note impla-copied">
                <i class="fas fa-clone" aria-hidden="true"></i>
                <div>
                    <p>Copied from <strong><?= $cpH($cpC['CopiedFromName'] ?? '') ?></strong>.<?php if ($cpEdit && (string) ($cpC['StartDate'] ?? '') >= date('Y-m-d')) : ?> Everything is a draft on its new day. Check the words for old dates and names, then tick the events this one promotes.<?php endif; ?></p>
                    <?php if ((string) ($cpC['CopiedFromRetro'] ?? '') !== '') : ?>
                        <p class="impla-quote">Last time: “<?= $cpH($cpC['CopiedFromRetro']) ?>”</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="imp-cols impla-campaign-cols">
        <div class="impla-main">
        <section class="imp-section impla-overview" id="impla-timeline" aria-labelledby="impla-tl-title">
            <div class="imp-section-head">
                <h2 id="impla-tl-title">The plan</h2>
                <p class="impla-counts" id="impla-counts"><?= $cpH($cpCountsLine) ?><?php if ((int) ($cpCounts['Open'] ?? 0) > 0) : ?> <span class="imp-muted">(<?= (int) $cpCounts['Open'] ?> still to do)</span><?php endif; ?></p>
                <?php if ($cpEdit) : ?>
                    <a class="imp-btn imp-btn-secondary imp-btn-sm" href="<?= $cpH($cpItemBase . '&date=' . $cpAddDate . '&campaign=' . $cpId) ?>" data-imp-guard><i class="fas fa-plus" aria-hidden="true"></i><span>Add an item</span></a>
                <?php endif; ?>
            </div>
            <div class="impla-tl" role="img" aria-label="<?= $cpH('Items from ' . $cpRange . '; the list below names each one') ?>">
                <div class="impla-tl-track" id="impla-timeline-track"></div>
                <div class="impla-tl-ends"><span><?= $cpH($cpDate($cpStart, 'M j')) ?></span><span><?= $cpH($cpDate($cpEnd, 'M j, Y')) ?></span></div>
            </div>
            <p class="imp-hint">Each dot is one item, placed by its date. The list names them all.</p>
            <ol class="impla-items" id="impla-items-list" aria-label="Items in this campaign"></ol>
        </section>
        </div>

        <aside class="imp-rail">
        <div class="impla-pair">
            <section class="imp-section imp-card impla-card" id="impla-mix" aria-labelledby="impla-mix-title">
                <h2 id="impla-mix-title">Where the posts go</h2>
                <?php if ($cpMix === []) : ?>
                    <p class="imp-muted">No places picked for these items yet.</p>
                <?php else : ?>
                    <ul class="impla-mix-list">
                        <?php foreach ($cpMix as $cpM) :
                            $cpN = (int) ($cpM['Count'] ?? 0);
                            ?>
                            <li>
                                <span class="impla-mix-name" data-platform="<?= $cpH($cpM['Platform'] ?? '') ?>"><?= $cpH($cpM['Name'] ?? '') ?></span>
                                <span class="impla-mix-bar" aria-hidden="true"><span style="width: <?= (int) round($cpN / $cpMixMax * 100) ?>%"></span></span>
                                <span class="impla-mix-n"><?= $cpN ?> <?= $cpN === 1 ? 'item' : 'items' ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="imp-section imp-card impla-card" id="impla-gaps" aria-labelledby="impla-gaps-title">
                <h2 id="impla-gaps-title">Empty weeks</h2>
                <?php if ($cpGaps === []) : ?>
                    <p class="imp-muted">None: something is planned at least once a week.</p>
                <?php else : ?>
                    <p class="impla-lede">A week or more with nothing planned. One post a week helps people remember you.</p>
                    <ul class="impla-gap-list">
                        <?php foreach ($cpGaps as $cpG) :
                            $cpFrom = (string) ($cpG['From'] ?? '');
                            ?>
                            <li>
                                <span><i class="fas fa-calendar-xmark" aria-hidden="true"></i> Nothing planned <?= $cpH($cpSpan($cpFrom, (string) ($cpG['To'] ?? ''))) ?> <span class="imp-muted">(<?= (int) ($cpG['Days'] ?? 0) ?> days)</span></span>
                                <?php if ($cpEdit) : ?>
                                    <a class="imp-btn imp-btn-secondary" href="<?= $cpH($cpItemBase . '&date=' . $cpFrom . '&campaign=' . $cpId . '&type=social') ?>" data-imp-guard>+ Add a post here</a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($cpRes !== null) :
            $cpAtt = $cpResN($cpRes['Attendance'] ?? null);
            $cpFirst = $cpResN($cpRes['FirstTimers'] ?? null);
            $cpFirstLast = $cpResN($cpRes['FirstTimersLastYear'] ?? null);
            ?>
        <section class="imp-section imp-card impla-card impla-results" id="impla-results" aria-labelledby="impla-results-title">
            <h2 id="impla-results-title"><i class="fas fa-chart-simple" aria-hidden="true"></i> Who came</h2>
            <?php if (!$cpResStarted) : ?>
                <p class="impla-lede">The ORK counts attendance once the campaign starts.</p>
            <?php else : ?>
                <p class="impla-lede">From sign-ins recorded in the ORK, <?= $cpH($cpSpan($cpStart, $cpResThrough !== '' ? $cpResThrough : $cpEnd)) ?><?= $cpResThrough !== '' && $cpResThrough < $cpEnd ? ' (so far)' : '' ?>.</p>
                <ul class="impla-results-list">
                    <?php if ($cpAtt !== null) : ?>
                        <li><strong class="impla-results-n"><?= $cpAtt ?></strong><span><?= $cpAtt === 1 ? 'sign-in' : 'sign-ins' ?> at the events it promotes</span></li>
                    <?php elseif ($cpEdit) : ?>
                        <li class="impla-results-empty">Tick an event above to count who came to it.</li>
                    <?php endif; ?>
                    <?php if ($cpFirst !== null) : ?>
                        <li>
                            <strong class="impla-results-n"><?= $cpFirst ?></strong>
                            <span><?= $cpFirst === 1 ? 'first-time player' : 'first-time players' ?>: their first sign-in ever, here, during these dates
                                <?php if ($cpFirstLast !== null) : ?><span class="impla-sub">Same dates last year: <?= $cpFirstLast ?></span><?php endif; ?>
                            </span>
                        </li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>
            <p class="imp-hint">Counts only, from attendance the ORK already has. No names.</p>
        </section>
        <?php endif; ?>

        <?php if ($cpEdit && ($cpRetroDue || ($cpEnded && $cpRetroSaved)) || (!$cpEdit && $cpRetroSaved)) : ?>
        <section class="imp-section imp-card impla-card impla-retro" id="impla-retro" aria-labelledby="impla-retro-title">
            <?php if ($cpRetroSaved) : ?>
                <h2 id="impla-retro-title">How it went</h2>
                <?php if ($cpRetroNote !== '') : ?><p class="impla-quote"><?= nl2br($cpH($cpRetroNote)) ?></p><?php endif; ?>
                <?php if ($cpResult !== null) : ?>
                    <p class="impla-result"><strong>Result:</strong> <?= $cpTarget > 0 ? $cpResult . ' of ' . $cpH($cpTargetText) : $cpResult . ($cpUnit !== '' ? ' ' . $cpH($cpUnit) : '') ?></p>
                <?php endif; ?>
                <?php if ($cpEdit) : ?>
                    <button type="button" class="imp-btn imp-btn-secondary" id="impla-retro-edit" aria-expanded="false" aria-controls="impla-retro-form"><i class="fas fa-pen" aria-hidden="true"></i><span>Edit</span></button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($cpEdit) : ?>
                <form class="impla-retro-form" id="impla-retro-form" novalidate<?= $cpRetroSaved ? ' hidden' : '' ?>>
                    <?php if (!$cpRetroSaved) : ?><h2 id="impla-retro-title">How did it go?</h2><?php endif; ?>
                    <p class="impla-lede">A few lines for whoever runs this next time: what worked, what to start earlier, what to skip. They see it when they copy this campaign.</p>
                    <div class="imp-field">
                        <label class="imp-label" for="impla-retro-note">What we learned</label>
                        <textarea class="imp-textarea" id="impla-retro-note" maxlength="2000" rows="4"><?= $cpH($cpRetroNote) ?></textarea>
                    </div>
                    <div class="imp-field impla-f-result">
                        <label class="imp-label" for="impla-retro-result">How many did you get? <span class="imp-label-opt">(optional)</span></label>
                        <input type="number" class="imp-input" id="impla-retro-result" value="<?= $cpResult !== null ? $cpResult : '' ?>" min="0" step="1" inputmode="numeric">
                        <?php if ($cpTargetText !== '') : ?><p class="imp-hint">You were aiming for <?= $cpH($cpTargetText) ?></p><?php endif; ?>
                    </div>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save</span></button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        </aside>
        </div>

        <?php if ($cpEdit) : ?>
        <?php
        // 52 weeks on, as often as it takes to be ahead of today: a Saturday campaign stays on Saturdays.
        $cpNextStart = '';
        $cpStartDay = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($cpC['StartDate'] ?? ''));
        if ($cpStartDay !== false) {
            do {
                $cpStartDay = $cpStartDay->modify('+364 days');
            } while ($cpStartDay->format('Y-m-d') < date('Y-m-d'));
            $cpNextStart = $cpStartDay->format('Y-m-d');
        }
        ?>
        <section class="imp-section impla-actions-row" id="impla-copy" aria-label="Copy or delete">
            <div class="imp-form-actions">
                <button type="button" class="imp-btn imp-btn-secondary" id="impla-copy-open" aria-expanded="false" aria-controls="impla-copy-form"><i class="fas fa-clone" aria-hidden="true"></i><span>Copy campaign</span></button>
                <?php if (!empty($cpC['CanDelete'])) : ?>
                    <button type="button" class="imp-btn imp-btn-danger-quiet" id="impla-delete" aria-expanded="false" aria-controls="impla-delete-confirm"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Delete</span></button>
                <?php endif; ?>
            </div>

            <form class="imp-inline-form impla-copy-form" id="impla-copy-form" novalidate hidden>
                <h3>Copy campaign</h3>
                <p class="impla-lede">Run this campaign again. Every item is copied as a draft and moved to fit the new start date; this campaign stays as it is. The copies aren't tied to any event, so pick the new events afterwards.</p>
                <?php if ($cpRetroNote !== '') : ?>
                    <p class="impla-quote">Notes from this campaign: “<?= $cpH($cpRetroNote) ?>”</p>
                <?php endif; ?>
                <div class="impla-fields">
                    <div class="imp-field">
                        <label class="imp-label" for="impla-copy-start">New start date</label>
                        <input type="text" class="imp-input" id="impla-copy-start" value="<?= $cpH($cpNextStart) ?>" autocomplete="off" required aria-describedby="impla-copy-start-hint">
                        <p class="imp-hint" id="impla-copy-start-hint">Set to the same time of year, on the same weekday. Choose any day you like.</p>
                    </div>
                    <div class="imp-field impla-f-wide">
                        <label class="imp-label" for="impla-copy-name">Name <span class="imp-label-opt">(optional)</span></label>
                        <input type="text" class="imp-input" id="impla-copy-name" maxlength="120" autocomplete="off" placeholder="<?= $cpH($cpName . ' (copy)') ?>">
                    </div>
                </div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-clone" aria-hidden="true"></i><span>Make the copy</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                </div>
            </form>

            <?php if (!empty($cpC['CanDelete'])) : ?>
                <div class="imp-confirm impla-delete-confirm" id="impla-delete-confirm" hidden>
                    <p>Delete this campaign? Its items stay on the plan; they just leave the campaign. This can't be undone.</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-danger" data-act="delete">Delete</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="keep">Keep</button>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($cpConfig, $cpFlags) ?: 'null') ?>;</script>
<script src="<?= $cpH($cpJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="<?= $cpH($cpJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $cpH($cpJs('imp/imp-api.js')) ?>"></script>
<?php if (!is_array($ImpBrand ?? null)) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $cpH($cpJs('imp/imp-brand-core.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $cpH($cpJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $cpH($cpJs('imp/imp-plan-campaign.js')) ?>"></script>
