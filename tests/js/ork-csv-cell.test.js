// orkCsvCell (revised.js): exported text must not run as a spreadsheet formula.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const src = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/script/revised.js'), 'utf8');
const def = src.match(/window\.orkCsvCell = function\(v\) \{[\s\S]*?\n\};/);
const window = {};
new Function('window', def[0])(window);
const cell = window.orkCsvCell;

test('text that starts like a formula gets an apostrophe', () => {
	for (const v of ['=1+1', '+cmd', '-cmd|x', '@SUM(A1)', '\t=1']) assert.equal(cell(v), `"'${v}"`);
});
test('numbers, signed ones included, are left alone', () => {
	for (const v of ['-3', '+4.5', '12', -3, 0]) assert.equal(cell(v), `"${v}"`);
});
test('quotes are doubled', () => assert.equal(cell('Sir "Bob"'), '"Sir ""Bob"""'));
