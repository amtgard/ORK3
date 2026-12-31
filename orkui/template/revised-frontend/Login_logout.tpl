<?php
/**
 * The page a logout answers with instead of a bare redirect: only the browser can remove
 * Event Mode's offline copy (evm:* in local and session storage: the snapshot with the
 * player's status and the roster, pins, filters), so it does that and moves straight on.
 * Tested by tests/js/evm-logout.test.js.
 */
$_next = htmlspecialchars(UIR, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex">
	<title>Logged out</title>
	<noscript><meta http-equiv="refresh" content="0;url=<?= $_next ?>"></noscript>
</head>
<body>
	<a id="ork-next" href="<?= $_next ?>">You&rsquo;re logged out. Continue to the ORK</a>
	<script>
	['localStorage', 'sessionStorage'].forEach(function (name) {
		try {
			var store = window[name], keys = [];
			for (var i = 0; i < store.length; i++) keys.push(store.key(i));
			keys.forEach(function (k) { if (k.indexOf('evm:') === 0) store.removeItem(k); });
		} catch (e) { /* storage is blocked: there is nothing to clear */ }
	});
	window.location.replace(document.getElementById('ork-next').href);
	</script>
</body>
</html>
