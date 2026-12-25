const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-plan-core.js');
const occ = require('./fixtures/imp-plan-occurrences.json');

test('offsetLabel', () => {
  assert.equal(P.offsetLabel(-56), '8 weeks before');
  assert.equal(P.offsetLabel(-10), '10 days before');
  assert.equal(P.offsetLabel(-1), '1 day before');
  assert.equal(P.offsetLabel(0), 'Day of');
  assert.equal(P.offsetLabel(2), '2 days after');
  assert.equal(P.offsetLabel(7), '1 week after');
  assert.equal(P.offsetLabel(-7), '1 week before');
  assert.equal(P.offsetLabel(-14), '2 weeks before');
  assert.equal(P.offsetLabel(1), '1 day after');
  assert.equal(P.offsetLabel(21), '3 weeks after');
  assert.equal(P.offsetLabel(-2), '2 days before');
});

test('gaps: runs of at least min empty days inside the range', () => {
  assert.deepEqual(P.gaps('2026-12-01', '2026-12-31', ['2026-12-05', '2026-12-20', '2026-12-20', '2027-01-05'], 7), [
    { from: '2026-12-06', to: '2026-12-19', days: 14 },
    { from: '2026-12-21', to: '2026-12-31', days: 11 }
  ]);
  assert.deepEqual(P.gaps('2026-12-01', '2026-12-31', []), [{ from: '2026-12-01', to: '2026-12-31', days: 31 }]);   // min defaults to 7
  assert.deepEqual(P.gaps('2026-12-01', '2026-12-09', ['2026-12-09', '2026-12-01']), [{ from: '2026-12-02', to: '2026-12-08', days: 7 }]);
  assert.deepEqual(P.gaps('2026-12-01', '2026-12-09', ['2026-12-01', '2026-12-09'], 8), []);
  assert.deepEqual(P.gaps('2026-12-01', '2026-12-05', []), []);
  assert.deepEqual(P.gaps('2028-02-20', '2028-03-05', ['2028-02-20']), [{ from: '2028-02-21', to: '2028-03-05', days: 14 }]);
  assert.deepEqual(P.gaps('2026-12-31', '2026-12-01', []), []);
  assert.deepEqual(P.gaps('bad', '2026-12-01', []), []);
});

test('occurrences: the shared fixture', () => { for (const c of occ) assert.deepEqual(P.occurrences(c.input.rule, c.input.from, c.input.to), c.expected, c.name); });

test('occurrences: a missing rule is empty', () => {
  assert.deepEqual(P.occurrences(null, '2026-12-01', '2026-12-31'), []);
  assert.deepEqual(P.occurrences({ Rule: 'monthly_day', MonthDay: 32 }, '2026-12-01', '2026-12-31'), []);
  assert.deepEqual(P.occurrences({ Rule: 'monthly_weekday', Weekday: 6, WeekOfMonth: 6 }, '2026-12-01', '2026-12-31'), []);
});

const CH = [
  { ChannelId: 1, Name: 'Instagram', Platform: 'instagram' },
  { ChannelId: 2, Name: 'Discord', Platform: 'discord' },
  { ChannelId: 3, Name: 'FB group', Platform: 'facebook_group' },
  { ChannelId: 4, Name: 'TikTok', Platform: 'tiktok' },
  { ChannelId: '5', Name: 'Site', Platform: 'website' },
  { ChannelId: 6, Name: 'FB page', Platform: 'facebook_page' }
];

test('resolveChannels: template hints to channel ids, in channel order', () => {
  assert.deepEqual(P.resolveChannels('feed', CH), [1, 3, 6]);
  assert.deepEqual(P.resolveChannels('story', CH), [1, 4, 6]);
  assert.deepEqual(P.resolveChannels('discord', CH), [2]);
  assert.deepEqual(P.resolveChannels('group', CH), [3]);
  assert.deepEqual(P.resolveChannels('feed+discord', CH), [1, 2, 3, 6]);
  assert.deepEqual(P.resolveChannels('feed+story', CH), [1, 3, 4, 6]);
  assert.deepEqual(P.resolveChannels('none', CH), []);
  assert.deepEqual(P.resolveChannels('', CH), []);
  assert.deepEqual(P.resolveChannels('feed', []), []);
  assert.deepEqual(P.resolveChannels('feed', null), []);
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

test('csvSafe neutralizes formula cells', () => { assert.equal(P.csvSafe('=SUM(A1)'), "'=SUM(A1)"); });

test('csvSafe: every formula lead, and plain values unchanged', () => {
  assert.equal(P.csvSafe('+1'), "'+1");
  assert.equal(P.csvSafe('-2'), "'-2");
  assert.equal(P.csvSafe('@cmd'), "'@cmd");
  assert.equal(P.csvSafe('\tx'), "'\tx");
  assert.equal(P.csvSafe('\rx'), "'\rx");
  assert.equal(P.csvSafe('Spring War'), 'Spring War');
  assert.equal(P.csvSafe('a=b'), 'a=b');
  assert.equal(P.csvSafe(''), '');
  assert.equal(P.csvSafe(null), '');
  assert.equal(P.csvSafe(12), '12');
});
