<?php
/* Reports search box, shared by the Kingdom and Park admin consoles. Needs
   #ka-report-filter, #ka-reports-card and #ka-report-empty on the page. */
?>
<script>
// Reports filter. Hides non-matching links and any group heading left empty;
// clearing the box restores everything.
(function () {
	var box  = document.getElementById('ka-report-filter');
	var card = document.getElementById('ka-reports-card');
	var none = document.getElementById('ka-report-empty');
	if (!box || !card || !none) { return; }

	var groups = [];
	Array.prototype.forEach.call(card.querySelectorAll('.ka-report-section-lbl'), function (h) {
		if (h.nextElementSibling && h.nextElementSibling.classList.contains('ka-report-list')) {
			groups.push({ heading: h, list: h.nextElementSibling });
		}
	});

	box.addEventListener('input', function () {
		var q = box.value.trim().toLowerCase();
		var shown = 0;
		groups.forEach(function (g) {
			var hits = 0;
			Array.prototype.forEach.call(g.list.querySelectorAll('li'), function (li) {
				var match = !q || li.textContent.toLowerCase().indexOf(q) !== -1;
				li.hidden = !match;
				if (match) { hits++; }
			});
			g.heading.hidden = !hits;
			g.list.hidden = !hits;
			shown += hits;
		});
		none.hidden = shown > 0;
	});
})();
</script>
