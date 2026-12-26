/*
 * Ironman (king of the hill): the pure logic of the Run view's pad (a tile per fighter on
 * each ring: one tap, or the fighter's number + Enter, records who won). No DOM. Loaded by
 * Tournametnew_index.tpl as window.TnIronman; tests/js/tournament-ironman.test.js loads it
 * with require().
 *
 * Fights are match rows as GetMatches returns them (Order, MatchId or _fightId for a row
 * this screen added before the refetch, RingNumber, Participant1Id = winner, Result '1-wins').
 * No loser is recorded: an ironman tracks wins and streaks only (a Participant2Id stored by
 * an older version is ignored).
 */
(function (root, factory) {
	var api = factory();
	if (typeof module === 'object' && module.exports) module.exports = api;
	else root.TnIronman = api;
})(typeof window !== 'undefined' ? window : this, function () {
	'use strict';

	var int = function (v) { return parseInt(v, 10) || 0; };
	var ringOf = function (m) { return int(m.RingNumber) || 1; };
	var idOf = function (m) { return int(m._fightId || m.MatchId); };

	function winnerOf(m) {
		switch (String(m.Result || '')) {
			case '1-wins': case '2-forfeits': case '2-is-disqualified': case '2-is-bye': return int(m.Participant1Id);
			case '2-wins': case 'forfeit': case 'disqualified':
			case '1-forfeits': case '1-is-disqualified': case '1-is-bye': return int(m.Participant2Id);
			default: return 0;
		}
	}

	function isFight(m) {
		return !!(m && m.Result && !(m.Voided && m.Voided !== '0'));
	}

	// Fights in recorded order (Order, then id), as the server replays them.
	function ordered(matches) {
		return (matches || []).filter(isFight).slice().sort(function (a, b) {
			return (int(a.Order) - int(b.Order)) || (idOf(a) - idOf(b));
		});
	}

	/**
	 * Replays the fights with the server's rules (class.Tournament ironmanReplay): a win adds to
	 * the winner's wins and current streak (best streak follows); a different winner on a ring
	 * dethrones its holder, whose current streak ends. Status changes (statusLog:
	 * [{AfterId, ParticipantId, Out}] in the order they happened) apply once every fight with
	 * a match id up to AfterId is replayed: a fighter who is out leaves the ring they hold and
	 * their current streak ends (the best stays); back Active they hold nothing until they win
	 * a ring again. A fight won by a fighter out at that point counts, then they leave the ring.
	 * A fighter who wins on another ring no longer holds the old one.
	 * outNow: ids of fighters withdrawn / disqualified now. A fighter out before the log begins
	 * (their first logged change is a return, or nothing is logged and they are out now:
	 * withdrawn before the start or before the last Erase) is out from the first fight.
	 * Returns { wins, streak, maxStreak: {pid: n}, kings: {ring: pid} }.
	 */
	function replay(matches, statusLog, outNow) {
		// In the order they happened (an undo can leave a later change with a lower AfterId).
		var log = (statusLog || []).map(function (v) {
			return [int(v.AfterId), int(v.ParticipantId), int(v.Out)];
		});
		var vi = 0;
		var wins = {}, streak = {}, maxStreak = {}, kings = {}, out = {};
		var first = {};
		log.forEach(function (e) { if (!(e[1] in first)) first[e[1]] = e[2]; });
		Object.keys(first).forEach(function (p) { if (first[p] === 0) out[p] = true; });
		(outNow || []).forEach(function (p) { p = int(p); if (p && !(p in first)) out[p] = true; });
		var leave = function (pid) {
			for (var r in kings) if (kings[r] === pid) delete kings[r];
			if (streak[pid]) streak[pid] = 0;
		};
		var applyLog = function (beforeId) {
			while (vi < log.length && (beforeId === null || log[vi][0] < beforeId)) {
				var e = log[vi++];
				if (e[2]) { out[e[1]] = true; leave(e[1]); } else delete out[e[1]];
			}
		};
		ordered(matches).forEach(function (m) {
			// A row this screen added before the refetch has no id yet: it is the newest fight.
			applyLog(idOf(m) || Infinity);
			var w = winnerOf(m);
			if (!w) return;
			var ring = ringOf(m);
			var holder = kings[ring] || 0;
			Object.keys(kings).forEach(function (r) {
				if (kings[r] === w && int(r) !== ring) delete kings[r];
			});
			wins[w] = (wins[w] || 0) + 1;
			streak[w] = (streak[w] || 0) + 1;
			if (!maxStreak[w] || streak[w] > maxStreak[w]) maxStreak[w] = streak[w];
			if (holder && holder !== w) streak[holder] = 0;
			kings[ring] = w;
			if (out[w]) leave(w);
		});
		applyLog(null);
		return { wins: wins, streak: streak, maxStreak: maxStreak, kings: kings };
	}

	// The ring's latest fight as this screen shows it: [fight number, match id] (0 = none).
	function ringLastFight(matches, ring) {
		var last = 0, lastId = 0;
		(matches || []).forEach(function (m) {
			if (ringOf(m) !== ring || !isFight(m)) return;
			var o = int(m.Order), id = idOf(m);
			if (o > last || (o === last && id > lastId)) { last = o; lastId = id; }
		});
		return [last, lastId];
	}

	/**
	 * A fight whose reply was lost may be retried with the same ActionId (the server then
	 * answers "already saved" instead of saving it twice) only while its ring still looks
	 * as it did when it was sent and within 10 minutes. Once the ring shows a newer fight
	 * (that one landed and the screen shows it, or another scorer recorded), a tap is a new
	 * fight: reusing the id would make the server discard a real win as a duplicate.
	 */
	var RETRY_MS = 600000;
	function retryStillValid(pend, ringLast, now) {
		return !!pend && (now - pend.t) < RETRY_MS && pend.last === ringLast[0] && pend.lastId === ringLast[1];
	}

	/**
	 * A save whose reply was lost did land when the ring has moved on by exactly one fight
	 * since the fight it carried (pend.lastId), won by its winner. A re-tap of that winner is
	 * then the same save retried (same ActionId: the server answers "already saved"); a
	 * genuine second defence costs one more tap.
	 */
	function retryLanded(pend, matches, ring) {
		if (!pend) return false;
		var newer = (matches || []).filter(function (m) {
			return isFight(m) && ringOf(m) === int(ring) && idOf(m) > int(pend.lastId);
		});
		return newer.length === 1 && winnerOf(newer[0]) === int(pend.winnerId);
	}

	/**
	 * The fighter a typed number names, or why it cannot be recorded on this ring.
	 * ctx: { ring, numbers: {number: pid}, statusOf(pid) -> '' | 'withdrawn' | ...,
	 *        ringHeldBy(pid) -> ring the fighter holds (0 = none) }.
	 * Returns { num, pid } or { err }.
	 */
	function typedWinner(typed, ctx) {
		typed = String(typed == null ? '' : typed).trim();
		if (typed === '') return { err: 'Type the winner’s number, then Enter' };
		if (!/^\d+$/.test(typed)) return { err: '“' + typed + '” is not a fighter number' };
		var num = parseInt(typed, 10);
		var pid = num ? int(ctx.numbers[num]) : 0;
		if (!pid) return { err: 'No fighter #' + num };
		var st = ctx.statusOf ? String(ctx.statusOf(pid) || '') : '';
		if (st) return { err: 'Fighter #' + num + ' is ' + st + ': set them back to Active to record their fights' };
		var held = ctx.ringHeldBy ? int(ctx.ringHeldBy(pid)) : 0;
		if (held && held !== int(ctx.ring)) return { err: 'Fighter #' + num + ' is King of Ring ' + held };
		return { num: num, pid: pid };
	}

	/**
	 * The pad's recorder. Every tap is taken at once (nothing on the pad is disabled while a
	 * save is in flight): it waits behind the ring's save in flight, if any, and is sent when
	 * that one has answered, so it carries the ring as that save left it and is never refused
	 * as "another scorer recorded". Rings never wait for each other.
	 * After a lost reply (timeout / network) the next save on that ring first reloads the ring
	 * (opts.reload), so it carries the ring as the server has it whether or not the lost one
	 * landed.
	 * record(opts): opts = { key (bracket_ring), send() -> Promise<reply>, reload() -> Promise,
	 *   onDone(reply), onLost(err) }. Resolves 'ok' | 'refused' | 'lost'; never rejects.
	 * bounce(key, pid, now): true for a second tap on the same tile of the same ring within
	 *   BOUNCE_MS of the last tap that counted (a finger bounce). An ignored tap does not
	 *   stretch the window, so a scorer tapping a defending holder twice a second still records
	 *   every fight.
	 */
	var BOUNCE_MS = 300;
	function createPad() {
		var rings = {};
		var lastTap = {};
		var safe = function (fn, arg) { try { if (fn) fn(arg); } catch (e) { if (typeof console !== 'undefined') console.warn('[tn] ironman pad', e); } };
		function record(opts) {
			var q = rings[opts.key] || (rings[opts.key] = { tail: Promise.resolve('ok') });
			var run = q.tail.then(function (prev) {
				var first = (prev === 'lost' && opts.reload)
					? Promise.resolve().then(opts.reload).catch(function () {})
					: Promise.resolve();
				return first.then(opts.send).then(function (d) {
					safe(opts.onDone, d);
					return (d && d.status === 0) ? 'ok' : 'refused';
				}, function (err) {
					safe(opts.onLost, err);
					return 'lost';
				});
			});
			q.tail = run;
			return run;
		}
		function bounce(key, pid, now) {
			var l = lastTap[key];
			if (l && l.pid === pid && (now - l.t) < BOUNCE_MS) return true;
			lastTap[key] = { pid: pid, t: now };
			return false;
		}
		return { record: record, bounce: bounce };
	}

	return {
		winnerOf: winnerOf,
		replay: replay,
		ringLastFight: ringLastFight,
		retryStillValid: retryStillValid,
		retryLanded: retryLanded,
		RETRY_MS: RETRY_MS,
		typedWinner: typedWinner,
		BOUNCE_MS: BOUNCE_MS,
		createPad: createPad
	};
});
