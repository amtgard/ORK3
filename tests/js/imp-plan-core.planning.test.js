const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-plan-core.js');
const occ = require('./fixtures/imp-plan-occurrences.json');

test('occurrences: the shared fixture', () => { for (const c of occ) assert.deepEqual(P.occurrences(c.input.rule, c.input.from, c.input.to), c.expected, c.name); });

test('occurrences: a missing rule is empty', () => {
  assert.deepEqual(P.occurrences(null, '2026-12-01', '2026-12-31'), []);
  assert.deepEqual(P.occurrences({ Rule: 'monthly_day', MonthDay: 32 }, '2026-12-01', '2026-12-31'), []);
  assert.deepEqual(P.occurrences({ Rule: 'monthly_weekday', Weekday: 6, WeekOfMonth: 6 }, '2026-12-01', '2026-12-31'), []);
});

test('sizesNeeded: the item\'s own size first, then each channel\'s default, distinct', () => {
  const ch = [
    { Platform: 'instagram', DefaultSize: 'ig_portrait' }, { Platform: 'x', DefaultSize: 'landscape' },
    { Platform: 'facebook_page', DefaultSize: 'ig_portrait' }, { Platform: 'discord', DefaultSize: '' }
  ];
  assert.deepEqual(P.sizesNeeded(ch, ''), ['ig_portrait', 'landscape']);
  assert.deepEqual(P.sizesNeeded(ch, 'story'), ['story', 'ig_portrait', 'landscape']);
  assert.deepEqual(P.sizesNeeded(ch, 'landscape'), ['landscape', 'ig_portrait']);
  assert.deepEqual(P.sizesNeeded([{ Platform: 'tiktok' }], ''), ['story']);          // no DefaultSize on the row: the platform's
  assert.deepEqual(P.sizesNeeded([], ''), []);
  assert.deepEqual(P.sizesNeeded(null, 'fb_event'), ['fb_event']);
});
