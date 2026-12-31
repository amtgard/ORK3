const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/revised-frontend/script/event-board/evb-core.js');

const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, '../fixtures/site-map/place-keys.json'), 'utf8'));

const DAYS = ['2026-11-20', '2026-11-21', '2026-11-22'];
const ctx = more => Object.assign({ days: DAYS, day: '2026-11-21', lastEnd: null, lastDuration: 60 }, more);
const STAFF = [{ MundaneId: 7, Persona: 'Luna Honeybadger' }];
const pois = [
  { id: 1, label: 'Main Fighting Field', aliases: ['Battlefield'], icon: 'cat-bg', color: '' },
  { id: 2, label: 'Feast Hall', aliases: [], icon: 'cat-feast', color: '' },
  { id: 3, label: 'Troll', aliases: ['Gate'], icon: 'site-gate', color: '' },
  { id: 4, label: 'Tavern', aliases: [], icon: 'cat-feast', color: '' },
  { id: 5, label: 'Archery', aliases: [], icon: 'cat-bg', color: '' },
  { id: 6, label: 'Court Field', aliases: [], icon: 'cat-court', color: '' },
  { id: 7, label: 'Archery Field', aliases: [], icon: 'cat-bg', color: '' },
  { id: 8, label: '9 Acres', aliases: [], icon: 'shape-pin', color: '' }
];
const places = C.placesFromPois(pois);
const pe = (text, more) => C.parseEntry(text, ctx(Object.assign({ staff: STAFF, places, locations: [] }, more)));
const pick = (r, keys) => keys.map(k => r[k]);

test('placeKey matches the shared fixture', () => {
  fixture.keys.forEach(([text, key]) => assert.equal(C.placeKey(text), key, JSON.stringify(text)));
});

test('placesFromPois and placeIndex match the shared fixture', () => {
  const g = fixture.grouping;
  const ps = C.placesFromPois(g.pois);
  assert.deepEqual(ps, g.places);
  assert.equal(C.placesFromPois(g.pois), ps, 'memoised on array identity');
  const idx = C.placeIndex(ps, []);
  const onMap = {};
  Object.keys(idx.map).forEach(k => { if (idx.map[k].onMap) onMap[k] = idx.map[k].name; });
  assert.deepEqual(onMap, g.placeKeys);
  const idx2 = C.placeIndex(ps, ['Tavern', 'restrooms']);
  assert.deepEqual(idx2.map.tavern, { name: 'Tavern', onMap: false });
  assert.deepEqual(idx2.map.restrooms, { name: 'Restrooms', onMap: true });
});

test('the design table', () => {
  const row = (text, title, location, place, guess, more) => {
    const r = pe(text, more);
    assert.deepEqual([r.title, r.location, r.place, r.locationGuess], [title, location, place, guess], text);
    return r;
  };
  row('4pm Tournament at Main Fighting Field', 'Tournament', 'Main Fighting Field', true, false);
  row('4pm tournament at the main fighting-field.', 'tournament', 'Main Fighting Field', true, false);
  row('Tournament at Battlefield 4p', 'Tournament', 'Main Fighting Field', true, false);
  row('Court at Main Fighting Field bring chairs', 'Court bring chairs', 'Main Fighting Field', true, false);
  row('sat 9a Militia @Main Fighting Field', 'Militia', 'Main Fighting Field', true, false);
  const lead = row('sat 9a Militia @Luna Honeybadger at Troll', 'Militia', 'Troll', true, false);
  assert.deepEqual(lead.leads.map(l => l.MundaneId), [7]);
  row('Feast at 6 in the Feast Hall', 'Feast', 'Feast Hall', true, false);
  row('Bardic in the Tavern', 'Bardic', 'Tavern', true, false);
  row('Open Tavern', 'Open Tavern', '', false, false);
  row('Hands on Archery', 'Hands on Archery', '', false, false);
  row('Battlegame Court Field', 'Battlegame', 'Court Field', true, false);
  row('Quest at Main Field', 'Quest', 'Main Fighting Field', true, true);
  const cls = row('Class at Field', 'Class', 'Field', false, false);
  assert.deepEqual(cls.locationChoices, ['Main Fighting Field', 'Court Field', 'Archery Field']);
  row('Ditch at 9 Acres', 'Ditch', '9 Acres', true, false);
  row('Court at 6', 'Court', '', false, false);
  row('Meet at the Gate 5p', 'Meet', 'Troll', true, false);
  row('Vigil at the old oak', 'Vigil', 'the old oak', false, false);
  row('Feast at dusk', 'Feast at dusk', '', false, false);
  assert.equal(pe('Meet at the Gate 5p', { places: [] }).location, 'the Gate');
  assert.deepEqual(pe('Open Tavern').locationChoices, []);
});

test('titles keep their words', () => {
  let r = pe('Hands on Archery');
  assert.deepEqual([r.title, r.location], ['Hands on Archery', '']);
  r = pe('Open Tavern');
  assert.deepEqual([r.title, r.location], ['Open Tavern', '']);
  r = pe('Court at 6');
  assert.deepEqual([r.title, r.location, r.startMin], ['Court', '', 1080]);
});

test('deliberate change 1: a known name ends the location after at', () => {
  const r = C.parseEntry('Court at Main Field bring chairs', ctx({ locations: ['Main Field'] }));
  assert.deepEqual(pick(r, ['location', 'title']), ['Main Field', 'Court bring chairs']);
});

test('deliberate change 2: a one-word known location after in or on needs the', () => {
  const l = text => C.parseEntry(text, ctx({ locations: ['Pavilion'] })).location;
  assert.equal(l('Class in Pavilion'), '');
  assert.equal(l('Class in the Pavilion'), 'Pavilion');
  assert.equal(l('Class at Pavilion'), 'Pavilion');
});

test('no places, no change', () => {
  let r = C.parseEntry('Friday Battlegame 3:00-4:00 at Main Field', ctx({ locations: [] }));
  assert.equal(r.location, 'Main Field');
  assert.equal(r.place, false);
  r = C.parseEntry('9:30-10:15 bg: squatch ball at main field', ctx({ locations: [] }));
  assert.equal(r.location, 'main field');
  assert.deepEqual([r.locationGuess, r.locationChoices], [false, []]);
});

test('round trip', () => {
  const line = C.formatEntry({ Title: 'Tournament', Location: 'Main Fighting Field', StartTime: '2026-11-21 16:00:00', EndTime: '2026-11-21 17:00:00' }, {});
  const r = pe(line);
  assert.deepEqual([r.title, r.location, r.place], ['Tournament', 'Main Fighting Field', true]);
});

test('pasted list', () => {
  const out = C.parseLines('4pm Tournament at Battlefield\n5pm Feast in the Feast Hall', ctx({ staff: STAFF, places, locations: [] }));
  assert.deepEqual(out.items.map(i => i.Location), ['Main Fighting Field', 'Feast Hall']);
});

test('conflicts compare by place key', () => {
  const mk = (cid, loc) => ({ cid, Title: 'T' + cid, Location: loc, StartTime: '2026-11-21 16:00:00', EndTime: '2026-11-21 17:00:00', Leads: [] });
  const out = C.conflicts([mk('a', 'the main field'), mk('b', 'Main Field')]);
  assert.ok(out.a && out.a.some(m => /also booked/.test(m)));
  assert.ok(out.b && out.b.some(m => /also booked/.test(m)));
});

test('ignore.location turns every tier off', () => {
  assert.equal(pe('Tournament at Main Fighting Field', { ignore: { location: true } }).location, '');
  assert.equal(pe('Tournament @Main Fighting Field', { ignore: { location: true } }).location, '');
});

test('filler words never make a one-word name look longer', () => {
  ['Open the Tavern', 'Clean the Tavern', 'Help open the Tavern', 'Bardic - Tavern', 'Hands on - Archery', 'Fight in - Tavern'].forEach(text => {
    const r = pe(text);
    assert.deepEqual([r.title, r.location], [text, ''], text);
  });
  // The same with only a schedule location and no map places (as master).
  const r = C.parseEntry('Open the Pavilion', ctx({ locations: ['Pavilion'] }));
  assert.deepEqual([r.title, r.location], ['Open the Pavilion', '']);
});

test('without places, an at with too many free words gives no location', () => {
  const r = C.parseEntry('Class in the Pavilion meet at #bg', ctx({ locations: ['Pavilion'] }));
  assert.equal(r.location, '');
});

test('placesFromPois result is frozen', () => {
  assert.ok(Object.isFrozen(C.placesFromPois([{ id: 1, label: 'X', aliases: [] }])));
});

test('a number or a single letter after a known name belongs to the location', () => {
  const locations = ['Pavilion', 'Camp', 'Main Field'];
  const mapped = C.placesFromPois([{ id: 1, label: 'Camp', aliases: ['Tents'] }, { id: 2, label: 'Pavilion', aliases: [] }]);
  [[], mapped].forEach(pl => {
    const p = text => pick(C.parseEntry(text, ctx({ places: pl, locations })), ['title', 'location', 'startMin']);
    assert.deepEqual(p('Meeting at Pavilion B 3pm'), ['Meeting', 'Pavilion B', 900]);
    assert.deepEqual(p('Class at Camp 12 9am'), ['Class', 'Camp 12', 540]);
    // A number that is a time or a length is not a site number.
    assert.deepEqual(p('Court at Camp 6 pm bring chairs'), ['Court bring chairs', 'Camp', 1080]);
    assert.deepEqual(p('Court at Camp 6 to 8'), ['Court', 'Camp', 1080]);
    assert.deepEqual(p('Court at Camp 3 hours'), ['Court', 'Camp', 540]);
    assert.deepEqual(p('Meeting at Pavilion A 3pm'), ['Meeting', 'Pavilion A', 900]);
    assert.deepEqual(p('Meeting at Pavilion b 3pm'), ['Meeting', 'Pavilion b', 900]);
    // Any other word still ends the name, and 'a' is one.
    assert.deepEqual(p('Court at Camp a bit late 4pm'), ['Court a bit late', 'Camp', 960]);
    assert.deepEqual(p('Court at Camp bring chairs 4pm'), ['Court bring chairs', 'Camp', 960]);
  });
});

test('names that are words of the language itself are ordinary places', () => {
  const ps = C.placesFromPois([{ id: 1, label: 'Constructor', aliases: ['toString'] }]);
  assert.equal(ps[0].name, 'Constructor');
  assert.deepEqual(C.placeIndex(ps, []).map.tostring, { name: 'Constructor', onMap: true });
  const r = C.parseEntry('Court at Constructor 6pm', ctx({ places: [], locations: [] }));
  assert.deepEqual(pick(r, ['location', 'place']), ['Constructor', false]);
});
