<?php
/**
 * Press Kit item editor (Controller_ImpPress::edit, the hidden 'edit' page;
 * the sub-nav shows Kit; spec §5.6 S-MUST-8, -9, -10; presskit-design §8.2 as
 * the spec changes it: no About item, no PDF).
 *
 * Text items (fact sheet, press release, statement) are edited in the shape
 * they are read: each part is a plain-text field on the page itself, styled
 * as the output (headline as a headline, the "CITY — date —" dateline, body
 * paragraphs, up to three quotes), and under a release the About, media
 * contact and ### that publishing appends, read-only. No Markdown, no HTML,
 * no side panel. Soft word counts warn and never block.
 *
 * Documents and graphics show their title, the version history (a DataTable:
 * Version, Note, Size, Uploaded, By, Downloads, Actions) and "Replace file"
 * (a required "What changed?" note and the upload attestation; a graphic's
 * is "This is not a photograph of people. …"). A press photo shows its
 * thumbnail, credit, Press Use state and the caption editor.
 *
 * Under the document: One-line description, Show until and Review by
 * (Flatpickr altInput), "Names current officers", and for a manager at a
 * kingdom or Amtgard "Show on press pages below us". Then who sees it: a
 * member never gets a Public choice; they get "Ask an officer to make this
 * public" (requestpublic). Actions: Save, Publish, Preview, Mark reviewed,
 * Unpublish / Archive / Restore / Delete; unpublish, archive and delete
 * confirm in an inline row that says what will happen.
 *
 * A member on a Public item, and anyone on an inherited one, reads it only.
 * A member on an item whose stored audience is not theirs to choose (an
 * officer's Players statement, a Public draft) sees it read-only, "Players
 * (set by an officer)", and gets Save draft but no Publish: the audience is
 * never narrowed to the team behind the officer's back.
 *
 * Second wave (presskit-design §8.2, Task 81):
 * - &new=release&event={id}: $Prefill (ImpPressPublic::eventRelease, called through
 *   Model_ImpPress::kit_event_release)
 *   starts the headline, dateline and first paragraph; the words
 *   that came from the ORK are highlighted (a mirror layer behind the body,
 *   ImpPressCore.highlightRanges) under the legend "Highlighted words came
 *   from the ORK. Change anything." $PrefillError explains a refused event.
 * - Fact sheet: "Facts from the ORK" (the approved lines, "as of {date}");
 *   managers get "Check the ORK's numbers" (facts) with the proposed lines
 *   beside the current ones, "Use the ORK's numbers" (approvefacts) and
 *   "Add them to the text" (highlighted in the body like the event words).
 * - Schedule (managers, release or statement): "Publish at" (Flatpickr
 *   enableTime) beside the audience; the sentence under it says when.
 *   publish_at is stored in UTC (PublishAtUtc): the sentence shows it in the
 *   site's zone with the zone's abbreviation; the picker shows it in the
 *   browser's zone (tools.publishAtUtc) and Publish sends that zone as tz.
 * - A live text item: "Copy the link". A saved release: "Copy the email
 *   subject" and "Copy the email text" from $Email (Model_ImpPress::item_email).
 *
 * Data: the shell data of ImpPage::impGate() and $Item (ImpPress::get or
 * null), $Type, $IsNew, $Date, $Plan, $PlanHandoff, $IsManager,
 * $PressUseVersion, $Attestation ({graphic, document}), and (second wave, each optional) $Prefill,
 * $PrefillError, $Email, $PlanUses.
 *
 * "Used in" (Task 87): $PlanUses is Model_ImpPlan::item_kit_uses() (the
 * plan items the viewer may read that link this kit item; [] without the
 * Planner). Each row reads "Pitch to {outlet}, {date}" ("{title}, {date}"
 * with no outlet) and carries data-plan-item; imp-press-edit.js turns it
 * into a link into the Planner through the shell.
 *
 * Opened for a plan item (the Planner's press deep link, Task 70):
 * $PlanHandoff is Model_ImpPlan::item_handoff() (else null). A new release
 * or statement then starts with the plan item's title, and the page carries
 * "Attach to plan" (#imppk-plan-attach, hidden until imp-press-edit.js sees
 * ImpPlanLink.active()) and its confirmation line (#imppk-plan-done).
 * imp-plan-link.js loads only then, before imp-press-edit.js. The shell's
 * context chip is the only banner.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, kitUrl, editBase,
 * attest:{graphic, document}, softWords, press:{item, type, isNew, date,
 * isManager}, tools:{canSchedule, publishAt, publishAtUtc, email, facts,
 * factStrings, prefill}, plan}; plan is $PlanHandoff or null, and with a plan editBase
 * carries &plan={ItemId} so every reload keeps it. Script-safe (JSON_HEX_TAG,
 * invalid UTF-8 substituted).
 */
$impShowRule = true;
include __DIR__ . '/Imp_header.tpl';

$peH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$peJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$peCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$peFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
$peDate = static function ($ts): string {
    $s = is_scalar($ts) ? (string) $ts : '';
    $t = $s !== '' ? strtotime($s) : false;
    return $t === false ? '' : date('M j, Y', $t);
};
include __DIR__ . '/_imp_press_format.tpl';
$peStr = static fn ($v): string => is_scalar($v) ? (string) $v : '';

$peScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$peToken = (string) ($peScope['token'] ?? 'a');
$peScopeName = (string) ($peScope['name'] ?? '');
$peManager = !empty($IsManager);
$peItem = is_array($Item ?? null) ? $Item : null;
$peNew = $peItem === null;
$peType = (string) ($Type ?? ($peItem['Type'] ?? ''));
$peIsText = in_array($peType, ['factsheet', 'release', 'statement'], true);
$peIsFile = in_array($peType, ['document', 'graphic'], true);
$peIsPhoto = $peType === 'photo';
$peId = $peNew ? 0 : (int) ($peItem['ItemId'] ?? 0);
$peCan = is_array($peItem['Can'] ?? null) ? $peItem['Can'] : [];
$peInherited = !$peNew && !empty($peItem['Inherited']);
$peCanEdit = $peNew || (!$peInherited && !empty($peCan['Edit']));
// Publishing is always a click of its own, so an officer's new release or fact sheet starts at Public:
// the draft stays with the team until then.
$peAudience = $peNew ? ($peManager && in_array($peType, ['release', 'factsheet'], true) ? 'public' : 'team') : (string) ($peItem['Audience'] ?? 'team');
$peStatus = $peNew ? 'draft' : (string) ($peItem['Status'] ?? 'draft');
$peState = $peNew ? 'draft' : (string) ($peItem['State'] ?? $peStatus);
$peBlocked = !$peNew && !empty($peItem['Blocked']);
$peIsPublic = $peAudience === 'public' && $peStatus !== 'draft';
$peRequested = !$peNew && !empty($peItem['PublicRequested']);
$peKitUrl = UIR . 'ImpPress/index/' . $peToken;
$peDateIn = (string) ($Date ?? '');
$pePlan = is_array($PlanHandoff ?? null) ? $PlanHandoff : null;
$peUses = is_array($PlanUses ?? null) ? array_values(array_filter($PlanUses, 'is_array')) : [];

// The text the editor opens with: the draft when there is one, else the live words.
$peDraft = is_array($peItem['DraftBody'] ?? null) ? $peItem['DraftBody'] : [];
$peBody = $peDraft !== [] ? $peDraft : (is_array($peItem['Body'] ?? null) ? $peItem['Body'] : []);
$peTitle = isset($peBody['_title']) ? $peStr($peBody['_title']) : $peStr($peItem['Title'] ?? '');
// A new release or statement opened for a plan item starts with the plan item's title
// (never a fact sheet: that is the scope's one standing document, not a plan item's).
$pePlanTitle = $peNew && $pePlan !== null && in_array($peType, ['release', 'statement'], true) ? $peStr($pePlan['Title'] ?? '') : '';
if ($pePlanTitle !== '' && $peTitle === '') {
    $peTitle = $pePlanTitle;
}
$peHeadline = $peStr($peBody['headline'] ?? '');
if ($pePlanTitle !== '' && $peHeadline === '') {
    $peHeadline = $pePlanTitle;
}
$peSummary = isset($peBody['_summary']) ? $peStr($peBody['_summary']) : $peStr($peItem['Summary'] ?? '');
$peQuotes = is_array($peBody['quotes'] ?? null) ? array_values(array_filter($peBody['quotes'], 'is_array')) : [];
// A new release about one of the scope's events starts from its words (S-SHOULD-4).
$pePrefill = $peNew && $peType === 'release' && is_array($Prefill ?? null) ? $Prefill : null;
$pePrefillError = $peNew ? $peStr($PrefillError ?? '') : '';
$peShowUntil = $peStr($peItem['ShowUntil'] ?? '');
if ($pePrefill !== null) {
    if ($peHeadline === '') {
        $peHeadline = $peStr($pePrefill['Headline'] ?? '');
    }
    foreach (['city' => 'City', 'body' => 'Body'] as $peK => $peP) {
        if ($peStr($peBody[$peK] ?? '') === '') {
            $peBody[$peK] = $peStr($pePrefill[$peP] ?? '');
        }
    }
    if ($peDateIn === '') {
        $peDateIn = $peStr($pePrefill['Date'] ?? '');
    }
}
$peReleaseDate = $peStr($peBody['date'] ?? '');
if ($peReleaseDate === '') {
    $peReleaseDate = $peDateIn !== '' ? $peDateIn : date('Y-m-d');
}

// The fact sheet's approved ORK facts: the draft's when a draft is open, else the live ones.
$peFacts = null;
foreach ([$peDraft, is_array($peItem['Body'] ?? null) ? $peItem['Body'] : []] as $peB) {
    if (is_array($peB['facts'] ?? null)) {
        $peFacts = $peB['facts'];
        break;
    }
}
$peFactLines = [];
foreach (is_array($peFacts['lines'] ?? null) ? $peFacts['lines'] : [] as $peL) {
    $peT = is_array($peL) ? $peStr($peL['text'] ?? '') : '';
    if ($peT !== '') {
        $peFactLines[] = $peT;
    }
}
$peFactsAsOf = $peStr($peFacts['as_of'] ?? '');
// The strings the highlight layer marks: the approved fact lines and an event's own words.
$peFactStrings = array_values(array_unique(array_merge(
    $peFactLines,
    $pePrefill !== null && is_array($pePrefill['FactStrings'] ?? null) ? array_map($peStr, $pePrefill['FactStrings']) : []
)));

$peEmail = is_array($Email ?? null) && $peType === 'release' ? $Email : null;

// Soft word targets: a warning past them, never a block (Ruling: press-desk norms).
$peSoft = ['summary' => 25, 'factsheet' => 400, 'release' => 500, 'statement' => 300, 'caption' => 40];

$peTypeNames = ['factsheet' => 'Fact sheet', 'release' => 'Press release', 'statement' => 'Statement', 'document' => 'Document', 'graphic' => 'Graphic', 'photo' => 'Press photo'];
$peStates = ['draft' => 'Draft', 'live' => 'Live', 'scheduled' => 'Scheduled', 'expired' => 'Expired', 'archived' => 'Archived'];
$peAudLabels = [
    'team' => 'Marketing team — nobody else sees it',
    'players' => 'Players — anyone signed in to the ORK',
    'public' => 'Public — on your press page, for anyone',
];
// Who may publish where (ImpPress::publish): members never at Public, a statement beyond the team
// only by an officer, and a press photo is for the team or the public.
$peChoices = ['team'];
if (!$peIsPhoto && ($peManager || $peType !== 'statement')) {
    $peChoices[] = 'players';
}
if ($peManager) {
    $peChoices[] = 'public';
}
// An audience outside the viewer's choices (an officer's Players statement, a Public draft) is kept
// as stored and shown read-only: never narrowed to the team behind the member's back. ImpPress::publish
// refuses a member at that audience (an officer's call), so such a member gets Save draft, not Publish.
$peAudienceLocked = !$peNew && in_array($peAudience, ['team', 'players', 'public'], true) && !in_array($peAudience, $peChoices, true);
if (!$peAudienceLocked && !in_array($peAudience, $peChoices, true)) {
    $peAudience = 'team';
}
$peCanPublish = !$peAudienceLocked;
$pePressLive = !empty($PressLive);
/** The publish button says where the item goes; imp-press-edit.js uses the same words as the choice changes. */
$pePublishWords = $peStatus === 'live'
    ? ['team' => 'Publish changes to the team', 'players' => 'Publish changes to players', 'public' => $pePressLive ? 'Publish changes to our public press page' : 'Publish changes for anyone']
    : ['team' => 'Share with the Marketing team', 'players' => 'Publish to signed-in players', 'public' => $pePressLive ? 'Publish to our public press page' : 'Publish for anyone with the link'];
$peContact = is_array($PressContact ?? null) && !empty($PressContact['Confirmed']) ? $PressContact : null;
$peContactLine = $peContact === null ? '' : implode(', ', array_filter([$peStr($peContact['Name'] ?? ''), $peStr($peContact['Email'] ?? ''), $peStr($peContact['Phone'] ?? '')], 'strlen'));

// Scheduling (S-SHOULD-1): a manager's release or statement; the lib honours nothing else.
// publish_at is stored in UTC: PublishAtUtc is that value, shown here in the site's (PHP-local) zone;
// imp-press-edit.js re-shows it in the browser's own zone in the picker.
$peCanSchedule = $peManager && in_array($peType, ['release', 'statement'], true);
$pePublishAtUtc = $peState === 'scheduled' ? $peStr($peItem['PublishAtUtc'] ?? '') : '';
$pePublishAtTs = $pePublishAtUtc !== '' ? strtotime($pePublishAtUtc . ' UTC') : false;
$pePublishAt = $pePublishAtTs === false ? '' : date('Y-m-d H:i', $pePublishAtTs);

$peVersions = is_array($peItem['Versions'] ?? null) ? array_values(array_filter($peItem['Versions'], 'is_array')) : [];
$peOldVersions = count(array_filter($peVersions, static fn (array $v): bool => empty($v['Current']) && empty($v['Deleted'])));
$pePhoto = is_array($peItem['Photo'] ?? null) ? $peItem['Photo'] : [];

$peHeading = $peNew ? 'New ' . strtolower($peTypeNames[$peType] ?? 'item') : ($peTitle !== '' ? $peTitle : ($peTypeNames[$peType] ?? 'Item'));
if ($peType === 'factsheet') {
    $peHeading = $peNew ? 'New fact sheet' : $peScopeName . ' fact sheet';
}

$peConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $peToken,
    'scopeName' => $peScopeName,
    'role' => $peManager ? 'manager' : 'member',
    'kitUrl' => $peKitUrl,
    // Every reload (Publish, Save, version changes) keeps the plan context: &plan= rides along.
    'editBase' => UIR . 'ImpPress/edit/' . $peToken . ($pePlan !== null && (int) ($pePlan['ItemId'] ?? 0) > 0 ? '&plan=' . (int) $pePlan['ItemId'] : ''),
    'attest' => $Attestation,
    'softWords' => $peSoft,
    'press' => [
        'item' => $peItem,
        'type' => $peType,
        'isNew' => $peNew,
        'date' => $peDateIn,
        'isManager' => $peManager,
        'live' => $pePressLive,
        'publishWords' => $pePublishWords,
    ],
    'tools' => [
        'canSchedule' => $peCanSchedule,
        'publishAt' => $pePublishAt,
        'publishAtUtc' => $pePublishAtTs === false ? '' : substr($pePublishAtUtc, 0, 16),
        'email' => $peEmail,
        'facts' => $peFacts === null ? null : ['asOf' => $peFactsAsOf, 'lines' => $peFactLines],
        'factStrings' => $peFactStrings,
        'prefill' => $pePrefill !== null,
        // The event a prefilled release is about; the first save sends it (event_id / event_detail_id).
        'event' => $pePrefill === null ? null : ['id' => (int) ($pePrefill['EventId'] ?? 0), 'detailId' => (int) ($pePrefill['DetailId'] ?? 0)],
    ],
    'plan' => $pePlan,
];

/** An auto-growing plain-text field bound to body part $field. */
$peArea = static function (string $field, string $value, string $label, string $class, int $rows, int $max, string $placeholder, bool $ro) use ($peH): string {
    $id = 'imppk-f-' . $field;
    return '<label class="rp-sr-only" for="' . $id . '">' . $peH($label) . '</label>'
        . '<textarea class="imppk-f ' . $peH($class) . '" id="' . $id . '" data-field="' . $peH($field) . '" rows="' . $rows . '" maxlength="' . $max . '"'
        . ' placeholder="' . $peH($placeholder) . '"' . ($ro ? ' readonly' : '') . '>' . $peH($value) . '</textarea>';
};
$peRo = !$peCanEdit;
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= $peH($peCss('revised-frontend/style/imp-press.css')) ?>">

    <div class="imppk imppk-edit" id="imppk-edit-root" data-type="<?= $peH($peType) ?>" data-item="<?= $peId ?>">
        <a class="imp-btn imp-btn-link imppk-back" href="<?= $peH($peKitUrl) ?>" data-imp-guard><i class="fas fa-arrow-left" aria-hidden="true"></i><span>Back to the press kit</span></a>
        <div class="imp-msg imp-msg-ok" id="imppk-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imppk-error" role="alert" hidden></div>

        <div class="imppk-edit-head">
            <p class="imppk-kicker"><?= $peH($peTypeNames[$peType] ?? '') ?></p>
            <h2 class="imppk-edit-title" id="imppk-edit-title"><?= $peH($peHeading) ?></h2>
            <p class="imppk-edit-meta">
                <span class="imppk-pill" data-state="<?= $peH($peBlocked ? 'blocked' : $peState) ?>"><?= $peH($peBlocked ? 'Withheld' : ($peStates[$peState] ?? ucfirst($peState))) ?></span>
                <?php if (!$peNew) : ?>
                    <span class="imppk-sub"><?= $peH(['team' => 'Marketing team', 'players' => 'Players', 'public' => 'Public'][(string) ($peItem['Audience'] ?? 'team')] ?? '') ?></span>
                <?php endif; ?>
                <?php if (!$peNew && !empty($peItem['ReviewDue'])) : ?>
                    <span class="imppk-due"><i class="fas fa-clock" aria-hidden="true"></i> Review due</span>
                <?php endif; ?>
                <?php if (!$peNew && !empty($peItem['HasDraft']) && $peStatus !== 'draft') : ?>
                    <span class="imp-badge imp-badge-wait">Unpublished changes</span>
                <?php endif; ?>
            </p>
            <?php if ($peBlocked && $peStr($peItem['BlockText'] ?? '') !== '') : ?>
                <div class="imp-msg imp-msg-warning" role="note"><?= $peH($peItem['BlockText']) ?></div>
            <?php endif; ?>
            <?php if ($pePrefill !== null) : ?>
                <div class="imp-msg imp-msg-info" role="note">Started from the event “<?= $peH($pePrefill['Name'] ?? '') ?>”. Highlighted words came from the ORK. Change anything.</div>
            <?php elseif ($pePrefillError !== '') : ?>
                <div class="imp-msg imp-msg-warning" role="note"><?= $peH($pePrefillError) ?> This release starts blank.</div>
            <?php endif; ?>
            <?php if ($peUses !== []) : ?>
                <p class="imp-hint imppk-used-in" id="imppk-used-in"><i class="fas fa-calendar-days" aria-hidden="true"></i> Used in:
                    <?php foreach ($peUses as $peUi => $peUse) : ?>
                        <?php
                        $peUseOutlet = $peStr($peUse['Outlet'] ?? '');
                        $peUseText = ($peUseOutlet !== '' ? 'Pitch to ' . $peUseOutlet : $peStr($peUse['Title'] ?? ''))
                            . ($peDate($peUse['Date'] ?? '') !== '' ? ', ' . $peDate($peUse['Date'] ?? '') : '');
                        ?>
                        <?= $peUi > 0 ? '&middot; ' : '' ?><span class="imppk-used-row" data-plan-item="<?= (int) ($peUse['ItemId'] ?? 0) ?>"><?= $peH($peUseText) ?></span>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <?php if ($peInherited) : ?>
                <div class="imp-msg imp-msg-info" role="note">This item comes from <?= $peH($peItem['OwnerName'] ?? '') ?>. Only its own team can change it.</div>
            <?php elseif (!$peCanEdit) : ?>
                <div class="imp-msg imp-msg-info" role="note">Only an officer can change a public item.</div>
            <?php endif; ?>
        </div>

        <div class="imppk-edit-cols">
            <div class="imppk-edit-main">
                <form class="imppk-doc imppk-doc-<?= $peH($peType) ?>" id="imppk-doc" novalidate>
                    <?php if ($peType === 'release') : ?>
                        <?= $peArea('headline', $peHeadline, 'Headline', 'imppk-f-headline', 1, 160, 'Headline', $peRo) ?>
                        <?= $peArea('subhead', $peStr($peBody['subhead'] ?? ''), 'Subheading (optional)', 'imppk-f-subhead', 1, 240, 'Subheading (optional)', $peRo) ?>
                        <div class="imppk-dateline">
                            <label class="rp-sr-only" for="imppk-f-city">City</label>
                            <input type="text" class="imppk-f imppk-f-city" id="imppk-f-city" data-field="city" maxlength="80" value="<?= $peH($peBody['city'] ?? '') ?>" placeholder="CITY"<?= $peRo ? ' readonly' : '' ?>>
                            <span aria-hidden="true">—</span>
                            <label class="rp-sr-only" for="imppk-f-date">Release date</label>
                            <input type="text" class="imppk-f imppk-f-date" id="imppk-f-date" data-field="date" value="<?= $peH($peReleaseDate) ?>" data-date autocomplete="off"<?= $peRo ? ' readonly' : '' ?>>
                            <span aria-hidden="true">—</span>
                        </div>
                        <?= $peArea('body', $peStr($peBody['body'] ?? ''), 'Body', 'imppk-f-body', 8, 8000, 'Start with who, what, where and when. Leave a blank line between paragraphs.', $peRo) ?>
                        <p class="imp-hint imppk-hl-legend" data-hl-legend hidden><mark class="imppk-hl-key">Highlighted</mark> words came from the ORK. Change anything.</p>
                        <p class="imppk-wc" data-wc-for="body" data-soft="<?= (int) $peSoft['release'] ?>"></p>
                        <div class="imppk-quotes" id="imppk-quotes">
                            <?php foreach ($peQuotes as $peQ) : ?>
                                <figure class="imppk-quote" data-quote-row>
                                    <textarea class="imppk-f imppk-f-quote" data-quote="text" rows="2" maxlength="600" aria-label="Quote"<?= $peRo ? ' readonly' : '' ?>><?= $peH($peQ['text'] ?? '') ?></textarea>
                                    <input type="text" class="imppk-f imppk-f-who" data-quote="who" maxlength="160" aria-label="Who said it" value="<?= $peH($peQ['who'] ?? '') ?>" placeholder="— who said it"<?= $peRo ? ' readonly' : '' ?>>
                                    <?php if (!$peRo) : ?>
                                        <button type="button" class="imp-btn imp-btn-danger-quiet imppk-quote-x" data-act="quote-remove" data-tip="Remove this quote"><i class="fas fa-xmark" aria-hidden="true"></i><span class="rp-sr-only">Remove this quote</span></button>
                                    <?php endif; ?>
                                </figure>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$peRo) : ?>
                            <button type="button" class="imp-btn imp-btn-link" data-act="quote-add"<?= count($peQuotes) >= 3 ? ' hidden' : '' ?>><i class="fas fa-quote-left" aria-hidden="true"></i><span>Add a quote</span></button>
                        <?php endif; ?>
                        <div class="imppk-appendix" aria-label="Added when you publish">
                            <p class="imppk-appendix-h">About</p>
                            <p class="imppk-appendix-about" id="imppk-about">Your About text from Brand goes here.</p>
                            <p class="imppk-appendix-h">Media contact</p>
                            <?php if ($peContactLine !== '') : ?>
                                <p class="imppk-appendix-contact"><?= $peH($peContactLine) ?></p>
                            <?php else : ?>
                                <p class="imppk-appendix-contact">No media contact yet.<?php if ($peManager) : ?> <a href="<?= $peH($peKitUrl) ?>" data-imp-guard>Add one on the Press page</a><?php endif; ?></p>
                            <?php endif; ?>
                            <p class="imppk-appendix-end">### <span class="imp-hint">(tells the reporter this is the end)</span></p>
                        </div>
                    <?php elseif ($peType === 'statement') : ?>
                        <label class="rp-sr-only" for="imppk-f-title">Title</label>
                        <input type="text" class="imppk-f imppk-f-headline" id="imppk-f-title" data-field="title" maxlength="160" value="<?= $peH($peTitle) ?>" placeholder="Title"<?= $peRo ? ' readonly' : '' ?>>
                        <?= $peArea('body', $peStr($peBody['body'] ?? ''), 'Statement', 'imppk-f-body', 8, 4000, 'What the group says, on the record.', $peRo) ?>
                        <p class="imppk-wc" data-wc-for="body" data-soft="<?= (int) $peSoft['statement'] ?>"></p>
                    <?php elseif ($peType === 'factsheet') : ?>
                        <?= $peArea('body', $peStr($peBody['body'] ?? ''), 'Fact sheet', 'imppk-f-body', 10, 6000, "Founded: …\nWhere we play: …\nHow to join: …", $peRo) ?>
                        <p class="imp-hint imppk-hl-legend" data-hl-legend hidden><mark class="imppk-hl-key">Highlighted</mark> words came from the ORK. Change anything.</p>
                        <p class="imppk-wc" data-wc-for="body" data-soft="<?= (int) $peSoft['factsheet'] ?>"></p>
                        <section class="imppk-facts" id="imppk-facts" aria-labelledby="imppk-facts-title">
                            <h3 id="imppk-facts-title"><i class="fas fa-database" aria-hidden="true"></i> Facts from the ORK</h3>
                            <?php if ($peFactLines !== []) : ?>
                                <ul class="imppk-facts-lines" id="imppk-facts-current">
                                    <?php foreach ($peFactLines as $peL) : ?>
                                        <li><?= $peH($peL) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if ($peFactsAsOf !== '') : ?>
                                    <p class="imp-hint">As of <?= $peH($peDate($peFactsAsOf)) ?>. These lines print on your press page under the fact sheet.</p>
                                <?php endif; ?>
                            <?php else : ?>
                                <p class="imp-hint"><?= $peManager ? 'Your park, player and event counts, straight from the ORK. Check them and use them.' : 'None yet. An officer can add your counts from the ORK.' ?></p>
                            <?php endif; ?>
                            <?php if ($peManager && !$peInherited) : ?>
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="facts-check" aria-expanded="false" aria-controls="imppk-facts-panel"><i class="fas fa-rotate" aria-hidden="true"></i><span><?= $peFactLines !== [] ? 'Update facts' : 'Insert facts' ?></span></button>
                                <div class="imp-card imppk-facts-panel" id="imppk-facts-panel" hidden>
                                    <p class="imppk-facts-asof" data-facts="asof"></p>
                                    <div class="imppk-facts-compare">
                                        <div>
                                            <h4>From the ORK now</h4>
                                            <ul class="imppk-facts-lines" data-facts="proposed"></ul>
                                        </div>
                                        <div>
                                            <h4>On your fact sheet</h4>
                                            <ul class="imppk-facts-lines" data-facts="current">
                                                <?php foreach ($peFactLines as $peL) : ?>
                                                    <li><?= $peH($peL) ?></li>
                                                <?php endforeach; ?>
                                                <?php if ($peFactLines === []) : ?>
                                                    <li class="imp-hint">Nothing yet.</li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                                    <div class="imp-form-actions">
                                        <button type="button" class="imp-btn imp-btn-primary" data-act="facts-use"><i class="fas fa-check" aria-hidden="true"></i><span>Use the ORK's numbers</span></button>
                                        <button type="button" class="imp-btn imp-btn-secondary" data-act="facts-insert" data-tip="Add these lines to the end of your fact sheet text, highlighted"><i class="fas fa-paragraph" aria-hidden="true"></i><span>Add them to the text</span></button>
                                        <button type="button" class="imp-btn imp-btn-secondary" data-act="facts-cancel">Not now</button>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($peIsFile) : ?>
                        <label class="imp-label" for="imppk-f-title">Title</label>
                        <input type="text" class="imp-input imppk-f" id="imppk-f-title" data-field="title" maxlength="160" value="<?= $peH($peTitle) ?>"<?= $peRo ? ' readonly' : '' ?>>
                        <p class="imp-hint"><?= $peH($peTypeNames[$peType] ?? '') ?><?= $peStr($peItem['Ext'] ?? '') !== '' ? ' · ' . $peH(strtoupper($peStr($peItem['Ext']))) : '' ?><?= (int) ($peItem['Bytes'] ?? 0) > 0 ? ' · ' . $peH($impBytes((int) $peItem['Bytes'])) : '' ?> · Version <?= (int) ($peItem['CurrentVersion'] ?? 0) ?></p>
                    <?php elseif ($peIsPhoto) : ?>
                        <div class="imppk-photo-detail">
                            <img class="imppk-photo-thumb" src="<?= $peH(UIR . 'ImpPress/photo/' . $peId . '.thumb') ?>" alt="<?= $peH($pePhoto['Title'] ?? '') ?>" loading="lazy">
                            <div>
                                <?php if ($peStr($pePhoto['Credit'] ?? '') !== '') : ?>
                                    <p class="imppk-credit">Photo: <?= $peH($pePhoto['Credit']) ?><?= !empty($pePhoto['CreditRequired']) ? ' <span class="imp-badge imp-badge-req">Credit required</span>' : '' ?></p>
                                <?php endif; ?>
                                <p class="imp-hint"><?= !empty($pePhoto['PressGranted']) ? 'The person who uploaded it said news media may use it.' : 'The person who uploaded it hasn’t said news media may use it. Ask them.' ?></p>
                            </div>
                        </div>
                        <label class="imp-label" for="imppk-f-caption">Press caption</label>
                        <textarea class="imppk-f imp-textarea" id="imppk-f-caption" data-field="caption" rows="3" maxlength="600" placeholder="Who, what, where and when."<?= $peRo ? ' readonly' : '' ?>><?= $peH($peBody['caption'] ?? '') ?></textarea>
                        <p class="imp-hint"><span class="imppk-wc" data-wc-for="caption" data-soft="<?= (int) $peSoft['caption'] ?>"></span> · Use persona names unless the person has agreed to be named.</p>
                    <?php endif; ?>
                </form>

                <div class="imppk-settings imppk-summary">
                    <label class="imp-label" for="imppk-s-summary">One-line description<?= $peType === 'factsheet' ? ' <span class="imp-label-opt">(optional)</span>' : '' ?></label>
                    <input type="text" class="imp-input" id="imppk-s-summary" data-field="summary" maxlength="240" value="<?= $peH($peSummary) ?>"<?= $peRo ? ' readonly' : '' ?>>
                    <p class="imp-hint">Shown under the title in lists, and when someone shares the link.</p>
                    <p class="imp-hint" id="imppk-summary-auto" hidden>We used your first sentence. Change it if you like.</p>
                    <p class="imppk-wc" data-wc-for="summary" data-soft="<?= (int) $peSoft['summary'] ?>"></p>
                </div>

                <?php if ($peIsFile) : ?>
                    <section class="imp-section imppk-versions" aria-labelledby="imppk-versions-title">
                        <h3 id="imppk-versions-title">Versions</h3>
                        <p class="imp-hint">The item's link always serves the newest version. Older versions stay with the team and are never public.</p>
                        <div class="rp-table-area imp-table-area">
                            <table class="imp-dt imppk-dt" id="imppk-versions">
                                <thead>
                                    <tr>
                                        <th class="imppk-col-v">Version</th>
                                        <th class="imppk-col-note">Note</th>
                                        <th class="imppk-col-size">Size</th>
                                        <th class="imppk-col-when">Uploaded</th>
                                        <th class="imppk-col-by">By</th>
                                        <th class="imppk-col-dl">Downloads</th>
                                        <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach (array_reverse($peVersions) as $peV) :
                                    $peN = (int) ($peV['VersionNo'] ?? 0);
                                    $peDel = !empty($peV['Deleted']);
                                    ?>
                                    <tr data-v="<?= $peN ?>">
                                        <td class="imppk-col-v" data-label="Version" data-order="<?= $peN ?>"><?= $peN ?><?= !empty($peV['Current']) ? ' <span class="imp-badge imp-badge-ok">Current</span>' : '' ?><?= $peDel ? ' <span class="imp-badge imp-badge-no">Deleted</span>' : '' ?></td>
                                        <td class="imppk-col-note" data-label="Note"><?= $peH($peV['Note'] ?? '') ?></td>
                                        <td class="imppk-col-size" data-label="Size" data-order="<?= (int) ($peV['Bytes'] ?? 0) ?>"><?= $peH($impBytes((int) ($peV['Bytes'] ?? 0))) ?></td>
                                        <td class="imppk-col-when" data-label="Uploaded" data-order="<?= $peH($peV['UploadedAt'] ?? '') ?>"><?= $peH($peDate($peV['UploadedAt'] ?? '')) ?></td>
                                        <td class="imppk-col-by" data-label="By"><?= $peH($peV['UploadedByPersona'] ?? '') ?></td>
                                        <td class="imppk-col-dl" data-label="Downloads"><?= (int) (($peV['Downloads'] ?? [])['Total'] ?? 0) ?></td>
                                        <td class="imp-col-actions">
                                            <div class="imp-row-actions imppk-actions">
                                                <?php if (!$peDel && $peStr($peV['Url'] ?? '') !== '') : ?>
                                                    <a class="imp-btn imp-btn-secondary" href="<?= $peH(UIR . $peStr($peV['Url'])) ?>" target="_blank" rel="noopener"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>
                                                <?php endif; ?>
                                                <?php if (!$peDel && empty($peV['Current']) && !empty($peCan['DeleteVersion'])) : ?>
                                                    <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="deleteversion" data-version="<?= $peN ?>" aria-expanded="false" data-tip="Delete this old version to free space"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Delete version</span></button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (!empty($peCan['Replace'])) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="open-replace" aria-expanded="false" aria-controls="imppk-replace-form"><i class="fas fa-arrows-rotate" aria-hidden="true"></i><span>Replace file</span></button>
                            <form class="imp-card imppk-panel" id="imppk-replace-form" novalidate hidden>
                                <h4>Replace file</h4>
                                <label class="imp-label" for="imppk-r-file">New file</label>
                                <input type="file" class="imp-input" id="imppk-r-file" name="file" accept="<?= $peType === 'graphic' ? '.png,.jpg,.jpeg,.webp' : '.pdf,.docx,.odt' ?>">
                                <label class="imp-label" for="imppk-r-note">What changed?</label>
                                <input type="text" class="imp-input" id="imppk-r-note" name="note" maxlength="200" placeholder="New park day time" required>
                                <label class="imp-check imppk-attest">
                                    <input type="checkbox" name="attest" value="1" required>
                                    <span><?= $peH($Attestation[$peType === 'graphic' ? 'graphic' : 'document']) ?></span>
                                </label>
                                <div class="imp-progress imppk-progress" hidden><span></span></div>
                                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                                <div class="imp-form-actions">
                                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-upload" aria-hidden="true"></i><span>Upload new version</span></button>
                                    <button type="button" class="imp-btn imp-btn-secondary" data-act="close-replace">Cancel</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </div>
            <aside class="imppk-edit-rail" aria-label="Publishing">
                <?php if ($peCanEdit) : ?>
                    <section class="imp-section imppk-publish" aria-labelledby="imppk-publish-title">
                        <h3 id="imppk-publish-title">Who sees it</h3>
                        <?php if ($peAudienceLocked) : ?>
                            <p class="imppk-audience imppk-audience-fixed" id="imppk-audience" data-audience-fixed="<?= $peH($peAudience) ?>">
                                <strong><?= $peH(['players' => 'Players', 'public' => 'Public'][$peAudience] ?? '') ?></strong> (set by an officer)
                            </p>
                            <p class="imp-hint imppk-audience-fixed-note">Save your changes as a draft. An officer publishes them.</p>
                        <?php else : ?>
                            <fieldset class="imp-fieldset imppk-audience" id="imppk-audience">
                                <legend class="rp-sr-only">Who sees it</legend>
                                <?php foreach ($peChoices as $peA) : ?>
                                    <label class="imp-check"><input type="radio" name="audience" value="<?= $peH($peA) ?>"<?= $peA === $peAudience ? ' checked' : '' ?>><span><?= $peH($peAudLabels[$peA]) ?></span></label>
                                <?php endforeach; ?>
                            </fieldset>
                        <?php endif; ?>
                        <p class="imp-hint" id="imppk-publish-note" aria-live="polite"></p>
                        <?php if (!$peManager && !$peIsPublic) : ?>
                            <?php if ($peRequested) : ?>
                                <p class="imp-hint imppk-requested"><i class="fas fa-hand" aria-hidden="true"></i> You asked an officer to make this public. It waits in Team &amp; approvals.</p>
                            <?php else : ?>
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="requestpublic"><i class="fas fa-hand" aria-hidden="true"></i><span>Ask an officer to make this public</span></button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>

                <?php endif; ?>

                <?php $peMoreOpen = $peShowUntil !== '' || $pePublishAt !== '' || !empty($peItem['ReviewDue']) || !empty($peItem['ShowBelow']); ?>
                <details class="imp-section imppk-settings imppk-more" id="imppk-more"<?= $peMoreOpen ? ' open' : '' ?>>
                    <summary>More options</summary>
                    <div class="imppk-settings-grid">
                    <?php if ($peCanSchedule) : ?>
                        <div class="imppk-schedule imppk-setting-wide">
                            <label class="imp-label" for="imppk-publish-at">Publish at <span class="imp-label-opt">(optional: leave empty to publish now)</span></label>
                            <div class="imppk-schedule-row">
                                <input type="text" class="imp-input" id="imppk-publish-at" data-datetime value="<?= $peH($pePublishAt) ?>" autocomplete="off">
                                <button type="button" class="imp-btn imp-btn-secondary imppk-publish-now" data-act="publish-now"<?= $pePublishAt === '' ? ' hidden' : '' ?>><i class="fas fa-xmark" aria-hidden="true"></i><span>Publish now instead</span></button>
                            </div>
                            <?php if ($pePublishAt !== '') : ?>
                                <p class="imp-hint imppk-scheduled-now">Scheduled to go live <?= $peH(date('F j, Y \a\t g:i A T', (int) $pePublishAtTs)) ?>. To publish now, choose Publish now instead, then Publish.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                        <div class="imppk-setting">
                            <label class="imp-label" for="imppk-s-until">Show until <span class="imp-label-opt">(optional)</span></label>
                            <input type="text" class="imp-input" id="imppk-s-until" data-field="show_until" data-date value="<?= $peH($peShowUntil) ?>" autocomplete="off"<?= $peRo ? ' readonly' : '' ?>>
                            <p class="imp-hint">Leave it empty and it stays up. After this day it comes down.</p>
                        </div>
                        <div class="imppk-setting">
                            <label class="imp-label" for="imppk-s-review">Check it by <span class="imp-label-opt">(optional)</span></label>
                            <input type="text" class="imp-input" id="imppk-s-review" data-field="review_by" data-date value="<?= $peH($peItem['ReviewBy'] ?? '') ?>" autocomplete="off"<?= $peRo ? ' readonly' : '' ?>>
                            <p class="imp-hint">It stays up, and the kit flags it as due for a check.</p>
                        </div>
                        <label class="imp-check imppk-setting-wide">
                            <input type="checkbox" data-field="names_officers" value="1"<?= !empty($peItem['NamesOfficers']) ? ' checked' : '' ?><?= $peRo ? ' disabled' : '' ?>>
                            <span>Names current officers (flag it for review when the officers change)</span>
                        </label>
                        <?php if ($peManager && !$peNew && $peCanEdit && (int) ($peScope['park_id'] ?? 0) === 0) : ?>
                            <label class="imp-check imppk-setting-wide">
                                <input type="checkbox" data-field="show_below" value="1"<?= !empty($peItem['ShowBelow']) ? ' checked' : '' ?>>
                                <span><?= $peToken === 'a' ? 'Show on press pages below us' : "Show on our parks' press pages" ?></span>
                            </label>
                        <?php endif; ?>
                    </div>
                </details>

                <?php if ($peCanEdit) : ?>
                    <div class="imppk-actionbar" id="imppk-actionbar">
                        <?php if ($peIsText || !$peNew) : ?>
                            <button type="button" class="imp-btn imp-btn-save" data-act="save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span><?= !$peIsText ? 'Save changes' : ($peStatus === 'live' ? 'Save without publishing' : 'Save draft') ?></span></button>
                        <?php endif; ?>
                        <?php if ($peCanPublish) : ?>
                            <button type="button" class="imp-btn imp-btn-primary" data-act="publish"><i class="fas fa-paper-plane" aria-hidden="true"></i><span data-publish-label><?= $peH($pePublishWords[$peAudience] ?? 'Publish') ?></span></button>
                        <?php endif; ?>
                        <?php if ($peIsText) : ?>
                            <a class="imp-btn imp-btn-secondary" id="imppk-preview" href="<?= $peH(UIR . 'ImpPress/read/' . $peId . '&preview=1') ?>" target="_blank" rel="noopener"<?= $peNew ? ' hidden' : '' ?>><i class="fas fa-eye" aria-hidden="true"></i><span>Preview</span></a>
                        <?php endif; ?>
                        <?php if (!$peNew && !empty($peItem['ReviewDue'])) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="markreviewed" data-tip="It's still right: check it again in six months"><i class="fas fa-check" aria-hidden="true"></i><span>Still right</span></button>
                        <?php endif; ?>
                        <?php if (!$peNew) : ?>
                            <span class="imppk-actionbar-gap" aria-hidden="true"></span>
                            <?php if ($peStatus === 'live') : ?>
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="unpublish" aria-expanded="false" aria-controls="imppk-confirm-unpublish">Unpublish</button>
                            <?php endif; ?>
                            <?php if ($peStatus === 'archived') : ?>
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="restore">Restore</button>
                            <?php elseif (!empty($peCan['Remove'])) : ?>
                                <button type="button" class="imp-btn imp-btn-secondary" data-act="archive" aria-expanded="false" aria-controls="imppk-confirm-archive">Archive</button>
                            <?php endif; ?>
                            <?php if (!empty($peCan['Remove'])) : ?>
                            <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="delete" aria-expanded="false" aria-controls="imppk-confirm-delete"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Delete</span></button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <?php if (!$peNew) : ?>
                        <div class="imp-confirm imppk-confirm" id="imppk-confirm-unpublish" data-confirm="unpublish" hidden>
                            <p>Unpublish “<?= $peH($peTitle !== '' ? $peTitle : $peHeading) ?>”? It goes back to a draft that only your team sees. Its link stops working until you publish it again.</p>
                            <div class="imp-form-actions">
                                <button type="button" class="imp-btn imp-btn-danger" data-confirm-go="unpublish">Unpublish</button>
                                <button type="button" class="imp-btn imp-btn-secondary" data-confirm-cancel>Keep it published</button>
                            </div>
                        </div>
                        <div class="imp-confirm imppk-confirm" id="imppk-confirm-archive" data-confirm="archive" hidden>
                            <p>Archive “<?= $peH($peTitle !== '' ? $peTitle : $peHeading) ?>”? It leaves the press page and downloads. Your team can restore it from the archive.</p>
                            <div class="imp-form-actions">
                                <button type="button" class="imp-btn imp-btn-danger" data-confirm-go="archive">Archive</button>
                                <button type="button" class="imp-btn imp-btn-secondary" data-confirm-cancel>Keep</button>
                            </div>
                        </div>
                        <div class="imp-confirm imppk-confirm" id="imppk-confirm-delete" data-confirm="delete" hidden>
                            <p><?php if ($peIsFile) : ?>The file<?= $peOldVersions > 0 ? ' and its ' . $peOldVersions . ' older version' . ($peOldVersions === 1 ? '' : 's') : '' ?> will be deleted.<?php elseif ($peIsPhoto) : ?>“<?= $peH($peTitle) ?>” leaves the press kit. The photo stays in the Photo Library.<?php else : ?>“<?= $peH($peTitle !== '' ? $peTitle : $peHeading) ?>” will be deleted.<?php endif; ?> Links to it will stop working. This can't be undone.</p>
                            <div class="imp-form-actions">
                                <button type="button" class="imp-btn imp-btn-danger" data-confirm-go="delete">Delete</button>
                                <button type="button" class="imp-btn imp-btn-secondary" data-confirm-cancel>Keep</button>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php $peLink = $peIsText && !$peNew && $peState === 'live'; ?>
                <?php if ($peEmail !== null || $peLink) : ?>
                    <div class="imppk-email-bar" id="imppk-email-bar" role="group" aria-labelledby="imppk-email-h">
                        <h3 id="imppk-email-h"><?= $peEmail !== null ? 'Send it to a reporter' : 'Share it' ?></h3>
                        <?php if ($peLink) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="copy-link" data-link="<?= $peH(UIR . 'ImpPress/read/' . $peId) ?>"><i class="fas fa-link" aria-hidden="true"></i><span>Copy the link</span></button>
                        <?php endif; ?>
                        <?php if ($peEmail !== null) : ?>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="copy-subject"><i class="fas fa-heading" aria-hidden="true"></i><span>Copy the email subject</span></button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="copy-email"><i class="fas fa-envelope" aria-hidden="true"></i><span>Copy the email text</span></button>
                        <?php endif; ?>
                        <span class="imp-hint imppk-email-said" role="status" aria-live="polite"></span>
                    </div>
                <?php endif; ?>

                <?php if ($pePlan !== null) : ?>
                    <div class="imppk-plan-bar imp-form-actions" id="imppk-plan-bar">
                        <button type="button" class="imp-btn imp-btn-secondary" id="imppk-plan-attach" data-act="plan-attach" data-tip="Link this item to the plan item, so the plan offers Copy, Download and Link for it" hidden><i class="fas fa-calendar-plus" aria-hidden="true"></i><span>Attach to plan</span></button>
                        <div class="imp-msg imp-msg-ok imppk-plan-done" id="imppk-plan-done" role="status" hidden></div>
                    </div>
                <?php endif; ?>
            </aside>
        </div>

        <?php if ($peType === 'release' && !$peRo) : ?>
            <template id="imppk-quote-tpl">
                <figure class="imppk-quote" data-quote-row>
                    <textarea class="imppk-f imppk-f-quote" data-quote="text" rows="2" maxlength="600" aria-label="Quote" placeholder="“What they said.”"></textarea>
                    <input type="text" class="imppk-f imppk-f-who" data-quote="who" maxlength="160" aria-label="Who said it" placeholder="— who said it">
                    <button type="button" class="imp-btn imp-btn-danger-quiet imppk-quote-x" data-act="quote-remove" data-tip="Remove this quote"><i class="fas fa-xmark" aria-hidden="true"></i><span class="rp-sr-only">Remove this quote</span></button>
                </figure>
            </template>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($peConfig, $peFlags) ?: 'null') ?>;</script>
<script src="<?= $peH($peJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $peH($peJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $peH($peJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $peH($peJs('imp/imp-press-core.js')) ?>"></script>
<?php if ($pePlan !== null) : ?>
<script src="<?= $peH($peJs('imp/imp-plan-link.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $peH($peJs('imp/imp-press-edit.js')) ?>"></script>
