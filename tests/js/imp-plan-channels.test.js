'use strict';
/*
 * ImpPlanChannelsCore (imp-plan-channels.js, Task 66): the manager's starter
 * tick-list, prefilled once from the brand's own handles (spec R32: Brand
 * handles and Planner channels stay two lists; the prefill is one-way).
 *
 * ImpPlanCampaignCore (imp-plan-campaign.js): the campaign pages' pure
 * helpers. They are pinned here because Task 66 owns one node test file.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-plan-channels.js');
const K = require('../../orkui/template/revised-frontend/script/imp/imp-plan-campaign.js');

const STARTERS = ['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'];

test('starter rows are prefilled from the brand\'s own handles, once, never from an ancestor', () => {
    const rows = C.startersFromBrand({words: {handles: [{platform: 'instagram', handle: 'ambientforest', url: 'https://www.instagram.com/ambientforest'}], alsoTag: [{platform: 'x', handle: 'kingdom'}]}}, ['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok']);
    assert.deepEqual(rows.find(r => r.platform === 'instagram'), {platform: 'instagram', name: '@ambientforest', link: 'https://www.instagram.com/ambientforest', ticked: true});
    assert.equal(rows.find(r => r.platform === 'x').ticked, false);
    assert.equal(C.startersFromBrand(null, ['instagram'])[0].ticked, false);
});

test('one row per starter, in the starters\' order, unticked and empty without a brand handle', () => {
    const rows = C.startersFromBrand({words: {handles: []}}, STARTERS);
    assert.deepEqual(rows.map(r => r.platform), STARTERS);
    rows.forEach(r => assert.deepEqual(r, {platform: r.platform, name: '', link: '', ticked: false}));
    assert.deepEqual(C.startersFromBrand(undefined, []), []);
    assert.deepEqual(C.startersFromBrand({}, ['tiktok']), [{platform: 'tiktok', name: '', link: '', ticked: false}]);
});

test('a facebook handle prefills the Facebook page row, never the group', () => {
    const rows = C.startersFromBrand({words: {handles: [{platform: 'facebook', handle: 'AmbientForestPark', url: 'https://www.facebook.com/AmbientForestPark'}]}}, STARTERS);
    assert.deepEqual(rows.find(r => r.platform === 'facebook_page'), {platform: 'facebook_page', name: '@AmbientForestPark', link: 'https://www.facebook.com/AmbientForestPark', ticked: true});
    assert.equal(rows.find(r => r.platform === 'facebook_group').ticked, false);
});

test('handles: a leading @ is not doubled; Discord keeps its name bare; only http(s) links are kept; the first handle per platform wins', () => {
    const rows = C.startersFromBrand({words: {handles: [
        {platform: 'x', handle: '@ambient', url: 'javascript:alert(1)'},
        {platform: 'x', handle: 'second', url: 'https://x.com/second'},
        {platform: 'discord', handle: 'Ambient Forest', url: 'https://discord.gg/abc'},
        {platform: 'tiktok', handle: '', url: 'https://www.tiktok.com/@ambient'},
        {platform: 'youtube', handle: 'notastarter', url: 'https://youtube.com/@x'}
    ]}}, STARTERS);
    assert.deepEqual(rows.find(r => r.platform === 'x'), {platform: 'x', name: '@ambient', link: '', ticked: true});
    assert.deepEqual(rows.find(r => r.platform === 'discord'), {platform: 'discord', name: 'Ambient Forest', link: 'https://discord.gg/abc', ticked: true});
    assert.deepEqual(rows.find(r => r.platform === 'tiktok'), {platform: 'tiktok', name: '', link: 'https://www.tiktok.com/@ambient', ticked: true});
    assert.equal(rows.length, STARTERS.length, 'a handle on a platform that is not a starter adds no row');
});

test('starterRows: only ticked rows are sent, trimmed, in the shape channelstarters takes', () => {
    const out = C.starterRows([
        {platform: 'instagram', name: '  @ambient ', link: ' https://www.instagram.com/ambient ', ticked: true},
        {platform: 'x', name: 'X', link: '', ticked: false},
        {platform: 'discord', name: '', link: '', ticked: true}
    ]);
    assert.deepEqual(out, [
        {Platform: 'instagram', Name: '@ambient', Link: 'https://www.instagram.com/ambient'},
        {Platform: 'discord', Name: '', Link: ''}
    ]);
    assert.deepEqual(C.starterRows(null), []);
});

test('channelError: the lib\'s own words, checked before a request', () => {
    assert.equal(C.channelError({Name: ' ', Platform: 'instagram'}), 'Give the channel a name.');
    assert.equal(C.channelError({Name: 'Park group', Platform: ''}), 'Choose a platform.');
    assert.equal(C.channelError({Name: 'Park group', Platform: 'instagram', CadencePerWeek: '22'}), 'Choose 0 to 21 posts a week.');
    assert.equal(C.channelError({Name: 'Park group', Platform: 'instagram', CadencePerWeek: '2.5'}), 'Choose 0 to 21 posts a week.');
    assert.equal(C.channelError({Name: 'Park group', Platform: 'instagram', CadencePerWeek: ''}), '');
    assert.equal(C.channelError({Name: 'Park group', Platform: 'instagram', CadencePerWeek: '3'}), '');
});

test('the password sentence is the spec\'s, exactly', () => {
    assert.equal(C.NEVER_PASSWORD, 'The ORK never posts for you and never needs your account password.');
});

// ---------------------------------------------------------------------------
// ImpPlanCampaignCore
// ---------------------------------------------------------------------------

test('countsLine reads "12 planned · 7 posted · 1 skipped"', () => {
    assert.equal(K.countsLine({Planned: 12, Posted: 7, Skipped: 1, Open: 4}), '12 planned · 7 posted · 1 skipped');
    assert.equal(K.countsLine(null), '0 planned · 0 posted · 0 skipped');
});

test('swatches: the brand palette first, then the defaults, no duplicates, and the current color is always offered', () => {
    const brand = {palette: [{hex: '#2E5E1F', name: 'Forest', role: 'primary'}, {hex: '#14285a', name: 'Navy'}, {hex: 'nope'}]};
    const s = K.swatches(brand, ['#14285a', '#c53030'], '#123456');
    assert.deepEqual(s.map(x => x.hex), ['#2e5e1f', '#14285a', '#c53030', '#123456']);
    assert.deepEqual(s.map(x => x.brand), [true, true, false, false]);
    assert.deepEqual(K.swatches(null, ['#14285a'], '#14285A').map(x => x.hex), ['#14285a']);
});

test('timelinePos: a date\'s place in the range as a percent, clamped; a one-day range is the middle', () => {
    assert.equal(K.timelinePos('2027-04-01', '2027-04-11', '2027-04-01'), 0);
    assert.equal(K.timelinePos('2027-04-01', '2027-04-11', '2027-04-06'), 50);
    assert.equal(K.timelinePos('2027-04-01', '2027-04-11', '2027-04-11'), 100);
    assert.equal(K.timelinePos('2027-04-01', '2027-04-11', '2027-05-01'), 100);
    assert.equal(K.timelinePos('2027-04-01', '2027-04-01', '2027-04-01'), 50);
    assert.equal(K.timelinePos('bad', '2027-04-01', '2027-04-01'), null);
});

test('hashtagsFrom: space- or comma-separated, # optional, duplicates dropped', () => {
    assert.deepEqual(K.hashtagsFrom('#SpringWar, amtgard  #amtgard park_day'), ['SpringWar', 'amtgard', 'park_day']);
    assert.deepEqual(K.hashtagsFrom(''), []);
});

test('campaignError matches the lib before a request', () => {
    assert.equal(K.campaignError({Name: '', StartDate: '2027-04-01', EndDate: '2027-04-30'}), 'Give the campaign a name.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '', EndDate: '2027-04-30'}), 'Choose a start date.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '2027-04-01', EndDate: '2027-02-30'}), 'Choose an end date.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '2027-04-30', EndDate: '2027-04-01'}), 'The end date must be on or after the start date.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '2027-01-01', EndDate: '2028-01-03'}), 'A campaign can run for a year at most.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '2027-04-01', EndDate: '2027-04-30', Color: 'red'}), 'Choose a color.');
    assert.equal(K.campaignError({Name: 'Spring', StartDate: '2027-04-01', EndDate: '2027-04-30', Color: '#c53030'}), '');
});
