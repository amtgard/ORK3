#!/usr/bin/env node
'use strict';
/*
 * Hardcoded colour check for the orkui stylesheets and templates.
 *
 * Colours belong in the --ork-* variables (default/style/tokens.css and the
 * :root / dark pair at the top of default/style/orkui.css), so that a theme can
 * change them in one place. Thousands of older hardcoded colours are still in
 * the tree. This check does not complain about those: it compares against a git
 * base and fails only on colours a change ADDS, so the total can only go down.
 *
 * Usage:
 *   node bin/check-css-colors.js                 working tree vs merge-base with origin/master
 *   node bin/check-css-colors.js --base <ref>    working tree vs merge-base with <ref>
 *   node bin/check-css-colors.js --staged        index vs HEAD (the pre-commit hook)
 *   node bin/check-css-colors.js --report        what is left to convert, by file
 *   node bin/check-css-colors.js --catalog       the intentional colours, with live counts
 *   node bin/check-css-colors.js --write-docs    refresh the table in docs/css-colors.md
 *
 * What counts: hex, rgb()/hsl()/... with literal numbers, and named colours, in
 * .css files, <style> blocks and style="" attributes under orkui/template.
 *
 * What does not:
 *   - custom property definitions (--x: #abc): naming a colour is the goal
 *   - fallbacks inside var(--x, #abc)
 *   - rules listed in docs/css-intentional-colors.json
 *   - @media print (ink on paper is never themed)
 *   - black or white with alpha in shadows
 *   - masks (only their opacity shows)
 *   - the Orkremental game page
 *   - a line, or a rule whose opening line is, marked: color-ok: <reason>
 *     in a CSS comment. The reason is required.
 *
 * It also fails on any var(--ork-*) that nothing defines, whenever it was added.
 *
 * Not covered: colours in .js files (charts, canvas, HTML built in scripts).
 *
 * Needs node and git only; no npm install.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..');
const SCOPE = 'orkui/template';
const CATALOG = 'docs/css-intentional-colors.json';
const DOC = 'docs/css-colors.md';
const DOC_MARK = '<!-- catalogue: written by bin/check-css-colors.js --write-docs -->';

// Third-party or retired styling we do not maintain.
const EXCLUDE = /development-bundle|jquery|SCEditor|orkremental|theme\.jui\.css|\.min\.(css|js)$/;
const STYLED = /\.(css|tpl|theme)$/;

const NAMED = 'aqua|beige|black|blue|brown|coral|crimson|cyan|darkblue|darkgray|darkgreen|darkgrey|darkorange|darkred|dimgray|dimgrey|dodgerblue|firebrick|forestgreen|fuchsia|gainsboro|gold|goldenrod|gray|green|grey|indianred|indigo|ivory|khaki|lavender|lightblue|lightgray|lightgreen|lightgrey|lightyellow|lime|limegreen|magenta|maroon|midnightblue|navy|olive|orange|orangered|orchid|pink|plum|purple|red|royalblue|salmon|seagreen|sienna|silver|skyblue|slateblue|slategray|slategrey|steelblue|tan|teal|tomato|turquoise|violet|wheat|white|whitesmoke|yellow';
const COLOR_RE = new RegExp(
    '#[0-9a-f]{3,8}\\b|\\b(?:rgb|hsl)a?\\(\\s*[\\d.][^)]*\\)|\\b(?:hwb|lab|lch|oklab|oklch)\\(\\s*[\\d.][^)]*\\)|(?<![\\w-])(?:' + NAMED + ')(?![\\w-])', 'gi');
const COLOR_PROP = /color|background|border|outline|shadow|fill|stroke|filter|column-rule|text-decoration/;

function normColor(c) {
    c = c.toLowerCase().replace(/\s+/g, '');
    if (/^#[0-9a-f]{3,4}$/.test(c)) c = '#' + c.slice(1).replace(/./g, '$&$&');
    if (/^#[0-9a-f]{6}ff$/.test(c)) c = c.slice(0, 7);
    return c === 'white' ? '#ffffff' : c === 'black' ? '#000000' : c;
}

/** Remove every fn(...) call, balanced, including nested ones. */
function stripCalls(value, fn) {
    let out = '';
    for (let i = 0; i < value.length;) {
        if (value.startsWith(fn + '(', i) && !/[\w-]/.test(value[i - 1] || '')) {
            let depth = 0;
            for (; i < value.length; i++) {
                if (value[i] === '(') depth++;
                else if (value[i] === ')' && --depth === 0) { i++; break; }
            }
            out += ' ';
        } else out += value[i++];
    }
    return out;
}

function colorsIn(prop, value) {
    if (prop.startsWith('--') || !COLOR_PROP.test(prop)) return [];
    const found = (stripCalls(stripCalls(value, 'var'), 'url').match(COLOR_RE) || []).map(normColor);
    if (!/shadow|filter/.test(prop)) return found;
    return found.filter(c => !/^rgba?\((0,0,0|255,255,255),/.test(c));
}

const blank = s => s.replace(/[^\n]/g, ' ');

/** Lines carrying a "color-ok: reason" comment. */
function markedLines(text) {
    const lines = new Set();
    text.split('\n').forEach((l, i) => { if (/\/\*\s*color-ok:\s*[^\s*]/.test(l)) lines.add(i + 1); });
    return lines;
}

/** Walk CSS and return [{line, selectors, prop, color}]. */
function scanCss(css) {
    const marked = markedLines(css);
    css = css.replace(/\/\*[\s\S]*?\*\//g, blank);
    const out = [];
    const stack = [];
    let start = 0, line = 1, startLine = 1, paren = 0, quote = '';

    function declaration(end) {
        const m = /^\s*([\w-]+)\s*:([\s\S]*)$/.exec(css.slice(start, end));
        const rule = stack[stack.length - 1];
        if (!m || !rule || stack.some(r => r.exempt)) return;
        const lead = /^\s*/.exec(css.slice(start, end))[0];
        const at = startLine + lead.split('\n').length - 1;
        for (let l = at; l <= line; l++) if (marked.has(l)) return;
        colorsIn(m[1].toLowerCase(), m[2]).forEach(color =>
            out.push({ line: at, selectors: rule.selectors, prop: m[1].toLowerCase(), color }));
    }

    for (let i = 0; i < css.length; i++) {
        const ch = css[i];
        if (ch === '\n') line++;
        if (quote) {
            if (ch === '\\') i++;
            else if (ch === quote || ch === '\n') quote = '';
            continue;
        }
        if (ch === '"' || ch === "'") { quote = ch; continue; }
        if (ch === '(') paren++;
        else if (ch === ')') paren = Math.max(0, paren - 1);
        else if (ch === '{') {
            const prelude = css.slice(start, i).trim().replace(/\s+/g, ' ');
            const isAt = prelude.startsWith('@');
            stack.push({
                selectors: isAt && stack.length ? stack[stack.length - 1].selectors : splitSelectors(prelude),
                exempt: /^@media\s+(only\s+)?print\b/i.test(prelude) || marked.has(line),
            });
            paren = 0;
        } else if (ch === '}') { declaration(i); stack.pop(); paren = 0; }
        else if (ch === ';' && !paren) declaration(i);
        if (ch === '{' || ch === '}' || (ch === ';' && !paren)) { start = i + 1; startLine = line; }
    }
    return out;
}

/** Split a selector list on top-level commas only (:is(a, b) stays whole). */
function splitSelectors(s) {
    const out = [];
    let depth = 0, cur = '';
    for (const ch of s) {
        if (ch === '(' || ch === '[') depth++;
        if (ch === ')' || ch === ']') depth--;
        if (ch === ',' && depth === 0) { out.push(cur.trim()); cur = ''; } else cur += ch;
    }
    out.push(cur.trim());
    return out.filter(Boolean);
}

const lineAt = (text, i) => text.slice(0, i).split('\n').length;

/** The classes of the element a style attribute sits on, as a selector: ".a.b". */
function classesOf(text, from, to) {
    const tag = text.slice(text.lastIndexOf('<', from), from) + ' ' + text.slice(to, to + 400).split(/[<>]/)[0];
    const m = /\bclass\s*=\s*\\?(["'])([\s\S]*?)\1/.exec(tag);
    return m ? m[2].trim().split(/\s+/).filter(Boolean).map(c => '.' + c).join('') : '';
}

/** Every hardcoded colour in one file. Inline styles get the selector INLINE. */
const INLINE = 'style=""';
function scanFile(file, text) {
    if (/\.css$/.test(file)) return scanCss(text);
    const out = [];
    const noPhp = text.replace(/<\?[\s\S]*?(?:\?>|$)/g, blank);
    for (const m of noPhp.matchAll(/<style\b([^>]*)>([\s\S]*?)<\/style>/gi)) {
        if (/media\s*=\s*["']?print/i.test(m[1])) continue;
        const offset = lineAt(noPhp, m.index + m[0].indexOf('>')) - 1;
        scanCss(m[2]).forEach(h => out.push({ ...h, line: h.line + offset }));
    }
    const marked = markedLines(text);
    const php = [...text.matchAll(/<\?[\s\S]*?(?:\?>|$)/g)].map(m => [m.index, m[0]]);
    for (const [base, chunk] of [[0, noPhp], ...php]) {
        for (const m of chunk.matchAll(/\bstyle\s*=\s*\\?(["'])([\s\S]*?)\1/g)) {
            if (marked.has(lineAt(text, base + m.index))) continue;
            const el = classesOf(chunk, m.index, m.index + m[0].length);
            m[2].split(';').forEach(d => {
                const p = /^\s*([\w-]+)\s*:([\s\S]*)$/.exec(d);
                if (!p) return;
                colorsIn(p[1].toLowerCase(), p[2]).forEach(color => out.push({
                    line: lineAt(text, base + m.index), selectors: [INLINE], prop: p[1].toLowerCase(), color, el,
                }));
            });
        }
    }
    return out;
}

/* ---------------------------------------------------------------- catalogue */

function compileCatalog(json) {
    return json.entries.map(e => ({
        ...e,
        files: e.files.map(f => SCOPE + '/' + f),
        res: (e.selectors || []).map(s => new RegExp(s)),
    }));
}

/** The catalogue as markdown, for docs/css-colors.md. */
function catalogTable(json) {
    const groups = [...new Set(json.entries.map(e => e.group))];
    return groups.map(g => `### ${g}\n\n| Feature | What the colours mean | Where | To standardize later |\n|---|---|---|---|\n`
        + json.entries.filter(e => e.group === g).map(e =>
            `| ${e.name} | ${e.meaning} | ${e.files.map(f => '`' + f.replace(/^.*\/(?=.)/, '') + '`').join(', ')} | ${e.later || ''} |`).join('\n')).join('\n\n')
        + '\n\n### Colours in scripts (not checked)\n\n'
        + json.scripts.map(x => `- \`${x.file.replace(/^.*\//, '')}\`: ${x.meaning}`).join('\n') + '\n';
}

/** The catalogue entry covering this selector in this file, if any. */
function entryFor(catalog, file, selector) {
    return catalog.find(e => e.files.some(f => file === f || (f.endsWith('/') && file.startsWith(f)))
        && (e.wholeFile || e.res.some(re => re.test(selector))));
}

/* --------------------------------------------------------------- comparison */

const keyOf = (selector, h) =>
    selector.replace(/\s+/g, ' ') + '|' + h.prop.replace(/^background-color$/, 'background') + '|' + h.color;

/**
 * Hits in `head` that `base` does not have, outside the catalogue. Both are
 * [{file, text}] for the changed files. Matching ignores the file, so moving or
 * reordering a rule is not an addition. Inline styles have no selector to match
 * on, so those are compared by count.
 */
function added(base, head, catalog) {
    const known = new Set();
    const inline = new Map();
    base.forEach(({ file, text }) => scanFile(file, text).forEach(h => h.selectors.forEach(s => {
        const k = keyOf(s, h);
        if (s === INLINE) inline.set(k, (inline.get(k) || 0) + 1); else known.add(k);
    })));
    const out = [];
    head.forEach(({ file, text }) => scanFile(file, text).forEach(h => {
        const fresh = h.selectors.filter(s => {
            const k = keyOf(s, h);
            if (s === INLINE) {
                const left = inline.get(k) || 0;
                inline.set(k, left - 1);
                if (left > 0) return false;
            } else if (known.has(k)) return false;
            return !entryFor(catalog, file, s === INLINE ? h.el || s : s);
        });
        if (fresh.length) out.push({ ...h, file, selector: fresh[0] });
    }));
    return out;
}

/** var(--ork-*) references that no stylesheet, template or script defines. */
function undefinedVars(files) {
    const defined = new Set();
    const refs = [];
    files.forEach(({ file, text }) => {
        const code = STYLED.test(file) ? text.replace(/\/\*[\s\S]*?\*\//g, blank) : text;
        for (const m of code.matchAll(/(--ork-[\w-]+)["']?\s*[:,]/g)) {
            if (code[m.index + m[0].length - 1] === ':' || /\.js$/.test(file) || /setProperty\(\s*["']$/.test(code.slice(0, m.index))) defined.add(m[1]);
        }
        if (STYLED.test(file)) {
            for (const m of code.matchAll(/var\(\s*(--ork-[\w-]+)/g)) refs.push({ file, code, index: m.index, name: m[1] });
        }
    });
    return refs.filter(r => !defined.has(r.name))
        .map(r => ({ file: r.file, line: lineAt(r.code, r.index), name: r.name }));
}

/* ---------------------------------------------------------------------- git */

const git = (...args) => execFileSync('git', args, { cwd: ROOT, encoding: 'utf8', maxBuffer: 1 << 28, stdio: ['ignore', 'pipe', 'pipe'] });
const list = s => s.split('\0').filter(Boolean);
const inScope = f => f.startsWith(SCOPE + '/') && !EXCLUDE.test(f);

function readFrom(ref) {
    if (ref === null) return f => { try { return fs.readFileSync(path.join(ROOT, f), 'utf8'); } catch (e) { return ''; } };
    return f => { try { return git('show', ref + ':' + f); } catch (e) { return ''; } };
}

function allFiles() {
    return list(git('ls-files', '-z', '-co', '--exclude-standard', '--', SCOPE)).filter(inScope);
}

const load = (files, read) => files.map(file => ({ file, text: read(file) }));

function main(argv) {
    const json = JSON.parse(fs.readFileSync(path.join(ROOT, CATALOG), 'utf8'));
    const catalog = compileCatalog(json);
    const mode = argv[0] || '--base';
    if (!['--base', '--staged', '--report', '--catalog', '--write-docs'].includes(mode)) {
        console.error('Unknown argument: ' + mode);
        return 2;
    }

    if (mode === '--write-docs') {
        const doc = path.join(ROOT, DOC);
        const intro = fs.readFileSync(doc, 'utf8').split(DOC_MARK)[0];
        fs.writeFileSync(doc, intro + DOC_MARK + '\n\n' + catalogTable(json));
        return 0;
    }

    if (mode === '--report' || mode === '--catalog') {
        const left = new Map(), kept = new Map();
        let total = 0;
        load(allFiles().filter(f => STYLED.test(f)), readFrom(null)).forEach(({ file, text }) => scanFile(file, text).forEach(h => {
            const e = h.selectors.map(s => entryFor(catalog, file, s === INLINE ? h.el || s : s)).find(Boolean);
            if (e) kept.set(e, (kept.get(e) || 0) + 1);
            else { left.set(file, (left.get(file) || 0) + 1); total++; }
        }));
        if (mode === '--catalog') {
            catalog.forEach(e => console.log(String(kept.get(e) || 0).padStart(6) + '  ' + e.name));
        } else {
            [...left].sort((a, b) => b[1] - a[1]).forEach(([f, n]) => console.log(String(n).padStart(6) + '  ' + f));
            console.log(String(total).padStart(6) + '  left to convert, in ' + left.size + ' files');
        }
        console.log(String([...kept.values()].reduce((a, b) => a + b, 0)).padStart(6) + '  intentional (' + CATALOG + ')');
        return 0;
    }

    let baseRef, changed, headRead;
    if (mode === '--staged') {
        baseRef = 'HEAD';
        changed = list(git('diff', '--cached', '--no-renames', '--name-only', '-z', '--', SCOPE));
        headRead = readFrom('');
    } else {
        try {
            baseRef = git('merge-base', argv[1] || 'origin/master', 'HEAD').trim();
        } catch (e) {
            console.error('No common history with ' + (argv[1] || 'origin/master') + ' - fetch it, or pass --base <ref>.');
            return 2;
        }
        changed = list(git('diff', '--no-renames', '--name-only', '-z', baseRef, '--', SCOPE))
            .concat(list(git('ls-files', '-z', '-o', '--exclude-standard', '--', SCOPE)));
        headRead = readFrom(null);
    }
    changed = [...new Set(changed)].filter(inScope);
    if (!changed.length) return 0;

    const styled = changed.filter(f => STYLED.test(f));
    const hits = added(load(styled, readFrom(baseRef)), load(styled, headRead), catalog);

    // Only changed files can differ from disk in --staged mode.
    const isChanged = new Set(changed);
    const disk = readFrom(null);
    const missing = undefinedVars(load([...new Set(allFiles().concat(changed))].filter(f => /\.(css|tpl|theme|js)$/.test(f)),
        f => (isChanged.has(f) ? headRead(f) : disk(f))));

    hits.forEach(h => console.log(`${h.file}:${h.line}  ${h.color}  (${h.prop} on ${h.selector})`));
    if (hits.length) {
        console.log(`\n${hits.length} new hardcoded colour(s). Use a --ork-* variable instead (${SCOPE}/default/style/tokens.css and orkui.css).`
            + `\nIf the colour itself carries meaning (a status, a rank, a neighborhood), add the rule to ${CATALOG},`
            + '\nor for a one-off mark the line: /* color-ok: why */');
    }
    missing.forEach(r => console.log(`${r.file}:${r.line}  ${r.name} is not defined anywhere`));
    if (hits.length || missing.length) return 1;
    console.log('No new hardcoded colours.');
    return 0;
}

module.exports = { scanCss, scanFile, compileCatalog, entryFor, added, undefinedVars, catalogTable, SCOPE, CATALOG, DOC, DOC_MARK };

if (require.main === module) process.exitCode = main(process.argv.slice(2));
