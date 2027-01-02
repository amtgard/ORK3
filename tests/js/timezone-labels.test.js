const test = require('node:test');
const assert = require('node:assert/strict');
const viewer = require('../../orkui/template/default/script/timezone-labels.js');

const label = (place, at, device, home) => viewer(device, home || '').suffix(place, at).trim();
const WINTER = '2027-01-09 13:00:00';
const SUMMER = '2027-07-10 13:00:00';

test('a local sees nothing', () => {
  assert.equal(label('America/Denver', WINTER, 'America/Denver', 'America/Denver'), '');
});
test('same clock under another name sees nothing', () => {
  assert.equal(label('America/Indiana/Indianapolis', SUMMER, 'America/New_York'), '');
  assert.equal(label('America/Detroit', WINTER, 'America/Toronto'), '');
});
test('another clock gets a short name, the same all year', () => {
  assert.equal(label('America/Denver', WINTER, 'America/New_York'), 'MT');
  assert.equal(label('America/Denver', SUMMER, 'America/New_York'), 'MT');
  assert.equal(label('America/New_York', WINTER, 'America/Chicago'), 'ET');
  assert.equal(label('America/Chicago', WINTER, 'America/New_York'), 'CT');
  assert.equal(label('America/Los_Angeles', WINTER, 'America/New_York'), 'PT');
  assert.equal(label('America/Juneau', SUMMER, 'America/New_York'), 'AKT');
});
test('a place that never changes its clock keeps its exact name, and only differs in season', () => {
  assert.equal(label('America/Phoenix', WINTER, 'America/Denver'), '');
  assert.equal(label('America/Phoenix', SUMMER, 'America/Denver'), 'MST');
  assert.equal(label('Pacific/Honolulu', WINTER, 'America/Denver'), 'HST');
});
test('either the device or the home park is enough', () => {
  assert.equal(label('America/Denver', WINTER, 'America/Denver', 'America/New_York'), 'MT', 'travelling to the event');
  assert.equal(label('America/New_York', WINTER, 'America/Denver', 'America/New_York'), 'ET', 'looking home from afar');
});
test('the title says when that is for the viewer', () => {
  const title = (place, at, device, home) => viewer(device, home || '').describe(place, at).title;
  assert.equal(title('America/Denver', WINTER, 'America/New_York'), '3:00 PM your time');
  assert.equal(title('America/Los_Angeles', '2027-01-09 23:30', 'America/New_York'), 'Sun 2:30 AM your time');
  assert.equal(title('America/Denver', WINTER, 'America/Denver', 'America/New_York'), '');
});
test('the clock change is judged at the time of the event', () => {
  // Denver springs forward at 2:00 AM on 2027-03-14; Phoenix does not.
  assert.equal(label('America/Denver', '2027-03-14 01:30', 'America/Phoenix'), '');
  assert.equal(label('America/Denver', '2027-03-14 03:30', 'America/Phoenix'), 'MT');
});
test('nothing to say without a timezone, a time or a known place', () => {
  assert.equal(label(null, WINTER, 'America/New_York'), '');
  assert.equal(label('America/Denver', '', 'America/New_York'), '');
  assert.equal(label('America/Denver', '0000-00-00 00:00:00', 'America/New_York'), '');
  assert.equal(label('Mars/Olympus', WINTER, 'America/New_York'), '');
  assert.equal(label('America/Denver', WINTER, '', ''), '');
});
test('today is the place\'s date, or the device\'s without a place', () => {
  const now = Date.UTC(2027, 1, 10, 5, 30);
  const today = (tz) => viewer('America/Denver', '').today(tz, now);
  assert.equal(today('America/New_York'), '2027-02-10');
  assert.equal(today('America/Chicago'), '2027-02-09');
  assert.equal(today(null), '2027-02-09');
  assert.equal(viewer('Asia/Tokyo', '').today(null, now), '2027-02-10');
});
test('wall is the clock at the event, for the schedule board', () => {
  const now = Date.UTC(2027, 1, 10, 5, 30, 45, 500);
  assert.equal(viewer('America/Denver', '').wall('America/New_York', now), '2027-02-10 00:30');
  assert.equal(viewer('America/Denver', '').wall(null, now), '2027-02-09 22:30');
});
