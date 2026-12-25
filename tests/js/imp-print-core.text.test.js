const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');

const when = (o) => Object.assign({ mode: 'auto', start: '', end: '', startTime: '', endTime: '', showYear: true, h24: false, manual: '' }, o);

// ---- weekdayOf ----

test('weekdayOf cannot be wrong across a leap day', () => {
  assert.equal(P.weekdayOf('2028-02-29'), 'Tuesday');
  assert.equal(P.weekdayOf('2026-12-31'), 'Thursday');
});

test('weekdayOf across year ends, century rules and the epoch', () => {
  const cases = {
    '2027-01-01': 'Friday', '2024-12-31': 'Tuesday', '2025-01-01': 'Wednesday', '2000-02-29': 'Tuesday',
    '1900-03-01': 'Thursday', '2100-03-01': 'Monday', '1970-01-01': 'Thursday', '1969-12-31': 'Wednesday',
    '2027-03-13': 'Saturday', '2027-12-30': 'Thursday', '2028-01-01': 'Saturday'
  };
  for (const [iso, day] of Object.entries(cases)) assert.equal(P.weekdayOf(iso), day, iso);
});

test('weekdayOf refuses dates that do not exist', () => {
  for (const bad of ['2027-02-29', '1900-02-29', '2027-13-01', '2027-04-31', '2027-00-10', '2027-1-5', '', null, undefined, 'soon', '2027-06-11T10:00']) {
    assert.equal(P.weekdayOf(bad), '', String(bad));
  }
});

test('weekdayOf does not depend on the local time zone', () => {
  const saved = process.env.TZ;
  try {
    for (const tz of ['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'America/Los_Angeles']) {
      process.env.TZ = tz;
      assert.equal(P.weekdayOf('2027-03-13'), 'Saturday', tz);
    }
  } finally { if (saved === undefined) delete process.env.TZ; else process.env.TZ = saved; }
});

// ---- dateText ----

test('dateText: one day, with and without the year', () => {
  assert.equal(P.dateText(when({ start: '2027-03-13' })), 'Saturday, March 13, 2027');
  assert.equal(P.dateText(when({ start: '2027-03-13', showYear: false })), 'Saturday, March 13');
  assert.equal(P.dateText(when({ start: '2027-03-13', end: '2027-03-13' })), 'Saturday, March 13, 2027');
});

test('dateText: a range in one month', () => {
  assert.equal(P.dateText(when({ start: '2027-06-11', end: '2027-06-13' })), 'Fri–Sun · June 11–13, 2027');
  assert.equal(P.dateText(when({ start: '2027-06-11', end: '2027-06-13', showYear: false })), 'Fri–Sun · June 11–13');
});

test('dateText: a range across months', () => {
  assert.equal(P.dateText(when({ start: '2027-07-30', end: '2027-08-01' })), 'Fri, July 30 – Sun, Aug 1, 2027');
  assert.equal(P.dateText(when({ start: '2027-07-30', end: '2027-08-01', showYear: false })), 'Fri, July 30 – Sun, Aug 1');
});

test('dateText: a range across years always names both years unless the year is off', () => {
  assert.equal(P.dateText(when({ start: '2027-12-30', end: '2028-01-01' })), 'Thu, Dec 30, 2027 – Sat, Jan 1, 2028');
  assert.equal(P.dateText(when({ start: '2027-12-30', end: '2028-01-01', showYear: false })), 'Thu, Dec 30 – Sat, Jan 1');
});

test('dateText: an end before the start, or a bad end, prints the one day', () => {
  assert.equal(P.dateText(when({ start: '2027-03-13', end: '2027-03-10' })), 'Saturday, March 13, 2027');
  assert.equal(P.dateText(when({ start: '2027-03-13', end: '2027-02-30' })), 'Saturday, March 13, 2027');
});

test('dateText: no start date prints nothing; manual mode prints what was written', () => {
  assert.equal(P.dateText(when({})), '');
  assert.equal(P.dateText(when({ start: '2027-02-30' })), '');
  assert.equal(P.dateText(when({ mode: 'manual', start: '2027-03-13', manual: 'Samedi 13 mars' })), 'Samedi 13 mars');
  assert.equal(P.dateText(null), '');
});

// ---- timeText ----

test('timeText: one day', () => {
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '10:00', endTime: '17:00' })), '10 AM – 5 PM');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '10:00' })), '10 AM');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '10:30', endTime: '17:45' })), '10:30 AM – 5:45 PM');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '12:00', endTime: '13:05' })), 'Noon – 1:05 PM');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '00:30' })), '12:30 AM');
});

test('timeText: no start time prints nothing, even with an end time', () => {
  assert.equal(P.timeText(when({ start: '2027-03-13' })), '');
  assert.equal(P.timeText(when({ start: '2027-03-13', endTime: '17:00' })), '');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '25:00' })), '');
});

test('timeText: several days', () => {
  assert.equal(P.timeText(when({ start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '17:00' })), 'Starts Fri 10 AM · Ends Sun 5 PM');
  assert.equal(P.timeText(when({ start: '2027-06-11', end: '2027-06-13', startTime: '18:30' })), 'Starts Fri 6:30 PM');
});

test('timeText: 24-hour', () => {
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '10:00', endTime: '17:00', h24: true })), '10:00 – 17:00');
  assert.equal(P.timeText(when({ start: '2027-03-13', startTime: '12:00', h24: true })), '12:00');
  assert.equal(P.timeText(when({ start: '2027-06-11', end: '2027-06-13', startTime: '09:05', endTime: '17:00', h24: true })), 'Starts Fri 09:05 · Ends Sun 17:00');
});

// ---- dateTile ----

test('dateTile: one day, a range in one month, across months', () => {
  assert.deepEqual(P.dateTile(when({ start: '2027-03-13' })), { day: '13', mon: 'MAR' });
  assert.deepEqual(P.dateTile(when({ start: '2027-06-11', end: '2027-06-13' })), { day: '11–13', mon: 'JUN' });
  assert.deepEqual(P.dateTile(when({ start: '2027-07-30', end: '2027-08-01' })), { day: '30', mon: 'JUL' });
  assert.deepEqual(P.dateTile(when({})), { day: '', mon: '' });
  assert.deepEqual(P.dateTile(when({ mode: 'manual', start: '2027-03-13', manual: 'Some Saturday' })), { day: '', mon: '' });
});

// ---- scheduleLine ----

const day = (o) => Object.assign({ id: 1, on: true, recurrence: 'weekly', weekDay: 'Saturday', weekOfMonth: 0, monthDay: 0, weekInterval: 0, time: '', purpose: 'park-day', description: '', online: false, alternate: false, place: '' }, o);

test('scheduleLine: the PS-06 examples', () => {
  assert.equal(P.scheduleLine(day({ time: '13:00' })), 'Every Saturday · 1 PM');
  assert.equal(P.scheduleLine(day({ purpose: 'fighter-practice', weekDay: 'Wednesday', time: '18:00' })), 'Fighter practice · Wednesdays 6 PM');
  assert.equal(P.scheduleLine(day({ recurrence: 'week-of-month', weekDay: 'Sunday', weekOfMonth: 2, time: '12:00' })), '2nd Sunday of the month · Noon');
  assert.equal(P.scheduleLine(day({ recurrence: 'every-x-weeks', weekDay: 'Thursday', weekInterval: 2, time: '19:00' })), 'Every other Thursday · 7 PM');
  assert.equal(P.scheduleLine(day({ purpose: 'arts-day', weekDay: 'Sunday', time: '14:00' })), 'Arts day · Sundays 2 PM');
});

test('scheduleLine: monthly, interval 3, week 5, ordinals', () => {
  assert.equal(P.scheduleLine(day({ recurrence: 'monthly', monthDay: 15, time: '19:00' })), 'The 15th of every month · 7 PM');
  assert.equal(P.scheduleLine(day({ recurrence: 'monthly', monthDay: 1, time: '19:00' })), 'The 1st of every month · 7 PM');
  assert.equal(P.scheduleLine(day({ recurrence: 'monthly', monthDay: 22 })), 'The 22nd of every month');
  assert.equal(P.scheduleLine(day({ recurrence: 'monthly', monthDay: 13 })), 'The 13th of every month');
  assert.equal(P.scheduleLine(day({ recurrence: 'every-x-weeks', weekDay: 'Thursday', weekInterval: 3, time: '19:00' })), 'Every 3 weeks on Thursday · 7 PM');
  assert.equal(P.scheduleLine(day({ recurrence: 'week-of-month', weekDay: 'Friday', weekOfMonth: 5, time: '18:30' })), 'Last Friday of the month · 6:30 PM');
  assert.equal(P.scheduleLine(day({ recurrence: 'week-of-month', weekDay: 'Friday', weekOfMonth: 3 })), '3rd Friday of the month');
});

test('scheduleLine: online, alternate place, empty time, other with and without a description', () => {
  assert.equal(P.scheduleLine(day({ online: true, time: '19:00' })), 'Every Saturday · 7 PM · Online');
  assert.equal(P.scheduleLine(day({ alternate: true, place: '12 Mill Rd, Rivermoor', time: '13:00' })), 'Every Saturday · 1 PM · 12 Mill Rd, Rivermoor');
  assert.equal(P.scheduleLine(day({ alternate: false, place: '12 Mill Rd', time: '13:00' })), 'Every Saturday · 1 PM');
  assert.equal(P.scheduleLine(day({})), 'Every Saturday');
  assert.equal(P.scheduleLine(day({ purpose: 'fighter-practice', weekDay: 'Wednesday' })), 'Fighter practice · Wednesdays');
  assert.equal(P.scheduleLine(day({ purpose: 'other', description: 'Garb workshop', weekDay: 'Tuesday', time: '19:00' })), 'Garb workshop · Tuesdays 7 PM');
  assert.equal(P.scheduleLine(day({ purpose: 'other', weekDay: 'Tuesday', time: '19:00' })), 'Every Tuesday · 7 PM');
});

test('scheduleLine: 24-hour, and the server\'s PascalCase park-day rows', () => {
  assert.equal(P.scheduleLine(day({ time: '13:00' }), true), 'Every Saturday · 13:00');
  assert.equal(P.scheduleLine(day({ time: '12:00' }), true), 'Every Saturday · 12:00');
  assert.equal(P.scheduleLine({ ParkDayId: 4, Recurrence: 'weekly', WeekDay: 'Saturday', Time: '13:00', Purpose: 'park-day', Online: false, Alternate: false, Place: '' }), 'Every Saturday · 1 PM');
  assert.equal(P.scheduleLine(day({ weekDay: 'Caturday' })), '');
});

// ---- fee, place, url ----

test('feeText: a null fee prints nothing', () => {
  assert.equal(P.feeText(null), '');
  assert.equal(P.feeText(undefined), '');
});

test('feeText: label, symbol, cents only when there are cents, and never $0', () => {
  assert.equal(P.feeText({ amount: 15, label: 'Site fee', symbol: '$' }), 'Site fee: $15');
  assert.equal(P.feeText({ amount: 12.5, label: 'Site fee', symbol: '$' }), 'Site fee: $12.50');
  assert.equal(P.feeText({ amount: 15.0, label: 'Gate', symbol: '€' }), 'Gate: €15');
  assert.equal(P.feeText({ amount: 7.25 }), 'Site fee: $7.25');
  assert.equal(P.feeText({ amount: 0, label: 'Site fee', symbol: '$' }), '');
  assert.equal(P.feeText({ amount: 'x' }), '');
});

test('placeLines: name then the address line, at most two lines', () => {
  assert.deepEqual(P.placeLines({ name: 'Old Mill Park', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' }), ['Old Mill Park', '12 Mill Rd, Rivermoor, TX']);
  assert.deepEqual(P.placeLines({ name: '', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' }), ['12 Mill Rd', 'Rivermoor, TX']);
  assert.deepEqual(P.placeLines({ name: 'Old Mill Park', address: '', city: '', province: '' }), ['Old Mill Park']);
  assert.deepEqual(P.placeLines({ name: '', address: '', city: 'Rivermoor', province: '' }), ['Rivermoor']);
  assert.deepEqual(P.placeLines(null), []);
  assert.deepEqual(P.placeLines({ Name: 'Old Mill Park', Address: '12 Mill Rd', City: 'Rivermoor', Province: 'TX' }), ['Old Mill Park', '12 Mill Rd, Rivermoor, TX']);
});

test('placeLines: a pasted whole address does not get its city and state again', () => {
  const p = (address, city, province) => P.placeLines({ name: 'Park', address, city, province })[1];
  assert.equal(p('1 Mill Rd, Rivermoor, TX 78701, USA', 'Rivermoor', 'Texas'), '1 Mill Rd, Rivermoor, TX 78701');
  assert.equal(p('1 Mill Rd, Rivermoor', 'Rivermoor', 'Texas'), '1 Mill Rd, Rivermoor, Texas');
  assert.equal(p('1 Mill Rd, Rivermoor, Texas', 'Rivermoor', 'Texas'), '1 Mill Rd, Rivermoor, Texas');
  assert.equal(p('Rivermoor, TX', 'Rivermoor', 'Texas'), 'Rivermoor, TX');
  assert.equal(p('5 Rivermoor St', 'Rivermoor', 'Texas'), '5 Rivermoor St, Rivermoor, Texas');
  assert.equal(p('Rivermoor St', 'Rivermoor', 'Texas'), 'Rivermoor St, Rivermoor, Texas');
});

test('shortUrl drops the scheme, www. and the ORK file name, and nothing else', () => {
  assert.equal(P.shortUrl('https://ork.amtgard.com/orkui/index.php?Route=Event/detail/12345'), 'ork.amtgard.com/orkui/?Route=Event/detail/12345');
  assert.equal(P.shortUrl('https://example.org/index.php?Route=x'), 'example.org/index.php?Route=x');
  assert.equal(P.shortUrl('http://www.rivermoor.example.org/join'), 'rivermoor.example.org/join');
  assert.equal(P.shortUrl('HTTPS://WWW.Example.org/'), 'Example.org');
  assert.equal(P.shortUrl('https://amtgard.com/'), 'amtgard.com');
  assert.equal(P.shortUrl('https://amtgard.com/a/'), 'amtgard.com/a/');
  assert.equal(P.shortUrl(''), '');
  assert.equal(P.shortUrl(null), '');
});

// ---- slug and fileName ----

test('slug: lowercase ASCII, accents folded, emoji dropped, at most 40 characters', () => {
  assert.equal(P.slug('Spring War'), 'spring-war');
  assert.equal(P.slug('  Crème Brûlée  Fête! '), 'creme-brulee-fete');
  assert.equal(P.slug('Straße Ærø Łódź'), 'strasse-aero-lodz');
  assert.equal(P.slug('🔥 Fire 🐉 Dragon 🔥'), 'fire-dragon');
  assert.equal(P.slug('🔥🐉'), '');
  assert.equal(P.slug(''), '');
  const long = P.slug('The Exceedingly Long Name Of A Park That Goes On And On');
  assert.ok(long.length <= 40);
  assert.ok(!long.endsWith('-'));
  assert.equal(long, 'the-exceedingly-long-name-of-a-park-that');
});

test('fileName: the marketing examples', () => {
  assert.equal(P.fileName('Rivermoor', 'Spring War', 'letter', 'shop', 'pdf'), 'rivermoor-spring-war-letter-shop.pdf');
  assert.equal(P.fileName('Rivermoor', 'Spring War', 'quarter_letter', 'home', 'pdf', 4), 'rivermoor-spring-war-quarter-letter-4up-home.pdf');
  assert.equal(P.fileName('Rivermoor', 'Spring War', 'quarter_letter', 'home', '.PNG', 0), 'rivermoor-spring-war-quarter-letter-home.png');
});

test('fileName: an empty title falls back to the job key, else "flyer"; an empty group is left out', () => {
  assert.equal(P.fileName('Rivermoor', '', 'letter', 'home', 'pdf', 0, 'event_poster'), 'rivermoor-event-poster-letter-home.pdf');
  assert.equal(P.fileName('Rivermoor', '🔥', 'letter', 'home', 'pdf'), 'rivermoor-flyer-letter-home.pdf');
  assert.equal(P.fileName('', 'Spring War', 'a4', 'shop', 'pdf'), 'spring-war-a4-shop.pdf');
  assert.equal(P.fileName('Barony of the Exceedingly Long Name Of A Park', 'Spring War', 'letter', 'home', 'pdf'), 'barony-of-the-exceedingly-long-name-of-a-spring-war-letter-home.pdf');
});
