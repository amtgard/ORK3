const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const lines = s => s.split('\r\n');
test('floating times, structure, CRLF', () => {
  const s = C.buildIcs({ items: [{ uid: 'evm-1@amtgard.com', title: 'Court', start: '2026-11-21 20:30', end: '2026-11-21 22:00',
    location: 'Pavilion', description: 'a', url: 'https://x.org' }], now: new Date(Date.UTC(2026, 10, 1, 4, 5, 6)) });
  const l = lines(s);
  assert.equal(l[0], 'BEGIN:VCALENDAR');
  assert.ok(l.includes('VERSION:2.0') && l.includes('PRODID:-//Amtgard ORK//Event Mode//EN') && l.includes('CALSCALE:GREGORIAN'));
  assert.ok(l.includes('DTSTART:20261121T203000') && l.includes('DTEND:20261121T220000'));
  assert.ok(l.includes('DTSTAMP:20261101T040506Z'), 'DTSTAMP is when the file was made, in UTC');
  assert.equal(l[l.length - 2], 'END:VCALENDAR');
  assert.ok(!/\n/.test(s.replace(/\r\n/g, '')));
});
test('DTSTAMP defaults to the current time', () => {
  const s = C.buildIcs({ items: [{ uid: 'u', title: 't', start: '2026-11-21 20:30', end: '' }] });
  const m = /DTSTAMP:(\d{4})(\d\d)(\d\d)T(\d\d)(\d\d)(\d\d)Z\r\n/.exec(s);
  assert.ok(m && Math.abs(Date.UTC(+m[1], m[2] - 1, +m[3], +m[4], +m[5], +m[6]) - Date.now()) < 5000);
});
test('escaping', () => {
  const s = C.buildIcs({ items: [{ uid: 'u', title: 'a,b;c\\d', start: '2026-11-21 20:30', end: '', description: 'l1\nl2' }] });
  assert.ok(s.includes('SUMMARY:a\\,b\\;c\\\\d'));
  assert.ok(s.includes('DESCRIPTION:l1\\nl2'));
});
test('end fallback to +60 min, including past midnight', () => {
  assert.ok(C.buildIcs({ items: [{ uid: 'u', title: 't', start: '2026-11-21 23:30', end: '2026-11-21 23:00' }] }).includes('DTEND:20261122T003000'));
});
test('folding a 200-char title at 75 octets', () => {
  const s = C.buildIcs({ items: [{ uid: 'u', title: 'é'.repeat(200), start: '2026-11-21 20:30', end: '' }] });
  s.split('\r\n').forEach(l => assert.ok(Buffer.byteLength(l) <= 75, l));
  const unfolded = s.replace(/\r\n /g, '');
  assert.ok(unfolded.includes('SUMMARY:' + 'é'.repeat(200)));
  assert.ok(s.includes('\r\n é'));
});
test('slug', () => assert.equal(C.slug('Crystal Groves Midreign!'), 'crystal-groves-midreign'));
