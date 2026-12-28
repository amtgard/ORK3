<?php
/**
 * Marketing team (Controller_Imp::access, managers): the members of this
 * scope, Add member through a scoped player search, and, for managers of a
 * kingdom-level scope ($ShowEnableToggle), the on/off switch.
 *
 * While Marketing is off, ImpAjax refuses members/grant/revoke to everyone but
 * ORK admins, so the page then shows only the switch (or, on a park, where to
 * find it).
 *
 * $TeamReview (ImpSuite::teamReview payload, or null): when Due, or when the
 * page was opened with &review=1, a banner above the members asks the officer
 * to confirm the list (#imp-team-reviewed -> ImpAjax/teamreviewed); the stale
 * members (added by someone who no longer manages this scope) are
 * ImpConfig.staleIds and carry a badge. $ParkMove (null, or an array when a
 * park's move to another kingdom could not be finished) shows one notice.
 *
 * imp-admin.js draws the member DataTable from window.ImpConfig, runs the
 * player search, the switch and the review banner.
 */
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
$aOfficer   = !empty($ImpIsOfficer);
$aMembers   = is_array($Members ?? null) ? array_values($Members) : [];
$aReview    = is_array($TeamReview ?? null) ? $TeamReview : null;
$aStale     = $aReview !== null && is_array($aReview['Stale'] ?? null) ? $aReview['Stale'] : [];
$aStaleIds  = array_values(array_filter(array_map(static fn ($r): int => (int) ($r['mundane_id'] ?? 0), $aStale)));
$aShowReview = $aEnabled && $aReview !== null && (!empty($aReview['Due']) || !empty($_GET['review']));
if (($aReview['Reason'] ?? '') === 'officers_changed' && $aStaleIds !== []) {
    $aN = count($aStaleIds);
    $aReviewWhy = $aN === 1
        ? '1 member was added by someone who no longer runs Marketing here.'
        : $aN . ' members were added by people who no longer run Marketing here.';
} elseif (($aReview['Reason'] ?? '') === 'six_months') {
    $aReviewWhy = 'It has been six months since anyone checked this list.';
} else {
    $aReviewWhy = 'Check that everyone on this list still needs Marketing access.';
}

// "Marketing tools are on/off for {kingdom} and its parks"; Amtgard's switch covers only Amtgard's own scope.
$aWhere = $aIsAmtgard ? 'Amtgard' : $aName . ' and its parks';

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
    'staleIds'   => $aEnabled ? $aStaleIds : [],
    'review'     => $aShowReview,
    'isOfficer'  => $aOfficer,
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">

    <div class="imp-admin">
        <div class="imp-msg imp-msg-error" id="imp-a-error" role="alert" hidden></div>
        <?php if (is_string($UnfixedBase ?? null)): ?>
            <div class="imp-msg imp-msg-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>This server has no fixed public address, so QR codes and shared links use whatever address the officer has open, now <strong><?= $impH($UnfixedBase) ?></strong>. Set <code>IMP_PUBLIC_URL</code> in config.php before anyone prints.</span></div>
        <?php endif; ?>

        <?php if ($aToggle): ?>
            <section class="imp-switch-card<?= $aEnabled ? ' is-on' : '' ?>" id="imp-switch-card" aria-labelledby="imp-switch-title">
                <div class="imp-switch-row">
                    <button type="button" class="imp-switch" id="imp-switch" role="switch"
                            aria-checked="<?= $aEnabled ? 'true' : 'false' ?>" aria-labelledby="imp-switch-title"
                            aria-describedby="imp-switch-desc" aria-controls="imp-switch-confirm">
                        <span class="imp-switch-track" aria-hidden="true"><span class="imp-switch-thumb"></span></span>
                    </button>
                    <div class="imp-switch-text">
                        <h2 id="imp-switch-title">Marketing tools are <?= $aEnabled ? 'on' : 'off' ?> for <?= $impH($aWhere) ?></h2>
                        <p id="imp-switch-desc">
                            <?php if ($aEnabled): ?>
                                Officers and members can use every Marketing tool<?= $aIsAmtgard ? '. Kingdoms have their own switch' : '' ?>.
                            <?php else: ?>
                                Turn them on to manage members and use the Marketing tools.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="imp-confirm<?= $aEnabled ? '' : ' imp-confirm-info' ?>" id="imp-switch-confirm" hidden>
                    <?php if ($aEnabled): ?>
                        <p>Turn Marketing tools off for <?= $impH($aWhere) ?>? Nobody there can open them until they are turned back on. Photos, plans, files and members are kept, and you can turn them back on here.</p>
                        <div class="imp-form-actions">
                            <button type="button" class="imp-btn imp-btn-danger" data-act="switch-go">Turn Marketing tools off</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="switch-cancel">Keep it on</button>
                        </div>
                    <?php else: ?>
                        <p>Turn Marketing tools on for <?= $impH($aWhere) ?>? Its officers can then use every Marketing tool, approve shares and add members<?= $aIsAmtgard ? '' : ', and so can the officers of each park' ?>.</p>
                        <div class="imp-form-actions">
                            <button type="button" class="imp-btn imp-btn-primary" data-act="switch-go">Turn Marketing tools on</button>
                            <button type="button" class="imp-btn imp-btn-secondary" data-act="switch-cancel">Not now</button>
                        </div>
                    <?php endif; ?>
                    <div class="imp-msg imp-msg-error" data-role="switch-error" role="alert" hidden></div>
                </div>
            </section>
        <?php elseif (!$aEnabled): ?>
            <section class="imp-switch-card">
                <div class="imp-switch-text">
                    <h2>Marketing tools are off for <?= $impH($aName) ?></h2>
                    <p>
                        A park follows its kingdom. Turn Marketing tools on from the kingdom’s Team page to manage members and use them.
                        <a class="imp-link" href="<?= $impH(UIR . 'Imp/access/k' . $aKingdom) ?>">Open the kingdom’s Team page</a>
                    </p>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$aEnabled && !empty($ImpIsAdmin)): ?>
            <p class="imp-note"><i class="fas fa-circle-info" aria-hidden="true"></i><span>As an ORK administrator you can still look after the photos here. <a class="imp-link" href="<?= $impH(UIR . 'Imp/index/' . $ImpScope['token']) ?>">Open the photo library</a></span></p>
        <?php endif; ?>

        <?php if (($Leftovers ?? '') !== ''): // ORK admins, Marketing off ?>
            <section class="imp-switch-card" id="imp-leftovers" aria-labelledby="imp-leftovers-title">
                <div class="imp-switch-text">
                    <h2 id="imp-leftovers-title">Work left behind: <?= $impH($Leftovers) ?></h2>
                    <p><?= $impH($aName) ?> can’t be merged into another park while it still has these. If its officers want to keep them, turn Marketing on for the kingdom first.</p>
                </div>
                <div class="imp-form-actions">
                    <button type="button" class="imp-btn imp-btn-danger-quiet" id="imp-leftovers-open" aria-expanded="false" aria-controls="imp-leftovers-confirm">Delete them</button>
                </div>
                <div class="imp-confirm" id="imp-leftovers-confirm" hidden>
                    <p>Delete <?= $impH($Leftovers) ?> from <?= $impH($aName) ?>? This can’t be undone. Photos are not deleted.</p>
                    <div class="imp-form-actions">
                        <button type="button" class="imp-btn imp-btn-danger" id="imp-leftovers-go">Delete for good</button>
                        <button type="button" class="imp-btn imp-btn-secondary" id="imp-leftovers-cancel">Keep them</button>
                    </div>
                    <div class="imp-msg imp-msg-error" id="imp-leftovers-error" role="alert" hidden></div>
                </div>
            </section>
        <?php endif; ?>

        <?php if (is_array($ParkMove ?? null)): ?>
            <div class="imp-msg imp-msg-error" id="imp-park-move" role="status">
                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <span>This park's Marketing data is still filed under its old kingdom. Reload this page to try again. If this stays, tell an ORK administrator.</span>
            </div>
        <?php endif; ?>

        <?php if ($aShowReview): ?>
            <section class="imp-switch-card imp-team-review" id="imp-team-review" aria-labelledby="imp-team-review-title">
                <div class="imp-switch-text">
                    <h2 id="imp-team-review-title">Review who has Marketing access</h2>
                    <p><?= $impH($aReviewWhy) ?></p>
                </div>
                <div class="imp-form-actions">
                    <button type="button" class="imp-btn imp-btn-primary" id="imp-team-reviewed">Access looks right</button>
                </div>
                <div class="imp-msg imp-msg-error" id="imp-team-review-error" role="alert" hidden></div>
            </section>
        <?php endif; ?>

        <?php if ($aEnabled): ?>
            <section class="imp-section" aria-labelledby="imp-members-title">
                <div class="imp-section-head">
                    <h2 id="imp-members-title">Team members <span class="imp-count-pill" id="imp-members-n"><?= count($aMembers) ?></span></h2>
                    <p>Team members can use every Marketing tool for <?= $impH($aName) ?>. <?= $aIsAmtgard ? 'ORK administrators' : 'Officers' ?> have access already, so you don’t need to add them.</p>
                </div>
                <p class="imp-hint imp-lead-hint">A <strong>Marketing lead</strong> runs Marketing here without holding an office: they approve photos and posts, publish to the public, set the brand and add members. It gives them nothing else in the ORK<?= $aPark > 0 ? '' : ($aIsAmtgard ? ', and nothing in the kingdoms' : ', and nothing in its parks') ?>.<?= $aOfficer ? '' : ($aIsAmtgard ? ' Only an ORK administrator can choose leads.' : ' Only an officer can choose leads.') ?></p>
                <div class="imp-msg imp-msg-ok imp-section-msg" id="imp-a-status" role="status" hidden></div>

                <form class="imp-add-member" id="imp-add-form" autocomplete="off">
                    <label class="imp-label" for="imp-add-q">Add someone to the team</label>
                    <div class="imp-add-row">
                        <div class="imp-add-search">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <input type="text" class="imp-input" id="imp-add-q" placeholder="Type a persona or name"
                                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="imp-add-results"
                                   aria-describedby="imp-add-hint" autocapitalize="none" spellcheck="false">
                        </div>
                        <?php if ($aOfficer): ?>
                            <label class="rp-sr-only" for="imp-add-role">Their role</label>
                            <select class="imp-input imp-add-role" id="imp-add-role">
                                <option value="member" selected>Member</option>
                                <option value="lead">Marketing lead</option>
                            </select>
                        <?php endif; ?>
                        <button type="submit" class="imp-btn imp-btn-primary" id="imp-add-btn" disabled>
                            <i class="fas fa-user-plus" aria-hidden="true"></i>Add to team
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
                                <th class="imp-col-role">Role</th>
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

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<?php if ($aEnabled): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-admin.js') ?>"></script>
