/* ============================================================
   ORK3 Survey — the "split by" control  (survey-split.js)

   Drives one _survey_split_field.tpl, on the results page and in the
   crosstabs explorer. A split is what the server's
   SurveyCrosstab::normalizeSplit() takes: {by:'tenure'|'kingdom'},
   {by:'knighthood',knights}, {by:'award',award,cuts,knights} or
   {by:'question',question_id}.
   ============================================================ */
(function () {
    'use strict';

    /* "4, 8" => [4, 8]: the ranks that start a new group, as the server
       normalizes them. Five knighthoods beside the ranks leave room for three
       rank groups (the results charts draw eight). */
    function parseCuts(text, knights) {
        var cuts = [];
        (String(text).match(/\d+/g) || []).forEach(function (t) {
            var v = parseInt(t, 10);
            if (v >= 1 && v <= 99 && cuts.indexOf(v) === -1) { cuts.push(v); }
        });
        cuts.sort(function (a, b) { return a - b; });
        return (cuts.length ? cuts : [4, 8]).slice(0, knights === 'each' ? 2 : 7);
    }

    function cutsPreview(cuts) {
        return [0].concat(cuts).map(function (min, i, all) {
            if (i === all.length - 1) { return min + ' or more'; }
            var max = all[i + 1] - 1;
            return max === min ? String(min) : min + '–' + max;
        }).join(', ');
    }

    function has(select, value) {
        return Array.prototype.some.call(select.options, function (o) { return o.value === value && !o.disabled; });
    }

    /* Returns null when the page has no such control. */
    function control(selectId, prefix) {
        var $ = function (id) { return document.getElementById(id); };
        var by = $(selectId);
        if (!by) { return null; }
        var award = $(prefix + '-award');   /* absent: question splits only */
        var cuts = $(prefix + '-cuts');
        var kn = $(prefix + '-knights');

        /* Show only the options the picked split uses. */
        function sync() {
            if (!award) { return; }
            var opt = award.selectedOptions[0];
            var isAward = by.value === 'p:award';
            var isKnights = by.value === 'p:knighthood';
            $(prefix + '-award-wrap').hidden = !isAward;
            $(prefix + '-cuts-wrap').hidden = !(isAward && opt && opt.hasAttribute('data-is-ladder'));
            $(prefix + '-knights-wrap').hidden = !(isKnights ||
                (isAward && opt && opt.value && !opt.hasAttribute('data-knight')));
            /* A knighthood split always has a "No knighthood" group beside it. */
            kn.options[0].hidden = kn.options[0].disabled = isKnights;
            if (isKnights && kn.value === 'none') { kn.value = 'any'; }
            $(prefix + '-cuts-hint').textContent = 'Groups: ' + cutsPreview(parseCuts(cuts.value, kn.value));
        }

        function read() {
            var v = by.value;
            if (!v) { return null; }
            if (v.slice(0, 2) !== 'p:') { return { by: 'question', question_id: parseInt(v, 10) }; }
            var split = { by: v.slice(2) };
            if (split.by === 'knighthood') { split.knights = kn.value === 'each' ? 'each' : 'any'; }
            if (split.by === 'award') {
                split.award = award.value;
                split.knights = $(prefix + '-knights-wrap').hidden ? 'none' : kn.value;
                split.cuts = parseCuts(cuts.value, split.knights);
            }
            return split;
        }

        /* Whether this control has the split, and the award it names. */
        function offers(split) {
            return !!split && has(by, split.by === 'question' ? String(split.question_id) : 'p:' + split.by) &&
                (split.by !== 'award' || (!!split.award && has(award, split.award)));
        }

        /* A split the control does not offer leaves it empty. */
        function write(split) {
            split = offers(split) ? split : {};
            var want = split.by === 'question' ? String(split.question_id) : (split.by ? 'p:' + split.by : '');
            by.value = want;
            if (award) {
                award.value = split.award || '';
                cuts.value = (Array.isArray(split.cuts) && split.cuts.length ? split.cuts : [4, 8]).join(', ');
                kn.value = ['any', 'each'].indexOf(split.knights) !== -1 ? split.knights : 'none';
            }
            sync();
        }

        if (award) {
            /* The searchable award picker; the plain grouped select still works without it. */
            if (typeof window.awInitPicker === 'function') { window.awInitPicker(award); }
            [by, award, kn].forEach(function (el) { el.addEventListener('change', sync); });
            cuts.addEventListener('input', sync);
        }

        return {
            read : read,
            write: write,
            sync : sync,
            offers: offers,
            /* "An award…" with none chosen yet. */
            incomplete: function () { return by.value === 'p:award' && !award.value; },
            openPicker: function () { (award._awTrigger || award).click(); }
        };
    }

    window.SvSplit = { control: control, parseCuts: parseCuts, cutsPreview: cutsPreview };
})();
