#!/bin/sh
#
# RapiDoc integrity check (CI `spec` job; F-26 owns the files). No hard-coded hash: the expected value is the
# `<!-- rapidoc-sha384: ... -->` comment in the docs template. This script fails when
#   - the vendored file exists but the template or its comment does not,
#   - the SHA-384 of the vendored file differs from the comment,
#   - the template's `integrity="sha384-..."` attribute differs from the comment / the file.
# While neither file exists (F-26 not merged yet) it prints a notice and passes.
#
# The comment value may be hex, base64 or `sha384-<base64>`; all are compared as base64 of the digest.
#   ORK_RAPIDOC_ROOT   scan this tree instead of the checkout holding this script (used by the unit test)

if [ -n "${ORK_RAPIDOC_ROOT:-}" ]; then
    ROOT=$ORK_RAPIDOC_ROOT
else
    ROOT=$(cd "$(dirname "$0")/../.." && pwd)
fi
TPL="$ROOT/orkui/template/revised-frontend/ApiDocs_index.tpl"
JS="$ROOT/orkui/template/revised-frontend/script/vendor/rapidoc-12.3.0-min.js"

if [ ! -f "$TPL" ] && [ ! -f "$JS" ]; then
    echo "notice: rapidoc integrity check skipped: neither ApiDocs_index.tpl nor the vendored rapidoc-12.3.0-min.js exists yet (F-26 not merged)."
    exit 0
fi
if [ ! -f "$JS" ]; then
    echo "FAIL rapidoc: $TPL exists but the vendored file $JS does not."
    exit 1
fi
if [ ! -f "$TPL" ]; then
    echo "FAIL rapidoc: the vendored file exists but the template $TPL does not (no rapidoc-sha384 comment to compare)."
    exit 1
fi

RECORDED=$(sed -n 's/.*<!--[[:space:]]*rapidoc-sha384:[[:space:]]*\([^[:space:]]*\)[[:space:]]*-->.*/\1/p' "$TPL" | head -n 1)
if [ -z "$RECORDED" ]; then
    echo "FAIL rapidoc: the vendored file exists but ApiDocs_index.tpl has no '<!-- rapidoc-sha384: ... -->' comment."
    exit 1
fi

ACTUAL_B64=$(openssl dgst -sha384 -binary "$JS" | openssl base64 -A)
ACTUAL_HEX=$(openssl dgst -sha384 -binary "$JS" | od -An -vtx1 | tr -d ' \n')
REC=${RECORDED#sha384-}
REC_LOWER=$(printf '%s' "$REC" | tr 'A-F' 'a-f')
case "$REC" in
    "$ACTUAL_B64") ;;
    *) [ "$REC_LOWER" = "$ACTUAL_HEX" ] || REC=mismatch ;;
esac
if [ "$REC" = "mismatch" ]; then
    echo "FAIL rapidoc: the vendored file's SHA-384 does not match the template comment."
    echo "  file:    sha384-$ACTUAL_B64"
    echo "  comment: $RECORDED"
    exit 1
fi

# the attribute of the script tag that loads the vendored file (a template may carry other integrity attributes)
INTEGRITY=$(grep 'rapidoc-12.3.0-min.js' "$TPL" | sed -n 's/.*integrity="\(sha384-[^"]*\)".*/\1/p' | head -n 1)
if [ -z "$INTEGRITY" ]; then
    INTEGRITY=$(sed -n 's/.*integrity="\(sha384-[^"]*\)".*/\1/p' "$TPL" | head -n 1)
fi
if [ -z "$INTEGRITY" ]; then
    echo "FAIL rapidoc: ApiDocs_index.tpl has no integrity=\"sha384-...\" attribute."
    exit 1
fi
if [ "$INTEGRITY" != "sha384-$ACTUAL_B64" ]; then
    echo "FAIL rapidoc: the template's integrity attribute differs from the vendored file."
    echo "  file:      sha384-$ACTUAL_B64"
    echo "  attribute: $INTEGRITY"
    exit 1
fi
echo "ok   rapidoc: vendored file, template comment and integrity attribute agree (sha384-$ACTUAL_B64)"
exit 0
