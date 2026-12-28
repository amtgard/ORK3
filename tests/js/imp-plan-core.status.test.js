const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-plan-core.js');
const ready = require('./fixtures/imp-plan-ready.json');

const keys = (t, s) => P.nextStatuses(t, s).map(x => x.key);
const CAPTION = 'Add a caption first.';
const IMAGE = 'Add the image, or tick "Our image is somewhere else".';

test('TYPES and STATUS mirror planner-design §4.1', () => {
  assert.deepEqual(Object.keys(P.TYPES), ['social', 'print', 'press', 'listing', 'newsletter', 'in_person', 'other']);
  assert.equal(P.TYPES.social.label, 'Social post');  assert.equal(P.TYPES.social.family, 'post');
  assert.equal(P.TYPES.newsletter.label, 'Newsletter / announcement');  assert.equal(P.TYPES.in_person.family, 'task');
  assert.deepEqual(Object.keys(P.STATUS), ['draft', 'awaiting_ok', 'ready', 'scheduled', 'posted', 'todo', 'in_progress', 'done', 'skipped']);
  assert.deepEqual(P.STATUS.awaiting_ok, { label: 'Waiting for OK', icon: 'fas fa-hourglass-half', family: 'post', open: true });
  assert.deepEqual(P.STATUS.posted, { label: 'Posted', icon: 'fas fa-check-double', family: 'post', open: false });
  assert.deepEqual(P.STATUS.in_progress, { label: 'In progress', icon: 'fas fa-bars-progress', family: 'task', open: true });
  assert.deepEqual(P.STATUS.skipped, { label: 'Skipped', icon: 'fas fa-forward', family: 'both', open: false });
  const open = Object.keys(P.STATUS).filter(k => P.STATUS[k].open);
  assert.deepEqual(open, ['draft', 'awaiting_ok', 'ready', 'scheduled', 'todo', 'in_progress']);
});

test('nextStatuses: Posted is offered only as a person\'s action, never automatic', () => { assert.ok(P.nextStatuses('social', 'ready').some(s => s.key === 'posted')); });

test('nextStatuses per type and status', () => {
  assert.deepEqual(keys('social', 'draft'), ['ready', 'posted', 'skipped']);
  assert.deepEqual(keys('social', 'awaiting_ok'), ['draft', 'posted', 'skipped']);
  assert.deepEqual(keys('social', 'ready'), ['scheduled', 'posted', 'draft', 'skipped']);
  assert.deepEqual(keys('social', 'scheduled'), ['posted', 'ready', 'draft', 'skipped']);
  assert.deepEqual(keys('social', 'posted'), []);         // leaving Posted is "Edit anyway" on the card
  assert.deepEqual(keys('social', 'skipped'), ['draft']);
  for (const t of ['print', 'press', 'listing', 'newsletter', 'in_person', 'other']) {
    assert.deepEqual(keys(t, 'todo'), ['in_progress', 'done', 'skipped'], t);
    assert.deepEqual(keys(t, 'in_progress'), ['done', 'todo', 'skipped'], t);
    assert.deepEqual(keys(t, 'done'), [], t);
    assert.deepEqual(keys(t, 'skipped'), ['todo'], t);
  }
  assert.deepEqual(keys('print', 'draft'), []);           // a status of the other family
  assert.deepEqual(keys('social', 'todo'), []);
  assert.deepEqual(keys('poster', 'todo'), []);
  for (const t of Object.keys(P.TYPES)) for (const s of Object.keys(P.STATUS)) assert.ok(!keys(t, s).includes('awaiting_ok'));
  assert.deepEqual(P.nextStatuses('social', 'draft')[0], { key: 'ready', label: 'Ready', icon: 'fas fa-circle-check' });
});

test('readyProblems: the shared fixture', () => { for (const c of ready) assert.deepEqual(P.readyProblems(c.input), c.expected, c.name); });

test('nextStep: one step at a time (mirrors ImpPlanItem::nextStep)', () => {
  const social = (status, input) => Object.assign({ Type: 'social', Status: status }, input);
  for (const c of ready) {
    const item = social('draft', { Caption: c.input.caption, ImageElsewhere: c.input.imageElsewhere, Channels: c.input.platforms.map(p => ({ Platform: p })),
      Assets: Array.from({ length: c.input.usableImages }, () => ({ Kind: 'image' })) });
    assert.equal(P.nextStep(item), c.expected.length === 0 ? 'ready' : (c.input.caption.trim() === '' ? 'caption' : 'image'), c.name);
  }
  assert.equal(P.nextStep(social('awaiting_ok')), 'ok');
  assert.equal(P.nextStep(social('scheduled')), 'post');
  assert.equal(P.nextStep({ Type: 'print', Status: 'todo' }), 'do');
  assert.equal(P.nextStep(social('posted')), '');
});

test('isPast: a day is past once it is over, a time once it has gone by', () => {
  const now = new Date(2026, 11, 25, 18, 30);
  assert.equal(P.localDate(now), '2026-12-25');
  assert.equal(P.isPast('2026-12-24', '', now), true);
  assert.equal(P.isPast('2026-12-25', '', now), false);
  assert.equal(P.isPast('2026-12-25', '18:00', now), true);
  assert.equal(P.isPast('2026-12-25', '19:00', now), false);
  assert.equal(P.isPast('2026-12-26', '01:00', now), false);
  assert.equal(P.isPast('bad', '01:00', now), false);
});

test('readyProblems: the item shape from ImpPlanItem::get', () => {
  const item = { Caption: 'Hi', ImageElsewhere: 0, Channels: [{ Platform: 'instagram' }, { Platform: 'discord' }],
    Assets: [{ Kind: 'image', Blocked: true, Gone: false }, { Kind: 'pdf', Blocked: false, Gone: false }] };
  assert.deepEqual(P.readyProblems(item), [IMAGE]);
  assert.deepEqual(P.readyProblems(Object.assign({}, item, { Assets: [{ Kind: 'image', Blocked: false, Gone: false }] })), []);
  assert.deepEqual(P.readyProblems(Object.assign({}, item, { Assets: [{ Kind: 'image', Blocked: false, Gone: true }] })), [IMAGE]);
  assert.deepEqual(P.readyProblems(Object.assign({}, item, { ImageElsewhere: 1 })), []);
  assert.deepEqual(P.readyProblems(Object.assign({}, item, { Caption: '  ', Channels: [] })), [CAPTION]);
  assert.deepEqual(P.readyProblems(null), [CAPTION]);
});

const chicago = (extra) => Object.assign({ Type: 'social', Title: 'Spring War', Status: 'ready', Date: '2026-12-10', HasTime: true, Time: '19:00', Tz: 'America/Chicago' }, extra || {});

test('chipLabel: 12-hour time or "any time", the full title, and a tip with the status', () => {
  assert.deepEqual(P.chipLabel(chicago()), { time: '7:00 PM', title: 'Spring War', tip: 'Spring War · 7:00 PM · Ready' });
  assert.equal(P.chipLabel(chicago({ Time: '00:05' })).time, '12:05 AM');
  assert.equal(P.chipLabel(chicago({ Time: '12:00' })).time, '12:00 PM');
  assert.equal(P.chipLabel(chicago({ Time: '09:30' })).time, '9:30 AM');
  assert.deepEqual(P.chipLabel(chicago({ HasTime: 0, Time: '', Status: 'draft', PastDue: true })),
    { time: 'any time', title: 'Spring War', tip: 'Spring War · any time · Draft · Past due' });
  assert.deepEqual(P.chipLabel({ Private: true, Date: '2026-12-10', Token: 'k1' }), { time: '', title: 'Private item', tip: 'Private item' });
});

test('fmtWhen', () => {
  assert.equal(P.fmtWhen('2026-03-05', '19:00'), 'Thu, Mar 5 · 7:00 PM');
  assert.equal(P.fmtWhen('2026-03-05', ''), 'Thu, Mar 5');
  assert.equal(P.fmtWhen('2026-12-27', '08:15'), 'Sun, Dec 27 · 8:15 AM');
  assert.equal(P.fmtWhen('bad', '19:00'), '');
});

test('zoneNote: same zone or same offset is \'\'; Chicago seen from New York is CST (CDT in summer)', () => {
  assert.equal(P.zoneNote('America/Chicago', 'America/Chicago', '2026-12-10', '19:00'), '');
  assert.equal(P.zoneNote('America/Chicago', 'America/New_York', '2026-12-10', '19:00'), 'CST');
  assert.equal(P.zoneNote('America/Chicago', 'America/New_York', '2026-07-04', '19:00'), 'CDT');
  assert.equal(P.zoneNote('America/Chicago', 'US/Central', '2026-12-10', '19:00'), '');
  assert.equal(P.zoneNote('America/Chicago', 'America/New_York', '2026-12-10', ''), '');   // untimed: no zone to note
  assert.equal(P.zoneNote('', 'America/New_York', '2026-12-10', '19:00'), '');
  assert.equal(P.zoneNote('Not/AZone', 'America/New_York', '2026-12-10', '19:00'), '');
  assert.equal(P.zoneNote('America/Chicago', 'America/New_York', 'bad', '19:00'), '');
});
