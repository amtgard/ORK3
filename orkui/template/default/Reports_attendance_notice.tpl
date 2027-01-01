<?php
/* Shown in place of the attendance report by Controller_Reports::_attendance_notice(). */
$_building = (($NoticeKind ?? '') === 'building');
$_retry = htmlspecialchars($NoticeRetryUrl ?? '', ENT_QUOTES);
$_back  = htmlspecialchars($NoticeBackUrl ?? '', ENT_QUOTES);
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<div class="rp-root">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-users rp-header-icon"></i>
				<h1 class="rp-header-title">Attendance</h1>
			</div>
		</div>
	</div>
	<div class="rp-stat-card" style="max-width:560px;margin:32px auto;padding:28px;text-align:center;" role="status" aria-live="polite">
<?php if ($_building): ?>
		<div class="rp-stat-icon"><i class="fas fa-spinner fa-spin"></i></div>
		<div style="font-size:var(--ork-font-size-2xl);font-weight:700;margin:10px 0 8px;">This report is already being built</div>
		<p style="line-height:1.5;margin:0 0 16px;text-align:center;">It reads the full attendance history, which can take up to a minute. This page checks again by itself every 10 seconds, so there is no need to click anything.</p>
		<p style="margin:0;text-align:center;"><a href="<?=$_back?>" style="text-decoration:underline;">Back to reports</a></p>
		<script>setTimeout(function () { window.location.replace(<?=json_encode($NoticeRetryUrl ?? '')?>); }, 10000);</script>
<?php else: ?>
		<div class="rp-stat-icon"><i class="fas fa-hourglass-end"></i></div>
		<div style="font-size:var(--ork-font-size-2xl);font-weight:700;margin:10px 0 8px;">This report took too long</div>
		<p style="line-height:1.5;margin:0 0 16px;text-align:center;">The site stopped it so that other pages stay fast. It usually works on a second try; a shorter period loads right away.</p>
		<p style="margin:0;text-align:center;"><a href="<?=$_retry?>" style="text-decoration:underline;font-weight:600;">Try again</a> &nbsp;&middot;&nbsp; <a href="<?=$_back?>" style="text-decoration:underline;">Back to reports</a></p>
<?php endif; ?>
	</div>
</div>
