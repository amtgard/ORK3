/*
 * BglSafe (window.BglSafe): puts the server's already-safe Markdown HTML into an element.
 *
 * With DOMPurify (vendored in script/js/dompurify/) the HTML goes through DOMPurify.sanitize() as before. When DOMPurify did not load (blocker,
 * a missing file, CSP) the page must still be readable, and nothing unsanitised may run, so the HTML is parsed inertly (DOMParser: no
 * script runs, no image loads) and rebuilt with createElement/createTextNode from a small allowlist: text and basic formatting
 * tags only, no attributes except an http, https or mailto link target. Anything else (script, style, iframe, an unknown tag) is
 * dropped or flattened to its text.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory;
    else root.BglSafe = factory(root);
})(this, function (win) {
    'use strict';

    var KEEP = ['P', 'BR', 'STRONG', 'EM', 'B', 'I', 'CODE', 'PRE', 'UL', 'OL', 'LI', 'BLOCKQUOTE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6',
        'HR', 'DEL', 'S', 'TABLE', 'THEAD', 'TBODY', 'TR', 'TH', 'TD', 'A'];
    var DROP = ['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'TEMPLATE', 'NOSCRIPT', 'TITLE', 'HEAD'];

    function copyInto(doc, src, dst) {
        for (var n = src.firstChild; n; n = n.nextSibling) {
            if (n.nodeType === 3) {
                dst.appendChild(doc.createTextNode(n.nodeValue));
            } else if (n.nodeType === 1) {
                var tag = n.nodeName.toUpperCase();
                if (DROP.indexOf(tag) >= 0) continue;
                if (KEEP.indexOf(tag) >= 0) {
                    var el = doc.createElement(tag.toLowerCase());
                    if (tag === 'A') {
                        var href = String(n.getAttribute('href') || '');
                        if (/^(https?:|mailto:)/i.test(href.trim())) {
                            el.setAttribute('href', href.trim());
                            el.setAttribute('rel', 'noopener nofollow noreferrer ugc');
                        }
                    }
                    copyInto(doc, n, el);
                    dst.appendChild(el);
                } else {
                    copyInto(doc, n, dst);   // unknown tag: keep its text, lose the tag
                }
            }
        }
    }

    /** The allowlist rebuild, used when DOMPurify is missing. Returns false when the page has no DOMParser either. */
    function rebuild(el, html) {
        var doc = el.ownerDocument;
        var Parser = win.DOMParser;
        el.textContent = '';
        if (!Parser) {
            el.textContent = String(html || '').replace(/<[^>]*>/g, ' ');
            return false;
        }
        var parsed = new Parser().parseFromString(String(html || ''), 'text/html');
        if (parsed.body) copyInto(doc, parsed.body, el);
        return true;
    }

    function fill(el, html) {
        if (win.DOMPurify) {
            el.innerHTML = win.DOMPurify.sanitize(String(html || ''));
        } else {
            rebuild(el, html);
        }
    }

    return { fill: fill, rebuild: rebuild };
});
