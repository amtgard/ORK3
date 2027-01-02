// The schedule widget as another website runs it: the script alone, one container, one answer.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SCRIPT = fs.readFileSync(path.join(__dirname, '../../orkui/template/embed/ork-schedule.js'), 'utf8');
const EVENT = { ok: true, name: 'War', date_label: 'Feb 25, 2027', park_name: 'Blackspire', days: [],
  timezone: 'America/Los_Angeles', timezone_label: 'PT', starts_at: '2027-02-25T12:00:00-08:00' };

async function subtitle(reader, answer) {
  const was = process.env.TZ;
  process.env.TZ = reader;
  try {
    const box = { getAttribute: k => (k === 'data-event' ? '1' : null), setAttribute() {}, innerHTML: '' };
    const el = () => ({ setAttribute() {}, appendChild() {}, style: {} });
    const script = { src: 'https://ork.example/orkui/template/embed/ork-schedule.js', getAttribute: () => null };
    const document = { currentScript: script, readyState: 'complete', head: el(), createElement: el, getElementById: () => null,
      querySelector: () => null, querySelectorAll: () => [box], getElementsByTagName: () => [script], createTextNode: el, addEventListener() {} };
    const fetch = async () => ({ ok: true, status: 200, json: async () => answer });
    vm.runInNewContext(SCRIPT, { document, window: { document, fetch }, fetch, Date, URL, console, setTimeout });
    await new Promise(r => setTimeout(r, 10));
    return (/ork-sched-date">([^<]*)</.exec(box.innerHTML) || [])[1];
  } finally {
    if (was === undefined) delete process.env.TZ; else process.env.TZ = was;
  }
}

test('a reader on the event\'s clock sees no timezone', async () => {
  assert.equal(await subtitle('America/Los_Angeles', EVENT), 'Feb 25, 2027 · Blackspire');
});
test('a reader on another clock is told whose times these are', async () => {
  assert.equal(await subtitle('America/New_York', EVENT), 'Feb 25, 2027 · Times are PT · Blackspire');
});
test('the clocks are compared on the day of the event', async () => {
  const phoenix = at => ({ ...EVENT, timezone_label: 'MST', starts_at: at });
  assert.equal(await subtitle('America/Denver', phoenix('2027-02-25T12:00:00-07:00')), 'Feb 25, 2027 · Blackspire');
  assert.equal(await subtitle('America/Denver', phoenix('2027-07-25T12:00:00-07:00')), 'Feb 25, 2027 · Times are MST · Blackspire');
});
test('an event with no known timezone shows no label', async () => {
  assert.equal(await subtitle('America/New_York', { ...EVENT, timezone: null, timezone_label: '', starts_at: null }), 'Feb 25, 2027 · Blackspire');
});
