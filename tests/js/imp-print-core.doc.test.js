const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');

const NAVY = '#14285a';
const ctx = { level: 'park' };
const PHOTO = { PhotoId: 9, Width: 4000, Height: 3000, FocalX: 0.3, FocalY: 0.4, Credit: 'Jo Smith', CreditRequired: true };

const EVENT = {
  EventId: 55, DetailId: 901, Name: 'Spring War', IsDraft: false, IsPast: false,
  Start: '2027-06-11', End: '2027-06-13', StartTime: '10:00', EndTime: '',
  Place: { Name: 'Old Mill Park', Address: '12 Mill Rd', City: 'Rivermoor', Province: 'TX' },
  Fee: 15.0,
  Host: { Park: 'Rivermoor', Kingdom: 'Kingdom of X', Line: 'Hosted by Rivermoor, Kingdom of X' },
  QrUrl: 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/55',
  Heraldry: '/assets/heraldry/event/00055.png?v=1',
  Next: null,
  Snapshot: { name: 'Spring War', start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '', place: 'Old Mill Park, 12 Mill Rd, Rivermoor, TX', fee: '15.00' }
};

const PARK = {
  ParkId: 12, Name: 'Rivermoor', Address: '1 Oak St', City: 'Rivermoor', Province: 'TX',
  Website: 'https://rivermoor.example.org', OrkUrl: 'https://ork.amtgard.com/orkui/index.php?Route=Park/profile/12',
  Days: [
    { ParkDayId: 1, Recurrence: 'weekly', WeekDay: 'Saturday', WeekOfMonth: 0, MonthDay: 0, WeekInterval: 0, Time: '13:00', Purpose: 'park-day', Description: '', Online: false, Alternate: false, Place: '' },
    { ParkDayId: 2, Recurrence: 'weekly', WeekDay: 'Wednesday', WeekOfMonth: 0, MonthDay: 0, WeekInterval: 0, Time: '18:00', Purpose: 'fighter-practice', Description: '', Online: false, Alternate: true, Place: '9 Elm, Rivermoor' },
    { ParkDayId: 3, Recurrence: 'week-of-month', WeekDay: 'Sunday', WeekOfMonth: 2, MonthDay: 0, WeekInterval: 0, Time: '12:00', Purpose: 'arts-day', Description: '', Online: false, Alternate: false, Place: '' },
    { ParkDayId: 4, Recurrence: 'every-x-weeks', WeekDay: 'Thursday', WeekOfMonth: 0, MonthDay: 0, WeekInterval: 2, Time: '19:00', Purpose: 'park-day', Description: '', Online: false, Alternate: false, Place: '' },
    { ParkDayId: 5, Recurrence: 'weekly', WeekDay: 'Tuesday', WeekOfMonth: 0, MonthDay: 0, WeekInterval: 0, Time: '20:00', Purpose: 'other', Description: 'Online lore night', Online: true, Alternate: false, Place: '' }
  ]
};

const BRAND = {
  v: 1,
  palette: [
    { key: 'c1', name: 'Royal Purple', hex: '#5e2d79', role: 'primary', from: 'p123' },
    { key: 'c2', name: 'Gold', hex: '#c9a227', role: 'accent', from: 'p123' }
  ],
  fill: { mode: 'custom', c1: '#5e2d79', c2: '#c9a227', dir: 'diagonal', stops: ['#5e2d79', '#c9a227'], angle: 135, from: 'p123' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel' }, body: { key: 'eb-garamond', label: 'EB Garamond' } },
  marks: [{ id: 41, kind: 'logo', primary: true, versions: {} }, { id: 'orkh-k12', kind: 'heraldry', primary: false, versions: {} }],
  words: { website: 'https://rivermoor.example.org', requiredLines: ['Amtgard is a registered trademark.'] }
};

function docWithPhoto(id) { return P.newDoc('recruit', { level: 'park', photo: { PhotoId: id, FocalX: 0.5, FocalY: 0.5 } }); }

// ---- newDoc ----

test('newDoc: recruit on a park with no photo', () => {
  const d = P.newDoc('recruit', ctx);
  assert.equal(d.v, 1);
  assert.equal(d.job, 'recruit');
  assert.equal(d.product, 'letter');
  assert.equal(d.orient, 'portrait');
  assert.equal(d.layout, 'poster');
  assert.deepEqual(d.photos, []);
  assert.equal(d.text.title, 'Come fight with us');
  assert.equal(d.text.tagline, P.TAGLINES[0]);
  assert.equal(d.text.cta, P.CTA.recruit);
  assert.deepEqual(d.text.claims, []);
  assert.equal(d.text.fee, null);
  assert.equal(d.qr.kind, 'scope');
  assert.equal(d.qr.size, 'M');
  assert.equal(d.style.font, 'grenze');
  assert.equal(d.style.bodyFont, 'open-sans');
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: [NAVY], angle: 0 });
  assert.equal(d.style.fillTouched, false);
  assert.equal(d.when.showYear, true);
  assert.equal(d.when.mode, 'auto');
  assert.equal(d.credit.show, false);
  assert.equal(d.fill.kind, 'none');
});

test('newDoc: a photo goes on the poster and starts on the photo\'s focal point', () => {
  const d = P.newDoc('recruit', { level: 'park', photo: PHOTO });
  assert.equal(d.layout, 'poster');
  assert.deepEqual(d.photos, [{ slot: 'hero', id: 9, fx: 0.3, fy: 0.4, zoom: 1 }]);
});

test('newDoc: every job\'s defaults', () => {
  const ep = P.newDoc('event_poster', ctx);
  assert.deepEqual([ep.product, ep.orient, ep.layout, ep.text.title, ep.text.tagline, ep.text.cta, ep.qr.kind], ['letter', 'portrait', 'poster', '', '', P.CTA.event, 'event']);
  assert.equal(P.newDoc('event_poster', { level: 'park', photo: PHOTO }).layout, 'poster');
  // A pocket card has no poster.
  assert.equal(P.newDoc('recruit', { level: 'park', product: 'card_us', photo: PHOTO }).layout, 'photo_hero');
  assert.equal(P.newDoc('recruit', { level: 'park', product: 'card_us' }).layout, 'type_only');
  const eh = P.newDoc('event_handbill', { level: 'park', photo: PHOTO });
  assert.deepEqual([eh.product, eh.orient, eh.layout, eh.qr.kind], ['quarter_letter', 'portrait', 'poster', 'event']);
  const ts = P.newDoc('table_sign', ctx);
  assert.deepEqual([ts.product, ts.orient, ts.layout, ts.text.title, ts.text.tagline, ts.text.cta, ts.qr.kind], ['letter', 'landscape', 'table_sign', 'Ask us about Amtgard', P.TAGLINES[0], P.CTA.sign, 'scope']);
  const ss = P.newDoc('site_sign', ctx);
  assert.deepEqual([ss.product, ss.orient, ss.layout, ss.text.sign.word, ss.text.sign.arrow, ss.text.cta, ss.qr.kind], ['letter', 'landscape', 'site_sign', 'Registration', '', '', 'none']);
  const cu = P.newDoc('custom', { level: 'amtgard' });
  assert.deepEqual([cu.product, cu.orient, cu.layout, cu.text.title, cu.text.cta, cu.qr.kind, cu.qr.url], ['letter', 'portrait', 'poster', '', 'Scan to learn more', 'url', '']);
  assert.equal(P.newDoc('nonsense', ctx).job, 'custom');
});

test('newDoc: the A-size family swaps in the twin; a product parameter wins when the job allows it', () => {
  assert.equal(P.newDoc('recruit', { level: 'park', family: 'iso' }).product, 'a4');
  assert.equal(P.newDoc('event_handbill', { level: 'park', family: 'iso' }).product, 'a6');
  assert.equal(P.newDoc('event_poster', { level: 'park', product: 'tabloid' }).product, 'tabloid');
  const sign = P.newDoc('table_sign', { level: 'park', product: 'quarter_letter' });
  assert.equal(sign.product, 'letter');
  assert.equal(sign.orient, 'landscape');
});

test('newDoc: a recruiting flyer on a park fills from the park days at once; an event fills an event job', () => {
  const r = P.newDoc('recruit', { level: 'park', park: PARK });
  assert.equal(r.fill.kind, 'park');
  assert.equal(r.place.name, 'Rivermoor');
  assert.equal(r.schedule.filter(s => s.on).length, 3);
  const k = P.newDoc('recruit', { level: 'kingdom', park: PARK });
  assert.equal(k.fill.kind, 'none');
  const e = P.newDoc('event_poster', { level: 'park', event: EVENT });
  assert.equal(e.text.title, 'Spring War');
  assert.equal(e.qr.kind, 'event');
  assert.equal(e.qr.eventId, 55);
  assert.equal(e.fill.eventId, 55);
});

test('newDoc: a plan prefill gives the title and date when no event fills them', () => {
  const d = P.newDoc('event_poster', { level: 'park', title: 'Demo day', date: '2027-04-03' });
  assert.equal(d.text.title, 'Demo day');
  assert.equal(d.when.start, '2027-04-03');
  const e = P.newDoc('event_poster', { level: 'park', title: 'Demo day', date: '2027-04-03', event: EVENT });
  assert.equal(e.text.title, 'Spring War');
  assert.equal(e.when.start, '2027-06-11');
});

test('newDoc: the QR default is the brand\'s website when the brand has one (Ruling P18)', () => {
  const d = P.newDoc('recruit', { level: 'park', brand: BRAND });
  assert.equal(d.qr.kind, 'url');
  assert.equal(d.qr.url, 'https://rivermoor.example.org');
  assert.equal(P.newDoc('recruit', { level: 'park', park: PARK }).qr.kind, 'scope', 'the park URL is offered, never preselected');
  assert.equal(P.newDoc('event_poster', { level: 'park', brand: BRAND }).qr.kind, 'event');
});

test('newDoc: a brand website read from the ORK record is offered, never preselected (Ruling P18)', () => {
  const ork = Object.assign({}, BRAND, { words: Object.assign({}, BRAND.words, { website: 'https://x.example.org', websiteFrom: 'ork' }) });
  for (const job of ['recruit', 'table_sign']) {
    const d = P.newDoc(job, { level: 'park', brand: ork });
    assert.deepEqual([d.qr.kind, d.qr.url], ['scope', ''], job);
  }
  const own = Object.assign({}, BRAND, { words: Object.assign({}, BRAND.words, { websiteFrom: 'own' }) });
  assert.deepEqual([P.newDoc('recruit', { level: 'park', brand: own }).qr.kind, P.newDoc('recruit', { level: 'park', brand: own }).qr.url], ['url', 'https://rivermoor.example.org']);
});

test('newDoc output is already normal', () => {
  for (const job of Object.keys(P.JOBS)) {
    const d = P.newDoc(job, { level: 'park', photo: PHOTO, event: EVENT, park: PARK, brand: BRAND });
    assert.deepEqual(P.normalizeDoc(d), d, job);
  }
});

// ---- normalizeDoc ----

test('normalizeDoc drops unknown keys, bad enums and oversize strings', () => {
  const d = P.normalizeDoc({
    v: 7, job: 'x', product: 'banner', orient: 'sideways', layout: 'collage', evil: '<script>',
    text: { title: 'T'.repeat(500), tagline: 'g'.repeat(300), cta: 'c'.repeat(200), footer: 'f'.repeat(900), extra: 1234, claims: ['free_to_try', 'bogus', 'free_to_try', 'new_players'], sign: { word: 'w'.repeat(99), arrow: 'sideways' }, hack: 1 },
    when: { mode: 'magic', start: '2027-02-30', end: 'later', startTime: '24:61', showYear: 'yes', manual: 'm'.repeat(200) },
    qr: { kind: 'ftp', size: 'XL', eventId: -4 },
    style: { font: '../../etc/passwd', titleScale: 9, fill: { mode: 'plaid', stops: ['red', '#ABCDEF', '#12345'], angle: 'x' }, border: 'thick', hero: 'XL', badge: { side: 'top', size: 'XXL', mark: 42 }, look: { kind: 'lomo', strength: 5, brightness: -9 } },
    photos: [{ slot: 'hero', id: 'abc' }, { slot: 'hero', id: 12, fx: 3, fy: -1, zoom: 99 }, { id: 13 }],
    fill: { kind: 'rumour', eventId: 'x', snapshot: 'nope' },
    place: { name: 'n'.repeat(500), secret: 1 }
  });
  assert.equal(d.v, 1);
  assert.equal(d.job, 'custom');
  assert.equal(d.product, 'letter');
  assert.equal(d.orient, 'portrait');
  assert.ok(P.layoutsFor(d.product, d.orient, d.job).includes(d.layout));
  assert.equal('evil' in d, false);
  assert.equal('hack' in d.text, false);
  assert.equal('secret' in d.place, false);
  assert.equal([...d.text.title].length, 120);
  assert.equal([...d.text.tagline].length, 160);
  assert.equal([...d.text.cta].length, 80);
  assert.equal([...d.text.footer].length, 200);
  assert.equal(d.text.extra, '1234');
  assert.deepEqual(d.text.claims, ['new_players', 'free_to_try']);
  assert.equal([...d.text.sign.word].length, 40);
  assert.equal(d.text.sign.arrow, '');
  assert.equal(d.when.mode, 'auto');
  assert.equal(d.when.start, '');
  assert.equal(d.when.end, '');
  assert.equal(d.when.startTime, '');
  assert.equal(d.when.showYear, true);
  assert.equal([...d.when.manual].length, 80);
  assert.equal(d.qr.kind, 'url');
  assert.equal(d.qr.size, 'M');
  assert.equal(d.qr.eventId, 0);
  assert.equal(d.style.font, 'open-sans');
  assert.equal(d.style.titleScale, 1.4);
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: ['#abcdef'], angle: 0 });
  assert.equal(d.style.border, 'none');
  assert.equal(d.style.hero, 'M');
  assert.deepEqual([d.style.badge.side, d.style.badge.size, d.style.badge.mark], ['left', 'M', '42']);
  assert.equal(d.style.look.kind, 'none');
  assert.equal(d.style.look.strength, 1);
  assert.equal(d.style.look.brightness, -1);
  assert.deepEqual(d.photos, [{ slot: 'hero', id: 12, fx: 1, fy: 0, zoom: 4 }]);
  assert.deepEqual([d.fill.kind, d.fill.eventId, d.fill.snapshot], ['none', 0, null]);
  assert.equal([...d.place.name].length, 120);
});

test('normalizeDoc returns a valid doc from anything', () => {
  for (const junk of [null, undefined, 42, 'nonsense', [], '{"job":"recruit"}', { v: 1 }, { text: null, when: 5, style: [] }]) {
    const d = P.normalizeDoc(junk);
    assert.equal(d.v, 1);
    assert.ok(P.JOBS[d.job]);
    assert.ok(P.PRODUCTS[d.product]);
    assert.ok(P.layoutsFor(d.product, d.orient, d.job).includes(d.layout));
    assert.deepEqual(P.normalizeDoc(d), d, 'idempotent');
  }
  assert.equal(P.normalizeDoc('{"job":"recruit"}').job, 'recruit');
});

test('normalizeDoc: signs are landscape on a sheet or poster; handbills are portrait', () => {
  const s = P.normalizeDoc({ v: 1, job: 'table_sign', product: 'quarter_letter', orient: 'portrait', layout: 'photo_hero' });
  assert.deepEqual([s.product, s.orient, s.layout], ['letter', 'landscape', 'table_sign']);
  const h = P.normalizeDoc({ v: 1, job: 'event_handbill', product: 'a6', orient: 'landscape', layout: 'table_sign' });
  assert.deepEqual([h.product, h.orient, h.layout], ['a6', 'portrait', 'poster']);
});

test('normalizeDoc: at most three schedule lines are on, and a negative or zero fee is no fee', () => {
  const sched = [1, 2, 3, 4, 5].map(i => ({ id: i, on: true, recurrence: 'weekly', weekDay: 'Saturday', time: '13:00', purpose: 'park-day' }));
  const d = P.normalizeDoc({ v: 1, job: 'recruit', schedule: sched, text: { fee: { amount: -3 } } });
  assert.equal(d.schedule.length, 5);
  assert.deepEqual(d.schedule.map(s => s.on), [true, true, true, false, false]);
  assert.equal(d.text.fee, null);
  assert.deepEqual(P.normalizeDoc({ v: 1, text: { fee: { amount: '15' } } }).text.fee, { amount: 15, label: 'Site fee', symbol: '$' });
});

test('migrateDoc is the identity on version 1', () => {
  const d = P.newDoc('recruit', ctx);
  assert.deepEqual(P.migrateDoc(d), d);
  assert.equal(P.migrateDoc(null).v, undefined);
});

// ---- applyEvent ----

test('applyEvent fills name, dates, times, place, fee, host, QR, badge and the snapshot', () => {
  const d = P.applyEvent(P.newDoc('event_poster', ctx), EVENT);
  assert.equal(d.text.title, 'Spring War');
  assert.deepEqual([d.when.start, d.when.end, d.when.startTime, d.when.endTime, d.when.mode], ['2027-06-11', '2027-06-13', '10:00', '', 'auto']);
  assert.deepEqual(d.place, { name: 'Old Mill Park', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' });
  assert.deepEqual(d.text.fee, { amount: 15, label: 'Site fee', symbol: '$' });
  assert.equal(d.text.host, 'Hosted by Rivermoor, Kingdom of X');
  assert.deepEqual([d.qr.kind, d.qr.eventId], ['event', 55]);
  assert.equal(d.style.badge.mark, 'event');
  assert.deepEqual([d.fill.kind, d.fill.eventId, d.fill.detailId], ['event', 55, 901]);
  assert.deepEqual(d.fill.snapshot, EVENT.Snapshot);
  assert.equal(P.dateText(d.when), 'Fri–Sun · June 11–13, 2027');
  assert.equal(P.timeText(d.when), 'Starts Fri 10 AM');
});

test('applyEvent: a null fee prints no fee line; an empty start time leaves the time empty', () => {
  const d = P.applyEvent(P.newDoc('event_poster', ctx), Object.assign({}, EVENT, { Fee: null, StartTime: '', End: '' }));
  assert.equal(d.text.fee, null);
  assert.equal(P.feeText(d.text.fee), '');
  assert.equal(d.when.startTime, '');
  assert.equal(P.timeText(d.when), '');
  assert.equal(P.dateText(d.when), 'Friday, June 11, 2027');
});

test('applyEvent keeps the user\'s fee label and symbol, a QR target the user chose, and a mark the user chose', () => {
  let d = P.newDoc('event_poster', ctx);
  d.text.fee = { amount: 10, label: 'Gate', symbol: '€' };
  d.qr = Object.assign({}, d.qr, { kind: 'url', url: 'https://example.org/war', touched: true });
  d.style.badge.mark = '41'; d.style.badge.markTouched = true;
  d = P.applyEvent(d, EVENT);
  assert.deepEqual(d.text.fee, { amount: 15, label: 'Gate', symbol: '€' });
  assert.deepEqual([d.qr.kind, d.qr.url], ['url', 'https://example.org/war']);
  assert.equal(d.style.badge.mark, '41');
});

test('applyEvent without heraldry leaves the badge alone, and does not mutate its input', () => {
  const before = P.newDoc('event_poster', ctx);
  const copy = JSON.parse(JSON.stringify(before));
  const d = P.applyEvent(before, Object.assign({}, EVENT, { Heraldry: '' }));
  assert.equal(d.style.badge.mark, '');
  assert.deepEqual(before, copy);
});

// ---- applyPark ----

test('applyPark: place from the park, the first three in-person days on, online days off', () => {
  const d = P.applyPark(P.newDoc('recruit', { level: 'kingdom' }), PARK);
  assert.deepEqual(d.place, { name: 'Rivermoor', address: '1 Oak St', city: 'Rivermoor', province: 'TX' });
  assert.deepEqual(d.schedule.map(s => [s.id, s.on]), [[1, true], [2, true], [3, true], [4, false], [5, false]]);
  assert.equal(d.schedule[4].online, true);
  assert.deepEqual([d.fill.kind, d.fill.parkId, d.fill.eventId], ['park', 12, 0]);
  assert.equal(P.scheduleLine(d.schedule[1]), 'Fighter practice · Wednesdays 6 PM · 9 Elm, Rivermoor');
  assert.equal(P.scheduleLine(d.schedule[2]), 'Arts day · 2nd Sunday of the month · Noon');
  assert.equal(P.scheduleLine(d.schedule[4]), 'Online lore night · Tuesdays 8 PM · Online');
  assert.equal(d.qr.kind, 'scope');
});

test('applyPark: a day that cannot be written in words does not take an on slot', () => {
  const day = (id, rec, wd, md) => ({ ParkDayId: id, Recurrence: rec, WeekDay: wd, WeekOfMonth: 0, MonthDay: md, WeekInterval: 0, Time: '13:00', Purpose: 'park-day', Description: '', Online: false, Alternate: false, Place: '' });
  const park = Object.assign({}, PARK, { Days: [day(1, 'weekly', 'None', 0), day(2, 'monthly', '', 0), day(3, 'weekly', 'Saturday', 0), day(4, 'weekly', 'Sunday', 0), day(5, 'weekly', 'Monday', 0)] });
  const d = P.applyPark(P.newDoc('recruit', { level: 'kingdom' }), park);
  assert.deepEqual(d.schedule.map(s => [s.id, s.on]), [[1, false], [2, false], [3, true], [4, true], [5, true]]);
  assert.equal(P.scheduleLine(d.schedule[0]), '');
  assert.equal(P.scheduleLine(d.schedule[1]), '');
});

// ---- products ----

test('switchProduct and switchFamily keep the content', () => {
  const d = P.applyEvent(P.newDoc('event_poster', { level: 'park', photo: PHOTO }), EVENT);
  const t = P.switchProduct(d, 'tabloid');
  assert.equal(t.product, 'tabloid');
  for (const k of ['text', 'when', 'place', 'photos', 'qr', 'style', 'fill']) assert.deepEqual(t[k], d[k], k);
  const h = P.switchProduct(P.switchProduct(d, 'letter'), 'quarter_letter');
  assert.equal(h.orient, 'portrait');
  const land = P.switchProduct(Object.assign({}, d, { orient: 'landscape' }), 'quarter_letter');
  assert.equal(land.orient, 'portrait');
  assert.equal(P.switchProduct(d, 'banner').product, d.product);
  const iso = P.switchFamily(d, 'iso');
  assert.equal(iso.product, 'a4');
  assert.deepEqual(iso.text, d.text);
  assert.equal(P.switchFamily(iso, 'us').product, 'letter');
  assert.equal(P.switchFamily(iso, 'iso').product, 'a4');
  assert.equal(P.switchFamily(P.switchProduct(d, 'quarter_letter'), 'iso').product, 'a6');
});

test('switchProduct refuses a handbill for a sign', () => {
  const s = P.newDoc('site_sign', ctx);
  assert.equal(P.switchProduct(s, 'half_letter').product, 'letter');
  assert.equal(P.switchProduct(s, 'a3').product, 'a3');
  assert.equal(P.switchProduct(s, 'a3').orient, 'landscape');
});

// ---- reconcile ----

test('reconcile drops photos that are not in the photo map', () => {
  const r = P.reconcile(docWithPhoto(9), {});
  assert.deepEqual(r.dropped, [9]);
  assert.deepEqual(r.doc.photos, []);
  assert.equal(r.doc.layout, 'poster');
  const card = P.newDoc('recruit', { level: 'park', product: 'card_us', photo: PHOTO });
  assert.equal(P.reconcile(card, {}).doc.layout, 'type_only', 'an untouched layout follows the photo');
});

test('reconcile keeps photos the map holds, and a layout the user chose', () => {
  const kept = P.reconcile(docWithPhoto(9), { 9: PHOTO });
  assert.deepEqual(kept.dropped, []);
  assert.equal(kept.doc.photos[0].id, 9);
  assert.equal(kept.doc.layout, 'poster');
  const d = docWithPhoto(9); d.layout = 'photo_hero'; d.style.layoutTouched = true;
  const gone = P.reconcile(d, new Map());
  assert.deepEqual(gone.dropped, [9]);
  assert.equal(gone.doc.layout, 'photo_hero');
});

// ---- applyBrand ----

test('applyBrand leaves a fill the user touched unless forced', () => {
  const d = P.newDoc('recruit', ctx);
  d.style.fill = { mode: 'solid', stops: ['#008000'], angle: 0 };
  d.style.fillTouched = true;
  const kept = P.applyBrand(d, BRAND, false);
  assert.deepEqual(kept.style.fill, { mode: 'solid', stops: ['#008000'], angle: 0 });
  const forced = P.applyBrand(d, BRAND, true);
  assert.deepEqual(forced.style.fill, { mode: 'custom', stops: ['#5e2d79', '#c9a227'], angle: 135 });
  assert.equal(forced.style.fillTouched, false);
});

test('applyBrand(doc, null) gives the navy floor', () => {
  assert.equal(P.applyBrand(P.newDoc('recruit', ctx), null, true).style.fill.stops[0], NAVY);
  const d = P.applyBrand(P.newDoc('recruit', { level: 'park', brand: BRAND }), null, true);
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: [NAVY], angle: 0 });
  assert.equal(d.style.font, 'grenze');
  assert.equal(d.style.bodyFont, 'open-sans');
});

test('applyBrand sets fonts, accent, the primary mark, the required footer and the website QR, leaving touched choices', () => {
  const d = P.applyBrand(P.newDoc('recruit', ctx), BRAND, false);
  assert.deepEqual([d.style.font, d.style.bodyFont, d.style.accent, d.style.badge.mark], ['cinzel', 'eb-garamond', '#c9a227', '41']);
  assert.equal(d.text.footer, 'Amtgard is a registered trademark.');
  assert.deepEqual([d.qr.kind, d.qr.url], ['url', 'https://rivermoor.example.org']);
  const t = P.newDoc('recruit', ctx);
  t.style.font = 'rye'; t.style.fontTouched = true;
  t.style.badge.mark = 'orkh-k12'; t.style.badge.markTouched = true;
  t.text.footer = 'Our own footer';
  t.qr = Object.assign({}, t.qr, { kind: 'none', touched: true });
  const u = P.applyBrand(t, BRAND, false);
  assert.deepEqual([u.style.font, u.style.badge.mark, u.text.footer, u.qr.kind], ['rye', 'orkh-k12', 'Our own footer', 'none']);
  const f = P.applyBrand(t, BRAND, true);
  assert.deepEqual([f.style.font, f.style.badge.mark], ['cinzel', '41']);
});

test('applyBrand: a brand font this page cannot load reads as Open Sans', () => {
  const b = Object.assign({}, BRAND, { fonts: { title: { key: 'not-a-face' }, body: { key: 'eb-garamond' } } });
  assert.equal(P.applyBrand(P.newDoc('recruit', ctx), b, false).style.font, 'open-sans');
});

test('applyBrand: a brand at its floor is treated as no brand', () => {
  const floor = { palette: [{ key: 'c1', hex: NAVY, role: 'primary', from: 'default' }], fill: { mode: 'solid', c1: NAVY, stops: [NAVY], angle: 90 }, fonts: {}, marks: [], words: {} };
  const d = P.applyBrand(P.newDoc('recruit', ctx), floor, false);
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: [NAVY], angle: 0 });
  assert.equal(d.style.font, 'grenze');
});

test('applyBrand: a title face the brand only defaulted to is the house display face; one it chose stays', () => {
  const b = Object.assign({}, BRAND, { fonts: { title: { key: 'open-sans', from: 'default' }, body: { key: 'open-sans', from: 'default' } } });
  assert.equal(P.applyBrand(P.newDoc('recruit', ctx), b, false).style.font, 'grenze');
  b.fonts = { title: { key: 'open-sans', from: 'p7' } };
  assert.equal(P.applyBrand(P.newDoc('recruit', ctx), b, false).style.font, 'open-sans');
});

test('applyBrand: a floor brand keeps its fonts, required lines and own website; fill, accent and mark stay at the floor', () => {
  const floor = {
    palette: [{ key: 'c1', hex: NAVY, role: 'primary', from: 'default' }], fill: { mode: 'solid', c1: NAVY, stops: [NAVY], angle: 90 },
    fonts: { title: { key: 'cinzel' }, body: { key: 'eb-garamond' } }, marks: [{ id: 41, kind: 'logo', primary: true, versions: {} }],
    words: { website: 'https://own.example.org', websiteFrom: 'own', requiredLines: [{ text: 'Amtgard is a registered trademark.' }] }
  };
  const d = P.applyBrand(P.newDoc('recruit', ctx), floor, false);
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: [NAVY], angle: 0 });
  assert.deepEqual([d.style.accent, d.style.badge.mark], ['', '']);
  assert.deepEqual([d.style.font, d.style.bodyFont], ['cinzel', 'eb-garamond']);
  assert.equal(d.text.footer, 'Amtgard is a registered trademark.');
  assert.deepEqual([d.qr.kind, d.qr.url], ['url', 'https://own.example.org']);
  const ork = P.applyBrand(P.newDoc('recruit', ctx), Object.assign({}, floor, { words: { website: 'https://x.example.org', websiteFrom: 'ork' } }), false);
  assert.deepEqual([ork.qr.kind, ork.qr.url], ['scope', '']);
});

// ---- event changes ----

test('eventChangeText says what moved, in words', () => {
  assert.equal(P.eventChangeText({ field: 'start', from: '2027-06-11', to: '2027-06-18' }), 'Date moved from June 11 to June 18');
  assert.equal(P.eventChangeText({ Field: 'start', From: '2027-12-30', To: '2028-01-06' }), 'Date moved from Dec 30, 2027 to Jan 6, 2028');
  assert.equal(P.eventChangeText({ field: 'end', from: '2027-06-13', to: '2027-06-20' }), 'End date moved from June 13 to June 20');
  assert.equal(P.eventChangeText({ field: 'end', from: '', to: '2027-06-20' }), 'End date added: June 20');
  assert.equal(P.eventChangeText({ field: 'startTime', from: '10:00', to: '11:00' }), 'Time changed from 10 AM to 11 AM');
  assert.equal(P.eventChangeText({ field: 'startTime', from: '10:00', to: '' }), 'Time removed');
  assert.equal(P.eventChangeText({ field: 'endTime', from: '17:00', to: '18:30' }), 'End time changed from 5 PM to 6:30 PM');
  assert.equal(P.eventChangeText({ field: 'place', from: 'Old Mill Park', to: 'New Mill Park' }), 'Place changed from Old Mill Park to New Mill Park');
  assert.equal(P.eventChangeText({ field: 'name', from: 'Spring War', to: 'Spring Wars' }), 'Name changed from Spring War to Spring Wars');
  assert.equal(P.eventChangeText({ field: 'fee', from: '15.00', to: '20.00' }), 'Site fee changed from $15 to $20');
  assert.equal(P.eventChangeText({ field: 'fee', from: '', to: '12.50' }), 'Site fee added: $12.50');
  assert.equal(P.eventChangeText({ field: 'fee', from: '15.00', to: '' }), 'Site fee removed');
  assert.equal(P.eventChangeText(null), '');
});

// ---- handoff ----

test('handoff round trip keeps title, date, place, focus, font, fill and look', () => {
  let d = P.applyEvent(P.newDoc('event_poster', { level: 'park', photo: PHOTO }), EVENT);
  d.text.title = 'Spring War XII';
  d.photos[0].fx = 0.25; d.photos[0].fy = 0.75;
  d.style.font = 'cinzel';
  d.style.fill = { mode: 'custom', stops: ['#5e2d79', '#c9a227'], angle: 135 };
  d.style.look = { kind: 'tint', tint: '#336699', strength: 0.5, brightness: 0.1, contrast: -0.2, saturation: 0, warmth: 0.3, dark: '' };
  const h = P.toHandoff(d, PHOTO);
  assert.equal(h.from, 'print');
  assert.equal(h.photoId, 9);
  assert.equal(h.eventId, 55);
  assert.equal(h.place, 'Old Mill Park, 12 Mill Rd, Rivermoor, TX');
  assert.deepEqual(h.fill, { mode: 'custom', stops: ['#5e2d79', '#c9a227'], angle: 135, c1: '#5e2d79', c2: '#c9a227', dir: 'diagonal' });
  const back = P.fromHandoff(JSON.parse(JSON.stringify(h)), { level: 'park', photo: PHOTO });
  assert.equal(back.job, 'event_poster');
  assert.equal(back.layout, 'poster');
  assert.equal(back.text.title, 'Spring War XII');
  assert.equal(back.when.start, '2027-06-11');
  assert.deepEqual(back.place, d.place);
  assert.deepEqual([back.photos[0].fx, back.photos[0].fy], [0.25, 0.75]);
  assert.equal(back.style.font, 'cinzel');
  assert.deepEqual(back.style.fill, d.style.fill);
  assert.deepEqual(back.style.look, d.style.look);
});

test('fromHandoff reads Image Studio\'s fill shape and starts a custom flyer without an event', () => {
  const d = P.fromHandoff({ v: 1, from: 'studio', photoId: 9, focus: { fx: 0.6, fy: 0.2 }, title: 'Join us', eventId: 0, date: '', place: 'Old Mill Park', font: 'rye', fill: { mode: 'solid', c1: '#5e2d79', c2: '#3a6db5', dir: 'across' }, look: { kind: 'bw', strength: 1, vignette: 0.4 } }, { level: 'park' });
  assert.equal(d.job, 'custom');
  assert.equal(d.layout, 'poster');
  assert.deepEqual(d.photos, [{ slot: 'hero', id: 9, fx: 0.6, fy: 0.2, zoom: 1 }]);
  assert.equal(d.text.title, 'Join us');
  assert.equal(d.place.name, 'Old Mill Park');
  assert.deepEqual(d.style.fill, { mode: 'solid', stops: ['#5e2d79'], angle: 90 });
  assert.equal(d.style.fillTouched, true);
  assert.equal(d.style.font, 'rye');
  assert.equal(d.style.look.kind, 'bw');
  assert.equal('vignette' in d.style.look, false);
});

test('fromHandoff with the event in hand fills from it, and the handoff title still wins', () => {
  const d = P.fromHandoff({ v: 1, from: 'studio', photoId: 9, title: 'Spring War: the return', eventId: 55, date: '2027-06-11' }, { level: 'park', event: EVENT });
  assert.equal(d.job, 'event_poster');
  assert.equal(d.text.title, 'Spring War: the return');
  assert.equal(d.fill.eventId, 55);
  assert.equal(d.text.host, 'Hosted by Rivermoor, Kingdom of X');
  assert.equal(P.fromHandoff(null, { level: 'park' }).job, 'custom');
});

test('a tone fill from the brand or a handoff runs bottom to top (angle 0), as the Fill control sets it', () => {
  const tone = Object.assign({}, BRAND, { fill: { mode: 'tone', c1: '#5e2d79', c2: '', dir: 'across', from: 'p123' } });
  const d = P.applyBrand(P.newDoc('recruit', ctx), tone, true);
  assert.deepEqual(d.style.fill, { mode: 'tone', stops: ['#5e2d79'], angle: 0 });
  const withStops = Object.assign({}, BRAND, { fill: { mode: 'tone', c1: '#5e2d79', dir: 'across', stops: ['#5e2d79'], from: 'p123' } });
  assert.equal(P.applyBrand(P.newDoc('recruit', ctx), withStops, true).style.fill.angle, 0);
  const h = P.fromHandoff({ v: 1, from: 'studio', fill: { mode: 'tone', c1: '#5e2d79', c2: '#3a6db5', dir: 'across' } }, { level: 'park' });
  assert.deepEqual(h.style.fill, { mode: 'tone', stops: ['#5e2d79'], angle: 0 });
  // A diagonal tone keeps its diagonal; solid stays left to right.
  assert.equal(P.fromHandoff({ v: 1, fill: { mode: 'tone', c1: '#5e2d79', dir: 'diagonal' } }, { level: 'park' }).style.fill.angle, 135);
  assert.equal(P.fromHandoff({ v: 1, fill: { mode: 'solid', c1: '#5e2d79', dir: 'across' } }, { level: 'park' }).style.fill.angle, 90);
});

test('fromHandoff with photoGone starts without the photo instead of a bare id', () => {
  const h = { v: 1, from: 'studio', photoId: 9, focus: { fx: 0.6, fy: 0.2 }, title: 'Join us', eventId: 0 };
  const kept = P.fromHandoff(h, { level: 'park' });
  assert.equal(kept.photos.length, 1, 'without the flag the id is carried (the page looks it up)');
  const gone = P.fromHandoff(h, { level: 'park', photo: null, photoGone: true });
  assert.deepEqual(gone.photos, []);
  assert.equal(gone.layout, 'poster');
  assert.equal(gone.text.title, 'Join us');
});
