<?php
/*
 * "Public staff pages" sharing choices (org structure consent), shown in the
 * Design modal's Name panel on the player's OWN profile only.
 *
 * Input: $OrgConsent = ['name' => ?int, 'email' => ?int] from
 * Controller_Player::org_consent_page_data() — null for anyone who is not
 * viewing their own profile, in which case nothing is rendered.
 * $OrgConsentRestricted = the player's "Restrict Mundane Name Visibility"
 * flag: restricted players are left off public staff pages entirely, so a
 * notice says these choices only apply once the restriction is lifted.
 * Saved immediately by the pn-orgc script in Playernew_index.tpl, which posts
 * to PlayerAjax/setorgconsent ('default' = unset/NULL, '1' = share, '0' = don't).
 */
if (!is_array($OrgConsent ?? null)) {
	return;
}
$_pnOrgcFields = [
	'name' => [
		'legend' => 'Share my real name on public staff pages',
		'hint'   => '<strong>Default</strong> means your real name is shown if you hold a public office, like a seat on the Board of Directors, and hidden otherwise.',
	],
	'email' => [
		'legend' => 'Share my email on public staff pages',
		'hint'   => '<strong>Default</strong> means your email is never shown unless you choose Share.',
	],
];
$_pnOrgcOptions = ['default' => 'Default', '1' => 'Share', '0' => "Don't share"];
?>
<div class="pn-orgc" id="pn-orgc">
	<div class="pn-section-heading">Public staff pages</div>
	<?php if (!empty($OrgConsentRestricted)): ?>
	<div class="pn-orgc-restricted" id="pn-orgc-restricted">
		<i class="fas fa-lock"></i>
		While your name visibility is restricted you won't appear on public staff pages at all; these choices take effect if you lift the restriction.
	</div>
	<?php endif; ?>
	<div class="pn-design-hint pn-orgc-intro">If you hold a staff position, your persona is always shown on public staff pages. These choices decide whether your real name and email are shown there too. They save as soon as you pick one.</div>
	<?php foreach ($_pnOrgcFields as $_f => $_meta):
		$_v   = $OrgConsent[$_f] ?? null;
		$_cur = $_v === null ? 'default' : ((int)$_v === 1 ? '1' : '0');
	?>
	<fieldset class="pn-orgc-field" data-field="<?= $_f ?>" data-current="<?= $_cur ?>">
		<legend class="pn-orgc-legend"><?= htmlspecialchars($_meta['legend']) ?></legend>
		<div class="pn-orgc-row">
			<div class="pn-orgc-seg">
				<?php foreach ($_pnOrgcOptions as $_val => $_label): ?>
				<label class="pn-orgc-opt">
					<input type="radio" name="pn-orgc-<?= $_f ?>" value="<?= $_val ?>"<?= $_cur === (string)$_val ? ' checked' : '' ?> />
					<span><?= htmlspecialchars($_label) ?></span>
				</label>
				<?php endforeach; ?>
			</div>
			<div class="pn-orgc-status" id="pn-orgc-status-<?= $_f ?>" role="status" aria-live="polite"></div>
		</div>
		<div class="pn-design-hint pn-orgc-hint"><?= $_meta['hint'] ?></div>
	</fieldset>
	<?php endforeach; ?>
</div>
