<?php
/**
 * Planner channels (Controller_ImpPlan::channels, page 'channels', managers;
 * spec PL-M3; planner-design §8.1).
 *
 * Top to bottom:
 *   #impla-starters   only while the group has no channels at all: the six
 *                     starter platforms to tick and name, saved in one step
 *                     (ImpPlanAjax/channelstarters). imp-plan-channels.js
 *                     prefills it once from the brand's own handles
 *                     (window.ImpBrand.words.handles; never an ancestor's).
 *   #impla-channels   the channels as a DataTable (cards under 600px):
 *                     Channel, Platform, Image size, Posts a week, Status,
 *                     and Edit / Archive or Bring back / Remove (only for a
 *                     channel no item has named), each in an inline row.
 *   #impla-ch-new     "Add channel" in the section head; it opens
 *   #impla-chform     Add a channel: name, platform, link or handle, default
 *                     image size, posts a week (open at once when the group
 *                     has no channels).
 *   #impla-chconnect-tpl  Connect / Connection on an active channel's row, only
 *                     when the server can store connections ($CanConnect): a step by
 *                     step wizard for Discord, Zapier and Make, then test, change and
 *                     disconnect (imp-plan-connect.js). The stored link is
 *                     never printed back.
 *   the Channels lede says "The ORK never posts by itself and never needs your
 *                     account password." No password field exists.
 *   Layout: Channels and Recurring items are the main column; Settings and
 *                     Hand over are the rail (.imp-cols / .imp-rail).
 *   #impla-settings   the scope's default post time (Flatpickr, altInput) and
 *                     "Posts need an officer's OK before Ready" (PL-S7).
 *   #impla-series     recurring items (PL-S3) as a DataTable: item, how it
 *                     repeats, the next dates, Active / Stopped, and Stop
 *                     (its creator or an officer; CanStop) behind an inline
 *                     confirm row (#impla-seriesstop-tpl).
 *   #impla-handover   hand-over (PL-S12): "Reassign all of {person}'s open
 *                     items to…". Count their items asks the lib for a
 *                     dry-run count first; only the inline confirm
 *                     #impla-handover-confirm ("Hand over {person}'s items")
 *                     moves anything.
 *
 * Data: the shell data of ImpPage::impGate() and $Channels (ImpPlanChannel::
 * listing with archived rows), $Settings {DefaultPostTime, NeedsOk,
 * OnboardingDismissed} | null, $Platforms (ImpPlanChannel::PLATFORMS),
 * $SizeKeys, $People, $Series (ImpPlanSeries::listing), $CanConnect and
 * $Connections {channelId: {Kind, Label}} (ImpPlanConnection::listing).
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, planner: {page:
 * 'channels', channels, settings, platforms, sizeKeys, starters, series,
 * people: [{MundaneId, Persona}]}}; script-safe (JSON_HEX_TAG, invalid UTF-8
 * substituted).
 */
include __DIR__ . '/Imp_header.tpl';

$chH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$chJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$chCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$chFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$chScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$chToken = (string) ($chScope['token'] ?? 'a');
$chChannels = is_array($Channels ?? null) ? array_values(array_filter($Channels, 'is_array')) : [];
$chPlatforms = is_array($Platforms ?? null) ? array_filter($Platforms, 'is_array') : [];
$chSizes = is_array($SizeKeys ?? null) ? array_values(array_filter($SizeKeys, 'is_string')) : [];
$chSettings = is_array($Settings ?? null) ? $Settings : null;
$chTime = (string) ($chSettings['DefaultPostTime'] ?? '18:00');
$chTime = preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $chTime) ? $chTime : '18:00';
$chTimeText = date('g:i A', (int) strtotime('2000-01-01 ' . $chTime . ':00'));
// ImpPlanChannel::STARTERS: offered to a group with no channels yet.
$chStarters = array_values(array_filter(
    ['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'],
    static fn (string $k): bool => isset($chPlatforms[$k])
));
$chActive = count(array_filter($chChannels, static fn (array $c): bool => !empty($c['Active'])));
$chCanConnect = !empty($CanConnect);
$chConnections = is_array($Connections ?? null) ? $Connections : [];
$chNeedsOk = !empty($chSettings['NeedsOk']);
$chSeries = is_array($Series ?? null) ? array_values(array_filter($Series, static fn ($r): bool => is_array($r) && (int) ($r['SeriesId'] ?? 0) > 0)) : [];
$chPeople = [];
foreach (is_array($People ?? null) ? $People : [] as $chP) {
    if (is_array($chP) && (int) ($chP['MundaneId'] ?? 0) > 0) {
        $chPeople[] = ['MundaneId' => (int) $chP['MundaneId'], 'Persona' => (string) ($chP['Persona'] ?? '')];
    }
}

/** 'Sat, Mar 13' for a Y-m-d date, else ''. */
$chDay = static function (string $ymd): string {
    $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) ? strtotime($ymd . ' 00:00:00') : false;
    return $t === false ? '' : date('D, M j', $t);
};
/** How a series repeats, in words (ImpPlanSeries rules; Weekday is ISO 1 = Monday … 7 = Sunday). */
$chRuleWords = static function (array $s): string {
    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    $nth = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', 5 => 'last'];
    $day = $days[(int) ($s['Weekday'] ?? 0)] ?? '';
    switch ((string) ($s['Rule'] ?? '')) {
        case 'weekly':
            return $day !== '' ? 'Every ' . $day : 'Every week';
        case 'every_n_weeks':
            $n = max(1, (int) ($s['IntervalWeeks'] ?? 1));
            return ($n === 1 ? 'Every week' : 'Every ' . $n . ' weeks') . ($day !== '' ? ' on ' . $day : '');
        case 'monthly_weekday':
            $w = $nth[(int) ($s['WeekOfMonth'] ?? 0)] ?? '';
            return $w !== '' && $day !== '' ? 'The ' . $w . ' ' . $day . ' of each month' : 'Every month';
        case 'monthly_day':
            $d = (int) ($s['MonthDay'] ?? 0);
            return $d > 0 ? 'Day ' . $d . ' of each month' : 'Every month';
    }
    return 'Repeats';
};

/** A size key read as words until imp-plan-channels.js relabels it from ImpCore.SIZES. */
$chSizeWords = static fn (string $key): string => $key === '' ? 'None' : ucfirst(str_replace('_', ' ', $key));
$chPlatformLabel = static fn (string $key): string => (string) ($chPlatforms[$key]['label'] ?? $key);
$chPlatformIcon = static function (string $key) use ($chPlatforms): string {
    $icon = (string) ($chPlatforms[$key]['icon'] ?? 'fas fa-bullhorn');
    return preg_match('/^fa[bs] fa-[a-z0-9-]+$/', $icon) ? $icon : 'fas fa-bullhorn';
};

/**
 * The channel fields, shared by Add a channel ($idp = 'impla-ch-') and the
 * Edit row template ($idp = '': labels carry data-for, the script gives ids).
 */
$chFields = static function (string $idp) use ($chH, $chPlatforms, $chSizes, $chSizeWords): string {
    $label = static fn (string $f, string $text, string $opt = ''): string => '<label class="imp-label" '
        . ($idp !== '' ? 'for="' . $idp . $f . '"' : 'data-for="' . $f . '"') . '>' . $text
        . ($opt !== '' ? ' <span class="imp-label-opt">' . $opt . '</span>' : '') . '</label>';
    $id = static fn (string $f): string => $idp !== '' ? ' id="' . $idp . $f . '"' : '';
    $out = '<div class="impla-fields">';
    $out .= '<div class="imp-field impla-f-name">' . $label('name', 'Name')
        . '<input type="text" class="imp-input" data-field="name"' . $id('name') . ' maxlength="80" autocomplete="off" required placeholder="Park Facebook group">'
        . '</div>';
    $out .= '<div class="imp-field impla-f-platform">' . $label('platform', 'Which site or app')
        . '<select class="imp-input" data-field="platform"' . $id('platform') . ' required><option value="">Choose…</option>';
    foreach ($chPlatforms as $key => $meta) {
        $out .= '<option value="' . $chH($key) . '">' . $chH($meta['label'] ?? $key) . '</option>';
    }
    $out .= '</select></div>';
    $out .= '<div class="imp-field impla-f-link">' . $label('link', 'Link or handle', '(optional)')
        . '<input type="text" class="imp-input" data-field="link"' . $id('link') . ' maxlength="255" autocomplete="off" inputmode="url" placeholder="https://… or @handle">'
        . '<p class="imp-hint">When it’s time to post, the Planner opens this for you.</p></div>';
    $out .= '<div class="imp-field impla-f-size">' . $label('size', 'Usual image shape')
        . '<select class="imp-input" data-field="size"' . $id('size') . '><option value="">None</option>';
    foreach ($chSizes as $key) {
        $out .= '<option value="' . $chH($key) . '" data-size>' . $chH($chSizeWords($key)) . '</option>';
    }
    $out .= '</select></div>';
    $out .= '<div class="imp-field impla-f-cadence">' . $label('cadence', 'How many posts a week you want', '(optional)')
        . '<input type="number" class="imp-input" data-field="cadence"' . $id('cadence') . ' min="0" max="21" step="1" inputmode="numeric" placeholder="0">'
        . '<p class="imp-hint">The calendar tells you when a week has fewer.</p></div>';
    return $out . '</div>';
};

$chConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $chToken,
    'scopeName' => (string) ($chScope['name'] ?? ''),
    'role' => (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member',
    'planner' => [
        'page' => 'channels',
        'channels' => $chChannels,
        'settings' => $chSettings,
        'platforms' => (object) $chPlatforms,
        'sizeKeys' => $chSizes,
        'starters' => $chStarters,
        'series' => $chSeries,
        'people' => $chPeople,
        'connections' => (object) $chConnections,
    ],
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="<?= $chH($chCss('revised-frontend/style/imp-plan.css')) ?>">
<link rel="stylesheet" href="<?= $chH($chCss('revised-frontend/style/imp-plan-admin.css')) ?>">

    <div class="impla" id="impla-channels-root">
        <div class="imp-msg imp-msg-ok" id="impla-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="impla-error" role="alert" hidden></div>

        <div class="imp-cols">
        <div class="impla-main">
        <section class="imp-section" aria-labelledby="impla-ch-title">
            <div class="imp-section-head">
                <h2 id="impla-ch-title">Channels <span class="imp-count-pill"><?= $chActive ?></span></h2>
                <p>The accounts <?= $chH($chScope['name'] ?? '') ?> posts to. Each page, group or account is one channel, so a Facebook page and a Facebook group are two. When it's time to post, the Planner opens each one for you.<?= $chCanConnect ? ' Connect a channel to send posts to Discord, Zapier or Make with one button.' : '' ?> The ORK never posts by itself and never needs your account password.</p>
                <button type="button" class="imp-btn imp-btn-primary" id="impla-ch-new" aria-expanded="<?= $chChannels === [] ? 'true' : 'false' ?>" aria-controls="impla-chform"><i class="fas fa-plus" aria-hidden="true"></i><span>Add channel</span></button>
            </div>

            <?php if ($chChannels === []) : ?>
                <form class="imp-card impla-card impla-starters" id="impla-starters" novalidate>
                    <h3>Add your channels</h3>
                    <p class="impla-lede">Tick the accounts your group uses and give each a name your team will recognize. You can add others below.</p>
                    <p class="imp-msg imp-msg-info impla-starters-brand" id="impla-starters-brand" hidden><i class="fas fa-palette" aria-hidden="true"></i><span>Filled in from your brand's accounts. Check them before you add them.</span></p>
                    <ul class="impla-starter-list">
                        <?php foreach ($chStarters as $chKey) :
                            $chLabel = $chPlatformLabel($chKey);
                            ?>
                            <li class="impla-starter" data-platform="<?= $chH($chKey) ?>">
                                <label class="imp-check impla-starter-tick">
                                    <input type="checkbox" value="1" aria-label="Add <?= $chH($chLabel) ?>">
                                    <span><i class="<?= $chH($chPlatformIcon($chKey)) ?>" aria-hidden="true"></i> <?= $chH($chLabel) ?></span>
                                </label>
                                <input type="text" class="imp-input" data-field="name" maxlength="80" autocomplete="off" placeholder="<?= $chH($chLabel) ?>" aria-label="<?= $chH($chLabel) ?> name">
                                <input type="text" class="imp-input" data-field="link" maxlength="255" autocomplete="off" inputmode="url" placeholder="Link or @handle (optional)" aria-label="<?= $chH($chLabel) ?> link or handle">
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-primary" id="impla-starters-add" disabled><i class="fas fa-plus" aria-hidden="true"></i><span>Add 0 channels</span></button>
                    </div>
                </form>
            <?php else : ?>
                <div class="rp-table-area imp-table-area">
                    <table class="imp-dt impla-dt" id="impla-channels">
                        <thead>
                            <tr>
                                <th class="imp-col-name">Channel</th>
                                <th class="impla-col-platform">Site or app</th>
                                <th class="impla-col-size">Image shape</th>
                                <th class="impla-col-cadence">Posts wanted a week</th>
                                <th class="impla-col-state">Status</th>
                                <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($chChannels as $chRow) :
                            $chId = (int) ($chRow['ChannelId'] ?? 0);
                            $chPlatform = (string) ($chRow['Platform'] ?? '');
                            $chOn = !empty($chRow['Active']);
                            $chSize = (string) ($chRow['DefaultSize'] ?? '');
                            $chCad = (int) ($chRow['CadencePerWeek'] ?? 0);
                            $chOpen = (string) ($chRow['OpenUrl'] ?? '');
                            $chLink = (string) ($chRow['Link'] ?? '');
                            $chConn = is_array($chConnections[$chId] ?? null) ? $chConnections[$chId] : null;
                            ?>
                            <tr data-id="<?= $chId ?>"<?= $chOn ? '' : ' class="impla-archived"' ?>>
                                <td class="imp-col-name" data-label="Channel" data-order="<?= $chH($chRow['Name'] ?? '') ?>">
                                    <span class="impla-chname"><i class="<?= $chH($chPlatformIcon($chPlatform)) ?>" aria-hidden="true"></i><?= $chH($chRow['Name'] ?? '') ?></span>
                                    <?php if ($chOpen !== '') : ?>
                                        <a class="impla-chlink" href="<?= $chH($chOpen) ?>" target="_blank" rel="noopener"><?= $chH($chLink !== '' ? $chLink : $chOpen) ?></a>
                                    <?php elseif ($chLink !== '') : ?>
                                        <span class="impla-chlink"><?= $chH($chLink) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="impla-col-platform" data-label="Site or app"><span><?= $chH($chRow['PlatformLabel'] ?? $chPlatformLabel($chPlatform)) ?><?php if ($chConn !== null) : ?><span class="impla-chconn"><?= ($chConn['Kind'] ?? '') === 'discord' ? 'Connected' : 'Through ' . $chH($chConn['Label'] ?? '') ?></span><?php endif; ?></span></td>
                                <td class="impla-col-size" data-label="Image shape"><span data-size-cell="<?= $chH($chSize) ?>"><?= $chH($chSizeWords($chSize)) ?></span></td>
                                <td class="impla-col-cadence" data-label="Posts wanted a week" data-order="<?= $chCad ?>"><?= $chCad > 0 ? $chCad : '<span class="imp-muted">Not set</span>' ?></td>
                                <td class="impla-col-state" data-label="Status">
                                    <?php if ($chOn) : ?>
                                        <span class="imp-badge imp-badge-ok"><i class="fas fa-circle-check" aria-hidden="true"></i>Active</span>
                                    <?php else : ?>
                                        <span class="imp-badge imp-badge-opt"><i class="fas fa-box-archive" aria-hidden="true"></i>Archived</span>
                                    <?php endif; ?>
                                </td>
                                <td class="imp-col-actions">
                                    <div class="imp-row-actions">
                                        <button type="button" class="imp-btn imp-btn-secondary" data-act="edit" aria-expanded="false" data-tip="Change the name, link, size or posts a week"><i class="fas fa-pen" aria-hidden="true"></i><span>Edit</span></button>
                                        <?php if ($chConn !== null || ($chOn && $chCanConnect)) : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="connect" aria-expanded="false"><i class="fas fa-plug" aria-hidden="true"></i><span><?= $chConn !== null ? 'Connection' : 'Connect' ?></span></button>
                                        <?php endif; ?>
                                        <?php if ($chOn) : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="archive" data-tip="Hide it from new items; past items keep it"><i class="fas fa-box-archive" aria-hidden="true"></i><span>Archive</span></button>
                                        <?php else : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="unarchive" data-tip="Offer it on new items again"><i class="fas fa-rotate-left" aria-hidden="true"></i><span>Bring back</span></button>
                                        <?php endif; ?>
                                        <?php if (empty($chRow['InUse'])) : ?>
                                            <button type="button" class="imp-btn imp-btn-danger-quiet imp-btn-icon-desk" data-act="remove" aria-expanded="false" data-tip="Never used on an item, so it can go"><i class="fas fa-trash-can" aria-hidden="true"></i><span class="imp-btn-label">Remove</span></button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <form class="imp-inline-form impla-chform" id="impla-chform" novalidate<?= $chChannels === [] ? '' : ' hidden' ?>>
                <h3>Add a channel</h3>
                <?= $chFields('impla-ch-') ?>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-plus" aria-hidden="true"></i><span>Add channel</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                </div>
            </form>
        </section>

        <section class="imp-section" id="impla-series" aria-labelledby="impla-series-title">
            <div class="imp-section-head">
                <h2 id="impla-series-title">Items that repeat <span class="imp-count-pill"><?= count(array_filter($chSeries, static fn (array $r): bool => !empty($r['Active']))) ?></span></h2>
                <p>The Planner adds the next ones by itself, about a month ahead. If you stop one, the items already on the plan stay.</p>
            </div>
            <?php if ($chSeries === []) : ?>
                <p class="impla-empty-line">None yet. To set one up, open an item and choose <strong>More options</strong>, then <strong>Repeat this item</strong>, or from a park day on the calendar.</p>
            <?php else : ?>
                <div class="rp-table-area imp-table-area">
                    <table class="imp-dt impla-dt" id="impla-series-table">
                        <thead>
                            <tr>
                                <th class="imp-col-name">Item</th>
                                <th class="impla-col-rule">Repeats</th>
                                <th class="impla-col-next">Next</th>
                                <th class="impla-col-state">Status</th>
                                <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($chSeries as $chS) :
                            $chSid = (int) $chS['SeriesId'];
                            $chOnS = !empty($chS['Active']);
                            $chLead = (int) ($chS['LeadDays'] ?? 0);
                            $chUntil = $chDay((string) ($chS['UntilDate'] ?? ''));
                            $chNext = array_values(array_filter(array_map(
                                static fn ($d): string => is_string($d) ? $chDay($d) : '',
                                is_array($chS['NextDates'] ?? null) ? $chS['NextDates'] : []
                            )));
                            ?>
                            <tr data-series="<?= $chSid ?>"<?= $chOnS ? '' : ' class="impla-archived"' ?>>
                                <td class="imp-col-name" data-label="Item" data-order="<?= $chH($chS['Title'] ?? '') ?>">
                                    <span class="impla-chname"><i class="fas fa-repeat" aria-hidden="true"></i><?= $chH(preg_replace('/\{(\w+)\}/', '($1)', (string) ($chS['Title'] ?? ''))) ?></span>
                                    <span class="impla-chlink">
                                        <?php if ((int) ($chS['ParkdayId'] ?? 0) > 0) : ?>Park day · <?php endif; ?>
                                        Set up by <?= $chH(($chS['CreatedByPersona'] ?? '') !== '' ? $chS['CreatedByPersona'] : 'someone') ?>
                                    </span>
                                </td>
                                <td class="impla-col-rule" data-label="Repeats">
                                    <?= $chH($chRuleWords($chS)) ?>
                                    <?php if ($chLead > 0) : ?><span class="impla-sub">Planned <?= $chLead ?> <?= $chLead === 1 ? 'day' : 'days' ?> before each one</span><?php endif; ?>
                                    <?php if ($chUntil !== '') : ?><span class="impla-sub">Until <?= $chH($chUntil . ', ' . substr((string) $chS['UntilDate'], 0, 4)) ?></span><?php endif; ?>
                                </td>
                                <td class="impla-col-next" data-label="Next">
                                    <?= $chNext === [] ? '<span class="imp-muted">None</span>' : $chH(implode(' · ', $chNext)) ?>
                                </td>
                                <td class="impla-col-state" data-label="Status">
                                    <?php if ($chOnS) : ?>
                                        <span class="imp-badge imp-badge-ok"><i class="fas fa-repeat" aria-hidden="true"></i>Repeating</span>
                                    <?php else : ?>
                                        <span class="imp-badge imp-badge-opt"><i class="fas fa-circle-stop" aria-hidden="true"></i>Stopped</span>
                                    <?php endif; ?>
                                </td>
                                <td class="imp-col-actions">
                                    <?php if ($chOnS && !empty($chS['CanStop'])) : ?>
                                        <div class="imp-row-actions">
                                            <button type="button" class="imp-btn imp-btn-secondary " data-act="stop" aria-expanded="false" data-tip="No new items are made; the ones already on the plan stay"><i class="fas fa-circle-stop" aria-hidden="true"></i><span class="imp-btn-label">Stop</span></button>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        </div>
        <aside class="imp-rail">
        <section class="imp-section" id="impla-settings" aria-labelledby="impla-settings-title">
            <div class="imp-section-head">
                <h2 id="impla-settings-title">Settings</h2>
                <p>For everyone planning for <?= $chH($chScope['name'] ?? '') ?>.</p>
            </div>
            <form class="imp-card impla-card impla-settings" id="impla-settings-form" novalidate>
                <div class="imp-field">
                    <label class="imp-label" for="impla-posttime">Usual posting time</label>
                    <input type="text" class="imp-input impla-time" id="impla-posttime" value="<?= $chH($chTime) ?>" autocomplete="off" aria-describedby="impla-posttime-hint">
                    <p class="imp-hint" id="impla-posttime-hint">Now <?= $chH($chTimeText) ?>. New items start with this time. Anyone can change it on an item.</p>
                </div>
                <div class="imp-field">
                    <label class="imp-check impla-needsok" for="impla-needsok">
                        <input type="checkbox" id="impla-needsok" value="1" aria-describedby="impla-needsok-hint"<?= $chNeedsOk ? ' checked' : '' ?>>
                        <span>An officer must OK each post before it goes out</span>
                    </label>
                    <p class="imp-hint" id="impla-needsok-hint">When a team member finishes a post, it waits under “Needs your decision” on Marketing home until an officer says OK or sends it back with a note. Officers' own posts don't wait.</p>
                </div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save settings</span></button>
                </div>
            </form>
        </section>

        <section class="imp-section" aria-labelledby="impla-handover-title">
            <div class="imp-section-head">
                <h2 id="impla-handover-title">Give someone's items to someone else</h2>
                <p>When someone steps down or takes a break, move all of their open items to someone else in one step. Posted and done items keep their name.</p>
            </div>
            <form class="imp-card impla-card impla-handover" id="impla-handover" novalidate>
                <div class="impla-fields">
                    <div class="imp-field">
                        <label class="imp-label" for="impla-handover-from">Now assigned to</label>
                        <select class="imp-input" id="impla-handover-from" required>
                            <option value="">Choose a person…</option>
                            <?php foreach ($chPeople as $chP) : ?>
                                <option value="<?= $chP['MundaneId'] ?>"><?= $chH($chP['Persona']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="imp-hint">Their open items in <?= $chH($chScope['name'] ?? '') ?>.</p>
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="impla-handover-to">Give them to</label>
                        <select class="imp-input" id="impla-handover-to" required>
                            <option value="">Choose…</option>
                            <option value="0">No one yet (anyone can take them)</option>
                            <?php foreach ($chPeople as $chP) : ?>
                                <option value="<?= $chP['MundaneId'] ?>"><?= $chH($chP['Persona']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <p class="impla-handover-none" id="impla-handover-none" role="status" aria-live="polite" hidden></p>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-secondary" id="impla-handover-count"><i class="fas fa-list-check" aria-hidden="true"></i><span>Next: check how many</span></button>
                </div>
                <div class="imp-confirm impla-handover-confirm" id="impla-handover-confirm" hidden>
                    <p data-fill="question">Hand over these items?</p>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-primary" data-act="apply"><i class="fas fa-people-arrows" aria-hidden="true"></i><span data-fill="apply">Hand over their items</span></button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                    </div>
                </div>
            </form>
        </section>
        </aside>
        </div>

        <?php /* The inline rows the script fills; never shown as they are. */ ?>
        <template id="impla-chedit-tpl">
            <form class="imp-inline-form imp-child-form impla-chedit" data-form="edit" novalidate>
                <?= $chFields('') ?>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-save">Save channel</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                </div>
            </form>
        </template>
        <template id="impla-chconnect-tpl">
            <form class="imp-inline-form imp-child-form" data-form="connect" novalidate>
                <p class="impla-cw-progress" data-fill="progress"></p>
                <h3 class="impla-cw-title" data-fill="title" tabindex="-1"></h3>
                <div class="impla-cw-body" data-fill="body"></div>
                <div class="imp-field" data-part="link" hidden>
                    <label class="imp-label" data-for="url">Webhook link</label>
                    <input type="url" class="imp-input" data-field="url" maxlength="500" autocomplete="off" spellcheck="false" placeholder="https://">
                    <p class="imp-hint">Anyone with this link can post to the channel, so the ORK stores it encrypted and never shows it again.</p>
                </div>
                <details class="impla-cw-secret" data-part="secret" hidden>
                    <summary>Signing secret (Zapier and Make don't need it)</summary>
                    <p class="imp-hint">Shown only this once. It lets a system of your own check that a post really came from the ORK.</p>
                    <p><code data-fill="secret"></code></p>
                </details>
                <div class="imp-msg imp-msg-ok" role="status" hidden></div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="back" hidden>Back</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="test" hidden>Send a test</button>
                    <button type="submit" class="imp-btn imp-btn-primary" hidden>Next</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="steps" hidden>Show the setup steps</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="change" hidden>Change connection</button>
                    <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="disconnect" hidden>Disconnect</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Close</button>
                </div>
            </form>
        </template>
        <template id="impla-seriesstop-tpl">
            <form class="imp-inline-form imp-child-form" data-form="stop">
                <div class="imp-confirm">
                    <p data-fill="question">Stop this repeat? Items already on the plan stay; no new ones are made.</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-danger">Stop repeating</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Keep it</button>
                    </div>
                </div>
            </form>
        </template>
        <template id="impla-chremove-tpl">
            <form class="imp-inline-form imp-child-form" data-form="remove">
                <div class="imp-confirm">
                    <p data-fill="question">Remove this channel? It was never on an item, so nothing else changes.</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-danger">Remove</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Keep</button>
                    </div>
                </div>
            </form>
        </template>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($chConfig, $chFlags) ?: 'null') ?>;</script>
<script src="<?= $chH($chJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $chH($chJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $chH($chJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $chH($chJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $chH($chJs('imp/imp-plan-connect.js')) ?>"></script>
<script src="<?= $chH($chJs('imp/imp-plan-channels.js')) ?>"></script>
