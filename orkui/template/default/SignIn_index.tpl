<?php
	$error           = $error           ?? '';
	$link            = $link            ?? null;
	$scope_name      = $scope_name      ?? 'your group';
	$classes         = $classes         ?? [];
	$link_token      = $link_token      ?? '';
	$last_class_id   = (int)($last_class_id   ?? 0);
	$last_class_name = $last_class_name ?? '';

	// Compact "L4 · 5 to L5" / "L6 · max" suffix used both on <option>
	// labels and next to the quick-signin button. $c is a row from $classes
	// enriched by controller.SignIn.php with Level + ToNext.
	$_siLvlText = function($c) {
		$lvl = isset($c['Level']) ? (int)$c['Level'] : 1;
		$tn  = $c['ToNext'] ?? null;
		if ($tn === null) return 'L' . $lvl . ' · max';
		// Strip trailing zeros on fractional credit remainders (0.5 → "0.5",
		// 5.0 → "5") so numbers read cleanly at a glance.
		$tnStr = rtrim(rtrim(number_format((float)$tn, 2, '.', ''), '0'), '.');
		if ($tnStr === '' || $tnStr === '-') $tnStr = '0';
		return 'L' . $lvl . ' · ' . $tnStr . ' to L' . ($lvl + 1);
	};

	// Build the "as of last check-in" enrichment for the quick-signin button.
	$_siLastClassSuffix = '';
	if ($last_class_id > 0) {
		foreach ($classes as $c) {
			if ((int)$c['ClassId'] === $last_class_id) {
				$_siLastClassSuffix = ' (' . $_siLvlText($c) . ')';
				break;
			}
		}
	}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
.si-wrap {
	max-width: 480px;
	margin: 32px auto;
	background: var(--ork-card-bg);
	border-radius: 12px;
	box-shadow: 0 4px 24px rgba(0,0,0,0.12);
	overflow: hidden;
}
.si-header {
	background: linear-gradient(135deg, #2b6cb0 0%, #1a4a80 100%);
	padding: 28px 32px 24px;
	color: #fff;
}
.si-header h2 {
	margin: 0 0 4px;
	font-size: 22px;
	font-weight: 700;
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: 0 1px 3px rgba(0,0,0,0.2);
	color: #fff;
}
.si-header p {
	margin: 0;
	font-size: 17px;
	font-weight: 500;
	opacity: 0.92;
}
.si-body {
	padding: 28px 32px 32px;
}
.si-error {
	background: #fff5f5;
	border: 1px solid #fc8181;
	color: #c53030;
	border-radius: 6px;
	padding: 10px 14px;
	margin-bottom: 20px;
	font-size: 13px;
}
.si-meta {
	background: #ebf8ff;
	border: 1px solid #bee3f8;
	border-radius: 6px;
	padding: 10px 14px;
	margin-bottom: 24px;
	font-size: 12px;
	color: #2c5282;
}
.si-meta i { margin-right: 5px; opacity: 0.7; }
.si-already {
	background: #fff8e1;
	border-color: #fde68a;
	border-left: 4px solid #f59e0b;
	margin-bottom: 14px;
	color: #78350f;
}
.si-btn-primary {
	width: 100%;
	padding: 14px;
	background: #3182ce;
	color: #fff;
	border: none;
	border-radius: 8px;
	font-size: 16px;
	font-weight: 600;
	cursor: pointer;
	transition: background 0.15s;
	display: block;
	touch-action: manipulation;
}
.si-btn-primary:hover:not(:disabled) { background: #2b6cb0; }
.si-btn-primary:disabled { background: #a0aec0; cursor: default; }
.si-change-toggle {
	display: block;
	width: 100%;
	margin-top: 12px;
	padding: 8px;
	background: none;
	border: none;
	color: #3182ce;
	font-size: 13px;
	cursor: pointer;
	text-align: center;
}
.si-change-toggle:hover { text-decoration: underline; }
.si-class-picker {
	margin-top: 16px;
	padding-top: 16px;
	border-top: 1px solid var(--ork-divider);
}
.si-class-picker label {
	display: block;
	font-size: 12px;
	font-weight: 600;
	color: #4a5568;
	margin-bottom: 6px;
	text-transform: uppercase;
	letter-spacing: 0.04em;
}
.si-class-picker select {
	width: 100%;
	padding: 10px 36px 10px 12px;
	border: 1px solid var(--ork-input-border);
	border-radius: 6px;
	font-size: 16px;
	color: #2d3748;
	margin-bottom: 12px;
	/* Replace the UA dropdown chevron (which iOS Safari forces to a
	   system color that's invisible on our dark bg) with a custom SVG. */
	-webkit-appearance: none;
	-moz-appearance: none;
	appearance: none;
	background: var(--ork-input-bg) url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 8' fill='none' stroke='%234a5568' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'><polyline points='1 1.5 6 6.5 11 1.5'/></svg>") right 12px center / 12px 8px no-repeat;
}
.si-class-picker select:focus {
	outline: none;
	background-color: var(--ork-card-bg);
	border-color: #3182ce;
	box-shadow: 0 0 0 3px rgba(49,130,206,0.15);
}
.si-online-line {
	margin: 0 0 16px;
	font-size: 13px;
	font-weight: 600;
	color: #4a5568;
}
.si-online-line .orn-online-badge { margin-right: 4px; }
.si-invalid {
	text-align: center;
	padding: 40px 32px;
	color: #718096;
}
.si-invalid i { font-size: 40px; color: #fc8181; margin-bottom: 16px; display: block; }
/* orkui.css sets `p { text-align: justify }` globally, which overrides the
   container's center-align for the invalid-link body copy. Force it back. */
.si-invalid p { text-align: center; }
@media (max-width: 540px) {
	.si-wrap { margin: 0; border-radius: 0; box-shadow: none; min-height: 100vh; }
	.si-header { padding: 20px 20px 16px; }
	.si-body { padding: 20px 20px 28px; }
	.si-btn-primary { font-size: 17px; padding: 15px; touch-action: manipulation; }
	.si-change-toggle { font-size: 14px; padding: 10px; touch-action: manipulation; }
	.si-class-picker select { font-size: 16px; padding: 12px; }
	.si-invalid { padding: 40px 20px; }
}

/* Dark mode */
html[data-theme="dark"] .si-wrap { background: var(--ork-card-bg, #2d3748); box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
html[data-theme="dark"] .si-header h2 { background: none; color: #fff; }
html[data-theme="dark"] .si-error { background: var(--ork-alert-danger-bg, #742a2a); border-color: var(--ork-alert-danger-border, #9b2c2c); color: var(--ork-alert-danger-text, #feb2b2); }
html[data-theme="dark"] .si-meta { background: var(--ork-alert-info-bg, #1a365d); border-color: var(--ork-alert-info-border, #2c5282); color: var(--ork-alert-info-text, #90cdf4); }
html[data-theme="dark"] .si-already { background: #422006; border-color: #92400e; border-left-color: #f59e0b; color: #fde68a; }
html[data-theme="dark"] .si-btn-primary { background: #3182ce; color: #fff; }
html[data-theme="dark"] .si-btn-primary:hover:not(:disabled) { background: #4299e1; }
html[data-theme="dark"] .si-btn-primary:disabled { background: var(--ork-bg-tertiary, #4a5568); color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .si-change-toggle { color: var(--ork-link, #63b3ed); }
html[data-theme="dark"] .si-class-picker { border-top-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .si-class-picker label { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .si-class-picker select {
	background: var(--ork-input-bg, #374151) url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 8' fill='none' stroke='%23cbd5e0' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'><polyline points='1 1.5 6 6.5 11 1.5'/></svg>") right 12px center / 12px 8px no-repeat;
	border-color: var(--ork-input-border, #4a5568);
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .si-class-picker select:focus {
	border-color: var(--ork-link, #63b3ed);
	box-shadow: 0 0 0 3px rgba(99,179,237,0.2);
}
html[data-theme="dark"] .si-online-line { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .si-invalid { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .si-invalid h3 { color: var(--ork-text, #e2e8f0) !important; }
html[data-theme="dark"] .si-invalid a { color: var(--ork-link, #63b3ed) !important; }

/* prefers-color-scheme fallback (when no manual theme set) */
@media (prefers-color-scheme: dark) {
	html:not([data-theme="light"]) .si-wrap { background: #2d3748; box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
	html:not([data-theme="light"]) .si-error { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
	html:not([data-theme="light"]) .si-meta { background: #1a365d; border-color: #2c5282; color: #90cdf4; }
	html:not([data-theme="light"]) .si-already { background: #422006; border-color: #92400e; border-left-color: #f59e0b; color: #fde68a; }
	html:not([data-theme="light"]) .si-btn-primary:hover:not(:disabled) { background: #4299e1; }
	html:not([data-theme="light"]) .si-btn-primary:disabled { background: #4a5568; color: #a0aec0; }
	html:not([data-theme="light"]) .si-change-toggle { color: #63b3ed; }
	html:not([data-theme="light"]) .si-class-picker { border-top-color: #4a5568; }
	html:not([data-theme="light"]) .si-class-picker label { color: #cbd5e0; }
	html:not([data-theme="light"]) .si-class-picker select {
		background: #374151 url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 8' fill='none' stroke='%23cbd5e0' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'><polyline points='1 1.5 6 6.5 11 1.5'/></svg>") right 12px center / 12px 8px no-repeat;
		border-color: #4a5568; color: #e2e8f0;
	}
	html:not([data-theme="light"]) .si-class-picker select:focus {
		border-color: #63b3ed; box-shadow: 0 0 0 3px rgba(99,179,237,0.2);
	}
	html:not([data-theme="light"]) .si-online-line { color: #cbd5e0; }
	html:not([data-theme="light"]) .si-invalid { color: #a0aec0; }
	html:not([data-theme="light"]) .si-invalid h3 { color: #e2e8f0 !important; }
	html:not([data-theme="light"]) .si-invalid a { color: #63b3ed !important; }
}
</style>

<?php
	// Header text + icon track scope_type so an event link reads
	// "Event Sign-in" instead of the default "Park Sign-in". Computed
	// before the if/else so the values are defined in the else branch.
	$_scopeType = isset($scope_type) ? $scope_type : 'park';
	$_scopeMap  = [
		'event'   => ['Event Sign-in',   'fas fa-calendar-check'],
		'kingdom' => ['Kingdom Sign-in', 'fas fa-shield-alt'],
		'park'    => ['Park Sign-in',    'fas fa-clipboard-check'],
	];
	[$_scopeHead, $_scopeIcon] = $_scopeMap[$_scopeType] ?? $_scopeMap['park'];
?>
<div class="si-wrap">

<?php if ($error && !$link): ?>
	<!-- Link invalid / expired -->
	<div class="si-invalid">
		<i class="fas fa-unlink"></i>
		<h3 style="margin:0 0 8px;color:#2d3748;background:transparent;border:none;padding:0;border-radius:0;text-shadow:none">Sign-in Link Unavailable</h3>
		<p><?= htmlspecialchars($error) ?></p>
		<a href="<?= UIR ?>" style="display:inline-block;margin-top:16px;color:#3182ce;font-size:13px">
			<i class="fas fa-home"></i> Return to ORK
		</a>
	</div>

<?php else: ?>
	<div class="si-header">
		<h2><i class="<?= $_scopeIcon ?>" style="margin-right:8px;opacity:0.9"></i><?= $_scopeHead ?></h2>
		<p><?= htmlspecialchars($scope_name) ?></p>
	</div>
	<div class="si-body">

		<?php if ($error): ?>
			<div class="si-error"><i class="fas fa-exclamation-circle" style="margin-right:6px"></i><?= htmlspecialchars($error) ?></div>
		<?php endif; ?>

		<?php
			// $existing is set by the controller when the player already has an
			// attendance row for this scope. We don't grant a second credit —
			// the form is repurposed to let them change which class the
			// already-recorded credit was for.
			$_existing = isset($existing) && is_array($existing) ? $existing : null;
		?>

		<?php if ($_existing): ?>
			<?php // An event link matches the whole occurrence, so the row may be from an earlier day. ?>
			<div class="si-meta si-already">
				<i class="fas fa-info-circle"></i>
				You've already signed in <?= $_scopeType === 'event' ? 'to this event' : 'today' ?> as<strong><?= htmlspecialchars($_existing['ClassName'] ?: 'a previous class') ?></strong>.
				No additional credit will be recorded &mdash; you can change which class your credit was for below.
			</div>
		<?php else: ?>
			<div class="si-meta">
				<i class="fas fa-coins"></i><strong><?= (float)($link['Credits'] ?? 1) ?> credit<?= (float)($link['Credits'] ?? 1) != 1 ? 's' : '' ?></strong> will be recorded &nbsp;&middot;&nbsp;
				<?php
				// ExpiresAt is stored in UTC. Emit both a UTC ISO 8601 stamp (data-iso)
				// for the client to format in the viewer's local TZ, and a fallback
				// server-TZ rendering for no-JS / pre-script-paint readers.
				$_expTs       = strtotime(($link['ExpiresAt'] ?? 'now') . ' UTC');
				$_expServerTz = htmlspecialchars(date('D M j, g:i a T', $_expTs));
				$_expIso      = gmdate('Y-m-d\TH:i:s\Z', $_expTs);
				?>
				<i class="fas fa-clock"></i> Expires <span class="si-expires" data-iso="<?= $_expIso ?>"><?= $_expServerTz ?></span>
			</div>
		<?php endif; ?>

		<?php if (!empty($link_online)): ?>
			<div class="si-online-line"><?= ork_online_badge() ?> Online sign-in</div>
		<?php endif; ?>

		<form method="post" action="<?= UIR ?>SignIn/index/<?= htmlspecialchars($link_token) ?>" id="si-form">
			<input type="hidden" name="ClassId" id="si-class-id-input" value="<?= $_existing ? (int)$_existing['ClassId'] : $last_class_id ?>">

			<?php if ($_existing): ?>
				<!-- Already signed in — picker only, "Change Class" action.
				     Pre-selects the current class so the OK button is enabled
				     and shows what the user is about to commit (or change). -->
				<div class="si-class-picker" id="si-class-picker" style="display:block">
					<label for="si-class-select">Change to a different class</label>
					<select id="si-class-select">
						<?php foreach ($classes as $c): ?>
							<option value="<?= (int)$c['ClassId'] ?>"<?= (int)$c['ClassId'] === (int)$_existing['ClassId'] ? ' selected' : '' ?>><?= htmlspecialchars($c['Name']) ?> · <?= htmlspecialchars($_siLvlText($c)) ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="si-btn-primary" id="si-alt-btn">
						<i class="fas fa-sync-alt" style="margin-right:6px"></i>Change Class
					</button>
				</div>
			<?php elseif ($last_class_id > 0): ?>
				<!-- Quick sign-in with last class -->
				<button type="submit" class="si-btn-primary" id="si-quick-btn"
					onclick="document.getElementById('si-class-id-input').value=<?= $last_class_id ?>">
					<i class="fas fa-check" style="margin-right:8px"></i>Sign In As <?= htmlspecialchars($last_class_name) ?><?= htmlspecialchars($_siLastClassSuffix) ?>
				</button>
				<button type="button" class="si-change-toggle" id="si-change-toggle">
					<i class="fas fa-chevron-down" id="si-toggle-icon" style="margin-right:4px"></i>Choose a Different Class
				</button>
				<!-- Class picker (hidden by default) -->
				<div class="si-class-picker" id="si-class-picker" style="display:none">
					<label for="si-class-select">Choose a Different Class</label>
					<select id="si-class-select">
						<option value="">— select a class —</option>
						<?php foreach ($classes as $c): ?>
							<option value="<?= (int)$c['ClassId'] ?>"><?= htmlspecialchars($c['Name']) ?> · <?= htmlspecialchars($_siLvlText($c)) ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="si-btn-primary" id="si-alt-btn" disabled>
						<i class="fas fa-check" style="margin-right:6px"></i>Sign In
					</button>
				</div>
			<?php else: ?>
				<!-- No last class — show picker directly -->
				<div class="si-class-picker" id="si-class-picker" style="display:block">
					<label for="si-class-select">Select Your Class</label>
					<select id="si-class-select">
						<option value="">— select a class —</option>
						<?php foreach ($classes as $c): ?>
							<option value="<?= (int)$c['ClassId'] ?>"><?= htmlspecialchars($c['Name']) ?> · <?= htmlspecialchars($_siLvlText($c)) ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="si-btn-primary" id="si-alt-btn" disabled>
						<i class="fas fa-check" style="margin-right:6px"></i>Sign In
					</button>
				</div>
			<?php endif; ?>
		</form>
	</div>
<?php endif; ?>

</div>

<script>

(function() {
	// Re-format the server-emitted UTC expiry into the viewer's local timezone.
	// Server-side rendering can only pick one zone (the server's), which is
	// confusing for players in a different TZ than the host park.
	document.querySelectorAll('.si-expires[data-iso]').forEach(function(el) {
		var d = new Date(el.getAttribute('data-iso'));
		if (!isNaN(d.getTime())) {
			el.textContent = d.toLocaleString([], {weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'});
		}
	});

	var pickerOpen = false;

	function setSubmitting(btn) {
		btn.disabled = true;
		btn.innerHTML = '<i class="fas fa-spinner fa-spin" style="margin-right:8px"></i>Signing in&hellip;';
	}

	// Toggle class picker
	var toggle = document.getElementById('si-change-toggle');
	if (toggle) {
		toggle.addEventListener('click', function() {
			var picker = document.getElementById('si-class-picker');
			var icon   = document.getElementById('si-toggle-icon');
			pickerOpen = !pickerOpen;
			picker.style.display = pickerOpen ? 'block' : 'none';
			icon.className = pickerOpen ? 'fas fa-chevron-up' : 'fas fa-chevron-down';
		});
	}

	// Enable alt Sign In button when a class is selected
	var classSelect = document.getElementById('si-class-select');
	if (classSelect) {
		classSelect.addEventListener('change', function() {
			var altBtn = document.getElementById('si-alt-btn');
			if (altBtn) altBtn.disabled = !this.value;
			document.getElementById('si-class-id-input').value = this.value;
		});
	}

	// Spinner on submit
	var form = document.getElementById('si-form');
	if (form) {
		form.addEventListener('submit', function() {
			var quickBtn = document.getElementById('si-quick-btn');
			var altBtn   = document.getElementById('si-alt-btn');
			if (quickBtn && !quickBtn.disabled) setSubmitting(quickBtn);
			if (altBtn   && !altBtn.disabled)   setSubmitting(altBtn);
		});
	}
})();
</script>
