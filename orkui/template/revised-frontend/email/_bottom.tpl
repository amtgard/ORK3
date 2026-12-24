<?php
/** Sign-off, footer and end of page, inside the last section. */
if (!isset($w)) {
	return;
}
?>
	<p style="margin:20px 0 0;font-family:Georgia,'Times New Roman',serif;font-size:18px;line-height:26px;color:#2b1a12"><?= empty($w['days'][0]['next']) ? 'See you on the field!' : 'Hope to see you ' . $h(ParkEmail::shortDate($w['days'][0]['next'][0])) . '!' ?></p>
	<?= MailQueue::FOOTER ?>

</td></tr>
</table>
</td></tr></table>
</body>
</html>
