const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

const me = (o) => Object.assign({ MundaneId: 1, ClassName: 'Bard', SignedIn: false, SignedInDates: [] }, o || {});

// ---- #15 welcome toast
test('welcomeMessage: welcome=1 greets; welcome=class says staff record today', () => {
  assert.equal(C.welcomeMessage('1', me(), 'Midreign'), 'You\u2019re signed in as Bard. Welcome to Midreign!');
  assert.equal(C.welcomeMessage('class', me({ ClassName: 'Healer' }), 'Midreign'),
    'Class updated to Healer. Today\u2019s sign-in is recorded by event staff.');
  assert.equal(C.welcomeMessage('1', null, 'Midreign'), 'You\u2019re signed in as a player. Welcome to Midreign!');
  assert.equal(C.welcomeMessage('', me(), 'Midreign'), '');
  assert.equal(C.welcomeMessage('yes', me(), 'Midreign'), '');
});
test('welcomeFlag: reads 1 or class from the query, not the hash', () => {
  assert.equal(C.welcomeFlag('https://x/orkui/index.php?Route=EventMode/index/1/2&welcome=1#today'), '1');
  assert.equal(C.welcomeFlag('https://x/orkui/index.php?Route=EventMode/index/1/2&welcome=class'), 'class');
  assert.equal(C.welcomeFlag('https://x/orkui/index.php?Route=EventMode/index/1/2&welcome=2'), '');
  assert.equal(C.welcomeFlag('https://x/orkui/index.php?Route=EventMode/index/1/2#welcome=1'), '');
  assert.equal(C.welcomeFlag('https://x/orkui/index.php?Route=EventMode/index/1/2'), '');
});
test('stripParam: removes welcome wherever it sits and keeps the hash', () => {
  const b = 'https://x/orkui/index.php?Route=EventMode/index/1/2';
  assert.equal(C.stripParam(b + '&welcome=1#today', 'welcome'), b + '#today');
  assert.equal(C.stripParam(b + '&welcome=class', 'welcome'), b);
  assert.equal(C.stripParam(b + '&welcome=1&x=2#people', 'welcome'), b + '&x=2#people');
  assert.equal(C.stripParam('https://x/p?welcome=1&Route=a', 'welcome'), 'https://x/p?Route=a');
  assert.equal(C.stripParam(b + '#today', 'welcome'), b + '#today');
});

// ---- #15 status card copy (board day Sat 2026-11-21)
const SAT = '2026-11-21';
test('signinStatus: signed in today', () => {
  const s = C.signinStatus(me({ SignedIn: true, SignedInDates: ['2026-11-20', SAT] }), SAT, 'live');
  assert.equal(s.text, 'Signed in today as Bard');
  assert.equal(s.tone, 'ok');
});
test('signinStatus: signed in Friday, not today, while live -> not counted today', () => {
  const s = C.signinStatus(me({ SignedIn: true, SignedInDates: ['2026-11-20'] }), SAT, 'live');
  assert.equal(s.text, 'Signed in earlier (Fri) \u00b7 not counted today');
  assert.match(s.sub, /scan at the gate or ask a staffer/i);
  assert.doesNotMatch(s.text, /signed in today/i);
  assert.equal(s.tone, 'warn');
});
test('signinStatus: signed in with no dates still says not counted today', () => {
  const s = C.signinStatus(me({ SignedIn: true }), SAT, 'live');
  assert.equal(s.text, 'Signed in earlier \u00b7 not counted today');
});
test('signinStatus: event over -> plain signed in, no nudge', () => {
  const s = C.signinStatus(me({ SignedIn: true, SignedInDates: ['2026-11-20'] }), '2026-11-23', 'ended');
  assert.equal(s.text, 'Signed in (Fri)');
  assert.equal(s.tone, 'ok');
  assert.equal(s.sub, '');
});
test('signinStatus: not signed in live/upcoming/ended', () => {
  assert.equal(C.signinStatus(me(), SAT, 'live').text, 'Not signed in yet');
  assert.equal(C.signinStatus(me(), SAT, 'live').tone, 'warn');
  assert.equal(C.signinStatus(me(), SAT, 'upcoming').tone, '');
  assert.equal(C.signinStatus(me(), SAT, 'upcoming').text, 'Sign-in opens at the event');
  assert.equal(C.signinStatus(me(), SAT, 'ended'), null);
  assert.equal(C.signinStatus(null, SAT, 'live'), null);
});
test('welcome=class toast and the card agree (neither claims today is counted)', () => {
  const m = me({ SignedIn: true, SignedInDates: ['2026-11-20'], ClassName: 'Healer' });
  assert.doesNotMatch(C.welcomeMessage('class', m, 'Midreign'), /signed in as/i);
  assert.match(C.signinStatus(m, SAT, 'live').text, /not counted today/);
});

// ---- Today paperwork rule: signed in today -> no RSVP; never RSVP after the event
test('showRsvp: hidden once signed in today, and after the event ends', () => {
  assert.equal(C.showRsvp(me({ SignedIn: true, SignedInDates: [SAT] }), SAT, 'live'), false);
  assert.equal(C.signedInToday(me({ SignedIn: true, SignedInDates: [SAT] }), SAT), true);
  assert.equal(C.showRsvp(me(), SAT, 'live'), true, 'not signed in yet');
  assert.equal(C.showRsvp(me({ SignedIn: true, SignedInDates: ['2026-11-20'] }), SAT, 'live'), true, 'signed in earlier only');
  assert.equal(C.showRsvp(me(), SAT, 'upcoming'), true);
  assert.equal(C.showRsvp(me(), '2026-11-23', 'ended'), false);
  assert.equal(C.showRsvp(me({ SignedIn: true, SignedInDates: ['2026-11-20'] }), '2026-11-23', 'ended'), false);
  assert.equal(C.showRsvp(null, SAT, 'live'), false);
  assert.equal(C.signedInToday(null, SAT), false);
});
