const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const SRC = path.join(__dirname, '../../orkui/template/revised-frontend/script/imp/imp-plan-core.js');
const P = require(SRC);

function chip(date, title, extra) {
  return Object.assign({ ItemId: 0, Type: 'social', Title: title, Status: 'draft', Date: date, HasTime: false, Time: '', Tz: 'America/Chicago' }, extra || {});
}
function fiveChipsOn(date) {
  return ['Echo', 'Delta', 'Charlie', 'Bravo', 'Alpha'].map((t, i) => chip(date, t, { ItemId: i + 1 }));
}

test('module surface: every export of planner-design §8.2', () => {
  for (const k of ['PLATFORMS', 'TYPES', 'STATUS', 'WEEK_START', 'parseDate', 'fmtDate', 'addDays', 'diffDays', 'weekdayOf',
    'weekStart', 'monthStart', 'monthGrid', 'weekDays', 'placeChips', 'sortChips', 'chipLabel', 'fmtWhen', 'zoneNote',
    'isPastDue', 'captionCount', 'captionWarnings', 'insertAt', 'insertChoices', 'hashtagLine', 'readyProblems',
    'nextStatuses', 'offsetLabel', 'gaps', 'occurrences', 'resolveChannels', 'sizesNeeded', 'moveTarget', 'csvSafe']) {
    assert.ok(k in P, k);
  }
  assert.equal(P.WEEK_START, 0);
});

test('the source never reads the clock or the DOM', () => {
  const src = fs.readFileSync(SRC, 'utf8');
  assert.ok(!/Date\.now\s*\(/.test(src), 'Date.now');
  assert.ok(!/new Date\s*\(\s*\)/.test(src), 'new Date()');
  assert.ok(!/\bdocument\./.test(src), 'document');
});

test('PLATFORMS is one JSON literal between the markers, equal to the export', () => {
  const src = fs.readFileSync(SRC, 'utf8');
  const m = src.match(/\/\* PLATFORMS:BEGIN \*\/([\s\S]*?)\/\* PLATFORMS:END \*\//);
  assert.ok(m, 'markers present');
  const json = JSON.parse(m[1]);
  assert.deepEqual(json, P.PLATFORMS);
  assert.deepEqual(Object.keys(json), ['facebook_page', 'facebook_group', 'instagram', 'x', 'bluesky', 'threads', 'tiktok',
    'discord', 'youtube', 'website', 'newsletter', 'meetup', 'other']);
  assert.deepEqual(json.instagram, { label: 'Instagram', icon: 'fab fa-instagram', limit: 2200, fold: 125, hashtag_max: 30,
    needs_image: true, default_size: 'ig_portrait', feed: true, story: true, link_hint: true });
  assert.deepEqual(json.newsletter, { label: 'Newsletter / email list', icon: 'fas fa-envelope', limit: 0, fold: 0, hashtag_max: 0,
    needs_image: false, default_size: '', feed: false, story: false, link_hint: false });
  assert.equal(json.x.limit, 280);  assert.equal(json.bluesky.limit, 300);  assert.equal(json.threads.limit, 500);
  assert.equal(json.discord.limit, 2000);  assert.equal(json.youtube.limit, 5000);  assert.equal(json.tiktok.default_size, 'story');
  assert.equal(json.facebook_group.story, false);  assert.equal(json.facebook_page.story, true);
  for (const k of Object.keys(json)) assert.equal(json[k].link_hint, k === 'instagram', k);
});

test('parseDate / fmtDate: strict calendar dates', () => {
  assert.deepEqual(P.parseDate('2026-12-07'), { y: 2026, m: 12, d: 7 });
  assert.deepEqual(P.parseDate('2028-02-29'), { y: 2028, m: 2, d: 29 });
  assert.equal(P.parseDate('2027-02-29'), null);
  assert.equal(P.parseDate('2100-02-29'), null);
  assert.deepEqual(P.parseDate('2000-02-29'), { y: 2000, m: 2, d: 29 });
  assert.equal(P.parseDate('2026-13-01'), null);
  assert.equal(P.parseDate('2026-04-31'), null);
  assert.equal(P.parseDate('2026-1-5'), null);
  assert.equal(P.parseDate('2026-12-07 10:00:00'), null);
  assert.equal(P.parseDate(''), null);
  assert.equal(P.parseDate(null), null);
  assert.equal(P.fmtDate({ y: 2026, m: 3, d: 5 }), '2026-03-05');
  assert.equal(P.fmtDate({ y: 987, m: 1, d: 1 }), '0987-01-01');
});

test('addDays crosses a leap day and a year end without zone drift', () => {
  assert.equal(P.addDays('2028-02-28', 2), '2028-03-01');
  assert.equal(P.addDays('2028-02-28', 1), '2028-02-29');
  assert.equal(P.addDays('2027-02-28', 1), '2027-03-01');
  assert.equal(P.addDays('2026-12-31', 1), '2027-01-01');
  assert.equal(P.addDays('2027-01-01', -1), '2026-12-31');
  assert.equal(P.addDays('2026-03-08', 1), '2026-03-09');      // US spring-forward day
  assert.equal(P.addDays('2026-11-01', 1), '2026-11-02');      // US fall-back day
  assert.equal(P.addDays('2026-12-07', 0), '2026-12-07');
  assert.equal(P.addDays('2026-12-07', 366), '2027-12-08');
  assert.equal(P.addDays('nope', 1), '');
});

test('diffDays is b minus a, in whole days', () => {
  assert.equal(P.diffDays('2026-12-07', '2026-12-14'), 7);
  assert.equal(P.diffDays('2026-12-14', '2026-12-07'), -7);
  assert.equal(P.diffDays('2028-02-28', '2028-03-01'), 2);
  assert.equal(P.diffDays('2026-12-31', '2027-01-01'), 1);
  assert.equal(P.diffDays('2026-03-01', '2026-04-01'), 31);
  assert.ok(Number.isNaN(P.diffDays('bad', '2026-01-01')));
});

test('weekdayOf (0 = Sunday), weekStart and monthStart', () => {
  assert.equal(P.weekdayOf('2026-12-07'), 1);   // Monday
  assert.equal(P.weekdayOf('2026-11-29'), 0);   // Sunday
  assert.equal(P.weekdayOf('1970-01-01'), 4);   // Thursday
  assert.equal(P.weekdayOf('2000-02-29'), 2);   // Tuesday
  assert.equal(P.weekStart('2026-12-07'), '2026-12-06');
  assert.equal(P.weekStart('2026-12-06'), '2026-12-06');
  assert.equal(P.weekStart('2027-01-02'), '2026-12-27');   // across the year end
  assert.equal(P.weekStart('2028-03-02'), '2028-02-27');   // across a leap day
  assert.equal(P.monthStart('2026-12-07'), '2026-12-01');
  assert.equal(P.monthStart('2028-02-29'), '2028-02-01');
  assert.equal(P.weekStart('x'), '');  assert.equal(P.monthStart('x'), '');
});

test('monthGrid is 6 weeks starting Sunday with in-month flags', () => {
  const g = P.monthGrid('2026-12-07');  assert.equal(g.weeks.length, 6);  assert.equal(g.from, '2026-11-29');
  assert.equal(g.weeks[0][0].inMonth, false);  assert.equal(g.weeks[0][2].inMonth, true);
  assert.equal(g.weeks[0][2].date, '2026-12-01');
  assert.equal(g.to, '2027-01-09');
  for (const w of g.weeks) assert.equal(w.length, 7);
  assert.equal(g.weeks[5][6].date, '2027-01-09');
  assert.equal(g.weeks[4][4].date, '2026-12-31');  assert.equal(g.weeks[4][4].inMonth, true);
  assert.equal(g.weeks[4][5].inMonth, false);
  // A month that starts on a Sunday still begins on its first day.
  const f = P.monthGrid('2026-02-14');
  assert.equal(f.from, '2026-02-01');  assert.equal(f.weeks[0][0].inMonth, true);
  assert.equal(f.to, '2026-03-14');
  // A leap February.
  const l = P.monthGrid('2028-02-10');
  assert.equal(l.from, '2028-01-30');
  assert.equal(l.weeks.flat().filter(c => c.inMonth).length, 29);
});

test('weekDays: seven dates from the Sunday', () => {
  assert.deepEqual(P.weekDays('2026-12-31'), ['2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02']);
  assert.deepEqual(P.weekDays('bad'), []);
});

test('placeChips shows three chips then "+N more"', () => {
  const r = P.placeChips(fiveChipsOn('2026-12-10'), [], [], P.monthGrid('2026-12-01'));
  assert.equal(r.byDay['2026-12-10'].chips.length, 3);
  assert.equal(r.byDay['2026-12-10'].more, 2);
  assert.deepEqual(r.byDay['2026-12-10'].chips.map(c => c.Title), ['Alpha', 'Bravo', 'Charlie']);
});

test('placeChips: every grid day has an entry; chips outside the grid are dropped; exactly three shows no "more"', () => {
  const g = P.monthGrid('2026-12-01');
  const chips = [chip('2026-12-01', 'A'), chip('2026-12-01', 'B'), chip('2026-12-01', 'C'), chip('2027-03-01', 'Far away'), chip('2026-11-29', 'Spill')];
  const r = P.placeChips(chips, [], [], g);
  assert.equal(Object.keys(r.byDay).length, 42);
  assert.deepEqual(r.byDay['2026-12-01'], { chips: r.byDay['2026-12-01'].chips, more: 0 });
  assert.equal(r.byDay['2026-12-01'].chips.length, 3);
  assert.equal(r.byDay['2026-11-29'].chips.length, 1);
  assert.deepEqual(r.byDay['2026-12-02'], { chips: [], more: 0 });
  assert.deepEqual(r.eventBars, []);  assert.deepEqual(r.bandBars, []);
});

test('placeChips: an event bar is split across weeks and clipped to the grid', () => {
  const g = P.monthGrid('2026-12-01');   // 2026-11-29 .. 2027-01-09
  const ev = [{ DetailId: 9, Name: 'Midreign', Start: '2026-12-11 10:00:00', End: '2026-12-14 16:00:00' }];
  const r = P.placeChips([], ev, [], g);
  assert.deepEqual(r.eventBars, [
    { detailId: 9, row: 0, startCol: 5, span: 2, week: 1, clipStart: false, clipEnd: true },
    { detailId: 9, row: 0, startCol: 0, span: 2, week: 2, clipStart: true, clipEnd: false }
  ]);
  const edge = P.placeChips([], [{ DetailId: 3, Start: '2026-11-20', End: '2026-11-30' }, { DetailId: 4, Start: '2027-01-08', End: '2027-01-20' }], [], g);
  assert.deepEqual(edge.eventBars, [
    { detailId: 3, row: 0, startCol: 0, span: 2, week: 0, clipStart: true, clipEnd: false },
    { detailId: 4, row: 0, startCol: 5, span: 2, week: 5, clipStart: false, clipEnd: true }
  ]);
  const out = P.placeChips([], [{ DetailId: 5, Start: '2027-02-01', End: '2027-02-02' }], [], g);
  assert.deepEqual(out.eventBars, []);
});

test('placeChips: overlapping events stack in rows; a one-day event has span 1; End before Start counts as one day', () => {
  const g = P.monthGrid('2026-12-01');
  const ev = [
    { DetailId: 1, Start: '2026-12-07', End: '2026-12-09' },
    { DetailId: 2, Start: '2026-12-08', End: '2026-12-08' },
    { DetailId: 3, Start: '2026-12-10', End: '2026-12-05' }
  ];
  const r = P.placeChips([], ev, [], g);
  assert.deepEqual(r.eventBars, [
    { detailId: 1, row: 0, startCol: 1, span: 3, week: 1, clipStart: false, clipEnd: false },
    { detailId: 2, row: 1, startCol: 2, span: 1, week: 1, clipStart: false, clipEnd: false },
    { detailId: 3, row: 0, startCol: 4, span: 1, week: 1, clipStart: false, clipEnd: false }
  ]);
});

test('placeChips: campaign band bars use their own rows', () => {
  const g = P.monthGrid('2026-12-01');
  const bands = [
    { CampaignId: 4, Name: 'Winter recruiting', Color: '#336699', StartDate: '2026-12-01', EndDate: '2026-12-15' },
    { CampaignId: 6, Name: 'Midreign push', Color: '#993366', StartDate: '2026-12-12', EndDate: '2026-12-13' }
  ];
  const r = P.placeChips([], [{ DetailId: 1, Start: '2026-12-01', End: '2026-12-01' }], bands, g);
  assert.deepEqual(r.bandBars, [
    { campaignId: 4, row: 0, startCol: 2, span: 5, week: 0, clipStart: false, clipEnd: true },
    { campaignId: 4, row: 0, startCol: 0, span: 7, week: 1, clipStart: true, clipEnd: true },
    { campaignId: 6, row: 1, startCol: 6, span: 1, week: 1, clipStart: false, clipEnd: true },
    { campaignId: 4, row: 0, startCol: 0, span: 3, week: 2, clipStart: true, clipEnd: false },
    { campaignId: 6, row: 1, startCol: 0, span: 1, week: 2, clipStart: true, clipEnd: false }
  ]);
  assert.equal(r.eventBars[0].row, 0);
});

test('placeChips works on a one-week grid built from weekDays', () => {
  const days = P.weekDays('2026-12-10');
  const grid = { from: days[0], to: days[6], weeks: [days.map(d => ({ date: d, inMonth: true }))] };
  const r = P.placeChips(fiveChipsOn('2026-12-10'), [{ DetailId: 2, Start: '2026-12-05', End: '2026-12-08' }], [], grid);
  assert.equal(Object.keys(r.byDay).length, 7);
  assert.equal(r.byDay['2026-12-10'].more, 2);
  assert.deepEqual(r.eventBars, [{ detailId: 2, row: 0, startCol: 0, span: 3, week: 0, clipStart: true, clipEnd: false }]);
});

test('sortChips: untimed first by title, then by time, never mutating the input', () => {
  const input = [
    chip('2026-12-10', 'Late post', { HasTime: true, Time: '19:00', ItemId: 1 }),
    chip('2026-12-10', 'zebra', { ItemId: 2 }),
    chip('2026-12-10', 'Morning', { HasTime: 1, Time: '08:30', ItemId: 3 }),
    chip('2026-12-10', 'Apple', { ItemId: 4 }),
    chip('2026-12-10', 'Also 19:00', { HasTime: '1', Time: '19:00', ItemId: 5 })
  ];
  const copy = input.slice();
  assert.deepEqual(P.sortChips(input).map(c => c.ItemId), [4, 2, 3, 5, 1]);
  assert.deepEqual(input, copy);
});

test('moveTarget keeps the time and shifts by the drop distance; locked chips do not move', () => {
  assert.deepEqual(P.moveTarget('2026-12-10', '2026-12-17', chip('2026-12-10', 'T', { HasTime: true, Time: '19:00' })), { date: '2026-12-17', time: '19:00' });
  assert.deepEqual(P.moveTarget('2026-12-10', '2026-12-08', chip('2026-12-10', 'T')), { date: '2026-12-08', time: '' });
  assert.deepEqual(P.moveTarget('2026-12-31', '2027-01-02', chip('2026-12-31', 'T', { Status: 'todo', Type: 'print' })), { date: '2027-01-02', time: '' });
  assert.equal(P.moveTarget('2026-12-10', '2026-12-17', chip('2026-12-10', 'T', { Status: 'posted' })), null);
  assert.equal(P.moveTarget('2026-12-10', '2026-12-17', chip('2026-12-10', 'T', { Status: 'done', Type: 'print' })), null);
  assert.equal(P.moveTarget('2026-12-10', 'bad', chip('2026-12-10', 'T')), null);
});
