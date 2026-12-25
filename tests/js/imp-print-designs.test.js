const test = require('node:test');
const assert = require('node:assert/strict');
const D = require('../../orkui/template/revised-frontend/script/imp/imp-print-designs.js');

// ImpPrintAjax/duplicate answers {design_id, next: {detail_id, start} | null};
// the lib's payload is {DesignId, Next: {DetailId, Start} | null}. Both read the same.
const withNext = { status: 0, design_id: 9, next: { detail_id: 1202, start: '2027-06-19' } };
const libWithNext = { DesignId: 9, Next: { DetailId: 1202, Start: '2027-06-19 09:00:00' } };
const noNext = { status: 0, design_id: 9, next: null };

test('Duplicate with a next occurrence, ticked, opens the copy on that occurrence', () => {
  assert.deepEqual(D.duplicateTarget(withNext, true), { design: 9, occ: 1202 });
  assert.deepEqual(D.duplicateTarget(libWithNext, true), { design: 9, occ: 1202 });
});

test('Duplicate unticked opens the copy only', () => {
  assert.deepEqual(D.duplicateTarget(withNext, false), { design: 9 });
  assert.deepEqual(D.duplicateTarget(libWithNext, false), { design: 9 });
});

test('Duplicate with Next null opens the copy only, whatever the tick', () => {
  assert.deepEqual(D.duplicateTarget(noNext, true), { design: 9 });
  assert.deepEqual(D.duplicateTarget(noNext, false), { design: 9 });
  assert.deepEqual(D.duplicateTarget({ DesignId: 9, Next: null }, true), { design: 9 });
});

test('a reply without a usable copy id gives null; a next without a detail id counts as none', () => {
  assert.equal(D.duplicateTarget({ status: 0, design_id: 0, next: null }, true), null);
  assert.equal(D.duplicateTarget(null, true), null);
  assert.deepEqual(D.duplicateTarget({ design_id: '9', next: { detail_id: 0, start: '2027-06-19' } }, true), { design: 9 });
  assert.equal(D.nextOf({ design_id: 9, next: { detail_id: 0 } }), null);
});

test('nextOf reads either shape', () => {
  assert.deepEqual(D.nextOf(withNext), { detailId: 1202, start: '2027-06-19' });
  assert.deepEqual(D.nextOf(libWithNext), { detailId: 1202, start: '2027-06-19 09:00:00' });
  assert.equal(D.nextOf(noNext), null);
});

test('the next occurrence date reads as a human date', () => {
  assert.equal(D.dateText('2027-06-19'), 'Saturday, June 19, 2027');
  assert.equal(D.dateText('2027-06-19 09:00:00'), 'Saturday, June 19, 2027');
  assert.equal(D.dateText(''), '');
  assert.equal(D.dateText('not a date'), '');
  assert.equal(D.dateText('2027-02-30'), '');
});

test('the option line names the date, and leaves it out when there is none', () => {
  assert.equal(D.nextOptionText('2027-06-19'), 'Use the next occurrence of this event (Saturday, June 19, 2027)');
  assert.equal(D.nextOptionText(''), 'Use the next occurrence of this event');
});

test('the delete question names the design', () => {
  assert.equal(D.deleteText('Spring War poster'), 'Delete “Spring War poster”? It leaves the Designs list for everyone.');
});

test('a duplicate row closed without opening the copy says the copy is kept', () => {
  assert.equal(D.copyKeptText('Spring War poster'), 'A copy of “Spring War poster” is saved. Reload the page to see it in the list.');
  assert.equal(D.copyKeptText(null), 'A copy of “” is saved. Reload the page to see it in the list.');
});

test('the photo a thumbnail needs is the doc’s first photo id', () => {
  assert.equal(D.thumbPhotoId({ photos: [{ id: 44, fx: 0.5 }, { id: 45 }] }), 44);
  assert.equal(D.thumbPhotoId({ photos: [] }), 0);
  assert.equal(D.thumbPhotoId({ photos: [{ id: 'x' }] }), 0);
  assert.equal(D.thumbPhotoId(null), 0);
});
