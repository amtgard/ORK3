// Wave C (foldables): the viewport-segment CSS contract, plus the small wide follow-ups
// (day switch keeps / re-defaults the Agenda selection; People counts line without the
// duplicate "signed in" count in wide mode).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

const CSS = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/style/event-mode.css'), 'utf8');

// The body of the first @media block whose prelude is exactly `q` (brace-matched).
function block(q) {
  const i = CSS.indexOf('@media ' + q + ' {');
  if (i < 0) return null;
  let d = 0, j = CSS.indexOf('{', i);
  for (let k = j; k < CSS.length; k++) {
    if (CSS[k] === '{') d++;
    else if (CSS[k] === '}' && --d === 0) return CSS.slice(j + 1, k);
  }
  return null;
}
const BOOK = block(C.WIDE_MQ + ' and (horizontal-viewport-segments: 2)');
const FLEX = block(C.WIDE_MQ + ' and (vertical-viewport-segments: 2)');

test('segment blocks exist and are narrowed by the wide trigger (never apply to phones)', () => {
  assert.ok(BOOK, 'book posture block');
  assert.ok(FLEX, 'flex mode block');
  // No segment query anywhere outside the wide trigger.
  const qs = CSS.match(/@media[^{]*viewport-segments[^{]*\{/g) || [];
  assert.equal(qs.length, 2);
  qs.forEach((q) => assert.ok(q.includes(C.WIDE_MQ), q));
});

test('book posture: env() segment edges, each with a centre-fold fallback', () => {
  assert.match(BOOK, /--evm-seg0-end:\s*env\(viewport-segment-right 0 0, 50vw\)/);
  assert.match(BOOK, /--evm-seg1-start:\s*env\(viewport-segment-left 1 0, 50vw\)/);
  assert.match(BOOK, /--evm-seg1-w:\s*env\(viewport-segment-width 1 0, 50vw\)/);
  // The hinge gutter is the real gap between the segments (0 on a Fold) plus padding each side.
  assert.match(BOOK, /--evm-hinge:\s*calc\(var\(--evm-seg1-start\) - var\(--evm-seg0-end\)\)/);
  assert.match(BOOK, /--evm-seg-gap:\s*calc\(var\(--evm-hinge\) \+ 2 \* var\(--evm-hinge-pad\)\)/);
  // Every env() in both blocks carries a fallback.
  (BOOK + FLEX).match(/env\(viewport-segment[^)]*\)/g).forEach((e) => assert.ok(e.includes(','), 'fallback missing: ' + e));
});

test('book posture: every tab pair, the Agenda split, chrome and dialogs are mapped to a segment', () => {
  ['today', 'feast', 'people', 'info'].forEach((t) => assert.ok(BOOK.includes('.evm-body-' + t + '.evm-two-col'), t));
  assert.match(BOOK, /grid-template-columns:\s*var\(--evm-seg-col0\) minmax\(0, 1fr\);\s*column-gap:\s*var\(--evm-seg-gap\)/);
  assert.match(BOOK, /--evm-master-w:\s*var\(--evm-seg-col0\)/);
  assert.match(BOOK, /--evm-pane-gap:\s*var\(--evm-seg-gap\)/);
  assert.match(BOOK, /\.evm-masthead \{ grid-column: 1;/, 'the Today masthead no longer spans the fold');
  assert.match(BOOK, /\.evm-appbar-menu \{ right:/, 'menu button in segment 1');
  assert.match(BOOK, /\.evm-toast \{ left: calc\(var\(--evm-seg1-start\) \+ var\(--evm-seg1-w\) \/ 2\)/);
  assert.match(BOOK, /\.evm-sheet \{ padding-left: calc\(var\(--evm-seg1-start\)/, 'dialogs centre in segment 1');
  assert.match(BOOK, /\.evm-status,\s*body\.evm-body \.evm-env \{ padding-right:/);
});

test('flex mode: no new layout, rail under the hinge, dialogs centre in the top segment', () => {
  assert.ok(!/grid-template-columns/.test(FLEX), 'flex mode keeps the wide columns');
  assert.match(FLEX, /--evm-seg0-bottom:\s*env\(viewport-segment-bottom 0 0, 50vh\)/);
  assert.match(FLEX, /--evm-seg1-top:\s*env\(viewport-segment-top 0 1, 50vh\)/);
  assert.match(FLEX, /\.evm-tabbar \{ padding-top: max\(12px, calc\(var\(--evm-seg1-top\) - var\(--evm-sticky-top\) \+ 12px\)\)/);
  assert.match(FLEX, /\.evm-act-grid \{ margin-top: auto; \}/, 'detail actions at the pane foot');
  assert.match(FLEX, /\.evm-sheet \{ padding-bottom: calc\(100vh - var\(--evm-seg0-bottom\)/);
});

test('agendaKeepSelOnDay: keep on the same day or while searching; else re-default', () => {
  assert.equal(C.agendaKeepSelOnDay('2026-12-19', '2026-12-19', false), true);
  assert.equal(C.agendaKeepSelOnDay('2026-12-19', '2026-12-20', false), false);
  assert.equal(C.agendaKeepSelOnDay('2026-12-19', '2026-12-20', true), true);
  assert.equal(C.agendaKeepSelOnDay(null, '2026-12-20', false), false);
  assert.equal(C.agendaKeepSelOnDay('', '', false), false);
});

test('peopleCountsLine: phone keeps the full line; wide drops the count the pane heading shows', () => {
  assert.equal(C.peopleCountsLine(80, 30, 21, false), '80 signed in \u00b7 30 here today \u00b7 21 going');
  assert.equal(C.peopleCountsLine(80, 30, 21, true), '30 here today \u00b7 21 going');
  assert.equal(C.peopleCountsLine(5, null, 2, false), '5 signed in \u00b7 2 going');
  assert.equal(C.peopleCountsLine(5, null, 2, true), '2 going');
  assert.equal(C.peopleCountsLine(0, 0, 0, false), '0 signed in \u00b7 0 here today \u00b7 0 going');
});
