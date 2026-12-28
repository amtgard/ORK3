const test = require('node:test');
const assert = require('node:assert/strict');
const W = require('../../orkui/template/revised-frontend/script/imp/imp-post-words.js');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

test('every purpose opens on a layout the picker still offers', () => {
  assert.deepEqual(W.PURPOSES.map(p => p.key), ['event', 'practice', 'newcomer', 'congrats', 'thanks', 'news', 'photo']);
  for (const p of W.PURPOSES) assert.ok(C.LAYOUTS.some(l => l.key === p.layout && !l.retired), p.key);
  assert.equal(W.purpose('nope'), null);
});

test('when: weekday, date and time for one day; a range for more', () => {
  assert.equal(W.whenText({ start: '2027-01-16', end: '2027-01-16', time: '11:00' }), 'Sat, Jan 16 · 11 AM');
  assert.equal(W.whenText({ start: '2027-01-16', time: '00:00' }), 'Sat, Jan 16');
  assert.equal(W.whenText({ start: '2027-01-16', end: '2027-01-17', time: '11:00' }), 'Sat, Jan 16 – Sun, Jan 17');
  assert.equal(W.whenText({ start: '' }), '');
  assert.deepEqual(['12:00', '19:30', '09:00', '25:00', ''].map(W.clockText), ['Noon', '7:30 PM', '9 AM', '', '']);
});

test('where: the site for people who have never been, without the group name or a town twice', () => {
  assert.equal(W.placeText({ name: "Angler's Rift", address: '1300 Campus Dr', city: 'Catonsville', province: 'Maryland' }, "Angler's Rift"), '1300 Campus Dr, Catonsville, Maryland');
  assert.equal(W.placeText({ name: 'Leviathan Keep', city: 'Hampton', province: 'Virginia' }, 'Dragonspine'), 'Leviathan Keep, Hampton, Virginia');
  assert.equal(W.placeText({ address: '1300 Campus Dr, Catonsville, MD 21228, USA', city: 'Catonsville', province: 'Maryland' }), '1300 Campus Dr, Catonsville, MD');
  assert.equal(W.placeText(null), '');
});

test('park days in plain words, in-person park days first', () => {
  const day = o => Object.assign({ recurrence: 'weekly', weekDay: 'Saturday', time: '12:00', purpose: 'park-day' }, o);
  assert.equal(W.parkDayText(day({})), 'Saturdays · Noon');
  assert.equal(W.parkDayText(day({ recurrence: 'every-x-weeks', weekInterval: 2 })), 'Every other Saturday · Noon');
  assert.equal(W.parkDayText(day({ recurrence: 'week-of-month', weekOfMonth: 2 })), '2nd Saturday of the month · Noon');
  assert.equal(W.parkDayText(day({ recurrence: 'week-of-month', weekOfMonth: 5 })), 'Last Saturday of the month · Noon');
  assert.equal(W.parkDayText(day({ recurrence: 'monthly', monthDay: 11, time: '' })), '11th of every month');
  assert.equal(W.parkDayText({ recurrence: 'weekly' }), '');
  const list = W.parkDays({ address: '1 Park Rd', city: 'Town', province: 'Ohio', days: [day({ online: true, weekDay: 'Wednesday' }), day({ purpose: 'fighter-practice', weekDay: 'Friday' }), day({})] });
  assert.deepEqual(list.map(d => d.label), ['Saturdays · Noon', 'Fighter practice · Fridays · Noon', 'Wednesdays · Noon']);
  assert.deepEqual(list.map(d => d.place), ['1 Park Rd, Town, Ohio', '1 Park Rd, Town, Ohio', 'Online']);
});

test('caption: only facts that were given, then the credit, then the hashtags', () => {
  assert.equal(W.draftCaption({ purpose: 'event', title: 'Rift War XII', group: "Angler's Rift", when: 'Sat, Jan 16', place: 'Catonsville', fee: 15, url: 'https://x.test/e', credit: 'Photo: Sparrow', tags: '#Amtgard' }),
    "Join Angler's Rift for Rift War XII.\n\nWhen: Sat, Jan 16\nWhere: Catonsville\nCost: $15\nDetails: https://x.test/e\n\nPhoto: Sparrow\n\n#Amtgard");
  assert.equal(W.draftCaption({ purpose: 'congrats', title: 'Sir Aldric', award: 'Order of the Warrior', eyebrow: 'Congratulations' }), 'Congratulations to Sir Aldric: Order of the Warrior.');
  assert.equal(W.draftCaption({ purpose: 'thanks', title: 'Thank you', subtitle: 'To everyone who made it happen' }), 'Thank you. To everyone who made it happen.');
  assert.equal(W.draftCaption({ purpose: 'photo', credit: 'Photo: Sparrow' }), 'Photo: Sparrow');
  assert.equal(W.draftCaption({}), '');
});

test('the credit always travels with the caption', () => {
  assert.equal(W.withCredit('My words', 'Photo: Sparrow'), 'My words\n\nPhoto: Sparrow');
  assert.equal(W.withCredit('My words. photo: sparrow', 'Photo: Sparrow'), 'My words. photo: sparrow');
  assert.equal(W.withCredit('', 'Photo: Sparrow'), 'Photo: Sparrow');
  assert.equal(W.withCredit('My words', ''), 'My words');
});
