// Finds form-field focus highlights drawn anywhere other than the shared stylesheet.
const fs = require('fs');
const path = require('path');

const SHARED = 'form-focus.css';
const HIGHLIGHT = /^(outline(-\w+)*|box-shadow|border(-(top|right|bottom|left))?(-(color|style|width))?)$/;
const NON_TEXT = /\[type=["']?(checkbox|radio|range|color|file|button|submit|reset|image|hidden)["']?\]/;
const FIELD_NAME = /(^|-)(input|textarea|select|search|tinput|tselect|tnumeric)$/;

function walk(dir, out = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) {
            if (!/^(node_modules|vendor|development-bundle)$/.test(e.name)) walk(p, out);
        } else if (/\.(css|tpl|theme|js)$/.test(e.name) && !/\.min\.|jquery/i.test(e.name)) out.push(p);
    }
    return out;
}

// Same length, so offsets and line numbers survive.
const blank = (s) => s.replace(/[^\n]/g, ' ');
const maskPhp = (s) => s.replace(/<\?[\s\S]*?\?>/g, (m) => m.replace(/[^\n]/g, '_'));

/** The CSS in a file: all of a stylesheet, otherwise only its <style> blocks. */
function cssOf(file, source) {
    let css = source;
    if (!file.endsWith('.css')) {
        css = blank(source).split('');
        const re = /(<style\b[^>]*>)([\s\S]*?)<\/style>/g;
        let m;
        while ((m = re.exec(source))) {
            const at = m.index + m[1].length;
            for (let i = 0; i < m[2].length; i++) css[at + i] = m[2][i];
        }
        css = css.join('');
    }
    return maskPhp(css).replace(/\/\*[\s\S]*?\*\//g, blank);
}

/** Class names and ids that sit on text controls in markup. */
function fieldNames(files) {
    const classes = new Set(), ids = new Set(), other = new Set();
    for (const f of files) {
        if (f.endsWith('.css')) continue;
        const s = maskPhp(fs.readFileSync(f, 'utf8'));
        const re = /<(input|select|textarea)\b([^<>]*)>/g;
        let m;
        while ((m = re.exec(s))) {
            const attrs = m[2];
            const text = !/type=\\?["'](checkbox|radio|range|color|file|button|submit|reset|image|hidden)/.test(attrs);
            const cls = /class=\\?["']([^"'\\]*)/.exec(attrs);
            const id = /\bid=\\?["']([A-Za-z][\w-]*)\\?["']/.exec(attrs);
            for (const c of cls ? cls[1].split(/\s+/) : []) if (/^[A-Za-z][\w-]*[A-Za-z0-9]$/.test(c)) (text ? classes : other).add(c);
            if (id && text) ids.add(id[1]);
        }
    }
    return { classes, ids, other };
}

function splitTop(s, sep) {
    const out = [];
    let depth = 0, cur = '';
    for (const ch of s) {
        if (ch === '(' || ch === '[') depth++;
        if (ch === ')' || ch === ']') depth--;
        if (!depth && sep.test(ch)) { out.push(cur); cur = ''; } else cur += ch;
    }
    out.push(cur);
    return out.map((x) => x.trim()).filter(Boolean);
}

/** True when the element taking :focus in this selector is a text control. */
function focusesTextControl(selector, names) {
    const compounds = splitTop(selector, /[\s>+~]/);
    const subject = compounds[compounds.length - 1] || '';
    if (!/:focus(-visible)?(?![\w-])/.test(subject.replace(/:not\([^()]*(\([^()]*\))?[^()]*\)/g, ''))) return false;
    if (/::/.test(subject)) return false;
    const bare = subject.replace(/:not\([^()]*\)/g, '');
    if (NON_TEXT.test(bare)) return false;
    const is = /^:is\((.*?)\)/.exec(bare);
    const parts = is ? splitTop(is[1], /,/) : [bare];
    return parts.some((p) => {
        if (/^(input|select|textarea)(?![\w-])/.test(p)) return true;
        const id = /#([\w-]+)/.exec(p);
        if (id && (names.ids.has(id[1]) || FIELD_NAME.test(id[1]))) return true;
        return (p.match(/\.[\w-]+/g) || []).some((c) => {
            const n = c.slice(1);
            return names.classes.has(n) || (FIELD_NAME.test(n) && !names.other.has(n));
        });
    });
}

/** Blocks with no block inside them, found in one pass: {index, head, body}. */
function innermostRules(css) {
    const out = [];
    let last = -1, open = -1, headStart = 0;
    const re = /[{}]/g;
    let b;
    while ((b = re.exec(css))) {
        if (b[0] === '{') { open = b.index; headStart = last + 1; }
        else if (open >= 0) {
            out.push({ index: headStart, head: css.slice(headStart, open), body: css.slice(open + 1, b.index) });
            open = -1;
        }
        last = b.index;
    }
    return out;
}

/**
 * Every rule, outside the shared stylesheet, that only applies on focus and draws a
 * highlight on a text control (or on a box wrapping one, via :focus-within).
 */
function findFieldFocusRules(root) {
    const files = walk(root);
    const names = fieldNames(files);
    const found = [];
    for (const file of files) {
        if (path.basename(file) === SHARED) continue;
        const css = cssOf(file, fs.readFileSync(file, 'utf8'));
        for (const m of innermostRules(css)) {
            // The selector starts after any statement or tag that precedes it.
            const head = m.head;
            const cut = head.lastIndexOf(';') + 1;
            const selector = head.slice(cut).trim();
            if (!selector.includes(':focus')) continue;
            const list = splitTop(selector, /,/);
            if (!list.every((s) => /:focus/.test(s))) continue;
            const fields = list.filter((s) => focusesTextControl(s, names));
            // Only boxes that stand in for a field; option tiles around radios keep their own.
            const within = list.filter((s) => /[.#][\w-]*(chips|box|wrap|group|search|input|field):focus-within$/.test(s));
            const declarations = splitTop(m.body, /;/).filter((d) => HIGHLIGHT.test(d.split(':')[0].trim()));
            if (!declarations.length || !(fields.length || within.length)) continue;
            const start = m.index + cut + (head.slice(cut).length - head.slice(cut).trimStart().length);
            found.push({
                file, selector, declarations, list, drop: fields.concat(within),
                start, bodyStart: m.index + head.length + 1, end: m.index + head.length + m.body.length + 2,
                line: css.slice(0, start).split('\n').length,
            });
        }
    }
    return found;
}

/** Rules in any state that force an outline onto a text control, which would beat the shared stroke. */
function findForcedOutlines(root) {
    const files = walk(root);
    const names = fieldNames(files);
    const found = [];
    for (const file of files) {
        if (path.basename(file) === SHARED) continue;
        const css = cssOf(file, fs.readFileSync(file, 'utf8'));
        for (const m of innermostRules(css)) {
            if (!/(^|;)\s*outline(-\w+)?\s*:[^;]*!important/.test(m.body)) continue;
            const cut = m.head.lastIndexOf(';') + 1;
            const selector = m.head.slice(cut).trim();
            if (splitTop(selector, /,/).some((s) => focusesTextControl(s.replace(/:focus(-visible)?(?![\w-])/g, '') + ':focus', names))) {
                found.push({ file, selector, line: css.slice(0, m.index + cut).split('\n').length });
            }
        }
    }
    return found;
}

module.exports = { findFieldFocusRules, findForcedOutlines, splitTop, HIGHLIGHT };
