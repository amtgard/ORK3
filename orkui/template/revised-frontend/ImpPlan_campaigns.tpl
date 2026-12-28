<?php
/**
 * Planner campaigns (Controller_ImpPlan::campaigns, page 'campaigns'; spec
 * PL-M9; planner-design §8.1).
 *
 * A campaign is one push (a goal, a date range, a color and the items that
 * serve it). This page lists the scope's campaigns as a DataTable (cards
 * under 600px; running first, then upcoming, then ended, as the lib orders
 * them): Campaign (its color as a small band and a link to its page), Dates,
 * Goal, Owner, Items ("12 planned · 7 posted · 1 skipped"), State (Running,
 * Upcoming or Ended, plus "How did it go?" when the retro is due).
 *
 * New campaign opens the inline form #impla-new-form: name, goal, start and
 * end (Flatpickr, altInput), color (the brand's palette first, filled by
 * imp-plan-campaign.js), owner. Saving opens the new campaign's page.
 *
 * Data: the shell data of ImpPage::impGate() and $Campaigns
 * (ImpPlanCampaign::listing), $People [{MundaneId, Persona, Role}], $IsManager.
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, planner: {page:
 * 'campaigns', campaigns, people: [{MundaneId, Persona}], isManager}};
 * script-safe (JSON_HEX_TAG, invalid UTF-8 substituted). The brand reaches
 * the swatches only as window.ImpBrand (R10).
 */
include __DIR__ . '/Imp_header.tpl';

$caH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$caJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$caCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$caFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$caScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$caToken = (string) ($caScope['token'] ?? 'a');
$caRows = is_array($Campaigns ?? null) ? array_values(array_filter($Campaigns, 'is_array')) : [];
$caPeople = [];
foreach (is_array($People ?? null) ? $People : [] as $caP) {
    if (is_array($caP) && (int) ($caP['MundaneId'] ?? 0) > 0) {
        $caPeople[] = ['MundaneId' => (int) $caP['MundaneId'], 'Persona' => (string) ($caP['Persona'] ?? '')];
    }
}
$caHex = static fn ($c): string => is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : '#14285a';

/** 'Apr 1 – Apr 30, 2027' ('Dec 20, 2026 – Jan 5, 2027' across a year; one date for one day). */
$caRange = static function ($a, $b): string {
    $ta = is_string($a) ? strtotime($a) : false;
    $tb = is_string($b) ? strtotime($b) : false;
    if ($ta === false || $tb === false) {
        return '';
    }
    if (date('Y-m-d', $ta) === date('Y-m-d', $tb)) {
        return date('M j, Y', $ta);
    }
    return date('Y', $ta) === date('Y', $tb)
        ? date('M j', $ta) . ' – ' . date('M j, Y', $tb)
        : date('M j, Y', $ta) . ' – ' . date('M j, Y', $tb);
};
$caCounts = static function ($c): string {
    $c = is_array($c) ? $c : [];
    return (int) ($c['Planned'] ?? 0) . ' planned · ' . (int) ($c['Posted'] ?? 0) . ' posted · ' . (int) ($c['Skipped'] ?? 0) . ' skipped';
};
$caStates = [
    'running' => ['Running', 'imp-badge-ok', 'fa-play'],
    'upcoming' => ['Upcoming', 'imp-badge-wait', 'fa-hourglass-start'],
    'ended' => ['Ended', 'imp-badge-opt', 'fa-flag-checkered'],
];

$caConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $caToken,
    'scopeName' => (string) ($caScope['name'] ?? ''),
    'role' => (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member',
    'planner' => [
        'page' => 'campaigns',
        'campaigns' => $caRows,
        'people' => $caPeople,
        'isManager' => !empty($IsManager),
    ],
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="<?= $caH($caCss('revised-frontend/style/imp-plan.css')) ?>">
<link rel="stylesheet" href="<?= $caH($caCss('revised-frontend/style/imp-plan-admin.css')) ?>">

    <div class="impla" id="impla-campaigns-root">
        <div class="imp-msg imp-msg-ok" id="impla-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="impla-error" role="alert" hidden></div>

        <section class="imp-section" aria-labelledby="impla-ca-title">
            <div class="imp-section-head impla-head-row">
                <div>
                    <h2 id="impla-ca-title">Campaigns <span class="imp-count-pill"><?= count($caRows) ?></span></h2>
                    <p>A campaign groups the posts, flyers and other work that share one goal, like “Bring 15 new players to park days in April”. It shows everything planned for that goal in one place, and any weeks you've left empty.</p>
                </div>
                <button type="button" class="imp-btn imp-btn-primary" id="impla-new" data-act="new-campaign" aria-expanded="false" aria-controls="impla-new-form"><i class="fas fa-plus" aria-hidden="true"></i><span>New campaign</span></button>
            </div>

            <form class="imp-inline-form impla-new-form" id="impla-new-form" novalidate hidden>
                <h3>New campaign</h3>
                <div class="impla-fields">
                    <div class="imp-field impla-f-wide">
                        <label class="imp-label" for="impla-new-name">Name</label>
                        <input type="text" class="imp-input" id="impla-new-name" maxlength="120" autocomplete="off" required placeholder="Spring recruitment">
                    </div>
                    <div class="imp-field impla-f-wide">
                        <label class="imp-label" for="impla-new-goal">Goal <span class="imp-label-opt">(one sentence)</span></label>
                        <input type="text" class="imp-input" id="impla-new-goal" maxlength="200" autocomplete="off" placeholder="Bring 15 new players to park days in April">
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="impla-new-start">Starts</label>
                        <input type="text" class="imp-input" id="impla-new-start" autocomplete="off" required>
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="impla-new-end">Ends</label>
                        <input type="text" class="imp-input" id="impla-new-end" autocomplete="off" required>
                    </div>
                    <div class="imp-field impla-f-wide">
                        <span class="imp-label" id="impla-new-color-label">Color</span>
                        <div class="impla-swatches">
                            <input type="hidden" id="impla-new-color" data-field="color" value="#14285a">
                            <div class="impla-swatch-list" role="radiogroup" aria-labelledby="impla-new-color-label"></div>
                            <label class="impla-swatch-custom"><span>Any color</span><input type="color" class="imp-color" data-field="custom-color" value="#14285a"></label>
                        </div>
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="impla-new-owner">Led by</label>
                        <select class="imp-input" id="impla-new-owner">
                            <option value="0">No one yet</option>
                            <?php foreach ($caPeople as $caP) : ?>
                                <option value="<?= (int) $caP['MundaneId'] ?>"><?= $caH($caP['Persona']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                <div class="imp-form-actions">
                    <button type="submit" class="imp-btn imp-btn-primary"><i class="fas fa-bullhorn" aria-hidden="true"></i><span>Create campaign</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                </div>
            </form>

            <?php if ($caRows === []) : ?>
                <div class="imp-empty impla-empty">
                    <i class="fas fa-bullhorn" aria-hidden="true"></i>
                    <p>No campaigns yet. Start one to bring in new players or for a big event, then add posts and flyers to it.</p>
                    <button type="button" class="imp-btn imp-btn-primary" data-act="new-campaign" aria-expanded="false" aria-controls="impla-new-form"><i class="fas fa-plus" aria-hidden="true"></i><span>New campaign</span></button>
                </div>
            <?php else : ?>
                <div class="rp-table-area imp-table-area">
                    <table class="imp-dt impla-dt" id="impla-campaigns">
                        <thead>
                            <tr>
                                <th class="imp-col-name">Campaign</th>
                                <th class="impla-col-dates">Dates</th>
                                <th class="impla-col-goal">Goal</th>
                                <th class="impla-col-owner">Led by</th>
                                <th class="impla-col-counts">Items</th>
                                <th class="impla-col-state">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($caRows as $caRow) :
                            $caId = (int) ($caRow['CampaignId'] ?? 0);
                            $caState = $caStates[(string) ($caRow['State'] ?? '')] ?? $caStates['upcoming'];
                            $caOwner = (string) ($caRow['OwnerPersona'] ?? '');
                            ?>
                            <tr data-id="<?= $caId ?>">
                                <td class="imp-col-name" data-label="Campaign" data-order="<?= $caH($caRow['Name'] ?? '') ?>">
                                    <a class="impla-cname" href="<?= $caH(UIR . 'ImpPlan/campaign/' . $caToken . '&id=' . $caId) ?>" data-imp-guard>
                                        <span class="impla-band-dot" style="background-color: <?= $caHex($caRow['Color'] ?? '') ?>" aria-hidden="true"></span><?= $caH($caRow['Name'] ?? '') ?>
                                    </a>
                                </td>
                                <td class="impla-col-dates" data-label="Dates" data-order="<?= $caH($caRow['StartDate'] ?? '') ?>"><?= $caH($caRange($caRow['StartDate'] ?? '', $caRow['EndDate'] ?? '')) ?></td>
                                <td class="impla-col-goal" data-label="Goal"><?= $caH($caRow['Goal'] ?? '') ?></td>
                                <td class="impla-col-owner" data-label="Led by"><?= $caOwner !== '' ? $caH($caOwner) : '<span class="imp-muted">No one yet</span>' ?></td>
                                <td class="impla-col-counts" data-label="Items"><?= $caH($caCounts($caRow['Counts'] ?? [])) ?></td>
                                <td class="impla-col-state" data-label="Status">
                                    <span class="imp-badge <?= $caState[1] ?>"><i class="fas <?= $caState[2] ?>" aria-hidden="true"></i><?= $caState[0] ?></span>
                                    <?php if (!empty($caRow['RetroDue'])) : ?>
                                        <span class="imp-badge imp-badge-req"><i class="fas fa-comment-dots" aria-hidden="true"></i>How did it go?</span>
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
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($caConfig, $caFlags) ?: 'null') ?>;</script>
<script src="<?= $caH($caJs('revised.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $caH($caJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $caH($caJs('imp/imp-api.js')) ?>"></script>
<?php if (!is_array($ImpBrand ?? null)) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $caH($caJs('imp/imp-brand-core.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $caH($caJs('imp/imp-plan-core.js')) ?>"></script>
<script src="<?= $caH($caJs('imp/imp-plan-campaign.js')) ?>"></script>
