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
 *   #impla-chform     Add a channel: name, platform, link or handle, default
 *                     image size, posts a week.
 *   the footer line   "The ORK never posts for you and never needs your
 *                     account password." No password or token field exists.
 *   #impla-settings   the scope's default post time (Flatpickr, altInput).
 *
 * Data: the shell data of ImpPage::impGate() and $Channels (ImpPlanChannel::
 * listing with archived rows), $Settings {DefaultPostTime, NeedsOk,
 * OnboardingDismissed} | null, $Platforms (ImpPlanChannel::PLATFORMS),
 * $SizeKeys, $People.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, planner: {page:
 * 'channels', channels, settings, platforms, sizeKeys, starters}};
 * script-safe (JSON_HEX_TAG, invalid UTF-8 substituted).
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
    $out .= '<div class="imp-field impla-f-platform">' . $label('platform', 'Platform')
        . '<select class="imp-input" data-field="platform"' . $id('platform') . ' required><option value="">Choose…</option>';
    foreach ($chPlatforms as $key => $meta) {
        $out .= '<option value="' . $chH($key) . '">' . $chH($meta['label'] ?? $key) . '</option>';
    }
    $out .= '</select></div>';
    $out .= '<div class="imp-field impla-f-link">' . $label('link', 'Link or handle', '(optional)')
        . '<input type="text" class="imp-input" data-field="link"' . $id('link') . ' maxlength="255" autocomplete="off" inputmode="url" placeholder="https://… or @handle">'
        . '<p class="imp-hint">The post-now kit opens it for you.</p></div>';
    $out .= '<div class="imp-field impla-f-size">' . $label('size', 'Image size')
        . '<select class="imp-input" data-field="size"' . $id('size') . '><option value="">None</option>';
    foreach ($chSizes as $key) {
        $out .= '<option value="' . $chH($key) . '" data-size>' . $chH($chSizeWords($key)) . '</option>';
    }
    $out .= '</select></div>';
    $out .= '<div class="imp-field impla-f-cadence">' . $label('cadence', 'Posts a week', '(optional)')
        . '<input type="number" class="imp-input" data-field="cadence"' . $id('cadence') . ' min="0" max="21" step="1" inputmode="numeric" placeholder="0">'
        . '<p class="imp-hint">A quiet week shows a hint on the calendar.</p></div>';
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

        <section class="imp-section" aria-labelledby="impla-ch-title">
            <div class="imp-section-head">
                <h2 id="impla-ch-title">Channels <span class="imp-count-pill"><?= $chActive ?></span></h2>
                <p>The accounts <?= $chH($chScope['name'] ?? '') ?> posts to: a Facebook page and a Facebook group are two channels. Posts are planned per channel, and the post-now kit opens each one for you.</p>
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
                                <th class="impla-col-platform">Platform</th>
                                <th class="impla-col-size">Image size</th>
                                <th class="impla-col-cadence">Posts a week</th>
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
                                <td class="impla-col-platform" data-label="Platform"><?= $chH($chRow['PlatformLabel'] ?? $chPlatformLabel($chPlatform)) ?></td>
                                <td class="impla-col-size" data-label="Image size"><span data-size-cell="<?= $chH($chSize) ?>"><?= $chH($chSizeWords($chSize)) ?></span></td>
                                <td class="impla-col-cadence" data-label="Posts a week" data-order="<?= $chCad ?>"><?= $chCad > 0 ? $chCad : '<span class="imp-muted">Any</span>' ?></td>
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
                                        <?php if ($chOn) : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="archive" data-tip="Hide it from new items; past items keep it"><i class="fas fa-box-archive" aria-hidden="true"></i><span>Archive</span></button>
                                        <?php else : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="unarchive" data-tip="Offer it on new items again"><i class="fas fa-rotate-left" aria-hidden="true"></i><span>Bring back</span></button>
                                        <?php endif; ?>
                                        <?php if (empty($chRow['InUse'])) : ?>
                                            <button type="button" class="imp-btn imp-btn-danger-quiet" data-act="remove" aria-expanded="false" data-tip="Never used on an item, so it can go"><i class="fas fa-trash-can" aria-hidden="true"></i><span>Remove</span></button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <form class="imp-inline-form impla-chform" id="impla-chform" novalidate>
                <h3>Add a channel</h3>
                <?= $chFields('impla-ch-') ?>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-plus" aria-hidden="true"></i><span>Add channel</span></button>
                </div>
            </form>

            <p class="impla-never"><i class="fas fa-lock" aria-hidden="true"></i><span>The ORK never posts for you and never needs your account password.</span></p>
        </section>

        <section class="imp-section" id="impla-settings" aria-labelledby="impla-settings-title">
            <div class="imp-section-head">
                <h2 id="impla-settings-title">Settings</h2>
                <p>For everyone planning for <?= $chH($chScope['name'] ?? '') ?>.</p>
            </div>
            <form class="imp-card impla-card impla-settings" id="impla-settings-form" novalidate>
                <div class="imp-field">
                    <label class="imp-label" for="impla-posttime">Default post time</label>
                    <input type="text" class="imp-input impla-time" id="impla-posttime" value="<?= $chH($chTime) ?>" autocomplete="off" aria-describedby="impla-posttime-hint">
                    <p class="imp-hint" id="impla-posttime-hint">Now <?= $chH($chTimeText) ?>. New items and suggested promotion posts start at this time; anyone can change an item's time.</p>
                </div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save settings</span></button>
                </div>
            </form>
        </section>

        <?php /* The inline rows the script fills; never shown as they are. */ ?>
        <template id="impla-chedit-tpl">
            <form class="imp-inline-form imp-child-form impla-chedit" data-form="edit" novalidate>
                <?= $chFields('') ?>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary">Save channel</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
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
<script src="<?= $chH($chJs('imp/imp-plan-channels.js')) ?>"></script>
