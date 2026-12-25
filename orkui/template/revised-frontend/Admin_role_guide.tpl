<?php
/* What each role can do, one role at a time. Data from Controller_Admin::permissionsgrid(). */
include __DIR__ . '/partials/_access_words.tpl';

$h      = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
$atPark = $AcScopeType === 'park';
$self   = UIR . 'Admin/permissionsgrid/' . ucfirst($AcScopeType) . '/' . (int)$AcScopeId;
$people = UIR . 'Admin/roles/' . ucfirst($AcScopeType) . '/' . (int)$AcScopeId;
$roleId = (int)($AcRole['RoleId'] ?? 0);
$can    = [];
$cannot = [];
foreach ($acPermsByArea($AcPermissions, $atPark) as $area => $perms) {
	$held = array_filter($perms, static fn ($key) => isset($AcGranted[$key][$roleId]), ARRAY_FILTER_USE_KEY);
	$label = $acAreas[$area] ?? ucfirst($area);
	if ($held) {
		$can[$label] = $held;
	} else {
		$cannot[] = $label;
	}
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/access.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/access.css') ?>">
<div class="ac-page">
	<div class="ac-hero">
		<a href="<?= $AcCanManage ? $people : UIR . 'Admin/' . $AcScopeType . '/' . (int)$AcScopeId ?>">&larr; Back to <?= $AcCanManage ? 'Deputies and Other Officers' : 'Admin' ?></a>
		<h1>What each role can do</h1>
		<p><?= $h($AcName) ?></p>
	</div>
	<div class="ac-row">
		<div class="ac-grow"><div class="ac-field">
			<label class="ac-label" for="ac-show">Show me</label>
			<select id="ac-show" onchange="location.href = <?= $h(json_encode($self . '/')) ?> + this.value">
				<?php foreach (['Crown Officers' => true, 'Deputies and other officers' => false] as $group => $crown): ?>
				<optgroup label="<?= $group ?>">
					<?php foreach ($AcRoles as $r): if ($r['IsCrown'] !== $crown) { continue; } ?>
					<option value="<?= (int)$r['RoleId'] ?>"<?= (int)$r['RoleId'] === $roleId ? ' selected' : '' ?>><?= $h($r['DisplayName']) ?></option>
					<?php endforeach; ?>
				</optgroup>
				<?php endforeach; ?>
			</select>
		</div></div>
		<?php if ($AcCanManageRoles && $AcRole && (int)$AcRole['KingdomId'] === (int)$AcKingdomId && !$AcRole['IsOffice']): ?>
		<a class="ac-btn" href="<?= $people ?>#role-<?= $roleId ?>">Edit this role</a>
		<?php endif; ?>
		<?php if ($AcCanManageRoles): ?>
		<a class="ac-btn" href="<?= $people ?>#role">Make a new role</a>
		<?php endif; ?>
	</div>
	<?php if ($AcRole): ?>
	<div class="ac-lists">
		<div class="ac-card">
			<h2>What <?= $h($AcRole['DisplayName']) ?> can do</h2>
			<?php foreach ($can as $label => $perms): ?>
			<div>
				<h3><?= $h($label) ?></h3>
				<ul><?php foreach ($perms as $key => $def): ?><li class="ac-yes"><span><?= $h($AcPermWords[$key] ?? $def[1]) ?></span></li><?php endforeach; ?></ul>
			</div>
			<?php endforeach; ?>
			<?php if (!$can): ?><p>Nothing<?= $atPark ? ' at a park' : ' yet' ?>.</p><?php endif; ?>
		</div>
		<?php if ($cannot): ?>
		<div class="ac-card">
			<h2>Nothing to do with</h2>
			<ul><?php foreach ($cannot as $label): ?><li class="ac-no"><span><?= $h($label) ?></span></li><?php endforeach; ?></ul>
		</div>
		<?php endif; ?>
	</div>
	<?php if ($AcCanManage): ?>
	<div class="ac-card ac-foot">
		<div style="flex:1 1 320px">
			<h2>Who has it now</h2>
			<p><?= $AcHolders ? $h(implode('; ', $AcHolders)) : 'Nobody.' ?></p>
		</div>
		<?php if ($AcRole['Grantable']): ?>
		<a class="ac-btn ac-btn-main" href="<?= $people ?>#give-<?= $roleId ?>">Give someone this role</a>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php endif; ?>
</div>
