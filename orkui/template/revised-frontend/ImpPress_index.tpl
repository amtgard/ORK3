<?php
/**
 * Press Kit team view (Controller_ImpPress::index, page 'kit'; spec §5.6
 * S-MUST-1, -4, -8, -9, -10, -13; presskit-design §8.1 as the spec changes it).
 *
 * Top to bottom (the reign prompt first when it shows; then one three-column
 * band .imppk-top holding #imppk-golive, #imppk-contact and #imppk-brand; then
 * the kit list as one card, #imppk-kit, with one column strip over five groups):
 *   #imppk-golive   the go-live checklist. Each undone line links to its Route
 *                   (a line whose Route is this page jumps to its card here).
 *                   A member sees an undone manager-only line with no link, as
 *                   "An officer needs to: {label}" (spec §3.1 rule 2). Once the
 *                   required lines are done: "Your press page is live", the
 *                   public URL read-only with Copy link and an icon Open, the
 *                   downloads address (moved here from storage), and any
 *                   undone recommended line under it.
 *   #imppk-contact  the media contact card: managers edit it in place and
 *                   answer a stale contact with "Still right"; members read it.
 *   #imppk-brand    the built-in, non-deletable Brand item: "Updated {date}",
 *                   Download brand sheet and Download logos, made in the
 *                   browser by ImpBrandKit from window.ImpBrand (the member
 *                   brand the header emits) with includeInternal: false.
 *   #imppk-materials the Add menu (Fact sheet, Press release, Statement to the
 *                   editor; Document or graphic and Press photo as inline
 *                   panels), then one DataTable per item type (cards under
 *                   600px): Title, Audience, State, Review, Downloads, Actions.
 *                   Managers see "Make public" on items a member asked to
 *                   make public; members never see it.
 *   #imppk-storage  "{used} of {quota} MB used"; ORK admins change the limit.
 *
 * Second wave (presskit-design §8.1, Task 81):
 *   #imppk-reign    the reign-change review prompt: shown when the scope's
 *                   officers changed (Kit.OfficerChangedAt) and items that
 *                   name officers are due for review; links each one.
 *   Add menu        "Press release for an event" (not at Amtgard: no
 *                   calendar) opens #imppk-events, which lists
 *                   ImpPressAjax/events as links to &new=release&event={id}.
 *   State column    a scheduled item says when it goes live.
 *   From {scope}    one DataTable per ancestor with live items: Title, Type,
 *                   Audience, "On our press page", Actions (Open, read-only;
 *                   managers: Hide from / Show on our public page where
 *                   CanHideHere).
 *
 * Data: the shell data of ImpPage::impGate() and $Kit, $Checklist, $Items,
 * $Inherited, $ImpPressAttention, $PublicUrl, $DownloadsUrl,
 * $PressUseVersion, $Assets, $IsManager.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, isAdmin, fontsUrl,
 * editBase, hasCalendar, attest:{graphic, document}, inherited, attention,
 * press:{kit, checklist, items, assets, publicUrl, downloadsUrl,
 * pressUseVersion, isManager}, plan: null}; script-safe (JSON_HEX_TAG,
 * invalid UTF-8 substituted). The attestation words are ImpPress::
 * attestationText()'s (ImpPressTeamTplTest pins the parity).
 */
$impShowRule = true;
include __DIR__ . '/Imp_header.tpl';

$pkH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pkJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$pkCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$pkFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
/** 'Nov 30, 2026' from a stored date or timestamp; '' when it doesn't parse. */
$pkDate = static function ($ts): string {
    $s = is_scalar($ts) ? (string) $ts : '';
    $t = $s !== '' ? strtotime($s) : false;
    return $t === false ? '' : date('M j, Y', $t);
};
/** '812 KB', '2.4 MB' (1024-based, as ImpPressCore.formatBytes). */
$pkBytes = static function (int $n): string {
    if ($n < 1024) {
        return $n . ($n === 1 ? ' byte' : ' bytes');
    }
    if ($n < 1048576) {
        return (string) round($n / 1024) . ' KB';
    }
    $mb = round($n / 1048576, 1);
    return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.') . ' MB';
};

$pkScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$pkToken = (string) ($pkScope['token'] ?? 'a');
$pkManager = !empty($IsManager);
$pkAdmin = !empty($ImpIsAdmin);
$pkKit = is_array($Kit ?? null) ? $Kit : [];
$pkContact = is_array($pkKit['Contact'] ?? null) ? $pkKit['Contact'] : [];
$pkChecklist = is_array($Checklist ?? null) ? $Checklist : ['Lines' => [], 'Live' => false];
$pkLines = is_array($pkChecklist['Lines'] ?? null) ? array_values(array_filter($pkChecklist['Lines'], 'is_array')) : [];
$pkLive = !empty($pkChecklist['Live']);
$pkItems = is_array($Items ?? null) ? array_values(array_filter($Items, 'is_array')) : [];
$pkInherited = is_array($Inherited ?? null) ? array_values(array_filter($Inherited, 'is_array')) : [];
$pkAttention = is_array($ImpPressAttention ?? null) ? $ImpPressAttention : [];
$pkAssets = is_array($Assets ?? null) ? $Assets : [];
$pkBrand = is_array($ImpBrand ?? null) ? $ImpBrand : null;
$pkPublicUrl = (string) ($PublicUrl ?? '');
$pkDownloadsUrl = (string) ($DownloadsUrl ?? '');
$pkHere = 'ImpPress/index/' . $pkToken;
$pkEditBase = UIR . 'ImpPress/edit/' . $pkToken;
$pkBrandUrl = (string) (($ImpShell['Urls'] ?? [])['brand'] ?? '');

// The upload attestations, word for word ImpPress::attestationText('graphic' | 'document').
$pkAttest = [
    'graphic' => 'This is not a photograph of people. Photos go through the Photo Library.',
    'document' => 'Any photos in this file follow the Photo Library rules: no one under 18, everyone pictured agreed, credits shown.',
];
// A checklist line whose route is this page jumps to the card that finishes it.
$pkEditors = ['about' => '#edit-about', 'mark' => '#edit-primary_mark'];   // the Brand editor that finishes a line
$pkAnchors = ['contact' => '#imppk-contact', 'handout' => '#imppk-materials'];

$pkAudiences = ['team' => 'Marketing team', 'players' => 'Players', 'public' => 'Public'];
$pkStates = ['draft' => 'Draft', 'live' => 'Live', 'scheduled' => 'Scheduled', 'expired' => 'Expired', 'archived' => 'Archived'];
$pkSections = [
    'factsheet' => ['title' => 'Fact sheet', 'types' => ['factsheet'], 'icon' => 'fa-list-check',
        'empty' => 'No fact sheet yet. It answers the questions every reporter asks first.'],
    'release' => ['title' => 'Press releases', 'types' => ['release'], 'icon' => 'fa-bullhorn',
        'empty' => 'No press releases yet.'],
    'statement' => ['title' => 'Statements', 'types' => ['statement'], 'icon' => 'fa-comment',
        'empty' => 'No statements. Officers write one when the group needs to say something on the record.'],
    'file' => ['title' => 'Documents and graphics', 'types' => ['document', 'graphic'], 'icon' => 'fa-file-arrow-down',
        'empty' => 'No documents or graphics yet: flyers, handouts, permit letters.'],
    'photo' => ['title' => 'Press photos', 'types' => ['photo'], 'icon' => 'fa-camera',
        'empty' => 'No press photos yet. They are linked from the Photo Library, never copied.'],
];
// An empty group's own add action: [?new= type, words]. The file and photo groups open the page's panels instead.
$pkAddLinks = [
    'factsheet' => ['factsheet', 'Add a fact sheet'],
    'release' => ['release', 'Add a press release'],
    'statement' => ['statement', 'Add a statement'],
];
$pkTypeLabels = ['factsheet' => 'Fact sheet', 'release' => 'Press release', 'statement' => 'Statement', 'document' => 'Document', 'graphic' => 'Graphic', 'photo' => 'Press photo'];

$pkHasCalendar = $pkToken !== 'a';   // Amtgard has no calendar of its own
$pkDateTime = static function ($ts): string {
    $s = is_scalar($ts) ? (string) $ts : '';
    $t = $s !== '' ? strtotime($s) : false;
    return $t === false ? '' : date('M j, Y \a\t g:i A', $t);
};
// Reign change (S-SHOULD-8): items that name officers and are due since the change.
$pkOfficerAt = (string) ($pkKit['OfficerChangedAt'] ?? '');
$pkReign = $pkOfficerAt === '' ? [] : array_values(array_filter(
    $pkItems,
    static fn (array $i): bool => !empty($i['NamesOfficers']) && !empty($i['ReviewDue']) && (string) ($i['Status'] ?? '') !== 'archived'
));

$pkStale = [
    'age' => 'Contact not confirmed this reign — still right?',
    'officers' => 'Your officers changed. Is this still the right press contact?',
];
$pkUsed = max(0, (int) ($pkKit['UsedBytes'] ?? 0));
$pkQuota = max(1, (int) ($pkKit['QuotaBytes'] ?? 262144000));
$pkUsedMb = round($pkUsed / 1048576, 1);
$pkQuotaMb = (int) round($pkQuota / 1048576);
$pkPct = (int) min(100, round($pkUsed * 100 / $pkQuota));

$pkBrandUpdated = $pkDate($pkBrand['updated'] ?? ($pkAssets['Updated'] ?? ''));

$pkConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $pkToken,
    'scopeName' => (string) ($pkScope['name'] ?? ''),
    'role' => $pkManager ? 'manager' : 'member',
    'isAdmin' => $pkAdmin,
    'fontsUrl' => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'editBase' => $pkEditBase,
    'hasCalendar' => $pkHasCalendar,
    'attest' => $pkAttest,
    'inherited' => $pkInherited,
    'attention' => $pkAttention,
    'press' => [
        'kit' => $pkKit,
        'checklist' => $pkChecklist,
        'items' => $pkItems,
        'assets' => $pkAssets,
        'publicUrl' => $pkPublicUrl,
        'downloadsUrl' => $pkDownloadsUrl,
        'pressUseVersion' => (string) ($PressUseVersion ?? ''),
        'isManager' => $pkManager,
    ],
    'plan' => null,
];

/** One checklist line's markup. */
$pkLine = static function (array $l) use ($pkH, $pkManager, $pkHere, $pkAnchors, $pkEditors): string {
    $label = (string) ($l['Label'] ?? '');
    $done = !empty($l['Done']);
    $tag = !empty($l['Required']) ? '<span class="imppk-tag">Required</span>' : '<span class="imppk-tag imppk-tag-opt">Recommended</span>';
    $icon = $done ? 'fa-circle-check' : 'fa-circle';
    $out = '<li class="imppk-check-line" data-key="' . $pkH($l['Key'] ?? '') . '" data-done="' . ($done ? '1' : '0') . '">'
        . '<i class="fas ' . $icon . ' imppk-check-icon" aria-hidden="true"></i>'
        . '<span class="rp-sr-only">' . ($done ? 'Done: ' : 'To do: ') . '</span>';
    if ($done) {
        $out .= '<span class="imppk-check-label">' . $pkH($label) . '</span>';
    } elseif (!empty($l['ManagerOnly']) && !$pkManager) {
        $out .= '<span class="imppk-check-label imppk-check-officer">An officer needs to: ' . $pkH($label) . '</span>';
    } else {
        $route = (string) ($l['Route'] ?? '');
        $key = (string) ($l['Key'] ?? '');
        $href = '';
        if ($route === $pkHere && isset($pkAnchors[$key])) {
            $href = $pkAnchors[$key];
        } elseif ($route !== '') {
            $href = UIR . $route . ($pkEditors[$key] ?? '');
        }
        $out .= $href !== ''
            ? '<a class="imppk-check-label imppk-check-link" href="' . $pkH($href) . '" data-imp-guard>' . $pkH($label) . ' <i class="fas fa-arrow-right" aria-hidden="true"></i></a>'
            : '<span class="imppk-check-label">' . $pkH($label) . '</span>';
    }
    return $out . $tag . '</li>';
};

// The setup panel: an officer finishes the contact and the About in one form, on this page.
$pkOpen = [];
foreach ($pkLines as $pkL) {
    $pkOpen[(string) ($pkL['Key'] ?? '')] = empty($pkL['Done']);
}
$pkSetContact = $pkManager && !$pkLive && empty($pkOpen['on']) && !empty($pkOpen['contact']);
$pkSetAbout = $pkManager && !$pkLive && empty($pkOpen['on']) && !empty($pkOpen['about']);
$pkSetup = $pkSetContact || $pkSetAbout;
$pkSetupLast = $pkSetup && empty($pkOpen['mark']);   // saving opens the page

$pkPlayerFile = static fn (array $i): bool => in_array((string) ($i['Type'] ?? ''), ['document', 'graphic'], true)
    && (string) ($i['State'] ?? '') === 'live' && empty($i['Blocked'])
    && in_array((string) ($i['Audience'] ?? ''), ['players', 'public'], true)
    && (empty($i['Inherited']) || (!empty($i['ShowBelow']) && empty($i['HiddenHere'])));
$pkHasPlayerFiles = array_filter(array_merge($pkItems, $pkInherited), $pkPlayerFile) !== [];

/** The downloads address, once there is a file behind it: label, read-only address, Copy. */
$pkDownloadsRow = static function () use ($pkH, $pkDownloadsUrl, $pkHasPlayerFiles): string {
    if ($pkDownloadsUrl === '' || !$pkHasPlayerFiles) {
        return '';
    }
    return '<div class="imppk-url-row">'
        . '<label class="imp-label" for="imppk-downloads-url">Files for your players</label>'
        . '<input type="text" class="imp-input imppk-url" id="imppk-downloads-url" value="' . $pkH($pkDownloadsUrl) . '" readonly>'
        . '<button type="button" class="imp-btn imp-btn-secondary" data-act="copy" data-copy-from="imppk-downloads-url" aria-label="Copy the downloads address"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>'
        . '</div>';
};
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= $pkH($pkCss('revised-frontend/style/imp-press.css')) ?>">

    <div class="imppk" id="imppk-root">
        <div class="imp-msg imp-msg-ok" id="imppk-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imppk-error" role="alert" hidden></div>

        <?php if ($pkReign !== []) : ?>
            <section class="imp-msg imp-msg-warning imppk-reign" id="imppk-reign" aria-labelledby="imppk-reign-title">
                <h2 id="imppk-reign-title"><i class="fas fa-crown" aria-hidden="true"></i> Your officers changed<?= $pkDate($pkOfficerAt) !== '' ? ' on ' . $pkH($pkDate($pkOfficerAt)) : '' ?></h2>
                <p><?= count($pkReign) === 1 ? 'One item names your officers.' : count($pkReign) . ' items name your officers.' ?> Open each one, check the names and titles, and tap <strong>Still right</strong> or fix it. Nothing was taken down.</p>
                <ul class="imppk-reign-list">
                    <?php foreach ($pkReign as $pkR) : ?>
                        <li><a href="<?= $pkH(UIR . (string) ($pkR['EditUrl'] ?? '')) ?>" data-imp-guard><?= $pkH($pkR['Title'] ?? '') ?> <i class="fas fa-arrow-right" aria-hidden="true"></i></a> <span class="imppk-sub"><?= $pkH($pkTypeLabels[(string) ($pkR['Type'] ?? '')] ?? '') ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>


        <div class="imppk-top">
            <section class="imp-card imppk-card imppk-golive" id="imppk-golive" aria-labelledby="imppk-golive-title" data-live="<?= $pkLive ? '1' : '0' ?>">
                <?php if ($pkLive) : ?>
                    <h2 id="imppk-golive-title"><i class="fas fa-circle-check imppk-live-icon" aria-hidden="true"></i> Your press page is live</h2>
                    <div class="imppk-url-row">
                        <label class="rp-sr-only" for="imppk-public-url">Press page address</label>
                        <input type="text" class="imp-input imppk-url" id="imppk-public-url" value="<?= $pkH($pkPublicUrl) ?>" readonly>
                        <button type="button" class="imp-btn imp-btn-primary" data-act="copy" data-copy-from="imppk-public-url"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy link</span></button>
                        <a class="imp-btn imp-btn-secondary imp-btn-icon" href="<?= $pkH($pkPublicUrl) ?>" target="_blank" rel="noopener" data-tip="Open the press page"><i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i><span class="imp-btn-label">Open the press page</span></a>
                    </div>
                    <?= $pkDownloadsRow() ?>
                    <p class="imp-hint">Send this address to reporters. It needs no login and works on a phone.</p>
                    <?php
                    $pkLeft = array_filter($pkLines, static fn (array $l): bool => empty($l['Done']) && empty($l['Required']));
                    if ($pkLeft !== []) :
                        ?>
                        <ul class="imppk-checklist imppk-checklist-after">
                            <?php foreach ($pkLeft as $pkL) : ?>
                                <?= $pkLine($pkL) ?>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php else : ?>
                    <h2 id="imppk-golive-title">Get your press page ready</h2>
                    <p class="imp-hint"><?= $pkSetupLast ? 'One step left. Check these words, save, and your public press page is live.' : 'Your public press page opens once the required lines are done. Until then its address shows nothing.' ?></p>
                    <?php if ($pkSetup) : ?>
                        <form class="imppk-contact-form imppk-setup" id="imppk-setup-form" novalidate data-contact="<?= $pkSetContact ? 1 : 0 ?>" data-about="<?= $pkSetAbout ? 1 : 0 ?>">
                            <?php if ($pkSetContact) : ?>
                                <label class="imp-label" for="imppk-setup-name">Who should reporters contact?</label>
                                <input type="text" class="imp-input" id="imppk-setup-name" name="name" maxlength="120" value="<?= $pkH($pkContact['Name'] ?? '') ?>" placeholder="A name or title, like Communications Officer" required>
                                <label class="imp-label" for="imppk-setup-email">Their email</label>
                                <input type="email" class="imp-input" id="imppk-setup-email" name="email" maxlength="200" value="<?= $pkH($pkContact['Email'] ?? '') ?>" inputmode="email" autocomplete="off" aria-describedby="imppk-setup-email-hint" required>
                                <p class="imp-hint" id="imppk-setup-email-hint">It is printed on the page. Use a shared address you would be happy to see in a newspaper.</p>
                            <?php endif; ?>
                            <?php if ($pkSetAbout) : ?>
                                <label class="imp-label" for="imppk-setup-about">About your group</label>
                                <textarea class="imp-textarea" id="imppk-setup-about" name="about" rows="5" maxlength="300" placeholder="Who you are, where you meet, and that newcomers are welcome." aria-describedby="imppk-setup-about-hint" required><?= $pkH(mb_substr((string) ($AboutDraft ?? ''), 0, 300, 'UTF-8')) ?></textarea>
                                <p class="imp-hint" id="imppk-setup-about-hint"><?= (string) ($AboutDraft ?? '') !== '' ? 'Started from your ORK page. Change anything. ' : '' ?>Brand keeps it, and it goes at the end of every press release.</p>
                            <?php endif; ?>
                            <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                            <div class="imp-form-actions">
                                <button type="submit" class="imp-btn imp-btn-primary"><?= $pkSetupLast ? 'Save and open our press page' : 'Save' ?></button>
                            </div>
                        </form>
                    <?php endif; ?>
                    <ul class="imppk-checklist">
                        <?php foreach ($pkLines as $pkL) :
                            // The form above is the way to do these two; a line that repeats it only adds a second link.
                            if (($pkSetContact && ($pkL['Key'] ?? '') === 'contact') || ($pkSetAbout && ($pkL['Key'] ?? '') === 'about')) {
                                continue;
                            }
                            ?>
                            <?= $pkLine($pkL) ?>
                        <?php endforeach; ?>
                    </ul>
                    <?= $pkDownloadsRow() ?>
                <?php endif; ?>
            </section>

            <?php if (!$pkSetContact) : ?>
            <section class="imp-card imppk-card imppk-contact" id="imppk-contact" aria-labelledby="imppk-contact-title">
                <h2 id="imppk-contact-title"><i class="fas fa-address-card" aria-hidden="true"></i> Media contact</h2>
                <?php
                $pkHasContact = (string) ($pkContact['Email'] ?? '') !== '';
                $pkStaleText = !empty($pkContact['Stale']) ? ($pkStale[(string) ($pkContact['StaleReason'] ?? '')] ?? $pkStale['age']) : '';
                ?>
                <?php if ($pkStaleText !== '') : ?>
                    <div class="imp-msg imp-msg-warning imppk-stale" role="note">
                        <span><?= $pkH($pkStaleText) ?></span>
                        <?php if ($pkManager) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="contact-confirm"><i class="fas fa-check" aria-hidden="true"></i><span>Still right</span></button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="imppk-contact-view" id="imppk-contact-view">
                    <?php if ($pkHasContact) : ?>
                        <p class="imppk-contact-name"><?= $pkH($pkContact['Name'] ?? '') ?></p>
                        <p class="imppk-contact-ways">
                            <span class="imppk-contact-line"><i class="fas fa-envelope" aria-hidden="true"></i> <a href="mailto:<?= $pkH($pkContact['Email'] ?? '') ?>"><?= $pkH($pkContact['Email'] ?? '') ?></a></span>
                            <?php if ((string) ($pkContact['Phone'] ?? '') !== '') : ?>
                                <span class="imppk-contact-line"><i class="fas fa-phone" aria-hidden="true"></i> <?= $pkH($pkContact['Phone']) ?></span>
                            <?php endif; ?>
                        </p>
                        <?php
                        $pkNote = [];
                        if ((string) ($pkContact['Reply'] ?? '') !== '') {
                            $pkNote[] = $pkH($pkContact['Reply']);
                        }
                        if (!empty($pkContact['Confirmed'])) {
                            $pkNote[] = 'Confirmed by ' . $pkH($pkContact['ConfirmedByPersona'] ?? '') . ' on ' . $pkH($pkDate($pkContact['ConfirmedAt'] ?? ''));
                        }
                        ?>
                        <?php if ($pkNote !== []) : ?>
                            <p class="imp-hint imppk-contact-note"><?= implode(' · ', $pkNote) ?></p>
                        <?php endif; ?>
                    <?php elseif ($pkManager) : ?>
                        <p class="imp-hint">Use a role address, like press@yourkingdom.org. Don't use a personal email you wouldn't want in a newspaper.</p>
                    <?php else : ?>
                        <p class="imp-hint">No media contact yet. An officer needs to add one before the press page can open.</p>
                    <?php endif; ?>
                    <?php if ($pkManager) : ?>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="contact-edit" aria-expanded="false" aria-controls="imppk-contact-form"><i class="fas fa-pen" aria-hidden="true"></i><span><?= $pkHasContact ? 'Edit' : 'Add the media contact' ?></span></button>
                    <?php endif; ?>
                </div>
                <?php if ($pkManager) : ?>
                    <form class="imp-inline-form imppk-contact-form" id="imppk-contact-form" novalidate hidden>
                        <label class="imp-label" for="imppk-c-name">Name or title</label>
                        <input type="text" class="imp-input" id="imppk-c-name" name="name" maxlength="120" value="<?= $pkH($pkContact['Name'] ?? '') ?>" placeholder="Kingdom Communications" required>
                        <label class="imp-label" for="imppk-c-email">Email</label>
                        <input type="email" class="imp-input" id="imppk-c-email" name="email" maxlength="200" value="<?= $pkH($pkContact['Email'] ?? '') ?>" inputmode="email" autocomplete="off" required>
                        <label class="imp-label" for="imppk-c-phone">Phone <span class="imp-label-opt">(optional)</span></label>
                        <input type="tel" class="imp-input" id="imppk-c-phone" name="phone" maxlength="40" value="<?= $pkH($pkContact['Phone'] ?? '') ?>" inputmode="tel" autocomplete="off">
                        <label class="imp-label" for="imppk-c-reply">How fast you reply <span class="imp-label-opt">(optional)</span></label>
                        <input type="text" class="imp-input" id="imppk-c-reply" name="reply" maxlength="120" value="<?= $pkH($pkContact['Reply'] ?? '') ?>" placeholder="Usually replies within two days">
                        <p class="imp-hint">Use a role address, like press@yourkingdom.org. Don't use a personal email you wouldn't want in a newspaper. Saving confirms the contact in your name.</p>
                        <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                        <div class="imp-form-actions">
                            <button type="submit" class="imp-btn imp-btn-primary">Save contact</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="contact-cancel">Cancel</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <section class="imp-card imppk-card imppk-brand" id="imppk-brand" aria-labelledby="imppk-brand-title">
                <div class="imppk-card-head">
                    <h2 id="imppk-brand-title"><i class="fas fa-palette" aria-hidden="true"></i> Brand</h2>
                    <p class="imp-hint imppk-brand-updated"><?= $pkBrandUpdated !== '' ? 'Updated ' . $pkH($pkBrandUpdated) : 'Your logos, colors and fonts' ?></p>
                </div>
                <p class="imp-hint">Your logos, colors and fonts as Brand has them, ready for a reporter. Nothing marked internal is included.</p>
                <?php if ($pkBrand === null) : ?>
                    <p class="imp-hint">The brand isn't available here yet, so the brand sheet and logos can't be made.</p>
                <?php endif; ?>
                <?php if ($pkBrand !== null || $pkBrandUrl !== '') : ?>
                    <div class="imppk-brand-actions">
                        <?php if ($pkBrand !== null) : ?>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imppk-brand-sheet" data-act="brand-sheet"><i class="fas fa-file-pdf" aria-hidden="true"></i><span>Download brand sheet</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imppk-brand-logos" data-act="brand-logos"><i class="fas fa-file-zipper" aria-hidden="true"></i><span>Download logos</span></button>
                        <?php endif; ?>
                        <?php if ($pkBrandUrl !== '') : ?>
                            <a class="imp-btn imp-btn-link" href="<?= $pkH(UIR . $pkBrandUrl) ?>" data-imp-guard><i class="fas fa-arrow-right" aria-hidden="true"></i><span>Open Brand</span></a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <p class="imppk-brand-status" role="status" aria-live="polite"></p>
            </section>
        </div>

        <section class="imp-section imppk-materials" id="imppk-materials" aria-labelledby="imppk-materials-title">
            <div class="imp-section-head imppk-materials-head">
                <div>
                    <h2 id="imppk-materials-title">Press kit</h2>
                    <?php
                    $pkNeed = [];
                    if ((int) ($pkAttention['Awaiting'] ?? 0) > 0 && $pkManager) {
                        $pkNeed[] = (int) $pkAttention['Awaiting'] . ' asking to be public';
                    }
                    if ((int) ($pkAttention['ReviewDue'] ?? 0) > 0) {
                        $pkNeed[] = (int) $pkAttention['ReviewDue'] . ' due for review';
                    }
                    if ((int) ($pkAttention['Blocked'] ?? 0) > 0) {
                        $pkNeed[] = (int) $pkAttention['Blocked'] . ' withheld';
                    }
                    ?>
                    <p><?= $pkNeed !== [] ? 'Needs a look: ' . $pkH(implode(' · ', $pkNeed)) . '.' : 'Everything you hand to reporters and players, in one place.' ?></p>
                </div>
                <div class="imppk-add">
                    <button type="button" class="imp-btn imp-btn-primary" id="imppk-add-btn" aria-expanded="false" aria-controls="imppk-add-menu"><i class="fas fa-plus" aria-hidden="true"></i><span>Add</span><i class="fas fa-chevron-down" aria-hidden="true"></i></button>
                    <div class="imppk-add-menu" id="imppk-add-menu" role="menu" hidden>
                        <a class="imppk-add-item" role="menuitem" href="<?= $pkH($pkEditBase . '&new=factsheet') ?>" data-imp-guard><i class="fas fa-list-check" aria-hidden="true"></i>Fact sheet</a>
                        <a class="imppk-add-item" role="menuitem" href="<?= $pkH($pkEditBase . '&new=release') ?>" data-imp-guard><i class="fas fa-bullhorn" aria-hidden="true"></i>Press release</a>
                        <a class="imppk-add-item" role="menuitem" href="<?= $pkH($pkEditBase . '&new=statement') ?>" data-imp-guard><i class="fas fa-comment" aria-hidden="true"></i>Statement</a>
                        <?php if ($pkHasCalendar) : ?>
                            <button type="button" class="imppk-add-item" role="menuitem" data-act="open-events"><i class="fas fa-calendar-day" aria-hidden="true"></i>Press release for an event</button>
                        <?php endif; ?>
                        <button type="button" class="imppk-add-item" role="menuitem" data-act="open-upload"><i class="fas fa-file-arrow-up" aria-hidden="true"></i>Document or graphic</button>
                        <button type="button" class="imppk-add-item" role="menuitem" data-act="open-photo"><i class="fas fa-camera" aria-hidden="true"></i>Press photo</button>
                    </div>
                </div>
            </div>

            <?php if ($pkHasCalendar) : ?>
                <section class="imp-card imppk-panel imppk-events" id="imppk-events" aria-labelledby="imppk-events-title" hidden>
                    <h3 id="imppk-events-title">Press release for an event</h3>
                    <p class="imp-hint">Pick an event from your calendar. The release starts with its name, dates and place, and you change anything.</p>
                    <ul class="imppk-events-list" id="imppk-events-list" aria-live="polite"></ul>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="close-events">Close</button>
                    </div>
                </section>
            <?php endif; ?>

            <form class="imp-card imppk-panel" id="imppk-upload-form" aria-labelledby="imppk-upload-title" novalidate hidden>
                <h3 id="imppk-upload-title">Upload a document or graphic</h3>
                <label class="imppk-drop" id="imppk-drop" for="imppk-file">
                    <i class="fas fa-file-arrow-up" aria-hidden="true"></i>
                    <span class="imppk-drop-text">Drop a file here, or choose one</span>
                    <span class="imp-hint">PDF, DOCX or ODT up to 8 MB · PNG, JPEG or WebP up to 5 MB</span>
                    <input type="file" class="rp-sr-only" id="imppk-file" name="file" accept=".pdf,.docx,.odt,.png,.jpg,.jpeg,.webp">
                </label>
                <p class="imppk-file-name" id="imppk-file-name" hidden></p>
                <label class="imp-label" for="imppk-u-title">Title</label>
                <input type="text" class="imp-input" id="imppk-u-title" name="title" maxlength="160" required>
                <label class="imp-label" for="imppk-u-summary">One-line description</label>
                <input type="text" class="imp-input" id="imppk-u-summary" name="summary" maxlength="240" required>
                <fieldset class="imp-fieldset imppk-audience">
                    <legend class="imp-label">Who can download it</legend>
                    <label class="imp-check"><input type="radio" name="audience" value="team" checked><span>Marketing team — nobody else sees it</span></label>
                    <label class="imp-check"><input type="radio" name="audience" value="players"><span>Players — anyone signed in to the ORK</span></label>
                    <?php if ($pkManager) : ?>
                        <label class="imp-check"><input type="radio" name="audience" value="public"><span>Public — on your press page, for anyone</span></label>
                    <?php else : ?>
                        <label class="imp-check"><input type="checkbox" name="ask_public" value="1"><span>Ask an officer to make this public</span></label>
                    <?php endif; ?>
                </fieldset>
                <label class="imp-label" for="imppk-u-until">Show until <span class="imp-label-opt">(optional)</span></label>
                <input type="text" class="imp-input imppk-date" id="imppk-u-until" name="show_until" data-date autocomplete="off">
                <label class="imp-check imppk-attest">
                    <input type="checkbox" name="attest" value="1" required>
                    <span data-attest="graphic" hidden><?= $pkH($pkAttest['graphic']) ?></span>
                    <span data-attest="document"><?= $pkH($pkAttest['document']) ?></span>
                </label>
                <div class="imp-progress imppk-progress" hidden><span></span></div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-upload" aria-hidden="true"></i><span>Upload</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="close-panel">Cancel</button>
                </div>
            </form>

            <form class="imp-card imppk-panel" id="imppk-photo-form" aria-labelledby="imppk-photo-title" novalidate hidden>
                <h3 id="imppk-photo-title">Add a press photo</h3>
                <p class="imp-hint">Press photos are linked from the Photo Library, never copied. A public press photo needs its uploader's press use consent (<?= $pkH($PressUseVersion ?? '') ?>).</p>
                <div class="imppk-photo-search">
                    <label class="rp-sr-only" for="imppk-photo-q">Search the Photo Library</label>
                    <input type="search" class="imp-input" id="imppk-photo-q" placeholder="Search the Photo Library" autocomplete="off">
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="photo-search"><i class="fas fa-magnifying-glass" aria-hidden="true"></i><span>Search</span></button>
                </div>
                <div class="imppk-photo-grid" id="imppk-photo-grid" role="listbox" aria-label="Photos"></div>
                <button type="button" class="imp-btn imp-btn-link" data-act="photo-more" hidden>Show more photos</button>
                <fieldset class="imp-fieldset imppk-audience">
                    <legend class="imp-label">Who can see it</legend>
                    <label class="imp-check"><input type="radio" name="audience" value="team" checked><span>Marketing team — nobody else sees it</span></label>
                    <?php if ($pkManager) : ?>
                        <label class="imp-check"><input type="radio" name="audience" value="public"><span>Public — on your press page, for anyone</span></label>
                    <?php else : ?>
                        <label class="imp-check"><input type="checkbox" name="ask_public" value="1"><span>Ask an officer to make this public</span></label>
                    <?php endif; ?>
                </fieldset>
                <label class="imp-label" for="imppk-p-caption">Press caption</label>
                <textarea class="imp-textarea" id="imppk-p-caption" name="caption" rows="3" maxlength="600" required></textarea>
                <p class="imp-hint"><span class="imppk-wc" id="imppk-p-wc">0 of 40 words</span> · Who, what, where and when. Use persona names unless the person has agreed to be named.</p>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-plus" aria-hidden="true"></i><span>Add to press kit</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="close-panel">Cancel</button>
                </div>
            </form>

            <div class="imp-card imppk-kit" id="imppk-kit">
            <?php if ($pkItems !== []) : ?><div class="imppk-kit-cols" aria-hidden="true"><span>Title</span><span>Audience</span><span>State</span><span>Review</span><span data-tip="Counts are approximate (bots are not counted) and never say who downloaded anything.">Downloads</span><span></span></div><?php endif; ?>

            <?php foreach ($pkSections as $pkSec => $pkDef) :
                $pkRows = array_values(array_filter($pkItems, static fn (array $i): bool => in_array((string) ($i['Type'] ?? ''), $pkDef['types'], true)));
                if ($pkRows === [] && $pkSec === 'statement') {
                    continue;   // rare, and always in the Add menu
                }
                ?>
                <div class="imppk-sec<?= $pkRows === [] ? ' imppk-sec-none' : '' ?>" id="imppk-sec-<?= $pkH($pkSec) ?>">
                    <div class="imppk-sec-head">
                        <h3 class="imppk-sec-title"><i class="fas <?= $pkH($pkDef['icon']) ?>" aria-hidden="true"></i> <?= $pkH($pkDef['title']) ?> <span class="imp-count-pill"><?= count($pkRows) ?></span></h3>
                        <?php if ($pkRows === []) : ?>
                            <p class="imp-hint imppk-sec-empty"><?= $pkH($pkDef['empty']) ?></p>
                            <?php if (isset($pkAddLinks[$pkSec])) : ?>
                                <a class="imp-btn imp-btn-link imppk-sec-add" href="<?= $pkH($pkEditBase . '&new=' . $pkAddLinks[$pkSec][0]) ?>" data-imp-guard><i class="fas fa-plus" aria-hidden="true"></i><span><?= $pkH($pkAddLinks[$pkSec][1]) ?></span></a>
                            <?php else : ?>
                                <button type="button" class="imp-btn imp-btn-link imppk-sec-add" data-act="<?= $pkSec === 'file' ? 'open-upload' : 'open-photo' ?>"><i class="fas fa-plus" aria-hidden="true"></i><span><?= $pkSec === 'file' ? 'Add a document or graphic' : 'Add a press photo' ?></span></button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($pkRows !== []) : ?>
                        <div class="rp-table-area imp-table-area">
                            <table class="imp-dt imppk-dt" id="imppk-t-<?= $pkH($pkSec) ?>">
                                <?php /* The widths live on the cols: a fixed table takes them from its first row, and the clipped header is not one. */ ?>
                                <colgroup><col class="imp-col-name"><col class="imppk-col-aud"><col class="imppk-col-state"><col class="imppk-col-review"><col class="imppk-col-dl"><col class="imp-col-actions"></colgroup>
                                <thead>
                                    <tr>
                                        <th class="imp-col-name">Title</th>
                                        <th class="imppk-col-aud">Audience</th>
                                        <th class="imppk-col-state">State</th>
                                        <th class="imppk-col-review">Review</th>
                                        <th class="imppk-col-dl" data-tip="Counts are approximate (bots are not counted) and never say who downloaded anything.">Downloads</th>
                                        <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($pkRows as $pkRow) :
                                    $pkId = (int) ($pkRow['ItemId'] ?? 0);
                                    $pkType = (string) ($pkRow['Type'] ?? '');
                                    $pkTitle = (string) ($pkRow['Title'] ?? '');
                                    $pkBlocked = !empty($pkRow['Blocked']);
                                    $pkState = (string) ($pkRow['State'] ?? 'draft');
                                    $pkStateKey = $pkBlocked ? 'blocked' : $pkState;
                                    $pkStateText = $pkBlocked ? 'Withheld' : ($pkStates[$pkState] ?? ucfirst($pkState));
                                    $pkDl = is_array($pkRow['Downloads'] ?? null) ? $pkRow['Downloads'] : [];
                                    $pkReviewBy = (string) ($pkRow['ReviewBy'] ?? '');
                                    $pkShowUntil = (string) ($pkRow['ShowUntil'] ?? '');
                                    $pkEdit = (string) ($pkRow['EditUrl'] ?? '');
                                    ?>
                                    <tr data-id="<?= $pkId ?>" data-type="<?= $pkH($pkType) ?>" data-title="<?= $pkH($pkTitle) ?>">
                                        <td class="imp-col-name" data-label="Title" data-order="<?= $pkH($pkTitle) ?>">
                                            <span class="imppk-title-main">
                                                <a class="imppk-title" href="<?= $pkH(UIR . $pkEdit) ?>" data-imp-guard><?= $pkH($pkTitle) ?></a>
                                                <?php if ($pkSec === 'file') : ?>
                                                    <span class="imp-badge imp-badge-opt"><?= $pkH($pkTypeLabels[$pkType] ?? $pkType) ?><?= (string) ($pkRow['Ext'] ?? '') !== '' ? ' · ' . $pkH(strtoupper((string) $pkRow['Ext'])) : '' ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($pkRow['HasDraft']) && $pkState !== 'draft') : ?>
                                                    <span class="imp-badge imp-badge-wait" data-tip="Saved changes not published yet">Unpublished changes</span>
                                                <?php endif; ?>
                                            </span>
                                            <?php if ((string) ($pkRow['Summary'] ?? '') !== '') : ?>
                                                <span class="imppk-summary"><?= $pkH($pkRow['Summary']) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($pkRow['PublicRequested'])) : ?>
                                                <span class="imppk-requested"><i class="fas fa-hand" aria-hidden="true"></i> Asked to be public<?= (string) ($pkRow['RequestedByPersona'] ?? '') !== '' ? ' by ' . $pkH($pkRow['RequestedByPersona']) : '' ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="imppk-col-aud" data-label="Audience"><?= $pkH($pkAudiences[(string) ($pkRow['Audience'] ?? 'team')] ?? '') ?></td>
                                        <td class="imppk-col-state" data-label="State" data-order="<?= $pkH($pkStateKey) ?>">
                                            <span class="imppk-pill" data-state="<?= $pkH($pkStateKey) ?>"><?= $pkH($pkStateText) ?></span>
                                            <?php if ($pkBlocked && (string) ($pkRow['BlockText'] ?? '') !== '') : ?>
                                                <span class="imppk-block"><?= $pkH($pkRow['BlockText']) ?></span>
                                            <?php elseif ($pkState === 'scheduled' && $pkDateTime($pkRow['PublishAt'] ?? '') !== '') : ?>
                                                <span class="imppk-sub">Goes live <?= $pkH($pkDateTime($pkRow['PublishAt'])) ?></span>
                                            <?php elseif ($pkShowUntil !== '' && $pkState === 'live') : ?>
                                                <span class="imppk-sub">Until <?= $pkH($pkDate($pkShowUntil)) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="imppk-col-review" data-label="Review" data-order="<?= $pkH($pkReviewBy) ?>">
                                            <?php if (!empty($pkRow['ReviewDue'])) : ?>
                                                <span class="imppk-due"><i class="fas fa-clock" aria-hidden="true"></i> Review due</span>
                                            <?php elseif ($pkReviewBy !== '') : ?>
                                                <span class="imppk-sub">By <?= $pkH($pkDate($pkReviewBy)) ?></span>
                                            <?php else : ?>
                                                <span class="imppk-sub">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="imppk-col-dl" data-label="Downloads" data-order="<?= (int) ($pkDl['Total'] ?? 0) ?>">
                                            <span data-tip="<?= $pkH('30 days: ' . (int) ($pkDl['Last30'] ?? 0) . ' · Public: ' . (int) ($pkDl['Public'] ?? 0) . ' · Signed-in: ' . (int) ($pkDl['Signed'] ?? 0)) ?>"><?= (int) ($pkDl['Total'] ?? 0) ?></span>
                                        </td>
                                        <td class="imp-col-actions">
                                            <div class="imp-row-actions imppk-actions">
                                                <a class="imp-btn imp-btn-secondary" data-act="open" href="<?= $pkH(UIR . $pkEdit) ?>" data-imp-guard data-tip="Open it to edit, publish or archive"><i class="fas fa-pen-to-square" aria-hidden="true"></i><span>Open</span></a>
                                                <?php if ($pkManager && !empty($pkRow['PublicRequested'])) : ?>
                                                    <button type="button" class="imp-btn imp-btn-primary" data-act="makepublic" aria-expanded="false" data-tip="Put it on the public press page now"><i class="fas fa-globe" aria-hidden="true"></i><span>Make public</span></button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>

            <?php
            $pkByOwner = [];
            foreach ($pkInherited as $pkRow) {
                $pkByOwner[(string) ($pkRow['OwnerName'] ?? '')][] = $pkRow;
            }
            $pkOwnerN = 0;
            foreach ($pkByOwner as $pkOwner => $pkRows) :
                $pkOwnerN++;
                ?>
                <div class="imppk-sec imppk-inherited" id="imppk-from-<?= $pkOwnerN ?>">
                    <h3 class="imppk-sec-title"><i class="fas fa-sitemap" aria-hidden="true"></i> From <?= $pkH($pkOwner) ?> <span class="imp-count-pill"><?= count($pkRows) ?></span></h3>
                    <p class="imp-hint imppk-sec-empty">Read-only: only <?= $pkH($pkOwner) ?>'s team can change these. Items they share below can appear on your public press page.</p>
                    <div class="rp-table-area imp-table-area">
                        <table class="imp-dt imppk-dt" id="imppk-t-from-<?= $pkOwnerN ?>">
                            <thead>
                                <tr>
                                    <th class="imp-col-name">Title</th>
                                    <th class="imppk-col-type">Type</th>
                                    <th class="imppk-col-aud">Audience</th>
                                    <th class="imppk-col-here" data-tip="Whether this item shows on your own public press page">On our press page</th>
                                    <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($pkRows as $pkRow) :
                                $pkId = (int) ($pkRow['ItemId'] ?? 0);
                                $pkTitle = (string) ($pkRow['Title'] ?? '');
                                $pkHidden = !empty($pkRow['HiddenHere']);
                                $pkReach = !empty($pkRow['ShowBelow']) && (string) ($pkRow['Audience'] ?? '') === 'public';
                                $pkHere = !$pkReach ? 'Not shared below' : ($pkHidden ? 'Hidden' : 'Shown');
                                ?>
                                <tr data-id="<?= $pkId ?>" data-title="<?= $pkH($pkTitle) ?>">
                                    <td class="imp-col-name" data-label="Title" data-order="<?= $pkH($pkTitle) ?>">
                                        <span class="imppk-title-main">
                                            <span class="imp-badge imp-badge-opt">From <?= $pkH($pkOwner) ?></span>
                                            <a class="imppk-title" href="<?= $pkH($pkEditBase . '&item=' . $pkId) ?>" data-imp-guard><?= $pkH($pkTitle) ?></a>
                                        </span>
                                        <?php if ((string) ($pkRow['Summary'] ?? '') !== '') : ?>
                                            <span class="imppk-summary"><?= $pkH($pkRow['Summary']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="imppk-col-type" data-label="Type"><?= $pkH($pkTypeLabels[(string) ($pkRow['Type'] ?? '')] ?? '') ?></td>
                                    <td class="imppk-col-aud" data-label="Audience"><?= $pkH($pkAudiences[(string) ($pkRow['Audience'] ?? 'team')] ?? '') ?></td>
                                    <td class="imppk-col-here" data-label="On our press page"><span class="imppk-here" data-here="<?= $pkReach ? ($pkHidden ? 'hidden' : 'shown') : 'none' ?>"><?= $pkH($pkHere) ?></span></td>
                                    <td class="imp-col-actions">
                                        <div class="imp-row-actions imppk-actions">
                                            <a class="imp-btn imp-btn-secondary" href="<?= $pkH($pkEditBase . '&item=' . $pkId) ?>" data-imp-guard data-tip="Read it. Only its own team can change it"><i class="fas fa-eye" aria-hidden="true"></i><span>Open</span></a>
                                            <?php if (!empty($pkRow['CanHideHere'])) : ?>
                                                <button type="button" class="imp-btn imp-btn-secondary" data-act="hide" data-hidden="<?= $pkHidden ? '0' : '1' ?>" data-tip="<?= $pkHidden ? 'Put it back on your public press page' : 'Take it off your public press page. It stays on ' . $pkH($pkOwner) . "'s" ?>"><i class="fas <?= $pkHidden ? 'fa-eye' : 'fa-eye-slash' ?>" aria-hidden="true"></i><span><?= $pkHidden ? 'Show on our public page' : 'Hide from our public page' ?></span></button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <?php if ($pkUsed > 0 || $pkAdmin) : /* nothing stored yet: nothing to measure */ ?>
        <section class="imp-section imppk-storage" id="imppk-storage" aria-labelledby="imppk-storage-title">
            <h2 id="imppk-storage-title" class="rp-sr-only">Storage and links</h2>
            <div class="imppk-meter-row">
                <span class="imppk-meter" aria-hidden="true"><span style="width:<?= $pkPct ?>%"></span></span>
                <span class="imppk-meter-text"><?= $pkH(rtrim(rtrim(number_format($pkUsedMb, 1, '.', ''), '0'), '.')) ?> of <?= $pkQuotaMb ?> MB used</span>
                <?php if ($pkAdmin) : ?>
                    <button type="button" class="imp-btn imp-btn-link" data-act="quota-edit" aria-expanded="false" aria-controls="imppk-quota-form">Change limit</button>
                <?php endif; ?>
            </div>
            <?php if ($pkAdmin) : ?>
                <form class="imp-inline-form imppk-quota-form" id="imppk-quota-form" novalidate hidden>
                    <label class="imp-label" for="imppk-quota-mb">Storage limit in MB</label>
                    <input type="number" class="imp-input" id="imppk-quota-mb" min="1" max="10240" step="1" value="<?= $pkQuotaMb ?>" inputmode="numeric">
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-primary">Save limit</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="quota-cancel">Cancel</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <?php endif; ?>

        <?php if ($pkManager) : /* The inline row "Make public" opens under its item ({title}); never shown as it is. */ ?>
        <template id="imppk-public-tpl">
            <form class="imp-inline-form imp-child-form imppk-rowform" data-form="makepublic">
                <div class="imp-confirm">
                    <p data-fill="question">Make “{title}” public? It will appear on the public press page now, for anyone.</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-primary">Make public</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Not now</button>
                    </div>
                </div>
            </form>
        </template>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($pkConfig, $pkFlags) ?: 'null') ?>;</script>
<script src="<?= $pkH($pkJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $pkH($pkJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $pkH($pkJs('imp/imp-api.js')) ?>"></script>
<?php if ($pkBrand === null) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $pkH($pkJs('imp/imp-brand-core.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $pkH($pkJs('imp/imp-pdf.js')) ?>"></script>
<script src="<?= $pkH($pkJs('imp/imp-brand-sheet.js')) ?>"></script>
<script src="<?= $pkH($pkJs('imp/imp-brand-kit.js')) ?>"></script>
<script src="<?= $pkH($pkJs('imp/imp-press-core.js')) ?>"></script>
<script src="<?= $pkH($pkJs('imp/imp-press.js')) ?>"></script>
