// One A&S entry's scores and feedback, as its entrant reads them: on their profile and in the
// "My entries" section of the competition page. Takes the result of my_entry_results; what the
// competition does not share is not in it, and judges are already "Judge 1", "Judge 2".
window.AsEntryResults = (function() {
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}

	function render(res) {
		res = res || {};
		var out = '';
		var two = function(n) { return Number(n).toFixed(2); };
		var hasFeedback = (res.Feedback || []).length > 0;
		if (res.Mode !== 'feedback' && !parseInt(res.JudgeCount) && !hasFeedback) {
			return '<div class="as-er-empty">The judges did not score this entry.</div>';
		}
		if (res.Aggregate != null) {
			var judges = parseInt(res.JudgeCount) || 0;
			out += '<div class="as-er-summary"><span><i class="fas fa-star"></i> Final score ' + esc(two(res.Aggregate)) + '</span>'
				+ '<span><i class="fas fa-gavel"></i> ' + judges + (judges === 1 ? ' judge' : ' judges') + '</span></div>';
		}
		var scores = res.CriterionScores || [];
		if (scores.length) {
			out += '<div class="as-er-section-title"><i class="fas fa-list-ol"></i> Score by criterion</div>';
			out += '<table class="as-er-score-table"><tbody>';
			scores.forEach(function(s) {
				out += '<tr><td>' + esc(s.Name || 'Criterion') + '</td><td class="as-er-num">' + (s.Average == null ? '&mdash;' : esc(two(s.Average))) + '</td></tr>';
			});
			out += '</tbody></table>';
		}
		// One judge's scores are the scores above, so only list them when there are several.
		var perJudge = res.JudgeScores || [];
		if (perJudge.length > 1) {
			out += '<div class="as-er-section-title"><i class="fas fa-gavel"></i> Each judge</div>';
			perJudge.forEach(function(j) {
				out += '<div class="as-er-judge">' + esc(j.Judge) + (j.Partial ? ' (unfinished, not counted)' : '') + '</div><table class="as-er-score-table"><tbody>';
				(j.Criteria || []).forEach(function(c) {
					out += '<tr><td>' + esc(c.Name) + '</td><td class="as-er-num">' + esc(two(c.Score)) + '</td></tr>';
				});
				out += '</tbody></table>';
			});
		}
		var feedback = res.Feedback || [];
		if (feedback.length) {
			out += '<div class="as-er-section-title"><i class="fas fa-comment-dots"></i> Feedback</div>';
			feedback.forEach(function(f) {
				out += '<div class="as-er-judge">' + esc(f.Judge) + '</div>';
				(f.Feedback || []).forEach(function(n) {
					out += '<div class="as-er-feedback"><b>' + esc(n.CriterionName || '') + '</b>' + esc(n.Feedback || '') + '</div>';
				});
			});
		}
		if (res.Mode !== 'scores' && !hasFeedback) out += '<div class="as-er-empty">The judges left no written feedback on this entry.</div>';
		return out;
	}

	return {
		html: render,
		label: { scores: 'View scores', feedback: 'View feedback', scores_feedback: 'View scores &amp; feedback' }
	};
})();
