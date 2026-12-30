<?php
$courtList      = $CourtList      ?? [];
$upcomingEvents = $UpcomingEvents ?? [];
$unrecordedCourts = $UnrecordedCourts ?? [];
$kingdom_id     = $KingdomId      ?? 0;
$park_id        = $ParkId         ?? 0;
$context        = $Context        ?? 'kingdom';
$locationName   = $LocationName   ?? '';
$canManage      = $CanManage      ?? false;
$error          = $Error          ?? '';

$statusLabel = ['draft' => 'Draft', 'published' => 'Published', 'complete' => 'Complete'];
$statusColor = ['draft' => '#718096', 'published' => '#2b6cb0', 'complete' => '#276749'];
$statusBg    = ['draft' => '#edf2f7', 'published' => '#ebf8ff', 'complete' => '#f0fff4'];

$backUrl = $context === 'park'
    ? UIR . 'Park/profile/' . $park_id
    : UIR . 'Kingdom/profile/' . $kingdom_id;
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/court-planner.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/court-planner.css') ?>">
<style>
/* Court Planner LIST — only the rules this surface actually adds.
   The cp-* shell (page, buttons, badges, overlay/modal, fields, errors,
   tooltips, the coarse-pointer and dark blocks) comes from the linked
   court-planner.css, exactly as Court_detail.tpl and Court_record.tpl get it.
   Before this pass the list carried its own ~120-line fork of that chrome,
   which had already drifted (button padding, modal max-width, tooltip
   z-index/anchor) and whose color-only dark heading rules let orkui.css's
   global html[data-theme="dark"] h1..h6 pill box back in. */

/* The list is a standalone centred page — the shared .cp-page is the
   full-bleed hero shell used by the other two surfaces, so width/centring
   and the non-hero (dark-on-light) back link are this page's own. */
.cp-list-page { max-width: 900px; margin: 24px auto; }
.cp-list-page .cp-back { color: var(--ork-text-secondary); margin-bottom: 14px; }
.cp-list-page .cp-back:hover { color: var(--ork-text); }

.cp-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px; }
.cp-header h1 { font-size: var(--ork-font-size-4xl); font-weight: 700; color: var(--ork-text); margin: 0; background: none; border: none; padding: 0; text-shadow: none; border-radius: 0; }
.cp-h1-icon { color: var(--ork-text-secondary); margin-right: 8px; }

.cp-court-card { background: var(--ork-card-bg); border: 1px solid var(--ork-divider); border-radius: var(--ork-radius-lg); padding: 16px 20px; margin-bottom: 12px; display: flex; align-items: center; gap: 16px; transition: box-shadow .15s; }
.cp-court-card:hover { box-shadow: var(--ork-shadow-card-hover); }
.cp-court-date { font-size: var(--ork-font-size-base); color: var(--ork-text-muted); white-space: nowrap; min-width: 90px; }
.cp-court-info { flex: 1; }
.cp-court-name { font-weight: 700; font-size: var(--ork-font-size-lg); color: var(--ork-text); }
.cp-court-meta { font-size: var(--ork-font-size-sm); color: var(--ork-text-muted); margin-top: 2px; }
.cp-court-badges { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.cp-badge-count { background: var(--ork-bg-tertiary); color: var(--ork-text-secondary); padding: 3px 9px; border-radius: var(--ork-radius-2xl); font-size: var(--ork-font-size-xs); }
.cp-btn-link { background: none; border: 1px solid var(--ork-border-dark); color: var(--ork-text-secondary); padding: 5px 12px; border-radius: var(--ork-radius-md); font-size: var(--ork-font-size-sm); cursor: pointer; text-decoration: none; display: inline-block; }
.cp-btn-link:hover { background: var(--ork-bg-secondary); color: var(--ork-text); }
.cp-empty { text-align: center; padding: 48px 24px; color: var(--ork-text-muted); font-size: var(--ork-font-size-lg); border: 1px dashed var(--ork-divider); border-radius: var(--ork-radius-lg); }
.cp-unrecorded-banner { display:flex; gap:10px; align-items:flex-start; background:#fffaf0; border:1px solid #dd6b20; border-radius:var(--ork-radius-md); padding:10px 14px; margin-bottom:14px; color:#7b341e; font-size:var(--ork-font-size-md); }
.cp-unrecorded-banner i { margin-top:2px; color:#dd6b20; }
.cp-unrec-line + .cp-unrec-line { margin-top:4px; }
.cp-unrec-line a { color: inherit; font-weight: 700; text-decoration: underline; }

/* Item 47 follow-up: the shared .cp-badge is 4px 11px / 12px, which renders 25px tall
   against the 21px .cp-badge-mode / -staged / -count sitting beside it, so the badge row
   lost its alignment when the local rule was deleted. Re-scope the list's original
   3px 9px / 11px to the card badge row only (the shared rule stands everywhere else). */
.cp-court-badges .cp-badge { padding: 3px 9px; font-size: var(--ork-font-size-xs); }
/* And the shared .cp-error-box carries no margin, so the banner butted the header. */
.cp-error-box { margin-bottom: 16px; }

/* Mode + staged badges (list-only; .cp-badge itself is shared) */
.cp-badge-mode { display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: var(--ork-radius-2xl); font-size: var(--ork-font-size-xs); font-weight: 700; background: #ebf8ff; color: #2b6cb0; }
.cp-badge-mode-plan { background: #faf089; color: #744210; }
.cp-badge-staged { display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: var(--ork-radius-2xl); font-size: var(--ork-font-size-xs); font-weight: 700; background: #fefcbf; color: #975a16; box-shadow: inset 0 0 0 1px rgba(151,90,22,.25); }

/* The badge row sits hard against the card's right edge, so its tooltips
   right-anchor (the shared block left-anchors by default and lists the other
   right-anchored surfaces the same way). */
.cp-court-badges [data-tip]:hover::after { left: auto; right: 0; }

/* Mode selector (create-court modal) */
.cp-mode-opts { display: flex; gap: 10px; }
.cp-mode-opt { flex: 1; border: 1px solid var(--ork-border-dark); border-radius: var(--ork-radius-md); padding: 10px 12px; cursor: pointer; display: block; transition: border-color .12s, background .12s, box-shadow .12s; }
.cp-mode-opt input { position: absolute; opacity: 0; pointer-events: none; }
.cp-mode-title { font-size: var(--ork-font-size-base); font-weight: 700; color: var(--ork-text); display: flex; align-items: center; gap: 6px; text-transform: none; letter-spacing: 0; }
.cp-mode-desc { font-size: var(--ork-font-size-xs); color: var(--ork-text-muted); margin-top: 3px; line-height: 1.35; text-transform: none; letter-spacing: 0; font-weight: 400; }
.cp-mode-opt.cp-mode-sel { border-color: var(--ork-blue-primary); background: var(--ork-alert-info-bg); box-shadow: 0 0 0 1px var(--ork-blue-primary); }

/* ----- Dark mode (list-only rules; the shared chrome brings its own) ----- */
/* orkui.css's html[data-theme="dark"] h1..h6 (b=1,c=2) outranks a plain class
   reset (b=1,c=0) and repaints the grey #374151 pill box, so this dark-scoped
   duplicate carries the extra class component (b=2) AND repeats every box
   property — not just color. Verified with getComputedStyle in both themes,
   never by eye; the same pattern court-planner.css uses for .cp-hero-name.
   (.cp-modal-header h3's dark reset now comes from the shared file.) */
html[data-theme="dark"] .cp-header h1 { color: var(--ork-text-strong); background: none; border: none; padding: 0; border-radius: 0; text-shadow: none; }
html[data-theme="dark"] .cp-header h1 i { color: var(--ork-text-muted) !important; }
html[data-theme="dark"] .cp-h1-icon { color: var(--ork-text-muted); }
html[data-theme="dark"] .cp-list-page .cp-back { color: var(--ork-text-muted); }
html[data-theme="dark"] .cp-list-page .cp-back:hover { color: var(--ork-text-strong); }
html[data-theme="dark"] .cp-court-card { background: var(--ork-card-bg); border-color: var(--ork-divider); }
html[data-theme="dark"] .cp-court-card:hover { box-shadow: var(--ork-shadow-card-hover); border-color: var(--ork-border-strong); }
html[data-theme="dark"] .cp-court-date { color: var(--ork-text-muted); }
html[data-theme="dark"] .cp-court-name { color: var(--ork-text-strong); }
html[data-theme="dark"] .cp-court-meta { color: var(--ork-text-muted); }
html[data-theme="dark"] .cp-badge-count { background: var(--ork-bg-tertiary); color: var(--ork-text-secondary); }
html[data-theme="dark"] .cp-btn-link { background: var(--ork-bg-secondary); border-color: var(--ork-divider); color: var(--ork-text-secondary); }
html[data-theme="dark"] .cp-btn-link:hover { background: var(--ork-surface-hover); color: var(--ork-text-strong); }
html[data-theme="dark"] .cp-empty { color: var(--ork-text-muted); border-color: var(--ork-divider); }
html[data-theme="dark"] .cp-unrecorded-banner { background:#2d1b0e; border-color:#dd6b20; color:#fbd38d; }
html[data-theme="dark"] .cp-badge-mode { background: #1a2f45; color: #90cdf4; }
html[data-theme="dark"] .cp-badge-mode-plan { background: #3d3512; color: #f6e05e; }
html[data-theme="dark"] .cp-badge-staged { background: #3d3512; color: #f6e05e; box-shadow: inset 0 0 0 1px rgba(246,224,94,.3); }
html[data-theme="dark"] .cp-mode-opt { border-color: var(--ork-divider); }
html[data-theme="dark"] .cp-mode-title { color: var(--ork-text-strong); }
html[data-theme="dark"] .cp-mode-desc { color: var(--ork-text-muted); }
html[data-theme="dark"] .cp-mode-sel .cp-mode-desc { color: var(--ork-text-secondary); }
html[data-theme="dark"] .cp-mode-opt.cp-mode-sel { border-color: var(--ork-link); background: var(--ork-alert-info-bg); box-shadow: 0 0 0 1px var(--ork-link); }
/* Status badges carry inline pastel background/color — soften the edge only. */
html[data-theme="dark"] .cp-badge { box-shadow: inset 0 0 0 1px rgba(255,255,255,.06); }

/* ----- Mobile (list-only; the shared file handles the overlay/modal) ----- */
@media (max-width: 600px) {
    .cp-header { flex-wrap: wrap; row-gap: 10px; }
    .cp-header h1 { flex: 1 1 100%; }
    .cp-unrecorded-banner { padding: 10px 12px; font-size: var(--ork-font-size-base); }
    .cp-court-card { flex-wrap: wrap; align-items: flex-start; }
    .cp-court-date { white-space: normal; min-width: 0; }
    .cp-court-badges { flex-wrap: wrap; flex-shrink: 1; }
    .cp-btn-link { flex: 1 1 100%; width: 100%; text-align: center; min-height: 44px; line-height: 44px; padding-top: 0; padding-bottom: 0; margin-top: 8px; }
    .cp-mode-opts { flex-direction: column; }
    .cp-mode-opt { width: 100%; }
}

@media (pointer: coarse) {
    /* .cp-modal-close / .cp-field inputs / .cp-modal-footer buttons are sized by
       the shared coarse block; these three are list-only. */
    .cp-btn-primary, .cp-btn-outline { min-height: 44px; box-sizing: border-box; }
    .cp-btn-link { min-height: 44px; box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center; }
}
</style>

<div class="cp-page cp-list-page">
    <a href="<?= htmlspecialchars($backUrl) ?>" class="cp-back">
        <i class="fas fa-arrow-left"></i> Back to <?= htmlspecialchars($locationName) ?>
    </a>

    <?php if ($error): ?>
        <div class="cp-error-box">
            <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?>
        </div>
    <?php else: ?>

    <div class="cp-header">
        <h1><i class="fas fa-gavel cp-h1-icon"></i>Court Planner — <?= htmlspecialchars($locationName) ?></h1>
        <button class="cp-btn-primary" onclick="cpOpenNewCourt()">
            <i class="fas fa-plus"></i> Plan a Court
        </button>
    </div>

    <?php if (!empty($unrecordedCourts)): ?>
    <div class="cp-unrecorded-banner" role="status">
        <i class="fas fa-exclamation-triangle"></i>
        <div>
            <?php foreach ($unrecordedCourts as $uc): ?>
            <div class="cp-unrec-line">
                <a href="<?= UIR ?>Court/detail/<?= (int)$uc['CourtId'] ?>"><?= htmlspecialchars($uc['Name']) ?></a>
                <?php if (empty($uc['CourtDate'])): ?>
                    &mdash; published with no date set, and nothing recorded yet.
                <?php else: ?>
                    &mdash; held <?= (int)$uc['DaysSince'] ?> day<?= (int)$uc['DaysSince'] === 1 ? '' : 's' ?> ago, nothing recorded yet.
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (empty($courtList)): ?>
        <div class="cp-empty">
            <i class="fas fa-gavel" style="font-size:var(--ork-font-size-6xl);margin-bottom:12px;display:block;opacity:.3"></i>
            No courts planned yet. Click <strong>Plan a Court</strong> to get started.
        </div>
    <?php else: ?>
        <?php foreach ($courtList as $court): ?>
        <?php
            $st     = $court['Status'];
            $lbl    = $statusLabel[$st] ?? $st;
            $clr    = $statusColor[$st] ?? '#718096';
            $bg     = $statusBg[$st]    ?? '#edf2f7';
            $mode   = $court['Mode'] ?? 'run';
            $staged = (int)($court['StagedCount'] ?? 0);
        ?>
        <div class="cp-court-card">
            <div class="cp-court-date">
                <?= $court['CourtDate'] ? date('M j, Y', strtotime($court['CourtDate'])) : '<em style="color:var(--ork-text-hint)">No date</em>' ?>
            </div>
            <div class="cp-court-info">
                <div class="cp-court-name"><?= htmlspecialchars($court['Name']) ?></div>
                <?php if ($court['EventName']): ?>
                <div class="cp-court-meta"><i class="fas fa-calendar-alt" style="margin-right:3px"></i><?= htmlspecialchars($court['EventName']) ?></div>
                <?php endif; ?>
            </div>
            <div class="cp-court-badges">
                <span class="cp-badge" style="background:<?= $bg ?>;color:<?= $clr ?>"><?= $lbl ?></span>
                <?php if ($mode === 'plan'): ?>
                <span class="cp-badge-mode cp-badge-mode-plan" data-tip="Locked as a plan — prepared for someone to record later."><i class="fas fa-clipboard-list"></i> Plan</span>
                <?php else: ?>
                <span class="cp-badge-mode" data-tip="Run at court — awards granted live during the ceremony."><i class="fas fa-bullhorn"></i> Run</span>
                <?php endif; ?>
                <?php if ($staged > 0 && $st !== 'complete'): ?>
                <span class="cp-badge-staged" data-tip="Grants captured but not yet finalized — open to finalize."><i class="fas fa-hourglass-half"></i> <?= $staged ?> staged</span>
                <?php endif; ?>
                <span class="cp-badge-count"><i class="fas fa-award" style="margin-right:3px"></i><?= (int)$court['AwardCount'] ?></span>
                <a href="<?= UIR ?>Court/detail/<?= (int)$court['CourtId'] ?>" class="cp-btn-link">
                    Open <i class="fas fa-arrow-right"></i>
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php endif; ?>
</div>

<!-- New Court Modal -->
<div class="cp-overlay" id="cp-new-court-modal">
    <div class="cp-modal">
        <div class="cp-modal-header">
            <h3><i class="fas fa-gavel" style="margin-right:8px;color:var(--ork-text-secondary)"></i>Plan a New Court</h3>
            <button class="cp-modal-close" onclick="cpCloseNewCourt()">&times;</button>
        </div>
        <div class="cp-modal-body">
            <div class="cp-field">
                <label>Court Name <span style="color:var(--ork-red-danger)">*</span></label>
                <input type="text" id="cp-new-name" placeholder="Summer Coronation Court, Crown Quals Court…" autocomplete="off">
            </div>
            <?php if (!empty($upcomingEvents)): ?>
            <div class="cp-field">
                <label>Link to Event (optional)</label>
                <select id="cp-new-event" onchange="cpOnEventChange(this,'cp-new-date')">
                    <option value="0" data-start="">— None —</option>
                    <?php foreach ($upcomingEvents as $ev): ?>
                    <option value="<?= (int)$ev['EventCalendarDetailId'] ?>" data-start="<?= $ev['EventStart'] ? date('Y-m-d', strtotime($ev['EventStart'])) : '' ?>">
                        <?= htmlspecialchars($ev['Name']) ?><?= $ev['EventStart'] ? ' (' . date('M j', strtotime($ev['EventStart'])) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="cp-field">
                <label>Date</label>
                <input type="date" id="cp-new-date">
            </div>
            <div class="cp-field">
                <label>How will this court be handled?</label>
                <div class="cp-mode-opts">
                    <label class="cp-mode-opt cp-mode-sel" id="cp-mode-run-opt">
                        <input type="radio" name="cp-mode" value="run" checked onchange="cpSyncMode()">
                        <span class="cp-mode-title"><i class="fas fa-bullhorn"></i> Run at Court</span>
                        <span class="cp-mode-desc">I'll grant awards live during the ceremony.</span>
                    </label>
                    <label class="cp-mode-opt" id="cp-mode-plan-opt">
                        <input type="radio" name="cp-mode" value="plan" onchange="cpSyncMode()">
                        <span class="cp-mode-title"><i class="fas fa-clipboard-list"></i> Lock as Plan</span>
                        <span class="cp-mode-desc">I'm preparing the order of court for someone to record later.</span>
                    </label>
                </div>
            </div>
            <div class="cp-error" id="cp-new-error"></div>
        </div>
        <div class="cp-modal-footer">
            <button class="cp-btn-outline" onclick="cpCloseNewCourt()">Cancel</button>
            <button class="cp-btn-primary" onclick="cpSubmitNewCourt()">
                <i class="fas fa-plus"></i> Create Court
            </button>
        </div>
    </div>
</div>

<script>
(function() {
    var uir        = '<?= UIR ?>';
    var kingdomId  = <?= (int)$kingdom_id ?>;
    var parkId     = <?= (int)$park_id ?>;

    window.cpSyncMode = function() {
        var runOpt  = document.getElementById('cp-mode-run-opt');
        var planOpt = document.getElementById('cp-mode-plan-opt');
        var planEl  = planOpt ? planOpt.querySelector('input') : null;
        var isPlan  = planEl && planEl.checked;
        if (runOpt)  runOpt.classList.toggle('cp-mode-sel', !isPlan);
        if (planOpt) planOpt.classList.toggle('cp-mode-sel', !!isPlan);
    };

    window.cpOnEventChange = function(sel, dateId) {
        var opt = sel.options[sel.selectedIndex];
        var start = opt ? opt.getAttribute('data-start') : '';
        if (start) document.getElementById(dateId).value = start;
    };

    window.cpOpenNewCourt = function() {
        document.getElementById('cp-new-name').value  = '';
        document.getElementById('cp-new-date').value  = '';
        var evEl = document.getElementById('cp-new-event');
        if (evEl) evEl.value = '0';
        var runEl = document.querySelector('input[name="cp-mode"][value="run"]');
        if (runEl) runEl.checked = true;
        cpSyncMode();
        document.getElementById('cp-new-error').style.display = 'none';
        document.getElementById('cp-new-court-modal').style.display = 'flex';
        setTimeout(function() { document.getElementById('cp-new-name').focus(); }, 50);
    };

    window.cpCloseNewCourt = function() {
        document.getElementById('cp-new-court-modal').style.display = 'none';
    };

    window.cpSubmitNewCourt = function() {
        var name    = document.getElementById('cp-new-name').value.trim();
        var date    = document.getElementById('cp-new-date').value;
        var evEl    = document.getElementById('cp-new-event');
        var eventId = evEl ? evEl.value : '0';
        var errEl   = document.getElementById('cp-new-error');

        if (!name) { errEl.textContent = 'Please enter a court name.'; errEl.style.display = 'block'; return; }
        errEl.style.display = 'none';

        var modeEl = document.querySelector('input[name="cp-mode"]:checked');
        var mode   = modeEl ? modeEl.value : 'run';

        var fd = new FormData();
        fd.append('KingdomId',               kingdomId);
        fd.append('ParkId',                  parkId);
        fd.append('Name',                    name);
        fd.append('CourtDate',               date);
        fd.append('EventCalendarDetailId',   eventId);
        fd.append('Mode',                    mode);

        fetch(uir + 'CourtAjax/create_court', {
            method: 'POST', body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.status === 0 && data.court_id) {
                window.location.href = uir + 'Court/detail/' + data.court_id;
            } else {
                errEl.textContent = data.error || 'An error occurred.';
                errEl.style.display = 'block';
            }
        })
        .catch(function(e) { errEl.textContent = 'Request failed: ' + e.message; errEl.style.display = 'block'; });
    };

    // Close on backdrop click / Escape
    document.getElementById('cp-new-court-modal').addEventListener('click', function(e) {
        if (e.target === this) cpCloseNewCourt();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') cpCloseNewCourt();
    });
})();
</script>
