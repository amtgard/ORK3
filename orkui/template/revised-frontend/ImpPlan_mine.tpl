<?php
/**
 * My items (Controller_ImpPlan::mine, page 'mine'; spec PL-S5, PL-S6;
 * planner-design §8.1; plan Ruling P10). The page frame (header, sub-nav)
 * is the route's scope {s}; the list covers every group where the viewer
 * has Marketing access (ImpPlanItem::mine).
 *
 * Top to bottom:
 *   #impla-feed            the "my items" calendar feed (PL-S6): Turn on;
 *                          when on, the private link (read-only), Copy link,
 *                          Reset link and Turn off. Reset and Turn off are
 *                          confirmed in #impla-feed-confirm. Every change goes
 *                          through ImpPlanAjax/feed (kind 'mine') and reloads.
 *   #impla-mine-truncated  when the lib cut the list short.
 *   .impla-mine-group      one section per group, in the lib's order: its
 *                          name, "Open its plan", and one row per item with
 *                          status (icon + word), when, channels or type, and
 *                          the post-now actions: Post now (opens the item's
 *                          post-now kit, &kit=1), Mark posted (a post with no
 *                          channels), Mark done (other work), Skip. The title
 *                          is the link that opens the item. Closed items
 *                          (Posted, Done, Skipped in the last week) show
 *                          their status and no actions.
 *   Layout: the groups (or the empty line) are the main column; the feed
 *                          card is the rail (.imp-cols / .imp-rail), after
 *                          the groups in the DOM.
 *
 * Status and type words: PHP prints a plain fallback; imp-plan-mine.js
 * relabels them from ImpPlanCore.STATUS / TYPES (one source of the words).
 *
 * Data: the shell data of ImpPage::impGate() and $Groups [{Token, ScopeName,
 * Items: [chip]}], $Truncated, $Feed {On, Url}.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, planner: {page:
 * 'mine', groups, feed}}; script-safe (JSON_HEX_TAG, invalid UTF-8
 * substituted).
 */
include __DIR__ . '/Imp_header.tpl';

$myH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$myJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$myCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$myFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$myScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$myToken = (string) ($myScope['token'] ?? 'a');
$myTokenOk = static fn ($t): bool => is_string($t) && preg_match('/^(a|k[1-9][0-9]{0,9}|p[1-9][0-9]{0,9})$/', $t) === 1;

$myGroups = [];
foreach (is_array($Groups ?? null) ? $Groups : [] as $myG) {
    if (!is_array($myG) || !$myTokenOk($myG['Token'] ?? null)) {
        continue;
    }
    $myGroups[] = [
        'Token' => (string) $myG['Token'],
        'ScopeName' => (string) ($myG['ScopeName'] ?? ''),
        'Items' => array_values(array_filter(is_array($myG['Items'] ?? null) ? $myG['Items'] : [], 'is_array')),
    ];
}
$myFeedIn = is_array($Feed ?? null) ? $Feed : [];
$myFeed = ['On' => !empty($myFeedIn['On']), 'Url' => (string) ($myFeedIn['Url'] ?? '')];
$myFeedOn = $myFeed['On'] && $myFeed['Url'] !== '';
$myCount = array_sum(array_map(static fn (array $g): int => count($g['Items']), $myGroups));

// Open statuses (ImpPlanItem::OPEN); everything else is closed.
$myOpen = ['draft', 'awaiting_ok', 'ready', 'scheduled', 'todo', 'in_progress'];
/** A key read as words until the script relabels it ('in_progress' -> 'In progress'). */
$myWords = static fn (string $key): string => ucfirst(str_replace('_', ' ', $key));
/** 'Thu, Mar 5 · 7:00 PM' or 'Thu, Mar 5' (ImpPlanCore.fmtWhen). */
$myWhen = static function (string $date, string $time): string {
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? strtotime($date . ' 00:00:00') : false;
    if ($d === false) {
        return '';
    }
    $out = date('D, M j', $d);
    if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]/', $time)) {
        $out .= ' · ' . date('g:i A', (int) strtotime('2000-01-01 ' . substr($time, 0, 5) . ':00'));
    }
    return $out;
};
$myItemUrl = static fn (string $token, int $id): string => UIR . 'ImpPlan/item/' . $token . '&id=' . $id;

$myConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $myToken,
    'scopeName' => (string) ($myScope['name'] ?? ''),
    'role' => (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member',
    'planner' => [
        'page' => 'mine',
        'groups' => $myGroups,
        'feed' => $myFeed,
    ],
];
?>
<link rel="stylesheet" href="<?= $myH($myCss('revised-frontend/style/imp-plan.css')) ?>">
<link rel="stylesheet" href="<?= $myH($myCss('revised-frontend/style/imp-plan-admin.css')) ?>">

    <div class="impla impla-mine" id="impla-mine-root">
        <div class="imp-msg imp-msg-ok" id="impla-status" role="status" aria-live="polite" hidden></div>
        <div class="imp-msg imp-msg-error" id="impla-error" role="alert" hidden></div>

        <div class="imp-section-head impla-head-row">
            <div>
                <h2>My items <span class="imp-count-pill"><?= (int) $myCount ?></span></h2>
                <p class="impla-lede">Everything assigned to you, in every group where you plan. Posted and done items stay here for a week. When someone assigns an item to you, it shows here, whichever group it belongs to.</p>
            </div>
        </div>


        <div class="imp-cols">
        <div class="impla-main">
        <?php if (!empty($Truncated)) : ?>
            <p class="imp-msg imp-msg-info" id="impla-mine-truncated"><i class="fas fa-circle-info" aria-hidden="true"></i><span>You have more items than this page shows. Open each group's plan to see them all.</span></p>
        <?php endif; ?>

        <?php if ($myGroups === []) : ?>
            <div class="imp-empty-line impla-mine-empty">
                <span><i class="fas fa-mug-hot" aria-hidden="true"></i> Nothing is assigned to you right now.</span>
                <a class="imp-btn imp-btn-secondary imp-btn-sm" href="<?= $myH(UIR . 'ImpPlan/index/' . $myToken) ?>"><i class="fas fa-calendar-days" aria-hidden="true"></i><span>Open the plan</span></a>
            </div>
        <?php endif; ?>

        <?php
        // A post's button is its next step (ImpPlanItem::nextStep): icon, words, link suffix.
        $mySteps = [
            'caption' => ['fas fa-pen', 'Write the caption', ''],
            'image' => ['fas fa-wand-magic-sparkles', 'Make the image', '&go=image'],
            'ready' => ['fas fa-circle-check', 'Look it over', ''],
            'ok' => ['fas fa-eye', 'Open', ''],
            'post' => ['fas fa-paper-plane', 'Post now', '&kit=1'],
        ];
        ?>
        <?php foreach ($myGroups as $myGi => $myG) : ?>
            <section class="imp-section impla-mine-group" aria-labelledby="impla-mine-g<?= (int) $myGi ?>">
                <div class="impla-mine-ghead">
                    <h2 id="impla-mine-g<?= (int) $myGi ?>"><?= $myH($myG['ScopeName']) ?> <span class="imp-count-pill"><?= count($myG['Items']) ?></span></h2>
                    <a class="impla-mine-planlink" href="<?= $myH(UIR . 'ImpPlan/index/' . $myG['Token'] . '&view=list&mine=1') ?>"><i class="fas fa-calendar-days" aria-hidden="true"></i><span>Open <?= $myH($myG['ScopeName']) ?>'s plan</span></a>
                </div>
                <ul class="impla-mine-list">
                    <?php foreach ($myG['Items'] as $myI) :
                        $myId = (int) ($myI['ItemId'] ?? 0);
                        $myItemToken = $myTokenOk($myI['Token'] ?? null) ? (string) $myI['Token'] : $myG['Token'];
                        if ($myId <= 0 || !isset($myI['Title'])) :
                            // A private item this viewer can't open (never their own; kept for safety).
                            ?>
                            <li class="impla-mine-row impla-mine-private"><span class="impla-mine-title">Private item</span><span class="impla-mine-when"><?= $myH($myWhen((string) ($myI['Date'] ?? ''), '')) ?></span></li>
                            <?php
                            continue;
                        endif;
                        $myStatus = (string) ($myI['Status'] ?? '');
                        $myType = (string) ($myI['Type'] ?? 'other');
                        $myIsOpen = in_array($myStatus, $myOpen, true);
                        $myIsPost = $myType === 'social';
                        $myChannels = array_values(array_filter(is_array($myI['ChannelNames'] ?? null) ? $myI['ChannelNames'] : [], 'is_string'));
                        $myUrl = $myItemUrl($myItemToken, $myId);
                        ?>
                        <li class="impla-mine-row" data-item="<?= $myId ?>" data-status="<?= $myH($myStatus) ?>" data-type="<?= $myH($myType) ?>">
                            <div class="impla-mine-main">
                                <span class="impl-status impl-status-<?= $myH($myStatus) ?>" data-status-pill="<?= $myH($myStatus) ?>"><i class="fas fa-circle" aria-hidden="true"></i><span><?= $myH($myWords($myStatus)) ?></span></span>
                                <a class="impla-mine-title" href="<?= $myH($myUrl) ?>"><?= $myH($myI['Title']) ?></a>
                            </div>
                            <div class="impla-mine-meta">
                                <span class="impla-mine-when"><i class="fas fa-clock" aria-hidden="true"></i> <?= $myH($myWhen((string) ($myI['Date'] ?? ''), !empty($myI['HasTime']) ? (string) ($myI['Time'] ?? '') : '')) ?></span>
                                <?php if ($myIsOpen && !empty($myI['PastDue'])) : ?>
                                    <span class="impl-pastdue"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i><span>Past due</span></span>
                                <?php endif; ?>
                                <?php if ($myIsPost && $myChannels !== []) : ?>
                                    <span class="impla-mine-channels"><i class="fas fa-share-nodes" aria-hidden="true"></i> <?= $myH(implode(', ', $myChannels)) ?></span>
                                <?php else : ?>
                                    <span class="impla-mine-type" data-type-label="<?= $myH($myType) ?>"><?= $myH($myWords($myType)) ?></span>
                                <?php endif; ?>
                                <?php if ($myStatus === 'awaiting_ok') : ?>
                                    <span class="impla-mine-note">Waiting for an officer's OK</span>
                                <?php endif; ?>
                            </div>
                            <div class="impla-mine-actions">
                                <?php if ($myIsOpen && $myIsPost) : ?>
                                    <?php $myStep = $mySteps[(string) ($myI['Next'] ?? '')] ?? $mySteps['post']; ?>
                                    <a class="imp-btn imp-btn-primary imp-btn-sm" href="<?= $myH($myUrl . $myStep[2]) ?>"><i class="<?= $myH($myStep[0]) ?>" aria-hidden="true"></i><span><?= $myH($myStep[1]) ?></span></a>
                                    <?php if ($myChannels === []) : ?>
                                        <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="posted"><i class="fas fa-check-double" aria-hidden="true"></i><span>Mark posted</span></button>
                                    <?php endif; ?>
                                <?php elseif ($myIsOpen) : ?>
                                    <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" data-act="done"><i class="fas fa-check-double" aria-hidden="true"></i><span>Mark done</span></button>
                                <?php endif; ?>
                                <?php if ($myIsOpen) : ?>
                                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="skip" data-tip="It stays on the plan, marked Skipped"><i class="fas fa-forward" aria-hidden="true"></i><span>Not doing it</span></button>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
        </div>

        <aside class="imp-rail">
        <section class="imp-card impla-card impla-feed" id="impla-feed" aria-labelledby="impla-feed-title">
            <h3 id="impla-feed-title"><i class="fas fa-calendar-check" aria-hidden="true"></i> My items in my calendar app</h3>
            <?php if ($myFeedOn) : ?>
                <p class="impla-lede">Add this private link to Google, Apple or Outlook Calendar (choose “add by URL” or “subscribe”); your phone's own alerts then remind you. Anyone who has the link can see your items' titles and times, so keep it to yourself.</p>
                <div class="impla-feed-row">
                    <label class="rp-sr-only" for="impla-feed-url">Your private calendar link</label>
                    <input type="text" class="imp-input impla-feed-url" id="impla-feed-url" value="<?= $myH($myFeed['Url']) ?>" readonly>
                    <div class="impla-feed-actions">
                        <button type="button" class="imp-btn imp-btn-primary" data-feed="copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy link</span></button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-feed="reset" aria-controls="impla-feed-confirm" aria-expanded="false" data-tip="Make a new link; the old one stops working"><i class="fas fa-rotate" aria-hidden="true"></i><span>Make a new link</span></button>
                        <button type="button" class="imp-btn imp-btn-danger-quiet" data-feed="disable" aria-controls="impla-feed-confirm" aria-expanded="false"><i class="fas fa-power-off" aria-hidden="true"></i><span>Turn off</span></button>
                    </div>
                </div>
                <p class="impla-feed-copied" id="impla-feed-copied" role="status" aria-live="polite"></p>
                <div class="imp-confirm impla-feed-confirm" id="impla-feed-confirm" hidden>
                    <p data-fill="question">Make a new link?</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-danger" data-act="confirm">Make a new link</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Keep it</button>
                    </div>
                </div>
            <?php else : ?>
                <p class="impla-lede">See your items in Google, Apple or Outlook Calendar, with your phone's own alerts. It shares titles, times and channel names only, never captions, notes or contact details.</p>
                <div class="imp-form-actions">
                    <button type="button" class="imp-btn imp-btn-primary" data-feed="enable"><i class="fas fa-calendar-plus" aria-hidden="true"></i><span>Get my calendar link</span></button>
                </div>
            <?php endif; ?>
            <div class="imp-msg imp-msg-error impla-feed-error" role="alert" hidden></div>
        </section>
        </aside>
        </div>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($myConfig, $myFlags) ?: 'null') ?>;</script>
<script src="<?= $myH($myJs('revised.js')) ?>"></script>
<script src="<?= $myH($myJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $myH($myJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $myH($myJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $myH($myJs('imp/imp-plan-mine.js')) ?>"></script>
