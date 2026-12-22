/*
 * Paragon hero animations: one short scene per Paragon class, played across the
 * player profile header. Someone with several Paragons gets one at random per visit. Everything is drawn procedurally on two canvases, one
 * behind the hero's text and one in front of it, and both are removed when the
 * show ends.
 *
 *   ParagonFX.play(heroElement, ['wizard', 'archer'], { delay: 3000 })
 *
 * A scene is a function (S) => { dur, dim, step(dt, t), draw(t) }. S gives it the
 * stage: size, contexts, portrait position, the open space between the name and
 * the buttons, and a particle pool. Time only moves in fixed steps and randomness
 * is seeded, so any moment of a scene can be reproduced exactly (see mount()).
 */
(function (root) {
	'use strict';

	var TAU = Math.PI * 2, STEP = 1 / 60;

	/* ---------- maths ---------- */
	function clamp(v, a, b) { return v < a ? a : v > b ? b : v; }
	function lerp(a, b, t) { return a + (b - a) * t; }
	function seg(t, a, b) { return clamp((t - a) / (b - a), 0, 1); }
	function smooth(t, a, b) { var x = seg(t, a, b); return x * x * (3 - 2 * x); }
	function out3(x) { x = 1 - x; return 1 - x * x * x; }
	function in3(x) { return x * x * x; }
	function outBack(x) { var c = 1.9; x -= 1; return 1 + (c + 1) * x * x * x + c * x * x; }
	/** 0 -> 1 over a..b, holds, then 1 -> 0 over c..d. */
	function env(t, a, b, c, d) { return smooth(t, a, b) * (1 - smooth(t, c, d)); }
	function mulberry(seed) {
		return function () {
			seed = (seed + 0x6D2B79F5) | 0;
			var t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
			t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
			return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
		};
	}
	/** Smooth 1-D noise, about -1..1. */
	function wob(x, s) { return (Math.sin(x * 1.7 + s) + Math.sin(x * 2.9 + s * 2.3) * 0.6 + Math.sin(x * 5.3 + s * 4.1) * 0.3) / 1.9; }

	/* ---------- drawing helpers ---------- */
	function rgba(c, a) { return 'rgba(' + c + ',' + a + ')'; }
	var sprites = {};
	/** A cached soft round light, so glows never need shadowBlur. */
	function sprite(c) {
		if (sprites[c]) return sprites[c];
		var s = document.createElement('canvas'); s.width = s.height = 128;
		var g = s.getContext('2d'), r = g.createRadialGradient(64, 64, 0, 64, 64, 64);
		r.addColorStop(0, rgba(c, 1)); r.addColorStop(0.22, rgba(c, 0.55)); r.addColorStop(0.5, rgba(c, 0.17)); r.addColorStop(1, rgba(c, 0));
		g.fillStyle = r; g.fillRect(0, 0, 128, 128);
		return (sprites[c] = s);
	}
	function glow(g, x, y, r, c, a, ry) {
		if (a <= 0.004 || r <= 0) return;
		var ga = g.globalAlpha; ry = ry || r;
		g.globalAlpha = ga * Math.min(1, a); g.drawImage(sprite(c), x - r, y - ry, r * 2, ry * 2); g.globalAlpha = ga;
	}
	function lin(g, x0, y0, x1, y1, stops) {
		var l = g.createLinearGradient(x0, y0, x1, y1);
		for (var i = 0; i < stops.length; i += 2) l.addColorStop(stops[i], stops[i + 1]);
		return l;
	}
	function trace(g, pts, n) {
		g.beginPath(); g.moveTo(pts[0][0], pts[0][1]);
		n = n || pts.length;
		for (var i = 1; i < n; i++) g.lineTo(pts[i][0], pts[i][1]);
	}
	/** Four-pointed glint. */
	function glint(g, x, y, r, a, c) {
		if (a <= 0.01) return;
		g.save(); g.globalCompositeOperation = 'lighter'; glow(g, x, y, r * 0.9, c || '255,255,255', a * 0.8);
		g.globalAlpha *= a; g.fillStyle = '#fff'; g.translate(x, y); g.beginPath();
		for (var i = 0; i < 4; i++) { var k = i * TAU / 4, m = k + TAU / 8, R = i % 2 ? r : r * 1.35; g.lineTo(Math.cos(k) * R, Math.sin(k) * R); g.lineTo(Math.cos(m) * r * 0.09, Math.sin(m) * r * 0.09); }
		g.closePath(); g.fill(); g.restore();
	}
	/** Leaf pointing along +x from the origin. */
	function leafShape(g, l, w) {
		g.beginPath(); g.moveTo(0, 0); g.bezierCurveTo(l * 0.22, -w, l * 0.7, -w * 0.85, l, 0); g.bezierCurveTo(l * 0.7, w * 0.6, l * 0.22, w * 0.8, 0, 0);
	}
	var leaves = {};
	function leafSprite(hue, light) {
		hue = Math.round(hue / 6) * 6; light = Math.round(light / 3) * 3; var key = hue + '/' + light; if (leaves[key]) return leaves[key];
		var c = document.createElement('canvas'), g = c.getContext('2d'), l = 100, w = 36, i; c.width = 104; c.height = 80; g.translate(1, 40);
		leafShape(g, l, w); g.fillStyle = lin(g, 0, -w, 0, w, [0, 'hsl(' + (hue - 14) + ',62%,' + (light + 17) + '%)', 0.5, 'hsl(' + hue + ',58%,' + light + '%)', 0.51, 'hsl(' + (hue + 8) + ',60%,' + (light - 8) + '%)', 1, 'hsl(' + (hue + 14) + ',62%,' + (light - 13) + '%)']); g.fill();
		g.strokeStyle = 'hsla(' + (hue - 20) + ',70%,' + (light + 32) + '%,.55)'; g.lineWidth = 2.5; g.beginPath(); g.moveTo(0, 0); g.quadraticCurveTo(l * 0.5, -w * 0.1, l * 0.94, 0);
		for (i = 1; i < 4; i++) { var q = l * (0.18 + i * 0.17); g.moveTo(q, -w * 0.05); g.lineTo(q + l * 0.12, -w * 0.45); g.moveTo(q, 0); g.lineTo(q + l * 0.12, w * 0.36); }
		g.stroke(); return (leaves[key] = c);
	}
	function leaf(g, x, y, ang, l, hue, light, a) {
		if (l < 0.5) return; var k = l / 100;
		g.save(); g.translate(x, y); g.rotate(ang); g.globalAlpha *= a == null ? 1 : a; g.drawImage(leafSprite(hue, light), -k, -40 * k, 104 * k, 80 * k); g.restore();
	}


	/* ---------- particles ---------- */
	function Pool() { this.a = []; }
	Pool.prototype.add = function (p) { p.age = -(p.wait || 0); p.max = p.life; this.a.push(p); return p; };
	Pool.prototype.step = function (dt) {
		for (var i = this.a.length - 1; i >= 0; i--) {
			var p = this.a[i]; p.age += dt; if (p.age < 0) continue;
			if (p.age > p.life) { this.a[i] = this.a[this.a.length - 1]; this.a.pop(); continue; }
			var k = Math.exp(-(p.drag || 0) * dt);
			p.vx = (p.vx || 0) * k; p.vy = (p.vy || 0) * k + (p.g || 0) * dt;
			if (p.sway) p.vx += Math.cos(p.age * p.swf + p.ph) * p.sway * dt;
			p.x += p.vx * dt; p.y += p.vy * dt; p.rot = (p.rot || 0) + (p.vr || 0) * dt;
			if (p.floor && p.y > p.floor && p.vy > 0) { p.y = p.floor; p.vy *= -0.38; p.vx *= 0.6; p.vr = (p.vr || 0) * 0.5; }
		}
	};
	Pool.prototype.draw = function (g, layer) {
		for (var i = 0; i < this.a.length; i++) {
			var p = this.a[i]; if (p.age < 0 || (p.layer || 0) !== (layer || 0)) continue;
			var q = p.age / p.life, a = (p.alpha == null ? 1 : p.alpha) * Math.min(1, p.age / (p.fadeIn || 0.02)) * (1 - Math.pow(q, p.hold || 2));
			g.save(); KIND[p.kind](g, p, q, a); g.restore();
		}
	};
	var KIND = {
		spark: function (g, p, q, a) {
			g.globalCompositeOperation = 'lighter'; var k = p.len || 0.03;
			g.lineCap = 'round'; g.strokeStyle = rgba(p.c, a); g.lineWidth = p.size * (1 - q * 0.6);
			g.beginPath(); g.moveTo(p.x, p.y); g.lineTo(p.x - p.vx * k, p.y - p.vy * k); g.stroke();
			g.strokeStyle = rgba('255,255,255', a * 0.8); g.lineWidth *= 0.45; g.stroke(); glow(g, p.x, p.y, p.size * 5, p.c, a * 0.45);
		},
		glow: function (g, p, q, a) {
			g.globalCompositeOperation = 'lighter'; if (p.tw) a *= 0.6 + 0.4 * Math.sin(p.age * p.tw + (p.ph || 0));
			glow(g, p.x, p.y, p.size * 4, p.c, a * 0.75); g.fillStyle = rgba('255,255,255', a * 0.9); g.beginPath(); g.arc(p.x, p.y, p.size * 0.5, 0, TAU); g.fill();
		},
		puff: function (g, p, q, a) { if (p.light) g.globalCompositeOperation = 'lighter'; glow(g, p.x, p.y, p.size * (1 + q * (p.grow || 1)), p.c, a, p.size * (1 + q * (p.grow || 1)) * (p.flat || 1)); },
		chip: function (g, p, q, a) {
			g.globalAlpha *= a; g.translate(p.x, p.y); g.rotate(p.rot); g.scale(1, 0.55 + 0.45 * Math.cos(p.rot * 1.7)); var s = p.size;
			g.beginPath(); g.moveTo(-s, -s * 0.4); g.lineTo(s * 0.2, -s * 0.8); g.lineTo(s, s * 0.1); g.lineTo(-s * 0.1, s * 0.7); g.closePath();
			g.fillStyle = p.col; g.fill(); g.strokeStyle = p.edge || 'rgba(255,255,255,.25)'; g.lineWidth = 0.7; g.stroke();
		},
		leaf: function (g, p, q, a) { g.translate(p.x, p.y); g.rotate(p.rot); g.scale(1, 0.35 + 0.65 * Math.abs(Math.cos(p.age * 3 + (p.ph || 0)))); leaf(g, -p.size / 2, 0, 0, p.size, p.hue, p.light, a); },
		petal: function (g, p, q, a) {
			g.globalAlpha *= a; g.translate(p.x, p.y); g.rotate(p.rot); g.scale(1, 0.3 + 0.7 * Math.abs(Math.cos(p.age * 2.6 + (p.ph || 0))));
			leafShape(g, p.size, p.size * 0.48); g.fillStyle = lin(g, 0, 0, p.size, 0, [0, p.c2 || '#fff', 1, p.col]); g.fill();
		},
		plume: function (g, p, q, a) { g.translate(p.x, p.y); g.rotate(p.rot + Math.sin(p.age * 2.2 + (p.ph || 0)) * 0.6); g.globalAlpha *= a; feather(g, 0, 0, 0, p.size, p.size * 0.17, p.pal, 0.35); }
	};

	/* ---------- scenes ---------- */
	var SCENES = {};

	/* Jagged path by midpoint displacement. */
	function jag(rnd, x0, y0, x1, y1, amp, depth) {
		var pts = [[x0, y0], [x1, y1]];
		for (var d = 0; d < depth; d++) {
			var n = [pts[0]];
			for (var i = 1; i < pts.length; i++) {
				var a = pts[i - 1], b = pts[i], dx = b[0] - a[0], dy = b[1] - a[1], L = Math.hypot(dx, dy) || 1, o = (rnd() - 0.5) * 2 * amp;
				n.push([(a[0] + b[0]) / 2 - dy / L * o, (a[1] + b[1]) / 2 + dx / L * o], b);
			}
			pts = n; amp *= 0.52;
		}
		return pts;
	}
	function makeBolt(rnd, x0, y0, x1, y1, w, forks) {
		var L = Math.hypot(x1 - x0, y1 - y0), out = [{ p: jag(rnd, x0, y0, x1, y1, L * 0.13, 6), w: w }], m = out[0].p, ang = Math.atan2(y1 - y0, x1 - x0);
		for (var i = 0; i < forks; i++) {
			var s = m[Math.floor(m.length * (0.12 + rnd() * 0.7))], a = ang + (rnd() < 0.5 ? -1 : 1) * (0.35 + rnd() * 0.7), l = L * (0.18 + rnd() * 0.3), e = [s[0] + Math.cos(a) * l, s[1] + Math.sin(a) * l];
			var f = { p: jag(rnd, s[0], s[1], e[0], e[1], l * 0.16, 5), w: w * 0.45 }; out.push(f);
			if (rnd() < 0.6) { var s2 = f.p[16], a2 = a + (rnd() - 0.5) * 1.6; out.push({ p: jag(rnd, s2[0], s2[1], s2[0] + Math.cos(a2) * l * 0.5, s2[1] + Math.sin(a2) * l * 0.5, l * 0.08, 4), w: w * 0.22 }); }
		}
		return out;
	}
	function drawBolt(g, bolt, a, c) {
		if (a <= 0.01) return;
		g.save(); g.globalCompositeOperation = 'lighter'; g.lineJoin = 'round'; g.lineCap = 'round';
		bolt.forEach(function (b) {
			trace(g, b.p);
			g.strokeStyle = rgba(c, a * 0.10); g.lineWidth = b.w * 11; g.stroke();
			g.strokeStyle = rgba(c, a * 0.26); g.lineWidth = b.w * 4.6; g.stroke();
			g.strokeStyle = rgba(c, a * 0.85); g.lineWidth = b.w * 1.7; g.stroke();
			g.strokeStyle = rgba('255,255,255', a); g.lineWidth = b.w * 0.75; g.stroke();
		});
		g.restore();
	}

	/* WIZARD: storm clouds gather over an arcane circle, which pulls the lightning down and throws it back out. */
	SCENES.wizard = function (S) {
		var w = S.w, h = S.h, R = S.rnd, cx = S.fx, cy = h * 0.54, rad = Math.min(h * 0.37, 78), C = '120,190,255', V = '165,120,255', bolts = [], flash = 0, i;
		var puffs = []; for (i = 0; i < Math.round(w / 34); i++) puffs.push({ x: R() * w, y: -h * 0.06 + R() * h * 0.2, r: h * (0.26 + R() * 0.3), v: 8 + R() * 14, s: R() * 9 });
		var runes = []; for (i = 0; i < 12; i++) { var r = []; for (var k = 0; k < 3 + R() * 2; k++) r.push([(Math.floor(R() * 3) - 1) * 0.5, (Math.floor(R() * 3) - 1) * 0.8]); runes.push(r); }
		var hits = [[1.5, 0], [1.78, 0], [2.1, 1], [2.38, 1], [2.75, 2]], next = 0;
		function strike(kind) {
			var list = [], a, n;
			if (kind === 0) list.push([cx + (R() - 0.5) * w * 0.35, -6, cx + (R() - 0.5) * 14, cy - rad * 0.3]);
			else for (n = kind === 1 ? 2 : 7, a = R() * TAU; n--; a += TAU / (kind === 1 ? 2 : 7) + (R() - 0.5) * 0.3) { var c = Math.cos(a), s = Math.sin(a); list.push([cx + c * rad * 0.9, cy + s * rad * 0.9, cx + c * w * (kind === 1 ? 0.34 : 0.55), clamp(cy + s * h * 1.1, -10, h + 4)]); }
			list.forEach(function (q) {
				bolts.push({ q: q, age: 0, life: kind === 2 ? 0.62 : 0.4, w: kind === 2 ? 2.5 : 2.1, forks: 5, n: -1 });
				for (var j = 0; j < 9; j++) S.p.add({ kind: 'spark', x: q[2], y: q[3], vx: (R() - 0.5) * 420, vy: -R() * 260, g: 520, life: 0.35 + R() * 0.5, size: 1.4, c: C });
			});
			flash = kind === 2 ? 1 : 0.62;
			if (kind === 2) S.shake(5);
		}
		return {
			dur: 4.6, dim: 0.62, tint: '7,9,28',
			step: function (dt, t) {
				while (next < hits.length && t >= hits[next][0]) strike(hits[next++][1]);
				flash *= Math.exp(-dt * 7);
				bolts.forEach(function (b) { b.age += dt; }); bolts = bolts.filter(function (b) { return b.age < b.life; });
				if (t < 1.6 && R() < 0.75) { var a = R() * TAU, d = rad * (1.6 + R() * 2); S.p.add({ kind: 'glow', x: cx + Math.cos(a) * d, y: cy + Math.sin(a) * d * 0.7, vx: -Math.cos(a) * d * 1.25 - Math.sin(a) * d * 0.7, vy: (-Math.sin(a) * d * 1.25 + Math.cos(a) * d * 0.7) * 0.7, life: 0.75, size: 1 + R() * 1.3, c: R() < 0.5 ? C : V, fadeIn: 0.2 }); }
				if (t > 3 && t < 3.7 && R() < 0.8) { var b2 = R() * TAU; S.p.add({ kind: 'glow', x: cx + Math.cos(b2) * rad, y: cy + Math.sin(b2) * rad, vx: Math.cos(b2) * 30, vy: Math.sin(b2) * 30 - 22, life: 0.9, size: 1.2, c: C, tw: 9 }); }
			},
			draw: function (t) {
				var g = S.b, vis = env(t, 0, 0.9, 3.7, 4.5);
				puffs.forEach(function (p) { var x = ((p.x + p.v * t) % (w + p.r)) - p.r * 0.3; glow(g, x, p.y - (1 - vis) * h * 0.4, p.r * 1.5, '20,22,46', vis * 0.8, p.r * 0.85); });
				g.save(); g.globalCompositeOperation = 'lighter';
				puffs.forEach(function (p) { var x = ((p.x + p.v * t) % (w + p.r)) - p.r * 0.3; glow(g, x, p.y + p.r * 0.12, p.r, '120,140,235', vis * (0.15 + flash * 0.5 * (0.5 + 0.5 * Math.sin(p.s + t * 30))), p.r * 0.42); });
				/* arcane circle */
				var on = out3(seg(t, 0.25, 1.35)), off = 1 - smooth(t, 3.1, 3.9), pow = 0.55 + 0.45 * smooth(t, 0.9, 1.5) + flash * 0.7, a = on * off;
				if (a > 0.01) {
					var sc = 0.75 + 0.25 * on + 0.5 * smooth(t, 3.1, 3.9), r = rad * sc; g.translate(cx, cy);
					glow(g, 0, 0, r * 2.3, V, a * 0.3 * pow); glow(g, 0, 0, r * 0.9, C, a * 0.35 * pow);
					var ring = function (rr, lw, rot, p) { g.save(); g.rotate(rot); for (var z = 0; z < 2; z++) { g.strokeStyle = z ? rgba('220,240,255', a * 0.9 * pow) : rgba(C, a * 0.28 * pow); g.lineWidth = z ? lw : lw * 4.5; g.beginPath(); g.arc(0, 0, rr, 0, TAU * p); g.stroke(); } g.restore(); };
					ring(r, 1.5, t * 0.5, on); ring(r * 0.8, 1, -t * 0.7, on); ring(r * 0.34, 1.1, t * 1.4, on);
					g.save(); g.rotate(-t * 0.45); g.lineJoin = 'round';
					for (var z = 0; z < 2; z++) { g.beginPath(); var n = 7, tot = n * on; for (i = 0; i <= tot; i++) { var q = i * 3 * TAU / n; g[i ? 'lineTo' : 'moveTo'](Math.cos(q) * r * 0.8, Math.sin(q) * r * 0.8); } g.strokeStyle = z ? rgba('215,225,255', a * 0.75 * pow) : rgba(V, a * 0.3 * pow); g.lineWidth = z ? 0.9 : 4; g.stroke(); }
					g.restore(); g.save(); g.rotate(t * 0.5); g.lineCap = 'round';
					runes.forEach(function (u, j) { if (j / 12 > on) return; g.save(); g.rotate(j * TAU / 12); g.translate(0, -r * 0.9); trace(g, u.map(function (v) { return [v[0] * r * 0.09, v[1] * r * 0.075]; })); g.strokeStyle = rgba('235,245,255', a * pow * (0.6 + 0.4 * Math.sin(t * 6 + j))); g.lineWidth = 1.2; g.stroke(); g.restore(); });
					g.restore();
				}
				g.restore();
				bolts.forEach(function (b) { var n = Math.floor(b.age / 0.055); if (n !== b.n) { b.n = n; b.g = makeBolt(R, b.q[0], b.q[1], b.q[2], b.q[3], b.w, b.forks); } var q = b.age / b.life; drawBolt(g, b.g, (1 - q * q) * (n % 3 === 2 ? 0.45 : 1), C); glow(g, b.q[2], b.q[3], 46, '190,220,255', (1 - q) * 0.8); });
				S.p.draw(g);
				if (flash > 0.02) { g.fillStyle = rgba('170,195,255', flash * 0.34); g.fillRect(0, 0, w, h); }
			}
		};
	};

	/* ASSASSIN: one silent cut across the header. A beat later it opens, and poison bleeds out of it. */
	SCENES.assassin = function (S) {
		var w = S.w, h = S.h, R = S.rnd, x0 = Math.min(S.free0 - 10, w * 0.4), x1 = w + 6, G = '150,255,60', drips = [], drops = [], pud = 0, i;
		function cut(u) { return [lerp(x0, x1, u), lerp(h * 0.37, h * 0.13, u) - Math.sin(u * Math.PI) * h * 0.05]; }
		var n = Math.max(9, Math.round((x1 - x0) / 27));
		for (i = 0; i < n; i++) { var u = clamp((i + 0.5 + (R() - 0.5) * 0.75) / n, 0.03, 0.99), run = R() < 0.4; drips.push({ u: u, at: 0.85 + Math.abs(u - 0.5) * 0.9 + R() * 0.55, wd: 2.6 + R() * 4.2, run: run, len: run ? h : h * (0.1 + R() * 0.42), dur: run ? 1.5 + R() * 1.1 : 1.4 + R(), s: R() * 9, shed: run ? 9 : 1.9 + R() * 1.6, L: 0 }); }
		function splash(x, v) { pud = Math.min(1, pud + 0.07); for (var k = 0; k < 7; k++) S.p.add({ kind: 'puff', x: x, y: h - 5, vx: (R() - 0.5) * 150 * v, vy: -(50 + R() * 120) * v, g: 520, life: 0.5, size: 2.4 + R() * 2.4, grow: 0, c: '140,240,50', hold: 6 }); }
		return {
			dur: 5.4, dim: 0.55, tint: '4,12,8',
			step: function (dt, t) {
				drips.forEach(function (d) {
					var y = cut(d.u)[1], q = seg(t, d.at, d.at + d.dur); /* thick liquid: hangs, gives way, hangs again */
					var e = d.run ? Math.pow(q, 2.1) : out3(q) * (0.94 + 0.06 * Math.sin(t * 3 + d.s)); d.L = Math.min(e * d.len, h - y - 3);
					if (d.run && !d.hit && d.L > h - y - 8) { d.hit = 1; splash(cut(d.u)[0], 1); }
					if (!d.run && t > d.shed && t < 4.2) { d.shed = t + 1.1 + R(); drops.push({ x: cut(d.u)[0] + wob(d.L * 0.05, d.s) * 2, y: y + d.L + d.wd, v: 12, r: d.wd * 0.8 }); d.pull = 1; }
					d.pull = (d.pull || 0) * Math.exp(-dt * 4);
				});
				drops = drops.filter(function (o) { o.v += 640 * dt; o.y += o.v * dt; if (o.y > h - 4) { splash(o.x, 0.8); return false; } return true; });
				if (t > 0.9 && t < 4.4) pud = Math.min(1, pud + dt * 0.22);
				if (t > 1.6 && t < 4.4 && R() < 0.2) S.p.add({ kind: 'puff', x: lerp(x0, w, R()), y: h * (0.75 + R() * 0.25), vx: (R() - 0.5) * 14, vy: -14 - R() * 20, life: 1.7, size: 16 + R() * 22, grow: 1.3, c: '70,190,60', alpha: 0.2, fadeIn: 0.5, light: 1, hold: 1 });
				if (t > 1.8 && t < 4.4 && R() < 0.14) S.p.add({ kind: 'glow', x: lerp(x0, w, R()), y: h - 6, vx: 0, vy: -26 - R() * 30, sway: 40, swf: 4, ph: R() * 6, life: 1.3, size: 1, c: G });
			},
			draw: function (t) {
				var g = S.b, vis = 1 - smooth(t, 4.5, 5.3), op = out3(seg(t, 0.62, 1.25)) * vis, k, p, q;
				/* the blow */
				var hd = seg(t, 0.12, 0.34), tl = seg(t, 0.2, 0.52), f = S.f;
				if (tl < 1 && hd > 0) {
					f.save(); f.lineCap = 'butt';
					for (k = 0; k < 26; k++) { q = k / 25; p = lerp(tl, hd, q); var p2 = lerp(tl, hd, Math.min(1, q + 0.045)), A = cut(p), B = cut(p2); f.strokeStyle = rgba('210,255,225', q * 0.95); f.lineWidth = 0.6 + Math.sin(q * Math.PI * 0.8) * 5; f.beginPath(); f.moveTo(A[0], A[1]); f.lineTo(B[0], B[1]); f.stroke(); }
					p = cut(hd); f.restore(); if (hd < 1) glint(f, p[0], p[1], 26, 1, '180,255,200');
				}
				if (t > 0.3) { g.save(); g.globalAlpha = vis; g.strokeStyle = 'rgba(0,8,4,.85)'; g.lineWidth = 2; g.beginPath(); for (k = 0; k <= 30; k++) { p = cut(k / 30 * hd); g[k ? 'lineTo' : 'moveTo'](p[0], p[1]); } g.stroke(); g.strokeStyle = 'rgba(200,255,210,.35)'; g.lineWidth = 0.7; g.translate(0, -1.4); g.stroke(); g.restore(); }
				if (op <= 0) return;
				g.save(); g.globalAlpha = vis;
				g.globalCompositeOperation = 'lighter'; for (k = 0; k < 9; k++) { p = cut((k + 0.5) / 9); glow(g, p[0], p[1], h * 0.34, '60,190,40', op * 0.2); }
				drips.forEach(function (d) { var c = cut(d.u); if (d.L > 3) glow(g, c[0], c[1] + d.L, d.wd * 5.5, '90,230,50', 0.34); }); g.globalCompositeOperation = 'source-over';
				/* wound + drips + puddle are one body of liquid, so they are one path */
				function body(grow) {
					g.beginPath();
					for (k = 0; k <= 60; k++) { p = cut(k / 60); q = Math.sin(k / 60 * Math.PI) * (5 + wob(k * 0.8, 2) * 1.5) * op + grow; g[k ? 'lineTo' : 'moveTo'](p[0], p[1] - q * 0.55); }
					for (k = 60; k >= 0; k--) { p = cut(k / 60); q = Math.sin(k / 60 * Math.PI) * (6 + wob(k * 1.1, 5) * 1.6) * op + grow; g.lineTo(p[0], p[1] + q * 0.7); }
					g.closePath();
					drips.forEach(function (d) {
						if (d.L < 1.5) return;
						var c = cut(d.u), x = c[0], y = c[1], L = d.L, m = Math.min(1, L / 24), wd = d.wd + grow, r = wd * (1.05 + 0.25 * m) * (1 - d.pull * 0.3), nk = wd * lerp(0.95, 0.5, m), fl = wd * 2.7, dx = wob(L * 0.05, d.s) * 2, yb = y + L;
						g.moveTo(x - fl, y - 1); g.bezierCurveTo(x - nk, y + 3, x - nk, y + Math.min(L * 0.3, 16), x - nk + dx * 0.4, y + L * 0.5); g.quadraticCurveTo(x - nk + dx, yb - r * 1.9, x - r + dx, yb);
						g.arc(x + dx, yb, r, Math.PI, 0, true); g.quadraticCurveTo(x + nk + dx, yb - r * 1.9, x + nk + dx * 0.4, y + L * 0.5); g.bezierCurveTo(x + nk, y + Math.min(L * 0.3, 16), x + nk, y + 3, x + fl, y - 1); g.closePath();
					});
					drops.forEach(function (o) { var s = clamp(o.v / 260, 0, 1.4), r = o.r + grow; g.moveTo(o.x, o.y - r * (1.2 + s * 1.6)); g.bezierCurveTo(o.x + r * 0.5, o.y - r, o.x + r, o.y - r * 0.4, o.x + r, o.y); g.arc(o.x, o.y, r, 0, Math.PI); g.bezierCurveTo(o.x - r, o.y - r * 0.4, o.x - r * 0.5, o.y - r, o.x, o.y - r * (1.2 + s * 1.6)); g.closePath(); });
					if (pud > 0.02) { g.moveTo(x0 - 40, h + 4); for (k = 0; k <= 50; k++) { q = k / 50; g.lineTo(lerp(x0 - 40, w + 8, q), h - pud * (7 + wob(q * 11 + t * 0.9, 1) * 2.6) * smooth(q, 0, 0.14)+ 1 - grow); } g.lineTo(w + 8, h + 4); g.closePath(); }
				}
				body(1.3); g.fillStyle = 'rgba(2,30,8,.75)'; g.fill('nonzero');
				body(0); g.fillStyle = lin(g, 0, h * 0.1, 0, h, [0, '#c8ff4a', 0.28, '#7ee81f', 0.62, '#2fae22', 1, '#0d6b25']); g.fill('nonzero');
				/* wet highlights */
				g.lineCap = 'round';
				drips.forEach(function (d) { if (d.L < 7) return; var c = cut(d.u), dx = wob(d.L * 0.05, d.s) * 2; g.strokeStyle = 'rgba(244,255,200,.75)'; g.lineWidth = Math.max(0.8, d.wd * 0.24); g.beginPath(); g.moveTo(c[0] - d.wd * 0.3, c[1] + 5); g.quadraticCurveTo(c[0] - d.wd * 0.26 + dx * 0.4, c[1] + d.L * 0.5, c[0] - d.wd * 0.4 + dx, c[1] + d.L - d.wd * 0.6); g.stroke(); g.fillStyle = 'rgba(255,255,240,.95)'; g.beginPath(); g.ellipse(c[0] - d.wd * 0.38 + dx, c[1] + d.L - d.wd * 0.1, d.wd * 0.24, d.wd * 0.42, 0.4, 0, TAU); g.fill(); });
				g.strokeStyle = 'rgba(245,255,190,.8)'; g.lineWidth = 1; g.beginPath(); for (k = 4; k <= 56; k++) { p = cut(k / 60); g[k > 4 ? 'lineTo' : 'moveTo'](p[0], p[1] - Math.sin(k / 60 * Math.PI) * 1.4 * op); } g.stroke();
				if (pud > 0.1) { g.strokeStyle = 'rgba(220,255,140,.55)'; g.beginPath(); for (k = 4; k <= 50; k++) { q = k / 50; g[k > 4 ? 'lineTo' : 'moveTo'](lerp(x0 - 40, w + 8, q), h - pud * (7 + wob(q * 11 + t * 0.9, 1) * 2.6) * smooth(q, 0, 0.14) + 1); } g.stroke(); }
				S.p.draw(g); g.restore();
			}
		};
	};

	/* HEALER: a shaft of light finds the portrait, then a wave of warmth rolls out across the header and flowers in its wake. */
	SCENES.healer = function (S) {
		var w = S.w, h = S.h, R = S.rnd, a = S.av, gold = '255,214,130', rose = '255,140,160', shafts = [], buds = [], i;
		for (i = 0; i < 9; i++) shafts.push({ o: (i - 4) / 4, w: 0.18 + R() * 0.3, s: R() * 9, a: 0.35 + R() * 0.65 });
		var N = Math.round(w / 26); for (i = 0; i < N; i++) { var x = a.x + a.r + (w - a.x - a.r) * ((i + R()) / N); var y = 0, tries = 0, rr = 7 + R() * 11; do y = h * (0.12 + R() * 0.8); while (++tries < 25 && buds.some(function (b) { return Math.hypot(b.x - x, b.y - y) < b.r + rr + 7; })); if (tries < 25) buds.push({ x: x, y: y, r: rr, dim: x < S.free0 - 14 ? 0.45 : 1, s: R() * 6, n: 5, c: R() < 0.55 ? rose : gold }); }
		function wave(t) { return a.x + (w * 1.15 - a.x) * smooth(t, 1.5, 3.1); }
		return {
			dur: 5.2, dim: 0.42, tint: '30,14,22',
			step: function (dt, t) {
				if (t > 0.5 && t < 4 && R() < 0.65) { var q = (R() - 0.5) * 2; S.p.add({ kind: 'glow', x: a.x + q * a.r * 1.7, y: a.y + a.r * (0.3 + R() * 0.8), vx: q * 8, vy: -28 - R() * 46, sway: 40, swf: 3, ph: R() * 6, life: 1.5, size: 0.9 + R() * 1.5, c: R() < 0.3 ? rose : gold, tw: 7, fadeIn: 0.3, layer: R() < 0.35 ? 1 : 0 }); }
				if (t > 1.5 && t < 3.1) for (var k = 0; k < 2; k++) S.p.add({ kind: 'glow', x: wave(t) - R() * 40, y: R() * h, vx: 30 + R() * 60, vy: (R() - 0.7) * 40, drag: 1.4, life: 1.1 + R(), size: 0.8 + R() * 1.4, c: R() < 0.4 ? rose : gold, tw: 9, ph: R() * 6 });
			},
			draw: function (t) {
				var g = S.b, on = out3(seg(t, 0.1, 1)), vis = on * (1 - smooth(t, 3.9, 5)), br = 1 + 0.12 * Math.sin(t * 2.4), k;
				g.save(); g.globalCompositeOperation = 'lighter';
				/* volumetric shafts, wider at the bottom, drifting independently */
				var foot = lerp(-h * 0.2, h * 1.08, on);
				shafts.forEach(function (s) {
					var sw = Math.sin(t * 0.7 + s.s) * 9, tx = a.x + s.o * a.r * 0.75 + w * 0.02 + sw * 0.4, bx = a.x + s.o * a.r * 1.55 + sw, wd = a.r * s.w, al = vis * s.a * 0.3 * (0.75 + 0.25 * Math.sin(t * 1.7 + s.s * 3));
					g.fillStyle = lin(g, 0, 0, 0, foot, [0, rgba('255,250,228', al), 0.6, rgba(gold, al * 0.75), 1, rgba(gold, 0)]);
					g.beginPath(); g.moveTo(tx - wd * 0.5, -4); g.lineTo(tx + wd * 0.5, -4); g.lineTo(bx + wd * 1.4, foot); g.lineTo(bx - wd * 1.4, foot); g.fill();
				});
				glow(g, a.x, -h * 0.05, a.r * 2.6, '255,246,215', vis * 0.75, h * 0.5); glow(g, a.x, a.y, a.r * 2.6 * br, gold, vis * 0.55); glow(g, a.x, a.y + a.r, a.r * 2.2, '255,245,220', vis * 0.5, a.r * 0.5);
				/* rings: the light landing */
				for (k = 0; k < 4; k++) { var q = seg(t, 0.95 + k * 0.42, 2.7 + k * 0.42); if (q > 0 && q < 1) { var rr = a.r * (1 + out3(q) * 3.4); g.lineWidth = 9 * (1 - q); g.strokeStyle = rgba(k % 2 ? rose : gold, (1 - q) * 0.22); g.beginPath(); g.arc(a.x, a.y, rr, 0, TAU); g.stroke(); g.lineWidth = 1.6 * (1 - q) + 0.3; g.strokeStyle = rgba('255,250,232', (1 - q) * 0.9); g.stroke(); } }
				/* the wave */
				var wx = wave(t), wa = env(t, 1.45, 1.8, 2.7, 3.15); if (wa > 0) { var W1 = wx - a.x + 26, wg = g.createRadialGradient(a.x, a.y, Math.max(1, W1 - w * 0.24), a.x, a.y, Math.max(2, W1)); wg.addColorStop(0, rgba(rose, 0)); wg.addColorStop(0.6, rgba(rose, wa * 0.16)); wg.addColorStop(0.9, rgba('255,232,185', wa * 0.42)); wg.addColorStop(1, rgba(gold, 0)); g.fillStyle = wg; g.fillRect(0, 0, w, h); }
				/* blossoms of light */
				buds.forEach(function (b) {
					var born = 1.5 + 1.6 * clamp((b.x - a.x) / (w * 1.15 - a.x), 0, 1) * 0.85 + 0.15, o = outBack(seg(t, born, born + 0.6)), fade = 1 - smooth(t, born + 1.1, born + 1.9 + b.s * 0.05); if (t < born || fade <= 0) return; fade *= b.dim;
					var y = b.y - (t - born) * 9, r = b.r * o; g.save(); g.translate(b.x, y); g.rotate(b.s + t * 0.35); glow(g, 0, 0, r * 2.8, b.c, 0.42 * fade);
					for (var m = 0; m < b.n; m++) { g.save(); g.rotate(m * TAU / b.n); g.beginPath(); g.moveTo(0, 0); g.bezierCurveTo(r * 0.3, -r * 0.62, r * 1.15, -r * 0.55, r * 0.98, -r * 0.04); g.bezierCurveTo(r * 1.15, r * 0.55, r * 0.3, r * 0.62, 0, 0); g.fillStyle = lin(g, 0, 0, r, 0, [0, rgba(b.c, 0.12 * fade), 0.55, rgba(b.c, 0.42 * fade), 1, rgba('255,250,240', 0.85 * fade)]); g.fill(); g.restore(); } g.fillStyle = rgba('255,248,214', fade); g.beginPath(); g.arc(0, 0, r * 0.17, 0, TAU); g.fill();
					g.restore();
				});
				S.p.draw(g); g.restore();
				/* over the portrait itself: a held breath of light */
				var f = S.f; f.save(); f.globalCompositeOperation = 'lighter'; glow(f, a.x, a.y - a.r * 0.3, a.r * 1.5, '255,240,205', vis * 0.2 * br + env(t, 1.2, 1.5, 1.5, 2.2) * 0.4);
				f.strokeStyle = rgba('255,240,200', vis * 0.8); f.lineWidth = 2; f.beginPath(); f.arc(a.x, a.y, a.r + 2, -Math.PI / 2 - Math.PI * on, -Math.PI / 2 + Math.PI * on); f.stroke(); f.restore(); S.p.draw(f, 1);
			}
		};
	};

	/* BARBARIAN: the pulse in your ears, then an axe out of nowhere. The header itself breaks. */
	function axe(g, L) { /* head at the origin, haft running up along -y */
		var r = L * 0.3, i;
		g.save(); g.lineJoin = 'round';
		g.fillStyle = lin(g, -L * 0.03, 0, L * 0.03, 0, [0, '#2b1709', 0.35, '#8a5a2c', 0.6, '#6b421d', 1, '#1f0f05']); g.beginPath(); g.moveTo(-L * 0.026, L * 0.13); g.lineTo(L * 0.026, L * 0.13); g.quadraticCurveTo(L * 0.04, -L * 0.5, L * 0.022, -L); g.lineTo(-L * 0.022, -L); g.quadraticCurveTo(-L * 0.008, -L * 0.5, -L * 0.026, L * 0.13); g.fill();
		g.strokeStyle = '#3a1410'; g.lineWidth = L * 0.022; for (i = 0; i < 9; i++) { var y = -L * (0.58 + i * 0.042); g.beginPath(); g.moveTo(-L * 0.025, y); g.lineTo(L * 0.03, y - L * 0.02); g.stroke(); }
		g.fillStyle = '#6d7480'; g.beginPath(); g.arc(0, -L, L * 0.035, 0, TAU); g.fill();
		for (i = -1; i < 2; i += 2) {
			g.save(); g.scale(i, 1); g.beginPath(); g.moveTo(L * 0.02, -r * 0.26); g.quadraticCurveTo(r * 0.55, -r * 0.25, r * 0.86, -r * 0.92); g.quadraticCurveTo(r * 1.42, 0, r * 0.8, r * 0.98); g.quadraticCurveTo(r * 0.5, r * 0.3, L * 0.02, r * 0.26); g.closePath();
			g.fillStyle = lin(g, 0, -r, r * 1.1, r, i > 0 ? [0, '#e8eef5', 0.3, '#8b96a5', 0.62, '#4a5361', 1, '#262c36'] : [0, '#b9c3cf', 0.4, '#5f6976', 1, '#1c2129']); g.fill(); g.strokeStyle = '#12161d'; g.lineWidth = 1; g.stroke();
			g.beginPath(); g.moveTo(r * 0.86, -r * 0.92); g.quadraticCurveTo(r * 1.42, 0, r * 0.8, r * 0.98); g.quadraticCurveTo(r * 1.16, 0, r * 0.86, -r * 0.92); g.fillStyle = 'rgba(245,250,255,.9)'; g.fill();
			g.strokeStyle = 'rgba(15,18,24,.55)'; g.lineWidth = 1.1; g.beginPath(); g.moveTo(r * 0.28, 0); g.lineTo(r * 0.62, -r * 0.3); g.lineTo(r * 0.78, 0); g.lineTo(r * 0.62, r * 0.32); g.closePath(); g.stroke(); g.restore();
		}
		g.fillStyle = lin(g, -L * 0.05, 0, L * 0.05, 0, [0, '#3b424d', 0.45, '#c6ced8', 1, '#2a3039']); g.fillRect(-L * 0.048, -r * 0.36, L * 0.096, r * 0.72); g.restore();
	}
	SCENES.barbarian = function (S) {
		var w = S.w, h = S.h, R = S.rnd, ix = S.fx, iy = h * 0.72, HIT = 1.42, hit = 0, cracks = [], i, beats = [0.1, 0.32, 0.8, 1.0], jolt = [2.15, 2.75], jn = 0;
		function crack(x, y, a, L, wd, at, depth) { /* long straight runs and hard corners, like broken stone */
			var p = [[x, y]], n = Math.max(2, Math.round(L / 30)), dir = a, turn = R() < 0.5 ? 1 : -1;
			for (var k = 0; k < n; k++) { turn = -turn; a = dir + turn * (0.12 + R() * 0.5); var l = L / n * (0.6 + R() * 0.8); x += Math.cos(a) * l; y += Math.sin(a) * l * 0.85; p.push([x + (R() - 0.5) * 3, y]); if (depth && k < n - 1 && R() < 0.42) crack(x, y, dir + turn * (0.6 + R() * 0.6), L * (0.16 + R() * 0.26), wd * 0.55, at + 0.14 * k / n, depth - 1); }
			cracks.push({ p: p, w: wd, at: at });
		}
		for (i = 0; i < 9; i++) crack(ix, iy, i / 9 * TAU + (R() - 0.5) * 0.35, (Math.abs(Math.cos(i / 9 * TAU)) * S.fw * 0.56 + h * 0.36) * (0.7 + R() * 0.45), 3.4, HIT, 2);
		function burst(k) { for (var j = 0; j < 34 * k; j++) { var a = -Math.PI * R(), v = 90 + R() * 430; S.p.add({ kind: 'chip', x: ix + (R() - 0.5) * 40, y: iy, vx: Math.cos(a) * v, vy: Math.sin(a) * v * 0.9, g: 760, life: 1.2 + R() * 0.8, size: 2 + R() * 6, rot: R() * 6, vr: (R() - 0.5) * 18, col: R() < 0.5 ? '#3a2420' : '#5d3a30', edge: 'rgba(255,120,60,.55)', floor: h - 3, hold: 5, layer: R() < 0.4 ? 1 : 0 }); if (j % 2) S.p.add({ kind: 'spark', x: ix, y: iy, vx: Math.cos(a) * v * 1.4, vy: Math.sin(a) * v * 1.2, g: 500, life: 0.4 + R() * 0.5, size: 1.6, c: '255,130,50' }); } for (j = 0; j < 12 * k; j++) S.p.add({ kind: 'puff', x: ix + (R() - 0.5) * 60, y: iy + 8, vx: (R() - 0.5) * 260, vy: -R() * 60, drag: 2.6, life: 1.5, size: 20 + R() * 22, grow: 1.4, c: '96,62,52', alpha: 0.42, hold: 1 }); }
		return {
			dur: 4.9, dim: 0.5, tint: '24,4,4',
			step: function (dt, t) {
				if (!hit && t >= HIT) { hit = 1; S.shake(15); burst(1); }
				if (jn < 2 && t >= jolt[jn]) { jn++; S.shake(8); burst(0.35); }
				if (hit && t < 4.2 && R() < 0.6) { var c = cracks[Math.floor(R() * cracks.length)], q = c.p[Math.floor(R() * c.p.length)]; S.p.add({ kind: 'glow', x: q[0], y: q[1], vx: (R() - 0.5) * 20, vy: -26 - R() * 55, sway: 50, swf: 4, ph: R() * 6, life: 1.2, size: 0.9 + R() * 1.2, c: R() < 0.6 ? '255,120,40' : '255,60,30', tw: 12 }); }
			},
			draw: function (t) {
				var g = S.b, pulse = 0, vis = 1 - smooth(t, 4, 4.8), since = t - HIT; beats.forEach(function (b) { if (t > b) pulse = Math.max(pulse, Math.exp(-(t - b) * 6)); });
				var rage = Math.max(pulse * 0.75, hit ? Math.exp(-since * 2.2) : 0); jolt.forEach(function (j) { if (t > j) rage = Math.max(rage, 0.5 * Math.exp(-(t - j) * 5)); });
				g.save(); var v = g.createRadialGradient(w / 2, h / 2, h * 0.15, w / 2, h / 2, w * 0.58); v.addColorStop(0, rgba('190,20,16', rage * 0.18)); v.addColorStop(1, rgba('205,14,14', rage * 0.85)); g.fillStyle = v; g.fillRect(0, 0, w, h);
				if (hit) {
					var step2 = 0.62 + 0.2 * out3(seg(t, jolt[0], jolt[0] + 0.12)) + 0.18 * out3(seg(t, jolt[1], jolt[1] + 0.12)), heat = (0.62 + 0.2 * Math.sin(t * 7) + rage * 0.5) * vis; g.lineJoin = 'miter'; g.lineCap = 'butt';
					cracks.forEach(function (c) { var n = Math.ceil(c.p.length * out3(seg(t, c.at, c.at + 0.22)) * step2); if (n < 2) return; trace(g, c.p, n); g.strokeStyle = rgba('10,2,2', 0.9 * vis); g.lineWidth = c.w * 3; g.stroke(); g.globalCompositeOperation = 'lighter'; g.strokeStyle = rgba('255,50,16', heat * 0.24); g.lineWidth = c.w * 5; g.stroke(); g.strokeStyle = rgba('255,96,24', heat); g.lineWidth = c.w * 1.05; g.stroke(); g.strokeStyle = rgba('255,226,150', heat * 0.9); g.lineWidth = c.w * 0.36; g.stroke(); g.globalCompositeOperation = 'source-over'; });
					g.globalCompositeOperation = 'lighter'; glow(g, ix, iy, h * 0.75, '255,96,30', heat * 0.55, h * 0.4); var rr = out3(seg(since, 0, 0.5)); if (rr < 1) { g.strokeStyle = rgba('255,190,150', (1 - rr) * 0.8); g.lineWidth = 12 * (1 - rr); g.beginPath(); g.ellipse(ix, iy, rr * w * 0.4, rr * h * 0.55, 0, 0, TAU); g.stroke(); } g.globalCompositeOperation = 'source-over';
				}
				S.p.draw(g); g.restore();
				/* the axe: tumbling in along an arc, then buried */
				var L = Math.min(h * 0.86, w * 0.42), fly = seg(t, 0.98, HIT), rest = 0.5, ax, ay, an, m; if (fly <= 0 || vis <= 0) { S.p.draw(S.f, 1); return; }
				for (m = fly < 1 ? 6 : 0; m >= 0; m--) {
					var q = clamp(fly - m * 0.035, 0, 1); ax = lerp(ix - w * 0.34, ix, q); ay = lerp(-h * 0.55, iy, q * q * 0.75 + q * 0.25); an = rest - (1 - q) * 9.2; if (fly >= 1) an += Math.sin(since * 42) * 0.09 * Math.exp(-since * 5.5) + (t > jolt[0] ? Math.sin((t - jolt[0]) * 40) * 0.03 * Math.exp(-(t - jolt[0]) * 6) : 0);
					g.save(); if (fly >= 1) { g.beginPath(); g.rect(-20, -h, w + 40, h + iy + h * 0.05); g.clip(); } g.globalAlpha = (m ? 0.1 : 1) * vis; g.translate(ax, ay); g.rotate(an + (fly >= 1 ? 0 : 0)); axe(g, L); g.restore();
				}
				if (since > 0) glint(g, ix + h * 0.2, iy - h * 0.16, 16, env(since, 0.5, 0.75, 0.8, 1.2));
				S.p.draw(S.f, 1); if (since > 0 && since < 0.12) { S.f.fillStyle = 'rgba(255,235,225,' + (0.5 * (1 - since / 0.12)) + ')'; S.f.fillRect(0, 0, w, h); }
			}
		};
	};

	/** Feather from its quill at x,y towards ang. pal = [quill, middle, tip, shaft]. */
	function feather(g, x, y, ang, len, wd, pal, bend) {
		if (len < 0.01) return;
		var b = (bend || 0) * len; g.save(); g.translate(x, y); g.rotate(ang);
		g.beginPath(); g.moveTo(0, 0); g.bezierCurveTo(len * 0.18, -wd, len * 0.72, -wd * 0.95 + b * 0.5, len, b); g.bezierCurveTo(len * 0.8, wd * 0.75 + b * 0.7, len * 0.25, wd * 0.95, 0, 0);
		g.fillStyle = lin(g, 0, 0, len, 0, [0, pal[0], 0.5, pal[1], 1, pal[2]]); g.fill();
		g.strokeStyle = pal[3]; g.lineWidth = wd * 0.1; g.beginPath(); g.moveTo(0, 0); g.quadraticCurveTo(len * 0.55, b * 0.1, len * 0.96, b * 0.95); g.stroke(); g.restore();
	}
	/** Smooth stroke through a list of points. */
	function spline(g, p) {
		g.beginPath(); g.moveTo(p[0][0], p[0][1]);
		for (var i = 1; i < p.length - 1; i++) g.quadraticCurveTo(p[i][0], p[i][1], (p[i][0] + p[i + 1][0]) / 2, (p[i][1] + p[i + 1][1]) / 2);
		g.lineTo(p[p.length - 1][0], p[p.length - 1][1]);
	}

	/* ARCHER: three arrows find the target. Then time slows for the fourth, which splits the first down the middle. */
	function arrow(g, L, from, o) { /* tip at the origin, flying along +x; from = how much of the front is buried */
		var s = L / 150, i; o = o || {}; g.lineCap = 'butt';
		g.fillStyle = lin(g, 0, -2.2 * s, 0, 2.2 * s, [0, o.gold ? '#fff0b8' : '#e3b981', 0.45, o.gold ? '#e2a93b' : '#a8733d', 1, o.gold ? '#7d4f0e' : '#4c2d12']); g.fillRect(-L, -1.7 * s, L - from, 3.4 * s);
		if (!from) { g.fillStyle = lin(g, 0, -6 * s, 0, 6 * s, [0, '#f8fbff', 0.49, '#aeb9c7', 0.51, '#5b6675', 1, '#2d3541']); g.beginPath(); g.moveTo(3 * s, 0); g.lineTo(-17 * s, -6 * s); g.lineTo(-13 * s, 0); g.lineTo(-17 * s, 6 * s); g.closePath(); g.fill(); }
		for (i = -1; i < 2; i += 2) {
			g.beginPath(); g.moveTo(-L + 40 * s, i * 1.5 * s); g.quadraticCurveTo(-L + 27 * s, i * 11 * s, -L + 1 * s, i * 12 * s); g.lineTo(-L + 6 * s, i * 1.5 * s); g.closePath(); g.fillStyle = lin(g, 0, 0, 0, i * 12 * s, o.gold ? [0, '#fff3c9', 1, '#f0b429'] : [0, '#f6ead6', 1, i < 0 ? '#c5402f' : '#8d2a1f']); g.fill();
			g.strokeStyle = 'rgba(40,12,6,.35)'; g.lineWidth = 0.6; g.beginPath(); for (var k = 0; k < 7; k++) { g.moveTo(-L + (36 - k * 4.6) * s, i * 1.6 * s); g.lineTo(-L + (29 - k * 4.6) * s, i * (6 + k * 0.8) * s); } g.stroke();
		}
		g.fillStyle = '#efe6d2'; g.fillRect(-L - 3 * s, -2.4 * s, 6 * s, 4.8 * s); g.fillStyle = 'rgba(40,20,8,.6)'; g.fillRect(-L + 41 * s, -1.9 * s, 4 * s, 3.8 * s);
	}
	SCENES.archer = function (S) {
		var w = S.w, h = S.h, R = S.rnd, tr = Math.min(h * 0.41, w * 0.17), tx = S.fx + Math.min(S.fw * 0.2, 90), ty = h * 0.5, sq = 0.46, L = clamp(h * 0.72, 70, 130), wind = [], i;
		var shots = [{ t: 0.95, dx: 0, dy: 0, a: 0.05 }, { t: 1.3, dx: 0.12, dy: 0.36, a: -0.03 }, { t: 1.52, dx: -0.12, dy: -0.4, a: 0.09 }], LAST = 3.05, split = 0, n = 0;
		for (i = 0; i < 16; i++) wind.push({ y: R() * h, l: 60 + R() * 190, s: R(), v: 0.6 + R() });
		function chips(x, y, k, gold) { for (var j = 0; j < k; j++) S.p.add({ kind: 'chip', x: x, y: y, vx: -60 - R() * 260, vy: (R() - 0.6) * 260, g: 520, drag: 0.8, life: 0.9 + R() * 0.7, size: 1.4 + R() * 3, rot: R() * 6, vr: (R() - 0.5) * 24, col: gold ? '#e9b75a' : R() < 0.5 ? '#d9b46c' : '#a77a3c', edge: 'rgba(60,30,8,.4)', hold: 4 }); }
		return {
			dur: 5, dim: 0.45, tint: '10,22,14',
			step: function (dt, t) {
				while (n < 3 && t >= shots[n].t) { chips(tx + shots[n].dx * tr * sq, ty + shots[n].dy * tr, 9); S.shake(2.2); n++; }
				if (!split && t >= LAST) { split = 1; chips(tx - L * 0.5, ty, 26, 1); S.shake(6); for (var j = 0; j < 26; j++) { var a = R() * TAU, v = 80 + R() * 330; S.p.add({ kind: 'spark', x: tx - 6, y: ty, vx: Math.cos(a) * v, vy: Math.sin(a) * v, g: 260, drag: 1.5, life: 0.4 + R() * 0.5, size: 1.5, c: '255,205,110' }); } for (j = 0; j < 5; j++) S.p.add({ kind: 'plume', x: tx - L * 0.8, y: ty, vx: -30 - R() * 90, vy: -30 - R() * 60, g: 36, drag: 1.1, sway: 80, swf: 3, ph: R() * 6, life: 1.9, size: 15, rot: R() * 6, vr: 1.4, pal: ['#fff', '#f6ead6', '#c5402f', 'rgba(80,20,10,.5)'] }); }
			},
			draw: function (t) {
				var g = S.b, vis = 1 - smooth(t, 4.3, 4.95), up = outBack(seg(t, 0.15, 0.7)), slow = env(t, 1.75, 2.1, 2.98, 3.06), k, s;
				g.save(); g.globalCompositeOperation = 'lighter'; g.lineCap = 'round';
				wind.forEach(function (o) { var p = ((t * o.v * (1 - slow * 0.75) * 0.9 + o.s) % 1), x = lerp(-o.l, w + o.l, p); g.strokeStyle = lin(g, x - o.l, 0, x, 0, [0, 'rgba(210,240,215,0)', 1, 'rgba(225,250,230,' + 0.16 * vis * smooth(t, 0, 0.5) + ')']); g.lineWidth = 1; g.beginPath(); g.moveTo(x - o.l, o.y + 3); g.quadraticCurveTo(x - o.l / 2, o.y - 4, x, o.y); g.stroke(); });
				g.restore();
				/* target: coiled straw, three-quarter view, swinging a little when struck */
				var kick = 0; shots.forEach(function (o) { if (t > o.t) kick += Math.sin((t - o.t) * 34) * Math.exp(-(t - o.t) * 9) * 0.035; }); if (split) kick += Math.sin((t - LAST) * 30) * Math.exp(-(t - LAST) * 6) * 0.08;
				g.save(); g.globalAlpha = vis; g.translate(tx, ty + (1 - up) * h); g.rotate(kick);
				g.strokeStyle = '#3d2712'; g.lineWidth = tr * 0.09; g.beginPath(); g.moveTo(tr * 0.12, -tr * 0.9); g.lineTo(tr * 0.62, tr * 1.6); g.moveTo(tr * 0.1, -tr * 0.9); g.lineTo(-tr * 0.18, tr * 1.6); g.stroke();
				g.fillStyle = lin(g, 0, -tr, 0, tr, [0, '#b98f4e', 0.5, '#8a6430', 1, '#4e3516']); g.beginPath(); g.ellipse(tr * 0.17, 0, tr * sq, tr, 0, 0, TAU); g.fill(); g.fillRect(0, -tr, tr * 0.17, tr * 2);
				['#efe7d6', '#23262c', '#2f7fc4', '#c93a30', '#f3c53c'].forEach(function (c, j) { var r = tr * (1 - j * 0.19); g.fillStyle = c; g.beginPath(); g.ellipse(0, 0, r * sq, r, 0, 0, TAU); g.fill(); });
				g.strokeStyle = 'rgba(40,24,8,.22)'; g.lineWidth = 0.8; for (k = 1; k < 13; k++) { g.beginPath(); g.ellipse(0, 0, tr * sq * k / 13, tr * k / 13, 0, 0, TAU); g.stroke(); }
				g.globalCompositeOperation = 'multiply'; g.fillStyle = lin(g, -tr * sq, -tr, tr * sq, tr, [0, 'rgba(255,255,255,0)', 0.55, 'rgba(120,100,90,.25)', 1, 'rgba(30,20,30,.75)']); g.beginPath(); g.ellipse(0, 0, tr * sq, tr, 0, 0, TAU); g.fill(); g.globalCompositeOperation = 'source-over';
				g.restore();
				function place(o, fn) { g.save(); g.globalAlpha = vis; g.translate(tx + o.dx * tr * sq, ty + o.dy * tr); g.rotate(kick); fn(); g.restore(); }
				shots.forEach(function (o, j) {
					var d = t - o.t;
					if (d < 0) { var q = 1 + d / 0.3; if (q > 0) { s = tx + o.dx * tr * sq - (1 - q) * (tx + L); var y = ty + o.dy * tr - Math.sin((1 - q) * 1.4) * h * 0.16; g.save(); g.globalCompositeOperation = 'lighter'; g.strokeStyle = lin(g, s - w * 0.4, 0, s, 0, [0, 'rgba(255,255,240,0)', 1, 'rgba(255,255,240,.6)']); g.lineWidth = 2; g.beginPath(); g.moveTo(s - w * 0.4, y - w * 0.4 * (0.12 + o.a)); g.lineTo(s - L, y - L * (0.12 + o.a)); g.stroke(); g.restore(); g.save(); g.translate(s, y); g.rotate(0.12 + o.a); arrow(g, L, 0); g.restore(); } return; }
					if (j === 0 && split) return;
					place(o, function () { g.fillStyle = 'rgba(20,10,4,.35)'; g.beginPath(); g.ellipse(2, 5, 9, 2.5, 0.3, 0, TAU); g.fill(); g.rotate(o.a + Math.sin(d * 70) * 0.075 * Math.exp(-d * 6)); arrow(g, L, L * 0.12); });
				});
				if (split) { /* the first arrow, peeled open around the last */
					var op = outBack(seg(t, LAST, LAST + 0.22));
					[-1, 1].forEach(function (d) { place(shots[0], function () { g.beginPath(); var a = L * 0.34 * op * d; g.moveTo(0, d); g.quadraticCurveTo(-L * 0.4, d * 2, -L * 0.82, a); g.lineTo(-L * 0.86, a + d * 3); g.quadraticCurveTo(-L * 0.4, d * 6, 0, d * 2.6); g.closePath(); g.fillStyle = d < 0 ? '#e0b077' : '#8f5f30'; g.fill(); g.strokeStyle = '#4c2d12'; g.lineWidth = 0.6; g.stroke(); g.translate(-L * 0.8, a); g.rotate(-0.55 * d * op); g.fillStyle = d < 0 ? '#c5402f' : '#8d2a1f'; g.beginPath(); g.moveTo(10, 0); g.quadraticCurveTo(-4, d * 11, -24, d * 10); g.lineTo(-20, 0); g.fill(); }); });
					place(shots[0], function () { g.rotate(Math.sin((t - LAST) * 64) * 0.05 * Math.exp(-(t - LAST) * 5)); arrow(g, L, L * 0.12, { gold: 1 }); }); glint(g, tx - L * 0.98, ty, 15, env(t, 3.3, 3.55, 3.65, 4)); var bl = Math.exp(-(t - LAST) * 6); g.save(); g.globalCompositeOperation = 'lighter'; glow(g, tx, ty, h * 0.9 * (1.3 - bl * 0.5), '255,220,140', bl); g.restore();
				} else if (t > 1.95) { /* slow motion flight */
					var u = seg(t, 1.95, LAST), e = u < 0.8 ? lerp(0, 0.62, out3(u / 0.8)) + 0.03 * u : lerp(0.644, 1, in3((u - 0.8) / 0.2)), X = lerp(-L * 0.2, tx, e), Y = ty - Math.sin((1 - e) * 1.5) * h * 0.17, f = S.f, spin = t * 6;
					(S.text ? [g] : [g, f]).forEach(function (q, z) { q.save(); if (z) { q.beginPath(); q.rect(S.free0, 0, w, h); q.clip(); } q.save(); q.globalCompositeOperation = 'lighter'; if (!z) { for (k = -1; k < 2; k++) { q.strokeStyle = lin(q, X - w * 0.5, 0, X - L, 0, [0, 'rgba(255,215,130,0)', 1, 'rgba(255,225,150,' + (k ? 0.35 : 0.75) + ')']); q.lineWidth = k ? 1 : 2.4; q.beginPath(); for (var m = 0; m <= 24; m++) { var xx = X - L - m / 24 * w * 0.45; q[m ? 'lineTo' : 'moveTo'](xx, Y - (X - xx) * 0.07 + k * Math.sin(m * 0.7 - spin) * (4 + m * 0.35)); } q.stroke(); }
						for (k = 0; k < 3; k++) { var rr = ((t * 1.6 + k / 3) % 1); q.strokeStyle = 'rgba(255,240,205,' + 0.4 * (1 - rr) * slow + ')'; q.lineWidth = 1.2; q.beginPath(); q.ellipse(X - rr * L * 1.3, Y - rr * L * 0.09, 4 + rr * 9, 8 + rr * 24, 0.07, 0, TAU); q.stroke(); } glow(q, X - L * 0.4, Y, L * 0.9, '255,205,110', 0.4, 26); } q.restore(); q.translate(X, Y); q.rotate(0.07 * (1 - e) + 0.02); arrow(q, L * 1.05, 0, { gold: 1 }); q.restore(); }); glint(f, X, Y, 9, 0.5 + 0.5 * Math.sin(t * 13));
				}
				S.p.draw(g);
			}
		};
	};

	/* DRUID: the header goes to seed. Vines creep in from the edges, leaf out, flower, and then the wind takes them. */
	SCENES.druid = function (S) {
		var w = S.w, h = S.h, R = S.rnd, vines = [], WIND = 3.75, i;
		function vine(x, y, a, L, wd, at, bend, depth, target) {
			var pts = [{ x: x, y: y }], n = Math.round(L / 5), leaves = [], ph = R() * 9, dur = 0.55 + L / 330;
			for (var k = 1; k <= n; k++) {
				var q = k / n; a += (wob(k * 0.13, ph) * 0.1 + bend * (depth ? 1 + q * 5 : 1)); if (target != null) { var left = Math.cos(a) < 0; a += ((left ? Math.PI : 0) + (left ? -1 : 1) * clamp((target - y) / 60, -0.9, 0.9) - a) * 0.09; }
				x += Math.cos(a) * 5; y += Math.sin(a) * 5; pts.push({ x: x, y: y });
				if (k > 2 && k % 3 === 0 && q < 0.96) { var sd = leaves.length % 2 ? 1 : -1; leaves.push({ x: x, y: y, a: a + sd * (0.75 + R() * 0.55), l: (depth ? 14 : 27) * (0.7 + R() * 0.65) * (1 - q * 0.45) * S.k, at: at + dur * q + 0.08, hue: 96 + R() * 44, li: 26 + R() * 16, s: R() * 9, off: WIND + (1 - x / w) * 0.55 + R() * 0.35 }); }
				if (!depth && k % 13 === 6 && q < 0.9) vine(x, y, a + (R() < 0.5 ? 1 : -1) * 0.8, L * (0.12 + R() * 0.16), wd * 0.42, at + dur * q, (R() < 0.5 ? -1 : 1) * 0.055, 1);
				if (!depth && k % 17 === 12 && R() < 0.85) leaves.push({ flower: 1, x: x, y: y, a: R() * 6, l: (10 + R() * 8) * S.k, at: at + dur * q + 0.5, s: R() * 9, c: ['#ff9fc6', '#ffffff', '#c9a2ff', '#ffd76a'][Math.floor(R() * 4)], off: WIND + 0.25 + (1 - x / w) * 0.5 + R() * 0.3 });
			}
			vines.push({ p: pts, w: wd, at: at, dur: dur, leaves: leaves, depth: depth });
		}
		vine(w + 6, h * 0.98, Math.PI + 0.12, w * 0.62, 6.5, 0.1, 0, 0, h * 0.86); vine(w + 6, h * 0.5, Math.PI + 0.7, w * 0.5, 5.5, 0.3, 0, 0, h * 0.12); vine(w - 10, h + 6, TAU - 2.2, w * 0.3, 4.6, 0.55, 0, 0, h * 0.52); vine(w + 6, h * 0.1, Math.PI, w * 0.72, 4.4, 0.15, 0, 0, h * 0.03);
		vine(-6, h * 1.0, -0.1, w * 0.34, 5, 0.35, 0, 0, h * 0.95); vine(-6, h * 0.25, -0.75, w * 0.4, 4, 0.55, 0, 0, h * 0.05);
		vines.sort(function (a, b) { return b.depth - a.depth; });
		return {
			dur: 5.5, dim: 0.42, tint: '6,26,12',
			step: function (dt, t) {
				if (t > 0.8 && t < 4.6 && R() < 0.24) S.p.add({ kind: 'glow', x: S.free0 + R() * (w - S.free0), y: h * (0.3 + R() * 0.7), vx: (R() - 0.5) * 20, vy: -8 - R() * 12, sway: 46, swf: 1.6 + R() * 2, ph: R() * 6, life: 1.9, size: 1.2 + R(), c: '215,255,110', tw: 5, fadeIn: 0.4, layer: 1 });
				if (t > WIND - 0.2) vines.forEach(function (v) { v.leaves.forEach(function (l) { if (l.gone || t < l.off) return; l.gone = 1; var o = { x: l.x, y: l.y, vx: -90 - R() * 170, vy: -50 - R() * 70, sway: 170, swf: 4 + R() * 3, ph: R() * 6, g: 24, life: 1.1 + R() * 0.6, size: l.l, rot: l.a, vr: (R() - 0.5) * 9, hold: 3, layer: R() < 0.12 ? 1 : 0 }; if (l.flower) { for (var k = 0; k < 4; k++) S.p.add(Object.assign({}, o, { kind: 'petal', col: l.c, size: l.l * 0.9, vx: o.vx * (0.7 + R() * 0.6), vy: o.vy * (0.6 + R()), ph: R() * 6 })); } else S.p.add(Object.assign(o, { kind: 'leaf', hue: l.hue, light: l.li })); }); });
			},
			draw: function (t) {
				var g = S.b, die = smooth(t, WIND + 0.4, 5.3), gust = env(t, WIND - 0.35, WIND + 0.15, 4.6, 5.2), k;
				g.save(); g.globalCompositeOperation = 'lighter'; var lt = env(t, 0.2, 1.4, 3.8, 5); for (k = 0; k < 5; k++) { var bx = w * (0.42 + k * 0.13) + Math.sin(t * 0.5 + k * 2) * 12; g.fillStyle = lin(g, 0, 0, 0, h, [0, 'rgba(225,255,150,' + 0.17 * lt * (0.6 + 0.4 * Math.sin(t + k * 1.7)) + ')', 1, 'rgba(200,255,140,0)']); g.beginPath(); g.moveTo(bx, 0); g.lineTo(bx + 34, 0); g.lineTo(bx - 40, h); g.lineTo(bx - 120, h); g.fill(); } g.restore();
				g.lineCap = 'round'; g.lineJoin = 'round';
				vines.forEach(function (v) {
					var gr = 1 - Math.pow(1 - seg(t, v.at, v.at + v.dur), 1.8), n = (v.p.length - 1) * gr; if (n < 1) return; g.save(); g.globalAlpha = 1 - die;
					function run(color, m, dx, dy) { g.strokeStyle = color; for (k = 0; k < n; k += 3) { var a = v.p[k], b = v.p[Math.min(k + 3, Math.ceil(n), v.p.length - 1)], taper = Math.pow(1 - k / v.p.length, 0.8) * smooth(n - k, 0, 14); g.lineWidth = Math.max(0.5, v.w * S.k * taper * m); g.beginPath(); g.moveTo(a.x + dx, a.y + dy); g.lineTo(b.x + dx, b.y + dy); g.stroke(); } }
					run('#16260f', 1.35, 0, 1); run(v.depth ? '#5f8a35' : '#5a4a26', 1, 0, 0); run(v.depth ? 'rgba(190,225,110,.6)' : 'rgba(176,170,92,.6)', 0.34, -0.4, -v.w * 0.18);
					g.restore();
				});
				vines.forEach(function (v) { v.leaves.forEach(function (l) {
					if (l.gone || t < l.at) return; var o = outBack(seg(t, l.at, l.at + 0.5)), sw = Math.sin(t * 2 + l.s) * 0.07 + gust * (0.35 + 0.3 * Math.sin(t * 19 + l.s));
					if (!l.flower) { g.save(); g.globalAlpha = 0.3; g.translate(l.x + 1.5, l.y + 3); g.rotate(l.a + sw); leafShape(g, l.l * o, l.l * o * 0.36); g.fillStyle = '#04120a'; g.fill(); g.restore(); leaf(g, l.x, l.y, l.a + sw, l.l * o, l.hue, l.li + 3); return; }
					g.save(); g.translate(l.x, l.y); g.rotate(l.a + sw + (1 - o) * 2); g.globalAlpha = 0.5; glow(g, 0, 0, l.l * 2.4, '255,225,235', 0.35 * o); g.globalAlpha = 1;
					for (var r = 0; r < 2; r++) for (k = 0; k < 5; k++) { g.save(); g.rotate((k + r * 0.5) * TAU / 5); leafShape(g, l.l * o * (r ? 0.68 : 1), l.l * o * (r ? 0.3 : 0.44)); g.fillStyle = lin(g, 0, 0, l.l, 0, [0, r ? '#fff6e0' : '#d9779f', 0.4, l.c, 1, '#ffffff']); g.fill(); g.strokeStyle = 'rgba(90,20,60,.18)'; g.lineWidth = 0.5; g.stroke(); g.restore(); }
					g.fillStyle = '#f5b921'; g.beginPath(); g.arc(0, 0, l.l * 0.19 * o, 0, TAU); g.fill(); g.restore();
				}); });
				S.p.draw(g); S.p.draw(S.f, 1);
			}
		};
	};

	/* WARRIOR: two blades, three blows, and a bind that throws sparks. */
	function sword(g, L, pal) { /* pommel end at the origin, blade along -y */
		var bw = L * 0.036, gy = -L * 0.2, tip = -L; g.save(); g.lineJoin = 'round';
		g.beginPath(); g.moveTo(-bw, gy); g.lineTo(-bw * 0.78, tip + L * 0.07); g.lineTo(0, tip); g.lineTo(0, gy); g.closePath(); g.fillStyle = lin(g, 0, gy, 0, tip, [0, '#8d9aab', 0.4, '#dfe7f0', 0.55, '#ffffff', 0.7, '#c3cedb', 1, '#f4f8fc']); g.fill();
		g.beginPath(); g.moveTo(bw, gy); g.lineTo(bw * 0.78, tip + L * 0.07); g.lineTo(0, tip); g.lineTo(0, gy); g.closePath(); g.fillStyle = lin(g, 0, gy, 0, tip, [0, '#3c4654', 0.45, '#76839a', 0.6, '#a9b6c8', 1, '#5b6779']); g.fill();
		g.fillStyle = lin(g, -bw * 0.4, 0, bw * 0.4, 0, [0, '#4a5464', 0.5, '#9aa7b8', 1, '#dfe6ee']); g.beginPath(); g.moveTo(-bw * 0.32, gy); g.lineTo(-bw * 0.14, tip * 0.72); g.lineTo(bw * 0.14, tip * 0.72); g.lineTo(bw * 0.32, gy); g.fill();
		g.strokeStyle = 'rgba(12,16,24,.8)'; g.lineWidth = 0.8; g.beginPath(); g.moveTo(-bw, gy); g.lineTo(-bw * 0.78, tip + L * 0.07); g.lineTo(0, tip); g.lineTo(bw * 0.78, tip + L * 0.07); g.lineTo(bw, gy); g.stroke();
		var gw = L * 0.125; g.fillStyle = lin(g, -gw, 0, gw, 0, [0, pal[1], 0.3, pal[0], 0.5, '#fffbe6', 0.7, pal[0], 1, pal[1]]); g.beginPath(); g.moveTo(-gw, gy + L * 0.012); g.quadraticCurveTo(0, gy - L * 0.025, gw, gy + L * 0.012); g.arc(gw, gy + L * 0.022, L * 0.016, -Math.PI / 2, Math.PI / 2); g.quadraticCurveTo(0, gy + L * 0.018, -gw, gy + L * 0.038); g.arc(-gw, gy + L * 0.022, L * 0.016, Math.PI / 2, -Math.PI / 2); g.fill(); g.strokeStyle = 'rgba(20,10,4,.6)'; g.stroke();
		g.fillStyle = lin(g, -bw * 0.6, 0, bw * 0.6, 0, [0, '#120c0a', 0.4, pal[2], 1, '#0c0706']); g.fillRect(-bw * 0.55, gy + L * 0.03, bw * 1.1, L * 0.13); g.strokeStyle = pal[0]; g.lineWidth = 0.9; for (var i = 0; i < 6; i++) { g.beginPath(); g.moveTo(-bw * 0.55, gy + L * (0.045 + i * 0.02)); g.lineTo(bw * 0.55, gy + L * (0.036 + i * 0.02)); g.stroke(); }
		g.fillStyle = lin(g, -L * 0.03, -L * 0.03, L * 0.03, L * 0.03, [0, '#fff3c4', 0.4, pal[0], 1, pal[1]]); g.beginPath(); g.arc(0, -L * 0.02, L * 0.03, 0, TAU); g.fill(); g.fillStyle = pal[3]; g.beginPath(); g.arc(0, -L * 0.02, L * 0.013, 0, TAU); g.fill(); g.restore();
	}
	SCENES.warrior = function (S) {
		var w = S.w, h = S.h, R = S.rnd, cx = S.fx, cy = h * 0.42, L = Math.min(h * 1.12, w * 0.5), X = 0.78, hits = [0.85, 1.5, 2.3], n = 0, slash = [], GRIND = 2.3;
		var A = ['#e7b84b', '#6e4310', '#5a1f16', '#d8352a'], B = ['#d4dbe5', '#4c5768', '#1c3058', '#3f8de0'];
		/* blade angle over time: wind up, strike, recoil */
		function ang(t) {
			var k = [[0.15, -0.35], [0.6, -0.75], [0.85, X, 1], [0.94, X * 0.97], [1.22, 0], [1.3, -0.06], [1.5, X * 0.94, 1], [1.6, X * 0.92], [1.92, -0.8], [2.06, -0.95], [2.3, X, 1], [3.25, X * 0.93], [3.6, X * 0.7], [9, X * 0.7]];
			for (var i = 1; i < k.length; i++) if (t < k[i][0]) { var u = seg(t, k[i - 1][0], k[i][0]), v = k[i][2] ? u * u * u : u * u * (3 - 2 * u); return lerp(k[i - 1][1], k[i][1], v); } return X;
		}
		function sparks(k, spread) { for (var j = 0; j < k; j++) { var a = -Math.PI / 2 + (R() - 0.5) * spread, v = 110 + R() * 520; S.p.add({ kind: 'spark', x: cx + (R() - 0.5) * 8, y: cy + (R() - 0.5) * 8, vx: Math.cos(a) * v, vy: Math.sin(a) * v * 0.85, g: 720, drag: 0.6, life: 0.4 + R() * 0.9, size: 0.9 + R() * 1.6, c: R() < 0.6 ? '255,180,70' : '255,120,40', floor: h - 2, layer: R() < 0.25 ? 1 : 0, hold: 3 }); } }
		return {
			dur: 4.9, dim: 0.55, tint: '14,10,12',
			step: function (dt, t) { while (n < 3 && t >= hits[n]) { sparks(n === 2 ? 95 : 48, 5.6); S.shake(n === 2 ? 10 : 6); n++; } if (t > GRIND + 0.12 && t < 3.25) sparks(R() < 0.8 ? 3 : 1, 2.2); if (t > 1 && t < 4 && R() < 0.35) S.p.add({ kind: 'glow', x: cx + (R() - 0.5) * w * 0.5, y: h + 2, vx: (R() - 0.5) * 20, vy: -30 - R() * 50, sway: 40, swf: 4, ph: R() * 6, life: 1.6, size: 0.8 + R(), c: '255,140,60', tw: 9 }); },
			draw: function (t) {
				var g = S.b, on = smooth(t, 0.15, 0.4), vis = on * (1 - smooth(t, 4.1, 4.8)), fl = 0, k; hits.forEach(function (x, i) { if (t >= x) fl = Math.max(fl, Math.exp(-(t - x) * 8) * (i === 2 ? 1 : 0.65)); });
				var gr = env(t, GRIND, GRIND + 0.1, 3.15, 3.4), jit = gr * Math.sin(t * 90) * 0.006;
				g.save(); g.globalCompositeOperation = 'lighter'; glow(g, cx, cy, h * 1.7, '255,130,50', fl * 0.8 + gr * (0.25 + 0.08 * Math.sin(t * 50)));
				if (fl > 0.03) for (k = 0; k < 14; k++) { var ra = k / 14 * TAU + 0.2, rl = h * (0.5 + (k * 7 % 5) * 0.22) * (1.3 - fl * 0.5); g.fillStyle = rgba('255,225,170', fl * 0.3); g.beginPath(); g.moveTo(cx, cy); g.lineTo(cx + Math.cos(ra - 0.025) * rl, cy + Math.sin(ra - 0.025) * rl); g.lineTo(cx + Math.cos(ra + 0.025) * rl, cy + Math.sin(ra + 0.025) * rl); g.fill(); }
				hits.forEach(function (x, i) { var q = seg(t, x, x + 0.55); if (q > 0 && q < 1) { g.strokeStyle = rgba('255,215,160', (1 - q) * 0.7); g.lineWidth = 7 * (1 - q); g.beginPath(); g.arc(cx, cy, out3(q) * h * (i === 2 ? 1.5 : 0.9), 0, TAU); g.stroke(); } }); g.restore();
				/* each hilt sits where the blade passes through the crossing point */
				function blade(d, tt, al) { var a = ang(tt) * d + jit * d, reach = L * 0.56, hx = cx - Math.sin(X * d) * reach + (ang(tt) - X) * d * L * 0.2, hy = cy + Math.cos(X * d) * reach; if (tt > 3.25) { var z = smooth(tt, 3.25, 3.6), aa = ang(tt) * d; hx = lerp(hx, cx - Math.sin(aa) * reach, z); hy = lerp(hy, cy + Math.cos(aa) * reach, z); } g.save(); g.globalAlpha = al; g.translate(hx, hy); g.rotate(a); sword(g, L, d > 0 ? A : B); g.restore(); return [hx, hy, a]; }
				[1, -1].forEach(function (d) {
					var sp = Math.abs(ang(t) - ang(t - 0.03)) / 0.03; if (sp > 3) { /* steel trail */
						g.save(); g.globalCompositeOperation = 'lighter'; for (k = 1; k < 40; k++) { var t0 = t - k * 0.0028, a0 = ang(t0) * d, a1 = ang(t0 + 0.0028) * d, hx = cx - Math.sin(X * d) * L * 0.56 + (ang(t0) - X) * d * L * 0.2, hy = cy + Math.cos(X * d) * L * 0.56; g.fillStyle = rgba(d > 0 ? '255,225,180' : '190,220,255', 0.3 * Math.pow(1 - k / 40, 1.5) * vis); g.beginPath(); g.moveTo(hx + Math.sin(a0) * L * 0.45, hy - Math.cos(a0) * L * 0.45); g.lineTo(hx + Math.sin(a0) * L, hy - Math.cos(a0) * L); g.lineTo(hx + Math.sin(a1) * L, hy - Math.cos(a1) * L); g.lineTo(hx + Math.sin(a1) * L * 0.45, hy - Math.cos(a1) * L * 0.45); g.fill(); } g.restore(); }
					var p = blade(d, t, vis), sh = seg(t, 3.55, 4.05); if (sh > 0 && sh < 1) glint(g, p[0] + Math.sin(p[2]) * L * lerp(0.25, 0.97, sh), p[1] - Math.cos(p[2]) * L * lerp(0.25, 0.97, sh), 13, Math.sin(sh * Math.PI));
				});
				g.save(); g.globalCompositeOperation = 'lighter'; glow(g, cx, cy, 34 + fl * 60, '255,240,210', fl + gr * 0.7); g.restore(); if (fl > 0.25) glint(g, cx, cy, h * 0.42 * fl, fl); S.p.draw(g); S.p.draw(S.f, 1);
			}
		};
	};

	/* BARD: a stave of light unrolls across the header like plucked strings, and the tune climbs off it. */
	SCENES.bard = function (S) {
		var w = S.w, h = S.h, R = S.rnd, gap = h * 0.066, x0 = -10, cols = ['255,196,92', '255,132,120', '244,114,200', '168,130,255', '104,190,255'], CL = [[0.25, 0.45], [-0.35, 0.25], [-0.3, -0.5], [0.35, -0.75], [0.95, -0.1], [0.6, 0.85], [-0.3, 1.05], [-1.15, 0.4], [-1.05, -0.9], [-0.2, -2.1], [0.5, -3.1], [0.55, -4.3], [0.15, -4.75], [-0.25, -4], [-0.1, -2.4], [0.25, 0], [0.5, 1.9], [0.2, 2.8], [-0.45, 2.75], [-0.55, 2.25]];
		var notes = [], plucks = [], cx = S.free0 + 24, span = w - cx - 30, N = clamp(Math.round(span / 62), 5, 13), line = [2, 1, 0, -1, 1, -2, -1, 0, -2, 1, -1, 0, -2], kind = [0, 1, 2, 2, 0, 1, 0, 2, 2, 1, 0, 1, 0], i;
		for (i = 0; i < N; i++) notes.push({ x: cx + span * (0.1 + 0.9 * (i + 0.4) / N), ln: line[i], k: kind[i], at: 0.95 + i * 0.17, c: cols[(i * 2 + 1) % 5], s: R() * 9, up: 2.95 + i * 0.09 });
		function base(x, t) { return h * 0.5 + Math.sin(x / w * 5.2 - t * 1.25) * h * 0.13 * smooth(x, 0, w * 0.5) + Math.sin(x / w * 11 + t * 0.9) * h * 0.028; }
		function y(x, ln, t) { var v = 0; plucks.forEach(function (p) { if (Math.abs(p.ln - ln) > 0.6) return; var d = t - p.t, r = Math.abs(x - p.x); if (d > 0 && d < 1.3) v += Math.sin(d * 46 - r * 0.05) * Math.exp(-d * 3.4) * 6 * Math.exp(-r / (70 + d * 330)); }); return base(x, t) + ln * gap * (1 + 0.16 * Math.sin(x / w * 4 + t)) + v; }
		function note(g, r, k, c, a) {
			g.fillStyle = rgba('255,255,255', a); g.strokeStyle = rgba('255,255,255', a); g.lineCap = 'round';
			function head(x, yy) { g.save(); g.translate(x, yy); g.rotate(-0.38); g.beginPath(); g.ellipse(0, 0, r, r * 0.72, 0, 0, TAU); g.fillStyle = lin(g, 0, -r, 0, r, [0, rgba('255,255,255', a), 1, rgba(c, a)]); g.fill(); g.restore(); }
			var H = r * 4.6; g.lineWidth = r * 0.24;
			if (k === 2) { var d = r * 3.3; g.beginPath(); g.moveTo(r * 0.88, -r * 0.2); g.lineTo(r * 0.88, -H); g.moveTo(d + r * 0.88, -r * 0.9); g.lineTo(d + r * 0.88, -H - r * 0.7); g.stroke(); g.fillStyle = rgba('255,255,255', a); g.beginPath(); g.moveTo(r * 0.78, -H - r * 0.1); g.lineTo(d + r, -H - r * 0.8); g.lineTo(d + r, -H + r * 0.1); g.lineTo(r * 0.78, -H + r * 0.8); g.fill(); head(0, 0); head(d, -r * 0.7); return; }
			g.beginPath(); g.moveTo(r * 0.88, -r * 0.2); g.lineTo(r * 0.88, -H); g.stroke(); if (k === 1) { g.beginPath(); g.moveTo(r * 0.8, -H); g.bezierCurveTo(r * 1.1, -H + r * 1.5, r * 3, -H + r * 1.6, r * 2.1, -H + r * 3.4); g.bezierCurveTo(r * 2.4, -H + r * 2.1, r * 1.3, -H + r * 1.9, r * 0.8, -H + r * 1.4); g.fill(); } head(0, 0);
		}
		return {
			dur: 5.1, dim: 0.5, tint: '24,10,38',
			step: function (dt, t) {
				notes.forEach(function (n) { if (!n.hit && t >= n.at) { n.hit = 1; plucks.push({ x: n.x, ln: n.ln, t: t }); for (var j = 0; j < 9; j++) { var a = R() * TAU, v = 20 + R() * 90; S.p.add({ kind: 'glow', x: n.x, y: y(n.x, n.ln, t), vx: Math.cos(a) * v, vy: Math.sin(a) * v, drag: 2, life: 0.6 + R() * 0.7, size: 0.8 + R() * 1.2, c: n.c, tw: 14, ph: R() * 6 }); } } if (t > n.up && t < n.up + 1.1 && R() < 0.3) S.p.add({ kind: 'glow', x: n.px || n.x, y: n.py || 0, vx: (R() - 0.5) * 20, vy: 10, life: 0.8, size: 0.9, c: n.c, tw: 12 }); });
				if (t > 0.15 && t < 1.2) { var hx = lerp(x0, w, seg(t, 0.15, 1.15)); for (var k = 0; k < 2; k++) S.p.add({ kind: 'glow', x: hx, y: y(hx, R() * 4 - 2, t), vx: -20 - R() * 60, vy: (R() - 0.5) * 50, life: 0.7 + R() * 0.5, size: 0.9 + R(), c: cols[Math.floor(R() * 5)], tw: 10 }); }
			},
			draw: function (t) {
				var g = S.b, hd = seg(t, 0.15, 1.15), tl = in3(seg(t, 3.7, 4.8)), k, z; g.save(); g.globalCompositeOperation = 'lighter'; g.lineJoin = 'round';
				var xa = lerp(x0, w, tl), xb = lerp(x0, w + 10, hd * hd * (3 - 2 * hd));
				if (xb > xa + 4) { /* silk between the strings, then the strings */
					var grad = function (a) { var st = [0, rgba(cols[0], a * 0.22), 0.06, rgba(cols[0], a * 0.3)], z0 = S.free0 - 70, u0 = 70 / (w - z0); for (k = 0; k < 5; k++) st.push(lerp(Math.max(u0, 0.07), 1, k / 4), rgba(cols[k], a)); return lin(g, z0, 0, w, 0, st); };
					g.beginPath(); for (k = xa; k <= xb; k += 10) g[k === xa ? 'moveTo' : 'lineTo'](k, y(k, -2, t)); for (; k >= xa; k -= 10) g.lineTo(k, y(k, 2, t)); g.closePath(); g.fillStyle = grad(0.13); g.fill();
					for (var ln = -2; ln < 3; ln++) for (z = 0; z < 2; z++) { g.beginPath(); for (k = xa; k <= xb; k += 5) g[k === xa ? 'moveTo' : 'lineTo'](k, y(k, ln, t)); g.strokeStyle = z ? grad(0.95) : grad(0.2); g.lineWidth = z ? 1.15 : 5.5; g.stroke(); }
					g.fillStyle = 'rgba(255,255,255,.9)'; if (hd < 1) for (ln = -2; ln < 3; ln++) glow(g, xb, y(xb, ln, t), 15, '255,240,220', 0.9);
				}
				/* clef, written in one stroke */
				var ca = 1 - smooth(t, 3.5, 4), cp = seg(t, 0.55, 1.35); if (cp > 0 && ca > 0) { g.save(); g.translate(cx, y(cx, 1, t)); g.scale(gap, gap); g.lineCap = 'round'; var pts = CL.slice(0, Math.max(3, Math.ceil(CL.length * cp))); for (z = 0; z < 2; z++) { spline(g, pts); g.strokeStyle = z ? rgba('255,248,230', ca) : rgba('255,170,90', ca * 0.4); g.lineWidth = z ? 0.27 : 1; g.stroke(); } if (cp >= 1) { g.fillStyle = rgba('255,248,230', ca); g.beginPath(); g.arc(-0.45, 2.3, 0.36, 0, TAU); g.fill(); } g.restore(); }
				notes.forEach(function (n) {
					if (t < n.at) return; var o = outBack(seg(t, n.at, n.at + 0.4)), u = seg(t, n.up, n.up + 1.35), e = u * u, r = gap * 0.62 * o * (1 + u * 0.5), px = n.x + Math.sin(u * 5 + n.s) * 26 * u, py = y(n.x, n.ln, t) - e * h * 1.05, a = 1 - smooth(u, 0.6, 1); n.px = px; n.py = py; if (a <= 0) return;
					var q = seg(t, n.at, n.at + 0.7); if (q < 1) { g.strokeStyle = rgba(n.c, 1 - q); g.lineWidth = 2.4 * (1 - q); g.beginPath(); g.arc(px, py, out3(q) * 32, 0, TAU); g.stroke(); }
					g.save(); g.translate(px, py); g.rotate(Math.sin(t * 2.4 + n.s) * 0.1 + u * Math.sin(n.s) * 0.7); glow(g, r, -r * 2, r * 6.5, n.c, 0.62 * a); note(g, r, n.k, n.c, a); g.restore();
				});
				S.p.draw(g); g.restore();
			}
		};
	};

	/* SCOUT: night falls over a treeline, and far off a shadow darts from tree to tree: behind them, between them, then past them all. */
	function runner(g, H, dir, ph) { /* small running silhouette, feet at the origin */
		var k, bob = -Math.abs(Math.sin(ph)) * 0.05, wv = Math.sin(ph * 1.3) * 0.05;
		g.save(); g.scale(H * dir, H); g.translate(0, bob); g.lineCap = g.lineJoin = 'round'; g.strokeStyle = g.fillStyle = '#03060c';
		for (k = 0; k < 2; k++) { var q = ph + k * Math.PI, a = Math.sin(q) * 0.95 + 0.1, b = 0.2 + Math.max(0, Math.cos(q)) * 1.35, kx = 0.02 + Math.sin(a) * 0.25, ky = -0.47 + Math.cos(a) * 0.25; g.lineWidth = 0.1; g.beginPath(); g.moveTo(0.02, -0.47); g.lineTo(kx, ky); g.lineTo(kx + Math.sin(a - b) * 0.24, ky + Math.cos(a - b) * 0.24); g.stroke(); var m = -Math.sin(q) * 0.9; g.lineWidth = 0.065; g.beginPath(); g.moveTo(0.14, -0.73); g.lineTo(0.14 + Math.sin(m) * 0.17, -0.73 + Math.cos(m) * 0.17); g.lineTo(0.14 + Math.sin(m) * 0.17 + 0.15, -0.76 + Math.cos(m) * 0.2); g.stroke(); }
		g.beginPath(); g.moveTo(0.25, -0.8); g.quadraticCurveTo(0.2, -0.55, 0.09, -0.4); g.lineTo(-0.1, -0.38); g.quadraticCurveTo(-0.3, -0.36 + wv, -0.56, -0.42 - wv * 2); g.quadraticCurveTo(-0.4, -0.52 + wv, -0.5, -0.6 - wv); g.quadraticCurveTo(-0.18, -0.68 + wv, 0.08, -0.87); g.closePath(); g.fill(); /* cloak */
		g.beginPath(); g.moveTo(0.06, -0.8); g.quadraticCurveTo(0.03, -0.96, 0.14, -1.02); g.quadraticCurveTo(0.32, -1.04, 0.36, -0.88); g.quadraticCurveTo(0.33, -0.77, 0.2, -0.75); g.closePath(); g.fill(); /* hood */
		g.strokeStyle = 'rgba(170,200,255,.6)'; g.lineWidth = 0.028; g.beginPath(); g.moveTo(-0.5, -0.6 - wv); g.quadraticCurveTo(-0.18, -0.68 + wv, 0.06, -0.86); g.quadraticCurveTo(0.04, -0.98, 0.14, -1.02); g.quadraticCurveTo(0.29, -1.04, 0.35, -0.92); g.stroke(); g.restore();
	}
	SCENES.scout = function (S) {
		var w = S.w, h = S.h, R = S.rnd, mx = clamp(S.fx + S.fw * 0.27, 0, w - 34), my = h * 0.27, mr = Math.min(h * 0.14, 24), layers = [], stars = [], grass = [], i, k, GROUND = [0.79, 0.86, 0.94], SIZE = [0.19, 0.23, 0.28], U = Math.min(h, 190);
		for (k = 0; k < 3; k++) { var tr = []; for (var x = -30; x < w + 30; x += (12 + R() * 19) * [1.1, 3.1, 4.2][k]) tr.push({ x: x, h: U * (0.3 + R() * 0.24 + k * 0.1) * (Math.abs(x - mx) < mr * 1.9 ? 0.72 : 1), w: 9 + R() * 8 + k * 4, s: R() * 9 }); layers.push(tr); }
		for (i = 0; i < w / 15; i++) stars.push([R() * w, R() * h * 0.62, 0.4 + R() * 0.9, R() * 9]);
		for (i = 0; i < w / 4.2; i++) grass.push({ x: R() * w, h: U * (0.05 + R() * 0.12), b: (R() - 0.5) * 14, s: R() * 9, w: 1.4 + R() * 2 });
		/* Every dart starts and ends behind a tree of the row in front of the runner. z: the row it runs on. */
		function cover(row, x) { return layers[row].reduce(function (a, b) { return Math.abs(b.x - x) < Math.abs(a.x - x) ? b : a; }).x; }
		var a0 = S.free0, F = S.fw, c1 = cover(1, a0 + F * 0.42), c2 = cover(2, a0 + F * 0.4), c3 = cover(2, a0 + F * 0.84), c4 = cover(2, a0 + F * 0.52);
		var darts = [{ t0: 0.95, t1: 1.75, x0: cover(1, a0 - 10), x1: c1, z: 0 }, { t0: 1.98, t1: 2.72, x0: c2, x1: c3, z: 1 }, { t0: 2.98, t1: 3.42, x0: c3, x1: c4, z: 1 }, { t0: 3.68, t1: 4.62, x0: c4, x1: w + 40, z: 2 }];
		function where(d, t) { var u = seg(t, d.t0, d.t1); return lerp(d.x0, d.x1, d.z === 2 ? Math.pow(u, 1.35) : u * u * (3 - 2 * u)); }
		function run(g, z, t, behind) {
			darts.forEach(function (d) {
				if (d.z !== z || t <= d.t0 || t >= d.t1) return; var H = U * SIZE[z], x = where(d, t), dir = d.x1 > d.x0 ? 1 : -1, y = h * GROUND[z] + 3;
				if (z === 2 && behind !== (x - d.x0 < 42)) return; /* it leaves cover from behind the last tree, then runs clear in front */
				g.save(); g.globalCompositeOperation = 'lighter'; glow(g, x, y - H * 0.5, H * 1.5, '120,155,220', 0.2); g.restore();
				for (var m = 2; m >= 0; m--) { var xx = where(d, t - m * 0.022); g.save(); g.globalAlpha *= m ? 0.16 : 1; g.translate(xx, y); runner(g, H, dir, xx * dir / (H * 0.27)); g.restore(); }
			});
		}
		return {
			dur: 5.2, dim: 0.72, tint: '6,12,30',
			step: function (dt, t) {
				if (t < 4.4 && R() < 0.1) S.p.add({ kind: 'puff', x: R() * w, y: h * (0.74 + R() * 0.2), vx: 10 + R() * 14, vy: 0, life: 2.4, size: 50 + R() * 50, flat: 0.3, grow: 0.5, c: '120,150,200', alpha: 0.12, fadeIn: 0.8, hold: 1 });
				darts.forEach(function (d) { if (t > d.t0 && t < d.t1 && R() < 0.12 + d.z * 0.1) { var dir = d.x1 > d.x0 ? 1 : -1; S.p.add({ kind: 'leaf', x: where(d, t) - dir * 6, y: h * GROUND[d.z], vx: -dir * R() * 40, vy: -30 - R() * 50, g: 130, drag: 1, sway: 90, swf: 5, ph: R() * 6, life: 0.8 + R() * 0.4, size: 3 + d.z + R() * 3, rot: R() * 6, vr: (R() - 0.5) * 12, hue: 80 + R() * 50, light: 18 + R() * 10, hold: 4 }); } });
				if (t > 0.6 && t < 4.2 && R() < 0.05) S.p.add({ kind: 'glow', x: R() * w, y: h * (0.6 + R() * 0.3), vx: (R() - 0.5) * 16, vy: -6, sway: 30, swf: 2, ph: R() * 6, life: 2, size: 1, c: '200,255,130', tw: 4, fadeIn: 0.5 });
			},
			draw: function (t) {
				var g = S.b, vis = env(t, 0, 0.7, 4.45, 5.15); g.save(); g.globalAlpha = vis;
				stars.forEach(function (s) { g.fillStyle = 'rgba(225,235,255,' + (0.35 + 0.4 * Math.sin(t * 2.4 + s[3])) + ')'; g.beginPath(); g.arc(s[0], s[1], s[2], 0, TAU); g.fill(); });
				var yM = my + (1 - out3(seg(t, 0, 1.1))) * h * 0.4; g.save(); g.globalCompositeOperation = 'lighter'; glow(g, mx, yM, mr * 5.5, '150,185,255', 0.55); g.restore(); g.fillStyle = '#e9effc'; g.beginPath(); g.arc(mx, yM, mr, 0, TAU); g.fill(); g.save(); g.clip(); [[-0.3, -0.2, 0.3], [0.35, 0.25, 0.22], [-0.1, 0.5, 0.16], [0.4, -0.45, 0.14]].forEach(function (c) { glow(g, mx + c[0] * mr, yM + c[1] * mr, c[2] * mr * 1.7, '140,155,190', 0.6); }); g.restore();
				layers.forEach(function (tr, L) {
					var off = (1 - out3(seg(t, 0.05 + L * 0.1, 1 + L * 0.1))) * h * 0.55, gy = h * GROUND[L] + off;
					if (L === 2) run(g, 2, t, true);
					g.fillStyle = ['#2c426b', '#172846', '#0a1425'][L]; g.beginPath();
					tr.forEach(function (o) { var top = gy + 3 - o.h * 0.87, sw = Math.sin(t * 1.3 + o.s) * 1.2; for (k = 0; k < 4; k++) { var yy = top + o.h * k * 0.2, ww = o.w * (0.45 + k * 0.32); g.moveTo(o.x + sw * (1 - k * 0.2), yy - o.h * 0.05); g.lineTo(o.x + ww, yy + o.h * 0.27); g.lineTo(o.x - ww, yy + o.h * 0.27); g.closePath(); } g.rect(o.x - 1.5, top + o.h * 0.7, 3, o.h * 0.4); });
					g.moveTo(0, h + 2); for (k = 0; k <= w + 20; k += 20) g.lineTo(k, gy + wob(k * 0.012, L * 3) * 2); g.lineTo(w + 20, h + 2); g.closePath(); g.fill();
					if (L < 2) { g.fillStyle = lin(g, 0, h * 0.45, 0, h, [0, 'rgba(120,155,215,0)', 1, 'rgba(120,155,215,.2)']); g.fillRect(0, 0, w, h); }
					run(g, L, t, false);
				});
				var last = darts[3], fx = t > last.t0 && t < last.t1 ? where(last, t) : -999;
				grass.forEach(function (o) { var push = 9 * Math.exp(-Math.abs(o.x - fx) / 22), hh = o.h * outBack(seg(t, 0.2, 0.9)), tx = o.x + o.b + Math.sin(t * 1.8 + o.s + o.x * 0.02) * 3 + push; g.beginPath(); g.moveTo(o.x - o.w, h + 2); g.quadraticCurveTo(o.x - o.w * 0.4, h - hh * 0.6, tx, h - hh); g.quadraticCurveTo(o.x + o.w * 0.6, h - hh * 0.5, o.x + o.w, h + 2); g.fillStyle = o.s > 6 ? '#1a2c2e' : '#070f14'; g.fill(); });
				S.p.draw(g); g.restore();
			}
		};
	};

	/* COLOR: grey rain, a break in the cloud, and seven colors race each other over the whole profile. */
	SCENES.color = function (S) {
		var w = S.w, h = S.h, R = S.rnd, C = ['255,64,72', '255,140,40', '255,222,60', '64,214,96', '48,176,255', '84,96,255', '186,84,255'], tw = clamp(h * 0.05, 6, 11), cx = w / 2, cy = h * 1.12, RX = w * 0.485, RY = h * 1.02, drops = [], heads = [], i;
		for (i = 0; i < Math.round(w / 13); i++) drops.push({ x: R() * w * 1.1, s: R(), v: 1.5 + R() * 0.9, l: 9 + R() * 15 });
		for (i = 0; i < 7; i++) heads.push({ at: 0.75 + [0.1, 0.32, 0, 0.42, 0.2, 0.5, 0.06][i], d: 1.15 + R() * 0.25 });
		function pt(u, i) { var a = Math.PI * (1 - u), o = i * tw; return [cx + Math.cos(a) * (RX - o), cy - Math.sin(a) * (RY - o)]; }
		function head(i, t) { var x = seg(t, heads[i].at, heads[i].at + heads[i].d); return x * x * (3 - 2 * x); }
		function tail(i, t) { return in3(seg(t, 3.75 + i * 0.05, 4.85 + i * 0.05)); }
		/* full color over the open header, softer where the name has to stay readable */
		function tint(g, i, a) { var z = clamp(S.free0 / w, 0.12, 0.9); return lin(g, 0, 0, w, 0, [0, rgba(C[i], a * 0.8), z * 0.3, rgba(C[i], a * 0.42), z * 0.86, rgba(C[i], a * 0.42), Math.min(1, z * 1.12), rgba(C[i], a), 1, rgba(C[i], a)]); }
		function band(g, i, a, b, lw, style, off) { if (b - a < 0.004) return; var n = Math.max(2, Math.ceil((b - a) * 90)); g.beginPath(); for (var k = 0; k <= n; k++) { var q = pt(lerp(a, b, k / n), i + (off || 0)); g[k ? 'lineTo' : 'moveTo'](q[0], q[1]); } g.lineWidth = lw; g.strokeStyle = style; g.stroke(); }
		return {
			dur: 5.5, dim: 0.5, tint: '20,26,44',
			step: function (dt, t) {
				for (i = 0; i < 7; i++) { var u = head(i, t), q, k; if (u > 0.002 && u < 0.995) for (k = 0; k < 2; k++) { q = pt(u, i); S.p.add({ kind: 'glow', x: q[0], y: q[1], vx: (R() - 0.6) * 90, vy: (R() - 0.3) * 80, g: 120, drag: 1, life: 0.5 + R() * 0.7, size: 0.9 + R() * 1.6, c: C[i], tw: 12, ph: R() * 6 }); } if (u >= 0.995 && !heads[i].hit) { heads[i].hit = 1; q = pt(1, i); for (k = 0; k < 16; k++) S.p.add({ kind: 'spark', x: q[0], y: h - 3, vx: -R() * 330 + 60, vy: -90 - R() * 330, g: 560, life: 0.6 + R() * 0.6, size: 1.6, c: C[i], hold: 3 }); } }
				if (t > 2 && t < 4.6 && R() < 0.7) { i = Math.floor(R() * 7); u = 0.1 + R() * 0.85; if (u > tail(i, t)) { q = pt(u, i); S.p.add({ kind: 'glow', x: q[0], y: q[1], vx: (R() - 0.5) * 12, vy: 10 + R() * 26, life: 1.1, size: 0.9 + R() * 1.1, c: R() < 0.4 ? '255,255,255' : C[i], tw: 9, ph: R() * 6, fadeIn: 0.15 }); } }
			},
			draw: function (t) {
				var g = S.b, wet = env(t, 0, 0.4, 1.3, 2.6), sun = env(t, 0.5, 1.8, 3.9, 5.1), k; g.save(); g.lineCap = 'round';
				g.strokeStyle = 'rgba(200,216,240,' + 0.34 * wet + ')'; g.lineWidth = 1; g.beginPath(); drops.forEach(function (d) { var y = ((d.s + t * d.v) % 1) * (h + 40) - 20, x = d.x - y * 0.14; g.moveTo(x, y); g.lineTo(x + d.l * 0.14, y - d.l); }); g.stroke();
				g.globalCompositeOperation = 'lighter'; glow(g, w * 0.72, -h * 0.1, w * 0.4, '255,236,190', sun * 0.42, h * 1.1);
				for (k = 0; k < 6; k++) { var x = w * (0.5 + k * 0.085) + Math.sin(t * 0.6 + k) * 10; g.fillStyle = lin(g, 0, 0, 0, h, [0, 'rgba(255,244,210,' + 0.15 * sun * (0.6 + 0.4 * Math.sin(t * 1.2 + k * 2)) + ')', 1, 'rgba(255,244,210,0)']); g.beginPath(); g.moveTo(x, 0); g.lineTo(x + 22, 0); g.lineTo(x + 70 + k * 12, h); g.lineTo(x - 30 + k * 12, h); g.fill(); }
				g.lineCap = 'butt'; g.lineJoin = 'round';
				for (i = 0; i < 7; i++) { var b = head(i, t), a = tail(i, t); if (b > a) band(g, i, a, b, tw * 3.6, tint(g, i, 0.1)); }
				g.globalCompositeOperation = 'source-over';
				for (i = 0; i < 7; i++) { b = head(i, t); a = tail(i, t); if (b > a) band(g, i, a, b, tw * 1.12, tint(g, i, 0.88)); }
				g.globalCompositeOperation = 'lighter';
				for (i = 0; i < 7; i++) { b = head(i, t); a = tail(i, t); if (b > a) { band(g, i, a, b, tw * 0.28, 'rgba(255,255,255,.13)', -0.22); if (b < 0.999) { band(g, i, Math.max(a, b - 0.09), b, tw * 0.5, 'rgba(255,255,255,.55)'); var q = pt(b, i); glow(g, q[0], q[1], tw * 4.5, C[i], 0.9); glow(g, q[0], q[1], tw * 1.6, '255,255,255', 1); } } }
				/* a band of light runs once along the finished bow */
				var sh = seg(t, 2.5, 3.5); if (sh > 0 && sh < 1) { var e = lerp(-0.1, 1.1, sh); for (k = 0; k < 7; k++) { q = pt(clamp(e, 0, 1), k); glow(g, q[0], q[1], tw * 5, '255,255,255', 0.28 * Math.sin(sh * Math.PI)); } }
				S.p.draw(g); g.restore();
			}
		};
	};

	/* MONSTER: runes flare across the header. Each one's strokes run together into a line, the line opens, and it is an eye. */
	/* Invented glyphs on purpose: several historical runes have been taken up as hate symbols. */
	var GLYPHS = [
		[[[0, -0.95], [0.5, -0.35], [0, 0.25], [-0.5, -0.35], [0, -0.95]], [[0, 0.25], [0, 1]], [[-0.38, 0.62], [0.38, 0.62]]],
		[[[-0.6, -0.9], [0.6, -0.45], [-0.6, 0.05], [0.6, 0.5]], [[-0.6, 0.05], [-0.6, 1]], [[0.15, 0.95], [0.6, 0.95]]],
		[[[-0.65, 0.95], [0, -0.95], [0.65, 0.95]], [[-0.8, 0.25], [0.8, 0.25]], [[-0.25, 0.7], [0.25, 0.7]]],
		[[[-0.6, -0.95], [-0.6, 0.95]], [[-0.6, -0.55], [0.55, 0], [-0.6, 0.55]], [[0.6, -0.95], [0.6, -0.4]], [[0.6, 0.4], [0.6, 0.95]]],
		[[[-0.6, -0.9], [0.6, -0.9], [-0.6, 0.9], [0.6, 0.9], [-0.6, -0.9]], [[-0.85, 0], [-0.3, 0]], [[0.3, 0], [0.85, 0]]],
		[[[0.6, -0.95], [-0.5, -0.5], [-0.5, 0.5], [0.6, 0.95]], [[0, -0.3], [0.6, 0], [0, 0.3], [0, -0.3]]],
		[[[-0.6, -0.95], [0, -0.35], [0.6, -0.95]], [[-0.6, 0.95], [0, 0.35], [0.6, 0.95]], [[0, -0.35], [0, 0.35]], [[-0.7, -0.2], [-0.7, 0.2]], [[0.7, -0.2], [0.7, 0.2]]]
	];
	function along(pts, u) { /* point at a fraction of a polyline's length */
		var L = [0], k; for (k = 1; k < pts.length; k++) L.push(L[k - 1] + Math.hypot(pts[k][0] - pts[k - 1][0], pts[k][1] - pts[k - 1][1]));
		var d = u * L[L.length - 1]; for (k = 1; k < pts.length - 1 && L[k] < d; k++);
		var q = clamp((d - L[k - 1]) / (L[k] - L[k - 1]), 0, 1); return [lerp(pts[k - 1][0], pts[k][0], q), lerp(pts[k - 1][1], pts[k][1], q)];
	}
	/** A canvas for something drawn once and reused: w by h units, origin at ox,oy, one unit = u pixels. */
	function offscreen(w, h, ox, oy, u) { var c = document.createElement('canvas'), g; c.width = Math.ceil(w * u * 2); c.height = Math.ceil(h * u * 2); g = c.getContext('2d'); g.scale(u * 2, u * 2); g.translate(ox, oy); g.lineJoin = g.lineCap = 'round'; return { c: c, g: g, w: w * u, h: h * u, ox: ox * u, oy: oy * u }; }
	function stamp(g, o) { g.drawImage(o.c, -o.ox, -o.oy, o.w, o.h); }
	/** Iris with fibres and a dark rim; radius 1 at the origin. */
	function irisSprite(r, C, rnd) {
		var o = offscreen(2.1, 2.1, 1.05, 1.05, r), g = o.g, i, d = g.createRadialGradient(0, 0, 0.08, 0, 0, 1); d.addColorStop(0, C[0]); d.addColorStop(0.42, C[1]); d.addColorStop(0.8, C[2]); d.addColorStop(1, '#0a0204');
		g.fillStyle = d; g.beginPath(); g.arc(0, 0, 1, 0, TAU); g.fill();
		for (i = 0; i < 70; i++) { var a = i / 70 * TAU + rnd() * 0.06, r0 = 0.2 + rnd() * 0.15, r1 = 0.55 + rnd() * 0.38; g.strokeStyle = i % 2 ? 'rgba(255,244,190,.32)' : 'rgba(30,4,2,.4)'; g.lineWidth = 0.018 + rnd() * 0.02; g.beginPath(); g.moveTo(Math.cos(a) * r0, Math.sin(a) * r0); g.quadraticCurveTo(Math.cos(a + 0.06) * (r0 + r1) / 2, Math.sin(a + 0.06) * (r0 + r1) / 2, Math.cos(a) * r1, Math.sin(a) * r1); g.stroke(); }
		return o;
	}
	SCENES.monster = function (S) {
		var w = S.w, h = S.h, R = S.rnd, RUNE = '96,255,206', STARE = 3.05, marks = [], i, tries, PAL = [{ g: '255,176,40', c: ['#fff3a0', '#ffb428', '#b83a08'] }, { g: '255,70,44', c: ['#ffd08a', '#ff4a24', '#7c0a10'] }, { g: '176,255,60', c: ['#f6ffb0', '#a8e62a', '#2f6d12'] }];
		var irises = PAL.map(function (q) { return irisSprite(24, q.c, R); }), want = clamp(Math.round(w / 58), 7, 30);
		for (tries = 0; marks.length < want && tries < 1500; tries++) {
			var r = (marks.length < 3 ? 34 : 15 + R() * 16) * clamp(h / 170, 0.8, 1.15) * (S.text ? 0.85 : 1), x = R() * w, y = r * 0.95 + R() * (h - r * 1.9);
			if (x < r * 1.1 || x > w - r * 1.1 || Math.hypot(x - S.av.x, y - S.av.y) < S.av.r + r || (!S.text && x > S.free1 - r * 0.6)) continue;
			if (marks.length < 3 && tries < 500) { if (x < S.free0 + r) continue; } /* the largest go where nothing covers them */
			if (S.text) { if (marks.length < 3 && tries > 150) r *= 0.75; if (S.busy.some(function (q) { return x + r * 0.95 > q.l && x - r * 0.95 < q.r && y + r * 0.55 > q.t && y - r * 0.65 < q.b; })) continue; }
			if (marks.some(function (m) { return Math.hypot((m.x - x) * 0.86, m.y - y) < (m.r + r) * 0.98; })) continue;
			marks.push({ x: x, y: y, r: r, dim: x < S.free0 - 14 && !S.text ? 0.5 : 1, glyph: GLYPHS[Math.floor(R() * GLYPHS.length)], rot: (R() - 0.5) * 0.4, tilt: (R() < 0.5 ? -1 : 1), pal: R() < 0.5 ? 0 : R() < 0.6 ? 1 : 2, s: R() * 20, at: 0 });
		}
		marks.forEach(function (m) { m.at = 0.25 + 1.55 * clamp(m.x / w * 0.65 + R() * 0.35, 0, 1); m.turn = m.at + 0.72 + R() * 0.2; m.shut = 3.7 + R() * 0.95; m.blink = m.turn + 0.75 + R() * 0.3; m.look = [[(R() - 0.5) * 1.5, (R() - 0.5) * 0.8], [(R() - 0.5) * 1.6, (R() - 0.5) * 0.8]]; });
		function lids(u, open) { var b = Math.pow(1 - u * u, 0.75), slit = 0.13 * (1 - u * u); return [lerp(slit, -0.6 * b * (1 - 0.42 * u) + 0.1 * u, open), lerp(slit, 0.46 * b * (1 + 0.18 * u) + 0.1 * u, open)]; }
		function outline(g, open, r, grow) { var k, q; g.beginPath(); for (k = 0; k <= 28; k++) { q = k / 14 - 1; g.lineTo(q * r * (1 + grow), lids(q, open)[0] * r - grow * r); } for (k = 28; k >= 0; k--) { q = k / 14 - 1; g.lineTo(q * r * (1 + grow), lids(q, open)[1] * r + grow * r); } g.closePath(); }
		function neon(g, path, c, a, lw) { [[7, 0.12], [3.2, 0.3], [1.3, 0.95]].forEach(function (z) { path(); g.strokeStyle = rgba(c, a * z[1]); g.lineWidth = lw * z[0]; g.stroke(); }); path(); g.strokeStyle = rgba('255,255,255', a * 0.85); g.lineWidth = lw * 0.5; g.stroke(); }
		function openness(m, t) { var o = outBack(seg(t, m.turn + 0.3, m.turn + 0.55)) * (1 - in3(seg(t, m.shut, m.shut + 0.2))); if (m.blink < STARE - 0.25) o *= clamp(Math.abs(t - m.blink) / 0.09, 0, 1); return clamp(o, 0, 1.1); }
		function gaze(m, t) { var a = m.look[0], b = m.look[1], k = smooth(t, m.turn + 0.95, m.turn + 1.05), z = smooth(t, STARE, STARE + 0.09); return [lerp(lerp(a[0], b[0], k), 0, z), lerp(lerp(a[1], b[1], k), 0.04, z)]; }
		function eye(g, m, t, open) {
			var r = m.r, q = PAL[m.pal], v = gaze(m, t), k, z = smooth(t, STARE, STARE + 0.12), ir = r * 0.52;
			g.save(); g.globalCompositeOperation = 'lighter'; glow(g, 0, 0, r * 2.1, q.g, (0.34 + 0.12 * z) * Math.min(1, open), r * 1.5); g.restore();
			outline(g, open, r, 0.13); g.fillStyle = lin(g, 0, -r * 0.7, 0, r * 0.6, [0, '#2a1a2c', 0.5, '#0b050d', 1, '#1e1020']); g.fill(); /* socket */
			g.save(); outline(g, open, r, 0); g.clip();
			g.fillStyle = lin(g, 0, -r * 0.6, 0, r * 0.5, [0, '#2b0508', 0.4, '#8c3a26', 0.75, '#c98a58', 1, '#5a1512']); g.fillRect(-r, -r, r * 2, r * 2);
			g.strokeStyle = 'rgba(120,6,10,.75)'; g.lineWidth = Math.max(0.5, r * 0.022); for (k = 0; k < 12; k++) { var d = k % 2 ? 1 : -1, yy = ((k * 7) % 12 / 12 - 0.5) * r * 0.75; g.beginPath(); g.moveTo(d * r, yy * 0.4); g.quadraticCurveTo(d * r * 0.8, yy + Math.sin(k * 5 + m.s) * r * 0.1, d * r * (0.52 + 0.1 * Math.sin(k * 3)), yy * 0.9); g.stroke(); }
			g.save(); g.translate(v[0] * r * 0.38, v[1] * r * 0.24); g.scale(ir / 24, ir / 24); stamp(g, irises[m.pal]); g.restore();
			var px = v[0] * r * 0.38, py = v[1] * r * 0.24, pw = ir * lerp(0.26, 0.12, z) * (1 + 0.1 * Math.sin(t * 9 + m.s)); g.fillStyle = '#050102'; g.beginPath(); g.moveTo(px, py - ir * 0.92); g.quadraticCurveTo(px + pw * 1.8, py, px, py + ir * 0.92); g.quadraticCurveTo(px - pw * 1.8, py, px, py - ir * 0.92); g.fill();
			g.save(); g.globalCompositeOperation = 'lighter'; glow(g, px, py, ir * 1.5, q.g, 0.22 + 0.3 * z); g.restore();
			g.fillStyle = 'rgba(255,255,255,.88)'; g.beginPath(); g.ellipse(px - ir * 0.36, py - ir * 0.34, ir * 0.16, ir * 0.1, -0.6, 0, TAU); g.fill(); g.fillStyle = 'rgba(255,255,255,.35)'; g.beginPath(); g.arc(px + ir * 0.34, py + ir * 0.38, ir * 0.07, 0, TAU); g.fill();
			g.beginPath(); for (k = 0; k <= 20; k++) { var u = k / 10 - 1; g.lineTo(u * r, lids(u, open)[0] * r); } for (k = 20; k >= 0; k--) { u = k / 10 - 1; g.lineTo(u * r, lids(u, open)[0] * r + r * 0.2 * (1 - u * u)); } g.closePath(); g.fillStyle = 'rgba(4,0,4,.6)'; g.fill(); g.restore(); /* shade under the lid */
			/* heavy brow ridge and barbs */
			g.lineCap = 'round'; for (var e = 0; e < 2; e++) { g.beginPath(); for (k = 0; k <= 24; k++) { u = k / 12 - 1; g.lineTo(u * r * 1.05, lids(u, open)[0] * r - r * (0.05 + e * 0.13)); } g.strokeStyle = e ? 'rgba(90,60,100,.55)' : '#0a050c'; g.lineWidth = r * (e ? 0.045 : 0.13 * Math.min(1, open)); g.stroke(); }
			g.fillStyle = '#0a050c'; for (k = 0; k < 6; k++) { u = -0.8 + k * 0.32; yy = lids(u, open)[0] * r - r * 0.06; g.beginPath(); g.moveTo(u * r - r * 0.06, yy); g.lineTo(u * r * 1.16, yy - r * (0.13 + 0.09 * Math.sin(k * 2 + m.s)) * open); g.lineTo(u * r + r * 0.07, yy); g.fill(); }
			g.save(); outline(g, open, r, 0.015); g.strokeStyle = rgba(q.g, 0.55); g.lineWidth = Math.max(0.7, r * 0.035); g.stroke(); g.restore();
		}
		return {
			dur: 5.5, dim: 0.72, tint: '10,5,18',
			step: function (dt, t) {
				marks.forEach(function (m) {
					var k, a, v; if (!m.lit && t >= m.at) { m.lit = 1; for (k = 0; k < 10; k++) { a = R() * TAU; v = 30 + R() * 130; S.p.add({ kind: 'spark', x: m.x, y: m.y, vx: Math.cos(a) * v, vy: Math.sin(a) * v, drag: 2.5, life: 0.35 + R() * 0.35, size: 1.1, c: RUNE, alpha: m.dim }); } }
					if (!m.gone && t >= m.shut + 0.2) { m.gone = 1; for (k = 0; k < 8; k++) { S.p.add({ kind: 'puff', x: m.x + (R() - 0.5) * m.r * 1.8, y: m.y, vx: (R() - 0.5) * 24, vy: -10 - R() * 26, sway: 40, swf: 3, ph: R() * 6, life: 0.8 + R() * 0.4, size: m.r * (0.2 + R() * 0.3), grow: 1.5, c: '52,30,66', alpha: 0.42 * m.dim, hold: 1 }); if (k % 2) S.p.add({ kind: 'glow', x: m.x + (R() - 0.5) * m.r * 1.8, y: m.y, vx: (R() - 0.5) * 20, vy: -14 - R() * 30, life: 0.7, size: 0.9, c: PAL[m.pal].g, tw: 10, alpha: m.dim }); } }
				});
				if (t < 4.4 && R() < 0.14) S.p.add({ kind: 'puff', x: R() * w, y: h * (0.6 + R() * 0.5), vx: (R() - 0.5) * 26, vy: -5, life: 2.2, size: 44 + R() * 50, flat: 0.45, grow: 0.6, c: '58,24,74', alpha: 0.28, fadeIn: 0.7, hold: 1 });
			},
			draw: function (t) {
				var g = S.b; g.save(); S.p.draw(g);
				marks.forEach(function (m) {
					if (t < m.at || t > m.shut + 0.42) return; var r = m.r, mo = smooth(t, m.turn, m.turn + 0.32), op = openness(m, t), pop = outBack(seg(t, m.at, m.at + 0.24)), end = 1 - seg(t, m.shut + 0.18, m.shut + 0.42), warm = smooth(t, m.turn + 0.12, m.turn + 0.34);
					g.save(); g.translate(m.x, m.y); g.globalAlpha = m.dim; var fl = seg(t, m.at, m.at + 0.45); if (fl < 1) { g.save(); g.globalCompositeOperation = 'lighter'; g.strokeStyle = rgba(RUNE, 0.7 * (1 - fl)); g.lineWidth = 3 * (1 - fl); g.beginPath(); g.arc(0, 0, out3(fl) * r * 1.7, 0, TAU); g.stroke(); glow(g, 0, 0, r * 2.4, RUNE, (1 - fl) * 0.7); g.restore(); }
					g.scale(m.tilt, 1); g.rotate(lerp(m.rot, 0.1, mo)); g.lineCap = g.lineJoin = 'round';
					if (op > 0.05) eye(g, m, t, op);
					else { g.globalCompositeOperation = 'lighter'; /* the rune, then its strokes run together into the closed lid */
						var c = warm > 0.5 ? PAL[m.pal].g : RUNE, fk = 0.82 + 0.18 * Math.sin(t * 17 + m.s) * Math.sin(t * 5 + m.s), draw = seg(t, m.at, m.at + 0.34), n = m.glyph.length, a = (t < m.shut ? fk : end); glow(g, 0, 0, r * 1.9, c, 0.3 * a);
						m.glyph.forEach(function (st, k) { neon(g, function () { g.beginPath(); for (var j = 0; j <= 16; j++) { var p = along(st, j / 16 * draw), u = ((k + j / 16) / n * 2 - 1) * (t < m.shut ? 1 : lerp(0.15, 1, end)); g.lineTo(lerp(p[0] * r * 0.72 * pop, u * r, mo), lerp(p[1] * r * 0.8 * pop, lids(u, 0)[0] * r, mo)); } }, c, a, Math.max(1, r * 0.06)); });
					}
					g.restore();
				}); g.restore();
			}
		};
	};

	/* MONK: arrows come in from both sides, and one spinning staff turns every one of them away. */
	function staff(g, L) { /* centred on the origin, lying along x */
		var r = L * 0.0215, i, x; g.save(); g.lineJoin = 'round';
		g.fillStyle = lin(g, 0, -r, 0, r, [0, '#e9b878', 0.28, '#b87a3c', 0.7, '#6d3f1a', 1, '#2c1608']); g.beginPath(); g.moveTo(-L / 2, -r * 0.8); g.quadraticCurveTo(0, -r * 1.25, L / 2, -r * 0.8); g.lineTo(L / 2, r * 0.8); g.quadraticCurveTo(0, r * 1.25, -L / 2, r * 0.8); g.closePath(); g.fill(); g.strokeStyle = 'rgba(26,12,4,.7)'; g.lineWidth = 0.8; g.stroke();
		g.strokeStyle = 'rgba(70,34,10,.5)'; g.lineWidth = 0.6; for (i = 0; i < 9; i++) { x = -L * 0.44 + i * L * 0.105; g.beginPath(); g.moveTo(x, -r * 0.3 + (i % 3) * r * 0.35); g.quadraticCurveTo(x + L * 0.04, -r * 0.55 + (i % 2) * r * 0.5, x + L * 0.085, (i % 3 - 1) * r * 0.4); g.stroke(); }
		g.fillStyle = lin(g, 0, -r * 1.35, 0, r * 1.35, [0, '#c9503a', 0.4, '#8f2a20', 1, '#36090a']); g.fillRect(-L * 0.11, -r * 1.3, L * 0.22, r * 2.6); g.strokeStyle = 'rgba(255,196,150,.5)'; g.lineWidth = 0.9; for (x = -L * 0.105; x < L * 0.105; x += r * 1.15) { g.beginPath(); g.moveTo(x, r * 1.3); g.lineTo(x + r * 0.8, -r * 1.3); g.stroke(); }
		[-1, 1].forEach(function (d) { g.save(); g.scale(d, 1); g.fillStyle = lin(g, 0, -r * 1.4, 0, r * 1.4, [0, '#fff2c2', 0.3, '#e3ae48', 0.75, '#845414', 1, '#2f1a06']); g.fillRect(L * 0.445, -r * 1.35, L * 0.06, r * 2.7); g.fillRect(L * 0.415, -r * 1.25, L * 0.01, r * 2.5); g.restore(); }); g.restore();
	}
	SCENES.monk = function (S) {
		var w = S.w, h = S.h, R = S.rnd, cx = S.fx, cy = h * 0.5, L = Math.min(h * 1.16, S.fw * 0.5, w * 0.6), AL = clamp(L * 0.42, 46, 84), V = Math.max(w, 700) * 1.15, END = 3.62, PLANT = 3.98, planted = 0, G = '255,206,130', shots = [], keys = [[0.1, -1.2]], bristles = [], i, last;
		for (i = 0; i < 26; i++) { var bo = (i / 25) * 2 - 1, dryer = R(); bristles.push({ o: bo, len: 1 - (0.12 + 0.4 * dryer) * (0.35 + 0.65 * Math.abs(bo)), a: 0.3 + R() * 0.45, w: 0.0035 + R() * 0.0045, dash: dryer > 0.55 ? [L * (0.5 + R()), L * (0.02 + R() * 0.05)] : [] }); }
		/* [time, side it comes from, height on the staff] ; the staff only ever turns forwards, meeting each arrow with whichever end is nearer */
		[[1, -1, -0.35], [1.32, 1, 0.3], [1.64, -1, 0.25], [1.92, 1, -0.4], [2.2, -1, -0.1], [2.42, 1, 0.12], [2.6, -1, 0.42], [2.76, 1, -0.25], [2.92, -1, -0.45], [3.08, 1, 0.35], [3.24, -1, 0.05], [3.4, 1, -0.1]].forEach(function (q) {
			var a = q[1] > 0 ? q[2] : Math.PI - q[2]; last = keys[keys.length - 1][1]; while (a < last + 1.25) a += Math.PI; while (a - Math.PI > last + 1.25) a -= Math.PI;
			keys.push([q[0], a]); shots.push({ t: q[0], d: q[1], x: cx + q[1] * Math.cos(q[2]) * L * 0.46, y: cy + Math.sin(q[2]) * L * 0.46, tilt: (R() - 0.5) * 0.16, snap: R() < 0.3 });
		});
		last = keys[keys.length - 1][1]; var stop = Math.PI / 2; while (stop < last + 1) stop += Math.PI; keys.push([END, stop]);
		function ang(t) { for (var k = 1; k < keys.length; k++) if (t < keys[k][0]) { var u = seg(t, keys[k - 1][0], keys[k][0]), slow = keys[k][0] - keys[k - 1][0] > 0.25 && k < keys.length - 1; return lerp(keys[k - 1][1], keys[k][1], k === keys.length - 1 ? out3(u) : slow ? lerp(u, u * u * u, 0.65) : u); } return stop; }
		function centre(t) { return cy - Math.sin(seg(t, 3.5, PLANT) * Math.PI) * h * 0.1 + (h * 0.97 - L / 2 - cy) * in3(seg(t, 3.72, PLANT)); }
		return {
			dur: 5.3, dim: 0.58, tint: '26,18,16',
			step: function (dt, t) {
				shots.forEach(function (q) {
					if (!q.hit && t >= q.t) { /* thrown back the way it came, tumbling */
						q.hit = 1; S.shake(2.4); var s = Math.sin(ang(t)) * q.d > 0 ? 1 : -1, n = q.snap ? 2 : 1; q.bits = [];
						for (var k = 0; k < n; k++) q.bits.push({ x: q.x + q.d * AL * (n > 1 ? 0.25 + k * 0.5 : 0.5), y: q.y, vx: q.d * (90 + R() * 260), vy: (R() < 0.7 ? -1 : s) * (110 + R() * 190), a: (q.d > 0 ? Math.PI : 0) + q.tilt, va: (R() < 0.5 ? -1 : 1) * (9 + R() * 13), half: n > 1 ? k + 1 : 0 });
						for (k = 0; k < 15; k++) { var a = R() * TAU, v = 60 + R() * 300; S.p.add({ kind: 'spark', x: q.x, y: q.y, vx: Math.cos(a) * v + q.d * 90, vy: Math.sin(a) * v, g: 380, drag: 1.4, life: 0.25 + R() * 0.4, size: 1.3, c: G }); if (k < 5) S.p.add({ kind: 'chip', x: q.x, y: q.y, vx: q.d * R() * 200, vy: -40 - R() * 170, g: 560, life: 0.9, size: 1.3 + R() * 2, rot: R() * 6, vr: 14, col: '#c08a4d', hold: 4 }); }
					}
					if (q.bits) q.bits.forEach(function (b) { b.vy += 560 * dt; b.x += b.vx * dt; b.y += b.vy * dt; b.a += b.va * dt; });
				});
				if (!planted && t >= PLANT) { planted = 1; S.shake(7); for (i = 0; i < 26; i++) { var d = i % 2 ? 1 : -1; S.p.add({ kind: 'puff', x: cx + d * R() * 14, y: h * 0.97, vx: d * (40 + R() * 260), vy: -4 - R() * 22, drag: 2.2, life: 1.1, size: 12 + R() * 16, flat: 0.5, grow: 1.6, c: '196,166,132', alpha: 0.3, hold: 1 }); } }
				if (t > 2.3 && t < 4.4 && R() < 0.16) S.p.add({ kind: 'petal', x: cx + (R() - 0.3) * S.fw * 0.9, y: -8, vx: -20 - R() * 40, vy: 26 + R() * 30, sway: 90, swf: 2.6, ph: R() * 6, life: 2, size: 7 + R() * 5, rot: R() * 6, vr: 1.6, col: '#f3a6b8', c2: '#fff1f3', hold: 5 });
			},
			draw: function (t) {
				var g = S.b, vis = env(t, 0.1, 0.45, 4.5, 5.2), a = ang(t), y = centre(t), sp = clamp(Math.abs(a - ang(t - 0.02)) / 0.02, 0, 40), k; g.save(); g.globalAlpha = vis;
				/* the circle the staff has drawn: one brush stroke, thick to dry */
				var on = smooth(t, 2.15, 3.6), rr = L * 0.5; if (on > 0) { g.save(); g.translate(cx, cy); g.rotate(-1.9); g.lineCap = 'round'; g.globalCompositeOperation = 'lighter'; glow(g, 0, 0, rr * 1.7, G, 0.24 * on); g.globalCompositeOperation = 'source-over'; g.lineCap = 'round'; bristles.forEach(function (b) { var end = TAU * 0.95 * on * b.len, n = Math.max(2, Math.ceil(end * 14)); g.beginPath(); for (i = 0; i <= n; i++) { var u = i / n * end / (TAU * 0.95), q = u * TAU * 0.95, rad = rr * 0.93 + b.o * L * (0.036 - u * 0.012) * smooth(u, -0.03, 0.05) + wob(u * 6, 3) * 1.8; g[i ? 'lineTo' : 'moveTo'](Math.cos(q) * rad, Math.sin(q) * rad); } g.setLineDash(b.dash); g.strokeStyle = rgba('250,224,180', b.a); g.lineWidth = L * b.w; g.stroke(); }); g.setLineDash([]); g.restore(); }
				/* incoming arrows */
				shots.forEach(function (q) {
					var d = q.t - t; if (d > 0) { var X = q.x + q.d * V * d, Y = q.y - Math.sin(q.tilt) * V * d * 0.6; if (X < -AL * 2 || X > w + AL * 2) return; g.save(); g.translate(X, Y); g.rotate((q.d > 0 ? Math.PI : 0) + (q.d > 0 ? -1 : 1) * Math.sin(q.tilt) * 0.6); g.save(); g.globalCompositeOperation = 'lighter'; g.fillStyle = lin(g, -AL * 3.4, 0, -AL * 0.8, 0, [0, 'rgba(255,240,215,0)', 1, 'rgba(255,240,215,.5)']); g.fillRect(-AL * 3.4, -0.9, AL * 2.6, 1.8); g.restore(); arrow(g, AL, 0); g.restore(); }
					else if (q.bits) q.bits.forEach(function (b) { if (b.y > h + AL) return; g.save(); g.globalAlpha = vis * (1 - smooth(t, q.t + 0.8, q.t + 1.3)); g.translate(b.x, b.y); g.rotate(b.a); g.translate(b.half === 2 ? AL * 0.75 : b.half ? AL * 0.25 : AL * 0.5, 0); if (b.half) { g.beginPath(); if (b.half === 1) g.rect(-AL * 0.5, -20, AL, 40); else g.rect(-AL * 1.1, -20, AL * 0.6, 40); g.clip(); } arrow(g, AL, 0); g.restore(); });
				});
				/* the sweep behind the staff */
				if (sp > 3) { var bl = clamp(sp / 22, 0, 1), arc = a - ang(t - 0.05); g.save(); g.translate(cx, y); g.globalCompositeOperation = 'lighter'; for (var e = 0; e < 2; e++) for (k = 0; k < 14; k++) { var a1 = a + e * Math.PI - arc * k / 14, a0 = a1 - arc / 14; g.fillStyle = rgba(G, 0.24 * bl * Math.pow(1 - k / 14, 1.4)); g.beginPath(); g.arc(0, 0, L * 0.5, a0, a1); g.arc(0, 0, L * 0.14, a1, a0, true); g.fill(); g.strokeStyle = rgba('255,244,220', 0.8 * bl * (1 - k / 14)); g.lineWidth = 2; g.beginPath(); g.arc(0, 0, L * 0.49, a0, a1); g.stroke(); } g.restore(); }
				for (k = sp > 6 ? 3 : 0; k >= 0; k--) { g.save(); g.globalAlpha = vis * (k ? 0.16 : 1); g.translate(cx, y); g.rotate(ang(t - k * 0.009)); staff(g, L); g.restore(); }
				shots.forEach(function (q) { var f = t - q.t; if (f >= 0 && f < 0.3) { g.save(); g.globalCompositeOperation = 'lighter'; glow(g, q.x, q.y, 40 * (1 - f), G, 1 - f / 0.3); g.strokeStyle = rgba('255,240,210', 0.9 * (1 - f / 0.3)); g.lineWidth = 3 * (1 - f / 0.3); g.beginPath(); g.arc(q.x, q.y, out3(f / 0.3) * 30, 0, TAU); g.stroke(); g.restore(); glint(g, q.x, q.y, 15, 1 - f / 0.3); } });
				if (planted) { var pq = seg(t, PLANT, PLANT + 0.8); if (pq < 1) { g.save(); g.globalCompositeOperation = 'lighter'; g.strokeStyle = rgba(G, 0.8 * (1 - pq)); g.lineWidth = 5 * (1 - pq); g.beginPath(); g.ellipse(cx, h * 0.97, out3(pq) * S.fw * 0.42, out3(pq) * h * 0.16, 0, 0, TAU); g.stroke(); g.restore(); } glint(g, cx, y - L * 0.47, 13, env(t, 4.05, 4.25, 4.3, 4.6)); }
				S.p.draw(g); g.restore();
			}
		};
	};

	/* REEVE: a staff comes down in the middle, and as it turns it winds a black and a yellow ribbon around itself, barber-pole fashion. */
	SCENES.reeve = function (S) {
		var w = S.w, h = S.h, R = S.rnd, cx = S.text ? w * 0.885 : clamp(w / 2, S.free0 + 50, Math.max(S.free0 + 50, S.free1 - 50)), r = clamp(h * 0.078, 12, 16), P = r * 3.1, top = h * 0.235, bot = h * 0.875, W = Math.max(cx, w - cx) + 80, LAND = 0.85, WIND = 1.35; /* WIND: the ribbons touch the staff and catch at once */
		var END = TAU * (bot - top) / P, RATE = END / 1.65, phi = 0, tip = 0, landed = 0, tied = 0, tiedAt = 9, GOLD = '255,208,72';
		var RIB = [{ d: -1, a: 0, c: '#131217', c2: '#3b3944', edge: 'rgba(150,146,164,.7)' }, { d: 1, a: Math.PI, c: '#ffc814', c2: '#b97f04', edge: 'rgba(255,244,190,.8)' }];
		function level(a) { return top + P * 0.25 + P * a / TAU; } /* height of the ribbon laid down when the staff had turned through a */
		function drop(t) { return -h * 1.15 * (1 - in3(seg(t, 0.2, LAND))) - (t > LAND ? Math.abs(Math.sin((t - LAND) * 15)) * 7 * Math.exp(-(t - LAND) * 7) : 0); }
		function loose(g, q, t, from, to) { /* the part still in the air, measured outwards from the staff */
			var y0 = clamp(level(Math.min(phi, END)), top, bot + h * 0.03), n = Math.ceil((to - from) / 9), k, L = [], amp = h * 0.15; if (n < 1) return;
			for (k = 0; k <= n; k++) { var d = lerp(from, to, k / n), m = 1 - Math.exp(-d / 90), tw = Math.cos(d / 105 - t * 2.6 + q.a), wave = d / 88 - t * 5.2 + q.a * 0.6; L.push({ x: cx + q.d * d, y: y0 + 16 * (1 - Math.exp(-d / 40)) + Math.sin(wave) * amp * m + (h * 0.5 - y0) * m * 0.55, hw: P / 4 * (0.12 + 0.88 * Math.sqrt(Math.abs(lerp(1, tw, m)))), tw: lerp(1, tw, m), sh: Math.cos(wave) * m }); }
			for (k = 0; k < n; k++) { var A = L[k], B = L[k + 1], o = q.d * 0.7; g.beginPath(); g.moveTo(A.x - o, A.y - A.hw); g.lineTo(B.x + o, B.y - B.hw); g.lineTo(B.x + o, B.y + B.hw); g.lineTo(A.x - o, A.y + A.hw); g.closePath(); g.fillStyle = A.tw > 0 ? q.c : q.c2; g.fill(); g.fillStyle = A.sh > 0 ? rgba('255,255,255', A.sh * (q.d < 0 ? 0.26 : 0.42)) : rgba('0,0,0', -A.sh * 0.34); g.fill(); }
			g.strokeStyle = q.edge; g.lineWidth = 0.9; [-1, 1].forEach(function (e) { g.beginPath(); L.forEach(function (z) { g.lineTo(z.x, z.y + e * z.hw); }); g.stroke(); });
		}
		function wound(g, q) {
			var s1 = Math.min(phi, END), k, j; if (s1 <= 0) return;
			for (k = Math.floor((phi - s1 + q.a) / TAU) - 1; k <= Math.ceil((phi + q.a) / TAU) + 1; k++) { /* each pass across the front; the angle there is a + phi - s - turn */
				var lo = Math.max(-tip, q.a + phi - k * TAU - Math.PI / 2), hi = Math.min(s1, q.a + phi - k * TAU + Math.PI / 2); if (hi <= lo) continue; g.beginPath();
				for (j = 0; j <= 14; j++) { var u = lerp(lo, hi, j / 14); g.lineTo(cx + r * 1.07 * Math.sin(q.a + phi - k * TAU - u), level(u) - P / 4); } for (j = 14; j >= 0; j--) { u = lerp(lo, hi, j / 14); g.lineTo(cx + r * 1.07 * Math.sin(q.a + phi - k * TAU - u), level(u) + P / 4 + 0.4); } g.closePath(); g.fillStyle = q.c; g.fill();
				g.strokeStyle = q.d < 0 ? 'rgba(120,116,134,.55)' : 'rgba(255,246,200,.75)'; g.lineWidth = 0.9; g.beginPath(); for (j = 0; j <= 14; j++) { u = lerp(lo, hi, j / 14); g.lineTo(cx + r * 1.07 * Math.sin(q.a + phi - k * TAU - u), level(u) - P / 4 + 0.8); } g.stroke();
			}
		}
		function round(g, x, y, ww, hh, st) { g.fillStyle = lin(g, x - ww, 0, x + ww, 0, st); g.beginPath(); g.moveTo(x - ww, y); g.quadraticCurveTo(x, y + ww * 0.22, x + ww, y); g.lineTo(x + ww, y + hh); g.quadraticCurveTo(x, y + hh + ww * 0.22, x - ww, y + hh); g.closePath(); g.fill(); }
		var BRASS = [0, '#4a2c06', 0.16, '#b07a1e', 0.34, '#fff3bd', 0.5, '#e6b03c', 0.78, '#8a5a12', 1, '#3a2204'], WOOD = [0, '#26140a', 0.2, '#7a4a24', 0.36, '#c89259', 0.55, '#8f5b2f', 1, '#22110a'];
		function collars(g) { [[top - h * 0.055, h * 0.06], [bot - h * 0.005, h * 0.06]].forEach(function (c) { round(g, cx, c[0], r * 1.2, c[1], BRASS); round(g, cx, c[0] - 1, r * 1.38, h * 0.014, BRASS); round(g, cx, c[0] + c[1] - h * 0.012, r * 1.38, h * 0.014, BRASS); }); }
		function pole(g, t) {
			var i; round(g, cx, h * 0.17, r, h * 0.79, WOOD);
			g.strokeStyle = 'rgba(40,20,8,.45)'; g.lineWidth = 0.8; for (i = 0; i < 5; i++) { var a = i * 1.26 + phi, x = Math.sin(a) * r * 0.95; if (Math.cos(a) < 0) continue; g.beginPath(); g.moveTo(cx + x, h * 0.2); g.bezierCurveTo(cx + x * 0.8, h * 0.4, cx + x * 1.05, h * 0.65, cx + x * 0.9, h * 0.95); g.stroke(); }
			g.save(); g.beginPath(); g.rect(cx - r * 1.2, top - 2, r * 2.4, bot - top + 4); g.clip(); RIB.forEach(function (q) { wound(g, q); });
			if (phi > 0) { g.fillStyle = lin(g, cx - r * 1.08, 0, cx + r * 1.08, 0, [0, 'rgba(0,0,0,.72)', 0.2, 'rgba(0,0,0,.16)', 0.3, 'rgba(255,255,255,.1)', 0.37, 'rgba(255,255,255,.42)', 0.46, 'rgba(255,255,255,.06)', 0.68, 'rgba(0,0,0,.18)', 1, 'rgba(0,0,0,.76)']); g.fillRect(cx - r * 1.08, top, r * 2.16, Math.min(bot, level(Math.min(phi, END)) + P / 4) - top); } g.restore();
			round(g, cx, h * 0.145, r * 0.62, h * 0.04, BRASS); var by = h * 0.095, br = r * 1.02, d = g.createRadialGradient(cx - br * 0.35, by - br * 0.4, br * 0.08, cx, by, br); d.addColorStop(0, '#fffbe0'); d.addColorStop(0.3, '#ffd65a'); d.addColorStop(0.72, '#b47a16'); d.addColorStop(1, '#3f2405'); g.fillStyle = d; g.beginPath(); g.arc(cx, by, br, 0, TAU); g.fill();
			g.fillStyle = lin(g, cx - r, 0, cx + r, 0, BRASS); g.beginPath(); g.moveTo(cx - r, h * 0.945); g.lineTo(cx + r, h * 0.945); g.lineTo(cx + r * 0.7, h * 0.985); g.lineTo(cx - r * 0.7, h * 0.985); g.closePath(); g.fill();
		}
		return {
			dur: 5.3, dim: 0.5, tint: '34,30,40',
			step: function (dt, t) {
				var k, a, v; if (t > WIND) tip = Math.min(Math.PI, tip + dt * 26); /* the loose tip whips round behind */
				if (t > WIND) phi += dt * (phi < END ? RATE : RATE * lerp(1, 0.42, smooth(t, tiedAt, tiedAt + 0.6))) * lerp(0.6, 1, seg(t, WIND, WIND + 0.2));
				if (!landed && t >= LAND) { landed = 1; S.shake(6); for (k = 0; k < 26; k++) { a = k % 2 ? 1 : -1; S.p.add({ kind: 'puff', x: cx + a * R() * 12, y: h * 0.97, vx: a * (40 + R() * 230), vy: -4 - R() * 20, drag: 2.2, life: 1.1, size: 11 + R() * 15, flat: 0.5, grow: 1.6, c: '206,186,146', alpha: 0.3, hold: 1 }); } }
				if (!tied && phi >= END) { tied = 1; tiedAt = t; S.shake(2.5); for (k = 0; k < 40; k++) { a = R() * TAU; v = 60 + R() * 300; S.p.add({ kind: 'spark', x: cx, y: k % 2 ? bot + h * 0.03 : top - h * 0.03, vx: Math.cos(a) * v, vy: Math.sin(a) * v, g: 260, drag: 1.6, life: 0.35 + R() * 0.5, size: 1.3, c: GOLD }); } }
				if (tied && t < 4.5 && R() < 0.3) S.p.add({ kind: 'glow', x: cx + (R() - 0.5) * r * 7, y: h * (0.2 + R() * 0.75), vx: (R() - 0.5) * 14, vy: -12 - R() * 20, life: 1, size: 0.8 + R(), c: GOLD, tw: 11, ph: R() * 6 });
			},
			draw: function (t) {
				var g = S.b, p = clamp(phi / END, 0, 1), from = W * (1 - seg(t, 0.75, WIND)), to = p >= 1 ? 0 : W * (1 - Math.pow(seg(p, 0.5, 1), 1.25)), f; g.save(); g.globalAlpha = env(t, 0, 0.15, 4.55, 5.15);
				g.save(); g.globalCompositeOperation = 'lighter'; glow(g, cx, h * 0.5, h * 1.5, '255,196,80', 0.3 * smooth(t, 0.5, 1.2) + 0.2 * Math.exp(-Math.max(0, t - tiedAt) * 2) * tied, h * 0.95); f = seg(t, LAND, LAND + 0.7); if (f > 0 && f < 1) { g.strokeStyle = rgba(GOLD, 0.75 * (1 - f)); g.lineWidth = 4 * (1 - f); g.beginPath(); g.ellipse(cx, h * 0.97, out3(f) * h * 1.3, out3(f) * h * 0.13, 0, 0, TAU); g.stroke(); } g.restore();
				if (to > from) loose(g, RIB[1], t, from, to); /* yellow goes round the back first */
				g.save(); g.translate(0, drop(t)); if (t < LAND && t > 0.2) { g.save(); g.globalCompositeOperation = 'lighter'; g.fillStyle = lin(g, 0, -h * 0.4, 0, h, [0, 'rgba(255,220,140,0)', 1, 'rgba(255,220,140,.28)']); g.fillRect(cx - r, -h * 0.4, r * 2, h * 1.35); g.restore(); } pole(g, t); g.restore();
				if (to > from) loose(g, RIB[0], t, from, to);
				g.save(); g.translate(0, drop(t)); collars(g); g.restore(); /* over the ends of the ribbons */
				if (tied) { f = t - tiedAt; glint(g, cx - r * 0.35, h * 0.08, 16, env(f, 0, 0.12, 0.25, 0.7)); var y = lerp(bot, top, smooth(f, 0.15, 0.85)); if (f < 0.95) { g.save(); g.globalCompositeOperation = 'lighter'; glow(g, cx, y, r * 2.2, '255,240,190', 0.75 * env(f, 0.1, 0.25, 0.7, 0.95), r * 1.1); g.restore(); } }
				S.p.draw(g); g.restore();
			}
		};
	};

	/* PEASANT: the sun comes up, wheat grows in its light, and one pass of a scythe takes it all. */
	function wheatEar(u) { /* ear pointing up from the origin, one unit tall */
		var o = offscreen(0.9, 1.5, 0.45, 1.42, u), g = o.g, i, d; g.strokeStyle = 'rgba(255,226,140,.75)'; g.lineWidth = 0.014;
		for (i = 0; i < 7; i++) for (d = -1; d < 2; d += 2) { var y = -i * 0.125; g.beginPath(); g.moveTo(d * 0.05, y - 0.1); g.quadraticCurveTo(d * 0.17, y - 0.28, d * (0.2 + i * 0.012), y - 0.52); g.stroke(); }
		for (i = 0; i < 8; i++) for (d = -1; d < 2; d += 2) { y = -i * 0.12; g.save(); g.translate(d * 0.055, y); g.rotate(d * 0.42); g.fillStyle = lin(g, -0.07, 0, 0.07, 0, d < 0 ? [0, '#fff0b0', 0.5, '#eeb740', 1, '#b06f14'] : [0, '#f6cd62', 0.5, '#d8962a', 1, '#8a500c']); g.beginPath(); g.ellipse(0, -0.09, 0.062, 0.125, 0, 0, TAU); g.fill(); g.strokeStyle = 'rgba(110,60,8,.5)'; g.lineWidth = 0.01; g.stroke(); g.restore(); }
		g.fillStyle = '#f3c455'; g.beginPath(); g.ellipse(0, -1.0, 0.055, 0.12, 0, 0, TAU); g.fill(); return o;
	}
	SCENES.peasant = function (S) {
		var w = S.w, h = S.h, R = S.rnd, cx = S.text ? w * 0.93 : S.fx, ear = wheatEar(h * 0.17), st = [], i, CUT = 3.3, SPAN = 0.95, N = Math.round(w / 6.5), cutN = 0;
		for (i = 0; i < N; i++) { var z = R(); st.push({ x: (i + R()) / N * (w + 20) - 10, z: z, H: h * (0.36 + 0.25 * z + R() * 0.13), s: R() * 9, at: 0.5 + R() * 0.9 + Math.abs(i / N - cx / w) * 0.7, lean: (R() - 0.5) * 0.12 }); }
		st.sort(function (a, b) { return a.z - b.z; });
		function blade(t) { var u = seg(t, CUT, CUT + SPAN); return -170 + (w + 420) * (u * u * (3 - 2 * u) * 0.5 + u * 0.5); }
		function scythe(g, x, y, a, L) { /* tip leading, heel at the back */
			g.save(); g.translate(x, y); g.rotate(a); g.lineCap = 'round';
			g.strokeStyle = '#2c1608'; g.lineWidth = L * 0.075; g.beginPath(); g.moveTo(-L, -L * 0.04); g.bezierCurveTo(-L * 1.12, -L * 0.5, -L * 0.7, -L * 0.9, -L * 1.0, -L * 1.7); g.stroke(); g.strokeStyle = '#a56c36'; g.lineWidth = L * 0.05; g.stroke(); g.strokeStyle = 'rgba(255,220,160,.5)'; g.lineWidth = L * 0.012; g.stroke();
			g.strokeStyle = '#8b5727'; g.lineWidth = L * 0.045; g.beginPath(); g.moveTo(-L * 0.92, -L * 0.66); g.lineTo(-L * 0.7, -L * 0.74); g.stroke();
			g.fillStyle = lin(g, 0, -L * 0.3, 0, L * 0.05, [0, '#5b6672', 0.45, '#a9b6c4', 0.72, '#eef5fb', 1, '#ffffff']); g.beginPath(); g.moveTo(-L * 1.04, -L * 0.13); g.bezierCurveTo(-L * 0.7, -L * 0.3, -L * 0.25, -L * 0.24, 0, 0); g.bezierCurveTo(-L * 0.3, -L * 0.1, -L * 0.65, -L * 0.1, -L * 1.02, L * 0.02); g.closePath(); g.fill(); g.strokeStyle = 'rgba(30,38,48,.8)'; g.lineWidth = 1; g.stroke();
			g.strokeStyle = 'rgba(40,52,66,.55)'; g.beginPath(); g.moveTo(-L * 0.98, -L * 0.09); g.bezierCurveTo(-L * 0.68, -L * 0.23, -L * 0.3, -L * 0.18, -L * 0.1, -L * 0.055); g.stroke();
			g.fillStyle = '#3a3f46'; g.fillRect(-L * 1.07, -L * 0.15, L * 0.1, L * 0.17); g.restore();
		}
		return {
			dur: 6, dim: 0.72, tint: '24,14,30',
			step: function (dt, t) {
				var bx = blade(t); if (t > CUT) st.forEach(function (q) {
					if (!q.cut && q.x < bx - 8) { q.cut = 1; q.dx = 0; q.dy = 0; q.vx = 90 + R() * 230; q.vy = -110 - R() * 210; q.a = 0; q.va = 1.5 + R() * 6; if (++cutN % 2) S.p.add({ kind: 'spark', x: q.x, y: h * 0.86, vx: 80 + R() * 260, vy: -60 - R() * 220, g: 320, drag: 1.2, life: 0.5 + R() * 0.5, size: 1.2, c: '255,214,110' }); S.p.add({ kind: 'chip', x: q.x, y: h * (0.8 - R() * 0.3), vx: 40 + R() * 190, vy: -40 - R() * 170, g: 190, drag: 1.1, life: 1.5, size: 1 + R() * 1.8, rot: R() * 6, vr: 9, col: R() < 0.5 ? '#f0c560' : '#c98f33', hold: 4 }); }
					if (q.cut) { q.vy += 460 * dt; q.dx += q.vx * dt; q.dy += q.vy * dt; q.a += q.va * dt; }
				});
				if (t > 1 && t < 5 && R() < 0.35) S.p.add({ kind: 'glow', x: R() * w, y: h * (0.3 + R() * 0.7), vx: 8 + R() * 16, vy: -8 - R() * 14, sway: 30, swf: 2, ph: R() * 6, life: 1.6, size: 0.8 + R() * 0.8, c: '255,214,120', tw: 7, fadeIn: 0.4 });
			},
			draw: function (t) {
				var g = S.b, vis = env(t, 0, 0.5, 5.2, 5.95), rise = smooth(t, 0.1, 2.4), sy = lerp(h * 1.25, h * (S.text ? 0.62 : 0.52), rise), r = h * (S.text ? 0.21 : 0.3), i; g.save(); g.globalAlpha = vis;
				g.fillStyle = lin(g, 0, 0, 0, h, [0, rgba('70,40,96', 0.55 * rise), 0.45, rgba('214,88,70', 0.5 * rise), 1, rgba('255,184,84', 0.75 * rise)]); g.fillRect(0, 0, w, h);
				g.save(); g.globalCompositeOperation = 'lighter'; glow(g, cx, sy, Math.max(w * 0.5, h * 2), '255,150,60', 0.55 * rise, h * 1.8); g.translate(cx, sy); g.rotate(t * 0.05);
				for (i = 0; i < 14; i++) { g.rotate(TAU / 14); g.fillStyle = lin(g, r, 0, w * 0.42, 0, [0, rgba('255,214,130', 0.2 * rise), 1, 'rgba(255,190,90,0)']); g.beginPath(); g.moveTo(r * 0.9, -r * 0.09); g.lineTo(w * 0.42, -w * 0.035); g.lineTo(w * 0.42, w * 0.035); g.lineTo(r * 0.9, r * 0.09); g.fill(); } g.restore();
				var d = g.createRadialGradient(cx, sy, 0, cx, sy, r); d.addColorStop(0, '#fffbe2'); d.addColorStop(0.6, '#ffe28a'); d.addColorStop(1, '#ffb445'); g.fillStyle = d; g.beginPath(); g.arc(cx, sy, r, 0, TAU); g.fill();
				g.fillStyle = 'rgba(120,52,44,.55)'; g.beginPath(); g.moveTo(0, h); for (i = 0; i <= 24; i++) g.lineTo(w * i / 24, h * (0.8 + 0.05 * Math.sin(i * 0.8 + 1))); g.lineTo(w, h); g.fill();
				st.forEach(function (q) {
					var k = outBack(seg(t, q.at, q.at + 0.9)); if (k <= 0) return; g.globalAlpha = vis * (q.x < S.free0 - 20 ? 0.62 : 1); var gust = Math.sin(t * 1.9 - q.x * 0.011) * 0.13 + Math.sin(t * 4.1 + q.s) * 0.025, bend = (q.lean + gust) * q.H * k, H = q.H * k, base = h + 4, c = q.z; g.lineCap = 'round';
					g.strokeStyle = c < 0.4 ? '#8d5a1f' : c < 0.75 ? '#c08a34' : '#e2b452'; g.lineWidth = lerp(1.2, 2.3, c);
					if (!q.cut) { g.beginPath(); g.moveTo(q.x, base); g.quadraticCurveTo(q.x + bend * 0.25, base - H * 0.6, q.x + bend, base - H); g.stroke(); if (q.s > 6) { g.lineWidth *= 0.8; g.beginPath(); g.moveTo(q.x + bend * 0.1, base - H * 0.35); g.quadraticCurveTo(q.x + 8 + bend * 0.3, base - H * 0.62, q.x + 17 + bend * 0.4, base - H * 0.45); g.stroke(); } g.save(); g.translate(q.x + bend, base - H); g.rotate(bend / H * 1.7); var s = lerp(0.62, 1, c) * Math.min(1, k); g.scale(s, s); g.globalAlpha *= lerp(0.72, 1, c); stamp(g, ear); g.restore(); }
					else { g.beginPath(); g.moveTo(q.x, base); g.lineTo(q.x + q.lean * 20, h * (0.86 + q.lean * 0.2)); g.stroke(); if (q.dy < h) { g.save(); g.translate(q.x + q.dx, h * 0.55 + q.dy); g.rotate(q.a); g.beginPath(); g.moveTo(0, h * 0.25); g.lineTo(0, 0); g.stroke(); s = lerp(0.62, 1, c); g.scale(s, s); stamp(g, ear); g.restore(); } }
				}); g.globalAlpha = vis;
				if (t > CUT && t < CUT + SPAN + 0.1) { var bx = blade(t), L = Math.min(150, h * 0.85), y = h * 0.86; g.save(); g.globalCompositeOperation = 'lighter'; g.fillStyle = lin(g, bx - L * 3, 0, bx, 0, [0, 'rgba(255,255,255,0)', 1, 'rgba(255,248,220,.6)']); g.beginPath(); g.moveTo(bx, y); g.lineTo(bx - L * 3, y - h * 0.1); g.lineTo(bx - L * 3, y + h * 0.01); g.fill(); g.restore(); scythe(g, bx, y, 0.03, L); glint(g, bx - L * 0.12, y - 3, 17, 0.9); }
				S.p.draw(g); g.restore();
			}
		};
	};

	/* PALADIN and ANTI-PALADIN: power races around the border and collides above, and one burning feather drifts down out of the flash. */
	/** A single plume, prerendered: quill at the origin, tip at x = 1. */
	function plumeSprite(L, P, rnd) {
		var o = offscreen(1.16, 0.44, 0.08, 0.22, L), g = o.g, i, sd;
		function rib(u) { return -0.045 * Math.sin(u * Math.PI * 0.95); }
		for (sd = -1; sd < 2; sd += 2) { /* vanes, barb by barb, with a few natural splits */
			var gap = 0, split = [0.3 + rnd() * 0.12, 0.52 + rnd() * 0.12, 0.75 + rnd() * 0.08];
			for (i = 0; i < 150; i++) {
				var u = 0.13 + 0.85 * i / 150, wd = (sd < 0 ? 0.115 : 0.155) * Math.pow(Math.sin(Math.PI * Math.pow(clamp((u - 0.1) / 0.92, 0, 1), 0.72)), 0.62), y = rib(u); gap = 0; split.forEach(function (q) { if (u > q && u < q + 0.05) gap = (1 - (u - q) / 0.05) * 0.03; });
				var ex = u + 0.105 + wd * 0.35 - gap, ey = y + sd * wd * (1 + (rnd() - 0.5) * 0.05); if (ex > 1.03) ex = 1.03;
				g.strokeStyle = lin(g, u, y, ex, ey, [0, P.barb[0], 0.55, P.barb[1], 1, P.barb[2]]); g.lineWidth = 0.0125; g.beginPath(); g.moveTo(u, y); g.quadraticCurveTo(u + 0.03, y + sd * wd * 0.62, ex, ey); g.stroke();
				if (i % 3 === 0) { g.strokeStyle = P.line; g.lineWidth = 0.0022; g.stroke(); }
			}
			for (i = 0; i < 20; i++) { u = 0.075 + rnd() * 0.09; g.strokeStyle = P.down; g.lineWidth = 0.004; g.beginPath(); g.moveTo(u, rib(u)); g.bezierCurveTo(u - 0.01, sd * 0.03, u + 0.05 * rnd(), sd * 0.05, u + (rnd() - 0.6) * 0.09, sd * (0.05 + rnd() * 0.045)); g.stroke(); }
		}
		[1, 0.4].forEach(function (k, n) { g.beginPath(); for (i = 0; i <= 80; i++) { var up = i <= 40, q = (up ? i : 80 - i) / 40, x = lerp(-0.05, 0.98, q); g.lineTo(x, rib(Math.max(0, x)) + (up ? -1 : 1) * lerp(0.0105, 0.0015, q) * k); } g.closePath(); g.fillStyle = P.shaft[n]; g.fill(); });
		o.rib = rib; o.top = function (u) { return rib(u) - 0.1 * Math.pow(Math.sin(Math.PI * Math.pow(clamp((u - 0.14) / 0.95, 0, 1), 0.72)), 0.62); }; return o;
	}
	/** One tongue of flame from x,y, licking upwards. */
	function tongue(g, x, y, len, wd, lean, c, a) {
		if (len < 1 || a < 0.01) return; g.fillStyle = lin(g, x, y + wd * 0.5, x + lean, y - len, [0, rgba(c, a * 0.15), 0.25, rgba(c, a), 0.7, rgba(c, a * 0.5), 1, rgba(c, 0)]);
		g.beginPath(); g.moveTo(x - wd, y); g.bezierCurveTo(x - wd * 1.1, y - len * 0.4, x + lean * 0.2 - wd * 0.3, y - len * 0.55, x + lean, y - len); g.bezierCurveTo(x + lean * 0.6 + wd * 0.7, y - len * 0.5, x + wd * 1.15, y - len * 0.35, x + wd, y); g.quadraticCurveTo(x, y + wd * 0.9, x - wd, y); g.fill();
	}
	function featherScene(P) {
		return function (S) {
			var w = S.w, h = S.h, R = S.rnd, cx = S.fx, MEET = 1.15, FALL = 1.2, LAND = 4.9, L = Math.min(h * 0.98, S.fw * 0.44, w * 0.48), sway = Math.min(S.fw * 0.17, 96), plume = plumeSprite(L, P, R), tongues = [], burst = 0, i;
			for (i = 0; i < 46; i++) { var tu = 0.12 + 0.86 * ((i + R() * 0.8) / 46); tongues.push({ u: tu, v: plume.top(tu) - plume.rib(tu) + (i % 3 ? 0.02 + R() * 0.05 : 0.015), s: R() * 20, k: 0.6 + R() * 0.75 }); }
			function edge(u, d) { /* point on the border: u 0..1 from below the feather's fall round to above it, d = direction */
				var hw = d > 0 ? w - cx : cx, D = u * (2 * hw + h), i2 = 2.5; if (D < hw) return [cx + d * D, h - i2]; D -= hw; if (D < h) return [cx + d * (hw - i2), h - D]; D -= h; return [cx + d * (hw - D), i2];
			}
			function fall(t) { var u = seg(t, FALL, LAND), p = u * Math.PI * 3.1 + 0.35, x = cx + Math.sin(p) * sway * smooth(u, 0, 0.2); return { u: u, x: x, y: lerp(-h * 0.2, h * 0.36, out3(seg(t, FALL, FALL + 0.75))) + h * 0.38 * u + Math.cos(p * 2) * h * 0.04, a: -0.42 + Math.cos(p) * 0.52, sq: 0.8 + 0.2 * Math.cos(p + 0.7), burn: smooth(t, 3.85, 5.15), on: smooth(t, FALL, FALL + 0.25) }; }
			function at(f, u, v) { var c = Math.cos(f.a), s = Math.sin(f.a), lx = (u - 0.5) * L, ly = (plume.rib(u) + v) * L * f.sq; return [f.x + lx * c - ly * s, f.y + lx * s + ly * c]; }
			return {
				dur: 5.9, dim: P.dim, tint: P.tint,
				step: function (dt, t) {
					var run = seg(t, 0.15, MEET), k, f = fall(t);
					if (run > 0 && run < 1) [-1, 1].forEach(function (d) { for (k = 0; k < 2; k++) { var e = edge(run * run * (3 - 2 * run) * 0.999, d); S.p.add({ kind: 'glow', x: e[0], y: e[1], vx: (R() - 0.5) * 60, vy: (R() - 0.5) * 60 + (e[1] < h / 2 ? 20 : -20), life: 0.5 + R() * 0.6, size: 0.9 + R() * 1.3, c: P.g1, tw: 14, ph: R() * 6 }); } });
					if (!burst && t >= MEET) { burst = 1; S.shake(5); for (k = 0; k < 46; k++) { var a = R() * Math.PI, v = 80 + R() * 400; S.p.add({ kind: 'spark', x: cx, y: 3, vx: Math.cos(a) * v, vy: Math.sin(a) * v * 0.7, g: 200, drag: 1.6, life: 0.4 + R() * 0.6, size: 1.6, c: k % 3 ? P.g1 : P.g2 }); } }
					if (t > FALL + 0.1 && f.burn < 1) for (k = 0; k < (f.burn > 0 ? 4 : 2); k++) { var edgeU = 1 - f.burn * 0.95, q = at(f, f.burn > 0 && k < 3 ? edgeU + (R() - 0.5) * 0.06 : 0.12 + R() * Math.max(0, edgeU - 0.12), (R() - 0.5) * 0.2); S.p.add({ kind: 'glow', x: q[0], y: q[1], vx: (R() - 0.5) * 40, vy: -26 - R() * 74, sway: 90, swf: 4 + R() * 3, ph: R() * 6, life: 0.6 + R() * 0.8, size: 0.7 + R() * 1.3, c: R() < 0.5 ? P.g1 : P.g2, tw: 13 }); if (k === 0 && R() < 0.5) S.p.add({ kind: 'puff', x: q[0], y: q[1] - 8, vx: (R() - 0.5) * 16, vy: -24 - R() * 26, life: 1.1, size: 9 + R() * 11, grow: 1.5, c: P.smoke, alpha: 0.2, hold: 1, fadeIn: 0.25 }); }
				},
				draw: function (t) {
					var g = S.b, f = fall(t), run = seg(t, 0.15, MEET), rv = run * run * (3 - 2 * run), ra = 1 - smooth(t, 1.4, 2.1), k, z; g.save(); g.globalCompositeOperation = 'lighter';
					if (run > 0 && ra > 0) [-1, 1].forEach(function (d) { /* the race around the border */
						var tail = Math.max(0, rv - 0.55), pts = []; for (k = 0; k <= 70; k++) { var e = edge(lerp(tail, rv, k / 70), d), j = P.dark ? (R() - 0.5) * 9 * (k > 2 && k < 70 ? 1 : 0) : 0; pts.push([e[0] + (e[0] < 4 || e[0] > w - 4 ? j - d * Math.abs(j) : 0), e[1] + (e[1] < 4 ? Math.abs(j) : e[1] > h - 4 ? -Math.abs(j) : j)]); }
						g.lineCap = 'round'; for (k = 1; k < pts.length; k++) { var u = k / 70; for (z = 0; z < 2; z++) { g.strokeStyle = z ? rgba('255,255,255', u * ra) : rgba(P.g1, u * 0.35 * ra); g.lineWidth = z ? 1.6 * u + 0.4 : 9 * u; g.beginPath(); g.moveTo(pts[k - 1][0], pts[k - 1][1]); g.lineTo(pts[k][0], pts[k][1]); g.stroke(); } } var hd = pts[70]; if (run < 1) { glow(g, hd[0], hd[1], 46, P.g1, 0.95); glint(g, hd[0], hd[1], 13, 1, P.g1); }
						if (P.dark && ra > 0.1) for (k = 0; k < 2; k++) { var o = pts[Math.floor(R() * 71)]; drawBolt(g, [{ p: jag(R, o[0], o[1], o[0] + (R() - 0.5) * 60, lerp(o[1], h / 2, 0.25 + R() * 0.3), 9, 4), w: 0.9 }], ra * 0.8, P.g1); }
					});
					var mt = t - MEET; if (mt > 0) { var fl = Math.exp(-mt * 2.6); glow(g, cx, 0, w * 0.3, P.g1, fl, h * 1.1); glow(g, cx, 0, h * 0.5, '255,255,255', fl * 0.8); glint(g, cx, 3, h * 0.3 * fl, fl, P.g1); }
					var lit = f.on * (1 - smooth(f.burn, 0.75, 1)); if (f.on > 0 && lit > 0) {
						var fk = 0.88 + 0.12 * Math.sin(t * 23) * Math.sin(t * 9.1), lim = 1 - f.burn * 0.95, m = at(f, lim * 0.5 + 0.05, 0);
						glow(g, m[0], m[1] - L * 0.08, L * 1.15, P.g2, 0.5 * lit * fk, L * 0.85); glow(g, m[0], h, L * 0.9, P.g2, lit * 0.5 * smooth(f.u, 0.45, 1) * fk, h * 0.22);
						var fire = function (front) { tongues.forEach(function (q, n) { if (q.u > lim || (n % 3 === 0) !== front) return; var near = f.burn > 0 ? 1 + 1.1 * Math.exp(-(lim - q.u) * 9) : 1, c = at(f, q.u, q.v), fv = 0.62 + 0.38 * Math.sin(t * (11 + q.k * 6) + q.s) * Math.sin(t * 7.3 + q.s * 2), ln = L * 0.36 * q.k * fv * near * (front ? 0.5 : 1), le = Math.sin(t * 6 + q.s) * L * 0.045 - (Math.cos(f.u * Math.PI * 3.1 + 0.35)) * L * 0.07; tongue(g, c[0], c[1], ln, L * 0.042 * q.k, le, P.fire[0], (front ? 0.35 : 0.5) * lit); tongue(g, c[0], c[1], ln * 0.62, L * 0.027 * q.k, le * 0.6, P.fire[1], (front ? 0.4 : 0.6) * lit); if (!front) tongue(g, c[0], c[1], ln * 0.34, L * 0.015 * q.k, le * 0.3, P.fire[2], 0.7 * lit); }); };
						fire(false); g.globalCompositeOperation = 'source-over';
						g.save(); g.globalAlpha = lit; g.translate(f.x, f.y); g.rotate(f.a); g.scale(1, f.sq); g.translate(-L * 0.5, 0);
						if (f.burn > 0) { g.beginPath(); g.moveTo(-L * 0.1, -L * 0.3); for (k = 0; k <= 16; k++) g.lineTo(L * (lim + 0.045 * wob(k * 1.9 + t * 1.6, 2) + (k % 2 ? 0.014 : 0)), L * (-0.3 + 0.6 * k / 16)); g.lineTo(-L * 0.1, L * 0.3); g.closePath(); g.clip(); }
						stamp(g, plume); g.restore();
						g.globalCompositeOperation = 'lighter'; if (f.burn > 0 && f.burn < 1) for (k = -3; k < 4; k++) { var b = at(f, lim, k * 0.035); glow(g, b[0], b[1], L * 0.075, P.fire[1], 0.8 * lit); glow(g, b[0], b[1], L * 0.03, '255,255,255', 0.7 * lit); } fire(true);
					}
					S.p.draw(g); g.restore();
				}
			};
		};
	}
	SCENES.paladin = featherScene({ dim: 0.58, tint: '16,20,44', g1: '255,240,200', g2: '255,190,84', smoke: '120,104,96', fire: ['255,132,30', '255,196,72', '255,246,206'], barb: ['#c98d45', '#f3dcae', '#fffdf4'], line: 'rgba(150,92,28,.55)', down: 'rgba(255,250,238,.8)', shaft: ['#8a5a1c', '#ffe7ae'] });
	SCENES.antipaladin = featherScene({ dark: 1, dim: 0.5, tint: '20,6,36', g1: '178,96,255', g2: '146,44,226', smoke: '34,14,52', fire: ['120,30,230', '186,84,255', '255,196,255'], barb: ['#08050e', '#1a0f2b', '#7a45cf'], line: 'rgba(5,2,10,.7)', down: 'rgba(40,22,62,.9)', shaft: ['#3d2468', '#c9a2ff'] });

	/* ---------- stage ---------- */
	function measure(hero) {
		var H = hero.getBoundingClientRect(), w = hero.clientWidth, h = hero.clientHeight, sx = H.width ? w / H.width : 1, right = 0, busy = [];
		function rel(el) { var r = el.getBoundingClientRect(); return { l: (r.left - H.left) * sx, r: (r.right - H.left) * sx, t: (r.top - H.top) * sx, b: (r.bottom - H.top) * sx }; }
		var av = hero.querySelector('.pn-avatar'), info = hero.querySelector('.pn-hero-info'), act = hero.querySelector('.pn-hero-actions'), a = av ? rel(av) : { l: 30, r: 140, t: h / 2 - 55, b: h / 2 + 55 };
		if (info) { var tw = document.createTreeWalker(info, 4), range = document.createRange(), n; while ((n = tw.nextNode())) { if (!n.nodeValue.trim()) continue; range.selectNodeContents(n); Array.prototype.forEach.call(range.getClientRects(), function (r) { right = Math.max(right, (r.right - H.left) * sx); busy.push({ l: (r.left - H.left) * sx, r: (r.right - H.left) * sx, t: (r.top - H.top) * sx, b: (r.bottom - H.top) * sx }); }); } }
		if (act) Array.prototype.forEach.call(act.children, function (c) { busy.push(rel(c)); });
		var a1 = act && act.children.length ? rel(act).l : w; if (a1 < w * 0.5) a1 = w; /* wrapped below on phones */
		var s = { w: w, h: h, av: { x: (a.l + a.r) / 2, y: (a.t + a.b) / 2, r: (a.r - a.l) / 2 }, free0: right + 20, free1: a1 - 16, busy: busy };
		/* Not enough open space beside the name: use the whole right-hand part and play behind the text. */
		if (s.free1 - s.free0 < 230) { s.text = { l: a.r, r: right + 8 }; s.free0 = Math.min(right + 20, w * 0.36); s.free1 = w; }
		s.fw = s.free1 - s.free0; s.fx = s.text ? w * 0.77 : (s.free0 + s.free1) / 2; s.k = clamp(Math.min(h / 170, w / 700), 0.6, 1.15);
		return s;
	}
	function canvas(z) { var c = document.createElement('canvas'); c.className = 'pn-paragon-fx'; c.setAttribute('aria-hidden', 'true'); c.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;pointer-events:none;z-index:' + z; return c; }

	/** Put one scene on the hero. seek(t) advances to a moment (forwards only); remove() cleans up. */
	function mount(hero, slug, seed) {
		var S = measure(hero), back = canvas(2), front = canvas(3), content = hero.querySelector('.pn-hero-content'), dpr = Math.min(root.devicePixelRatio || 1, 2), t = 0, amp = 0;
		if (content) hero.insertBefore(back, content); else hero.appendChild(back);
		hero.appendChild(front);
		function size(d) { [back, front].forEach(function (c) { c.width = Math.round(S.w * d); c.height = Math.round(S.h * d); }); dpr = d; }
		size(dpr); S.b = back.getContext('2d'); S.f = front.getContext('2d'); S.rnd = mulberry(seed == null ? 7 : seed); S.p = new Pool(); S.shake = function (a) { amp = Math.max(amp, a * S.k); };
		var sc = SCENES[slug](S);
		return {
			dur: sc.dur, size: size, dpr: function () { return dpr; },
			seek: function (to) {
				while (t + STEP <= to + 1e-6) { t += STEP; sc.step(STEP, t); S.p.step(STEP); amp *= Math.exp(-STEP * 6.5); }
				[S.b, S.f].forEach(function (g) { g.setTransform(dpr, 0, 0, dpr, 0, 0); g.globalAlpha = 1; g.globalCompositeOperation = 'source-over'; g.clearRect(0, 0, S.w, S.h); });
				S.b.fillStyle = rgba(sc.tint, sc.dim * env(t, 0, 0.55, sc.dur - 0.75, sc.dur - 0.05)); S.b.fillRect(0, 0, S.w, S.h);
				sc.draw(t);
				if (S.text) { /* phones: thin the scene out where it runs behind the name */
					var g = S.b, q = S.text; g.globalAlpha = 1; g.globalCompositeOperation = 'destination-out';
					g.fillStyle = lin(g, q.l - 20, 0, q.r + 30, 0, [0, 'rgba(0,0,0,0)', 0.15, 'rgba(0,0,0,.34)', 0.75, 'rgba(0,0,0,.34)', 1, 'rgba(0,0,0,0)']); g.fillRect(q.l - 20, 0, q.r - q.l + 50, S.h);
				}
				hero.style.transform = amp > 0.15 ? 'translate(' + (Math.sin(t * 71) * amp).toFixed(2) + 'px,' + (Math.sin(t * 93 + 1) * amp * 0.6).toFixed(2) + 'px)' : '';
			},
			remove: function () { back.remove(); front.remove(); hero.style.transform = ''; }
		};
	}

	/** One class at random, so a many-time Paragon gets a different scene from visit to visit. */
	function choose(slugs, rnd) {
		var a = slugs.filter(function (s) { return SCENES[s]; });
		return a[Math.floor(rnd() * a.length)] || null;
	}

	function play(hero, slugs, o) {
		o = o || {}; if (!hero || (root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches)) return;
		var slug = choose(slugs, Math.random); if (!slug) return;
		setTimeout(function () {
			var m, start = null, last = 0, t = 0, n = 0, slow = 0, w = hero.clientWidth;
			try { m = mount(hero, slug, (Math.random() * 1e9) | 0); } catch (e) { if (root.console) console.warn('paragon-fx', e); return; }
			requestAnimationFrame(function frame(now) {
				if (start === null) { start = last = now; }
				var gap = now - last; last = now; t += Math.min(gap, 50) / 1000; /* a hidden tab pauses the scene instead of skipping it */
				if (gap > 26 && gap < 400) slow++; if (++n === 24) { if (slow > 11 && m.dpr() > 1) m.size(1); n = slow = 0; }
				if (t >= m.dur || Math.abs(hero.clientWidth - w) > 2) return m.remove();
				try { m.seek(t); } catch (e) { if (root.console) console.warn('paragon-fx', e); return m.remove(); }
				requestAnimationFrame(frame);
			});
		}, o.delay || 0);
	}

	root.ParagonFX = { play: play, mount: mount, choose: choose, scenes: Object.keys(SCENES) };
	if (typeof module !== 'undefined') module.exports = root.ParagonFX;
})(typeof window !== 'undefined' ? window : globalThis);
