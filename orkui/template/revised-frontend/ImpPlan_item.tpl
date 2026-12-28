<?php
/**
 * Planner item page (Controller_ImpPlan::item; spec §5.7 PL-M2, PL-M6–PL-M8,
 * PL-M10, PL-M11, §7.4 item 7; planner-design §8.1, §8.3).
 *
 * One item, edited in place on a card shaped like the thing it plans (house
 * rule: no side inspector of raw fields). A social post is a mock post: the
 * image slot on top (thumbnails by size with Download, Replace and Remove;
 * when empty, Make the image and "Image ready elsewhere"), the caption typed
 * into the post with the Insert menu, per-channel counters and warnings. Other
 * types swap the post for their own body: print (Make the flyer, the linked
 * design with "Open the design"), press (outlet, contact, follow-up, linked
 * Press Kit items with Copy download link or the not-public note, Add the
 * press letter), listing, in person, newsletter / other. The meta row holds
 * date and time (Flatpickr altInput, Any time, the zone note), channels, the
 * assignee picker, campaign, event, Private and internal notes, then Save and
 * Delete (an in-page confirm row).
 *
 * The post-now kit comes first when the item is Ready or Scheduled or the
 * URL has &kit=1; otherwise it waits, hidden, behind the next step's **Post
 * now** (or **Where it went** on a posted item). imp-plan-item.js fills its rows.
 *
 * The card leads with the one next step (#imp-plan-step, ImpPlanCore.nextStep):
 * write the caption, make the image, mark it ready, post it. Every other status
 * is under Change status. A post's caption can **Start from an idea**
 * (#imp-plan-ideas, ImpPlanAjax/ideas): words filled in from the event, the
 * next park day and the brand. What most posts never need (campaign, private,
 * notes, repeat, history) is under **More options**.
 *
 * Access 'read' (a roll-up item) renders a read-only card with the group's
 * pill and no controls; access 'suggestion' (an ask to share from a parent
 * group, PL-S1) is the same card with **Add to our plan** and **Dismiss**
 * (behind an in-page confirm row). A Posted or Done item renders its fields
 * disabled behind "Edit anyway".
 *
 * Second wave (Task 85; planner-design §8.3): **Customize for {channel}**
 * blocks under the caption, one per choosable channel (shown while the
 * channel is chosen), each with its own counter (PL-S10); hosts for the
 * "How we sound" strip and the required-hashtag offer, which
 * imp-plan-item.js fills from window.ImpBrand (PL-S10); **Attach an image
 * made elsewhere** with its two required ticks and the no-minors rule
 * (PL-S11); **Repeat…**, the series rule builder, or "This item repeats"
 * with Stop repeating (PL-S3); Private as a switch (PL-S2); and the
 * History list, loaded when opened (PL-S14).
 *
 * Data: the shell data of ImpPage::impGate() and $Item (ImpPlanItem::get, or
 * null with $NewDefaults for a new item), $ItemAccess, $CanDelete, $OpenKit,
 * $Channels, $People, $Campaigns, $Settings, $EventFacts, $KitPicker,
 * $StudioUrl, $PrintUrl, $PressUrl, $IsManager, $EventChoices.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, planner: {page: 'item',
 * item, access, canDelete, newDefaults, openKit, channels, people, campaigns,
 * settings, eventFacts, kitPicker, studioUrl, printUrl, pressUrl, isManager,
 * uid}}. No brand of its own: the scripts read window.ImpBrand (spec Ruling
 * R10). Script-safe (JSON_HEX_TAG, invalid UTF-8 substituted).
 */
$impShowRule = true;
include __DIR__ . '/Imp_header.tpl';

$piH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$piJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$piCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$piFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
$piStr = static fn ($v): string => is_scalar($v) ? (string) $v : '';
$piArr = static fn ($v): array => is_array($v) ? $v : [];

$piScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$piToken = (string) ($piScope['token'] ?? 'a');
$piScopeName = (string) ($piScope['name'] ?? '');
$piItem = is_array($Item ?? null) ? $Item : null;
$piNew = $piItem === null;
$piDefaults = is_array($NewDefaults ?? null) ? $NewDefaults : [];
$piAccess = $piNew ? 'edit' : (string) ($ItemAccess ?? 'read');
$piRead = $piAccess !== 'edit';
$piSuggest = !$piNew && $piAccess === 'suggestion';
$piCanDelete = !$piNew && !$piRead && !empty($CanDelete);
$piStudio = $piStr($StudioUrl ?? '');
$piPrint = $piStr($PrintUrl ?? '');
$piPress = $piStr($PressUrl ?? '');
$piChannels = $piArr($Channels ?? null);
$piPeople = $piArr($People ?? null);
$piCampaigns = $piArr($Campaigns ?? null);
$piKitPicker = $piArr($KitPicker ?? null);

$piTypes = [
    'social' => [ImpPlanItem::TYPE_LABELS['social'], 'fas fa-comment-dots'],
    'print' => [ImpPlanItem::TYPE_LABELS['print'], 'fas fa-print'],
    'press' => [ImpPlanItem::TYPE_LABELS['press'], 'fas fa-newspaper'],
    'listing' => [ImpPlanItem::TYPE_LABELS['listing'], 'fas fa-calendar-plus'],
    'newsletter' => [ImpPlanItem::TYPE_LABELS['newsletter'], 'fas fa-envelope-open-text'],
    'in_person' => [ImpPlanItem::TYPE_LABELS['in_person'], 'fas fa-people-group'],
    'other' => [ImpPlanItem::TYPE_LABELS['other'], 'fas fa-thumbtack'],
];
$piStatuses = [
    'draft' => [ImpPlanItem::STATUS_LABELS['draft'], 'fas fa-pen'],
    'awaiting_ok' => [ImpPlanItem::STATUS_LABELS['awaiting_ok'], 'fas fa-hourglass-half'],
    'ready' => [ImpPlanItem::STATUS_LABELS['ready'], 'fas fa-circle-check'],
    'scheduled' => [ImpPlanItem::STATUS_LABELS['scheduled'], 'fas fa-clock'],
    'posted' => [ImpPlanItem::STATUS_LABELS['posted'], 'fas fa-check-double'],
    'todo' => [ImpPlanItem::STATUS_LABELS['todo'], 'fas fa-circle'],
    'in_progress' => [ImpPlanItem::STATUS_LABELS['in_progress'], 'fas fa-bars-progress'],
    'done' => [ImpPlanItem::STATUS_LABELS['done'], 'fas fa-check-double'],
    'skipped' => [ImpPlanItem::STATUS_LABELS['skipped'], 'fas fa-forward'],
];
$piSizes = ['ig_square' => 'Square', 'ig_portrait' => 'Portrait', 'story' => 'Story', 'landscape' => 'Landscape'];

$piType = $piNew ? (isset($piTypes[$piStr($piDefaults['Type'] ?? '')]) ? $piStr($piDefaults['Type']) : 'social') : $piStr($piItem['Type'] ?? 'social');
if (!isset($piTypes[$piType])) {
    $piType = 'other';
}
$piStatus = $piNew ? ($piType === 'social' ? 'draft' : 'todo') : $piStr($piItem['Status'] ?? 'draft');
$piLocked = !$piNew && !empty($piItem['Locked']);
$piDis = $piLocked ? ' disabled' : '';
$piTypeEditable = $piNew || in_array($piStatus, ['draft', 'todo'], true);
$piDetails = $piArr($piItem['Details'] ?? null);
$piDetail = static fn (string $k) => $piDetails[$k] ?? '';
$piAssets = $piArr($piItem['Assets'] ?? null);
$piItemChannels = $piArr($piItem['Channels'] ?? null);
$piTitle = $piStr($piNew ? ($piDefaults['Title'] ?? '') : ($piItem['Title'] ?? ''));
$piCaption = $piStr($piNew ? ($piDefaults['Caption'] ?? '') : ($piItem['Caption'] ?? ''));
$piDate = $piNew ? $piStr($piDefaults['Date'] ?? '') : $piStr($piItem['Date'] ?? '');
$piHasTime = $piNew ? $piStr($piDefaults['Time'] ?? '') !== '' : !empty($piItem['HasTime']);
$piTime = $piHasTime ? $piStr($piNew ? $piDefaults['Time'] : ($piItem['Time'] ?? '')) : '';
$piCampaignId = $piNew ? (int) ($piDefaults['CampaignId'] ?? 0) : (int) ($piItem['CampaignId'] ?? 0);

/** 'Thu, Mar 5 · 7:00 PM' from a Y-m-d date and an optional H:i time. */
$piWhen = static function (string $date, string $time): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($d === false) {
        return '';
    }
    $out = $d->format('D, M j');
    $t = $time !== '' ? DateTimeImmutable::createFromFormat('!H:i', substr($time, 0, 5)) : false;
    return $t !== false ? $out . ' · ' . $t->format('g:i A') : $out;
};
$piWhenText = $piWhen($piDate, $piTime);

$piUsable = static fn (array $a): bool => ($a['Kind'] ?? '') === 'image' && empty($a['Blocked']) && empty($a['Gone']);
$piUsableCount = count(array_filter($piAssets, $piUsable));
$piKitFirst = !$piNew && $piType === 'social' && (in_array($piStatus, ['ready', 'scheduled'], true) || !empty($OpenKit));
$piShowKit = !$piNew && !$piRead && $piType === 'social';

$piFile = static fn (int $id, string $variant, bool $dl = false): string => UIR . 'ImpPlan/file/' . $id . '.' . $variant . ($dl ? '&dl=1' : '');
/**
 * The studio link that replaces asset row $a, opened on that asset's size (the
 * item's link carries its first size). Without a size key the link's own &size= stays.
 */
$piReplace = static function (array $a) use ($piStudio): string {
    if ($piStudio === '') {
        return '';
    }
    $size = (string) ($a['SizeKey'] ?? '');
    $base = (string) preg_replace($size !== '' ? '/&(?:replace|size)=[^&]*/' : '/&replace=[^&]*/', '', $piStudio);
    return $base . ($size !== '' ? '&size=' . rawurlencode($size) : '') . '&replace=' . (int) ($a['AssetId'] ?? 0);
};
$piSizeLabel = static function (array $a) use ($piSizes): string {
    $key = (string) ($a['SizeKey'] ?? '');
    $name = $piSizes[$key] ?? ($key !== '' ? ucfirst(str_replace('_', ' ', $key)) : 'Image');
    $w = (int) ($a['Width'] ?? 0);
    $h = (int) ($a['Height'] ?? 0);
    return $w > 0 && $h > 0 ? $name . ' · ' . $w . '×' . $h : $name;
};
$piStatusPill = static function (string $key, string $id = '') use ($piStatuses, $piH): string {
    [$label, $icon] = $piStatuses[$key] ?? [ucfirst($key), 'fas fa-circle'];
    return '<span class="impl-status impl-status-' . $piH($key) . '"' . ($id !== '' ? ' id="' . $piH($id) . '"' : '') . '>'
        . '<i class="' . $piH($icon) . '" aria-hidden="true"></i><span>' . $piH($label) . '</span></span>';
};

// The channel chips: the scope's active channels, then any of the item's own that are archived.
$piChoosable = [];
foreach ($piChannels as $c) {
    if (!empty($c['Active'])) {
        $piChoosable[(int) $c['ChannelId']] = $c;
    }
}
$piChosen = [];
foreach ($piNew ? $piArr($piDefaults['ChannelIds'] ?? null) : [] as $cid) {
    if (isset($piChoosable[(int) $cid])) {
        $piChosen[(int) $cid] = $piChoosable[(int) $cid];
    }
}
foreach ($piItemChannels as $c) {
    $piChosen[(int) $c['ChannelId']] = $c;
    if (!isset($piChoosable[(int) $c['ChannelId']])) {
        $piChoosable[(int) $c['ChannelId']] = $c;
    }
}
$piKitNames = implode(', ', array_map(static fn (array $c): string => (string) ($c['Name'] ?? ''), $piItemChannels));
$piKitHead = 'Ready to post' . ($piKitNames !== '' ? ' · ' . $piKitNames : '') . ($piWhenText !== '' ? ' · ' . $piWhenText : '');

// Second wave: the image made elsewhere, the repeat builder.
$piElsewhere = !$piNew && !$piRead && !$piLocked;
$piElseSize = $piStr($piDetails['size'] ?? '');
if (!isset($piSizes[$piElseSize])) {
    $piElseSize = $piStr($piItemChannels[0]['DefaultSize'] ?? '');
}
if (!isset($piSizes[$piElseSize])) {
    $piElseSize = 'ig_square';
}
$piSizeDims = ['ig_square' => '1080×1080', 'ig_portrait' => '1080×1350', 'story' => '1080×1920', 'landscape' => '1200×630'];
$piSeriesId = (int) ($piItem['SeriesId'] ?? 0);
$piDateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $piDate);
$piWeekday = $piDateObj !== false ? (int) $piDateObj->format('N') : 1;
$piWeekOfMonth = $piDateObj !== false ? (int) ceil((int) $piDateObj->format('j') / 7) : 1;
$piUntilMax = $piDateObj !== false ? $piDateObj->modify('+366 days')->format('Y-m-d') : '';
$piWeekdays = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$piWeeks = [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => 'last'];

$piEvent = $piArr($piItem['Event'] ?? null);
$piFacts = is_array($EventFacts ?? null) ? $EventFacts : null;
$piEventName = $piStr($piEvent['Name'] ?? ($piFacts['Name'] ?? ''));
$piEventId = (int) ($piNew ? ($piDefaults['EventDetailId'] ?? 0) : ($piItem['EventDetailId'] ?? 0));
$piEventChoices = $piArr($EventChoices ?? null);

// Whoever adds an item is on it until they say otherwise.
$piAssignee = (int) ($piNew ? ($piDefaults['AssigneeId'] ?? 0) : ($piItem['AssigneeId'] ?? 0));
$piAssigneeName = $piStr($piItem['AssigneePersona'] ?? '');
foreach ($piNew ? $piPeople : [] as $pp) {
    if ((int) ($pp['MundaneId'] ?? 0) === $piAssignee) {
        $piAssigneeName = $piStr($pp['Persona'] ?? '');
    }
}
$piAssignee = $piAssigneeName !== '' ? $piAssignee : 0;

// More options opens by itself when something in it is already in use.
$piMoreOpen = $piCampaignId > 0 || !empty($piItem['Private']) || $piSeriesId > 0;
$piNotes = $piStr($piItem['Notes'] ?? '');
$piHasOwnWords = array_filter($piItemChannels, static fn (array $c): bool => trim((string) ($c['CaptionOverride'] ?? '')) !== '') !== [];

$piConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $piToken,
    'scopeName' => $piScopeName,
    'planner' => [
        'page' => 'item',
        'item' => $piItem,
        'access' => $piAccess,
        'canDelete' => $piCanDelete,
        'newDefaults' => $piNew ? $piDefaults : null,
        'openKit' => !empty($OpenKit),
        'channels' => $piChannels,
        'people' => $piPeople,
        'campaigns' => $piCampaigns,
        'settings' => is_array($Settings ?? null) ? $Settings : null,
        'eventFacts' => $piFacts,
        'kitPicker' => $piKitPicker,
        'studioUrl' => $piStudio,
        'printUrl' => $piPrint,
        'pressUrl' => $piPress,
        'isManager' => !empty($IsManager),
        'uid' => (int) ($Uid ?? 0),
    ],
];

/** A labelled text input for details key $key. */
$piText = static function (string $key, string $label, $value, int $max, string $type = 'text', string $hint = '') use ($piH, $piDis): string {
    $id = 'impl-d-' . $key;
    return '<div class="impl-item-field"><label class="imp-label" for="' . $id . '">' . $piH($label) . '</label>'
        . '<input class="imp-input" type="' . $piH($type) . '" id="' . $id . '" data-detail="' . $piH($key) . '" data-lockable'
        . ($max > 0 ? ' maxlength="' . $max . '"' : '') . ' value="' . $piH($value) . '"' . $piDis . '>'
        . ($hint !== '' ? '<p class="imp-hint">' . $piH($hint) . '</p>' : '') . '</div>';
};
/** A labelled select for details key $key; $opts value => label. */
$piSelect = static function (string $key, string $label, string $value, array $opts) use ($piH, $piDis): string {
    $id = 'impl-d-' . $key;
    $out = '<div class="impl-item-field"><label class="imp-label" for="' . $id . '">' . $piH($label) . '</label>'
        . '<select class="imp-input" id="' . $id . '" data-detail="' . $piH($key) . '" data-lockable' . $piDis . '>';
    foreach ($opts as $v => $l) {
        $out .= '<option value="' . $piH($v) . '"' . ((string) $v === $value ? ' selected' : '') . '>' . $piH($l) . '</option>';
    }
    return $out . '</select></div>';
};
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="<?= $piH($piCss('revised-frontend/style/imp-plan.css')) ?>">
<link rel="stylesheet" href="<?= $piH($piCss('revised-frontend/style/imp-plan-item.css')) ?>">

    <div class="impl-item" id="imp-plan-item" data-type="<?= $piH($piType) ?>" data-access="<?= $piH($piAccess) ?>">
        <p class="impl-item-back"><a href="<?= $piH(UIR . 'ImpPlan/index/' . $piToken . ($piDate !== '' ? '&date=' . $piDate : '')) ?>" data-imp-guard><i class="fas fa-arrow-left" aria-hidden="true"></i><span>Back to the plan</span></a></p>

        <div class="imp-msg imp-msg-ok" id="imp-plan-msg" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imp-plan-error" role="alert" hidden></div>
        <div class="rp-sr-only" id="imp-plan-live" role="status" aria-live="polite" aria-atomic="true"></div>

<?php if (!$piRead) : ?>
        <div class="imp-msg imp-msg-warning impl-item-conflict" id="imp-plan-conflict" role="alert" hidden>
            <i class="fas fa-code-merge" aria-hidden="true"></i>
            <div class="impl-item-conflict-body">
                <p id="imp-plan-conflict-text"></p>
                <div class="impl-item-actions">
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="conflict-reload">Reload their version</button>
                    <button type="button" class="imp-btn imp-btn-primary" data-act="conflict-keep">Keep mine</button>
                </div>
            </div>
        </div>
<?php endif; ?>

<?php if ($piShowKit) : ?>
        <section class="imp-card impl-kit" id="imp-plan-kit" aria-labelledby="imp-plan-kit-title"<?= $piKitFirst ? '' : ' hidden' ?>>
            <h2 id="imp-plan-kit-title"><i class="fas fa-paper-plane" aria-hidden="true"></i><span><?= $piH($piKitHead) ?></span></h2>
            <ol class="impl-kit-lede"><li>Copy the caption and image.</li><li>Open the channel and post it there yourself.</li><li>Come back here and tap Mark posted.</li></ol>
            <p class="impl-kit-tip" id="imp-plan-kit-tip" hidden></p>
            <ul class="impl-kit-rows" id="imp-plan-kit-rows"></ul>
            <div class="impl-kit-all" id="imp-plan-kit-all" hidden></div>
        </section>
<?php endif; ?>

<?php if ($piRead) : ?>
        <article class="imp-card impl-item-card impl-item-ro" id="imp-plan-card" aria-labelledby="imp-plan-title">
            <div class="impl-item-head">
                <span class="impl-item-group"><i class="fas fa-people-group" aria-hidden="true"></i><span><?= $piH($piItem['ScopeName'] ?? '') ?></span></span>
                <span class="impl-item-type"><i class="<?= $piH($piTypes[$piType][1]) ?>" aria-hidden="true"></i><span><?= $piH($piTypes[$piType][0]) ?></span></span>
                <?= $piStatusPill($piStatus) ?>
            </div>
            <h2 class="impl-item-title-ro" id="imp-plan-title"><?= $piH($piTitle) ?></h2>
            <p class="impl-item-when"><i class="fas fa-calendar-day" aria-hidden="true"></i><span><?= $piH($piWhenText !== '' ? $piWhenText : $piDate) ?></span></p>
            <p class="imp-hint">This is <?= $piH($piItem['ScopeName'] ?? '') ?>'s plan. You can read it here; their team edits it.</p>
            <?php if ($piItemChannels !== []) : ?>
                <ul class="impl-item-chans-ro">
                    <?php foreach ($piItemChannels as $c) : ?>
                        <li><i class="<?= $piH($c['Icon'] ?? 'fas fa-bullhorn') ?>" aria-hidden="true"></i><span><?= $piH($c['Name'] ?? '') ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php $piShown = array_values(array_filter($piAssets, $piUsable)); ?>
            <?php if ($piShown !== []) : ?>
                <div class="impl-item-images">
                    <?php foreach ($piShown as $a) : ?>
                        <figure class="impl-item-tile">
                            <img src="<?= $piH($piFile((int) $a['AssetId'], 'thumb')) ?>" alt="<?= $piH($a['AltText'] ?? '') ?>" loading="lazy">
                            <figcaption><?= $piH($piSizeLabel($a)) ?></figcaption>
                        </figure>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($piStr($piItem['Caption'] ?? '') !== '') : ?>
                <p class="impl-item-caption-ro"><?= $piH($piItem['Caption']) ?></p>
            <?php endif; ?>
            <?php if ($piEventName !== '') : ?>
                <p class="impl-item-event"><i class="fas fa-calendar" aria-hidden="true"></i><span><?= $piH($piEventName) ?></span></p>
            <?php endif; ?>
            <?php if ($piSuggest) : ?>
                <div class="impl-item-ask" id="imp-plan-ask" data-source="<?= (int) ($piItem['ItemId'] ?? 0) ?>">
                    <p class="impl-item-ask-head"><i class="fas fa-share-nodes" aria-hidden="true"></i><span><?= $piH($piItem['ScopeName'] ?? '') ?> asks you to share this</span></p>
                    <?php if ($piStr($piItem['AskShareNote'] ?? '') !== '') : ?>
                        <p class="impl-item-ask-note"><?= $piH($piItem['AskShareNote']) ?></p>
                    <?php endif; ?>
                    <p class="imp-hint">Add to our plan makes a Draft copy on your calendar, with its caption and images, for your team to adjust and post.</p>
                    <div class="impl-item-actions">
                        <button type="button" class="imp-btn imp-btn-primary" data-act="adopt"><i class="fas fa-calendar-plus" aria-hidden="true"></i><span>Add to our plan</span></button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="dismiss" aria-expanded="false" aria-controls="imp-plan-confirm-dismiss"><i class="fas fa-xmark" aria-hidden="true"></i><span>Dismiss</span></button>
                    </div>
                    <div class="imp-confirm impl-item-confirm" id="imp-plan-confirm-dismiss" hidden>
                        <p>Dismiss this ask? It leaves your list of asks. <?= $piH($piItem['ScopeName'] ?? '') ?>'s plan keeps it.</p>
                        <div class="imp-form-actions">
                            <button type="button" class="imp-btn imp-btn-danger" data-act="dismiss-go">Dismiss</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="dismiss-keep">Keep it</button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </article>
<?php else : ?>
        <article class="imp-card impl-item-card" id="imp-plan-card" aria-labelledby="imp-plan-title-label">
            <div class="impl-item-head">
                <?php if ($piTypeEditable) : ?>
                    <label class="imp-label" for="imp-plan-type">What kind of item is it?</label>
                    <select class="imp-input impl-item-typesel" id="imp-plan-type" data-field="Type">
                        <?php foreach ($piTypes as $k => [$label]) : ?>
                            <option value="<?= $piH($k) ?>"<?= $k === $piType ? ' selected' : '' ?>><?= $piH($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <span class="impl-item-type"><i class="<?= $piH($piTypes[$piType][1]) ?>" aria-hidden="true"></i><span><?= $piH($piTypes[$piType][0]) ?></span></span>
                <?php endif; ?>
                <?php if (!$piNew) : ?>
                    <div class="impl-item-statusbox" id="imp-plan-status-control" role="group" aria-label="Status">
                        <?= $piStatusPill($piStatus, 'imp-plan-status') ?>
                        <details class="impl-item-morestatus" id="imp-plan-status-more">
                            <summary>Change status</summary>
                            <div class="impl-item-next-list" id="imp-plan-status-next"></div>
                        </details>
                    </div>
                <?php endif; ?>
                <?php if ($piShowKit && $piLocked) : ?>
                    <button type="button" class="imp-btn imp-btn-secondary impl-item-postnow" id="imp-plan-postnow" data-act="postnow"><i class="fas fa-paper-plane" aria-hidden="true"></i><span>Where it went</span></button>
                <?php endif; ?>
            </div>

            <?php if (!$piNew && !empty($piItem['PastDue'])) : ?>
                <p class="impl-item-pastdue"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i><span>Past due</span></p>
            <?php endif; ?>
            <?php if (!$piNew) : ?>
                <p class="imp-msg imp-msg-info" id="imp-plan-sentback"<?= $piStr($piItem['SendbackNote'] ?? '') === '' ? ' hidden' : '' ?>><i class="fas fa-reply" aria-hidden="true"></i><span>An officer asked for a change: <b>“<?= $piH($piItem['SendbackNote'] ?? '') ?>”</b></span></p>
            <?php endif; ?>
            <?php if ($piLocked) : ?>
                <div class="imp-msg imp-msg-info impl-item-locked">
                    <i class="fas fa-lock" aria-hidden="true"></i>
                    <span>This item is <?= $piH($piStatuses[$piStatus][0] ?? $piStatus) ?>, so its fields are locked against accidental edits.</span>
                    <button type="button" class="imp-btn imp-btn-link" data-act="unlock">Edit anyway</button>
                </div>
            <?php endif; ?>

            <?php if (!$piNew && !$piLocked) : ?>
                <div class="impl-item-step" id="imp-plan-step" role="group" aria-label="Next step" hidden></div>
                <?php if (!empty($IsManager)) : ?>
                    <form class="imp-inline-form" id="imp-plan-sendback" novalidate hidden>
                        <label class="imp-label" for="imp-plan-sendback-note">What needs changing?</label>
                        <textarea class="imp-textarea" id="imp-plan-sendback-note" name="note" rows="3" maxlength="300" aria-required="true"></textarea>
                        <p class="imp-hint">The person who made it gets your note, and the post goes back to a draft.</p>
                        <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                        <div class="imp-form-actions">
                            <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-reply" aria-hidden="true"></i><span>Send it back</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="sendback-cancel">Cancel</button>
                        </div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>

            <label class="imp-label impl-item-titlelabel" for="imp-plan-title"><span id="imp-plan-title-label">Title</span> <span class="imp-label-opt">(a name for your plan; it isn't posted)</span></label>
            <input class="impl-item-title" type="text" id="imp-plan-title" data-field="Title" data-lockable maxlength="160" required
                   placeholder="e.g. “Park day this Saturday”" value="<?= $piH($piTitle) ?>"<?= $piDis ?>>

            <div class="impl-item-main">
            <?php /* ---- Social post: the mock post ---- */ ?>
            <div class="impl-item-body impl-item-post" data-type-body="social"<?= $piType === 'social' ? '' : ' hidden' ?>>
                <div class="impl-item-slot" id="imp-plan-images">
                    <?php if ($piNew) : ?>
                        <div class="impl-item-slot-empty">
                            <i class="fas fa-image" aria-hidden="true"></i>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="make-image"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Make the image</span></button>
                            <span class="imp-hint">Opens Posts. This item is added to the plan first.</span>
                        </div>
                    <?php else : ?>
                        <?php foreach ($piAssets as $a) : ?>
                            <?php if (($a['Kind'] ?? '') !== 'image') { continue; } ?>
                            <?php $aid = (int) $a['AssetId']; ?>
                            <?php if (!empty($a['Blocked']) || !empty($a['Gone'])) : ?>
                                <div class="impl-item-tile impl-item-tile-blocked" data-asset-tile>
                                    <p><i class="fas fa-ban" aria-hidden="true"></i><span>The photo in this image was taken down. Make a new image.</span></p>
                                    <div class="impl-item-actions">
                                        <?php if ($piStudio !== '') : ?>
                                            <a class="imp-btn imp-btn-primary" href="<?= $piH($piReplace($a)) ?>" data-replace-asset="<?= $aid ?>" data-replace-size="<?= $piH($a['SizeKey'] ?? '') ?>" data-imp-guard>Make a new image</a>
                                        <?php endif; ?>
                                        <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="asset-remove" data-asset="<?= $aid ?>">Remove</button>
                                    </div>
                                    <div class="imp-confirm impl-item-asset-confirm" data-asset-confirm hidden>
                                        <p>Remove this image from the item?</p>
                                        <div class="imp-form-actions">
                                            <button type="button" class="imp-btn imp-btn-danger" data-act="asset-remove" data-asset="<?= $aid ?>">Remove</button>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-asset-keep>Keep</button>
                                        </div>
                                    </div>
                                </div>
                            <?php else : ?>
                                <figure class="impl-item-tile" data-asset-tile>
                                    <img src="<?= $piH($piFile($aid, 'thumb')) ?>" alt="<?= $piH($a['AltText'] ?? '') ?>" loading="lazy">
                                    <figcaption>
                                        <span class="impl-item-size"><?= $piH($piSizeLabel($a)) ?></span>
                                        <?php if ($piStr($a['CreditLine'] ?? '') !== '') : ?>
                                            <span class="impl-item-credit"><?= $piH($a['CreditLine']) ?></span>
                                        <?php endif; ?>
                                    </figcaption>
                                    <div class="impl-item-actions">
                                        <a class="imp-btn imp-btn-secondary" href="<?= $piH($piFile($aid, 'full', true)) ?>" download><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>
                                        <?php if ($piStudio !== '') : ?>
                                            <a class="imp-btn imp-btn-secondary" href="<?= $piH($piReplace($a)) ?>" data-replace-asset="<?= $aid ?>" data-replace-size="<?= $piH($a['SizeKey'] ?? '') ?>" data-imp-guard><i class="fas fa-arrows-rotate" aria-hidden="true"></i><span>Replace</span></a>
                                        <?php endif; ?>
                                        <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="asset-remove" data-asset="<?= $aid ?>"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Remove</span></button>
                                    </div>
                                    <div class="imp-confirm impl-item-asset-confirm" data-asset-confirm hidden>
                                        <p>Remove this image from the item? The file is deleted; the photo stays in the library.</p>
                                        <div class="imp-form-actions">
                                            <button type="button" class="imp-btn imp-btn-danger" data-act="asset-remove" data-asset="<?= $aid ?>">Remove</button>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-asset-keep>Keep</button>
                                        </div>
                                    </div>
                                </figure>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <div class="impl-item-slot-empty" id="imp-plan-noimage"<?= $piUsableCount > 0 ? ' hidden' : '' ?>>
                            <i class="fas fa-image" aria-hidden="true"></i>
                            <?php if ($piStudio !== '') : ?>
                                <a class="imp-btn imp-btn-secondary" href="<?= $piH($piStudio) ?>" data-act="make-image"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Make the image</span></a>
                            <?php else : ?>
                                <span>No image yet.</span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <label class="imp-check impl-item-elsewhere"<?= $piNew ? ' hidden' : '' ?>>
                        <input type="checkbox" data-field="ImageElsewhere" data-lockable<?= !empty($piItem['ImageElsewhere']) ? ' checked' : '' ?><?= $piDis ?>>
                        <span>Our image is somewhere else; don't ask for one here</span>
                    </label>
                    <?php if ($piElsewhere) : ?>
                        <div class="impl-item-attach">
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="elsewhere-open" aria-expanded="false" aria-controls="imp-plan-elsewhere"><i class="fas fa-upload" aria-hidden="true"></i><span>Upload an image we already have</span></button>
                            <div class="impl-item-elsewhere-form" id="imp-plan-elsewhere" role="group" aria-labelledby="imp-plan-elsewhere-title" hidden>
                                <h3 id="imp-plan-elsewhere-title">Upload an image we already have</h3>
                                <p class="impl-item-rule"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><strong>Photos may never show anyone under 18.</strong></p>
                                <div class="impl-item-field">
                                    <label class="imp-label" for="imp-plan-elsewhere-file">The image</label>
                                    <input class="imp-input" type="file" id="imp-plan-elsewhere-file" accept="image/jpeg,image/png,image/webp">
                                    <p class="imp-hint">A JPEG, PNG or WebP. Over 5 MB, it is made smaller before it is sent.</p>
                                </div>
                                <div class="impl-item-grid">
                                    <div class="impl-item-field">
                                        <label class="imp-label" for="imp-plan-elsewhere-size">Which shape is it?</label>
                                        <select class="imp-input" id="imp-plan-elsewhere-size">
                                            <?php foreach ($piSizes as $k => $label) : ?>
                                                <option value="<?= $piH($k) ?>"<?= $k === $piElseSize ? ' selected' : '' ?>><?= $piH($label . ' · ' . $piSizeDims[$k]) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="impl-item-field">
                                        <label class="imp-label" for="imp-plan-elsewhere-alt">Describe the picture (alt text, read aloud to people who can't see it)</label>
                                        <input class="imp-input" type="text" id="imp-plan-elsewhere-alt" maxlength="1000" placeholder="e.g. Two fighters cross swords at sunset">
                                    </div>
                                </div>
                                <label class="imp-check impl-item-attest"><input type="checkbox" id="imp-plan-elsewhere-minors" data-attest="noMinors"><span>No one in this image is under 18</span></label>
                                <label class="imp-check impl-item-attest"><input type="checkbox" id="imp-plan-elsewhere-consent" data-attest="consent"><span>Everyone recognizable agreed to be shown</span></label>
                                <ul class="impl-item-missing" id="imp-plan-elsewhere-missing" aria-live="polite" hidden></ul>
                                <div class="impl-item-actions">
                                    <button type="button" class="imp-btn imp-btn-primary" data-act="elsewhere-go"><i class="fas fa-paperclip" aria-hidden="true"></i><span>Upload image</span></button>
                                    <button type="button" class="imp-btn imp-btn-secondary" data-act="elsewhere-cancel">Cancel</button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="impl-item-mock">
                    <div class="impl-item-mock-head">
                        <span class="impl-item-mock-avatar" aria-hidden="true"><i class="fas fa-shield-halved"></i></span>
                        <span class="impl-item-mock-name"><?= $piH($piScopeName) ?></span>
                    </div>
                    <label class="imp-label impl-item-caplabel" for="imp-plan-caption">Caption <span class="imp-label-opt">(the words people will read)</span></label>
                    <textarea class="impl-item-caption" id="imp-plan-caption" data-field="Caption" data-lockable maxlength="5000" rows="4"
                              placeholder="Write the caption, or start from an idea"<?= $piDis ?>><?= $piH($piCaption) ?></textarea>
                    <p class="impl-item-tip" id="imp-plan-idea-tip" role="status" hidden></p>
                    <div class="impl-item-captools">
                        <button type="button" class="imp-btn imp-btn-secondary impl-item-ideabtn" data-act="ideas" aria-expanded="false" aria-controls="imp-plan-ideas" data-lockable<?= $piDis ?>><i class="fas fa-lightbulb" aria-hidden="true"></i><span>Start from an idea</span></button>
                        <div class="impl-item-insert">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-plan-insert" aria-haspopup="menu" aria-expanded="false" aria-controls="imp-plan-insert-menu" data-lockable<?= $piDis ?>><i class="fas fa-plus" aria-hidden="true"></i><span>Add details</span></button>
                            <div class="impl-item-menu" id="imp-plan-insert-menu" role="menu" aria-label="Add event details or hashtags to the caption" hidden></div>
                        </div>
                        <div class="impl-item-brandcap" id="imp-plan-brandcap"></div>
                        <ul class="impl-item-counters" id="imp-plan-counters" aria-live="polite" hidden></ul>
                    </div>
                    <section class="impl-item-ideas" id="imp-plan-ideas" aria-label="Ideas" hidden></section>
                    <ul class="impl-item-warnings" id="imp-plan-warnings" hidden></ul>
                    <p class="impl-item-offer" id="imp-plan-tagoffer" data-offer-for="0" hidden></p>
                    <?php
                    // The brand writing tips share the overrides row with the Customize tabs; with no channels it stands alone.
                    ob_start();
                    ?>
                    <details class="impl-item-voice" id="imp-plan-voice" hidden>
                        <summary><i class="fas fa-comment-dots" aria-hidden="true"></i><span>Writing tips from our brand</span></summary>
                        <div class="impl-item-voice-body" id="imp-plan-voice-body"></div>
                    </details>
                    <?php $piVoiceHtml = (string) ob_get_clean(); ?>
                    <?php if ($piChoosable === []) { echo $piVoiceHtml; } ?>
                    <?php if ($piChoosable !== []) : ?>
                        <div class="impl-item-overrides" id="imp-plan-overrides">
                            <?= $piVoiceHtml ?>
                            <details class="impl-item-ownwords" id="imp-plan-ownwords"<?= $piHasOwnWords ? ' open' : '' ?>>
                            <summary>Use a different caption in one place</summary>
                            <?php foreach ($piChoosable as $cid => $c) : ?>
                                <?php
                                $piOwn = $piStr($piChosen[$cid]['CaptionOverride'] ?? '');
                                $piOwnOpen = trim($piOwn) !== '';
                                $piCName = $piStr($c['Name'] ?? '');
                                ?>
                                <div class="impl-item-override" id="impl-ov-<?= (int) $cid ?>" data-override-for="<?= (int) $cid ?>"<?= isset($piChosen[$cid]) ? '' : ' hidden' ?>>
                                    <button type="button" class="imp-btn imp-btn-secondary impl-item-override-tab" data-act="override-open" data-channel-id="<?= (int) $cid ?>"
                                            aria-expanded="<?= $piOwnOpen ? 'true' : 'false' ?>" aria-controls="impl-ov-body-<?= (int) $cid ?>"<?= $piDis ?> data-lockable>
                                        <i class="<?= $piH($c['Icon'] ?? 'fas fa-bullhorn') ?>" aria-hidden="true"></i><span>Different caption for <?= $piH($piCName) ?></span>
                                    </button>
                                    <div class="impl-item-override-body" id="impl-ov-body-<?= (int) $cid ?>"<?= $piOwnOpen ? '' : ' hidden' ?>>
                                        <label class="imp-label" for="impl-ov-text-<?= (int) $cid ?>">Caption for <?= $piH($piCName) ?> only</label>
                                        <textarea class="imp-input impl-item-override-text" id="impl-ov-text-<?= (int) $cid ?>" data-override="<?= (int) $cid ?>" data-lockable maxlength="5000" rows="3"
                                                  placeholder="Leave empty to use the main caption"<?= $piDis ?>><?= $piH($piOwn) ?></textarea>
                                        <ul class="impl-item-counters" data-override-counter="<?= (int) $cid ?>" aria-live="polite"></ul>
                                        <ul class="impl-item-warnings" data-override-warnings="<?= (int) $cid ?>" hidden></ul>
                                        <p class="impl-item-offer" data-offer-for="<?= (int) $cid ?>" hidden></p>
                                        <button type="button" class="imp-btn imp-btn-link" data-act="override-clear" data-channel-id="<?= (int) $cid ?>" data-lockable<?= $piDis ?>>Use the main caption</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            </details>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php /* ---- Print run ---- */ ?>
            <div class="impl-item-body" data-type-body="print"<?= $piType === 'print' ? '' : ' hidden' ?>>
                <div class="impl-item-grid">
                    <?= $piText('quantity', 'How many copies', (int) ($piDetail('quantity') ?: 0) ?: '', 0, 'number') ?>
                    <?= $piText('cost', 'Cost', $piDetail('cost'), 60) ?>
                    <div class="impl-item-field">
                        <label class="imp-label" for="impl-d-hang_by">Put them up by</label>
                        <input class="imp-input" type="text" id="impl-d-hang_by" data-detail="hang_by" data-date-field data-lockable value="<?= $piH($piDetail('hang_by')) ?>"<?= $piDis ?>>
                    </div>
                </div>
                <div class="impl-item-field">
                    <label class="imp-label" for="impl-d-places">Where they'll go</label>
                    <textarea class="imp-input" id="impl-d-places" data-detail="places" data-lockable maxlength="500" rows="2" placeholder="Game stores, the library board, the college union…"<?= $piDis ?>><?= $piH($piDetail('places')) ?></textarea>
                </div>
                <?php
                $piDesigns = array_values(array_filter($piAssets, static fn (array $a): bool => ($a['Kind'] ?? '') === 'design'));
                $piFiles = array_values(array_filter($piAssets, static fn (array $a): bool => in_array($a['Kind'] ?? '', ['pdf', 'image'], true)));
                ?>
                <?php if ($piDesigns !== [] || $piFiles !== []) : ?>
                    <ul class="impl-item-files">
                        <?php foreach ($piDesigns as $a) : ?>
                            <li>
                                <i class="fas fa-object-group" aria-hidden="true"></i>
                                <span class="impl-item-file-name"><?= $piH($a['RefLabel'] !== '' ? $a['RefLabel'] : 'Linked design') ?></span>
                                <?php if (!empty($a['Blocked'])) : ?>
                                    <span class="impl-item-blocked">A photo in this design was taken down. Make a new flyer.</span>
                                <?php elseif ($piPrint !== '' && (int) $a['RefId'] > 0) : ?>
                                    <a class="imp-btn imp-btn-secondary" href="<?= $piH($piPrint . '&design=' . (int) $a['RefId']) ?>" data-imp-guard>Open the design</a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        <?php foreach ($piFiles as $a) : ?>
                            <li data-asset-tile>
                                <i class="fas <?= ($a['Kind'] ?? '') === 'pdf' ? 'fa-file-pdf' : 'fa-image' ?>" aria-hidden="true"></i>
                                <span class="impl-item-file-name"><?= $piH(($a['Kind'] ?? '') === 'pdf' ? 'PDF to print' : $piSizeLabel($a)) ?></span>
                                <?php if (!empty($a['Blocked']) || !empty($a['Gone'])) : ?>
                                    <span class="impl-item-blocked">The photo in this file was taken down. Make a new flyer.</span>
                                <?php else : ?>
                                    <a class="imp-btn imp-btn-secondary" href="<?= $piH($piFile((int) $a['AssetId'], 'full', true)) ?>" download><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>
                                <?php endif; ?>
                                <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="asset-remove" data-asset="<?= (int) $a['AssetId'] ?>">Remove</button>
                                <div class="imp-confirm impl-item-asset-confirm" data-asset-confirm hidden>
                                    <p>Remove this file from the item?</p>
                                    <div class="imp-form-actions">
                                        <button type="button" class="imp-btn imp-btn-danger" data-act="asset-remove" data-asset="<?= (int) $a['AssetId'] ?>">Remove</button>
                                        <button type="button" class="imp-btn imp-btn-secondary" data-asset-keep>Keep</button>
                                    </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($piPrint !== '') : ?>
                    <p><a class="imp-btn imp-btn-primary" href="<?= $piH($piPrint) ?>" data-imp-guard><i class="fas fa-print" aria-hidden="true"></i><span>Make the flyer</span></a></p>
                <?php elseif ($piNew) : ?>
                    <p class="imp-hint">Save the item first to make its flyer.</p>
                <?php endif; ?>
            </div>

            <?php /* ---- Press outreach ---- */ ?>
            <div class="impl-item-body" data-type-body="press"<?= $piType === 'press' ? '' : ' hidden' ?>>
                <div class="impl-item-grid">
                    <?= $piText('outlet', 'Newspaper, station or website', $piDetail('outlet'), 120, 'text') ?>
                    <?= $piText('contact', 'Who to contact there', $piDetail('contact'), 200, 'text', 'A name, an email or a phone number. Kept for your team only.') ?>
                    <div class="impl-item-field">
                        <label class="imp-label" for="imp-plan-followup">Check back with them on</label>
                        <input class="imp-input" type="text" id="imp-plan-followup" data-field="FollowupDate" data-date-field data-lockable value="<?= $piH($piItem['FollowupDate'] ?? '') ?>"<?= $piDis ?>>
                    </div>
                    <?= $piSelect('outcome', 'How it went', $piStr($piDetail('outcome')), ['' => 'Not yet', 'no_reply' => 'No reply', 'declined' => 'Declined', 'interested' => 'Interested', 'covered' => 'They ran a story']) ?>
                </div>
                <?= $piText('coverage_url', 'Link to the story', $piDetail('coverage_url'), 500, 'url') ?>
                <h3 class="impl-item-sub">What you'll send them, from the Press Kit</h3>
                <?php $piKit = $piArr($piItem['Kit'] ?? null); ?>
                <?php if ($piKit === []) : ?>
                    <p class="imp-hint">Nothing picked yet.</p>
                <?php else : ?>
                    <ul class="impl-item-files impl-item-kitlist">
                        <?php foreach ($piKit as $k) : ?>
                            <li>
                                <i class="fas fa-newspaper" aria-hidden="true"></i>
                                <span class="impl-item-file-name"><?= $piH($k['Label'] ?? '') ?></span>
                                <?php if (empty($k['Available'])) : ?>
                                    <span class="impl-item-note">No longer in the press kit.</span>
                                <?php elseif ($piStr($k['PublicUrl'] ?? '') !== '') : ?>
                                    <button type="button" class="imp-btn imp-btn-secondary" data-act="copy-link" data-copy="<?= $piH($k['PublicUrl']) ?>"><i class="fas fa-link" aria-hidden="true"></i><span>Copy download link</span></button>
                                <?php else : ?>
                                    <span class="impl-item-note">Not public. Ask an officer to make it public before sending it to the press.</span>
                                <?php endif; ?>
                                <?php if (!$piLocked) : ?>
                                    <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="kit-remove" data-kit="<?= (int) ($k['Id'] ?? 0) ?>">Take off</button>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if (!$piNew && !$piLocked && $piKitPicker !== []) : ?>
                    <div class="impl-item-kitpick">
                        <label class="imp-label" for="imp-plan-kit-pick">Pick something from the Press Kit</label>
                        <div class="impl-item-actions">
                            <select class="imp-input" id="imp-plan-kit-pick">
                                <option value="">Choose…</option>
                                <?php foreach ($piKitPicker as $k) : ?>
                                    <option value="<?= (int) ($k['Id'] ?? 0) ?>"><?= $piH($k['Title'] ?? '') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="kit-add">Add it</button>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($piPress !== '') : ?>
                    <p><a class="imp-btn imp-btn-primary" href="<?= $piH($piPress) ?>" data-imp-guard><i class="fas fa-file-pen" aria-hidden="true"></i><span>Write a press letter</span></a></p>
                <?php endif; ?>
            </div>

            <?php /* ---- Event listing ---- */ ?>
            <div class="impl-item-body" data-type-body="listing"<?= $piType === 'listing' ? '' : ' hidden' ?>>
                <div class="impl-item-grid">
                    <?= $piSelect('venue', 'Where it is listed', $piStr($piDetail('venue')), ['facebook_event' => 'Facebook event', 'meetup' => 'Meetup', 'community_calendar' => 'Community calendar', 'store_board' => 'Game store notice board', 'other' => 'Somewhere else']) ?>
                    <?= $piText('venue_name', 'Name of the place', $piDetail('venue_name'), 120) ?>
                </div>
                <?= $piText('link', 'Link to the listing', $piDetail('link'), 500, 'url') ?>
                <?php if ($piStudio !== '') : ?>
                    <p><a class="imp-btn imp-btn-secondary" href="<?= $piH($piStudio) ?>" data-imp-guard><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Make the cover image</span></a></p>
                <?php endif; ?>
            </div>

            <?php /* ---- In person ---- */ ?>
            <div class="impl-item-body" data-type-body="in_person"<?= $piType === 'in_person' ? '' : ' hidden' ?>>
                <div class="impl-item-grid">
                    <?= $piText('place', 'Place', $piDetail('place'), 160) ?>
                    <?= $piText('staffing', "Who will be there", $piDetail('staffing'), 300) ?>
                </div>
                <fieldset class="impl-item-field impl-item-bring">
                    <legend class="imp-label">What to bring</legend>
                    <?php $piBring = $piArr($piDetail('bring')); ?>
                    <?php foreach (['flyers' => 'Flyers', 'loaner_gear' => 'Loaner swords and gear', 'signup_sheet' => 'Sign-up sheet'] as $v => $l) : ?>
                        <label class="imp-check"><input type="checkbox" data-detail="bring" value="<?= $piH($v) ?>" data-lockable<?= in_array($v, $piBring, true) ? ' checked' : '' ?><?= $piDis ?>><span><?= $piH($l) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <?= $piText('bring_other', 'Anything else to bring', $piDetail('bring_other'), 200) ?>
            </div>

            <?php /* ---- Newsletter / other ---- */ ?>
            <div class="impl-item-body" data-type-body="newsletter"<?= $piType === 'newsletter' ? '' : ' hidden' ?>>
                <p class="imp-hint">Use the notes below for what goes out, and to whom.</p>
            </div>
            <div class="impl-item-body" data-type-body="other"<?= $piType === 'other' ? '' : ' hidden' ?>>
                <p class="imp-hint">Use the notes below for what needs doing.</p>
            </div>

            <details class="impl-item-notes" id="imp-plan-notesbox"<?= $piType !== 'social' || $piNotes !== '' ? ' open' : '' ?>>
                <summary>Notes for the team</summary>
                <label class="rp-sr-only" for="imp-plan-notes">Notes for the team</label>
                <textarea class="imp-input" id="imp-plan-notes" data-field="Notes" data-lockable maxlength="2000" rows="<?= max(3, min(12, substr_count($piNotes, "\n") + 2)) ?>"<?= $piDis ?>><?= $piH($piNotes) ?></textarea>
            </details>
            </div><?php /* .impl-item-main */ ?>

            <?php /* ---- Meta row ---- */ ?>
            <div class="impl-item-meta">
                <div class="impl-item-when-row">
                <div class="impl-item-field impl-item-when-field">
                    <label class="imp-label" for="imp-plan-date">Date</label>
                    <input class="imp-input" type="text" id="imp-plan-date" data-field="Date" data-date-field data-lockable required value="<?= $piH($piDate) ?>"<?= $piDis ?>>
                </div>
                <div class="impl-item-field impl-item-when-field">
                    <label class="imp-label" for="imp-plan-time">Time</label>
                    <input class="imp-input" type="text" id="imp-plan-time" data-field="Time" data-lockable placeholder="Any time" value="<?= $piH($piTime) ?>"<?= $piDis ?>>
                    <label class="imp-check impl-item-anytime"><input type="checkbox" data-field="AnyTime" data-lockable<?= $piHasTime ? '' : ' checked' ?><?= $piDis ?>><span>Any time that day</span></label>
                    <p class="imp-hint impl-item-zone" id="imp-plan-zone" hidden></p>
                </div>
                </div>

                <fieldset class="impl-item-field impl-item-chans">
                    <legend class="imp-label">Where to post it</legend>
                    <?php if ($piChoosable === []) : ?>
                        <p class="imp-hint">No channels yet — ask an officer to add your group's accounts. You can still plan.</p>
                    <?php else : ?>
                        <p class="imp-hint">Your group's channels: its pages, groups and accounts. Tap one to add it or take it off.</p>
                        <div class="impl-item-chips">
                            <?php foreach ($piChoosable as $cid => $c) : ?>
                                <?php
                                $piOn = isset($piChosen[$cid]);
                                $piPosted = $piOn && ($piChosen[$cid]['State'] ?? '') === 'posted';
                                ?>
                                <label class="impl-item-chan<?= empty($c['Active']) ? ' impl-item-chan-archived' : '' ?>">
                                    <input type="checkbox" data-channel value="<?= (int) $cid ?>"<?= $piPosted ? '' : ' data-lockable' ?><?= $piOn ? ' checked' : '' ?><?= $piLocked || $piPosted ? ' disabled' : '' ?>>
                                    <i class="fas fa-check impl-item-chan-tick" aria-hidden="true"></i>
                                    <i class="<?= $piH($c['Icon'] ?? 'fas fa-bullhorn') ?>" aria-hidden="true"></i>
                                    <span><?= $piH($c['Name'] ?? '') ?><?= empty($c['Active']) ? ' (archived)' : '' ?><?= $piPosted ? ' · posted' : '' ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </fieldset>

                <div class="impl-item-field impl-item-assign">
                    <label class="imp-label" for="imp-plan-assignee">Assigned to</label>
                    <div class="impl-item-ac">
                        <input class="imp-input" type="text" id="imp-plan-assignee" role="combobox" aria-autocomplete="list" aria-expanded="false"
                               aria-controls="imp-plan-assignee-results" autocomplete="off" aria-describedby="imp-plan-assignee-hint" placeholder="No one yet. Type a name"
                               data-assignee="<?= $piAssignee ?>" value="<?= $piH($piAssigneeName) ?>"<?= $piDis ?>>
                        <button type="button" class="imp-btn imp-btn-link" id="imp-plan-assignee-clear"<?= $piAssignee > 0 && !$piLocked ? '' : ' hidden' ?>>Unassign</button>
                    </div>
                    <p class="imp-hint" id="imp-plan-assignee-hint">The person on your team who gets this done. It goes on their My items list, and they get the reminders.</p>
                    <?php if (!empty($piItem['AssigneeLost'])) : ?>
                        <p class="imp-hint">No longer on the Marketing team here. Pick someone else.</p>
                    <?php endif; ?>
                </div>

                <div class="impl-item-field impl-item-eventbox"<?= $piEventChoices === [] && $piEventName === '' ? ' hidden' : '' ?>>
                    <label class="imp-label" for="imp-plan-event">Which event is it about? <span class="imp-label-opt">(optional)</span></label>
                    <select class="imp-input" id="imp-plan-event" data-field="EventDetailId" data-lockable<?= $piDis ?>>
                        <option value="0">Not about an event</option>
                        <?php foreach ($piEventChoices as $ec) : ?>
                            <option value="<?= (int) $ec['DetailId'] ?>"<?= (int) $ec['DetailId'] === $piEventId ? ' selected' : '' ?>><?= $piH($ec['Label'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($piEventName !== '') : ?>
                        <?php $piEventUrl = $piStr($piEvent['Url'] ?? ($piFacts['Url'] ?? '')); ?>
                        <div data-event-for="<?= $piEventId ?>">
                        <?php if ($piEventUrl !== '') : ?>
                            <p class="impl-item-event"><a href="<?= $piH($piEventUrl) ?>" target="_blank" rel="noopener">Open <?= $piH($piEventName) ?> in the ORK</a></p>
                        <?php endif; ?>
                        <?php if (!empty($piEvent['Draft'])) : ?><p class="imp-hint">Draft event: not public yet.</p><?php endif; ?>
                        <?php if (is_array($piEvent['Moved'] ?? null)) : ?>
                            <p class="imp-hint">The event moved from <?= $piH($piEvent['Moved']['Old'] ?? '') ?> to <?= $piH($piEvent['Moved']['New'] ?? '') ?>. To move its items too, open the event on the calendar.</p>
                        <?php endif; ?>
                        <?php if (!empty($piEvent['Cancelled'])) : ?>
                            <p class="imp-hint">The event was cancelled or unpublished.</p>
                        <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <details class="impl-item-more" id="imp-plan-more"<?= $piMoreOpen ? ' open' : '' ?>>
                <summary>More options</summary>
                <div class="impl-item-more-body">
                <div class="impl-item-field">
                    <label class="imp-label" for="imp-plan-campaign">Campaign <span class="imp-label-opt">(items that share one goal)</span></label>
                    <select class="imp-input" id="imp-plan-campaign" data-field="CampaignId" data-lockable<?= $piDis ?>>
                        <option value="0">No campaign</option>
                        <?php foreach ($piCampaigns as $cp) : ?>
                            <option value="<?= (int) $cp['CampaignId'] ?>"<?= (int) $cp['CampaignId'] === $piCampaignId ? ' selected' : '' ?>><?= $piH($cp['Name'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <label class="impl-item-private impl-item-switch">
                    <input type="checkbox" role="switch" aria-describedby="imp-plan-private-hint" data-field="Private" data-lockable<?= !empty($piItem['Private']) ? ' checked' : '' ?><?= $piDis ?>>
                    <span class="impl-item-switch-track" aria-hidden="true"><span class="impl-item-switch-knob"></span></span>
                    <span class="impl-item-switch-text"><strong>Private</strong>: only this group's team can see it</span>
                </label>
                <p class="imp-hint impl-item-private-hint" id="imp-plan-private-hint">Groups above yours, like your kingdom, can't see it in your plan. The person who made it and the person it's assigned to always can.</p>

                <?php if (!$piNew) : ?>
                    <div class="impl-item-field impl-item-repeat" id="imp-plan-repeat">
                        <?php if ($piSeriesId > 0) : ?>
                            <p class="impl-item-repeats"><i class="fas fa-repeat" aria-hidden="true"></i><span>This item repeats. Later copies are added to the plan about a month ahead.</span></p>
                            <div class="impl-item-actions">
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="repeat-stop" data-series="<?= $piSeriesId ?>" aria-expanded="false" aria-controls="imp-plan-confirm-repeat-stop"><i class="fas fa-circle-stop" aria-hidden="true"></i><span>Stop repeating</span></button>
                            </div>
                            <div class="imp-confirm impl-item-confirm" id="imp-plan-confirm-repeat-stop" hidden>
                                <p>Stop repeating? No more copies are added. The ones already on the plan stay.</p>
                                <div class="imp-form-actions">
                                    <button type="button" class="imp-btn imp-btn-danger" data-act="repeat-stop-go" data-series="<?= $piSeriesId ?>">Stop repeating</button>
                                    <button type="button" class="imp-btn imp-btn-secondary" data-act="repeat-stop-keep">Keep repeating</button>
                                </div>
                            </div>
                        <?php elseif (!$piLocked) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary impl-item-repeat-open" data-act="repeat-open" aria-expanded="false" aria-controls="imp-plan-repeat-form"><i class="fas fa-repeat" aria-hidden="true"></i><span>Repeat this item…</span></button>
                            <div class="impl-item-repeat-form" id="imp-plan-repeat-form" role="group" aria-labelledby="imp-plan-repeat-title" data-start="<?= $piH($piDate) ?>" data-until-max="<?= $piH($piUntilMax) ?>" hidden>
                                <h3 id="imp-plan-repeat-title">Repeat this item</h3>
                                <div class="impl-item-grid">
                                    <div class="impl-item-field">
                                        <label class="imp-label" for="imp-plan-repeat-rule">How often</label>
                                        <select class="imp-input" id="imp-plan-repeat-rule" data-repeat="rule">
                                            <option value="weekly">Every week</option>
                                            <option value="every_n_weeks">Every few weeks</option>
                                            <option value="monthly_weekday">Once a month</option>
                                        </select>
                                    </div>
                                    <div class="impl-item-field" data-repeat-show="every_n_weeks" hidden>
                                        <label class="imp-label" for="imp-plan-repeat-interval">Every</label>
                                        <select class="imp-input" id="imp-plan-repeat-interval" data-repeat="interval">
                                            <?php for ($n = 2; $n <= 12; $n++) : ?>
                                                <option value="<?= $n ?>"<?= $n === 2 ? ' selected' : '' ?>><?= $n ?> weeks</option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="impl-item-field" data-repeat-show="monthly_weekday" hidden>
                                        <label class="imp-label" for="imp-plan-repeat-week">Which week of the month</label>
                                        <select class="imp-input" id="imp-plan-repeat-week" data-repeat="week">
                                            <?php foreach ($piWeeks as $n => $label) : ?>
                                                <option value="<?= $n ?>"<?= $n === $piWeekOfMonth ? ' selected' : '' ?>><?= $piH($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="impl-item-field">
                                        <label class="imp-label" for="imp-plan-repeat-weekday">On</label>
                                        <select class="imp-input" id="imp-plan-repeat-weekday" data-repeat="weekday">
                                            <?php foreach ($piWeekdays as $n => $label) : ?>
                                                <option value="<?= $n ?>"<?= $n === $piWeekday ? ' selected' : '' ?>><?= $piH($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="impl-item-field">
                                        <label class="imp-label" for="imp-plan-repeat-until">Until (optional)</label>
                                        <input class="imp-input" type="text" id="imp-plan-repeat-until" data-repeat="until" placeholder="Up to a year">
                                    </div>
                                </div>
                                <p class="impl-item-repeat-text" id="imp-plan-repeat-text" aria-live="polite"></p>
                                <p class="imp-hint">This item is the first one. Each copy starts with the same title, caption, channels and assigned person. You make a new image each time.</p>
                                <div class="impl-item-actions">
                                    <button type="button" class="imp-btn imp-btn-primary" data-act="repeat-go"><i class="fas fa-repeat" aria-hidden="true"></i><span>Start repeating</span></button>
                                    <button type="button" class="imp-btn imp-btn-secondary" data-act="repeat-cancel">Cancel</button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                </div>
                </details>
            </div>

            <?php if (!$piNew) : ?>
                <details class="impl-item-history" id="imp-plan-history">
                    <summary><i class="fas fa-clock-rotate-left" aria-hidden="true"></i><span>History</span></summary>
                    <p class="imp-hint" id="imp-plan-history-state" aria-live="polite">Loading who changed what…</p>
                    <ol class="impl-item-history-list" id="imp-plan-history-list"></ol>
                </details>
            <?php endif; ?>
            <?php if ($piCanDelete) : ?>
                <div class="imp-confirm impl-item-confirm" id="imp-plan-confirm-delete" hidden>
                    <p>Delete this item? It's removed from the plan; this can't be undone.</p>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-danger" data-act="delete-go">Delete</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="delete-keep">Keep</button>
                    </div>
                </div>
            <?php endif; ?>
            <div class="impl-item-end" id="imp-plan-end"></div>
            <div class="impl-item-foot" id="imp-plan-foot">
                <button type="button" class="imp-btn <?= $piNew ? 'imp-btn-primary' : 'imp-btn-save' ?>" data-act="save"<?= $piLocked ? ' hidden' : '' ?>><i class="fas fa-floppy-disk" aria-hidden="true"></i><span><?= $piNew ? 'Add to the plan' : 'Save' ?></span></button>
                <?php if ($piCanDelete) : ?>
                    <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="delete" aria-expanded="false" aria-controls="imp-plan-confirm-delete"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Delete</span></button>
                <?php endif; ?>
                <?php if (!$piNew) : ?>
                    <p class="impl-item-stamp">Last changed by <?= $piH($piItem['UpdatedByPersona'] ?? '') ?></p>
                <?php endif; ?>
            </div>
        </article>
<?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($piConfig, $piFlags) ?: 'null') ?>;</script>
<script src="<?= $piH($piJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="<?= $piH($piJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $piH($piJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $piH($piJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $piH($piJs('imp/imp-plan-item.js')) ?>"></script>
