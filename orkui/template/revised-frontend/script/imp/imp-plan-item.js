/*
 * The Planner item page (ImpPlan_item.tpl): the item card edited in place and
 * the post-now kit (spec §5.7 PL-M2, PL-M6–PL-M8, PL-M10, PL-M11, §7.4 item 7;
 * planner-design §8.3).
 *
 * Two parts in one file:
 *
 * 1. ImpPlanItemCore (pure; module.exports under node, for
 *    tests/js/imp-plan-item.test.js):
 *      kitRows(item, channels) -> [{channelId, name, platform, defaultSize, caption, openUrl, state}]
 *          one row per channel of the item (one row in all when it has none).
 *          A channel's own caption wins over the shared one when it is not
 *          blank. `item` is either {caption, overrides: {id: text}, channels:
 *          [{id, state}]} or an Item as ImpPlanItem::get shapes it; names and
 *          links come from the item's channel rows, else from `channels`.
 *      kitImage(assets, defaultSize) -> the usable image of that size, else the first usable image, else null
 *      usableImages(assets) -> count of images neither blocked nor gone
 *      canPostNow(item) -> a social item with a usable image or "Image ready elsewhere", any status
 *      kitFirst(item, openKit) -> a social item that is Ready or Scheduled, or &kit=1
 *      replaceUrl(studioUrl, assetId, sizeKey) -> the studio link with &size={the asset's size}&replace={id}
 *          ('' without a link; without a size key the link's own &size= stays)
 *      fileUrl(uir, assetId, 'thumb'|'full', dl) -> 'ImpPlan/file/{id}.{variant}[&dl=1]'
 *      fileName(title, sizeKey, mime) -> 'spring-war-ig_portrait.jpg'
 *      shareState(row, nav) -> 'preparing' | 'share' | 'download'
 *      kitShare(row, nav) -> nav.share({files: [row.file]}), called at once (no await, no fetch)
 *      dirty(saved, current) -> bool (deep compare; object key order ignored)
 *      counterText(text, platformKey) -> 'Instagram 143 / 2,200 · first 125 show'
 *      counterPlatforms(channelIds, channels) -> the distinct platforms, in the order given
 *
 *    Second wave (Task 85; planner-design §8.3, spec PL-S2, -S3, -S10, -S11, -S14):
 *      captionPlan(shared, chosenIds, overrides, channels) -> {shared: [platforms on the shared caption],
 *          own: [{channelId, name, platform, text}]}: a chosen channel with its own (non-blank) words counts on its own
 *      channelCaptions(chosenIds, overrides, shared) -> {channelId: text} for itemsave's ChannelCaptions
 *          ('' = shared; a box holding the shared caption's own words also sends '', so it never freezes a copy)
 *      voiceStrip(brand) -> {words, notes, dos, donts, any} from brand.voice (empty lists without a brand)
 *      tagOffer(brand, text) -> {tags, line}: the brand's required hashtags the text lacks (offered, never forced)
 *      appendLine(text, line) -> the text with the line on a line of its own
 *      elsewhereMissing({file, noMinors, consent}) -> [{key, text}] still needed before an image made elsewhere attaches
 *      elsewhereFields(itemId, {sizeKey, altText, noMinors, consent}) -> the attach form fields (origin 'upload')
 *      ruleText(rule) -> 'Every 2nd Saturday' (ImpPlanSeries rule keys: Rule, Weekday ISO 1-7, IntervalWeeks,
 *          WeekOfMonth 1-5 (5 = last), MonthDay, Until)
 *      repeatDefaults(date) -> {Weekday, WeekOfMonth} of an item date
 *      repeatPreview(rule, startDate, n) -> the next n dates after the item, 'Sat, Dec 19'
 *      repeatRule(form) -> the seriescreate rule from the builder's values
 *      historyText(entry, people) -> 'Moved it from Draft to Ready' for an itemhistory entry
 *      historyWhen(utc, tz) -> 'Wed, Dec 2 · 6:05 PM' in the zone given (the viewer's when absent)
 *
 * 2. The page (browser only, when ImpConfig.planner.page === 'item'): the
 *    card's fields (Flatpickr altInput dates, the Any time toggle, the zone
 *    note), caption counters and warnings (ImpPlanCore), the Insert menu,
 *    Brand's caption helper when ImpBrandUi is loaded, channel chips, the
 *    assignee picker (a .kn-ac-results list over the scope's people), the
 *    status control, Save (also Ctrl/Cmd+S) with the conflict bar, Edit
 *    anyway, Remove image, Copy download link, the Press Kit picker, Delete
 *    behind an in-page confirm row, and the post-now kit. Second wave: the
 *    Customize for {channel} captions with their own counters, the "How we
 *    sound" strip and required-hashtag offers (window.ImpBrand through
 *    ImpBrandCore; nothing when there is no brand), Attach an image made
 *    elsewhere (ImpPlanAjax/attach, origin 'upload', downsized to 5 MB in the
 *    browser first), Repeat… (ImpPlanAjax/seriescreate, seriesstop), the
 *    History list (ImpPlanAjax/itemhistory, loaded when opened) and, for an
 *    ask to share, Add to our plan / Dismiss (askadopt / askdismiss).
 *
 *    Share image works from the first tap on an iPhone (Global Constraints,
 *    "Sharing a file on a phone"): when the kit renders, each row's image is
 *    prefetched as a File and kept on the row. While that is pending the
 *    button reads "Preparing…" and is disabled. The click calls
 *    navigator.share({files}) synchronously; a failed prefetch or a browser
 *    that can't share files turns the button into Download (&dl=1).
 *
 *    window.ImpPlanDirty() -> '' or 'plan item'; the same probe is registered
 *    with ImpShell.registerDirty('plan item', fn). No native dialogs.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./imp-plan-core.js'), require('./imp-brand-core.js'), null);
    } else {
        root.ImpPlanItemCore = factory(root.ImpPlanCore, null, root);
    }
})(this, function (PlanCore, nodeBrandCore, root) {
    'use strict';

    // ImpBrandCore is loaded by the header only when the scope has a brand:
    // read it at call time, and answer with empty lists when it is absent.
    function brandCore() { return nodeBrandCore || (root && root.ImpBrandCore) || null; }

    var hasOwn = Object.prototype.hasOwnProperty;
    var EXT = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif', 'application/pdf': 'pdf' };

    function str(v) { return v == null ? '' : String(v); }
    function num(v) { var n = Number(v); return isFinite(n) ? n : 0; }
    function truthy(v) { return v === true || v === 1 || v === '1'; }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }

    function channelIndex(channels) {
        var out = {};
        (channels || []).forEach(function (c) {
            if (!c) return;
            var id = num(c.ChannelId != null ? c.ChannelId : c.id);
            if (id > 0) out[id] = c;
        });
        return out;
    }

    /** One row per channel of the item, in the item's order; one row when it has none. */
    function kitRows(item, channels) {
        var it = item || {};
        var byId = channelIndex(channels);
        var shaped = hasOwn.call(it, 'Caption') || hasOwn.call(it, 'Channels');
        var caption = str(shaped ? it.Caption : it.caption);
        var list = shaped ? (it.Channels || []) : (it.channels || []);
        var overrides = shaped ? null : (it.overrides || {});
        if (!list.length) {
            return [{
                channelId: 0, name: '', platform: '', defaultSize: '', caption: caption, openUrl: '',
                state: str(shaped ? it.Status : it.status) === 'posted' ? 'posted' : 'pending'
            }];
        }
        return list.map(function (c) {
            var id = num(shaped ? c.ChannelId : c.id);
            var known = byId[id] || {};
            var own = shaped ? str(c.CaptionOverride) : str(overrides[id]);
            var pick = function (key) { return str(c[key] != null && c[key] !== '' ? c[key] : known[key]); };
            return {
                channelId: id,
                name: pick('Name'),
                platform: pick('Platform'),
                defaultSize: pick('DefaultSize'),
                caption: own.trim() !== '' ? own : caption,
                openUrl: shaped ? str(c.OpenUrl != null ? c.OpenUrl : known.OpenUrl) : str(known.OpenUrl),
                state: str(shaped ? c.State : c.state) || 'pending',
                connection: str(c.Connection),
                lastSend: isObj(c.LastSend) ? c.LastSend : null
            };
        });
    }

    var CONNECTED_TO = { discord: 'Discord', webhook: 'Zapier or Make' };

    /** The row's Send button: '' when its channel is not connected or no longer waits. */
    function sendLabel(row) {
        var to = row && row.state === 'pending' && hasOwn.call(CONNECTED_TO, str(row.connection)) ? CONNECTED_TO[row.connection] : '';
        return to ? 'Send to ' + to : '';
    }

    /** What a pending row says about its last send: '' when nothing went out. */
    function sendNote(row) {
        var s = row && row.state === 'pending' ? row.lastSend : null;
        if (!s) return '';
        if (s.State === 'sending') return 'Being sent now.';
        if (s.State === 'unknown') return 'The last try may have gone out. Look at ' + row.name + ' before you send it again.';
        if (s.State !== 'sent') return '';
        return 'Sent' + (s.By ? ' by ' + s.By : '') + '. Check that it went out, then tap Mark posted.';
    }

    function usable(a) { return !!a && a.Kind === 'image' && !truthy(a.Blocked) && !truthy(a.Gone); }

    function usableImages(assets) { return (assets || []).filter(usable).length; }

    /** The image a channel's row offers: its default size, else the first usable image. */
    function kitImage(assets, defaultSize) {
        var list = (assets || []).filter(usable);
        if (!list.length) return null;
        var size = str(defaultSize);
        if (size) {
            for (var i = 0; i < list.length; i++) if (str(list[i].SizeKey) === size) return list[i];
        }
        return list[0];
    }

    function canPostNow(item) {
        if (!isObj(item) || item.Type !== 'social') return false;
        return usableImages(item.Assets) > 0 || truthy(item.ImageElsewhere);
    }

    function kitFirst(item, openKit) {
        if (!isObj(item) || item.Type !== 'social') return false;
        return item.Status === 'ready' || item.Status === 'scheduled' || !!openKit;
    }

    /**
     * The studio link with the asset to replace, opened on that asset's size
     * (the item's link carries its first size); UIR ends in "?Route=", so it
     * joins with "&".
     */
    function replaceUrl(studioUrl, assetId, sizeKey) {
        var base = str(studioUrl);
        if (!base) return '';
        base = base.replace(/&replace=[^&]*/g, '');
        var id = Math.trunc(num(assetId));
        if (id <= 0) return base;
        var size = str(sizeKey);
        if (size) base = base.replace(/&size=[^&]*/g, '') + '&size=' + encodeURIComponent(size);
        return base + '&replace=' + id;
    }

    function fileUrl(uir, assetId, variant, dl) {
        var id = Math.trunc(num(assetId));
        if (id <= 0) return '';
        return str(uir) + 'ImpPlan/file/' + id + '.' + (variant === 'thumb' ? 'thumb' : 'full') + (dl ? '&dl=1' : '');
    }

    function fileName(title, sizeKey, mime) {
        var slug = str(title).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 48).replace(/-+$/, '');
        var size = str(sizeKey).replace(/[^a-z0-9_]/gi, '');
        var base = [slug, size].filter(Boolean).join('-') || 'post';
        return base + '.' + (EXT[str(mime).toLowerCase()] || 'jpg');
    }

    /** What the row's Share image button is: still fetching, a share, or a download. */
    function shareState(row, nav) {
        if (row && row.pending) return 'preparing';
        if (!row || row.failed || !row.file || !nav || typeof nav.share !== 'function' || typeof nav.canShare !== 'function') return 'download';
        try {
            return nav.canShare({ files: [row.file] }) ? 'share' : 'download';
        } catch (e) {
            return 'download';
        }
    }

    // The tap's user activation is spent by any await, fetch or render before
    // the call (WebKit): share the File the row already holds, at once.
    function kitShare(row, nav) {
        return nav.share({ files: [row.file] });
    }

    function canon(v) {
        if (Array.isArray(v)) return v.map(canon);
        if (isObj(v)) {
            var out = {};
            Object.keys(v).sort().forEach(function (k) { out[k] = canon(v[k]); });
            return out;
        }
        return v === undefined ? null : v;
    }

    function dirty(saved, current) {
        return JSON.stringify(canon(saved)) !== JSON.stringify(canon(current));
    }

    function thousands(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }

    function counterText(text, platformKey) {
        var p = PlanCore && PlanCore.PLATFORMS && hasOwn.call(PlanCore.PLATFORMS, platformKey) ? PlanCore.PLATFORMS[platformKey] : null;
        if (!p) return '';
        var c = PlanCore.captionCount(text, platformKey);
        var out = p.label + ': ' + thousands(c.count) + (c.limit > 0 ? ' of ' + thousands(c.limit) : '')
            + (c.limit <= 0 && c.count === 1 ? ' character' : ' characters');
        if (c.foldAt > 0) out += ' (people see the first ' + c.foldAt + ', then “more”)';
        return out;
    }

    function counterPlatforms(channelIds, channels) {
        var byId = channelIndex(channels), out = [];
        (channelIds || []).forEach(function (id) {
            var c = byId[num(id)];
            var p = c ? str(c.Platform) : '';
            if (p && out.indexOf(p) < 0) out.push(p);
        });
        return out;
    }

    // -----------------------------------------------------------------------
    // Second wave: per-channel captions, brand words, an image made elsewhere
    // -----------------------------------------------------------------------

    function captionPlan(shared, chosenIds, overrides, channels) {
        var byId = channelIndex(channels), ov = isObj(overrides) ? overrides : {};
        var out = { shared: [], own: [] };
        (chosenIds || []).forEach(function (raw) {
            var id = num(raw), c = byId[id];
            if (!c) return;
            var p = str(c.Platform), text = str(ov[id]);
            if (text.trim() !== '') {
                out.own.push({ channelId: id, name: str(c.Name), platform: p, text: text });
            } else if (p && out.shared.indexOf(p) < 0) {
                out.shared.push(p);
            }
        });
        return out;
    }

    function sameWords(a, b) { return str(a).replace(/\r\n?/g, '\n').trim() === str(b).replace(/\r\n?/g, '\n').trim(); }

    function channelCaptions(chosenIds, overrides, shared) {
        var ov = isObj(overrides) ? overrides : {}, out = {};
        (chosenIds || []).forEach(function (raw) {
            var id = num(raw);
            if (id <= 0) return;
            var text = str(ov[id]);
            out[id] = text.trim() === '' || sameWords(text, shared) ? '' : text;
        });
        return out;
    }

    function listOf(v) { return Array.isArray(v) ? v : []; }
    function texts(rows, pick) {
        return listOf(rows).filter(function (r) { return r && (!pick || pick(r)); })
            .map(function (r) { return str(typeof r === 'object' ? r.text : r).trim(); })
            .filter(function (t) { return t !== ''; });
    }

    function voiceStrip(brand) {
        var v = isObj(brand) && isObj(brand.voice) ? brand.voice : {};
        var out = {
            words: texts(v.words),
            notes: texts(v.notes),
            dos: texts(v.rules, function (r) { return r.kind === 'do'; }),
            donts: texts(v.rules, function (r) { return r.kind === 'dont'; })
        };
        out.any = !!(out.words.length || out.notes.length || out.dos.length || out.donts.length);
        return out;
    }

    function tagOffer(brand, text) {
        var B = brandCore();
        if (!B || !isObj(brand)) return { tags: [], line: '' };
        var tags = B.missingRequired(brand, text);
        return { tags: tags, line: tags.map(function (t) { return '#' + t; }).join(' ') };
    }

    function appendLine(text, line) {
        var t = str(text), l = str(line);
        if (!l) return t;
        t = t.replace(/\s+$/, '');
        return t ? t + '\n' + l : l;
    }

    var SIZE_KEYS = ['ig_square', 'ig_portrait', 'story', 'landscape'];

    function elsewhereMissing(o) {
        var s = o || {}, out = [];
        if (!s.file) out.push({ key: 'file', text: 'Choose the image file.' });
        if (!s.noMinors) out.push({ key: 'noMinors', text: 'Tick “No one in this image is under 18”.' });
        if (!s.consent) out.push({ key: 'consent', text: 'Tick “Everyone recognizable agreed to be shown”.' });
        return out;
    }

    function elsewhereFields(itemId, o) {
        var s = o || {};
        var size = str(s.sizeKey);
        return {
            item_id: String(Math.trunc(num(itemId))),
            kind: 'image',
            origin: 'upload',
            size_key: SIZE_KEYS.indexOf(size) >= 0 ? size : '',
            alt_text: str(s.altText).trim(),
            photo_ids: '[]',
            attest_no_minors: s.noMinors === true ? '1' : '0',
            attest_consent: s.consent === true ? '1' : '0'
        };
    }

    // -----------------------------------------------------------------------
    // Second wave: Repeat… (the rule keys of ImpPlanSeries::occurrences)
    // -----------------------------------------------------------------------

    var WEEKDAYS = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    var NTH = ['', '1st', '2nd', '3rd', '4th', 'last'];

    function intIn(v, lo, hi) {
        var n = Number(v);
        return Number.isInteger(n) && n >= lo && n <= hi ? n : 0;
    }
    function ordinal(n) {
        var t = n % 100;
        if (t >= 11 && t <= 13) return n + 'th';
        return n + (['th', 'st', 'nd', 'rd'][n % 10] || 'th');
    }

    function ruleText(rule) {
        if (!isObj(rule)) return '';
        var kind = str(rule.Rule), out = '';
        var wd = intIn(rule.Weekday, 1, 7);
        if (kind === 'weekly') {
            if (wd) out = 'Every ' + WEEKDAYS[wd];
        } else if (kind === 'every_n_weeks') {
            var n = intIn(rule.IntervalWeeks, 1, 12);
            if (wd && n) out = n === 1 ? 'Every ' + WEEKDAYS[wd] : 'Every ' + n + ' weeks on ' + WEEKDAYS[wd];
        } else if (kind === 'monthly_weekday') {
            var w = intIn(rule.WeekOfMonth, 1, 5);
            if (wd && w) out = 'Every ' + NTH[w] + ' ' + WEEKDAYS[wd];
        } else if (kind === 'monthly_day') {
            var d = intIn(rule.MonthDay, 1, 31);
            if (d) out = 'Every month on the ' + ordinal(d);
        }
        if (out && str(rule.Until) !== '' && PlanCore) {
            var until = PlanCore.fmtWhen(str(rule.Until), '');
            if (until) out += ' until ' + until;
        }
        return out;
    }

    function repeatDefaults(date) {
        var d = PlanCore.parseDate(date);
        if (!d) return { Weekday: 0, WeekOfMonth: 0 };
        return { Weekday: PlanCore.weekdayOf(date) || 7, WeekOfMonth: Math.ceil(d.d / 7) };
    }

    function repeatPreview(rule, startDate, n) {
        if (!PlanCore || !isObj(rule) || !PlanCore.parseDate(startDate)) return [];
        var r = Object.assign({}, rule, { Start: str(startDate) });
        var to = PlanCore.addDays(startDate, 366);
        if (str(rule.Until) !== '' && str(rule.Until) < to) to = str(rule.Until);
        return PlanCore.occurrences(r, PlanCore.addDays(startDate, 1), to).slice(0, Math.max(0, n || 0)).map(function (d) {
            return PlanCore.fmtWhen(d, '');
        });
    }

    function repeatRule(form) {
        var f = form || {}, kind = str(f.rule);
        var out = { Rule: kind, Weekday: intIn(f.weekday, 1, 7) };
        if (kind === 'every_n_weeks') out.IntervalWeeks = intIn(f.interval, 1, 12);
        if (kind === 'monthly_weekday') out.WeekOfMonth = intIn(f.week, 1, 5);
        if (str(f.until) !== '') out.Until = str(f.until);
        return out;
    }

    // -----------------------------------------------------------------------
    // Second wave: History
    // -----------------------------------------------------------------------

    var FIELD_WORDS = {
        Type: 'the type', Title: 'the title', Caption: 'the caption', Notes: 'the notes', Details: 'the details',
        ImageElsewhere: '“Our image is somewhere else”', AssigneeId: 'who it’s assigned to', CampaignId: 'the campaign',
        EventDetailId: 'the event', FollowupDate: 'the follow-up date', Private: 'who can see it',
        AskShare: 'the ask to share', AskShareNote: 'the note for parks', TemplateKey: 'the template',
        SeriesId: 'the repeat', Tz: 'the time zone', Channels: 'the channels', Status: 'the status',
        Kit: 'the press kit links'
    };
    var SIZE_WORDS = { ig_square: 'Square', ig_portrait: 'Portrait', story: 'Story', landscape: 'Landscape' };

    function joinWords(list) {
        if (list.length <= 1) return list.join('');
        return list.slice(0, -1).join(', ') + ' and ' + list[list.length - 1];
    }
    function statusWord(key) {
        var s = PlanCore && PlanCore.STATUS && hasOwn.call(PlanCore.STATUS, str(key)) ? PlanCore.STATUS[str(key)] : null;
        return s ? s.label : str(key);
    }
    function whenWord(v) {
        var m = /^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}))?/.exec(str(v));
        return m && PlanCore ? PlanCore.fmtWhen(m[1], m[2] || '') || str(v) : str(v);
    }
    function personaOf(people, id) {
        var n = num(id);
        var list = listOf(people);
        for (var i = 0; i < list.length; i++) {
            if (list[i] && n > 0 && num(list[i].MundaneId) === n) return str(list[i].Persona);
        }
        return '';
    }

    function historyText(entry, people) {
        var e = entry || {}, d = isObj(e.Detail) ? e.Detail : {};
        switch (str(e.Action)) {
            case 'create': return d.duplicate_of ? 'Made this item as a copy' : 'Created this item';
            case 'update': {
                var fields = listOf(d.fields).map(function (f) { return hasOwn.call(FIELD_WORDS, f) ? FIELD_WORDS[f] : ''; }).filter(Boolean);
                return fields.length ? 'Changed ' + joinWords(fields) : 'Changed it';
            }
            case 'status':
                return 'Moved it from ' + statusWord(d.from) + ' to ' + statusWord(d.to) + (d.via === 'kit' ? ', from Post now' : '');
            case 'channel_posted': return 'Marked it posted on ' + str(d.channel);
            case 'channel_sent': return 'Sent it to ' + str(d.channel);
            case 'channel_send_failed': return 'Tried to send it to ' + str(d.channel) + (d.state === 'unknown' ? '; no clear answer came back' : '; it did not go out');
            case 'channel_skipped': return 'Skipped ' + str(d.channel);
            case 'channel_reset': return 'Opened ' + str(d.channel) + ' again';
            case 'assign': {
                if (num(d.to) === 0) {
                    var was = personaOf(people, d.from);
                    return was ? 'Unassigned ' + was : 'Unassigned it';
                }
                var who = personaOf(people, d.to);
                return who ? 'Assigned it to ' + who : 'Changed who it’s assigned to';
            }
            case 'move': return 'Moved it from ' + whenWord(d.from) + ' to ' + whenWord(d.to);
            case 'attach': {
                var kind = str(d.kind);
                if (kind === 'design') return 'Linked a design';
                if (kind === 'pdf') return d.replaced ? 'Replaced a PDF' : 'Attached a PDF';
                var size = hasOwn.call(SIZE_WORDS, str(d.size_key)) ? ' (' + SIZE_WORDS[str(d.size_key)] + ')' : '';
                return (d.replaced ? 'Replaced an image' : 'Attached an image') + size;
            }
            case 'asset_remove': return 'Removed an attachment';
            case 'takedown_reset': return 'Back to ' + statusWord(d.to || 'draft') + ': a photo in its image was taken down';
            case 'ok': return 'Gave it the OK';
            case 'sent_back': return str(d.note) ? 'Sent it back: “' + str(d.note) + '”' : 'Sent it back';
            case 'shift': {
                var days = Math.trunc(num(d.days)), abs = Math.abs(days);
                return 'Shifted it ' + abs + (abs === 1 ? ' day ' : ' days ') + (days < 0 ? 'earlier' : 'later') + ' with its event';
            }
            case 'adopt': return 'Added it from an ask to share';
            case 'series_create': return 'Made it repeat';
            case 'series_stop': return 'Stopped the repeat';
            case 'delete': return 'Deleted it';
            default: {
                var a = str(e.Action).replace(/_/g, ' ');
                return a ? a.charAt(0).toUpperCase() + a.slice(1) : '';
            }
        }
    }

    function historyWhen(utc, tz) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(str(utc));
        if (!m || !PlanCore) return '';
        var t = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
        if (!isFinite(t)) return '';
        try {
            var opts = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
            if (tz) opts.timeZone = tz;
            var parts = {};
            new Intl.DateTimeFormat('en-US', opts).formatToParts(new Date(t)).forEach(function (p) { parts[p.type] = p.value; });
            return PlanCore.fmtWhen(parts.year + '-' + parts.month + '-' + parts.day, parts.hour + ':' + parts.minute);
        } catch (e) {
            return '';
        }
    }

    return {
        captionPlan: captionPlan,
        channelCaptions: channelCaptions,
        voiceStrip: voiceStrip,
        tagOffer: tagOffer,
        appendLine: appendLine,
        elsewhereMissing: elsewhereMissing,
        elsewhereFields: elsewhereFields,
        ruleText: ruleText,
        repeatDefaults: repeatDefaults,
        repeatPreview: repeatPreview,
        repeatRule: repeatRule,
        historyText: historyText,
        historyWhen: historyWhen,
        kitRows: kitRows,
        sendLabel: sendLabel,
        sendNote: sendNote,
        kitImage: kitImage,
        usableImages: usableImages,
        canPostNow: canPostNow,
        kitFirst: kitFirst,
        replaceUrl: replaceUrl,
        fileUrl: fileUrl,
        fileName: fileName,
        shareState: shareState,
        kitShare: kitShare,
        dirty: dirty,
        counterText: counterText,
        counterPlatforms: counterPlatforms
    };
});

// ===========================================================================
// The page
// ===========================================================================
(function (root) {
    'use strict';

    if (typeof document === 'undefined') return;
    var C = root.ImpConfig || {};
    var P = C.planner;
    if (!P || P.page !== 'item') return;

    var doc = document;
    var Core = root.ImpPlanItemCore;
    var Plan = root.ImpPlanCore;
    var Api = root.ImpApi;
    var Shell = root.ImpShell;
    var FLASH = 'impl.item.flash';

    var rootEl = doc.getElementById('imp-plan-item');
    if (!rootEl || !Core || !Plan || !Api) return;

    var item = P.item || null;
    var itemId = item ? Number(item.ItemId) || 0 : 0;
    var isNew = itemId === 0;
    var canEdit = P.access === 'edit';
    // A member's post waits for an officer when the group asks for that.
    P.needsOk = !P.isManager && !!(P.settings && P.settings.NeedsOk);
    var unlocked = false;
    var viewerTz = '';
    try { viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { viewerTz = ''; }

    Api.configure(Shell.config());

    function $(id) { return doc.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || doc).querySelectorAll(sel)); }
    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }
    function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
    function btn(cls, iconCls, text) {
        var b = el('button', cls);
        b.type = 'button';
        if (iconCls) b.appendChild(icon(iconCls));
        b.appendChild(el('span', '', text));
        return b;
    }
    function setLabel(b, iconCls, text) {
        b.textContent = '';
        if (iconCls) b.appendChild(icon(iconCls));
        b.appendChild(el('span', '', text));
    }
    function busy(b, on) {
        if (!b) return;
        b.disabled = !!on;
        if (on) b.setAttribute('aria-busy', 'true');
        else b.removeAttribute('aria-busy');
    }
    function errText(e) { return (e && e.message) || 'Something went wrong. Please try again.'; }
    function planUrl() {
        return Shell.url('planner', item ? { date: item.Date } : null) || (String(C.uir || '') + 'ImpPlan/index/' + String(C.scope || ''));
    }
    function itemUrl(id, kit) {
        return String(C.uir || '') + 'ImpPlan/item/' + String(C.scope || '') + '&id=' + id + (kit ? '&kit=1' : '');
    }

    // -------------------------------------------------------------------
    // Messages and the live region
    // -------------------------------------------------------------------

    var msgOk = $('imp-plan-msg'), msgErr = $('imp-plan-error'), live = $('imp-plan-live');
    function say(text) {
        if (msgErr) msgErr.hidden = true;
        if (!msgOk) return;
        msgOk.textContent = String(text || '');
        msgOk.hidden = !text;
    }
    function fail(text) {
        if (msgOk) msgOk.hidden = true;
        if (!msgErr) return;
        msgErr.textContent = String(text || '');
        msgErr.hidden = !text;
        if (text && msgErr.scrollIntoView) msgErr.scrollIntoView({ block: 'nearest' });
    }
    var liveTimer = 0;
    function announce(text) {
        if (!live) return;
        live.textContent = '';
        root.clearTimeout(liveTimer);
        liveTimer = root.setTimeout(function () { live.textContent = String(text || ''); }, 30);
    }
    function setFlash(text) { try { root.sessionStorage.setItem(FLASH, String(text || '')); } catch (e) { /* private mode */ } }
    try {
        var flash = root.sessionStorage.getItem(FLASH);
        root.sessionStorage.removeItem(FLASH);
        if (flash) say(flash);
    } catch (e) { /* private mode */ }

    function copied(button, text, spoken) {
        return root.ImpUi.copyText(text).then(function () {
            announce(spoken || 'Copied');
            root.ImpSave.copied(button);
        }, function (e) { fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Fields
    // -------------------------------------------------------------------

    function field(name) { return rootEl.querySelector('[data-field="' + name + '"]'); }
    function val(name) {
        var f = field(name);
        if (!f) return null;
        if (f.type === 'checkbox') return !!f.checked;
        return String(f.value || '').replace(/\r\n?/g, '\n');
    }
    function type() {
        var t = field('Type');
        return t ? String(t.value || 'social') : String((item && item.Type) || (P.newDefaults && P.newDefaults.Type) || 'social');
    }
    // Where to post it is only asked of work that gets posted somewhere. An item that
    // already names a place keeps showing it, so nothing is dropped unseen.
    var NO_CHANNELS = { print: 1, press: 1, in_person: 1 };
    var hadChannels = !!(item && (item.Channels || []).length);
    function usesChannels() { return hadChannels || !NO_CHANNELS[type()]; }
    function chosenChannels() {
        if (!usesChannels()) return [];
        return qa('[data-channel]', rootEl).filter(function (c) { return c.checked; }).map(function (c) { return Number(c.value) || 0; });
    }
    // Detail keys the card does not edit (the suggested size, template hints,
    // Print Studio's format) ride along unchanged; the lib drops the rest.
    var KEEP = ['size', 'hint', 'assign_hint', 'format'];
    function detailsFor(t) {
        var out = {};
        var had = item && item.Details && typeof item.Details === 'object' ? item.Details : {};
        KEEP.forEach(function (k) { if (hasKey(had, k)) out[k] = had[k]; });
        qa('[data-detail]', rootEl).forEach(function (f) {
            if (f.closest('[data-type-body]') && f.closest('[data-type-body]').getAttribute('data-type-body') !== t) return;
            var key = f.getAttribute('data-detail');
            if (f.type === 'checkbox') {
                if (!Array.isArray(out[key])) out[key] = [];
                if (f.checked) out[key].push(f.value);
                return;
            }
            out[key] = f.type === 'number' ? (f.value === '' ? 0 : Number(f.value) || 0) : String(f.value || '').trim();
        });
        return out;
    }
    function hasKey(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }

    /** The editable state, shaped as itemsave's `item` JSON. */
    function current() {
        var t = type();
        var anyTime = val('AnyTime');
        var s = {
            Type: t,
            Title: String(val('Title') || '').trim(),
            Date: String(val('Date') || ''),
            Time: anyTime ? '' : String(val('Time') || ''),
            Caption: t === 'social' ? String(val('Caption') || '') : (item ? String(item.Caption || '') : ''),
            Notes: String(val('Notes') || ''),
            Details: detailsFor(t),
            ChannelIds: chosenChannels(),
            CampaignId: Number(val('CampaignId')) || 0,
            Private: !!val('Private')
        };
        if (field('EventDetailId')) s.EventDetailId = Number(val('EventDetailId')) || 0;
        if (field('ImageElsewhere')) s.ImageElsewhere = !!val('ImageElsewhere');
        if (field('FollowupDate')) s.FollowupDate = String(val('FollowupDate') || '');
        // Customize for {channel} (PL-S10): one entry per chosen channel, '' = the shared caption.
        if (rootEl.querySelector('[data-override]')) s.ChannelCaptions = Core.channelCaptions(s.ChannelIds, overrides(), s.Caption);
        return s;
    }

    /** channelId -> the words typed in its Customize box ('' when it has none). */
    function overrides() {
        var out = {};
        qa('[data-override]', rootEl).forEach(function (t) {
            out[Number(t.getAttribute('data-override')) || 0] = String(t.value || '').replace(/\r\n?/g, '\n');
        });
        return out;
    }

    // A post for today whose usual time has gone by goes out any time today, not late.
    if (isNew && field('AnyTime') && Plan.isPast(String(val('Date') || ''), String(val('Time') || ''), new Date())) field('AnyTime').checked = true;
    var saved = canEdit ? current() : null;
    var editing = false;   // a field changed since the last save
    function isDirty() { return canEdit && (editing || Core.dirty(saved, current())); }
    function refreshDirty() {
        editing = Core.dirty(saved, current());
        if (!isNew) root.ImpSave.dirty(rootEl.querySelector('[data-act="save"]'), editing);
    }
    root.ImpPlanDirty = function () { return isDirty() ? 'plan item' : ''; };
    Shell.registerDirty('plan item', function () { return isDirty(); });

    // Dates (Flatpickr altInput, "Thu, Mar 5, 2026") and the time.
    qa('[data-date-field]', rootEl).forEach(function (f) {
        if (typeof root.flatpickr !== 'function') { if (!f.disabled) f.type = 'date'; return; }
        root.flatpickr(f, {
            altInput: true, altFormat: 'D, M j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true,
            onChange: function () { refreshDirty(); zone(); }
        });
        Shell.labelPicker(f);
    });
    var timeEl = field('Time'), anyEl = field('AnyTime');
    if (timeEl && typeof root.flatpickr === 'function') {
        root.flatpickr(timeEl, {
            enableTime: true, noCalendar: true, dateFormat: 'H:i', altInput: true, altFormat: 'h:i K', disableMobile: true,
            onChange: function () { refreshDirty(); zone(); }
        });
        Shell.labelPicker(timeEl);
    }
    function syncAnyTime() {
        if (!timeEl || !anyEl) return;
        var off = anyEl.checked || anyEl.disabled;
        timeEl.disabled = off;
        var fp = timeEl._flatpickr;
        if (fp && fp.altInput) {
            fp.altInput.disabled = off;
            // No clock time on show while "Any time" is ticked; unticking brings it back.
            fp.altInput.value = anyEl.checked || !fp.selectedDates.length ? '' : fp.formatDate(fp.selectedDates[0], fp.config.altFormat);
        }
    }
    if (anyEl) anyEl.addEventListener('change', function () { syncAnyTime(); zone(); refreshDirty(); });
    // Flatpickr's visible input follows the real one (a locked item starts disabled).
    qa('[data-date-field]', rootEl).forEach(function (f) {
        if (f._flatpickr && f._flatpickr.altInput) f._flatpickr.altInput.disabled = f.disabled;
    });
    syncAnyTime();

    var zoneEl = $('imp-plan-zone');
    function zone() {
        if (!zoneEl) return;
        var itemTz = item && item.Tz ? item.Tz : viewerTz;
        var note = anyEl && anyEl.checked ? '' : Plan.zoneNote(itemTz, viewerTz, String(val('Date') || ''), String(val('Time') || ''));
        zoneEl.textContent = note ? 'Times are ' + note : '';
        zoneEl.hidden = !note;
    }
    zone();

    // The type body follows the type picker (only offered while Draft / To do).
    var typeEl = field('Type');
    function showType() {
        var t = type();
        qa('[data-type-body]', rootEl).forEach(function (b) { b.hidden = b.getAttribute('data-type-body') !== t; });
        qa('[data-social-only]', rootEl).forEach(function (b) { b.hidden = t !== 'social'; });
        var chans = rootEl.querySelector('.impl-item-chans');
        if (chans) chans.hidden = !usesChannels();
        // Work that is not a post is mostly its notes.
        if (t !== 'social' && $('imp-plan-notesbox')) $('imp-plan-notesbox').open = true;
        counters();
    }
    if (typeEl) typeEl.addEventListener('change', function () { showType(); refreshDirty(); });

    rootEl.addEventListener('input', function (e) {
        if (e.target && e.target.closest && e.target.closest('[data-field],[data-detail],[data-channel],[data-override]')) {
            refreshDirty();
            if (e.target.getAttribute('data-field') === 'Caption' || e.target.hasAttribute('data-override')) counters();
        }
    });
    rootEl.addEventListener('change', function (e) {
        if (!e.target || !e.target.closest) return;
        if (e.target.hasAttribute('data-channel')) { showOverrides(); counters(); }
        if (e.target.closest('[data-field],[data-detail],[data-channel],[data-override]')) refreshDirty();
    });

    // -------------------------------------------------------------------
    // Caption: counters, warnings, Insert menu, Brand's helper
    // -------------------------------------------------------------------

    var captionEl = field('Caption');
    var countersEl = $('imp-plan-counters'), warningsEl = $('imp-plan-warnings');
    var allChannels = (P.channels || []).concat((item && item.Channels) || []);

    function paintCounters(list, text, platforms) {
        if (!list) return;
        list.textContent = '';
        platforms.forEach(function (p) {
            var c = Plan.captionCount(text, p);
            list.appendChild(el('li', 'impl-item-counter' + (c.over ? ' impl-item-counter-over' : ''), Core.counterText(text, p)));
        });
        list.hidden = !platforms.length;
    }
    function paintWarnings(list, text, platforms) {
        if (!list) return;
        list.textContent = '';
        Plan.captionWarnings(text, platforms).forEach(function (w) {
            var li = el('li', 'impl-item-warn');
            li.appendChild(icon(w.kind === 'link' ? 'fas fa-link' : 'fas fa-triangle-exclamation'));
            li.appendChild(el('span', '', w.text));
            list.appendChild(li);
        });
        list.hidden = !list.childNodes.length;
    }

    // The shared caption counts for the chosen channels that use it; a
    // channel with its own words counts in its own Customize box (PL-S10).
    function counters() {
        if (!captionEl || !countersEl) return;
        overridePlaceholders();
        var text = String(captionEl.value || '');
        var chosen = chosenChannels();
        var plan = Core.captionPlan(text, chosen, overrides(), allChannels);
        paintCounters(countersEl, text, plan.shared);
        paintWarnings(warningsEl, text, plan.shared);
        var own = {};
        plan.own.forEach(function (o) { own[o.channelId] = o; });
        qa('[data-override-counter]', rootEl).forEach(function (list) {
            var id = Number(list.getAttribute('data-override-counter')) || 0;
            var o = own[id];
            paintCounters(list, o ? o.text : '', o ? [o.platform] : []);
            paintWarnings(rootEl.querySelector('[data-override-warnings="' + id + '"]'), o ? o.text : '', o ? [o.platform] : []);
        });
        offers();
        var first = plan.shared[0] || Core.counterPlatforms(chosen, allChannels)[0] || 'instagram';
        if (helper && typeof helper.update === 'function') helper.update({ platform: first });
    }

    // ---- Customize for {channel} (PL-S10) ----

    function showOverrides() {
        var on = {};
        chosenChannels().forEach(function (id) { on[id] = true; });
        qa('[data-override-for]', rootEl).forEach(function (b) {
            b.hidden = !on[Number(b.getAttribute('data-override-for')) || 0];
        });
    }
    function overrideBody(id) { return $('impl-ov-body-' + id); }
    // An empty Customize box shows the shared words as its placeholder: it
    // reads as "this is what goes out", while nothing is copied, so the box
    // never freezes a copy of the shared caption (PL-S10).
    function overridePlaceholders() {
        var shared = captionEl ? String(captionEl.value || '') : '';
        qa('[data-override]', rootEl).forEach(function (t) {
            t.placeholder = shared.trim() !== '' ? shared : 'Leave empty to use the main caption';
        });
    }
    /** The tab opens the box, or closes it again; closing keeps whatever is typed in it. */
    function openOverride(id) {
        var body = overrideBody(id), text = rootEl.querySelector('[data-override="' + id + '"]');
        var tab = rootEl.querySelector('[data-act="override-open"][data-channel-id="' + id + '"]');
        if (!body || !text) return;
        if (!body.hidden) {
            body.hidden = true;
            if (tab) { tab.setAttribute('aria-expanded', 'false'); tab.focus(); }
            return;
        }
        body.hidden = false;
        overridePlaceholders();
        if (tab) tab.setAttribute('aria-expanded', 'true');
        text.focus();
    }
    function clearOverride(id) {
        var body = overrideBody(id), text = rootEl.querySelector('[data-override="' + id + '"]');
        var tab = rootEl.querySelector('[data-act="override-open"][data-channel-id="' + id + '"]');
        if (text) text.value = '';
        if (body) body.hidden = true;
        if (tab) { tab.setAttribute('aria-expanded', 'false'); tab.focus(); }
        counters();
        refreshDirty();
        announce('Uses the main caption');
    }

    // ---- Brand words: the required-hashtag offers (offered, never forced) ----

    function offerText(id) {
        if (id === 0) return captionEl ? String(captionEl.value || '') : '';
        var t = rootEl.querySelector('[data-override="' + id + '"]');
        return t ? String(t.value || '') : '';
    }
    function offers() {
        qa('[data-offer-for]', rootEl).forEach(function (host) {
            var id = Number(host.getAttribute('data-offer-for')) || 0;
            var target = id === 0 ? captionEl : rootEl.querySelector('[data-override="' + id + '"]');
            var offer = target && !target.disabled ? Core.tagOffer(root.ImpBrand || null, offerText(id)) : { tags: [] };
            host.textContent = '';
            if (!offer.tags.length) { host.hidden = true; return; }
            host.appendChild(icon('fas fa-hashtag'));
            host.appendChild(el('span', 'impl-item-offer-text', 'Our brand asks for ' + offer.line + '.'));
            var add = btn('imp-btn imp-btn-link impl-item-offer-add', '', offer.tags.length > 1 ? 'Add them' : 'Add it');
            add.setAttribute('data-act', 'tag-add');
            add.setAttribute('data-offer', String(id));
            host.appendChild(add);
            host.hidden = false;
        });
    }
    function addTags(id) {
        var target = id === 0 ? captionEl : rootEl.querySelector('[data-override="' + id + '"]');
        if (!target || target.disabled) return;
        var offer = Core.tagOffer(root.ImpBrand || null, target.value);
        if (!offer.line) return;
        target.value = Core.appendLine(target.value, offer.line);
        target.focus();
        counters();
        refreshDirty();
        announce('Hashtags added');
    }

    // ---- Brand words: the "How we sound" strip ----

    (function voice() {
        var box = $('imp-plan-voice'), body = $('imp-plan-voice-body');
        if (!box || !body) return;
        var v = Core.voiceStrip(root.ImpBrand || null);
        if (!v.any) return;
        if (v.words.length) {
            var words = el('ul', 'impl-item-voice-words');
            v.words.forEach(function (w) { words.appendChild(el('li', 'impl-item-voice-word', w)); });
            body.appendChild(words);
        }
        v.notes.forEach(function (n) { body.appendChild(el('p', 'impl-item-voice-note', n)); });
        [['dos', 'fas fa-check', 'Do'], ['donts', 'fas fa-xmark', "Don't"]].forEach(function (r) {
            if (!v[r[0]].length) return;
            var ul = el('ul', 'impl-item-voice-rules impl-item-voice-' + r[0]);
            v[r[0]].forEach(function (t) {
                var li = el('li');
                li.appendChild(icon(r[1]));
                li.appendChild(el('strong', '', r[2] + ':'));
                li.appendChild(el('span', '', ' ' + t));
                ul.appendChild(li);
            });
            body.appendChild(ul);
        });
        box.hidden = false;
    })();

    function campaignNow() {
        var id = Number(val('CampaignId')) || 0;
        if (item && id && id === Number(item.CampaignId)) return { Hashtags: item.CampaignHashtags || [] };
        return null;
    }
    var insertBtn = $('imp-plan-insert'), insertMenu = $('imp-plan-insert-menu');
    function closeInsert() {
        if (!insertMenu) return;
        insertMenu.hidden = true;
        if (insertBtn) insertBtn.setAttribute('aria-expanded', 'false');
    }
    function openInsert() {
        if (!insertMenu || !captionEl) return;
        var choices = Plan.insertChoices(P.eventFacts || null, root.ImpBrand || null, campaignNow());
        insertMenu.textContent = '';
        if (!choices.length) {
            insertMenu.appendChild(el('p', 'impl-item-menu-empty', 'Choose an event, or add hashtags on the Brand page, and they show up here to add.'));
        }
        choices.forEach(function (ch) {
            var b = el('button', 'impl-item-menu-item');
            b.type = 'button';
            b.setAttribute('role', 'menuitem');
            b.appendChild(el('span', 'impl-item-menu-label', ch.label));
            if (ch.value !== ch.label) b.appendChild(el('span', 'impl-item-menu-value', ch.value));
            b.addEventListener('click', function () {
                var r = Plan.insertAt(captionEl.value, captionEl.selectionStart, captionEl.selectionEnd, ch.value);
                captionEl.value = r.text;
                captionEl.focus();
                try { captionEl.setSelectionRange(r.caret, r.caret); } catch (e) { /* not focusable */ }
                closeInsert();
                counters();
                refreshDirty();
            });
            insertMenu.appendChild(b);
        });
        insertMenu.hidden = false;
        if (insertBtn) insertBtn.setAttribute('aria-expanded', 'true');
        var first = insertMenu.querySelector('button');
        if (first) first.focus();
    }
    if (insertBtn) {
        insertBtn.addEventListener('click', function () { if (insertMenu && insertMenu.hidden) openInsert(); else closeInsert(); });
    }
    doc.addEventListener('click', function (e) {
        if (insertMenu && !insertMenu.hidden && !insertMenu.contains(e.target) && e.target !== insertBtn && !(insertBtn && insertBtn.contains(e.target))) closeInsert();
    });
    doc.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && insertMenu && !insertMenu.hidden) { closeInsert(); if (insertBtn) insertBtn.focus(); }
    });

    var helper = null;
    var helperHost = $('imp-plan-brandcap');
    if (helperHost && captionEl && root.ImpBrandUi && typeof root.ImpBrandUi.captionHelper === 'function' && root.ImpBrand) {
        helper = root.ImpBrandUi.captionHelper(helperHost, {
            brand: root.ImpBrand,
            platform: 'instagram',
            getText: function () { return captionEl.value; },
            setText: function (t) { captionEl.value = t; counters(); refreshDirty(); }
        });
    }
    function growCaption() {
        if (!captionEl) return;
        captionEl.style.height = 'auto';
        captionEl.style.height = Math.max(captionEl.scrollHeight, 96) + 'px';
    }
    if (captionEl) {
        captionEl.addEventListener('input', function () { growCaption(); paintStep(); });
        growCaption();
    }

    // -------------------------------------------------------------------
    // Start from an idea (ImpPlanAjax/ideas): words to edit, never sent anywhere
    // -------------------------------------------------------------------

    var ideasEl = $('imp-plan-ideas'), ideaTip = $('imp-plan-idea-tip');
    var ideas = [], ideaKey = '', ideaFor = '', beforeIdea = null, ideaTitle = '';

    function ideaArgs() {
        return {
            scope: String(C.scope || ''), date: String(val('Date') || ''), detail_id: Number(val('EventDetailId')) || 0,
            parkday_id: Number(P.newDefaults && P.newDefaults.ParkdayId) || 0
        };
    }
    function toggleIdeas(opener, force) {
        if (!ideasEl) return;
        var on = force === undefined ? ideasEl.hidden : !!force;
        var b = rootEl.querySelector('[data-act="ideas"]');
        ideasEl.hidden = !on;
        if (b) b.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (!on) { if (force === false && b) b.focus(); return; }
        loadIdeas();
    }
    function loadIdeas() {
        var args = ideaArgs(), key = JSON.stringify(args);
        if (key === ideaFor) return;
        ideaFor = key;
        ideasEl.textContent = '';
        ideasEl.appendChild(el('p', 'imp-hint', 'Loading ideas…'));
        Api.post('ImpPlanAjax/ideas', args).then(function (r) {
            if (key !== ideaFor) return;
            ideas = Array.isArray(r.ideas) ? r.ideas : [];
            P.eventFacts = r.facts || null;
            paintIdeas();
        }, function (e) {
            ideaFor = '';
            ideasEl.textContent = '';
            ideasEl.appendChild(el('p', 'imp-hint', errText(e)));
        });
    }
    function paintIdeas() {
        ideasEl.textContent = '';
        var head = el('div', 'impl-item-ideas-head');
        head.appendChild(el('p', 'imp-hint', 'Pick one to fill in the caption, then make it yours.'));
        var x = btn('imp-btn imp-btn-link', '', 'Close');
        x.setAttribute('data-act', 'ideas-close');
        head.appendChild(x);
        ideasEl.appendChild(head);
        var box = null, group = '';
        ideas.forEach(function (i) {
            if (i.Group !== group) {
                group = i.Group;
                var g = el('div', 'impl-item-ideagroup');
                g.setAttribute('role', 'group');
                g.setAttribute('aria-label', i.GroupLabel);
                g.appendChild(el('h3', '', i.GroupLabel));
                box = el('div', 'impl-item-idealist');
                g.appendChild(box);
                ideasEl.appendChild(g);
            }
            var b = el('button', 'impl-item-idea', i.Label);
            b.type = 'button';
            b.setAttribute('data-act', 'idea');
            b.setAttribute('data-idea', i.Key);
            b.setAttribute('aria-pressed', i.Key === ideaKey ? 'true' : 'false');
            box.appendChild(b);
        });
    }
    function setWords(title, caption) {
        var t = field('Title');
        if (t && title !== null) t.value = title;
        captionEl.value = caption;
        growCaption();
        counters();
        refreshDirty();
        paintStep();
    }
    function useIdea(key) {
        var i = ideas.filter(function (x) { return x.Key === key; })[0];
        if (!i || !captionEl || captionEl.disabled) return;
        var t = field('Title'), title = String((t && t.value) || '');
        if (!ideaKey) beforeIdea = { title: title, caption: captionEl.value };
        ideaKey = key;
        // The title follows the idea only while nobody has written their own.
        var follow = title.trim() === '' || title === ideaTitle;
        if (follow) ideaTitle = i.Title;
        setWords(follow ? i.Title : null, i.Caption);
        qa('[data-idea]', ideasEl).forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-idea') === key ? 'true' : 'false'); });
        ideaTip.textContent = '';
        ideaTip.appendChild(icon('fas fa-lightbulb'));
        ideaTip.appendChild(el('span', '', 'Tip: ' + i.Tip));
        if (String(beforeIdea.caption).trim() !== '') {
            var u = btn('imp-btn imp-btn-link', '', 'Undo');
            u.setAttribute('data-act', 'idea-undo');
            u.setAttribute('aria-label', 'Undo: put my caption back');
            ideaTip.appendChild(u);
        }
        ideaTip.hidden = false;
        // On a phone the ideas push the caption off the screen: show what was just written.
        var top = captionEl.getBoundingClientRect().top;
        if (top < 56 || top > root.innerHeight - 160) captionEl.scrollIntoView({ block: 'center' });
    }
    function undoIdea() {
        if (!beforeIdea) return;
        setWords(beforeIdea.title, beforeIdea.caption);
        ideaKey = ''; ideaTitle = ''; beforeIdea = null;
        ideaTip.hidden = true;
        qa('[data-idea]', ideasEl).forEach(function (b) { b.setAttribute('aria-pressed', 'false'); });
        captionEl.focus();
    }
    // The ideas follow the event and the date they are about.
    rootEl.addEventListener('change', function (e) {
        var f = e.target && e.target.getAttribute ? e.target.getAttribute('data-field') : '';
        if (f === 'EventDetailId') qa('[data-event-for]', rootEl).forEach(function (x) { x.hidden = x.getAttribute('data-event-for') !== e.target.value; });
        if ((f === 'EventDetailId' || f === 'Date') && ideasEl) {
            if (ideasEl.hidden) ideaFor = ''; else loadIdeas();
        }
        if (e.target && (f === 'ImageElsewhere' || e.target.hasAttribute('data-channel'))) paintStep();
    });

    // -------------------------------------------------------------------
    // Make the image: save first, so nothing typed is lost on the way
    // -------------------------------------------------------------------

    function makeImage(b) {
        if (isNew) {
            var t = field('Title');
            if (t && !t.value.trim() && captionEl) t.value = String(captionEl.value || '').trim().split('\n')[0].slice(0, 80);
            busy(b, true);
            save(false, 'image').then(function (ok) { if (!ok) busy(b, false); });
            return;
        }
        var go = function () { root.location.href = P.studioUrl; };
        if (!isDirty()) { go(); return; }
        busy(b, true);
        save(false).then(function (ok) { if (ok) go(); else busy(b, false); });
    }

    // -------------------------------------------------------------------
    // Assignee picker: a .kn-ac-results list over the scope's people
    // -------------------------------------------------------------------

    (function picker() {
        var input = $('imp-plan-assignee');
        var clearBtn = $('imp-plan-assignee-clear');
        if (!input || input.disabled) return;
        var people = Array.isArray(P.people) ? P.people : [];
        var list = el('div', 'kn-ac-results imp-ac');
        list.id = 'imp-plan-assignee-results';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'People on the team');
        input.parentNode.appendChild(list);
        if (typeof root.acKeyNav === 'function') root.acKeyNav(input, list, 'kn-ac-open', '.kn-ac-item');
        var assigned = Number(input.getAttribute('data-assignee')) || 0;
        var name = input.value;

        function openList() { list.classList.add('kn-ac-open'); input.setAttribute('aria-expanded', 'true'); }
        function closeList() { list.classList.remove('kn-ac-open'); input.setAttribute('aria-expanded', 'false'); }
        function render() {
            var q = String(input.value || '').trim().toLowerCase();
            var found = people.filter(function (p) { return !q || String(p.Persona || '').toLowerCase().indexOf(q) !== -1; }).slice(0, 20);
            list.textContent = '';
            if (!found.length) {
                list.appendChild(el('div', 'imp-ac-empty', 'Nobody on the team matches.'));
            }
            found.forEach(function (p) {
                var row = el('div', 'kn-ac-item');
                row.setAttribute('role', 'option');
                row.tabIndex = -1;
                row.setAttribute('data-id', String(p.MundaneId));
                row.appendChild(el('span', '', p.Persona));
                if (p.Role === 'manager') row.appendChild(el('span', 'imp-ac-uses', 'Officer'));
                list.appendChild(row);
            });
            openList();
        }
        function choose(id, persona) {
            var prev = assigned, prevName = name;
            assigned = id;
            name = persona;
            input.value = persona;
            input.setAttribute('data-assignee', String(id));
            closeList();
            if (clearBtn) clearBtn.hidden = !id;
            if (isNew) return;
            Api.post('ImpPlanAjax/itemassign', { item_id: itemId, assignee_id: id }).then(function (r) {
                name = String(r.assignee_persona || persona);
                input.value = name;
                say(id ? 'Assigned to ' + name + '.' : 'Nobody is assigned now.');
                return reloadQuiet();
            }, function (e) {
                assigned = prev; name = prevName;
                input.value = prevName;
                input.setAttribute('data-assignee', String(prev));
                if (clearBtn) clearBtn.hidden = !prev;
                fail(errText(e));
            });
        }
        input.addEventListener('focus', render);
        input.addEventListener('input', render);
        input.addEventListener('blur', function () {
            root.setTimeout(function () {
                if (doc.activeElement && list.contains(doc.activeElement)) return;
                closeList();
                input.value = name;
            }, 150);
        });
        list.addEventListener('mousedown', function (e) { e.preventDefault(); });
        list.addEventListener('click', function (e) {
            var row = e.target.closest && e.target.closest('.kn-ac-item');
            if (row) choose(Number(row.getAttribute('data-id')) || 0, row.querySelector('span').textContent);
        });
        list.addEventListener('keydown', function (e) {
            var row = e.target.closest && e.target.closest('.kn-ac-item');
            if (row && e.key === 'Enter') { e.preventDefault(); choose(Number(row.getAttribute('data-id')) || 0, row.querySelector('span').textContent); }
        });
        if (clearBtn) clearBtn.addEventListener('click', function () { choose(0, ''); input.focus(); });
        P.assigneeOf = function () { return assigned; };
    })();

    // -------------------------------------------------------------------
    // Status control (icon + word + color; never color alone)
    // -------------------------------------------------------------------

    var statusPill = $('imp-plan-status'), statusNext = $('imp-plan-status-next'), statusMore = $('imp-plan-status-more');
    function paintStatus(key) {
        var s = Plan.STATUS[key] || { label: key, icon: 'fas fa-circle' };
        if (statusPill) {
            statusPill.className = 'impl-status impl-status-' + key;
            statusPill.textContent = '';
            statusPill.appendChild(icon(s.icon));
            statusPill.appendChild(el('span', '', s.label));
        }
        if (!statusNext) return;
        statusNext.textContent = '';
        var next = isNew ? [] : Plan.nextStatuses(item.Type, key);
        next.forEach(function (n) {
            var b = btn('imp-btn imp-btn-secondary imp-btn-sm impl-item-next', n.icon, n.key === 'posted' && item.Type === 'social' ? 'Mark posted' : n.key === 'skipped' ? 'Not doing it' : n.key === 'ready' && P.needsOk ? 'Ask for the OK' : 'Mark as ' + n.label);
            b.setAttribute('data-to', n.key);
            var line = el('div', 'impl-item-next-row');
            line.appendChild(b);
            var hint = n.key === 'ready' && P.needsOk ? 'Finished. An officer checks it before it goes out.' : Plan.STATUS_HINT[n.key];
            if (hint) line.appendChild(el('span', 'imp-hint', hint));
            statusNext.appendChild(line);
        });
        if (statusMore) statusMore.hidden = !next.length;
        paintStep();
    }

    // ---- The next step: one button for the one thing this item needs now ----

    var stepEl = $('imp-plan-step');
    // An officer's "send it back" (managers only), and the note it leaves for the person who made the post.
    var sendbackForm = $('imp-plan-sendback'), sentBack = $('imp-plan-sentback');
    function paintSentBack() {
        if (sendbackForm && String(item.Status) !== 'awaiting_ok') sendbackForm.hidden = true;
        if (!sentBack) return;
        var note = String(item.SendbackNote || '');
        sentBack.hidden = !note;
        sentBack.querySelector('b').textContent = '“' + note + '”';
    }
    function toggleSendback(open) {
        if (!sendbackForm) return;
        sendbackForm.hidden = !open;
        var b = stepEl.querySelector('[data-act="sendback"]');
        if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) sendbackForm.elements.note.focus(); else if (b) b.focus();
    }
    if (sendbackForm) {
        sendbackForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var ta = sendbackForm.elements.note, err = sendbackForm.querySelector('.imp-msg'), note = ta.value.trim();
            err.textContent = note ? '' : 'Say what needs changing, so they know what to fix.';
            err.hidden = !!note;
            if (!note) { ta.focus(); return; }
            var go = sendbackForm.querySelector('[type="submit"]');
            busy(go, true);
            Api.post('ImpPlanAjax/itemok', { item_id: itemId, ok: false, note: note }).then(function () {
                ta.value = '';
                say('Sent back with your note. It’s a draft again.');
                return reloadQuiet();
            }).then(null, function (x) { err.textContent = errText(x); err.hidden = false; }).then(function () { busy(go, false); });
        });
    }
    /** The item as it reads on the page, so the step follows the caption and channels as they change. */
    function liveItem() {
        var byId = {};
        allChannels.forEach(function (c) { if (c) byId[Number(c.ChannelId)] = c; });
        return Object.assign({}, item, {
            Caption: captionEl ? String(captionEl.value || '') : item.Caption,
            Channels: chosenChannels().map(function (id) { return byId[id]; }).filter(Boolean),
            ImageElsewhere: field('ImageElsewhere') ? !!val('ImageElsewhere') : item.ImageElsewhere
        });
    }
    function paintStep() {
        if (!stepEl || !item || isNew) return;
        paintSentBack();
        var S = {
            caption: ['Write the caption', 'fas fa-pen', 'Next: write the caption, or start from an idea.'],
            image: ['Make the image', 'fas fa-wand-magic-sparkles', 'Next: make the image.'],
            ready: P.needsOk ? ['Ask for the OK', 'fas fa-paper-plane', 'All set. An officer checks it before it goes out.'] : ['Mark it ready', 'fas fa-circle-check', 'All set. Mark it ready and we’ll remind you when it’s time.'],
            ok: P.isManager ? ['Give the OK', 'fas fa-circle-check', 'Read it over. Give the OK, or send it back and say what to change.'] : ['', '', 'Waiting for an officer’s OK. There’s nothing to do until they answer. You’ll get a reminder when it’s time to post.'],
            post: ['Post now', 'fas fa-paper-plane', Plan.fmtWhen(item.Date, item.Time) ? 'Ready to go out ' + Plan.fmtWhen(item.Date, item.Time) + '.' : 'Ready to go out.'],
            'do': ['Mark it done', 'fas fa-check-double', 'Next: get it done, then mark it done here.']
        };
        var step = Plan.nextStep(liveItem()), d = S[step];
        if (step === 'image' && !P.studioUrl) d = null;
        // The kit is the Post now step once it is open.
        if ((step === 'post' || step === 'ready') && kitEl && !kitEl.hidden) d = null;
        stepEl.hidden = !d;
        if (!d) return;
        stepEl.textContent = '';
        stepEl.setAttribute('data-step', step);
        if (d[2]) stepEl.appendChild(el('p', 'impl-item-step-text', d[2]));
        if (!d[0]) return;
        var acts = el('div', 'impl-item-actions');
        // A finished Draft that is due today or late can go straight out.
        if (step === 'ready' && !P.needsOk && String(item.Date) <= Plan.localDate(new Date())) {
            var now = btn('imp-btn imp-btn-primary', 'fas fa-paper-plane', 'Post now');
            now.setAttribute('data-act', 'postnow');
            acts.appendChild(now);
        }
        var b = btn('imp-btn ' + (acts.childNodes.length ? 'imp-btn-secondary' : 'imp-btn-primary'), d[1], d[0]);
        b.setAttribute('data-act', 'step');
        acts.appendChild(b);
        if (step === 'ok' && sendbackForm) {
            var back = btn('imp-btn imp-btn-secondary', 'fas fa-reply', 'Send it back');
            back.setAttribute('data-act', 'sendback');
            back.setAttribute('aria-expanded', sendbackForm.hidden ? 'false' : 'true');
            back.setAttribute('aria-controls', 'imp-plan-sendback');
            acts.appendChild(back);
        }
        stepEl.appendChild(acts);
    }
    // On a phone the foot is the thumb's bar: Save and the next step. What is rarely
    // needed (Delete, who changed it) moves up to the end of the card.
    (function () {
        var foot = $('imp-plan-foot'), end = $('imp-plan-end');
        if (!foot || !end || !root.matchMedia) return;
        var mq = root.matchMedia('(max-width: 599px)');
        var home = stepEl && stepEl.nextSibling, parent = stepEl && stepEl.parentNode;
        var rest = Array.prototype.slice.call(foot.children, 1);
        function place() {
            foot.classList.toggle('is-bar', mq.matches);
            if (stepEl) { if (mq.matches) foot.appendChild(stepEl); else parent.insertBefore(stepEl, home); }
            rest.forEach(function (n) { (mq.matches ? end : foot).appendChild(n); });
        }
        place();
        if (mq.addEventListener) mq.addEventListener('change', place);
    })();
    function takeStep(b) {
        var step = stepEl.getAttribute('data-step');
        if (step === 'caption') { toggleIdeas(null, true); captionEl.focus(); }
        else if (step === 'image') makeImage(b);
        else if (step === 'post') openKitSaved(b);
        else setStatusTo(step === 'do' ? 'done' : 'ready', b);
    }
    if (statusNext) {
        statusNext.addEventListener('click', function (e) {
            var b = e.target.closest && e.target.closest('[data-to]');
            if (!b) return;
            var to = b.getAttribute('data-to');
            // Mark posted on a post with channels goes through the kit: Posted is recorded per channel.
            if (to === 'posted' && item.Type === 'social' && (item.Channels || []).length) { openKit(true); return; }
            setStatusTo(to, b);
        });
    }
    /** Save what changed, move the item to `to`; a post that is now Ready shows its kit. */
    function setStatusTo(to, b) {
        var was = String(item.Status);
        busy(b, true);
        var go = function () {
            return Api.post('ImpPlanAjax/itemstatus', { item_id: itemId, to: to, unlock: unlocked });
        };
        return (isDirty() ? save(false).then(function (ok) { if (!ok) throw new Error(''); return go(); }) : go()).then(function (r) {
            var now = String(r.item_status || to);
            say(r.awaiting_ok ? 'Sent to an officer for their OK.' : was === 'awaiting_ok' && now === 'ready' ? 'You gave the OK. It’s ready to post.' : 'Now ' + ((Plan.STATUS[now] || {}).label || now) + '.');
            if (statusMore) statusMore.open = false;
            return reloadQuiet().then(function () { if (now === 'ready' && item.Type === 'social') { openKit(true); paintStep(); } });
        }, function (e) { if (e && e.message) fail(errText(e)); }).then(function () { busy(b, false); });
    }
    if (item) paintStatus(String(item.Status));

    // -------------------------------------------------------------------
    // Save, conflict, Edit anyway, Delete
    // -------------------------------------------------------------------

    var saveBtn = rootEl.querySelector('[data-act="save"]');
    var conflictBar = $('imp-plan-conflict'), conflictText = $('imp-plan-conflict-text');
    var conflictVersion = 0;

    function payload(force) {
        var s = current();
        var body = Object.assign({}, s);
        if (isNew) {
            if (!field('EventDetailId') && P.newDefaults && Number(P.newDefaults.EventDetailId) > 0) body.EventDetailId = Number(P.newDefaults.EventDetailId);
            if (P.assigneeOf && P.assigneeOf() > 0) body.AssigneeId = P.assigneeOf();
        }
        // A changed date or time is a wall-clock time in this browser's zone.
        if (isNew || !saved || saved.Date !== s.Date || saved.Time !== s.Time) body.Tz = viewerTz;
        return {
            scope: String(C.scope || ''),
            item_id: itemId,
            version: force ? conflictVersion : (item ? Number(item.Version) || 0 : 0),
            force: !!force,
            unlock: unlocked,
            item: body
        };
    }

    function showConflict(version, text) {
        conflictVersion = version;
        if (conflictText) conflictText.textContent = text;
        if (!conflictBar) return;
        conflictBar.hidden = false;
        var first = conflictBar.querySelector('button');
        if (first) first.focus();
    }

    /** Save the card; resolves true when stored. A new item then opens on its own page (`&go=` + then, when given). */
    function save(force, then) {
        if (!canEdit) return Promise.resolve(false);
        if (conflictBar) conflictBar.hidden = true;
        root.ImpSave.saving(saveBtn, true);
        var body = payload(force), sent = current();
        // A new item leaves for its own page once it is stored: nothing more can be typed here.
        if (isNew) rootEl.inert = true;
        return Api.post('ImpPlanAjax/itemsave', body).then(function (r) {
            if (isNew) {
                saved = current();
                editing = false;
                setFlash(then ? '' : 'Added to the plan.');
                root.location.href = itemUrl(Number(r.item_id) || 0, false) + (then ? '&go=' + then : '');
                return true;
            }
            item.Version = Number(r.version) || item.Version;
            saved = sent;            // anything typed since the press is still unsaved
            say('');
            root.ImpSave.done(saveBtn, 'Plan item saved');
            refreshDirty();
            return reloadQuiet(item.Version).then(function () { return true; });
        }, function (e) {
            rootEl.inert = false;
            root.ImpSave.saving(saveBtn, false);
            var d = e && e.data;
            if (d && d.conflict) {
                showConflict(Number(d.version) || 0, String(d.error || e.message));
                return false;
            }
            fail(errText(e));
            return false;
        });
    }
    if (saveBtn) saveBtn.addEventListener('click', function () { save(false); });
    doc.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 's' && canEdit && saveBtn && !saveBtn.disabled
            && !saveBtn.hidden && (!item || !item.Locked || unlocked)) {
            e.preventDefault();
            save(false);
        }
    });
    rootEl.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('[data-act]');
        if (!a || !rootEl.contains(a)) return;
        var act = a.getAttribute('data-act');
        if (act === 'conflict-reload') { saved = current(); editing = false; root.location.reload(); }
        else if (act === 'conflict-keep') save(true);
        else if (act === 'unlock') unlock(a);
        else if (act === 'delete') toggleConfirm(true);
        else if (act === 'delete-keep') toggleConfirm(false);
        else if (act === 'delete-go') remove(a);
        else if (act === 'asset-remove') removeAsset(a);
        else if (act === 'copy-link') copied(a, a.getAttribute('data-copy'), 'Download link copied');
        else if (act === 'postnow') openKitSaved(a);
        else if (act === 'step') takeStep(a);
        else if (act === 'sendback') toggleSendback(sendbackForm.hidden);
        else if (act === 'sendback-cancel') toggleSendback(false);
        else if (act === 'make-image') { e.preventDefault(); makeImage(a); }
        else if (act === 'ideas') toggleIdeas(a);
        else if (act === 'ideas-close') toggleIdeas(null, false);
        else if (act === 'idea') useIdea(a.getAttribute('data-idea'));
        else if (act === 'idea-undo') undoIdea();
        else if (act === 'kit-all') markAll(a);
        else if (act === 'kit-add') addKit(a);
        else if (act === 'kit-remove') removeKit(a);
        else if (act === 'override-open') openOverride(Number(a.getAttribute('data-channel-id')) || 0);
        else if (act === 'override-clear') clearOverride(Number(a.getAttribute('data-channel-id')) || 0);
        else if (act === 'tag-add') addTags(Number(a.getAttribute('data-offer')) || 0);
        else if (act === 'elsewhere-open') toggleElsewhere(a);
        else if (act === 'elsewhere-cancel') toggleElsewhere(null, false);
        else if (act === 'elsewhere-go') attachElsewhere(a);
        else if (act === 'repeat-open') toggleRepeat(a);
        else if (act === 'repeat-cancel') toggleRepeat(null, false);
        else if (act === 'repeat-go') startRepeat(a);
        else if (act === 'repeat-stop') toggleRow('imp-plan-confirm-repeat-stop', a, true);
        else if (act === 'repeat-stop-keep') toggleRow('imp-plan-confirm-repeat-stop', rootEl.querySelector('[data-act="repeat-stop"]'), false);
        else if (act === 'repeat-stop-go') stopRepeat(a);
        else if (act === 'adopt') adopt(a);
        else if (act === 'dismiss') toggleRow('imp-plan-confirm-dismiss', a, true);
        else if (act === 'dismiss-keep') toggleRow('imp-plan-confirm-dismiss', rootEl.querySelector('[data-act="dismiss"]'), false);
        else if (act === 'dismiss-go') dismiss(a);
    });

    /** Show or hide an in-page confirm row; focus its first button, or the opener when closing. */
    function toggleRow(id, opener, on) {
        var row = $(id);
        if (!row) return;
        row.hidden = !on;
        if (opener) opener.setAttribute('aria-expanded', on ? 'true' : 'false');
        var target = on ? row.querySelector('button') : opener;
        if (target) target.focus();
    }

    function unlock(link) {
        unlocked = true;
        qa('[data-lockable]', rootEl).forEach(function (f) { f.disabled = false; });
        syncAnyTime();
        qa('[data-date-field]', rootEl).forEach(function (f) {
            if (f._flatpickr && f._flatpickr.altInput) f._flatpickr.altInput.disabled = false;
        });
        if (saveBtn) saveBtn.hidden = false;
        if (link) link.hidden = true;
        counters();   // the hashtag offers wait while the caption is locked
        var first = field('Title');
        if (first) first.focus();
    }

    /**
     * The item became Posted or Done while open (the kit, the status control,
     * a teammate): lock its fields as the page does on load, behind the same
     * notice and Edit anyway (handled by unlock() through data-act).
     */
    function lock() {
        qa('[data-lockable]', rootEl).forEach(function (f) { f.disabled = true; });
        syncAnyTime();
        qa('[data-date-field]', rootEl).forEach(function (f) {
            if (f._flatpickr && f._flatpickr.altInput) f._flatpickr.altInput.disabled = true;
        });
        if (saveBtn) saveBtn.hidden = true;
        closeInsert();
        var notice = rootEl.querySelector('.impl-item-locked');
        var title = field('Title');
        if (!notice && title && title.parentNode) {
            var s = Plan.STATUS[String(item.Status)];
            notice = el('div', 'imp-msg imp-msg-info impl-item-locked');
            notice.appendChild(icon('fas fa-lock'));
            notice.appendChild(el('span', '', 'This item is ' + (s ? s.label : String(item.Status)) + ', so its fields are locked against accidental edits.'));
            var go = el('button', 'imp-btn imp-btn-link', 'Edit anyway');
            go.type = 'button';
            go.setAttribute('data-act', 'unlock');
            notice.appendChild(go);
            // Where the page puts it: just above the title (its label sits before the input).
            var label = $('imp-plan-title-label');
            title.parentNode.insertBefore(notice, label && label.parentNode === title.parentNode ? label : title);
        }
        if (notice) {
            notice.hidden = false;
            var link = notice.querySelector('[data-act="unlock"]');
            if (link) link.hidden = false;
        }
        counters();   // the hashtag offers wait while the caption is locked
    }

    var confirmRow = $('imp-plan-confirm-delete');
    function toggleConfirm(on) {
        if (!confirmRow) return;
        confirmRow.hidden = !on;
        var opener = rootEl.querySelector('[data-act="delete"]');
        if (opener) opener.setAttribute('aria-expanded', on ? 'true' : 'false');
        var target = on ? confirmRow.querySelector('[data-act="delete-go"]') : opener;
        if (target) target.focus();
    }
    function remove(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/itemdelete', { item_id: itemId }).then(function () {
            saved = current();
            editing = false;
            setFlash('Deleted from the plan.');
            root.location.href = planUrl();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Attachments and the Press Kit
    // -------------------------------------------------------------------

    function removeAsset(b) {
        var id = Number(b.getAttribute('data-asset')) || 0;
        if (!id) return;
        var tile = b.closest('[data-asset-tile]');
        var confirm = tile && tile.querySelector('[data-asset-confirm]');
        if (confirm && confirm.hidden) {
            confirm.hidden = false;
            var go = confirm.querySelector('[data-act="asset-remove"]');
            if (go) go.focus();
            return;
        }
        busy(b, true);
        Api.post('ImpPlanAjax/assetremove', { asset_id: id }).then(function () {
            if (tile && tile.parentNode) tile.parentNode.removeChild(tile);
            say('Removed from this item.');
            return reloadQuiet();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }
    rootEl.addEventListener('click', function (e) {
        var k = e.target.closest && e.target.closest('[data-asset-keep]');
        if (!k) return;
        var c = k.closest('[data-asset-confirm]');
        if (c) c.hidden = true;
    });

    function kitList() { return ((item && item.Kit) || []).map(function (k) { return { Id: Number(k.Id) || 0, Label: String(k.Label || '') }; }); }
    function sendKit(list, b, done) {
        busy(b, true);
        return Api.post('ImpPlanAjax/kitlink', { item_id: itemId, kit: list }).then(function () {
            setFlash(done);
            saved = current();
            editing = false;
            root.location.reload();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }
    function addKit(b) {
        var sel = $('imp-plan-kit-pick');
        var id = sel ? Number(sel.value) || 0 : 0;
        if (!id) { fail('Choose something from the press kit first.'); return; }
        if (isDirty()) { fail('Save your changes first, then link the press kit item.'); return; }
        var label = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
        var list = kitList().filter(function (k) { return k.Id !== id; });
        list.push({ Id: id, Label: label });
        sendKit(list, b, 'Linked “' + label + '”.');
    }
    function removeKit(b) {
        var id = Number(b.getAttribute('data-kit')) || 0;
        if (isDirty()) { fail('Save your changes first, then unlink the press kit item.'); return; }
        sendKit(kitList().filter(function (k) { return k.Id !== id; }), b, 'Unlinked from this item.');
    }

    // -------------------------------------------------------------------
    // Quiet reload: version, status, channel states and attachments
    // -------------------------------------------------------------------

    /** What the page's fields hold of an item, as stored: a teammate's edit shows here. The caption is compared apart. */
    function fieldsOf(it) {
        var chans = (Array.isArray(it.Channels) ? it.Channels : []).map(function (c) { return [Number(c.ChannelId) || 0, String(c.CaptionOverride || '')]; });
        chans.sort(function (a, b) { return a[0] - b[0]; });
        return JSON.stringify([it.Type, it.Title, it.Date, it.Time, it.Notes, it.Details, it.CampaignId, it.EventDetailId, it.Private,
            it.ImageElsewhere, it.FollowupDate, chans]);
    }
    var stored = item ? { fields: fieldsOf(item), caption: String(item.Caption || '') } : null;

    /**
     * Refresh what an action here changed. ownVersion = the version this page's
     * own save just made. When someone else changed the fields, their version is
     * not taken over (the next Save would write this page's old values over their
     * work without a word): the conflict bar says so and offers both ways out.
     */
    function reloadQuiet(ownVersion) {
        if (isNew) return Promise.resolve();
        return Api.post('ImpPlanAjax/item', { item_id: itemId }).then(function (r) {
            if (!r.item) return;
            var fresh = r.item;
            var now = { fields: fieldsOf(fresh), caption: String(fresh.Caption || '') };
            var mine = ownVersion !== undefined && Number(fresh.Version) === Number(ownVersion);
            var theirs = !mine && (now.fields !== stored.fields || ownVersion !== undefined
                || (now.caption !== stored.caption && isDirty()));
            if (theirs) {
                showConflict(Number(fresh.Version) || 0, 'Someone else changed this item while you had it open. Your page still shows the older version.');
            } else {
                item.Version = fresh.Version;
                stored = now;
            }
            item.Status = fresh.Status;
            item.SendbackNote = fresh.SendbackNote;
            item.Locked = fresh.Locked;
            item.Channels = fresh.Channels;
            item.Assets = fresh.Assets;
            item.Kit = fresh.Kit;
            item.Caption = fresh.Caption;
            if (!theirs && !isDirty() && captionEl && captionEl.value !== fresh.Caption) {
                // The server may have added a credit line, or someone posted from the kit.
                captionEl.value = String(fresh.Caption || '');
                saved = current();
                growCaption();
                counters();
            }
            paintStatus(String(item.Status));
            if (item.Locked && !unlocked) lock();
            historyStale = true;
            if (kitBuilt) renderKit();
        }, function () { /* the next save reports any problem */ });
    }

    // -------------------------------------------------------------------
    // The post-now kit
    // -------------------------------------------------------------------

    var kitEl = $('imp-plan-kit'), kitRowsEl = $('imp-plan-kit-rows');
    var kitBuilt = false;
    var prefetched = {};   // assetId -> {pending, failed, file, promise}

    /** The kit posts what is saved, so save first. */
    function openKitSaved(b) {
        if (!isDirty()) { openKit(true); return; }
        busy(b, true);
        save(false).then(function (ok) { busy(b, false); if (ok) openKit(true); });
    }

    function openKit(focus) {
        if (!kitEl) return;
        kitEl.hidden = false;
        renderKit();
        paintStep();
        if (focus) {
            if (kitEl.scrollIntoView) kitEl.scrollIntoView({ block: 'start', behavior: 'smooth' });
            var h = kitEl.querySelector('h2');
            if (h) { h.tabIndex = -1; h.focus({ preventScroll: true }); }
        }
    }

    function prefetch(asset) {
        var id = Number(asset.AssetId) || 0;
        if (prefetched[id]) return prefetched[id];
        var slot = { pending: true, failed: false, file: null };
        prefetched[id] = slot;
        var url = Core.fileUrl(C.uir || '', id, 'full', false);
        if (typeof root.fetch !== 'function' || typeof root.File !== 'function') {
            slot.pending = false;
            slot.failed = true;
            slot.promise = Promise.resolve(slot);
            return slot;
        }
        slot.promise = root.fetch(url, { cache: 'no-store', credentials: 'same-origin' }).then(function (res) {
            if (!res.ok) throw new Error('not ok');
            return res.blob();
        }).then(function (blob) {
            var t = blob.type || 'image/jpeg';
            slot.file = new root.File([blob], Core.fileName(item.Title, asset.SizeKey, t), { type: t });
            slot.pending = false;
        }, function () {
            slot.pending = false;
            slot.failed = true;
        }).then(function () { return slot; });
        return slot;
    }

    function shareButton(row, asset) {
        var b = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-share-from-square', 'Share image');
        b.setAttribute('data-kit-share', String(asset.AssetId));
        var a = el('a', 'imp-btn imp-btn-secondary impl-kit-btn');
        a.href = Core.fileUrl(C.uir || '', asset.AssetId, 'full', true);
        a.setAttribute('download', '');
        a.appendChild(icon('fas fa-download'));
        a.appendChild(el('span', '', 'Download'));
        var slot = prefetch(asset);
        function paint() {
            var state = Core.shareState(slot, root.navigator);
            b.hidden = state === 'download';
            a.hidden = state !== 'download';
            if (state === 'preparing') { b.disabled = true; setLabel(b, 'fas fa-spinner', 'Preparing…'); }
            else { b.disabled = false; setLabel(b, 'fas fa-share-from-square', 'Share image'); }
        }
        paint();
        if (slot.pending) slot.promise.then(paint);
        b.addEventListener('click', function () {
            if (Core.shareState(slot, root.navigator) !== 'share') return;
            var p;
            try {
                p = Core.kitShare(slot, root.navigator);
            } catch (e) {
                b.hidden = true;
                a.hidden = false;
                return;
            }
            if (p && typeof p.then === 'function') {
                p.then(function () { announce('Shared'); }, function (e) {
                    if (e && e.name === 'AbortError') return;
                    b.hidden = true;
                    a.hidden = false;
                });
            }
        });
        var frag = doc.createDocumentFragment();
        frag.appendChild(b);
        frag.appendChild(a);
        return frag;
    }

    function stateText(r, ch) {
        if (r.state === 'posted') {
            var who = ch && ch.PostedByPersona ? ' by ' + ch.PostedByPersona : '';
            return 'Posted' + who + '.';
        }
        if (r.state === 'skipped') return 'Skipped.';
        return '';
    }

    function renderKit() {
        if (!kitRowsEl || !item) return;
        kitBuilt = true;
        var rows = Core.kitRows(item, P.channels || []);
        var chById = {};
        (item.Channels || []).forEach(function (c) { chById[Number(c.ChannelId)] = c; });
        kitRowsEl.textContent = '';
        rows.forEach(function (r) {
            var ch = chById[r.channelId] || null;
            var li = el('li', 'impl-kit-row');
            li.setAttribute('data-kit-row', String(r.channelId));
            li.setAttribute('data-state', r.state);
            var head = el('div', 'impl-kit-head');
            if (r.channelId) {
                var meta = Plan.PLATFORMS[r.platform];
                head.appendChild(icon(meta ? meta.icon : 'fas fa-bullhorn'));
                head.appendChild(el('h3', 'impl-kit-name', r.name));
            } else {
                head.appendChild(el('h3', 'impl-kit-name', 'This post'));
            }
            var done = stateText(r, ch);
            if (done) {
                var tag = el('span', 'impl-status impl-status-' + (r.state === 'posted' ? 'posted' : 'skipped'));
                tag.appendChild(icon(r.state === 'posted' ? 'fas fa-check-double' : 'fas fa-forward'));
                tag.appendChild(el('span', '', done));
                head.appendChild(tag);
            }
            li.appendChild(head);

            var asset = Core.kitImage(item.Assets, r.defaultSize);
            r.assetId = asset ? Number(asset.AssetId) || 0 : 0;   // what Send says the person saw
            // One tap for the words and the picture, then the channel; the rest waits under More.
            var acts = el('div', 'impl-kit-actions');
            var more = el('details', 'impl-kit-more');
            more.appendChild(el('summary', '', 'More'));
            var extra = el('div', 'impl-kit-actions');
            more.appendChild(extra);
            var pending = r.state === 'pending';
            var sendTo = canEdit ? Core.sendLabel(r) : '';
            if (sendTo) {
                var again = Core.sendNote(r) !== '';
                var sendBtn = btn('imp-btn ' + (again ? 'imp-btn-secondary' : 'imp-btn-primary') + ' impl-kit-send', 'fas fa-paper-plane', sendTo);
                sendBtn.addEventListener('click', function () { sendRow(r, sendBtn, li, false); });
                acts.appendChild(sendBtn);
            }
            var copyBtn = btn('imp-btn ' + (asset ? 'imp-btn-secondary' : 'imp-btn-primary') + ' impl-kit-btn', 'fas fa-copy', 'Copy caption');
            copyBtn.disabled = r.caption.trim() === '';
            copyBtn.addEventListener('click', function () { copied(copyBtn, r.caption, 'Caption copied'); });
            if (asset) {
                if (pending) (sendTo ? extra : acts).appendChild(bothButton(r, asset, !!sendTo));
                extra.appendChild(copyBtn);
                extra.appendChild(shareButton(r, asset));
                if (String(asset.AltText || '').trim() !== '') {
                    var altBtn = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-universal-access', 'Copy picture description');
                    altBtn.addEventListener('click', function () { copied(altBtn, asset.AltText, 'Picture description copied. Paste it where the site asks for alt text.'); });
                    extra.appendChild(altBtn);
                }
            } else {
                if (sendTo) { copyBtn.classList.remove('imp-btn-primary'); copyBtn.classList.add('imp-btn-secondary'); }
                acts.appendChild(copyBtn);
            }
            if (r.openUrl) {
                var open = el('a', 'imp-btn imp-btn-secondary impl-kit-btn');
                open.href = r.openUrl;
                open.target = '_blank';
                open.rel = 'noopener';
                open.appendChild(icon('fas fa-arrow-up-right-from-square'));
                open.appendChild(el('span', '', 'Open ' + r.name));
                acts.appendChild(open);
            }
            li.appendChild(acts);
            if (asset) {
                var thumb = el('img', 'impl-kit-thumb');
                thumb.src = Core.fileUrl(C.uir || '', asset.AssetId, 'thumb', false);
                thumb.alt = String(asset.AltText || '');
                thumb.loading = 'lazy';
                li.insertBefore(thumb, acts);
            }
            var cap = el('p', 'impl-kit-caption', r.caption || 'No caption yet.');
            li.insertBefore(cap, acts);

            if (canEdit && pending) {
                var inId = 'impl-kit-url-' + r.channelId;
                var url = el('input', 'imp-input impl-kit-url');
                url.type = 'url';
                url.id = inId;
                url.maxLength = 500;
                url.placeholder = 'https://';
                url.setAttribute('inputmode', 'url');
                var linkBox = el('div', 'impl-kit-link');
                var lab = el('label', 'imp-label', 'Link to the live post (optional)');
                lab.setAttribute('for', inId);
                linkBox.appendChild(lab);
                linkBox.appendChild(url);
                more.appendChild(linkBox);
                var mark = el('div', 'impl-kit-mark');
                var row2 = el('div', 'impl-kit-actions');
                var note = Core.sendNote(r);
                if (note) mark.appendChild(el('p', 'impl-kit-tip', note));
                // Copying comes first; Mark posted takes the lead once that is done.
                var markBtn = btn('imp-btn ' + (note ? 'imp-btn-primary' : 'imp-btn-secondary') + ' impl-kit-btn', 'fas fa-check-double', 'Mark posted');
                if (r.channelId) markBtn.setAttribute('aria-label', 'Mark posted on ' + r.name);
                markBtn.addEventListener('click', function () { markRow(r, 'posted', url.value, markBtn); });
                row2.appendChild(markBtn);
                if (r.channelId) {
                    var skip = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-forward', 'We’re not posting it here');
                    skip.addEventListener('click', function () { markRow(r, 'skipped', '', skip); });
                    extra.appendChild(skip);
                }
                mark.appendChild(row2);
                li.appendChild(mark);
                acts.addEventListener('click', function (e) {
                    var hit = e.target.closest ? e.target.closest('.impl-kit-btn') : null;
                    if (hit && !hit.disabled) { markBtn.classList.remove('imp-btn-secondary'); markBtn.classList.add('imp-btn-primary'); }
                });
                li.appendChild(more);
            } else if (ch && ch.PostUrl) {
                var live = el('a', 'impl-kit-live', 'See the live post');
                live.href = ch.PostUrl;
                live.target = '_blank';
                live.rel = 'noopener';
                li.appendChild(live);
            }
            kitRowsEl.appendChild(li);
        });
        // The three do-it-yourself steps don't apply when every channel left can be sent to.
        var lede = kitEl.querySelector('.impl-kit-lede');
        var left = rows.filter(function (r) { return r.state === 'pending'; });
        if (lede) lede.hidden = canEdit && left.length > 0 && left.every(function (r) { return Core.sendLabel(r) !== ''; });
        paintKitFoot(rows);
    }

    /** Send one channel's post, as saved. A send that may repeat one asks first, inside the row. */
    function sendRow(r, b, li, again) {
        if (isDirty()) { fail('Save your changes first, then send it.'); return; }
        busy(b, true);
        Api.post('ImpPlanAjax/itemsend', { item_id: itemId, channel_id: r.channelId, version: Number(item.Version) || 0, asset_id: r.assetId, again: again }).then(function (res) {
            say(res.posted ? 'Posted on ' + r.name + '.' : 'Sent. Check that it went out on ' + r.name + ', then tap Mark posted.');
            announce('Sent');
            return reloadQuiet();
        }, function (e) {
            busy(b, false);
            if (e.data && e.data.confirm) { askAgain(r, b, li, e.message); return; }
            fail(errText(e));
            reloadQuiet();
        });
    }

    function askAgain(r, b, li, question) {
        var old = li.querySelector('.impl-kit-again');
        if (old) old.parentNode.removeChild(old);
        var box = el('div', 'imp-confirm impl-kit-again');
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', 'Send it again?');
        box.appendChild(el('p', '', question));
        var acts = el('div', 'impl-kit-actions');
        var yes = btn('imp-btn imp-btn-primary', 'fas fa-paper-plane', 'Send it again');
        var no = btn('imp-btn imp-btn-secondary', 'fas fa-xmark', 'Don’t send');
        yes.addEventListener('click', function () { sendRow(r, yes, li, true); });
        no.addEventListener('click', function () { li.removeChild(box); b.focus(); });
        acts.appendChild(yes);
        acts.appendChild(no);
        box.appendChild(acts);
        li.appendChild(box);
        no.focus();
    }

    /** Under the rows: Mark all posted, and where to schedule for real when there is still time. */
    function paintKitFoot(rows) {
        var left = rows.filter(function (r) { return r.state === 'pending'; });
        var all = $('imp-plan-kit-all'), tip = $('imp-plan-kit-tip');
        if (all) {
            all.textContent = '';
            all.hidden = !canEdit || left.length < 2;
            if (!all.hidden) {
                var b = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-check-double', left.length === 2 ? 'Mark both posted' : 'Mark all ' + left.length + ' posted');
                b.setAttribute('data-act', 'kit-all');
                all.appendChild(b);
            }
        }
        if (tip) {
            var meta = left.some(function (r) { return r.platform === 'facebook_page' || r.platform === 'instagram'; });
            tip.hidden = !meta || String(item.Date) <= Plan.localDate(new Date());
            if (!tip.hidden) tip.textContent = 'Not posting it yourself on the day? Schedule it now for Facebook and Instagram in Meta Business Suite, then mark it posted here.';
        }
    }
    function markAll(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/itemstatus', { item_id: itemId, to: 'posted', unlock: unlocked, via: 'kit' }).then(function () {
            say('Marked posted everywhere.');
            return reloadQuiet();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    /** Copy the caption and hand over the image in one tap: the share sheet on a phone, a download elsewhere. */
    function bothButton(row, asset, second) {
        var slot = prefetch(asset);
        var b = btn('imp-btn ' + (second ? 'imp-btn-secondary' : 'imp-btn-primary') + ' impl-kit-btn', 'fas fa-copy', '');
        function paint() {
            var state = Core.shareState(slot, root.navigator);
            b.disabled = state === 'preparing';
            setLabel(b, state === 'preparing' ? 'fas fa-spinner' : 'fas fa-copy',
                state === 'preparing' ? 'Preparing…' : (state === 'share' ? 'Copy caption and share' : 'Copy caption and download image'));
        }
        paint();
        if (slot.pending) slot.promise.then(paint);
        b.addEventListener('click', function () {
            var share = Core.shareState(slot, root.navigator) === 'share', p = null;
            // Both start inside this tap: an await between them would spend it (see kitShare).
            var words = row.caption.trim() !== '' ? root.ImpUi.copyText(row.caption) : Promise.resolve();
            if (share) {
                try { p = Core.kitShare(slot, root.navigator); } catch (e) { share = false; }
                if (p && typeof p.then === 'function') p.then(null, function () { /* closed the share sheet */ });
            }
            if (!share) {
                var a = el('a');
                a.href = Core.fileUrl(C.uir || '', asset.AssetId, 'full', true);
                a.setAttribute('download', '');
                doc.body.appendChild(a);
                a.click();
                doc.body.removeChild(a);
            }
            words.then(function () { say(share ? 'Caption copied. Paste it with the image.' : 'Caption copied and image downloaded.'); announce('Caption copied'); },
                function (e) { fail(errText(e)); });
        });
        return b;
    }

    function markRow(r, state, url, b) {
        busy(b, true);
        var call = r.channelId
            ? Api.post('ImpPlanAjax/itemchannel', { item_id: itemId, channel_id: r.channelId, state: state, url: String(url || '').trim(), via: 'kit' })
            : Api.post('ImpPlanAjax/itemstatus', { item_id: itemId, to: 'posted', unlock: unlocked, via: 'kit' });
        call.then(function (res) {
            var now = String(res.item_status || '');
            var where = r.channelId ? ' on ' + r.name : '';
            say(state === 'posted' ? 'Marked posted' + where + '.' : 'Skipped' + where + '.');
            announce(now === 'posted' ? 'That was the last one. This post is now marked Posted.' : 'Saved');
            return reloadQuiet();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Attach an image made elsewhere (PL-S11): both ticks, origin 'upload'
    // -------------------------------------------------------------------

    var MAX_BYTES = 5 * 1024 * 1024;   // ImpPlanFile / ImpMedia::MAX_BYTES
    var MAX_EDGE = 4000;
    var elseForm = $('imp-plan-elsewhere');
    var elseFile = $('imp-plan-elsewhere-file'), elseMissing = $('imp-plan-elsewhere-missing');

    function toggleElsewhere(opener, force) {
        if (!elseForm) return;
        var on = force === undefined ? elseForm.hidden : !!force;
        elseForm.hidden = !on;
        var b = opener || rootEl.querySelector('[data-act="elsewhere-open"]');
        if (b) b.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (on && elseFile) elseFile.focus();
        else if (!on && b) b.focus();
        if (elseMissing) elseMissing.hidden = true;
    }
    function attestEl(key) { return elseForm ? elseForm.querySelector('[data-attest="' + key + '"]') : null; }
    function elseState() {
        var nm = attestEl('noMinors'), co = attestEl('consent');
        return {
            file: !!(elseFile && elseFile.files && elseFile.files[0]),
            noMinors: !!(nm && nm.checked),
            consent: !!(co && co.checked)
        };
    }

    function decodeImage(file) {
        if (typeof root.createImageBitmap === 'function') {
            return root.createImageBitmap(file).then(function (bmp) {
                return { width: bmp.width, height: bmp.height, draw: function (ctx, w, h) { ctx.drawImage(bmp, 0, 0, w, h); }, close: function () { if (bmp.close) bmp.close(); } };
            });
        }
        return new Promise(function (resolve, reject) {
            var url = root.URL.createObjectURL(file);
            var img = new root.Image();
            img.onload = function () {
                resolve({ width: img.naturalWidth, height: img.naturalHeight, draw: function (ctx, w, h) { ctx.drawImage(img, 0, 0, w, h); }, close: function () { root.URL.revokeObjectURL(url); } });
            };
            img.onerror = function () { root.URL.revokeObjectURL(url); reject(new Error("That file isn't an image this browser can read.")); };
            img.src = url;
        });
    }
    /** The file as it is, or redrawn as a JPEG that fits 5 MB (ImpCore.downsizePlan steps). */
    function fitImage(file) {
        var okType = /^image\/(jpeg|png|webp)$/.test(String(file.type || ''));
        if (!okType) return Promise.reject(new Error('Choose a JPEG, PNG or WebP image.'));
        if (file.size <= MAX_BYTES) return Promise.resolve(file);
        var Img = root.ImpCore;
        if (!Img || typeof Img.downsizePlan !== 'function') return Promise.reject(new Error('That image is over 5 MB. Choose a smaller one.'));
        return decodeImage(file).then(function (src) {
            var base = Math.min(1, MAX_EDGE / Math.max(src.width, src.height));
            var canvas = doc.createElement('canvas');
            var ctx = canvas.getContext('2d');
            function attempt(n) {
                if (n >= 40) return Promise.reject(new Error('That image is over 5 MB. Choose a smaller one.'));
                var plan = Img.downsizePlan(n), s = base * plan.scale;
                canvas.width = Math.max(1, Math.round(src.width * s));
                canvas.height = Math.max(1, Math.round(src.height * s));
                ctx.fillStyle = '#fff';   // JPEG has no transparency: put alpha on white
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                src.draw(ctx, canvas.width, canvas.height);
                return new Promise(function (resolve, reject) {
                    canvas.toBlob(function (b) { if (b) resolve(b); else reject(new Error("The image couldn't be prepared. Please try again.")); }, 'image/jpeg', plan.quality);
                }).then(function (blob) { return blob.size <= MAX_BYTES ? blob : attempt(n + 1); });
            }
            return attempt(0).then(function (blob) {
                src.close();
                canvas.width = canvas.height = 0;
                return new root.File([blob], String(file.name || 'image').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
            }, function (e) { src.close(); throw e; });
        });
    }

    function attachElsewhere(b) {
        if (!elseForm) return;
        var missing = Core.elsewhereMissing(elseState());
        if (elseMissing) {
            elseMissing.textContent = '';
            missing.forEach(function (m) { elseMissing.appendChild(el('li', '', m.text)); });
            elseMissing.hidden = !missing.length;
        }
        if (missing.length) {
            var first = missing[0].key === 'file' ? elseFile : attestEl(missing[0].key);
            if (first) first.focus();
            return;
        }
        if (isDirty()) { fail('Save your changes first, then attach the image.'); return; }
        var sizeEl = $('imp-plan-elsewhere-size'), altEl = $('imp-plan-elsewhere-alt');
        var fields = Core.elsewhereFields(itemId, {
            sizeKey: sizeEl ? sizeEl.value : '', altText: altEl ? altEl.value : '', noMinors: true, consent: true
        });
        busy(b, true);
        setLabel(b, 'fas fa-spinner', 'Attaching…');
        fitImage(elseFile.files[0]).then(function (file) {
            var fd = Api.appendAll(new root.FormData(), fields);
            fd.append('file', file, file.name || 'image.jpg');
            return Api.upload('ImpPlanAjax/attach', fd);
        }).then(function (r) {
            saved = current();
            editing = false;
            setFlash('Image attached.');
            root.location.href = itemUrl(itemId, !!r.ready_ok);
        }, function (e) {
            busy(b, false);
            setLabel(b, 'fas fa-paperclip', 'Upload image');
            fail(errText(e));
        });
    }

    // -------------------------------------------------------------------
    // Repeat… (PL-S3): the series rule builder
    // -------------------------------------------------------------------

    var repeatForm = $('imp-plan-repeat-form'), repeatText = $('imp-plan-repeat-text');
    var repeatPickerReady = false;
    function repeatValue(key) {
        var f = repeatForm ? repeatForm.querySelector('[data-repeat="' + key + '"]') : null;
        return f ? String(f.value || '') : '';
    }
    function repeatNow() {
        return Core.repeatRule({
            rule: repeatValue('rule'), weekday: repeatValue('weekday'), interval: repeatValue('interval'),
            week: repeatValue('week'), until: repeatValue('until')
        });
    }
    function repeatPaint() {
        if (!repeatForm) return;
        var rule = repeatNow();
        qa('[data-repeat-show]', repeatForm).forEach(function (f) { f.hidden = f.getAttribute('data-repeat-show') !== rule.Rule; });
        if (!repeatText) return;
        var text = Core.ruleText(rule);
        var next = Core.repeatPreview(rule, repeatForm.getAttribute('data-start') || '', 3);
        repeatText.textContent = text
            ? text + ' · ' + (next.length ? 'Next: ' + next.join(', ') + ' …' : 'No more dates before the end date.')
            : '';
    }
    function toggleRepeat(opener, force) {
        if (!repeatForm) return;
        var on = force === undefined ? repeatForm.hidden : !!force;
        repeatForm.hidden = !on;
        var b = opener || rootEl.querySelector('[data-act="repeat-open"]');
        if (b) b.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (on && !repeatPickerReady) {
            repeatPickerReady = true;
            var until = repeatForm.querySelector('[data-repeat="until"]');
            if (until && typeof root.flatpickr === 'function') {
                root.flatpickr(until, {
                    altInput: true, altFormat: 'D, M j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true,
                    minDate: repeatForm.getAttribute('data-start') || null, maxDate: repeatForm.getAttribute('data-until-max') || null,
                    onChange: repeatPaint
                });
                Shell.labelPicker(until);
            } else if (until) {
                until.type = 'date';
            }
        }
        if (on) {
            repeatPaint();
            var first = repeatForm.querySelector('select');
            if (first) first.focus();
        } else if (b) {
            b.focus();
        }
    }
    if (repeatForm) {
        repeatForm.addEventListener('change', repeatPaint);
        repeatForm.addEventListener('input', repeatPaint);
    }
    function startRepeat(b) {
        var rule = repeatNow();
        if (!Core.ruleText(rule)) { fail('Choose how often it repeats.'); return; }
        busy(b, true);
        var go = function () { return Api.post('ImpPlanAjax/seriescreate', { item_id: itemId, rule: rule }); };
        (isDirty() ? save(false).then(function (ok) { if (!ok) throw new Error(''); return go(); }) : go()).then(function (r) {
            var n = Number(r.created) || 0;
            saved = current();
            editing = false;
            setFlash('Repeats: ' + Core.ruleText(rule) + '.' + (n > 0 ? ' ' + n + (n === 1 ? ' more is' : ' more are') + ' on the plan.' : ''));
            root.location.reload();
        }, function (e) { busy(b, false); if (e && e.message) fail(errText(e)); });
    }
    function stopRepeat(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/seriesstop', { series_id: Number(b.getAttribute('data-series')) || 0 }).then(function () {
            saved = current();
            editing = false;
            setFlash('Stopped repeating. The copies already on the plan stay.');
            root.location.reload();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // History (PL-S14), loaded each time it is opened after a change
    // -------------------------------------------------------------------

    var historyBox = $('imp-plan-history'), historyList = $('imp-plan-history-list'), historyState = $('imp-plan-history-state');
    var historyStale = true;
    function loadHistory() {
        if (!historyBox || !historyList || !historyStale) return;
        historyStale = false;
        if (historyState) { historyState.hidden = false; historyState.textContent = 'Loading…'; }
        Api.post('ImpPlanAjax/itemhistory', { item_id: itemId }).then(function (r) {
            var entries = Array.isArray(r.entries) ? r.entries : [];
            historyList.textContent = '';
            entries.forEach(function (en) {
                var li = el('li', 'impl-item-history-row');
                li.appendChild(el('span', 'impl-item-history-who', String(en.ActorPersona || 'Someone')));
                li.appendChild(el('span', 'impl-item-history-what', Core.historyText(en, P.people || [])));
                var when = Core.historyWhen(en.At, viewerTz);
                if (when) {
                    var t = el('time', 'impl-item-history-when', when);
                    t.setAttribute('datetime', String(en.At || '').replace(' ', 'T') + 'Z');
                    li.appendChild(t);
                }
                historyList.appendChild(li);
            });
            if (historyState) {
                historyState.textContent = entries.length ? '' : 'Nothing recorded yet.';
                historyState.hidden = !!entries.length;
            }
        }, function (e) {
            historyStale = true;
            if (historyState) { historyState.hidden = false; historyState.textContent = errText(e); }
        });
    }
    if (historyBox) historyBox.addEventListener('toggle', function () { if (historyBox.open) loadHistory(); });

    // -------------------------------------------------------------------
    // An ask to share from a parent group (PL-S1): Add to our plan / Dismiss
    // -------------------------------------------------------------------

    var askBox = $('imp-plan-ask');
    var askSource = askBox ? Number(askBox.getAttribute('data-source')) || 0 : 0;
    function adopt(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/askadopt', { scope: String(C.scope || ''), source_item_id: askSource }).then(function (r) {
            var skipped = Number(r.skipped_assets) || 0;
            setFlash('Added to your plan as a Draft.' + (skipped > 0
                ? ' ' + skipped + (skipped === 1 ? " image couldn't" : " images couldn't") + ' come along; make a fresh one here.'
                : ''));
            root.location.href = itemUrl(Number(r.item_id) || 0, false);
        }, function (e) { busy(b, false); fail(errText(e)); });
    }
    function dismiss(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/askdismiss', { scope: String(C.scope || ''), source_item_id: askSource }).then(function () {
            setFlash('Dismissed. It stays on their plan.');
            root.location.href = String(C.uir || '') + 'ImpPlan/index/' + String(C.scope || '');
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Start
    // -------------------------------------------------------------------

    showOverrides();
    showType();
    // Back from Image Studio with a Draft that is not due yet: the next step is Mark it ready, not the kit.
    var early = item && item.Status === 'draft' && !Plan.isPast(item.Date, item.Time, new Date()) && item.Date !== Plan.localDate(new Date());
    var kitNow = P.openKit && !(item && item.Type === 'social' && (early || (P.needsOk && (item.Status === 'draft' || item.Status === 'awaiting_ok'))));
    if (P.openKit && !kitNow && kitEl && item.Status !== 'ready' && item.Status !== 'scheduled') kitEl.hidden = true;
    if (kitEl && !kitEl.hidden) renderKit();
    if (kitNow && kitEl) openKit(true);
    paintStep();
    if (isNew && canEdit && type() === 'social' && captionEl && !captionEl.value.trim()) toggleIdeas(null, true);
    qa('[data-replace-asset]', rootEl).forEach(function (a) {
        var u = Core.replaceUrl(P.studioUrl, a.getAttribute('data-replace-asset'), a.getAttribute('data-replace-size'));
        if (u) a.href = u;
    });
})(typeof window !== 'undefined' ? window : this);
