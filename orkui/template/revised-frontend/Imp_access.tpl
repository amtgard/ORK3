<?php
/**
 * IMP access (Controller_Imp::access, managers): the members of this scope's
 * library, Add member through a scoped player search, and, for managers of a
 * kingdom-level scope ($ShowEnableToggle), the on/off switch.
 *
 * While IMP is off, ImpAjax refuses members/grant/revoke to everyone but ORK
 * admins, so the page then shows only the switch (or, on a park, where to
 * find it).
 *
 * imp-admin.js draws the member DataTable from window.ImpConfig, runs the
 * player search and the switch.
 */
$impTab = 'access';
include __DIR__ . '/Imp_header.tpl';

$impH  = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);

$aName      = (string) $ImpScope['name'];
$aKingdom   = (int) $ImpScope['kingdom_id'];
$aPark      = (int) $ImpScope['park_id'];
$aIsAmtgard = $aKingdom === 0 && $aPark === 0;
$aEnabled   = !empty($Enabled);
$aToggle    = !empty($ShowEnableToggle);
$aMembers   = is_array($Members ?? null) ? array_values($Members) : [];

// "IMP is on/off for {kingdom} and its parks"; Amtgard's switch covers only its own library.
$aWhere = $aIsAmtgard ? 'the Amtgard-wide library' : $aName . ' and its parks';

if ($aIsAmtgard) {
    $aSearchHint = 'Search players in every kingdom.';
} elseif ($aPark > 0) {
    $aSearchHint = 'Players of ' . $aName . ' are listed first, then the rest of the kingdom.';
} else {
    $aSearchHint = 'Search players in ' . $aName . '.';
}

$impConfig = [
    'page'       => 'access',
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'scopeName'  => $aName,
    'kingdomId'  => $aKingdom,
    'parkId'     => $aPark,
    'isAmtgard'  => $aIsAmtgard,
    'enabled'    => $aEnabled,
    'where'      => $aWhere,
    'members'    => $aEnabled ? $aMembers : [],
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">

    <div class="imp-admin">
        <div class="imp-msg imp-msg-error" id="imp-a-error" role="alert" hidden></div>

        <?php if ($aToggle): ?>
            <section class="imp-switch-card<?= $aEnabled ? ' is-on' : '' ?>" id="imp-switch-card" aria-labelledby="imp-switch-title">
                <div class="imp-switch-row">
                    <button type="button" class="imp-switch" id="imp-switch" role="switch"
                            aria-checked="<?= $aEnabled ? 'true' : 'false' ?>" aria-labelledby="imp-switch-title"
                            aria-describedby="imp-switch-desc" aria-controls="imp-switch-confirm">
                        <span class="imp-switch-track" aria-hidden="true"><span class="imp-switch-thumb"></span></span>
                    </button>
                    <div class="imp-switch-text">
                        <h2 id="imp-switch-title">IMP is <?= $aEnabled ? 'on' : 'off' ?> for <?= $impH($aWhere) ?></h2>
                        <p id="imp-switch-desc">
                            <?php if ($aEnabled): ?>
                                Officers and members can open the photo library, upload photos and make posts.
                            <?php else: ?>
                                Turn it on to manage members and use the library.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="imp-confirm<?= $aEnabled ? '' : ' imp-confirm-info' ?>" id="imp-switch-confirm" hidden>
                    <?php if ($aEnabled): ?>
                        <p>Turn IMP off for <?= $impH($aWhere) ?>? Nobody there can open the library until it is turned back on. Photos and members are kept, and you can turn it back on here.</p>
                        <div class="imp-form-actions">
                            <button type="button" class="imp-btn imp-btn-danger" data-act="switch-go">Turn IMP off</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="switch-cancel">Keep it on</button>
                        </div>
                    <?php else: ?>
                        <p>Turn IMP on for <?= $impH($aWhere) ?>? Its officers can then open the library, upload photos, approve shares and add members<?= $aIsAmtgard ? '' : ', and so can the officers of each park' ?>.</p>
                        <div class="imp-form-actions">
                            <button type="button" class="imp-btn imp-btn-primary" data-act="switch-go">Turn IMP on</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="switch-cancel">Not now</button>
                        </div>
                    <?php endif; ?>
                    <div class="imp-msg imp-msg-error" data-role="switch-error" role="alert" hidden></div>
                </div>
            </section>
        <?php elseif (!$aEnabled): ?>
            <section class="imp-switch-card">
                <div class="imp-switch-text">
                    <h2>IMP is off for <?= $impH($aName) ?></h2>
                    <p>
                        A park follows its kingdom. Turn IMP on from the kingdom’s Access page to manage members and use the library.
                        <a class="imp-link" href="<?= $impH(UIR . 'Imp/access/k' . $aKingdom) ?>">Open the kingdom’s Access page</a>
                    </p>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($aEnabled): ?>
            <section class="imp-section" aria-labelledby="imp-members-title">
                <div class="imp-section-head">
                    <h2 id="imp-members-title">Members <span class="imp-count-pill" id="imp-members-n"><?= count($aMembers) ?></span></h2>
                    <p>Members can use the photo library for <?= $impH($aName) ?>, upload photos and make posts. Officers of <?= $impH($aName) ?> have access without being added.</p>
                </div>
                <div class="imp-msg imp-msg-ok imp-section-msg" id="imp-a-status" role="status" hidden></div>

                <form class="imp-add-member" id="imp-add-form" autocomplete="off">
                    <label class="imp-label" for="imp-add-q">Add a member</label>
                    <div class="imp-add-row">
                        <div class="imp-add-search">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <input type="text" class="imp-input" id="imp-add-q" placeholder="Type a persona or name"
                                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="imp-add-results"
                                   aria-describedby="imp-add-hint" autocapitalize="none" spellcheck="false">
                        </div>
                        <button type="submit" class="imp-btn imp-btn-primary" id="imp-add-btn" disabled>
                            <i class="fas fa-user-plus" aria-hidden="true"></i>Add member
                        </button>
                    </div>
                    <p class="imp-hint" id="imp-add-hint"><?= $impH($aSearchHint) ?> Pick a name from the list.</p>
                    <div class="imp-msg imp-msg-error" id="imp-add-error" role="alert" hidden></div>
                </form>

                <div class="rp-table-area imp-table-area">
                    <table class="imp-dt" id="imp-members" style="width:100%">
                        <thead>
                            <tr>
                                <th class="imp-col-member">Member</th>
                                <th class="imp-col-by">Added by</th>
                                <th class="imp-col-when">Added</th>
                                <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<?php if ($aEnabled): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-admin.js') ?>"></script>
