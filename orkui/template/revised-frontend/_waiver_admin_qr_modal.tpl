<?php /* Printable waiver QR modal (kingdom + park). Filled by script/waiver-admin.js from QR/waiver/{park|kingdom}/{id}. */ ?>
<div id="wv-qr-overlay" class="wv-overlay" role="dialog" aria-modal="true" aria-labelledby="wv-qr-title">
	<div class="wv-modal wv-modal-sm">
		<div class="wv-modal-hdr">
			<h3 id="wv-qr-title"><i class="fas fa-qrcode" style="margin-right:8px"></i>Scan to Sign the Waiver</h3>
			<button type="button" class="wv-modal-x" id="wv-qr-close" aria-label="Close">&times;</button>
		</div>
		<div class="wv-modal-body" style="text-align:center">
			<div id="wv-qr-error" class="kn-admin-feedback kn-admin-err" style="display:none"></div>
			<div id="wv-qr-sheet">
				<div id="wv-qr-name" class="wv-qr-name"></div>
				<img id="wv-qr-img" alt="Waiver QR code" style="width:240px;height:240px;display:none">
				<div id="wv-qr-caption" class="wv-help"></div>
			</div>
		</div>
		<div class="wv-modal-ftr">
			<button type="button" class="kn-btn-ghost" id="wv-qr-done">Close</button>
			<button type="button" class="kn-admin-save-btn" id="wv-qr-print" disabled><i class="fas fa-print"></i> Print</button>
		</div>
	</div>
</div>
