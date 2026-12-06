#!/bin/sh
# H-10 codegen smoke (dev-only; no runtime dependency). Generates TypeScript types from the published spec with the
# openapi-typescript version pinned in package.json devDependencies (decision E4), fails on any warning, then compiles
# tools/api-spec/codegen-smoke/client.ts against them with `tsc --noEmit --strict`.
# Tools come from $ORK_API_TOOLS_ROOT (default: this checkout) /node_modules.
set -eu
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TOOLS=${ORK_API_TOOLS_ROOT:-$ROOT}
OTS="$TOOLS/node_modules/openapi-typescript/bin/cli.js"
TSC="$TOOLS/node_modules/typescript/bin/tsc"
for f in "$OTS" "$TSC"; do [ -f "$f" ] || { echo "missing $f (run npm ci, or set ORK_API_TOOLS_ROOT)" >&2; exit 2; }; done
WANT=$(sed -n 's/.*"openapi-typescript": *"\([^"]*\)".*/\1/p' "$ROOT/package.json" | head -1)
HAVE=$(node -p "require('$TOOLS/node_modules/openapi-typescript/package.json').version")
[ "$WANT" = "$HAVE" ] || { echo "openapi-typescript pinned $WANT but $HAVE installed" >&2; exit 2; }
OUT=$(mktemp -d)
trap 'rm -rf "$OUT"' EXIT
node "$OTS" "$ROOT/orkservice/Api/spec/openapi.v2.json" -o "$OUT/api.d.ts" >"$OUT/gen.log" 2>&1 || { cat "$OUT/gen.log"; exit 1; }
if grep -qi 'warn\|error' "$OUT/gen.log"; then cat "$OUT/gen.log"; echo "openapi-typescript reported warnings" >&2; exit 1; fi
cp "$ROOT/tools/api-spec/codegen-smoke/client.ts" "$OUT/client.ts"
node "$TSC" --noEmit --strict --target es2022 --lib es2022,dom --module esnext --moduleResolution bundler --skipLibCheck "$OUT/client.ts"
echo "codegen smoke ok (openapi-typescript $HAVE, tsc $(node "$TSC" -v | cut -d' ' -f2))"
