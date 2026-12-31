<?php
/**
 * Hall of Legends (In Memoriam): the roll of Legends, grouped by the year they passed, latest first.
 * Expects $Legends (Legend::roll()); with $LegendKingdomId / $LegendKingdomName it is one kingdom's roll. The colours are the profile's In Memoriam card's
 * (revised.css .pn-legend-card), repeated here because this page does not load it.
 * Plain divs, not h4/p: orkui.css styles those globally (justified paragraphs,
 * boxed headings).
 */
$_lgrKingdomId = (int)($LegendKingdomId ?? 0);
$_lgrKingdom = $_lgrKingdomId > 0 ? trim(stripslashes((string)($LegendKingdomName ?? ''))) : '';
$_lgrByYear = array();
foreach ((is_array($Legends ?? null) ? $Legends : array()) as $_lgr) {
	$_lgrByYear[(int)$_lgr['Year']][] = $_lgr;
}
?>
<style>
.lgr-root { max-width: 1000px; margin: 16px auto 0; }
.lgr-card {
	margin: 0 0 20px; padding: 18px 26px 20px; text-align: center;
	background: var(--ork-parchment-bg); border: 1px solid var(--ork-parchment-line); border-radius: var(--ork-radius-lg); color: var(--ork-parchment-ink);
}
.lgr-hall { margin: 0 0 10px; font: 700 var(--ork-font-size-5xl)/1.2 Georgia, 'Times New Roman', serif; overflow-wrap: anywhere; }
.lgr-title { margin: 0 0 8px; color: var(--ork-parchment-gold); font: 700 var(--ork-font-size-xs)/1 system-ui, sans-serif; letter-spacing: .2em; text-transform: uppercase; }
.lgr-kingdom { margin: 0 0 10px; font: var(--ork-font-size-2xl)/1.3 Georgia, 'Times New Roman', serif; overflow-wrap: anywhere; }
.lgr-all { margin: 10px 0 0; text-align: center; font-size: var(--ork-font-size-base); }
.lgr-all a { display: inline-block; padding: 12px 8px; }
.lgr-rule { width: 64px; height: 1px; margin: 0 auto 10px; background: var(--ork-parchment-gold); }
.lgr-words { font: italic var(--ork-font-size-xl)/1.55 Georgia, 'Times New Roman', serif; overflow-wrap: anywhere; text-wrap: balance; }
.lgr-year {
	display: flex; align-items: center; gap: 12px; margin: 22px 0 10px;
	color: var(--ork-parchment-gold); font: 700 var(--ork-font-size-base)/1 system-ui, sans-serif; letter-spacing: .12em;
}
.lgr-year::after { content: ""; flex: 1; height: 1px; background: var(--ork-parchment-line); }
.lgr-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 10px; }
a.lgr-entry, a.lgr-entry:visited {
	display: block; padding: 12px 15px; min-height: 44px; box-sizing: border-box;
	background: var(--ork-parchment-card); border: 1px solid var(--ork-parchment-line); border-radius: var(--ork-radius-lg); text-decoration: none;
}
a.lgr-entry:hover, a.lgr-entry:focus-visible { border-color: var(--ork-parchment-gold); }
.lgr-name { color: var(--ork-parchment-ink); font: var(--ork-font-size-xl)/1.4 Georgia, 'Times New Roman', serif; overflow-wrap: anywhere; }
.lgr-home, .lgr-memories { margin-top: 3px; color: var(--ork-parchment-ink-soft); font-size: var(--ork-font-size-sm); line-height: 1.4; overflow-wrap: anywhere; }
.lgr-memories i { font-size: var(--ork-font-size-xs); }
.lgr-empty { color: var(--ork-text-muted); font-size: var(--ork-font-size-md); text-align: center; }
html[data-theme="dark"] a.lgr-entry { background: var(--ork-parchment-card); border-color: var(--ork-parchment-line); }
html[data-theme="dark"] a.lgr-entry:hover, html[data-theme="dark"] a.lgr-entry:focus-visible { border-color: var(--ork-parchment-gold); }
@media (max-width: 600px) {
	.lgr-card { padding: 14px 16px 15px; }
	.lgr-words { font-size: var(--ork-font-size-lg); }
	.lgr-hall { font-size: var(--ork-font-size-4xl); }
}
</style>

<div class="lgr-root">
	<div class="lgr-card">
		<div class="lgr-hall" role="heading" aria-level="1">Hall of Legends</div>
<?php if ($_lgrKingdom !== ''): ?>
		<div class="lgr-kingdom"><?= htmlspecialchars($_lgrKingdom, ENT_QUOTES) ?></div>
<?php endif; ?>
		<div class="lgr-title">In Memoriam</div>
		<div class="lgr-rule"></div>
		<div class="lgr-words">These players have passed beyond this realm. Their spirits live on as legends of Amtgard and they will be missed.</div>
	</div>

<?php if (!$_lgrByYear): ?>
	<div class="lgr-empty">No Legends have been recorded<?= $_lgrKingdom !== '' ? ' for ' . htmlspecialchars($_lgrKingdom, ENT_QUOTES) : '' ?>.</div>
<?php endif; ?>
<?php foreach ($_lgrByYear as $_lgrYear => $_lgrGroup): ?>
	<div class="lgr-year" role="heading" aria-level="2"><?= (int)$_lgrYear ?></div>
	<div class="lgr-list">
<?php   foreach ($_lgrGroup as $_lgr):
		$_lgrHome = implode(', ', array_filter(array(trim(stripslashes($_lgr['ParkName'])), $_lgrKingdomId > 0 ? '' : trim(stripslashes($_lgr['KingdomName']))), 'strlen'));
		$_lgrCount = (int)$_lgr['Memories'];
?>
		<a class="lgr-entry" href="<?= UIR ?>Player/profile/<?= (int)$_lgr['MundaneId'] ?>">
			<div class="lgr-name"><?= htmlspecialchars($_lgr['Persona'], ENT_QUOTES) ?></div>
<?php     if ($_lgrHome !== ''): ?>
			<div class="lgr-home"><?= htmlspecialchars($_lgrHome, ENT_QUOTES) ?></div>
<?php     endif; ?>
<?php     if ($_lgrCount > 0): ?>
			<div class="lgr-memories"><i class="fas fa-feather-alt" aria-hidden="true"></i> <?= $_lgrCount ?> <?= $_lgrCount === 1 ? 'memory' : 'memories' ?> on the Memory Wall</div>
<?php     endif; ?>
		</a>
<?php   endforeach; ?>
	</div>
<?php endforeach; ?>
<?php if ($_lgrKingdomId > 0): ?>
	<div class="lgr-all"><a href="<?= UIR ?>Legend">View the Hall of Legends for all of Amtgard</a></div>
<?php endif; ?>
</div>
