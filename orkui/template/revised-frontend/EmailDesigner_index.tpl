<?php
/* Email Designer list (controller.EmailDesigner::index). $Emails: EmailDesign::All() plus 'about'. $Mailings: EmailMailing::Latest(). $Starters: key => name. */
$edDate = static fn (string $d): string => $d === '' ? '' : date('M j, Y', (int) strtotime($d));
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/email-designer.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/email-designer.css') ?>">

<div class="cp-hero">
	<div class="cp-hero-content">
		<div class="cp-hero-icon"><i class="fas fa-envelope-open-text"></i></div>
		<div class="cp-hero-info">
			<h1 class="cp-hero-title">Email Designer</h1>
			<div class="cp-hero-sub">Write the emails the ORK sends</div>
			<div class="cp-hero-badges">
				<span class="cp-hero-badge"><i class="fas fa-shield-alt"></i> Admins only</span>
				<a class="cp-hero-badge" href="<?= UIR ?>EmailConsole" style="text-decoration:none"><i class="fas fa-arrow-left"></i> Email Console</a>
			</div>
		</div>
	</div>
</div>

<div class="ed-list">
<?php foreach ($Emails as $edType => $edEmail): 
	$edSent = $Mailings[$edType] ?? null;
	$edState = match (true) {
		$edSent !== null               => ['sending' => 'Going out now', 'done' => 'Sent', 'stopped' => 'Stopped partway'][$edSent['status']],
		$edEmail['live']               => 'Sending',
		$edEmail['published'] === null => 'Draft',
		default                        => 'Stopped',
	};
	$edWhen = match (true) {
		$edSent !== null                => $edDate($edSent['at']),
		$edEmail['published_at'] !== '' => 'Published ' . $edDate($edEmail['published_at']),
		$edEmail['builtin']             => 'Original',
		$edEmail['mailing']             => 'Never sent',
		default                         => 'Never published',
	};
?>
	<a class="ed-row" href="<?= UIR ?>EmailDesigner/edit/<?= htmlspecialchars($edType) ?>">
		<span class="ed-row-main">
			<strong><?= htmlspecialchars($edEmail['draft']['name']) ?></strong>
			<span><?= htmlspecialchars($edEmail['about']) ?></span>
		</span>
		<span class="ed-row-side">
			<span class="ed-state<?= $edEmail['live'] || ($edSent['status'] ?? '') === 'sending' ? ' ed-state-on' : '' ?>"><?= $edState ?></span>
<?php if ($edEmail['published'] !== null && $edEmail['draft'] != $edEmail['published']): ?>
			<span class="ed-state ed-state-draft">Unpublished changes</span>
<?php endif; ?>
			<span class="ed-row-when"><?= $edWhen ?></span>
		</span>
		<i class="fas fa-chevron-right" aria-hidden="true"></i>
	</a>
<?php endforeach; ?>
</div>

<form class="ed-new" id="ed-new">
	<h2>New email</h2>
	<label>Name <input type="text" name="Name" maxlength="80" required placeholder="Three months in"></label>
	<label>Start from
		<select name="From">
<?php foreach ($Starters as $edKey => $edName): ?>
			<option value="<?= htmlspecialchars($edKey) ?>"><?= htmlspecialchars($edName) ?></option>
<?php endforeach; ?>
<?php foreach ($Emails as $edType => $edEmail): ?>
			<option value="<?= htmlspecialchars($edType) ?>">A copy of <?= htmlspecialchars($edEmail['draft']['name']) ?></option>
<?php endforeach; ?>
		</select>
	</label>
	<button type="submit" class="pn-btn pn-btn-primary">Create draft</button>
	<p>Players see the name in Email Preferences, where they can turn the email off. Newsletters and announcements each share one entry there. Nothing is sent until you publish it or choose who gets it.</p>
	<p class="ed-error" role="alert" hidden></p>
</form>
<script>
document.getElementById('ed-new').addEventListener('submit', async function (e) {
	e.preventDefault();
	const err = this.querySelector('.ed-error'), btn = this.querySelector('button');
	btn.disabled = true;
	err.hidden = true;
	let r;
	try {
		r = await (await fetch('<?= UIR ?>EmailDesignerAjax/create', { method: 'POST', body: new FormData(this), headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
	} catch (x) {
		r = { status: 1, error: 'The ORK could not be reached. Try again.' };
	}
	if (r.status === 0) {
		location.href = '<?= UIR ?>EmailDesigner/edit/' + r.type;
		return;
	}
	btn.disabled = false;
	err.textContent = r.error;
	err.hidden = false;
});
</script>
