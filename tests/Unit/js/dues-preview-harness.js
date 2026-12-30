/*
  Runs calculateDuesUntil() from Admin_player.tpl, already rendered by PHP, and
  prints the text it puts beside the date field. Driven by
  tests/Unit/DuesPreviewScriptTest.php, with the function on stdin:

    node dues-preview-harness.js <dues from> <terms>
*/
'use strict';

var vm = require('vm');
var shown = '';
var context = {
    $: function (selector) {
        return {
            val: function () { return process.argv[3]; },
            html: function (text) { if (selector === '#showDateUntil') shown = text; }
        };
    }
};
vm.runInNewContext(require('fs').readFileSync(0, 'utf8') + '\ncalculateDuesUntil(from);', Object.assign(context, { from: process.argv[2] }));
process.stdout.write(JSON.stringify(shown));
