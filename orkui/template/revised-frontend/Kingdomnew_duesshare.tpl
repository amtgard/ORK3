<?php /* Dues Share settings, for kingdom EDIT. Included by Kingdomnew_index.tpl; wired in revised.js. */ ?>
<div id="kn-admin-share-feedback" class="kn-admin-feedback" role="status" style="display:none"></div>
<p class="kn-share-note">The part of each dues payment into a park treasury that is owed to the <?= $IsPrinz ? 'principality' : 'kingdom' ?>. A change applies to payments recorded from now on.</p>
<div id="kn-share-state" class="kn-share-note" role="status">Loading&hellip;</div>
<div id="kn-share-form" hidden>
	<label class="kn-share-toggle"><input type="checkbox" id="kn-share-enabled"> Take a share of park dues</label>
	<div class="kn-admin-field">
		<label for="kn-share-percent">Default percentage</label>
		<input type="text" inputmode="decimal" id="kn-share-percent" maxlength="6" autocomplete="off" placeholder="0">
		<div class="kn-share-note" id="kn-share-suggested" hidden></div>
	</div>
	<div class="kn-share-calc">
		<span>$</span><input type="text" inputmode="decimal" id="kn-share-part" class="kn-admin-config-input" aria-label="Kingdom&#39;s dollars" placeholder="3">
		<span>of $</span><input type="text" inputmode="decimal" id="kn-share-whole" class="kn-admin-config-input" aria-label="Dues paid" placeholder="12">
		<span id="kn-share-result" role="status"></span>
		<button type="button" class="kn-btn-ghost" id="kn-share-use" hidden></button>
	</div>
	<div id="kn-share-levels"></div>
	<button type="button" class="kn-admin-save-btn" id="kn-admin-share-save">
		<i class="fas fa-save"></i> Save Dues Share
	</button>
</div>
