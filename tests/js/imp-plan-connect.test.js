'use strict';
/* ImpPlanConnectGuide (imp-plan-connect.js): the Connect wizard's steps and words. */
const test = require('node:test');
const assert = require('node:assert/strict');
const G = require('../../orkui/template/revised-frontend/script/imp/imp-plan-connect.js');

const PLATFORMS = ['facebook_page', 'instagram', 'x', 'bluesky', 'threads', 'tiktok', 'discord', 'youtube', 'website', 'newsletter', 'meetup', 'other'];

test('Discord is offered first, and only for a Discord channel; a Facebook group has nothing to offer', () => {
    assert.deepEqual(G.services('discord').map(s => s.key), ['discord', 'zapier', 'make']);
    assert.deepEqual(G.services('instagram').map(s => s.key), ['zapier', 'make']);
    assert.deepEqual(G.services('facebook_group'), []);
    assert.match(G.guide('choose', '', 'facebook_group').intro, /Post now/);
});

test('every platform has every step with every service it offers', () => {
    PLATFORMS.concat('constructor').forEach(p => G.services(p).forEach(s => G.steps(s.key).forEach(step => {
        const g = G.guide(step, s.key, p);
        assert.ok(g.title, `${p} ${s.key} ${step}`);
        if (step !== 'choose') assert.ok(g.lines.length >= 2, `${p} ${s.key} ${step}`);
        const text = JSON.stringify(g);
        assert.doesNotMatch(text, /undefined|null\W*then/, `${p} ${s.key} ${step}`);
        g.lines.concat(g.intro || '', g.warn).forEach(t => assert.equal(t.split('**').length % 2, 1, 'bold is closed: ' + t));
    })));
});

test('the posting step names the app and action, maps image and caption, and warns that a test publishes', () => {
    const z = G.guide('post', 'zapier', 'instagram'), m = G.guide('post', 'make', 'facebook_page');
    assert.match(z.lines[0], /\*\*Instagram for Business\*\*, then \*\*Publish Photo\(s\)\*\*/);
    // Facebook hides an Instagram account that isn't linked and ticked; the list is then just empty.
    ['full control', 'tick both the page and the Instagram account', 'isn’t in the list'].forEach(s => assert.ok(z.lines.join(' ').includes(s), s));
    assert.match(m.lines.join(' '), /full control of the page.*tick the page/);
    assert.match(z.lines[z.lines.length - 1], /^Fill in its boxes/);
    assert.match(z.lines[1], /Business account/);
    assert.match(m.lines[0], /\*\*Facebook Pages\*\*, then \*\*Create a Post with Photos\*\*/);
    assert.deepEqual(z.pairs.slice(1, 3).map(p => p[1]), ['image: url', 'post: caption']);
    assert.match(z.warn, /for real/);
    assert.match(G.guide('choose', '', 'youtube').warn, /videos/);
});

test('linkProblem catches the wrong service and leaves unknown hosts to the server', () => {
    const zap = 'https://hooks.zapier.com/hooks/catch/1/2/', make = 'https://hook.eu1.make.com/abc', disc = 'https://discord.com/api/webhooks/1/a';
    assert.equal(G.linkProblem('zapier', ' ' + zap + ' '), '');
    assert.equal(G.linkProblem('make', make), '');
    assert.equal(G.linkProblem('discord', disc), '');
    assert.match(G.linkProblem('make', zap), /Zapier link/);
    assert.match(G.linkProblem('zapier', disc), /Discord link/);
    assert.match(G.linkProblem('zapier', ''), /Paste/);
    assert.match(G.linkProblem('zapier', 'hooks.zapier.com/x'), /https/);
    assert.equal(G.linkProblem('zapier', 'https://hooks.example.org/x'), '');
});
