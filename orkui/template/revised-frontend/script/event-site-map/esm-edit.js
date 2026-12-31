/*
 * EvSiteMapEdit: the site map's editor core (spec 6.9), for people who can manage the schedule.
 *
 * Plugs into esm-view.js (EvSiteMapView): the viewer draws the markers, this file adds Edit mode:
 * click the picture to drop a marker, drag or arrow-key it, edit its label in place, a small panel
 * for icon / colour / "Also called", delete through the in-page confirm, and an optimistic save
 * queue (one request at a time, merged per marker, stale replies ignored).
 *
 * Two halves in one file:
 *   - the pure logic (createQueue, buildFields, parseAliases, deleteMessage, renamedMessage),
 *     exported for node --test (tests/js/esm-edit.queue.test.js);
 *   - the DOM wiring, which runs only in a page with EvConfig.siteMap.
 *
 * Contract: markers are changed by REPLACING EvConfig.siteMap.pois with a new array and then
 * dispatching 'esm:changed' {detail:{pois}} on document. User text goes in through textContent only.
 * Never native alert/confirm/prompt.
 */
(function (root) {
    'use strict';

    // =====================================================================================
    // Pure logic
    // =====================================================================================
    var logic = (function () {
        var NETWORK = { status: -1, error: 'network' };

        function copy(o) {
            var out = {}, k;
            for (k in o) if (Object.prototype.hasOwnProperty.call(o, k)) out[k] = o[k];
            return out;
        }

        // Client-shape change {label, aliases, icon, color, x, y} -> the form fields the server reads.
        // Aliases always go as a JSON array string ("[]" clears), never an empty string.
        function buildFields(change) {
            var f = {};
            if (change.label !== undefined) f.Label = String(change.label);
            if (change.aliases !== undefined) f.Aliases = JSON.stringify(Array.isArray(change.aliases) ? change.aliases.map(String) : []);
            if (change.icon !== undefined) f.Icon = String(change.icon);
            if (change.color !== undefined) f.Color = String(change.color);
            if (change.x !== undefined) f.X = String(change.x);
            if (change.y !== undefined) f.Y = String(change.y);
            return f;
        }

        function fullChange(poi) {
            return {
                label: String(poi.label == null ? '' : poi.label),
                aliases: Array.isArray(poi.aliases) ? poi.aliases.slice() : [],
                icon: poi.icon, color: poi.color == null ? '' : poi.color, x: poi.x, y: poi.y
            };
        }

        // "a, b ,, A" -> ['a', 'b'] (trimmed, no empties, no case-insensitive repeats, within the limits).
        // '|' separates names too: the server stores the list with it and refuses a name that holds one.
        // Also reports what it had to cut: {list, long, excess, self}. isSelf(a) is true for a name that is the
        // marker's own (the server refuses those, and would revert the whole merged change).
        function parseAliasesEx(text, limits, isSelf) {
            var maxN = limits && limits.aliases > 0 ? limits.aliases : 5;
            var maxLen = limits && limits.alias > 0 ? limits.alias : 40;
            var seen = Object.create(null), out = [], res = { list: out, long: 0, excess: 0, self: [] };
            String(text == null ? '' : text).split(/[,|]/).forEach(function (part) {
                var raw = part.replace(/\s+/g, ' ').trim();
                if (!raw) return;
                var a = raw.slice(0, maxLen).trim();
                if (raw.length > maxLen) res.long++;
                if (!a) return;
                if (isSelf && isSelf(a)) { res.self.push(a); return; }
                var k = a.toLowerCase();
                if (seen[k]) return;
                if (out.length >= maxN) { res.excess++; return; }
                seen[k] = true;
                out.push(a);
            });
            return res;
        }

        function parseAliases(text, limits) { return parseAliasesEx(text, limits).list; }

        // "This press only dismisses a panel": set in the capture-phase handler, consumed by the same press's
        // pointerdown. A mouse keeps one pointerId all session, so the flag must never outlive its press.
        function createDismissLatch() {
            var armed = false;
            return {
                arm: function () { armed = true; },
                take: function () { var a = armed; armed = false; return a; }
            };
        }

        // Multi-touch bookkeeping. A drop or a marker drag is for ONE finger: once a second touch pointer has
        // been down, the whole gesture (until every touch is up) is a pinch or a stray, and places nothing.
        // Mouse and pen are never tracked. A new primary touch starts a fresh gesture (heals a missed pointerup).
        function createTouchGuard() {
            var active = {};
            var count = 0;
            var multi = false;
            function isTouch(e) { return !!e && e.pointerType === 'touch'; }
            function forget(e) {
                if (!isTouch(e) || !active[e.pointerId]) return;
                delete active[e.pointerId];
                count--;
                if (count <= 0) { count = 0; multi = false; }
            }
            return {
                down: function (e) {
                    if (!isTouch(e)) return multi;
                    if (e.isPrimary) { active = {}; count = 0; multi = false; }
                    if (!active[e.pointerId]) { active[e.pointerId] = true; count++; }
                    if (count > 1) multi = true;
                    return multi;
                },
                multi: function () { return multi; },
                // Call AFTER reading multi() for this pointer's own up/cancel.
                release: forget,
                reset: function () { active = {}; count = 0; multi = false; }
            };
        }

        function aliasNotice(ex, limits) {
            var maxN = limits && limits.aliases > 0 ? limits.aliases : 5;
            var maxLen = limits && limits.alias > 0 ? limits.alias : 40;
            var parts = [];
            if (ex.self.length) parts.push("'" + ex.self[0] + "' is this marker's own name, so it was left out.");
            if (ex.excess) parts.push('Only ' + maxN + ' other names fit; the rest were left out.');
            if (ex.long) parts.push('Names are cut to ' + maxLen + ' characters.');
            return parts.join(' ');
        }

        function sameList(a, b) {
            if (a.length !== b.length) return false;
            for (var i = 0; i < a.length; i++) if (a[i] !== b[i]) return false;
            return true;
        }

        function deleteMessage(label, count, isLast) {
            var m = "Delete '" + label + "'?";
            if (count > 0 && isLast) {
                m += ' ' + count + (count === 1 ? ' schedule item uses' : ' schedule items use') + ' this location. ' +
                    (count === 1 ? 'It keeps' : 'They keep') + " the words '" + label + "' but will no longer link to the map.";
            }
            return m;
        }

        function renamedMessage(n, label) {
            return 'Renamed. ' + n + (n === 1 ? ' schedule item now says' : ' schedule items now say') + " '" + label + "'.";
        }

        // The save queue. One request at a time; waiting changes to one marker are merged; each marker
        // has a sequence counter and a reply to an older change never overwrites a newer local state.
        //   opts.post(action, fields) -> Promise<reply>   (rejects {status:-1, error} when unreachable)
        //   opts.seen(id) -> version string the client last saw for that marker (or falsy)
        //   opts.core -> EvSiteMapCore (mergeChange, isStaleReply, newClientKey)
        //   opts.on: state(s), mapped(tempKey, realId), applied(id, poi, {stale, added}), conflict(id, poi, {stale}),
        //            gone(id), deleted(id, inUse), rejected(kind, id, error, status), relabeled(n, label), stopped(reply)
        function createQueue(opts) {
            var core = opts.core, cb = opts.on || {}, postFn = opts.post, seenFn = opts.seen || function () { return ''; };
            var seq = {}, alias = {}, queue = [], inflight = null, running = false, stopped = false, state = 'idle', last = null;

            function canon(k) {
                var n = 0;
                k = +k;
                while (alias[k] !== undefined && n++ < 20) k = alias[k];
                return k;
            }
            function setState(s) {
                if (s === state) return;
                state = s;
                if (cb.state) cb.state(s);
            }
            function bump(k) { seq[k] = (seq[k] || 0) + 1; return seq[k]; }
            // An add whose reply was lost: the server may hold it, and answers a resend (same ClientKey) with what it
            // stored. So it goes again exactly as sent, to learn its id, and later changes wait behind it.
            function isLostAdd(e) { return e.kind === 'add' && !!e.sent; }
            // The waiting entry a newer change to this marker can merge into.
            function queuedFor(k) {
                for (var i = 0; i < queue.length; i++) {
                    if (queue[i].kind !== 'delete' && !isLostAdd(queue[i]) && canon(queue[i].k) === k) return queue[i];
                }
                return null;
            }
            function dropFor(k) { queue = queue.filter(function (e) { return canon(e.k) !== k; }); }

            function request(e) {
                var f;
                if (e.kind === 'add') {
                    f = buildFields(e.change);
                    f.ClientKey = e.clientKey;
                    return { action: 'sitemap_poi_save', fields: f };
                }
                var id = canon(e.k);
                if (!(id > 0)) return null;
                if (e.kind === 'delete') return { action: 'sitemap_poi_delete', fields: { Id: String(id) } };
                f = buildFields(e.change);
                f.Id = String(id);
                var seen = seenFn(id);
                if (seen) f.Seen = String(seen);
                return { action: 'sitemap_poi_save', fields: f };
            }

            function requeue(e) {
                var q = e.kind === 'update' ? queuedFor(canon(e.k)) : null;
                if (q) {                                     // newer waiting changes win over the failed request's
                    q.change = core.mergeChange(e.change, q.change);
                    q.seq = Math.max(q.seq, e.seq);
                    queue.splice(queue.indexOf(q), 1);
                    queue.unshift(q);
                } else {
                    queue.unshift(e);
                }
            }

            function stop(e, reply) {
                stopped = true; running = false; inflight = null; last = reply;
                requeue(e);
                setState('failed');
                if (cb.stopped) cb.stopped(reply);
            }

            function reject(e, r) {
                var k = canon(e.k);
                dropFor(k);
                if (cb.rejected) cb.rejected(e.kind, e.kind === 'add' ? e.k : k, r.error || 'That change was not accepted.', +r.status);
            }

            function handle(e, r) {
                if (!r || typeof r !== 'object') { stop(e, copy(NETWORK)); return; }
                var st = +r.status;
                if (st === 1 || st === 3) { reject(e, r); return; }
                if (st !== 0) { stop(e, r); return; }
                var id, stale, poi = r.poi;
                if (e.kind === 'delete') {
                    id = canon(e.k);
                    if (cb.deleted) cb.deleted(id, +r.inUse || 0);
                    return;
                }
                if (e.kind === 'update' && r.gone) {
                    if (cb.gone) cb.gone(canon(e.k));
                    return;
                }
                if (!poi || typeof poi !== 'object' || !(+poi.id > 0)) { stop(e, copy(NETWORK)); return; }
                if (e.kind === 'add') {
                    alias[e.k] = +poi.id;
                    seq[+poi.id] = Math.max(seq[+poi.id] || 0, seq[e.k] || 0);
                    if (cb.mapped) cb.mapped(e.k, +poi.id);
                    stale = core.isStaleReply(e.seq, seq[+poi.id]);
                    if (cb.applied) cb.applied(+poi.id, poi, { stale: stale, added: true });
                    return;
                }
                id = canon(e.k);
                stale = core.isStaleReply(e.seq, seq[id] || 0);
                if (r.conflict) {
                    if (cb.conflict) cb.conflict(id, poi, { stale: stale });
                    return;
                }
                if (cb.applied) cb.applied(id, poi, { stale: stale, added: false });
                if (+r.relabeled > 0 && cb.relabeled) cb.relabeled(+r.relabeled, String(poi.label));
            }

            function done(e, reply) {
                try { handle(e, reply); } catch (ex) { if (typeof console !== 'undefined' && console.error) console.error(ex); }
                if (!stopped) { running = false; inflight = null; pump(); }
            }

            function pump() {
                if (running || stopped) return;
                var e = queue.shift();
                if (!e) { setState('idle'); return; }
                var req = request(e);
                if (!req) { pump(); return; }
                running = true; inflight = e; e.sent = true;
                setState('saving');
                var p;
                try { p = postFn(req.action, req.fields); } catch (ex) { p = Promise.reject(copy(NETWORK)); }
                Promise.resolve(p).then(function (r) { done(e, r); }, function (err) {
                    stop(e, err && typeof err === 'object' ? err : copy(NETWORK));
                });
            }

            return {
                enqueueAdd: function (k, change) {
                    var n = bump(k);
                    queue.push({ kind: 'add', k: k, change: copy(change), seq: n, clientKey: core.newClientKey() });
                    pump();
                },
                enqueueUpdate: function (k, change) {
                    k = canon(k);
                    var n = bump(k), e = queuedFor(k);
                    if (e) { e.change = core.mergeChange(e.change, change); e.seq = n; }
                    else queue.push({ kind: 'update', k: k, change: copy(change), seq: n });
                    pump();
                },
                enqueueDelete: function (k) {
                    k = canon(k);
                    var n = bump(k), e = queuedFor(k);
                    queue = queue.filter(function (x) { return canon(x.k) !== k || isLostAdd(x); });
                    if (e && e.kind === 'add') { pump(); return 'dropped'; }   // never sent: nothing to undo
                    queue.push({ kind: 'delete', k: k, seq: n });
                    pump();
                    return 'queued';
                },
                // A local change that is not queued yet (a key step, a drag move): any reply to an older request
                // for this marker is now stale and must not overwrite the local state.
                touch: function (k) { bump(canon(k)); },
                retry: function () { if (stopped) { stopped = false; pump(); } },
                state: function () { return state; },
                canon: canon,
                lastReply: function () { return last; },
                isBusy: function () { return running || queue.length > 0 || stopped; }
            };
        }

        // ---- Upload: pure helpers (spec 6.5) --------------------------------------------------
        var BUDGET = 921600;             // bytes the browser sends, at most (nginx's 1 MB body limit)
        var MAX_EDGE = 2400;             // longest edge stored
        var MAX_SOURCE = 60 * 1024 * 1024;   // refuse to even decode a file bigger than this
        var MSG_TYPE = "That file isn't a picture this page can read. Save your map as a JPEG or PNG and try again.";
        var MSG_BIG = 'That picture is too large to upload.';

        // The kind of picture by its first bytes ('jpeg' | 'png' | 'webp' | null). A file's name and MIME type are
        // only hints: an SVG or PDF renamed .png must not get as far as a decoder.
        function sniffType(b) {
            if (!b || b.length < 12) return null;
            if (b[0] === 0xFF && b[1] === 0xD8 && b[2] === 0xFF) return 'jpeg';
            if (b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4E && b[3] === 0x47 && b[4] === 0x0D && b[5] === 0x0A && b[6] === 0x1A && b[7] === 0x0A) return 'png';
            if (b[0] === 0x52 && b[1] === 0x49 && b[2] === 0x46 && b[3] === 0x46 && b[8] === 0x57 && b[9] === 0x45 && b[10] === 0x42 && b[11] === 0x50) return 'webp';
            return null;
        }

        // A PNG whose header says it has an alpha channel (IHDR colour type 4 or 6). Palette PNGs with a tRNS chunk
        // are not detected: they are flattened onto white like any other picture, which is the safe direction.
        function pngHasAlpha(b) {
            if (!b || b.length < 26) return false;
            return b[12] === 0x49 && b[13] === 0x48 && b[14] === 0x44 && b[15] === 0x52 && (b[25] === 4 || b[25] === 6);
        }

        // The JPEG attempts: quality 0.86, 0.8, 0.72, then scale by 0.85 and stay at 0.72, six rounds in all.
        // sizes are applied on top of the fit-to-2400 size, never enlarging.
        function jpegPlan() {
            return [
                { scale: 1, q: 0.86 }, { scale: 1, q: 0.8 }, { scale: 1, q: 0.72 },
                { scale: 0.85, q: 0.72 }, { scale: 0.85 * 0.85, q: 0.72 }, { scale: 0.85 * 0.85 * 0.85, q: 0.72 }
            ];
        }

        // Turn a picked file into what gets sent: Promise<{blob, width, height, type}> or rejects {message}.
        //   deps.head(file) -> Promise<Uint8Array>   the first bytes
        //   deps.decode(file) -> Promise<{width, height, release()}>   orientation already applied
        //   deps.encode(src, w, h, mime, q, fill) -> Promise<Blob|null>
        // The only browser-bound parts are those three; everything else (which type, which rounds, when to stop) is here.
        function prepareWith(file, deps, core) {
            function fail(m) { return { message: m }; }
            function clean(e) { if (e && e.cancelled) return e; return e && typeof e.message === 'string' && (e.message === MSG_TYPE || e.message === MSG_BIG) ? e : fail(MSG_TYPE); }
            return Promise.resolve().then(function () { return deps.head(file); }).then(function (head) {
                var type = sniffType(head);
                if (!type) throw fail(MSG_TYPE);
                if (file.size > MAX_SOURCE) throw fail(MSG_BIG);
                return Promise.resolve(deps.decode(file)).then(function (src) {
                    function done(v) { try { if (src && src.release) src.release(); } catch (ex) { /* nothing to do */ } return v; }
                    function undone(e) { try { if (src && src.release) src.release(); } catch (ex) { /* nothing to do */ } throw e; }
                    if (deps.cancelled && deps.cancelled()) return undone({ cancelled: true, message: '' });
                    var w = src && src.width, h = src && src.height;
                    if (!(w > 0 && h > 0)) return undone(fail(MSG_TYPE));
                    if (type === 'png' && file.size <= BUDGET && Math.max(w, h) <= MAX_EDGE) {
                        return done({ blob: file, width: w, height: h, type: 'image/png' });     // a drawn map keeps its crisp lines
                    }
                    var base = core.fitEdge(w, h, MAX_EDGE);
                    var steps = [];
                    if (type === 'png' && pngHasAlpha(head)) steps.push({ mime: 'image/png', q: undefined, scale: 1, fill: false });
                    jpegPlan().forEach(function (s) { steps.push({ mime: 'image/jpeg', q: s.q, scale: s.scale, fill: true }); });
                    var i = 0;
                    function next() {
                        if (deps.cancelled && deps.cancelled()) throw { cancelled: true, message: '' };
                        if (i >= steps.length) throw fail(MSG_BIG);
                        var st = steps[i++];
                        var tw = Math.max(1, Math.round(base.w * st.scale)), th = Math.max(1, Math.round(base.h * st.scale));
                        return Promise.resolve(deps.encode(src, tw, th, st.mime, st.q, st.fill)).then(function (b) {
                            if (b && b.size > 0 && b.size <= BUDGET) return { blob: b, width: tw, height: th, type: st.mime };
                            return next();
                        });
                    }
                    return next().then(done, undone);
                }, function () { throw fail(MSG_TYPE); });
            }).then(null, function (e) { throw clean(e); });
        }

        // Replace: no markers -> nothing to ask; same shape (within 2%) -> keep without asking, then say so; else ask.
        function replacePlan(markerCount, oldMap, newW, newH, core) {
            if (!(markerCount > 0) || !oldMap || !(oldMap.width > 0) || !(oldMap.height > 0)) return { ask: false, notice: false };
            var differs = core.aspectDiffers(oldMap.width, oldMap.height, newW, newH, 0.02);
            return { ask: differs, notice: !differs };
        }

        function replaceMessage(n) {
            return 'The new picture is a different shape, so your ' + (n === 1 ? 'marker' : n + ' markers') + ' may not line up.';
        }
        function replaceDetail(n) {
            return 'Keep markers leaves ' + (n === 1 ? 'it' : 'them') + ' where ' + (n === 1 ? 'it is' : 'they are') + ' on the new picture. ' +
                'Remove all markers deletes ' + (n === 1 ? 'it' : 'them') + '. Schedule items keep their location text either way.';
        }
        function removeMessage(n) {
            return 'Remove the site map' + (n > 0 ? ' and its ' + n + (n === 1 ? ' marker' : ' markers') : '') + '? Schedule items keep their location text.';
        }

        // What to tell the person for a reply that was not status 0. Server text (status 1) is shown as the server wrote it.
        function uploadFailure(r) {
            if (r && +r.status === 5) return { text: 'You have been signed out. Sign in again in another tab, then try again.', retry: true };
            if (r && +r.status === -1) {
                if (r.error && r.error !== 'network') return { text: String(r.error), retry: false };
                return { text: "Couldn't reach the server. Check your connection, then try again.", retry: true };
            }
            if (r && typeof r.error === 'string' && r.error) return { text: r.error, retry: false };
            return { text: 'The upload failed. Try again.', retry: true };
        }

        // The Edit site map button: only for editors, only when there is a map to edit, never while editing.
        function editButtonVisible(o) { return !!(o && o.canEdit && o.hasMap && !o.editing); }

        // After a failure the page was re-read: did the picture change from what it was before the attempt?
        function uploadLanded(beforeVersion, map) {
            return !!map && String(map.version == null ? '' : map.version) !== String(beforeVersion == null ? '' : beforeVersion);
        }

        // Tab order inside the replace dialog: index of the next control (wraps both ways).
        function trapIndex(cur, count, backwards) {
            if (count <= 0) return -1;
            if (cur < 0) return backwards ? count - 1 : 0;
            return backwards ? (cur - 1 + count) % count : (cur + 1) % count;
        }

        return {
            buildFields: buildFields, fullChange: fullChange, parseAliases: parseAliases, parseAliasesEx: parseAliasesEx,
            aliasNotice: aliasNotice, createDismissLatch: createDismissLatch, createTouchGuard: createTouchGuard, sameList: sameList,
            deleteMessage: deleteMessage, renamedMessage: renamedMessage, createQueue: createQueue,
            BUDGET: BUDGET, MAX_EDGE: MAX_EDGE, MSG_TYPE: MSG_TYPE, MSG_BIG: MSG_BIG,
            sniffType: sniffType, pngHasAlpha: pngHasAlpha, jpegPlan: jpegPlan, prepareWith: prepareWith,
            replacePlan: replacePlan, replaceMessage: replaceMessage, replaceDetail: replaceDetail, removeMessage: removeMessage,
            uploadFailure: uploadFailure, trapIndex: trapIndex, editButtonVisible: editButtonVisible, uploadLanded: uploadLanded
        };
    })();

    if (typeof module === 'object' && module.exports) module.exports = logic;
    if (root && root.document && root.EvConfig && root.EvConfig.siteMap && !root.EvSiteMapEdit) initDom(root, logic);

    // =====================================================================================
    // DOM wiring
    // =====================================================================================
    function initDom(win, L) {
        var Core = win.EvSiteMapCore, View = win.EvSiteMapView, Board = win.EvBoardCore, doc = win.document;
        if (!Core || !View || !Board) return;
        if (!doc.getElementById('esm-root')) return;

        var DRAG_PX = 5;                 // movement under this is a click, not a drag
        var KEY_DEBOUNCE = 600;
        var EDGE_PX = 40;                // auto-scroll band at the viewport's edges
        var PHONE = '(max-width: 700px)';

        var editing = false;
        var entering = null;
        var saved = {};                  // id -> the marker as the server last confirmed it
        var drafts = {};                 // temp id -> true: dropped, no label yet, nothing sent
        var tempSeq = 0;
        var nextKind = { icon: 'shape-pin', color: '' };
        var editorId = null;             // the marker whose panel is open
        var filled = { label: '', aliases: '' };   // what the page last put in the panel's text fields: anything else was typed
        var lateConflict = null;         // {id, text}: a conflict to report once the newer change that overtook it is saved
        var leaving = null;              // the promise of an exit() waiting for the last save; the editor takes no input
        var inline = null;               // {id, input, finish} while a label is edited in place
        var kbTimers = {};
        var drag = null;
        var drop = null;
        var dragRaf = 0;
        var posRaf = 0;
        var override = null;             // {text, kind}: a notice shown while the queue is idle
        var refreshing = false;
        var wasSaving = false;
        var idleWaiters = [];
        var unloadOn = false;
        var focusAfterPublish = null;
        var changeCounter = 0;           // bumped by every local pois change; a refresh that overlaps one is undone
        var publishDeferred = false;     // a publish held back while a marker is being dragged
        var clickOpen = 0;               // timer: a click on a marker opens its panel unless a double click follows
        var editorPristine = false;      // the panel was opened by a drop and nothing in it was touched
        var touchGuard = L.createTouchGuard();
        var dismissLatch = L.createDismissLatch();   // the press that only dismisses a panel must not also drop a marker
        var DBL_MS = 300;
        var up = null;                   // {phase:'preparing'|'uploading'|'asking', ctrl, cancelled}: an upload or remove in progress
        var upMsg = null;                // {text, kind, retry}: the last upload problem, shown in the empty card
        var past = null;                 // {phase:'loading'|'list'|'copying'|'error', sources, msg}: the "past event's map" list in the empty card
        var lastTry = null;              // {kind:'upload'|'remove', file, markers, replace}: what Retry repeats

        function $(id) { return doc.getElementById(id); }
        function cfg() { return win.EvConfig.siteMap || {}; }
        function pois() { return Array.isArray(cfg().pois) ? cfg().pois : []; }
        function limits() { return cfg().limits || {}; }
        function catalogue() { return cfg().catalogue && cfg().catalogue.groups ? cfg().catalogue : { groups: [], colors: [] }; }
        function phone() { return !!(win.matchMedia && win.matchMedia(PHONE).matches); }
        function clamp(v, lo, hi) { return Core.clamp(v, lo, hi); }

        function el(tag, cls, text) {
            var n = doc.createElement(tag);
            if (cls) n.className = cls;
            if (text != null) n.textContent = text;
            return n;
        }
        function button(cls, text, label, tip) {
            var b = el('button', cls, text);
            b.type = 'button';
            if (label) b.setAttribute('aria-label', label);
            if (tip) b.setAttribute('data-tip', tip);
            return b;
        }

        function poiById(id) {
            var list = pois();
            for (var i = 0; i < list.length; i++) if (+list[i].id === +id) return list[i];
            return null;
        }
        function clonePoi(p) {
            var c = {}; for (var k in p) if (Object.prototype.hasOwnProperty.call(p, k)) c[k] = p[k];
            c.aliases = Array.isArray(p.aliases) ? p.aliases.slice() : [];
            return c;
        }
        function setPois(next) { changeCounter++; win.EvConfig.siteMap.pois = next; }   // always a NEW array

        function snapshotSaved() {
            saved = {};
            pois().forEach(function (p) { if (+p.id > 0) saved[p.id] = clonePoi(p); });
        }

        // ---- Changing markers --------------------------------------------------------

        // Replace one marker with a patched copy. silent: no esm:changed (drags and key steps publish at the end).
        function updatePoi(id, patch, silent) {
            var out = null;
            setPois(pois().map(function (p) {
                if (+p.id !== +id) return p;
                out = clonePoi(p);
                for (var k in patch) if (Object.prototype.hasOwnProperty.call(patch, k)) out[k] = patch[k];
                return out;
            }));
            if (out && !silent) publish();
            return out;
        }

        function publish() {
            if (drag && drag.moved) { publishDeferred = true; return; }    // re-ordering the dragged <li> would drop its pointer capture
            publishDeferred = false;
            var ae = doc.activeElement;
            var keep = null;
            if (ae && ae.classList && ae.classList.contains('esm-marker') && ae.closest) {
                var li = ae.closest('.esm-poi');
                if (li) keep = +li.getAttribute('data-id');
            }
            if (focusAfterPublish != null) { keep = focusAfterPublish; focusAfterPublish = null; }
            doc.dispatchEvent(new win.CustomEvent('esm:changed', { detail: { pois: pois() } }));
            if (keep != null && doc.activeElement !== ae) {          // the re-render moved or replaced the focused marker
                var b = markerButton(keep);
                if (b) b.focus({ preventScroll: true });
            }
            syncEditor();
        }

        function markerLi(id) { return View.markerEl(id); }
        function markerButton(id) { var li = markerLi(id); return li ? li.querySelector('.esm-marker') : null; }

        function change(id, patch) {                       // a local change that must also be saved
            id = q.canon(id);
            var p = updatePoi(id, patch);
            if (!p || drafts[id]) return p;                // a draft is sent whole when it gets its label
            q.enqueueUpdate(id, patch);
            override = null;
            renderBar();
            return p;
        }

        // ---- The save queue ----------------------------------------------------------

        var q = L.createQueue({
            core: Core,
            post: function (action, fields) { return post(action, toForm(fields)); },
            seen: function (id) { return saved[id] ? saved[id].version : ''; },
            on: {
                state: onQueueState,
                mapped: function (k, realId) {
                    var li = markerLi(k);
                    if (li) li.setAttribute('data-id', String(realId));       // the viewer reuses this element
                    if (doc.activeElement && li && li.contains(doc.activeElement)) focusAfterPublish = realId;
                    setPois(pois().map(function (p) { if (+p.id !== +k) return p; var c = clonePoi(p); c.id = realId; return c; }));
                    if (editorId === k) editorId = realId;
                    if (drag && drag.id === k) drag.id = realId;
                    if (kbTimers[k]) { kbTimers[realId] = kbTimers[k]; delete kbTimers[k]; }
                },
                applied: function (id, poi, info) {
                    saved[id] = clonePoi(poi);
                    if (poiById(id)) {
                        if (info.stale) updatePoi(id, { version: poi.version }, true);   // a newer local change is still waiting
                        else setPois(pois().map(function (p) { return +p.id === +id ? clonePoi(poi) : p; }));
                    }
                    publish();
                    if (!info.stale && lateConflict && lateConflict.id === id) syncEditor(true);
                },
                conflict: function (id, poi, info) {
                    var before = poiById(id);
                    saved[id] = clonePoi(poi);
                    if (poiById(id)) {
                        var said = "Someone else changed '" + String(poi.label || (before && before.label) || '') + "'. Showing their version";
                        if (info.stale) {
                            updatePoi(id, { version: poi.version }, true);
                            lateConflict = { id: id, text: said + ', with your latest change.' };
                        } else {
                            setPois(pois().map(function (p) { return +p.id === +id ? clonePoi(poi) : p; }));
                            setBar(said + '.', 'info');
                            override.stale = true;
                        }
                    }
                    publish();
                    if (!info.stale) syncEditor(true);
                },
                gone: function (id) {
                    var p = poiById(id);
                    var name = p ? String(p.label) : 'A marker';
                    delete saved[id];
                    if (editorId === id) hideEditor();
                    setPois(pois().filter(function (x) { return +x.id !== +id; }));
                    publish();
                    setBar("'" + name + "' was removed by someone else.", 'info');
                },
                deleted: function (id) { delete saved[id]; },
                rejected: function (kind, id, error) {
                    if (kind === 'add') {
                        if (!poiById(id)) return;                              // already deleted here: nothing to undo or report
                        if (editorId === id) hideEditor();
                        setPois(pois().filter(function (x) { return +x.id !== +id; }));
                    } else if (kind === 'update') {
                        if (saved[id]) setPois(pois().map(function (p) { return +p.id === +id ? clonePoi(saved[id]) : p; }));
                    } else if (kind === 'delete') {
                        if (saved[id] && !poiById(id)) setPois(pois().concat([clonePoi(saved[id])]));
                    }
                    publish();
                    setBar(String(error), 'error');
                },
                relabeled: function (n, label) {
                    setBar(L.renamedMessage(n, label), 'ok');
                    // The server rewrote the schedule's location text: re-read the page so the List rows (text, place
                    // link, pin), the board and EvConfig.schedule are current, then redraw the places list's counts.
                    if (typeof win.evRefreshSchedulePage === 'function') {
                        listSig = placesSig();                      // read here, so the idle queue does not read it again
                        win.evRefreshSchedulePage().then(function () { View.render(); }, function () { /* stays as it is */ });
                    } else if (typeof win.evRefreshScheduleGrid === 'function') {
                        win.evRefreshScheduleGrid();
                    }
                },
                stopped: function () { renderBar(); }
            }
        });

        function onQueueState(s) {
            if (s === 'saving') wasSaving = true;
            if (s === 'idle' && wasSaving) { wasSaving = false; View.announce('Saved'); }
            if (s === 'idle') { showLateConflict(); refreshList(); }
            updateUnload();
            renderBar();
            if (s === 'idle' || s === 'failed') {
                var w = idleWaiters; idleWaiters = [];
                w.forEach(function (fn) { fn(s === 'idle'); });
            }
        }

        // Not while a key move or a drag is still to be queued: its save would clear the notice.
        function showLateConflict() {
            if (!lateConflict || Object.keys(kbTimers).length || drag) return;
            var text = lateConflict.text;
            lateConflict = null;
            if (override && override.kind === 'error') setBar(override.text + ' ' + text, 'error');
            else { setBar(text, 'info'); override.stale = true; }
        }

        // A notice about one marker's edit is out of date once its editor closes or another opens.
        function clearStaleNotice() { if (override && override.stale) setBar(''); }

        function dirty() {
            if (Object.keys(kbTimers).length) return true;                // an arrow-key move waiting out its debounce
            if (editorId != null && isDraft(editorId)) {                  // a new marker with a name typed but not committed
                var i = editorEl() && editorEl().querySelector('.esm-ed-label');
                if (i && i.value.trim()) return true;
            }
            return false;
        }
        function updateUnload() { setUnload(q.state() !== 'idle' || dirty() || !!up); }

        function setUnload(on) {
            if (on === unloadOn) return;
            unloadOn = on;
            if (on) win.addEventListener('beforeunload', onBeforeUnload);
            else win.removeEventListener('beforeunload', onBeforeUnload);
        }
        function onBeforeUnload(e) { e.preventDefault(); e.returnValue = ''; return ''; }

        function toForm(fields) {
            var fd = new win.FormData();
            Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
            return fd;
        }

        // POST to EventAjax/<action>/<eventId>/<detailId>. Resolves the parsed JSON reply;
        // rejects {status:-1, error} when the server cannot be reached or does not answer in JSON.
        function post(action, formData, opts) {
            var url = win.EvConfig.uir + 'EventAjax/' + action + '/' + win.EvConfig.eventId + '/' + win.EvConfig.detailId;
            var init = {
                method: 'POST', body: formData || new win.FormData(), credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            };
            if (opts && opts.signal) init.signal = opts.signal;            // an upload can be cancelled
            return win.fetch(url, init).then(function (r) {
                return r.text().then(function (t) {
                    var j;
                    try { j = JSON.parse(t); } catch (ex) { j = null; }
                    if (!j || typeof j !== 'object') {
                        throw { status: -1, error: action === 'sitemap_image' ? 'That picture is too large to upload.' : 'network' };
                    }
                    return j;
                });
            }, function () { throw { status: -1, error: 'network' }; });
        }

        // ---- The status bar ----------------------------------------------------------

        function setBar(text, kind, action) {
            override = text ? { text: String(text), kind: kind || 'info', action: action || null } : null;   // action: {label, fn}
            renderBar();
        }

        function renderBar() {
            var host = $('esm-bar-status');
            if (!host) return;
            host.textContent = '';
            var s = Core.barState(q.state(), Object.keys(kbTimers).length > 0);
            host.setAttribute('data-state', s);
            var main = el('span', 'esm-bar-main');
            if (up) {
                uploadStatus(main);
            } else if (s === 'saving' || s === 'pending') {
                main.textContent = 'Saving…';
            } else if (s === 'failed') {
                main.appendChild(doc.createTextNode("Couldn't save · "));
                var retry = button('esm-bar-retry', 'Retry');
                retry.id = 'esm-retry-btn';
                retry.addEventListener('click', function () { q.retry(); });
                main.appendChild(retry);
                var r = q.lastReply();
                if (r && +r.status === 5) main.appendChild(el('span', 'esm-bar-note', ' You have been signed out. Sign in again in another tab, then Retry.'));
                else if (r && r.error && r.error !== 'network') main.appendChild(el('span', 'esm-bar-note', ' ' + String(r.error)));
            } else if (override) {
                main.textContent = override.text;
                host.setAttribute('data-kind', override.kind);
                if (override.action) {
                    main.appendChild(doc.createTextNode(' · '));
                    var act = button('esm-bar-retry', override.action.label);
                    act.addEventListener('click', override.action.fn);
                    main.appendChild(act);
                }
            } else {
                main.textContent = 'All changes saved';
            }
            if (s !== 'idle' || !override) host.removeAttribute('data-kind');
            host.appendChild(main);
        }

        function waitIdle() {
            if (q.state() === 'idle') return Promise.resolve(true);
            if (q.state() === 'failed') return Promise.resolve(false);
            return new Promise(function (resolve) { idleWaiters.push(resolve); });
        }

        // ---- Building the bar --------------------------------------------------------

        function buildBar() {
            var bar = $('esm-editbar');
            if (!bar || $('esm-done-btn')) return;              // built once; Task 11 fills #esm-editbar-file
            bar.textContent = '';
            var row = el('div', 'esm-editbar-row');
            var status = el('div', 'esm-bar-status');
            status.id = 'esm-bar-status';
            var title = el('strong', 'esm-bar-title', 'Editing site map');
            row.appendChild(title);
            row.appendChild(doc.createTextNode(' · '));
            row.appendChild(status);

            var group = el('div', 'esm-bar-group');
            var nextLbl = el('span', 'esm-bar-label', 'Next marker:');
            var nextBtn = button('esm-btn esm-next-btn');
            nextBtn.id = 'esm-next-btn';
            nextBtn.setAttribute('aria-haspopup', 'true');
            nextBtn.setAttribute('aria-expanded', 'false');
            nextBtn.setAttribute('data-tip', 'The kind of marker a click on the picture drops');
            group.appendChild(nextLbl);
            group.appendChild(nextBtn);
            var addBtn = button('esm-btn', '+ Add marker');
            addBtn.id = 'esm-add-btn';
            addBtn.setAttribute('data-tip', 'Drop a marker in the middle of what you can see');
            group.appendChild(addBtn);
            var file = el('span', 'esm-editbar-file');
            file.id = 'esm-editbar-file';
            buildFileControls(file);
            group.appendChild(file);
            var help = button('esm-btn esm-help-btn', '?', 'Keyboard help', 'Keyboard help');
            help.id = 'esm-help-btn';
            help.setAttribute('aria-expanded', 'false');
            group.appendChild(help);
            var done = button('esm-btn esm-btn-primary', 'Done');
            done.id = 'esm-done-btn';
            group.appendChild(done);
            row.appendChild(group);
            bar.appendChild(row);

            var pop = el('div', 'esm-help');
            pop.id = 'esm-help';
            pop.hidden = true;
            pop.appendChild(el('p', 'esm-help-h', 'Keys on a marker'));
            [
                ['Tab', 'Move between markers, top to bottom'],
                ['Arrow keys', 'Move it 1% of the picture (Shift: 0.1%)'],
                ['Enter', 'Edit its name, icon and colour'],
                ['Delete', 'Delete it'],
                ['Esc', 'Close the editor']
            ].forEach(function (k) {
                var line = el('p', 'esm-help-row');
                line.appendChild(el('kbd', '', k[0]));
                line.appendChild(doc.createTextNode(' ' + k[1]));
                pop.appendChild(line);
            });
            bar.appendChild(pop);

            nextBtn.addEventListener('click', function () { toggleNextPicker(); });
            addBtn.addEventListener('click', addAtCentre);
            help.addEventListener('click', function () {
                var open = pop.hidden;
                pop.hidden = !open;
                help.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            done.addEventListener('click', function () { exit(); });
            refreshNextBtn();
            renderBar();
        }

        function refreshNextBtn() {
            var b = $('esm-next-btn');
            if (!b) return;
            var def = View.iconDef(nextKind.icon) || {};
            b.textContent = '';
            var pin = el('span', 'esm-next-pin');
            pin.innerHTML = View.iconHtml(nextKind.icon, nextKind.color);      // catalogue values only
            b.appendChild(pin);
            b.appendChild(el('span', 'esm-next-name', String(def.name || 'Pin')));
            b.appendChild(el('i', 'fas fa-caret-down esm-next-caret'));
            b.lastChild.setAttribute('aria-hidden', 'true');
        }

        // ---- The icon picker ----------------------------------------------------------

        // Three headed groups, a grid of buttons (aria-label + data-tip = the name), arrows move within it.
        function buildPicker(currentIcon, color, onPick) {
            var wrap = el('div', 'esm-picker');
            catalogue().groups.forEach(function (g) {
                var head = el('p', 'esm-picker-h', String(g.label));
                var grid = el('div', 'esm-picker-grid');
                grid.setAttribute('role', 'group');
                grid.setAttribute('aria-label', String(g.label));
                (g.icons || []).forEach(function (ic) {
                    // No data-tip here: the picker scrolls, which clips a pseudo-element tooltip. The name shows in the caption below.
                    var b = button('esm-picker-btn', null, String(ic.name));
                    b.setAttribute('data-icon', String(ic.key));
                    b.setAttribute('data-name', String(ic.name));
                    b.setAttribute('aria-pressed', ic.key === currentIcon ? 'true' : 'false');
                    b.innerHTML = View.iconHtml(ic.key, color);                 // catalogue values only
                    b.tabIndex = -1;
                    b.addEventListener('click', function () { onPick(String(ic.key)); });
                    grid.appendChild(b);
                });
                wrap.appendChild(head);
                wrap.appendChild(grid);
            });
            var cap = el('p', 'esm-picker-name');
            cap.setAttribute('aria-hidden', 'true');
            wrap.appendChild(cap);
            function showName(e) {
                var b = e.target && e.target.closest ? e.target.closest('.esm-picker-btn') : null;
                cap.textContent = b ? b.getAttribute('data-name') : '';
            }
            wrap.addEventListener('mouseover', showName);
            wrap.addEventListener('focusin', showName);
            wrap.addEventListener('mouseleave', function () { cap.textContent = ''; });
            var all = wrap.querySelectorAll('.esm-picker-btn');
            var start = wrap.querySelector('.esm-picker-btn[aria-pressed="true"]') || all[0];
            if (start) start.tabIndex = 0;
            wrap.addEventListener('keydown', function (e) {
                var btns = Array.prototype.slice.call(wrap.querySelectorAll('.esm-picker-btn'));
                var cur = btns.indexOf(doc.activeElement);
                if (cur < 0) return;
                var cols = 1, grid = doc.activeElement.parentNode, kids = grid.children, top0 = kids[0].offsetTop;
                for (var i = 1; i < kids.length; i++) { if (kids[i].offsetTop === top0) cols++; else break; }
                var to = -1;
                if (e.key === 'ArrowRight') to = cur + 1;
                else if (e.key === 'ArrowLeft') to = cur - 1;
                else if (e.key === 'ArrowDown') to = cur + cols;
                else if (e.key === 'ArrowUp') to = cur - cols;
                else if (e.key === 'Home') to = 0;
                else if (e.key === 'End') to = btns.length - 1;
                else return;
                e.preventDefault();
                to = clamp(to, 0, btns.length - 1);
                btns.forEach(function (b) { b.tabIndex = -1; });
                btns[to].tabIndex = 0;
                btns[to].focus();
            });
            return wrap;
        }

        function nextPickerOpen() { var p = $('esm-next-picker'); return !!(p && !p.hidden); }

        function closeNextPicker(refocus) {
            var p = $('esm-next-picker');
            if (p) { p.hidden = true; p.textContent = ''; }
            var b = $('esm-next-btn');
            if (b) { b.setAttribute('aria-expanded', 'false'); if (refocus) b.focus(); }
        }

        function toggleNextPicker() {
            if (nextPickerOpen()) { closeNextPicker(true); return; }
            var bar = $('esm-editbar'), btn = $('esm-next-btn');
            if (!bar || !btn) return;
            var host = $('esm-next-picker');
            if (!host) {
                host = el('div', 'esm-picker-pop');
                host.id = 'esm-next-picker';
                bar.appendChild(host);
            }
            host.textContent = '';
            host.appendChild(buildPicker(nextKind.icon, nextKind.color, function (key) {
                nextKind.icon = key;
                refreshNextBtn();
                closeNextPicker(true);
            }));
            host.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            var br = bar.getBoundingClientRect(), r = btn.getBoundingClientRect();
            host.style.left = clamp(r.left - br.left, 0, Math.max(0, br.width - 300)) + 'px';
            host.style.top = (r.bottom - br.top + 4) + 'px';
            var pressed = host.querySelector('.esm-picker-btn[tabindex="0"]');
            if (pressed) pressed.focus();
        }

        // ---- The marker editor panel ----------------------------------------------------

        function isDraft(id) { return !!drafts[id]; }

        function editorEl() { return $('esm-poi-editor'); }

        function ensureEditor() {
            var p = editorEl();
            if (p) return p;
            p = el('div', 'esm-poi-editor');
            p.id = 'esm-poi-editor';
            p.setAttribute('role', 'dialog');
            p.setAttribute('aria-label', 'Edit marker');
            p.hidden = true;
            ['pointerdown', 'keydown', 'input'].forEach(function (t) { p.addEventListener(t, function () { editorPristine = false; }); });
            $('esm-root').appendChild(p);
            return p;
        }

        function openEditor(id, opt) {
            opt = opt || {};
            id = q.canon(id);
            var poi = poiById(id);
            if (!poi) return;
            closeInline(true);
            if (editorId != null && editorId !== id) closeEditor(false);
            clearStaleNotice();
            closeNextPicker(false);
            editorId = id;
            editorPristine = false;
            var p = ensureEditor();
            p.hidden = false;
            buildEditorContents(p, poi);
            positionEditor();
            if (phone()) scrollMarkerAboveSheet(id);
            var input = p.querySelector('.esm-ed-label');
            if (input && opt.focus !== false) {
                input.focus({ preventScroll: true });
                if (opt.select !== false) input.select();
            }
        }

        function buildEditorContents(p, poi) {
            p.textContent = '';
            var lim = limits();

            var labelWrap = el('div', 'esm-ed-field');
            var labelLbl = el('label', 'esm-ed-lbl', 'Name');
            labelLbl.setAttribute('for', 'esm-ed-label');
            var row = el('div', 'esm-ed-row');
            var iconBtn = button('esm-btn esm-ed-icon', null, 'Change icon', 'Change icon');
            iconBtn.id = 'esm-ed-icon';
            iconBtn.setAttribute('aria-haspopup', 'true');
            iconBtn.setAttribute('aria-expanded', 'false');
            var input = el('input', 'esm-ed-input esm-ed-label');
            input.type = 'text';
            input.id = 'esm-ed-label';
            input.maxLength = lim.label > 0 ? lim.label : 60;
            input.value = filled.label = String(poi.label || '');
            input.setAttribute('autocomplete', 'off');
            row.appendChild(iconBtn);
            row.appendChild(input);
            labelWrap.appendChild(labelLbl);
            labelWrap.appendChild(row);
            p.appendChild(labelWrap);

            var pickHost = el('div', 'esm-ed-picker');
            pickHost.id = 'esm-ed-picker';
            pickHost.hidden = true;
            p.appendChild(pickHost);

            var colorWrap = el('div', 'esm-ed-field');
            colorWrap.appendChild(el('span', 'esm-ed-lbl', 'Colour'));
            var sw = el('div', 'esm-ed-swatches');
            sw.setAttribute('role', 'group');
            sw.setAttribute('aria-label', 'Colour');
            var def = button('esm-swatch esm-swatch--default', 'Default', 'Default colour', 'Default colour');
            def.setAttribute('data-color', '');
            sw.appendChild(def);
            (catalogue().colors || []).forEach(function (c) {
                var b = button('esm-swatch', null, String(c.name), String(c.name));
                b.setAttribute('data-color', String(c.key));
                b.style.background = String(c.hex);
                sw.appendChild(b);
            });
            colorWrap.appendChild(sw);
            p.appendChild(colorWrap);

            var aliasWrap = el('div', 'esm-ed-field');
            var aliasLbl = el('label', 'esm-ed-lbl', 'Also called');
            aliasLbl.setAttribute('for', 'esm-ed-aliases');
            var aliasIn = el('input', 'esm-ed-input esm-ed-aliases');
            aliasIn.type = 'text';
            aliasIn.id = 'esm-ed-aliases';
            aliasIn.setAttribute('autocomplete', 'off');
            aliasIn.setAttribute('aria-describedby', 'esm-ed-aliases-hint');
            aliasIn.value = filled.aliases = aliasText(poi);
            var hint = el('p', 'esm-ed-hint', 'Other names people use for this place, so the schedule recognises them');
            hint.id = 'esm-ed-aliases-hint';
            aliasWrap.appendChild(aliasLbl);
            aliasWrap.appendChild(aliasIn);
            aliasWrap.appendChild(hint);
            p.appendChild(aliasWrap);

            var pos = el('p', 'esm-ed-pos');
            pos.id = 'esm-ed-pos';
            p.appendChild(pos);

            var actions = el('div', 'esm-ed-actions');
            var del = button('esm-btn esm-btn-danger', 'Delete');
            del.id = 'esm-ed-delete';
            var done = button('esm-btn esm-btn-primary', 'Done');
            done.id = 'esm-ed-done';
            actions.appendChild(del);
            actions.appendChild(done);
            p.appendChild(actions);

            // Handlers read editorId when they fire, so a temp id remapped after its add still works.
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); closeEditor(true); }
                else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeEditor(true, true); }
            });
            input.addEventListener('change', commitLabel);
            input.addEventListener('input', updateUnload);
            aliasIn.addEventListener('change', commitAliases);
            aliasIn.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); commitAliases(); closeEditor(true); }
            });
            iconBtn.addEventListener('click', toggleEditorPicker);
            sw.addEventListener('click', function (e) {
                var b = e.target.closest ? e.target.closest('.esm-swatch') : null;
                if (!b || editorId == null) return;
                setColor(editorId, b.getAttribute('data-color') || '');
            });
            del.addEventListener('click', function () { if (editorId != null) requestDelete(editorId); });
            done.addEventListener('click', function () { closeEditor(true); });
            syncEditor();
        }

        function aliasText(poi) { return (poi.aliases || []).join(', '); }

        // A text field nobody has typed in follows the marker, focused or not. Typed text stays, unless
        // theirs (a conflict) and the marker's own value moved under it: then the marker's value wins.
        function syncField(input, key, now, theirs) {
            if (!input) return;
            if (input.value !== filled[key] && !(theirs && now !== filled[key])) return;
            if (input.value !== now) input.value = now;
            filled[key] = now;
        }

        // Bring the open panel in step with the marker (after a conflict, a revert, a drag, a key step).
        function syncEditor(theirs) {
            var p = editorEl();
            if (!p || p.hidden || editorId == null) return;
            var poi = poiById(editorId);
            if (!poi) return;
            syncField(p.querySelector('.esm-ed-label'), 'label', String(poi.label || ''), theirs);
            syncField(p.querySelector('.esm-ed-aliases'), 'aliases', aliasText(poi), theirs);
            var iconBtn = $('esm-ed-icon');
            if (iconBtn) iconBtn.innerHTML = View.iconHtml(poi.icon, poi.color);
            Array.prototype.forEach.call(p.querySelectorAll('.esm-swatch'), function (b) {
                b.setAttribute('aria-pressed', (b.getAttribute('data-color') || '') === String(poi.color || '') ? 'true' : 'false');
            });
            var pos = $('esm-ed-pos');
            if (pos) pos.textContent = Core.formatPosition(poi.x, poi.y);
            Array.prototype.forEach.call(p.querySelectorAll('.esm-picker-btn'), function (b) {
                b.setAttribute('aria-pressed', b.getAttribute('data-icon') === poi.icon ? 'true' : 'false');
            });
        }

        function pickIcon(key) {
            if (editorId == null) return;
            nextKind.icon = key;
            refreshNextBtn();
            change(editorId, { icon: key });
            hideEditorPicker(true);
        }

        function setColor(id, key) {
            nextKind.color = key;
            refreshNextBtn();
            change(id, { color: key });
        }

        function toggleEditorPicker() {
            var host = $('esm-ed-picker'), btn = $('esm-ed-icon'), poi = poiById(editorId);
            if (!host || !btn || !poi) return;
            if (!host.hidden) { hideEditorPicker(true); return; }
            host.textContent = '';
            host.appendChild(buildPicker(poi.icon, poi.color, pickIcon));
            host.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            var cur = host.querySelector('.esm-picker-btn[tabindex="0"]');
            if (cur) cur.focus({ preventScroll: true });
            positionEditor();
        }

        function editorPickerOpen() { var h = $('esm-ed-picker'); return !!(h && !h.hidden); }

        function hideEditorPicker(refocus) {
            var host = $('esm-ed-picker'), btn = $('esm-ed-icon');
            if (host) { host.hidden = true; host.textContent = ''; }
            if (btn) { btn.setAttribute('aria-expanded', 'false'); if (refocus) btn.focus({ preventScroll: true }); }
            positionEditor();
        }

        function hideEditor() {
            var p = editorEl();
            editorId = null;                                // first: removing a focused field can fire its change event
            if (p) { p.hidden = true; p.textContent = ''; }
            updateUnload();
        }

        // Commit what is typed, close the panel. discard: Esc puts the typed text back (a draft is removed).
        function closeEditor(refocus, discard) {
            if (editorId == null) return;
            var id = editorId;
            var p = editorEl();
            clearStaleNotice();                             // before the commit below, which may raise a new one
            if (!discard && p && !p.hidden) {
                commitLabel();
                commitAliases();
            }
            id = q.canon(id);
            if (isDraft(id)) {                              // no label committed: nothing was sent, nothing stays
                var poi = poiById(id);
                if (discard || !poi || !String(poi.label || '').trim()) removeDraft(id);
            }
            hideEditor();
            if (refocus) {
                var b = markerButton(id);
                if (b) b.focus({ preventScroll: true });
            }
        }

        // Both commits save only what was typed: an untouched field may hold an older value than the marker.
        function commitLabel() {
            var p = editorEl();
            if (!p || p.hidden || editorId == null) return;
            var input = p.querySelector('.esm-ed-label');
            if (!input || input.value === filled.label) return;
            filled.label = input.value;
            applyLabel(editorId, input.value);
            syncEditor();
        }

        function commitAliases() {
            var p = editorEl();
            if (!p || p.hidden || editorId == null) return;
            var input = p.querySelector('.esm-ed-aliases');
            var poi = poiById(editorId);
            if (!input || !poi || input.value === filled.aliases) return;
            var own = Board.placeKey(poi.label);
            var ex = L.parseAliasesEx(input.value, limits(), function (a) { return own && Board.placeKey(a) === own; });
            var list = ex.list;
            input.value = filled.aliases = list.join(', ');
            if (!L.sameList(list, poi.aliases || [])) change(editorId, { aliases: list });
            var note = L.aliasNotice(ex, limits());
            if (note) setBar(note, 'info');
        }

        // The label: a draft is sent as an add on its first non-empty commit; an empty label is never saved.
        function applyLabel(id, raw) {
            id = q.canon(id);
            var poi = poiById(id);
            if (!poi) return;
            var max = limits().label > 0 ? limits().label : 60;
            var val = String(raw == null ? '' : raw).replace(/\s+/g, ' ').trim().slice(0, max).trim();
            if (isDraft(id)) {
                if (!val) return;                           // closeEditor / the inline editor drops the draft
                delete drafts[id];
                var np = updatePoi(id, { label: val });
                q.enqueueAdd(id, L.fullChange(np));
                override = null;
                renderBar();
                return;
            }
            if (!val) {
                setBar('A marker needs a name.', 'error');
                override.stale = true;
                return;                                     // commitLabel puts the saved name back in the field
            }
            if (val !== poi.label) change(id, { label: val });
        }

        function removeDraft(id) {
            delete drafts[id];
            if (editorId === id) hideEditor();
            setPois(pois().filter(function (p) { return +p.id !== +id; }));
            publish();
            updateUnload();
        }

        function positionEditor() {
            var p = editorEl();
            if (!p || p.hidden || editorId == null) return;
            if (phone()) { p.style.left = ''; p.style.top = ''; return; }          // a bottom sheet in CSS
            var li = markerLi(editorId), pin = li && li.querySelector('.esm-pin');
            if (!pin) return;
            var pr = pin.getBoundingClientRect();
            var w = p.offsetWidth, h = p.offsetHeight, vw = win.innerWidth, vh = win.innerHeight;
            var left = pr.right + 12;
            if (left + w > vw - 8) left = pr.left - w - 12;
            left = clamp(left, 8, Math.max(8, vw - w - 8));
            var top = clamp(pr.top - 8, 8, Math.max(8, vh - h - 8));
            p.style.left = left + 'px';
            p.style.top = top + 'px';
        }

        function schedulePosition() {
            if (posRaf) return;
            posRaf = win.requestAnimationFrame(function () { posRaf = 0; positionEditor(); });
        }

        function scrollMarkerAboveSheet(id) {
            var p = editorEl(), li = markerLi(id), pin = li && li.querySelector('.esm-pin');
            if (!p || !pin) return;
            var over = pin.getBoundingClientRect().bottom - (win.innerHeight - p.offsetHeight) + 24;
            if (over > 0) win.scrollBy(0, over);
        }

        // ---- Dropping markers -----------------------------------------------------------

        function imgRect() {
            var img = View.imgEl();
            return img ? img.getBoundingClientRect() : null;
        }

        function createMarker(x, y) {
            closeEditor(false);
            closeNextPicker(false);
            var max = limits().pois > 0 ? limits().pois : 150;
            if (pois().length >= max) { setBar('This map already has ' + max + ' markers, the most it can hold.', 'error'); return; }
            var def = View.iconDef(nextKind.icon) || {};
            var suggest = typeof def.suggest === 'string' ? def.suggest.trim() : '';
            var id = --tempSeq;
            var poi = { id: id, label: suggest, aliases: [], icon: nextKind.icon, color: nextKind.color, x: x, y: y, version: '' };
            setPois(pois().concat([poi]));
            if (suggest) { q.enqueueAdd(id, L.fullChange(poi)); override = null; renderBar(); }   // saved at once
            else drafts[id] = true;                                                                // saved with its first label
            publish();
            openEditor(id, { select: true });
            editorPristine = true;                              // a click on the picture drops the next one
        }

        function placeAt(clientX, clientY) {
            var r = imgRect();
            if (!r || !r.width || !r.height) return;
            var pt = Core.percentFromPoint(clientX, clientY, r);
            createMarker(pt.x, pt.y);
        }

        function addAtCentre() {
            var r = imgRect(), vp = View.viewportEl();
            if (!r) return;
            var v = vp ? vp.getBoundingClientRect() : r;
            var l = Math.max(v.left, r.left), rt = Math.min(v.right, r.right);
            var t = Math.max(v.top, r.top), b = Math.min(v.bottom, r.bottom);
            if (rt <= l || b <= t) { l = r.left; rt = r.right; t = r.top; b = r.bottom; }
            var pt = Core.percentFromPoint((l + rt) / 2, (t + b) / 2, r);
            createMarker(pt.x, pt.y);
        }

        // ---- Dragging --------------------------------------------------------------------

        function applyDrag() {
            if (!drag) return;
            var r = imgRect();
            if (!r) return;
            var pt = Core.dragPercent(drag.lastX, drag.lastY, r, drag.grab);
            drag.cur = pt;
            var li = markerLi(drag.id);
            if (li) { li.style.left = pt.x + '%'; li.style.top = pt.y + '%'; }
            updatePoi(drag.id, { x: pt.x, y: pt.y }, true);
            q.touch(drag.id);
            View.placeLabels([drag.id]);
            if (editorId === drag.id) { syncEditor(); positionEditor(); }
        }

        function autoScrollStep() {
            dragRaf = 0;
            if (!drag || !drag.moved) return;
            var vp = View.viewportEl();
            if (!vp) return;
            var v = vp.getBoundingClientRect();
            var dx = 0, dy = 0;
            if (drag.lastX < v.left + EDGE_PX) dx = -Math.ceil(clamp((v.left + EDGE_PX - drag.lastX) / EDGE_PX, 0, 1) * 18);
            else if (drag.lastX > v.right - EDGE_PX) dx = Math.ceil(clamp((drag.lastX - (v.right - EDGE_PX)) / EDGE_PX, 0, 1) * 18);
            if (drag.lastY < v.top + EDGE_PX) dy = -Math.ceil(clamp((v.top + EDGE_PX - drag.lastY) / EDGE_PX, 0, 1) * 18);
            else if (drag.lastY > v.bottom - EDGE_PX) dy = Math.ceil(clamp((drag.lastY - (v.bottom - EDGE_PX)) / EDGE_PX, 0, 1) * 18);
            if (!dx && !dy) return;
            vp.scrollLeft += dx;
            vp.scrollTop += dy;
            applyDrag();
            dragRaf = win.requestAnimationFrame(autoScrollStep);
        }

        function onPointerDown(e) {
            var dismissed = dismissLatch.take();             // consumed by every press, whatever it hits
            if (!editing) return;
            var t = e.target;
            if (touchGuard.multi()) {                                        // a second finger: a pinch, not a drop or a drag
                drop = null;
                if (drag) cancelDrag();                                      // the marker goes back to its last saved spot
                return;
            }
            if (drop && e.pointerId !== drop.id) drop = null;
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            var btn = t.closest ? t.closest('.esm-marker') : null;
            if (btn) {
                if (inline) return;
                if (clickOpen) { win.clearTimeout(clickOpen); clickOpen = 0; }
                var li = btn.closest('.esm-poi');
                var id = li ? +li.getAttribute('data-id') : 0;
                var poi = poiById(id), r = imgRect();
                if (!poi || !r) return;
                drag = {
                    pointerId: e.pointerId, id: id, btn: btn, sx: e.clientX, sy: e.clientY, lastX: e.clientX, lastY: e.clientY,
                    grab: Core.grabOffset(e.clientX, e.clientY, r, poi.x, poi.y), moved: false, cur: null, orig: { x: poi.x, y: poi.y }
                };
                try { btn.setPointerCapture(e.pointerId); } catch (ex) { /* synthetic pointer */ }
                btn.addEventListener('lostpointercapture', onLostCapture, { once: true });
                e.preventDefault();                                          // no text selection, no scroll start
                btn.focus({ preventScroll: true });
                return;
            }
            if (t.id === 'esm-img') drop = { id: e.pointerId, x: e.clientX, y: e.clientY, dismiss: dismissed };
        }

        function onPointerMove(e) {
            if (!drag || e.pointerId !== drag.pointerId) return;
            if (e.pointerType === 'mouse' && e.buttons === 0) { finishDrag(false); return; }   // released where we could not hear it
            drag.lastX = e.clientX; drag.lastY = e.clientY;
            if (!drag.moved) {
                if (Math.hypot(e.clientX - drag.sx, e.clientY - drag.sy) < DRAG_PX) return;
                drag.moved = true;
                if (editorId != null && editorId !== drag.id) closeEditor(false);
                hideEditorPicker(false);
            }
            applyDrag();
            if (!dragRaf) dragRaf = win.requestAnimationFrame(autoScrollStep);
        }

        // End the drag exactly once (the first caller clears `drag`): save the position, or for a click open the panel.
        function finishDrag(asClick) {
            if (!drag) return;
            var d = drag;
            drag = null;
            if (dragRaf) { win.cancelAnimationFrame(dragRaf); dragRaf = 0; }
            if (d.moved && d.cur) {
                if (isDraft(d.id)) publish();                              // local only until it has a label
                else { publish(); q.enqueueUpdate(d.id, { x: d.cur.x, y: d.cur.y }); override = null; renderBar(); }
            } else if (publishDeferred) {
                publish();
            }
            if (!d.moved && asClick) {
                if (clickOpen) win.clearTimeout(clickOpen);
                // Wait out a possible double click, which renames in place instead of opening the panel.
                clickOpen = win.setTimeout(function () {
                    clickOpen = 0;
                    if (editing && poiById(d.id)) openEditor(d.id, { select: false });
                }, DBL_MS);
            }
        }

        function onLostCapture(e) {
            if (drag && e.pointerId === drag.pointerId) finishDrag(false);
        }

        function onPointerUp(e) {
            var multi = touchGuard.multi();
            if (drag && e.pointerId === drag.pointerId) { if (multi) cancelDrag(); else finishDrag(true); return; }
            if (drop && e.pointerId === drop.id) {
                var dd = drop;
                drop = null;
                if (!multi && !dd.dismiss && Math.hypot(e.clientX - dd.x, e.clientY - dd.y) < DRAG_PX && e.target.id === 'esm-img') placeAt(e.clientX, e.clientY);
            }
        }

        function onPointerCancel(e) {
            if (drop && e.pointerId === drop.id) drop = null;
            if (drag && e.pointerId === drag.pointerId) cancelDrag();
        }

        // Abandon the drag in progress without saving: the marker returns to where it was.
        function cancelDrag() {
            if (!drag) return;
            var d = drag;
            drag = null;
            if (dragRaf) { win.cancelAnimationFrame(dragRaf); dragRaf = 0; }
            if (d.moved) {
                updatePoi(d.id, d.orig, true);
                var li = markerLi(d.id);
                if (li) { li.style.left = d.orig.x + '%'; li.style.top = d.orig.y + '%'; }
                View.placeLabels([d.id]);
            }
            if (publishDeferred) publish();
            if (q.state() === 'idle') showLateConflict();
        }

        // ---- Keyboard on a marker ------------------------------------------------------------

        function flushMove(id) {
            id = q.canon(id);
            if (kbTimers[id]) { win.clearTimeout(kbTimers[id]); delete kbTimers[id]; }
            var poi = poiById(id);
            if (!poi) return;
            if (!isDraft(id)) { q.enqueueUpdate(id, { x: poi.x, y: poi.y }); override = null; }
            renderBar();
            publish();
            updateUnload();
        }

        function flushAllMoves() {
            Object.keys(kbTimers).forEach(function (k) { flushMove(+k); });
        }

        function onKeyDown(e) {
            if (!editing) return;
            var btn = e.target.closest ? e.target.closest('.esm-marker') : null;
            if (!btn) return;
            var li = btn.closest('.esm-poi');
            var id = li ? +li.getAttribute('data-id') : 0;
            var poi = poiById(id);
            if (!poi) return;
            var st = Core.keyStep(e.key, e.shiftKey);
            if (st) {
                e.preventDefault();
                var nx = Core.stepPercent(poi.x, st.dx), ny = Core.stepPercent(poi.y, st.dy);
                if (nx === poi.x && ny === poi.y) return;
                updatePoi(id, { x: nx, y: ny }, true);
                q.touch(id);
                li.style.left = nx + '%'; li.style.top = ny + '%';
                View.placeLabels([id]);
                View.announce(Core.announcePosition(String(poi.label || 'Marker'), nx, ny));
                if (editorId === id) { syncEditor(); positionEditor(); }
                if (kbTimers[id]) win.clearTimeout(kbTimers[id]);
                kbTimers[id] = win.setTimeout(function () { delete kbTimers[id]; flushMove(id); }, KEY_DEBOUNCE);
                updateUnload();
                renderBar();                       // 'Saving…' from the first key step, not only once the move is queued
            } else if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openEditor(id, { select: false });
            } else if (e.key === 'Delete' || e.key === 'Backspace') {
                e.preventDefault();
                requestDelete(id);
            } else if (e.key === 'Escape' && editorId != null) {
                e.preventDefault();
                closeEditor(true, true);
            }
        }

        // ---- Label in place ------------------------------------------------------------------

        function closeInline(commit) {
            if (inline) inline.finish(!!commit);
        }

        function startInline(id) {
            id = q.canon(id);
            var li = markerLi(id), poi = poiById(id);
            var label = li && li.querySelector('.esm-label');
            if (!li || !label || !poi) return;
            closeEditor(false);
            closeInline(true);
            var lr = label.getBoundingClientRect(), pr = li.getBoundingClientRect();
            var input = el('input', 'esm-label-input');
            input.type = 'text';
            var start = String(poi.label || '');
            input.value = start;
            input.maxLength = limits().label > 0 ? limits().label : 60;
            input.setAttribute('aria-label', 'Marker name');
            input.setAttribute('autocomplete', 'off');
            input.style.left = (lr.left - pr.left) + 'px';
            input.style.top = (lr.top - pr.top) + 'px';
            input.style.minWidth = Math.max(100, lr.width + 8) + 'px';
            li.classList.add('esm-inline-editing');
            li.appendChild(input);
            var finished = false;
            function finish(commit) {
                if (finished) return;
                finished = true;
                inline = null;
                var val = input.value;
                if (input.parentNode) input.parentNode.removeChild(input);
                li.classList.remove('esm-inline-editing');
                if (commit) {
                    if (val !== start) applyLabel(id, val);                   // untouched: the marker may have a newer name
                    if (isDraft(q.canon(id))) removeDraft(q.canon(id));       // an empty first label drops the marker
                } else if (isDraft(q.canon(id))) removeDraft(q.canon(id));
                var b = markerButton(q.canon(id));
                if (b && doc.activeElement === doc.body) b.focus({ preventScroll: true });
            }
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); finish(true); }
                else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); finish(false); }
            });
            input.addEventListener('blur', function () { finish(true); });
            inline = { id: id, input: input, finish: finish };
            input.focus();
            input.select();
        }

        // ---- Deleting ---------------------------------------------------------------------

        function useCount(poi) {
            var list = pois();
            var k = Board.placeKey(poi.label);
            if (!k) return { n: 0, last: false };
            var pl = null;
            Board.placesFromPois(list).forEach(function (x) { if (x.key === k) pl = x; });
            if (!pl) return { n: 0, last: false };
            var keys = Object.create(null);
            keys[pl.key] = true;
            (pl.aliases || []).forEach(function (a) { var ak = Board.placeKey(a); if (ak) keys[ak] = true; });
            var sched = Array.isArray(win.EvConfig.schedule) ? win.EvConfig.schedule : [];
            var n = sched.filter(function (it) { return keys[Board.placeKey(String(it.Location || ''))]; }).length;
            return { n: n, last: pl.poiIds.length === 1 && +pl.poiIds[0] === +poi.id };
        }

        // Always the in-page modal (knConfirm, or the shared banner modal); never a native dialog.
        var confirmListener = null;
        function confirmDialog(message, onOk, title, onCancel, okLabel) {
            var overlay = $('kn-confirm-overlay');
            if (typeof win.knConfirm === 'function' && overlay) {
                win.knConfirm(message, onOk, title, okLabel);
                var cancel = $('kn-confirm-cancel-btn');
                if (cancel) cancel.focus();                                  // knConfirm itself leaves focus behind the modal
                if (confirmListener) overlay.removeEventListener('click', confirmListener);
                confirmListener = function (e) {
                    var hit = e.target === overlay ? 'cancel' : (e.target.closest && e.target.closest('#kn-confirm-ok-btn, #kn-confirm-cancel-btn, #kn-confirm-close-btn'));
                    if (!hit) return;                                         // a click on the dialog's text keeps it open
                    overlay.removeEventListener('click', confirmListener);
                    confirmListener = null;
                    if (hit !== 'cancel' && hit.id === 'kn-confirm-ok-btn') return;
                    if (onCancel) onCancel();
                };
                overlay.addEventListener('click', confirmListener);
            }
            else if (typeof win.bannerConfirm === 'function') win.bannerConfirm(title, message, onOk, okLabel);
            else setBar("Couldn't open the confirmation. Nothing was deleted.", 'error');
        }

        function requestDelete(id) {
            id = q.canon(id);
            var poi = poiById(id);
            if (!poi) return;
            if (isDraft(id) && !String(poi.label || '').trim()) { removeDraft(id); return; }
            var use = useCount(poi);
            confirmDialog(L.deleteMessage(String(poi.label), use.n, use.last), function () { doDelete(id); }, 'Delete marker', function () {
                var b = markerButton(q.canon(id));
                if (b) b.focus({ preventScroll: true });
            }, 'Delete');
        }

        function doDelete(id) {
            id = q.canon(id);
            var poi = poiById(id);
            if (!poi) return;
            if (kbTimers[id]) { win.clearTimeout(kbTimers[id]); delete kbTimers[id]; }
            if (editorId === id) hideEditor();
            updateUnload();
            closeInline(false);
            var wasDraft = isDraft(id);
            delete drafts[id];
            setPois(pois().filter(function (p) { return +p.id !== +id; }));
            publish();
            if (!wasDraft) { q.enqueueDelete(id); override = null; renderBar(); }
            var next = $('esm-add-btn');
            if (next) next.focus({ preventScroll: true });
            View.announce("Deleted '" + String(poi.label || 'marker') + "'");
        }

        // ---- Entering and leaving ------------------------------------------------------------

        // One rule for the button's visibility (it is in the page for every editor, hidden while there is no map).
        function syncEditButton() {
            var b = $('esm-edit-btn');
            if (b) b.hidden = !L.editButtonVisible({ canEdit: cfg().canEdit !== false, hasMap: !!cfg().map, editing: editing });
        }

        function enter() {
            if (!cfg().map) { syncEditButton(); renderEmpty(); return Promise.resolve(); }     // nothing to edit yet: the empty card is the way in
            if (editing) return Promise.resolve();
            if (entering) return entering;
            var failed = false;
            entering = View.refresh().then(null, function () { failed = true; }).then(function () {
                entering = null;
                editing = true;
                snapshotSaved();
                View.setMode('edit');
                buildBar();
                var bar = $('esm-editbar');
                if (bar) bar.hidden = false;
                syncEditButton();
                override = null;
                if (failed) setBar("Couldn't check for newer changes. Showing this page's copy.", 'error');
                else renderBar();
                var first = $('esm-next-btn');
                if (first) first.focus({ preventScroll: true });
            });
            return entering;
        }

        // The schedule List's place links are drawn by the server from the saved markers: what it last drew them from.
        function placesSig() {
            if (!cfg().map) return '';
            return JSON.stringify(Board.placesFromPois(pois()).map(function (pl) { return [pl.name, pl.aliases, pl.icon, pl.color]; }));
        }
        var listSig = placesSig();
        function refreshList() {
            var sig = placesSig();
            if (sig === listSig || typeof win.evRefreshSchedulePage !== 'function') return;
            listSig = sig;
            win.evRefreshSchedulePage();
        }

        function exit() {
            if (!editing) return Promise.resolve(true);
            if (leaving) return leaving;
            if (drag) finishDrag(false);
            if (clickOpen) { win.clearTimeout(clickOpen); clickOpen = 0; }
            closeInline(true);
            closeEditor(false);
            closeNextPicker(false);
            flushAllMoves();
            Object.keys(drafts).forEach(function (k) { removeDraft(+k); });
            var done = $('esm-done-btn');
            if (done) done.disabled = true;
            leaving = waitIdle().then(function (ok) {
                leaving = null;
                if (done) done.disabled = false;
                if (!ok) { renderBar(); return false; }                      // failed: stay here, Retry is showing
                editing = false;
                View.setMode('view');
                var bar = $('esm-editbar');
                if (bar) bar.hidden = true;
                var help = $('esm-help');
                if (help) help.hidden = true;
                syncEditButton();
                var eb = $('esm-edit-btn');
                if (eb && !eb.hidden) eb.focus({ preventScroll: true });
                refreshList();
                return true;
            });
            return leaving;
        }

        function queueState() { return q.state(); }

        // ---- Wiring ------------------------------------------------------------------------

        function bindOnce() {
            var root = $('esm-root');
            if (!root || root.getAttribute('data-esm-edit')) return;
            root.setAttribute('data-esm-edit', '1');
            // While a picture is going up the editor is frozen: nothing but Cancel gets through. The same while
            // Done waits for the last save, when only the zoom buttons work.
            ['pointerdown', 'keydown', 'click', 'dblclick'].forEach(function (t) {
                root.addEventListener(t, function (e) {
                    if (!up && !leaving) return;
                    if (e.target.closest && e.target.closest(up ? '.esm-up-cancel' : '#esm-toolbar')) return;
                    if (t === 'keydown' && e.key === 'Tab') return;
                    e.stopPropagation();
                    if (t !== 'pointerdown') e.preventDefault();
                }, true);
            });
            root.addEventListener('pointerdown', onPointerDown);
            root.addEventListener('pointermove', onPointerMove);
            root.addEventListener('pointerup', onPointerUp);
            root.addEventListener('pointercancel', onPointerCancel);
            root.addEventListener('keydown', onKeyDown);
            root.addEventListener('dblclick', function (e) {
                if (!editing) return;
                if (e.target.closest && e.target.closest('.esm-label-input')) return;
                // Pointer capture retargets the click to the marker's button, so match the marker, not just its label.
                var li = e.target.closest ? e.target.closest('.esm-poi') : null;
                if (!li) return;
                if (clickOpen) { win.clearTimeout(clickOpen); clickOpen = 0; }
                e.preventDefault();
                startInline(+li.getAttribute('data-id'));
            });
            var eb = $('esm-edit-btn');
            if (eb) eb.addEventListener('click', function () { enter(); });

            // Count touch pointers anywhere on the page (capture for down, so the root handlers see the new state;
            // bubble for up/cancel, so they still read this gesture's flag before it is released).
            doc.addEventListener('pointerdown', function (e) { touchGuard.down(e); }, true);
            ['pointerup', 'pointercancel'].forEach(function (t) {
                doc.addEventListener(t, function (e) { touchGuard.release(e); });
            });

            // Outside a panel, a press closes it (a click on a marker or the picture handles itself).
            doc.addEventListener('pointerdown', function (e) {
                if (!editing) return;
                var t = e.target;
                dismissLatch.take();                                         // never carry a flag over from an earlier press
                var inEd = t.closest && (t.closest('#esm-poi-editor') || t.closest('.esm-marker') || t.closest('#esm-img') || t.closest('.esm-label-input') || t.closest('#kn-confirm-overlay'));
                if (t.id === 'esm-img' && (nextPickerOpen() || (editorId != null && !editorPristine))) {
                    dismissLatch.arm();                                      // this press only dismisses; it must not drop a marker
                    if (editorId != null) closeEditor(false);
                }
                if (editorId != null && !inEd) closeEditor(false);
                if (nextPickerOpen() && !(t.closest && (t.closest('#esm-next-picker') || t.closest('#esm-next-btn')))) closeNextPicker(false);
                var help = $('esm-help');
                if (help && !help.hidden && !(t.closest && (t.closest('#esm-help') || t.closest('#esm-help-btn')))) {
                    help.hidden = true;
                    var hb = $('esm-help-btn');
                    if (hb) hb.setAttribute('aria-expanded', 'false');
                }
            }, true);
            doc.addEventListener('keydown', function (e) {
                if (!editing || (e.key !== 'Escape' && e.key !== 'Tab')) return;
                var ov = $('kn-confirm-overlay');
                if (e.key === 'Tab') {                                        // keep Tab inside the open confirm
                    if (!ov || !ov.classList.contains('kn-open')) return;
                    var ctls = ['kn-confirm-close-btn', 'kn-confirm-cancel-btn', 'kn-confirm-ok-btn'].map($).filter(Boolean);
                    var to = L.trapIndex(ctls.indexOf(doc.activeElement), ctls.length, e.shiftKey);
                    if (to >= 0) { e.preventDefault(); ctls[to].focus(); }
                    return;
                }
                if (ov && ov.classList.contains('kn-open')) {                // knConfirm has no Esc of its own
                    var cb = $('kn-confirm-cancel-btn');
                    if (cb) { e.preventDefault(); cb.click(); return; }
                }
                if (inline) return;                                           // the inline input handles its own Esc
                if (nextPickerOpen()) { e.preventDefault(); closeNextPicker(true); return; }
                if (editorPickerOpen()) { e.preventDefault(); hideEditorPicker(true); return; }
                var help = $('esm-help');
                if (help && !help.hidden) {
                    e.preventDefault(); help.hidden = true;
                    var hb = $('esm-help-btn');
                    if (hb) { hb.setAttribute('aria-expanded', 'false'); hb.focus(); }
                    return;
                }
                if (editorId != null) { e.preventDefault(); closeEditor(true, true); }
            });
            win.addEventListener('resize', schedulePosition);
            win.addEventListener('scroll', schedulePosition, { passive: true });
            var vp = View.viewportEl();
            if (vp) vp.addEventListener('scroll', schedulePosition, { passive: true });
            doc.addEventListener('esm:changed', function () { schedulePosition(); });

            function busyHere() {
                return editorId != null || !!inline || !!drag || Object.keys(drafts).length > 0 || Object.keys(kbTimers).length > 0;
            }

            // Back on the window with nothing waiting: look for other people's changes.
            win.addEventListener('focus', function () {
                if (!editing || q.state() !== 'idle' || refreshing || up) return;
                if (busyHere()) return;
                var hasTemp = pois().some(function (p) { return +p.id <= 0; });
                if (hasTemp) return;
                refreshing = true;
                var startSite = win.EvConfig.siteMap, startCount = changeCounter;
                View.refresh().then(function () {
                    // Something changed or opened here meanwhile: keep ours, with its version, so that a save over
                    // their change is answered as a conflict.
                    if (changeCounter !== startCount || busyHere()) {
                        win.EvConfig.siteMap = startSite;
                        publish();
                        return;
                    }
                    snapshotSaved();
                    syncEditor();
                }, function () { /* offline: keep what we have */ })
                    .then(function () { refreshing = false; });
            });
        }

        // The viewport can appear after the first upload; bind its scroll then.
        doc.addEventListener('esm:mode', function () {
            var vp = View.viewportEl();
            if (vp && !vp.getAttribute('data-esm-edit-scroll')) {
                vp.setAttribute('data-esm-edit-scroll', '1');
                vp.addEventListener('scroll', schedulePosition, { passive: true });
            }
        });

        // =====================================================================================
        // Upload, replace, remove, empty state (spec 6.5, 6.9)
        // =====================================================================================

        var UP_ACCEPT = 'image/jpeg,image/png,image/webp';

        // Browser-bound halves of L.prepareWith: first bytes, decode (orientation applied), canvas encode.
        var uploadDeps = {
            head: function (file) {
                return file.slice(0, 32).arrayBuffer().then(function (buf) { return new Uint8Array(buf); });
            },
            cancelled: function () { return !!(up && up.cancelled); },
            decode: function (file) {
                function viaImage() {
                    return new Promise(function (resolve, reject) {
                        var url = win.URL.createObjectURL(file), img = new win.Image();
                        function release() { win.URL.revokeObjectURL(url); }
                        img.onload = function () { resolve({ source: img, width: img.naturalWidth, height: img.naturalHeight, release: release }); };
                        img.onerror = function () { release(); reject(new Error('decode')); };
                        img.src = url;
                    });
                }
                if (typeof win.createImageBitmap !== 'function') return viaImage();
                return win.createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bm) {
                    return { source: bm, width: bm.width, height: bm.height, release: function () { if (bm.close) bm.close(); } };
                }, function () { return viaImage(); });      // an older browser rejects the option; an <img> applies EXIF itself
            },
            encode: function (src, w, h, mime, quality, fill) {
                return new Promise(function (resolve) {
                    var c = doc.createElement('canvas');
                    c.width = w; c.height = h;
                    var ctx = c.getContext('2d');
                    if (!ctx) { resolve(null); return; }
                    if (fill) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, w, h); }     // JPEG has no transparency: flatten onto white
                    ctx.imageSmoothingQuality = 'high';
                    ctx.drawImage(src.source, 0, 0, w, h);
                    c.toBlob(function (b) { c.width = c.height = 0; resolve(b); }, mime, quality);
                });
            }
        };

        function prepareUpload(file) { return L.prepareWith(file, uploadDeps, Core); }

        function markerCount() { return pois().filter(function (p) { return +p.id > 0; }).length; }

        // The progress / problem line, in the bar (editing) or the empty card.
        function uploadStatus(host) {
            if (!up) return;
            if (up.phase === 'asking') { host.textContent = 'Replacing the picture…'; return; }
            host.textContent = (up.phase === 'preparing' ? 'Preparing the picture…' : (up.kind === 'remove' ? 'Removing…' : 'Uploading…')) + ' ';
            var c = button('esm-bar-retry esm-up-cancel', 'Cancel');
            c.addEventListener('click', function () { if (!up) return; up.cancelled = true; if (up.ctrl) up.ctrl.abort(); });   // nothing is sent after this
            host.appendChild(c);
        }

        function setUp(next) {
            up = next;
            var root = $('esm-root');
            if (root) {
                root.classList.toggle('esm-uploading', !!up);
                if (up) root.setAttribute('aria-busy', 'true'); else root.removeAttribute('aria-busy');
            }
            Array.prototype.forEach.call(doc.querySelectorAll('#esm-editbar button, #esm-empty button'), function (b) {
                if (b.classList.contains('esm-up-cancel')) return;
                b.disabled = !!up;
            });
            updateUnload();
            renderBar();
            renderEmpty();
            if (!up && (!doc.activeElement || doc.activeElement === doc.body)) restoreFocus(null);   // a disabled button drops focus
        }

        // Say how it went: in the bar while editing, else in the empty card.
        function report(text, kind, retry) {
            var retryFn = retry && lastTry ? function () { runAgain(); } : null;
            if (editing) {
                upMsg = null;
                setBar(text, kind, retryFn ? { label: 'Try again', fn: retryFn } : null);
            } else {
                upMsg = { text: text, kind: kind, retry: !!retryFn };
                renderEmpty();
            }
        }

        function runAgain() {
            var t = lastTry;
            if (!t || up) return;
            if (t.kind === 'remove') doRemove(); else sendPicture(t.file, t.markers, t.replace, t.notice, t.seen);
        }

        // After a failure the server may or may not have finished: look, quietly, so the page shows the truth.
        function resync() {
            return View.refresh().then(function () { snapshotSaved(); }, function () { /* offline: keep what we have */ });
        }

        function newFileInput() {
            var inp = $('esm-file-input');
            if (!inp) {
                inp = doc.createElement('input');
                inp.type = 'file'; inp.id = 'esm-file-input'; inp.className = 'esm-file-input';
                inp.accept = UP_ACCEPT; inp.tabIndex = -1;
                inp.setAttribute('aria-hidden', 'true');
                var root = $('esm-root');
                (root || doc.body).appendChild(inp);
            }
            return inp;
        }

        // Open the file picker; cb(file) when one is chosen. The value is reset so picking the same file twice works.
        function pickFile(cb) {
            var inp = newFileInput();
            inp.value = '';
            inp.onchange = function () {
                var f = inp.files && inp.files[0];
                inp.value = '';
                if (f) cb(f);
            };
            inp.click();
        }

        // --- Empty state ---
        function renderEmpty() {
            syncEditButton();
            var map = cfg().map;
            var host = $('esm-empty');
            if (map) { if (host) { host.hidden = true; host.textContent = ''; } return; }
            if (!host) {
                var anchor = $('esm-editbar');
                host = el('div', 'esm-empty');
                host.id = 'esm-empty';
                if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(host, anchor.nextSibling);
                else if ($('esm-root')) $('esm-root').appendChild(host);
                else return;
            }
            if (cfg().canEdit === false) { host.hidden = true; return; }
            var focusId = host.contains(doc.activeElement) ? doc.activeElement.id : '';
            var hadFocus = focusId === 'esm-upload-btn';
            host.hidden = false;
            host.textContent = '';
            host.appendChild(el('p', 'esm-empty-h', 'Add a site map'));
            host.appendChild(el('p', 'esm-empty-p', 'Upload a picture of the site, then mark the places people need to find. Marked places can be picked as locations on the schedule.'));
            var b = button('esm-btn esm-btn-primary esm-upload-btn', 'Upload image');
            b.id = 'esm-upload-btn';
            b.disabled = !!up;
            b.addEventListener('click', function () { pickFile(function (f) { startUpload(f, false, b); }); });
            host.appendChild(b);
            var pb = button('esm-btn esm-past-btn', "Use a past event's map");
            pb.id = 'esm-past-btn';
            pb.setAttribute('aria-expanded', past ? 'true' : 'false');
            pb.setAttribute('aria-controls', 'esm-past-list');
            pb.disabled = !!up || (past && past.phase === 'copying');
            pb.addEventListener('click', function () { togglePast(pb); });
            host.appendChild(doc.createTextNode(' '));
            host.appendChild(pb);
            if (past) host.appendChild(renderPast(pb));
            host.appendChild(el('p', 'esm-empty-hint', 'A wide picture with north at the top, and lettering large enough to read on a phone, works best. You can also paste a copied image (Ctrl/Cmd+V).'));
            var st = el('p', 'esm-empty-status');
            st.setAttribute('role', 'status');
            if (up) uploadStatus(st);
            else if (upMsg) {
                st.textContent = upMsg.text + ' ';
                st.setAttribute('data-kind', upMsg.kind);
                if (upMsg.retry) {
                    var r = button('esm-bar-retry', 'Try again');
                    r.addEventListener('click', function () { runAgain(); });
                    st.appendChild(r);
                }
            }
            host.appendChild(st);
            if (hadFocus) b.focus({ preventScroll: true });
            else if (focusId === 'esm-past-btn') pb.focus({ preventScroll: true });
        }

        // --- Start from a past event's map ---
        var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        // 'YYYY-MM-DD' (what the server sends) as 'Sat Oct 4, 2025'; anything else is left out rather than shown raw.
        function pastDate(ymd) {
            var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(ymd || ''));
            if (!m) return '';
            var d = new Date(+m[1], +m[2] - 1, +m[3]);
            if (isNaN(d.getTime()) || d.getMonth() !== +m[2] - 1) return '';
            return DAYS[d.getDay()] + ' ' + MONTHS[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();
        }

        function closePast(returnFocus) {
            past = null;
            renderEmpty();
            if (returnFocus) { var t = $('esm-past-btn'); if (t) t.focus({ preventScroll: true }); }
        }

        function togglePast(trigger) {
            if (past) { closePast(true); return; }
            if (up) return;
            past = { phase: 'loading', sources: [], msg: '' };
            renderEmpty();
            var mine = past;
            post('sitemap_copy_sources').then(function (r) {
                if (past !== mine) return;
                if (+r.status === 0 && Array.isArray(r.sources)) { mine.sources = r.sources; mine.phase = 'list'; }
                else { mine.phase = 'error'; mine.msg = pastFailure(r); }
                renderEmpty();
                focusPastList();
            }, function (e) {
                if (past !== mine) return;
                mine.phase = 'error'; mine.msg = pastFailure(e);
                renderEmpty();
                focusPastList();
            });
        }

        function pastFailure(r) {
            if (r && +r.status === 5) return 'You have been signed out. Sign in again in another tab, then try again.';
            if (r && +r.status === -1) return "Couldn't reach the server. Check your connection and try again.";
            return r && r.error ? String(r.error) : "Couldn't load past events.";
        }

        function focusPastList() {
            var first = doc.querySelector('#esm-past-list .esm-past-item');
            if (first) first.focus({ preventScroll: true });
        }

        function renderPast(trigger) {
            var box = el('div', 'esm-past');
            box.id = 'esm-past-list';
            box.setAttribute('role', 'group');
            box.setAttribute('aria-label', "Past events with a site map");
            box.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); if (past && past.phase !== 'copying') closePast(true); return; }
                if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
                var items = Array.prototype.slice.call(box.querySelectorAll('.esm-past-item'));
                var at = items.indexOf(doc.activeElement);
                if (at < 0 || !items.length) return;
                e.preventDefault();
                items[(at + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
            });
            var st = el('p', 'esm-empty-status');
            st.setAttribute('role', 'status');
            box.appendChild(st);
            if (past.phase === 'loading') { st.textContent = 'Loading past events…'; return box; }
            if (past.phase === 'copying') {
                st.textContent = 'Copying the map…';
            } else if (past.msg) {
                st.textContent = past.msg;
                st.setAttribute('data-kind', 'error');
            } else if (!past.sources.length) {
                st.textContent = 'No past events with a site map yet.';
            }
            past.sources.forEach(function (s) {
                var row = el('div', 'esm-past-row');
                var date = pastDate(s.startDate);
                var b = button('esm-btn esm-past-item', String(s.name || 'Event') + (s.park ? ' · ' + s.park : '') + (date ? ' · ' + date : ''));
                b.disabled = past.phase === 'copying';
                b.addEventListener('click', function () { copyFrom(s); });
                row.appendChild(b);
                box.appendChild(row);
            });
            return box;
        }

        function copyFrom(src) {
            if (!past || past.phase !== 'list' || up) return;
            var mine = past;
            mine.phase = 'copying';
            renderEmpty();
            post('sitemap_copy_from', toForm({ SourceDetailId: String(src.detailId) })).then(function (r) {
                if (+r.status === 0 && r.siteMap && r.siteMap.map) {
                    if (past === mine) past = null;
                    return uploadDone(r.siteMap, false, false);        // the same path as an upload: Edit button, announce, then enter()
                }
                if (past !== mine) return null;
                mine.phase = 'list';
                mine.msg = pastFailure(r);
                renderEmpty();
                focusPastList();
                return null;
            }, function (e) {
                // The server may have finished anyway: look before saying it failed.
                return resync().then(function () {
                    if (cfg().map) { if (past === mine) past = null; return landedAfterAll(false); }
                    if (past !== mine) return null;
                    mine.phase = 'list';
                    mine.msg = pastFailure(e);
                    renderEmpty();
                    focusPastList();
                    return null;
                });
            });
        }

        // --- Starting an upload or a replace ---
        // Get the editor quiet first: no marker edit may still be waiting when the picture (and maybe the markers) changes.
        function quiet() {
            if (!editing) return Promise.resolve(true);
            if (clickOpen) { win.clearTimeout(clickOpen); clickOpen = 0; }
            closeInline(true);
            closeEditor(false);
            closeNextPicker(false);
            flushAllMoves();
            Object.keys(drafts).forEach(function (k) { removeDraft(+k); });
            return waitIdle();
        }

        function startUpload(file, isReplace, trigger) {
            if (up) return;
            upMsg = null;
            if (editing) setBar('', 'info');
            var seen = null;
            setUp({ phase: 'preparing', ctrl: null, cancelled: false, kind: 'upload' });
            quiet().then(function (ok) {
                if (!ok) throw { message: "Your marker changes haven't saved yet. Retry them, then replace the picture." };
                if (up && up.cancelled) throw { cancelled: true, message: '' };
                return prepareUpload(file);
            }).then(function (prep) {
                if (up && up.cancelled) throw { cancelled: true, message: '' };
                var n = markerCount();
                seen = seenNow();
                var plan = isReplace ? L.replacePlan(n, cfg().map, prep.width, prep.height, Core) : { ask: false, notice: false };
                if (!plan.ask) return { markers: 'keep', notice: plan.notice, prep: prep };
                up.phase = 'asking'; setUp(up);
                return askReplace(n, trigger).then(function (choice) {
                    if (!choice) throw { message: '', quiet: true };
                    return { markers: choice, notice: choice === 'keep', prep: prep };
                });
            }).then(function (go) {
                if (up && up.cancelled) throw { cancelled: true, message: '' };
                return sendPicture(go.prep.blob, go.markers, isReplace, go.notice, seen);
            }).then(null, function (e) {
                setUp(null);
                if (e && e.quiet) { restoreFocus(trigger); return; }
                if (e && e.cancelled) { lastTry = null; report('Upload cancelled.', 'info', false); return; }
                report(e && e.message ? e.message : L.MSG_TYPE, 'error', false);
            });
        }

        function restoreFocus(node) {
            var t = node && node.isConnected ? node : ($('esm-upload-btn') || $('esm-replace-btn'));
            if (t) t.focus({ preventScroll: true });
        }

        // What is on screen when the person chooses: the server saves nothing if the map has moved on from it.
        function seenNow() {
            var map = cfg().map;
            return {
                version: map && map.version != null ? String(map.version) : '',
                markers: pois().map(function (p) { return +p.id; }).filter(function (id) { return id > 0; })
            };
        }

        // Send the prepared picture. Always ends with setUp(null), whatever happens. seen: seenNow() from when it
        // was chosen; a retry sends the same one.
        function sendPicture(blob, markers, isReplace, notice, seen) {
            var ctrl = typeof win.AbortController === 'function' ? new win.AbortController() : null;
            lastTry = { kind: 'upload', file: blob, markers: markers, replace: isReplace, notice: !!notice, seen: seen };
            var before = cfg().map ? cfg().map.version : null;
            var state = { phase: 'uploading', ctrl: ctrl, cancelled: false, kind: 'upload' };
            if (up) { up.phase = 'uploading'; up.ctrl = ctrl; state = up; setUp(up); }
            else setUp(state);
            var fd = new win.FormData();
            fd.append('Image', blob, 'site-map.' + (blob.type === 'image/png' ? 'png' : 'jpg'));
            fd.append('Markers', markers);
            fd.append('Seen', seen.version);
            if (markers === 'clear') fd.append('SeenMarkers', JSON.stringify(seen.markers));
            return post('sitemap_image', fd, ctrl ? { signal: ctrl.signal } : null).then(function (r) {
                if (+r.status === 0 && r.conflict && r.siteMap) {
                    setUp(null);
                    lastTry = null;
                    return uploadStale(r.siteMap, seen.unsure);
                }
                if (+r.status === 0 && r.siteMap && r.siteMap.map) {
                    setUp(null);
                    lastTry = null;
                    return uploadDone(r.siteMap, isReplace, !!notice);
                }
                setUp(null);
                var f = L.uploadFailure(r);
                report(f.text, 'error', f.retry);
                return null;
            }, function (e) {
                var cancelled = state.cancelled;
                seen.unsure = true;                                  // a retry may find this attempt's own picture there
                setUp(null);
                // The server may have finished anyway: look before saying it failed.
                return resync().then(function () {
                    if (L.uploadLanded(before, cfg().map)) { lastTry = null; return landedAfterAll(isReplace); }
                    if (cancelled) { lastTry = null; report('Upload cancelled.', 'info', false); }
                    else { var f = L.uploadFailure(e); report(f.text, 'error', f.retry); }
                });
            });
        }

        // Nothing was saved: the map changed after the picture was chosen. Show it as it is now, and say so there.
        // unsure: an earlier attempt lost its reply, so the change may be that attempt's own picture.
        function uploadStale(sm, unsure) {
            applyReply(sm);
            if (!sm.map) {
                return exit().then(function () {
                    report('The site map was removed in the meantime, so your picture was not saved. Upload it again if the event still needs a map.', 'error', false);
                });
            }
            var text = unsure ? "The site map has changed. This is the map as it is now. If it isn't your picture, replace it again."
                : 'The site map changed in the meantime, so your picture was not saved. This is the map as it is now.';
            if (editing) { setBar(text, 'error'); return Promise.resolve(); }
            return enter().then(function () { setBar(text, 'error'); });
        }

        function landedAfterAll(isReplace) {
            var msg = 'The upload went through after all.';
            if (editing || isReplace) { setBar(msg, 'ok'); return Promise.resolve(); }
            return enter().then(function () { setBar(msg, 'ok'); });
        }

        // The server's reply replaces the map and the markers, then everyone is told.
        function applyReply(sm) {
            win.EvConfig.siteMap.map = sm.map;
            setPois(Array.isArray(sm.pois) ? sm.pois : []);
            snapshotSaved();
            doc.dispatchEvent(new win.CustomEvent('esm:changed', { detail: { pois: pois() } }));
            syncEditButton();
        }

        function uploadDone(sm, isReplace, notice) {
            applyReply(sm);
            renderEmpty();
            View.announce(isReplace ? 'Picture replaced' : 'Site map added');
            if (isReplace) {
                setBar(notice ? 'Markers kept. Check they still line up.' : 'Picture replaced.', notice ? 'info' : 'ok');
                return Promise.resolve();
            }
            return enter();                                          // refreshes the page's data, then switches to Edit mode
        }

        // --- The three-way replace dialog (knConfirm has one confirm action only) ---
        // Resolves 'keep' | 'clear' | null (Cancel, Esc, or a click outside).
        function askReplace(n, trigger) {
            return new Promise(function (resolve) {
                var prevFocus = trigger && trigger.isConnected ? trigger : doc.activeElement;
                var ov = el('div', 'esm-dlg-overlay');
                ov.id = 'esm-replace-overlay';
                var dlg = el('div', 'esm-dlg');
                dlg.id = 'esm-replace-dialog';
                dlg.setAttribute('role', 'dialog');
                dlg.setAttribute('aria-modal', 'true');
                dlg.tabIndex = -1;
                dlg.setAttribute('aria-labelledby', 'esm-replace-title');
                dlg.setAttribute('aria-describedby', 'esm-replace-text');
                var t = el('p', 'esm-dlg-title', 'Replace the picture');
                t.id = 'esm-replace-title';
                var tx = el('p', 'esm-dlg-text', L.replaceMessage(n));
                tx.id = 'esm-replace-text';
                var det = el('p', 'esm-dlg-text esm-dlg-detail', L.replaceDetail(n));
                var row = el('div', 'esm-dlg-actions');
                var keep = button('esm-dlg-btn esm-dlg-primary', 'Keep markers');
                var clear = button('esm-dlg-btn esm-dlg-danger', 'Remove all markers');
                var cancel = button('esm-dlg-btn', 'Cancel');
                row.appendChild(keep); row.appendChild(clear); row.appendChild(cancel);
                dlg.appendChild(t); dlg.appendChild(tx); dlg.appendChild(det); dlg.appendChild(row);
                ov.appendChild(dlg);
                var ctls = [keep, clear, cancel];        // visual order, for Tab
                var finished = false;
                function finish(v) {
                    if (finished) return;
                    finished = true;
                    ov.removeEventListener('keydown', onKey, true);
                    if (ov.parentNode) ov.parentNode.removeChild(ov);
                    if (prevFocus && prevFocus.isConnected && prevFocus.focus) prevFocus.focus({ preventScroll: true });
                    resolve(v);
                }
                function onKey(e) {
                    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); finish(null); return; }
                    if (e.key !== 'Tab') return;
                    e.preventDefault();
                    var i = L.trapIndex(ctls.indexOf(doc.activeElement), ctls.length, e.shiftKey);
                    if (i >= 0) ctls[i].focus();
                }
                ov.addEventListener('keydown', onKey, true);
                ov.addEventListener('mousedown', function (e) { if (e.target === ov) finish(null); });
                dlg.addEventListener('mousedown', function (e) {       // a click on the text must not strand focus outside the trap
                    if (ctls.indexOf(e.target) < 0) { e.preventDefault(); dlg.focus(); }
                });
                keep.addEventListener('click', function () { finish('keep'); });
                clear.addEventListener('click', function () { finish('clear'); });
                cancel.addEventListener('click', function () { finish(null); });
                doc.body.appendChild(ov);
                cancel.focus();                       // the safest default: Enter does nothing destructive
            });
        }

        // --- Replace and Remove in the bar ---
        function buildFileControls(host) {
            var rep = button('esm-btn', 'Replace image');
            rep.id = 'esm-replace-btn';
            rep.setAttribute('data-tip', 'Swap the picture; you choose what happens to the markers');
            var rem = button('esm-btn esm-btn-danger', 'Remove map');
            rem.id = 'esm-remove-btn';
            rem.setAttribute('data-tip', 'Delete the picture and its markers');
            host.appendChild(rep);
            host.appendChild(rem);
            rep.addEventListener('click', function () { pickFile(function (f) { startUpload(f, true, rep); }); });
            rem.addEventListener('click', function () {
                if (up) return;
                var n = markerCount();
                confirmDialog(L.removeMessage(n), function () { upMsg = null; lastTry = { kind: 'remove' }; doRemove(); }, 'Remove site map',
                    function () { rem.focus({ preventScroll: true }); }, 'Remove map');
            });
        }

        function doRemove() {
            if (up) return;
            if (editing) setBar('', 'info');
            var ctrl = typeof win.AbortController === 'function' ? new win.AbortController() : null;
            var state = { phase: 'uploading', ctrl: ctrl, cancelled: false, kind: 'remove' };
            var sent = false;
            setUp(state);
            function removed() {
                lastTry = null;
                snapshotSaved();
                setUp(null);
                renderEmpty();
                var left = exit();
                syncEditButton();
                return left.then(function (ok) {
                    if (ok === false) return;
                    View.announce('Site map removed');
                    var b = $('esm-upload-btn');
                    if (b) b.focus({ preventScroll: true });
                });
            }
            quiet().then(function (ok) {
                if (!ok) throw { status: 1, error: "Your marker changes haven't saved yet. Retry them, then remove the map." };
                if (state.cancelled) throw { status: -1, error: 'network' };
                sent = true;
                return post('sitemap_remove', null, ctrl ? { signal: ctrl.signal } : null);
            }).then(function (r) {
                if (+r.status !== 0) throw r;
                return View.refresh().then(null, function () {          // the removal is done; draw it even if the page copy is unreachable
                    win.EvConfig.siteMap.map = null;
                    setPois([]);
                    doc.dispatchEvent(new win.CustomEvent('esm:changed', { detail: { pois: [] } }));
                });
            }).then(removed, function (e) {
                var cancelled = state.cancelled;
                function say() {
                    if (cancelled) { lastTry = null; report('Remove cancelled.', 'info', false); }
                    else { var f = L.uploadFailure(e); report(f.text, 'error', f.retry); }
                }
                setUp(null);
                if (!sent) { say(); return null; }                   // nothing changed there; a re-read would drop unsaved markers here
                // The server may have finished anyway: look before saying it failed.
                return resync().then(function () {
                    if (!cfg().map) return removed();
                    say();
                    return null;
                });
            });
        }

        doc.addEventListener('esm:changed', function () { renderEmpty(); });      // renderEmpty also syncs the Edit button
        renderEmpty();

        // Paste a picture from the clipboard (screenshot, copied image) while the empty "Add a site map" panel is showing.
        doc.addEventListener('paste', function (e) {
            var host = $('esm-empty');
            if (!host || host.hidden || up || cfg().map || cfg().canEdit === false) return;
            if (!host.offsetParent) return;                                   // Map tab not showing
            var t = e.target;
            if (t && t.closest && t.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]')) return;
            var items = (e.clipboardData && e.clipboardData.items) || [];
            for (var i = 0; i < items.length; i++) {
                if (items[i].kind === 'file' && /^image\/(png|jpeg|webp)$/.test(items[i].type)) {
                    var f = items[i].getAsFile();
                    if (!f) continue;
                    e.preventDefault();
                    startUpload(f, false, $('esm-upload-btn'));
                    return;
                }
            }
        });

        bindOnce();

        win.EvSiteMapEdit = {
            prepareUpload: prepareUpload,
            enter: enter,
            exit: exit,
            post: post,
            queueState: queueState,
            setBar: setBar
        };
    }
})(typeof window !== 'undefined' ? window : this);
