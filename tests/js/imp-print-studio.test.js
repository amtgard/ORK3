const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-print-studio.js');

const brand = {
  v: 1,
  scope: { token: 'p12', level: 'park', name: 'Ambient Forest', rank: 'Barony of', fullName: 'Barony of Ambient Forest', shortName: 'Ambient Forest' },
  palette: [{ key: 'c1', name: 'Royal Purple', hex: '#5e2d79', role: 'primary', from: 'p12' }],
  fill: { mode: 'solid', c1: '#5e2d79', c2: '', dir: 'across', stops: ['#5e2d79'], angle: 90, from: 'p12' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'p12' }, body: { key: 'eb-garamond', label: 'EB Garamond', from: 'p12' }, note: '', noteFrom: '' },
  marks: [], words: {}, sources: { p12: 'Barony of Ambient Forest', default: 'ORK default' }
};
const floorBrand = Object.assign({}, brand, {
  palette: [{ key: 'c1', name: 'Navy', hex: '#14285a', role: 'primary', from: 'default' }],
  fill: { mode: 'solid', c1: '#14285a', c2: '#3a6db5', dir: 'across', from: 'default' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'k3' }, body: { key: 'open-sans', label: 'Open Sans', from: 'default' } }
});

test('draft keys are per scope and design', () => {
  assert.equal(C.draftKey('p12', 0), 'imp.print.draft.v1.p12.new');
  assert.equal(C.draftKey('p12', 44), 'imp.print.draft.v1.p12.44');
  assert.equal(C.draftKey('k3', '7'), 'imp.print.draft.v1.k3.7');
  assert.equal(C.draftKey('a', -3), 'imp.print.draft.v1.a.new');
});

test('pickStart: a design wins, then a job, else the chooser', () => {
  assert.equal(C.pickStart({ design: 44, job: 'recruit' }, null).mode, 'design');
  assert.deepEqual(C.pickStart({ job: 'recruit', product: 'a5' }, null), { mode: 'job', job: 'recruit', product: 'a5' });
  assert.equal(C.pickStart({}, null).mode, 'chooser');
});

test('pickStart: a template opens like a design; an event alone starts an event poster; junk is the chooser', () => {
  assert.equal(C.pickStart({ template: 9 }, brand).mode, 'design');
  assert.deepEqual(C.pickStart({ event: 5 }, brand), { mode: 'job', job: 'event_poster', product: '' });
  assert.deepEqual(C.pickStart({ event: 5, job: 'event_handbill' }, null), { mode: 'job', job: 'event_handbill', product: '' });
  assert.deepEqual(C.pickStart({ job: 'nope', product: 'a5' }, null), { mode: 'chooser', job: '', product: '' });
  assert.deepEqual(C.pickStart({ job: 'recruit', product: 'poster9' }, null), { mode: 'job', job: 'recruit', product: '' });
  assert.equal(C.pickStart(null, null).mode, 'chooser');
  assert.equal(C.pickStart({ design: '0', job: '' }, null).mode, 'chooser');
});

test('conflictText names who saved and when, and offers both ways out', () => {
  assert.equal(C.conflictText('Sir Bob', '5 minutes ago'), 'Sir Bob saved this design 5 minutes ago. Save yours as a copy, or reload theirs.');
  assert.equal(C.conflictText('', ''), 'Someone saved this design just now. Save yours as a copy, or reload theirs.');
});

test('startLook: no brand, or a brand at its floor, starts on navy and Open Sans with the nudge', () => {
  const none = C.startLook(null);
  assert.equal(none.fill.mode, 'solid');
  assert.equal(none.fill.c1, '#14285a');
  assert.equal(none.titleFont, 'open-sans');
  assert.equal(none.bodyFont, 'open-sans');
  assert.equal(none.nudge, true);
  const floor = C.startLook(floorBrand);
  assert.equal(floor.fill.c1, '#14285a');
  assert.equal(floor.titleFont, 'open-sans', "print-design §11.4's Cinzel default does not apply (R51)");
  assert.equal(floor.nudge, true);
});

test('startLook: a branded object gives its own fill and fonts with no nudge', () => {
  const b = C.startLook(brand);
  assert.equal(b.fill.mode, 'solid');
  assert.equal(b.fill.c1, '#5e2d79');
  assert.equal(b.titleFont, 'cinzel');
  assert.equal(b.bodyFont, 'eb-garamond');
  assert.equal(b.nudge, false);
});

test('droppedText counts the photos taken down', () => {
  assert.equal(C.droppedText([]), '');
  assert.equal(C.droppedText([12]), '1 photo was taken down and removed from this design.');
  assert.equal(C.droppedText([12, 13]), '2 photos were taken down and removed from this design.');
});

test('ppiLine reads the live meter', () => {
  assert.equal(C.ppiLine(243.6, 'sharp'), '244 ppi at this size · Sharp');
  assert.equal(C.ppiLine(120, 'soft'), '120 ppi at this size · Soft up close');
  assert.equal(C.ppiLine(0, ''), '');
});

test('defaultName: the title, else the job label and the date', () => {
  assert.equal(C.defaultName({ job: 'recruit', text: { title: '  Come fight with us ' } }, '2026-12-08'), 'Come fight with us');
  assert.equal(C.defaultName({ job: 'site_sign', text: { title: '' } }, '2026-12-08'), 'Site sign, Dec 8, 2026');
  assert.equal(C.defaultName({ job: '??', text: {} }, ''), 'Flyer');
});

test('sameDoc compares by content, not key order', () => {
  assert.equal(C.sameDoc({ a: 1, b: { c: 2 } }, { b: { c: 2 }, a: 1 }), true);
  assert.equal(C.sameDoc({ a: 1 }, { a: 2 }), false);
  assert.equal(C.sameDoc(null, null), true);
});

test('draft records round-trip and refuse junk', () => {
  const rec = C.draftRecord({ v: 1, job: 'recruit' }, 44, 3, 'My flyer', '2026-12-08T10:00:00Z');
  assert.deepEqual(rec, { doc: { v: 1, job: 'recruit' }, designId: 44, rev: 3, name: 'My flyer', at: '2026-12-08T10:00:00Z' });
  assert.deepEqual(C.readDraft(JSON.stringify(rec)), rec);
  assert.equal(C.readDraft('not json'), null);
  assert.equal(C.readDraft(JSON.stringify({ doc: 'x' })), null);
  assert.equal(C.readDraft(null), null);
});

test('restoreRev keeps a restored draft on the rev it was based on, so a newer save still conflicts', () => {
  // A's draft was based on rev 3; B saved since, so the server is at 4: Save must post 3.
  assert.equal(C.restoreRev(3, 4), 3);
  // Nothing saved since the draft: the server rev stands.
  assert.equal(C.restoreRev(4, 4), 4);
  // An old draft with no rev, or junk, never lowers the rev.
  assert.equal(C.restoreRev(0, 4), 4);
  assert.equal(C.restoreRev(undefined, 4), 4);
  assert.equal(C.restoreRev('x', 4), 4);
  assert.equal(C.restoreRev(-2, 4), 4);
  // A draft rev ahead of the server (not expected) never raises it.
  assert.equal(C.restoreRev(7, 4), 4);
  assert.equal(C.restoreRev('2', '5'), 2);
});

test('qrTarget turns the doc QR into the server target, or null for no code', () => {
  assert.equal(C.qrTarget({ kind: 'none' }), null);
  assert.deepEqual(C.qrTarget({ kind: 'event', eventId: 5, url: '', vcard: {} }), { kind: 'event', event_id: 5 });
  assert.deepEqual(C.qrTarget({ kind: 'scope' }), { kind: 'scope' });
  assert.deepEqual(C.qrTarget({ kind: 'url', url: ' https://x.org ' }), { kind: 'url', url: 'https://x.org' });
  assert.equal(C.qrTarget({ kind: 'url', url: '' }), null, 'nothing to encode yet');
  assert.deepEqual(C.qrTarget({ kind: 'vcard', vcard: { org: 'Ambient', email: 'a@b.org', phone: '', url: '' } }),
    { kind: 'vcard', vcard: { org: 'Ambient', email: 'a@b.org', phone: '', url: '' } });
});

test('photoOf maps the photos action and ImpPhoto::get rows to one shape', () => {
  assert.deepEqual(C.photoOf({ id: 9, title: 'T', credit: 'Ann', credit_required: true, w: 4000, h: 3000, focal_x: 0.4, focal_y: 0.6, thumb: '/t' }),
    { PhotoId: 9, Title: 'T', Credit: 'Ann', CreditRequired: true, Width: 4000, Height: 3000, FocalX: 0.4, FocalY: 0.6, Thumb: '/t' });
  const p = C.photoOf({ PhotoId: 9, Title: 'T', Credit: 'Ann', CreditRequired: false, Width: 10, Height: 20, FocalX: 0.5, FocalY: 0.5 });
  assert.equal(p.PhotoId, 9);
  assert.equal(p.CreditRequired, false);
  assert.equal(C.photoOf({ id: 0 }), null);
});

test('qrTarget: an event without an id, an empty card and the website kind', () => {
  assert.equal(C.qrTarget({ kind: 'event', eventId: 0 }), null);
  assert.deepEqual(C.qrTarget({ kind: 'website' }), { kind: 'website' });
  assert.equal(C.qrTarget({ kind: 'vcard', vcard: { org: 'Ambient', email: '', phone: '', url: '' } }), null, 'a card needs one way to reach you');
  assert.equal(C.qrTarget(null), null);
});

test('eventOf maps the event action to the camelCase applyEvent reads', () => {
  const e = C.eventOf({ id: 5, detail_id: 9, name: 'Spring War', draft: true, past: false, start: '2027-03-13', end: '2027-03-14',
    start_time: '10:00', end_time: '17:00', place: { name: 'Camp', address: '', city: 'Austin', province: 'TX' }, fee: 15,
    host: { park: 'P', kingdom: 'K', line: 'Hosted by P' }, qr_url: 'https://x', heraldry: '/h.png', next: { detail_id: 10, start: '2028-03-11' }, snapshot: { name: 'Spring War' } });
  assert.equal(e.eventId, 5);
  assert.equal(e.detailId, 9);
  assert.equal(e.startTime, '10:00');
  assert.equal(e.endTime, '17:00');
  assert.equal(e.fee, 15);
  assert.equal(e.host.line, 'Hosted by P');
  assert.deepEqual(e.next, { detailId: 10, start: '2028-03-11' });
  assert.equal(C.eventOf({ id: 5, fee: null }).fee, null);
  assert.equal(C.eventOf({ id: 5, fee: 0 }).fee, null);
  assert.equal(C.eventOf({ id: 0 }), null);
});

test('eventOf output fills a doc through ImpPrintCore.applyEvent', () => {
  const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');
  const d = P.applyEvent(P.newDoc('event_poster', { level: 'park' }), C.eventOf({ id: 5, detail_id: 9, name: 'Spring War', start: '2027-03-13', end: '',
    start_time: '10:00', end_time: '', place: { name: 'Camp' }, fee: 15, host: { line: 'Hosted by P' }, heraldry: '' }));
  assert.equal(d.text.title, 'Spring War');
  assert.equal(d.when.start, '2027-03-13');
  assert.equal(d.when.startTime, '10:00');
  assert.equal(d.text.host, 'Hosted by P');
  assert.equal(d.text.fee.amount, 15);
  assert.equal(d.qr.kind, 'event');
  assert.equal(d.qr.eventId, 5);
  assert.equal(d.fill.detailId, 9);
});

test('parkOf output fills a recruiting doc through ImpPrintCore.applyPark', () => {
  const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');
  const park = C.parkOf({ id: 12, name: 'Ambient Forest', address: '1 Oak St', city: 'Austin', province: 'TX', website: '', ork_url: '',
    days: [{ id: 3, recurrence: 'weekly', week_day: 'Saturday', week_of_month: 0, month_day: 0, week_interval: 0, time: '13:00:00',
      purpose: 'park-day', description: '', online: false, alternate: false, place: '' }] });
  assert.equal(park.parkId, 12);
  assert.equal(park.days[0].weekDay, 'Saturday');
  const d = P.applyPark(P.newDoc('recruit', { level: 'park' }), park);
  assert.equal(d.place.name, 'Ambient Forest');
  assert.equal(d.schedule.length, 1);
  assert.equal(d.schedule[0].on, true);
  assert.equal(d.fill.kind, 'park');
  assert.equal(d.fill.parkId, 12);
  assert.equal(C.parkOf({}), null);
});

test('getPath and setPath walk dotted doc paths', () => {
  const o = { text: { sign: { word: 'Troll' } } };
  assert.equal(C.getPath(o, 'text.sign.word'), 'Troll');
  assert.equal(C.getPath(o, 'text.nope.word'), undefined);
  C.setPath(o, 'text.sign.word', 'Feast');
  C.setPath(o, 'place.name', 'Camp');
  assert.deepEqual(o, { text: { sign: { word: 'Feast' } }, place: { name: 'Camp' } });
});

test('agoText reads minutes and hours', () => {
  assert.equal(C.agoText(0), 'just now');
  assert.equal(C.agoText(-5000), 'just now');
  assert.equal(C.agoText(60000), '1 minute ago');
  assert.equal(C.agoText(5 * 60000), '5 minutes ago');
  assert.equal(C.agoText(2 * 3600000), '2 hours ago');
  assert.equal(C.agoText(30 * 3600000), 'earlier');
});

test('a new design on an unbranded scope reaches the canvas on navy and Open Sans', () => {
  const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');
  const look = C.startLook(floorBrand);
  const d = P.newDoc('recruit', { level: 'park', brand: floorBrand });
  d.style.font = look.titleFont;
  d.style.bodyFont = look.bodyFont;
  const n = P.normalizeDoc(d);
  assert.deepEqual(n.style.fill.stops, ['#14285a']);
  assert.equal(n.style.font, 'open-sans');
  assert.equal(n.style.bodyFont, 'open-sans');
});

test('draftStep: a clean start never touches a stored draft (the new draft survives startJob without edits)', () => {
  // enterStudio schedules a draft write on every start; a clean doc this session never wrote leaves the key alone.
  assert.equal(C.draftStep(false, false, false), 'none');
  // An open Restore / Discard offer holds every write, dirty or not.
  assert.equal(C.draftStep(true, true, false), 'none');
  assert.equal(C.draftStep(false, true, true), 'none');
  // Dirty work is written; once written, a doc back at its saved state clears its own draft.
  assert.equal(C.draftStep(true, false, false), 'write');
  assert.equal(C.draftStep(true, false, true), 'write');
  assert.equal(C.draftStep(false, false, true), 'remove');
});

test('opensAsCopy: a copy, a template, or a design the person may not save opens as an unsaved copy', () => {
  const mine = { id: 44, is_copy: false, can: { save: true } };
  assert.equal(C.opensAsCopy(mine, false), false);
  assert.equal(C.opensAsCopy(mine, true), true, '&template= always copies');
  assert.equal(C.opensAsCopy({ id: 44, is_copy: true, can: { save: false } }, false), true);
  assert.equal(C.opensAsCopy({ id: 9, is_copy: false, is_template: true, can: { save: false } }, false), true, 'a member opening a template by &design=');
  assert.equal(C.opensAsCopy({ id: 44, is_copy: false }, false), false, 'no can block: the server decides on save');
  assert.equal(C.opensAsCopy(null, false), false);
});
