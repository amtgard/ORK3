/*
 * The Connect wizard on the Planner's Channels page (ImpPlan_channels.tpl,
 * #impla-chconnect-tpl): it walks an officer through linking one channel to
 * Discord, Zapier or Make.
 *
 * 1. ImpPlanConnectGuide (pure; module.exports under node, for
 *    tests/js/imp-plan-connect.test.js): every word of the instructions.
 *      services(platform) -> [{key, name, note}]   [] = can't be connected
 *      steps(service) -> step keys in order
 *      guide(step, service, platform) -> {title, lines, pairs, warn, open}
 *          lines are numbered; **words** are bold; pairs are [box in the other
 *          app, what to pick from the ORK's test post]
 *      linkProblem(service, url) -> '' | words, for a link of another service
 *
 * 2. ImpPlanConnect.start({form, channel, conn, post, watch, settle, onChange,
 *    close, reload}) (browser): shows one step at a time in the open form.
 *
 * App and action names are quoted only where they were checked against Zapier
 * or Make (December 2026). For the rest the guide says what to look for.
 */
(function (root, factory) {
    var guide = factory();
    if (typeof module === 'object' && module.exports) module.exports = guide;
    else root.ImpPlanConnectGuide = guide;
})(this, function () {
    'use strict';

    var NAMES = { discord: 'Discord', zapier: 'Zapier', make: 'Make' };
    var STEPS = {
        discord: ['choose', 'link', 'done'],
        zapier: ['choose', 'link', 'test', 'post', 'finish'],
        make: ['choose', 'link', 'test', 'post', 'finish']
    };
    var SITES = { zapier: 'https://zapier.com/', make: 'https://www.make.com/', discord: 'https://discord.com/app' };

    /*
     * app: the app to pick in Zapier or Make. zapier / make: its action, where
     * known. need: what the account must be. tips: more lines about signing in.
     * warn: why it may not work.
     */
    var FIND_APP = 'We can’t promise that Zapier or Make can post there. Search their app list first. If it isn’t there, a posting service that you already use may be.';
    var TARGETS = {
        facebook_page: {
            app: 'Facebook Pages', zapier: 'Create Page Photo', make: 'Create a Post with Photos',
            need: 'Sign in to Facebook as someone with full control of the page.',
            tips: ['If Facebook asks what to share, tick the page.'],
            place: ['Page', 'your page']
        },
        instagram: {
            app: 'Instagram for Business', zapier: 'Publish Photo(s)', make: 'Create a Photo Post',
            need: 'The Instagram account must be a Business account linked to a Facebook page. A personal account can’t be connected.',
            tips: [
                'Sign in to Facebook as someone with full control of that page. If it asks what to share, tick both the page and the Instagram account.',
                'If your account isn’t in the list to choose from, check that it is linked to the page, then connect again and tick both.'
            ],
            place: ['Account or page', 'your Instagram account']
        },
        bluesky: { app: 'Bluesky', zapier: 'Create Post' },
        threads: { app: 'Threads', warn: FIND_APP },
        x: { app: 'X', warn: FIND_APP },
        tiktok: { app: 'TikTok', warn: FIND_APP },
        meetup: { app: 'Meetup', warn: FIND_APP },
        youtube: { app: 'YouTube', warn: 'YouTube takes videos, and the ORK sends a picture and a caption. A connection can remind someone to post, but it can’t publish a video.' },
        discord: { app: 'Discord' },
        website: { app: 'the app your website runs on, such as WordPress' },
        newsletter: { app: 'your email list’s app, such as Mailchimp' },
        other: { app: 'the app you post to' }
    };

    function target(platform) {
        return Object.prototype.hasOwnProperty.call(TARGETS, platform) ? TARGETS[platform] : TARGETS.other;
    }

    function services(platform) {
        if (platform === 'facebook_group') return [];
        var list = [
            { key: 'zapier', name: 'Zapier', note: 'Simple to set up. The part you need is usually on a paid Zapier plan.' },
            { key: 'make', name: 'Make', note: 'A few more steps. Its free plan has what you need.' }
        ];
        if (platform === 'discord') list.unshift({ key: 'discord', name: 'Discord', note: 'Best choice. Free, and takes about a minute. The Planner marks posts posted by itself.' });
        return list;
    }

    function steps(service) { return (STEPS[service] || STEPS.zapier).slice(); }

    function page(title, lines, more) {
        var out = { title: title, lines: lines, pairs: [], warn: '', open: null };
        Object.keys(more || {}).forEach(function (k) { out[k] = more[k]; });
        return out;
    }

    function choose(platform) {
        if (platform === 'facebook_group') {
            return page('Facebook groups can’t be connected', [], {
                intro: 'Facebook doesn’t let other apps post to groups. Use **Post now** on the item: it copies the caption and opens the group for you.'
            });
        }
        var t = target(platform);
        return page('What should send the posts?', [], {
            intro: platform === 'discord' ? '' : 'Zapier and Make are services that take a post from the ORK and publish it for you. You need an account with one of them.',
            warn: [t.need, t.warn].filter(Boolean).join(' ')
        });
    }

    function link(service) {
        var open = { url: SITES[service], text: 'Open ' + NAMES[service] };
        if (service === 'discord') {
            return page('Get the link from Discord', [
                'On a computer, open your Discord server. You need permission to manage webhooks there.',
                'Hover over the channel that posts should go to, click its gear (**Edit Channel**), then **Integrations**.',
                'Open **Webhooks** and make a new one. Its name is the name that posts appear under.',
                'Copy the webhook’s link and paste it below.'
            ], { open: open });
        }
        if (service === 'make') {
            return page('Get the link from Make', [
                'In Make, create a new scenario.',
                'Add **Webhooks** as its first module and pick **Custom webhook**.',
                'Add a webhook, give it a name and save it.',
                'Copy the address that Make shows and paste it below. Keep Make open.'
            ], { open: open });
        }
        return page('Get the link from Zapier', [
            'In Zapier, create a new Zap.',
            'For its trigger, pick **Webhooks by Zapier**, then the event **Catch Hook**.',
            'Continue to the **Test** tab.',
            'Copy the webhook URL shown there and paste it below. Keep Zapier open.'
        ], { open: open });
    }

    function test(service) {
        return page('Send a test post', service === 'make' ? [
            'In Make, open the webhook. If it isn’t waiting for data, click **Redetermine data structure**.',
            'Tap **Send a test** below.',
            'Make should say that it worked out the data. If it doesn’t, send the test again.'
        ] : [
            'Tap **Send a test** below.',
            'In Zapier, click **Test trigger**. A request appears.',
            'Open it and check that it says “This is a test from ORK Marketing.” Then continue.'
        ], { intro: 'This shows ' + NAMES[service] + ' what a post from the ORK looks like.' });
    }

    function post(service, platform) {
        var t = target(platform), action = t[service] || '';
        var known = !!(t.zapier || t.make || t.warn || platform === 'discord');
        var app = known ? '**' + t.app + '**' : t.app;
        return page('Tell ' + NAMES[service] + ' where to post', [
            (service === 'make' ? 'After the webhook, add a module' : 'After the trigger, add an action') + '. Pick ' + app + ', then '
                + (action ? '**' + action + '**.' : 'the action that makes a new post.'),
            t.need || 'Sign in to the account that posts should go to.'
        ].concat(t.tips || [], 'Fill in its boxes from the test post, like this:'), {
            pairs: (t.place ? [t.place] : []).concat([
                ['Photo or image', 'image: url'],
                ['Caption, message or text', 'post: caption'],
                ['Alt text, if there is a box for it', 'image: alt_text']
            ]),
            warn: 'Testing this step in ' + NAMES[service] + ' publishes the sample for real. Skip that test, or delete the post afterward.'
        });
    }

    function finish(service) {
        return page('Turn it on', [
            service === 'make' ? 'In Make, save the scenario and turn it on. If it asks when to run, choose right away, as data arrives.' : 'In Zapier, publish the Zap.',
            'In the Planner, open a post for this channel and tap **Send to Zapier or Make**.',
            'Look at the channel. When the post is there, tap **Mark posted**.'
        ]);
    }

    function guide(step, service, platform) {
        if (step === 'choose') return choose(platform);
        if (step === 'link') return link(service);
        if (step === 'test') return test(service);
        if (step === 'post') return post(service, platform);
        if (step === 'finish') return finish(service);
        return page('Connected to Discord', [
            'In the Planner, open a post for this channel.',
            'Tap **Send to Discord**. It goes up right away and is marked posted.'
        ]);
    }

    /** The service a pasted link belongs to; '' for any other host (the server decides on those). */
    function serviceOf(url) {
        var m = /^https:\/\/([^/?#]+)/i.exec(String(url || '').trim());
        var host = m ? m[1].toLowerCase() : '';
        if (/(^|\.)discord(app)?\.com$/.test(host)) return 'discord';
        if (/(^|\.)zapier\.com$/.test(host)) return 'zapier';
        return /(^|\.)make\.com$/.test(host) ? 'make' : '';
    }

    function linkProblem(service, url) {
        var s = String(url || '').trim();
        if (!s) return 'Paste the link first.';
        if (!/^https:\/\//i.test(s)) return 'That isn’t a webhook link. It starts with https://';
        var is = serviceOf(s);
        return is && is !== service ? 'That is a ' + NAMES[is] + ' link. Paste the one from ' + NAMES[service] + ', or go back and choose ' + NAMES[is] + '.' : '';
    }

    return { services: services, steps: steps, guide: guide, linkProblem: linkProblem, serviceName: function (k) { return NAMES[k] || ''; } };
});

(function (root) {
    'use strict';
    if (!root || !root.document) return;
    var doc = root.document, G = root.ImpPlanConnectGuide, Ui = root.ImpUi;

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }
    /** Text with **bold** words, as nodes. */
    function rich(node, text) {
        String(text).split('**').forEach(function (s, i) {
            if (s) node.appendChild(i % 2 ? el('strong', '', s) : doc.createTextNode(s));
        });
        return node;
    }

    function start(o) {
        var form = o.form, c = o.channel, conn = o.conn;
        function part(sel) { return form.querySelector(sel); }
        function act(name) { return part('[data-act="' + name + '"]'); }
        var body = part('[data-fill="body"]'), title = part('[data-fill="title"]'), progress = part('[data-fill="progress"]');
        var linkBox = part('[data-part="link"]'), url = part('[data-field="url"]'), secretBox = part('[data-part="secret"]');
        var next = part('[type="submit"]'), okMsg = part('.imp-msg-ok');
        // An existing webhook on another host has no steps of its own here.
        var known = conn ? { Zapier: 'zapier', Make: 'make' }[conn.Label] || '' : '';
        var service = conn && conn.Kind === 'discord' ? 'discord' : known;
        var step = conn ? 'manage' : 'choose', tested = false, busyNow = false;

        url.id = 'impla-ch' + c.ChannelId + '-hook';
        part('label[data-for="url"]').setAttribute('for', url.id);

        function choices() {
            var box = el('div', 'impla-cw-choices');
            G.services(c.Platform).forEach(function (s) {
                var b = el('button', 'impla-cw-choice');
                b.type = 'button';
                b.setAttribute('data-service', s.key);
                b.appendChild(el('strong', '', s.name));
                b.appendChild(el('span', '', s.note));
                box.appendChild(b);
            });
            return box;
        }

        function managePage() {
            return {
                title: conn.Kind === 'discord' ? 'Connected to Discord' : 'Connected through ' + conn.Label, lines: [], pairs: [], open: null,
                intro: conn.Kind === 'discord' ? 'Posts go up as “' + conn.Label + '”.' : 'Posts go to ' + conn.Label + ', which publishes them.',
                warn: conn.Kind === 'webhook' ? 'If your setup there is already turned on, a test may publish the sample for real.' : ''
            };
        }

        function show(to, focus) {
            step = to;
            var list = G.steps(service), at = list.indexOf(step);
            var g = step === 'manage' ? managePage() : G.guide(step, service, c.Platform);
            var stuck = step === 'choose' && !G.services(c.Platform).length;
            // Before a service is chosen the number of steps isn't known.
            progress.textContent = step === 'manage' || stuck ? '' : (step === 'choose' ? 'Step 1' : 'Step ' + (at + 1) + ' of ' + list.length);
            progress.hidden = !progress.textContent;
            title.textContent = g.title;
            body.textContent = '';
            if (g.intro) body.appendChild(rich(el('p'), g.intro));
            if (g.open) {
                var a = el('a', 'imp-btn imp-btn-secondary impla-cw-open', g.open.text);
                a.href = g.open.url;
                a.target = '_blank';
                a.rel = 'noopener';
                body.appendChild(a);
            }
            if (g.lines.length) {
                var ol = el('ol', 'impla-cw-lines');
                g.lines.forEach(function (t) { ol.appendChild(rich(el('li'), t)); });
                body.appendChild(ol);
            }
            if (g.pairs.length) {
                var dl = el('dl', 'impla-cw-pairs');
                dl.appendChild(el('dt', 'impla-cw-pairhead', 'Box in ' + G.serviceName(service)));
                dl.appendChild(el('dd', 'impla-cw-pairhead', 'What to put in it'));
                g.pairs.forEach(function (p) {
                    dl.appendChild(el('dt', '', p[0]));
                    dl.appendChild(el('dd', '', p[1]));
                });
                body.appendChild(dl);
            }
            if (step === 'choose' && !stuck) body.appendChild(choices());
            if (g.warn) body.appendChild(rich(el('p', 'impla-cw-warn'), g.warn));

            linkBox.hidden = step !== 'link';
            secretBox.hidden = !(step === 'test' && part('[data-fill="secret"]').textContent);
            Ui.say(okMsg, '');
            Ui.formError(form, '');
            var last = step === 'done' || step === 'finish';
            next.hidden = step === 'choose' || step === 'manage';
            next.textContent = step === 'link' ? 'Connect' : (last ? 'Done' : 'Next');
            // The test is the point of its step: Next leads only once one was sent.
            next.className = 'imp-btn ' + (step === 'test' && !tested ? 'imp-btn-secondary' : 'imp-btn-primary');
            act('test').hidden = !(step === 'test' || (step === 'manage' && conn.Kind === 'webhook'));
            act('test').className = 'imp-btn ' + (step === 'test' && !tested ? 'imp-btn-primary' : 'imp-btn-secondary');
            act('back').hidden = !(step === 'link' || step === 'post' || step === 'finish' || (step === 'choose' && conn));
            act('steps').hidden = !(step === 'manage' && known);
            act('change').hidden = step !== 'manage' || !G.services(c.Platform).length;
            act('disconnect').hidden = step !== 'manage';
            act('cancel').hidden = last;
            if (focus !== false) (step === 'link' ? url : title).focus({ preventScroll: true });
            form.scrollIntoView({ block: 'nearest' });
        }

        function run(b, label, route, data, done) {
            if (busyNow) return;
            busyNow = true;
            Ui.formError(form, '');
            Ui.say(okMsg, '');
            Ui.busy(b, true, label);
            o.post(route, data).then(function (r) { busyNow = false; Ui.busy(b, false); done(r); }, function (e) {
                busyNow = false;
                Ui.busy(b, false);
                Ui.formError(form, e.message);
            });
        }

        function connect() {
            var problem = G.linkProblem(service, url.value);
            if (problem) { Ui.formError(form, problem); url.focus(); return; }
            run(next, 'Connecting…', 'ImpPlanAjax/channelconnect', { url: url.value.trim() }, function (r) {
                url.value = '';
                o.settle(form);
                conn = { Kind: r.kind, Label: r.label };
                known = r.kind === 'webhook' ? service : '';
                tested = false;
                part('[data-fill="secret"]').textContent = r.signing_secret || '';
                o.onChange();
                show(r.kind === 'discord' ? 'done' : 'test');
            });
        }

        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (busyNow || next.hidden) return;
            if (step === 'link') { connect(); return; }
            var list = G.steps(service), at = list.indexOf(step);
            if (at === list.length - 1) o.close();
            else show(list[at + 1]);
        });
        form.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('button') : null;
            if (!b || busyNow) return;
            if (b.hasAttribute('data-service')) { service = b.getAttribute('data-service'); show('link'); return; }
            var name = b.getAttribute('data-act');
            if (name === 'test') {
                run(b, 'Sending…', 'ImpPlanAjax/channeltest', {}, function () {
                    tested = true;
                    if (step === 'test') show('test', false);
                    Ui.say(okMsg, 'Test sent. Look for it in ' + conn.Label + '.');
                    (step === 'test' ? next : b).focus();
                });
            } else if (name === 'disconnect') {
                run(b, 'Disconnecting…', 'ImpPlanAjax/channeldisconnect', {}, function () { o.settle(form); o.reload(); });
            } else if (name === 'back') {
                var list = G.steps(service);
                show(step === 'choose' ? 'manage' : list[list.indexOf(step) - 1]);
            } else if (name === 'steps') { service = known; show('test'); }
            else if (name === 'change') show('choose');
            else if (name === 'cancel') o.close();
        });

        show(step, false);
        o.watch(form);
        title.focus({ preventScroll: true });
        form.scrollIntoView({ block: 'nearest' });
    }

    root.ImpPlanConnect = { start: start };
})(typeof window === 'undefined' ? null : window);
