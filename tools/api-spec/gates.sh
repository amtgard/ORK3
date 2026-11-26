#!/bin/sh
#
# API v2 grep and syntax gates (docs/api-v2/plan/04-standards.md section 3, gates 1 to 5).
#
#   sh tools/api-spec/gates.sh
#
# Exit 0 when every gate passes, 1 when any gate has a hit. Every gate runs even after an earlier one fails,
# so one run lists everything to fix.
#
#   1  no SQL / $DB / DB_PREFIX / DataSet / Execute literals under orkservice/Api/src
#   2  no mysql_real_escape_string under orkservice/Api or in class.Api*.php (the shim is a no-op)
#   3  no outbound fetch of a caller-supplied URL (class.ApiDataGeocode.php / class.ApiDataWeather.php may
#      call their fixed upstream hosts only)
#   4  php -l on every file under orkservice/Api and every class.Api*.php (the 8.1 container when it is
#      running, otherwise the host PHP with a notice; CI always uses 8.1)
#   5  tools/api-spec/sql-gate.php over class.Api*.php (no string-built SQL)
#
# Environment:
#   ORK_API_TOOLS_ROOT      checkout holding vendor/ (not needed here; accepted so callers can set it once)
#   ORK_API_GATES_ROOT      scan this tree instead of the checkout holding this script (used by the unit test)
#   ORK_API_GATES_LINT=host force gate 4 onto the host PHP even when the 8.1 container is running

if [ -n "${ORK_API_GATES_ROOT:-}" ]; then
    ROOT=$ORK_API_GATES_ROOT
else
    ROOT=$(cd "$(dirname "$0")/../.." && pwd)
fi
SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
cd "$ROOT" || exit 2

FAILED=0
fail() {
    FAILED=1
    echo "FAIL gate $1: $2"
}

# Files, not globs: a tree without class.Api*.php must not turn the glob into a literal argument.
api_domain_files() {
    find system/lib/ork3 -maxdepth 1 -type f -name 'class.Api*.php' 2>/dev/null | sort
}
have_dir() { [ -d "$1" ]; }

# -- gate 1 ---------------------------------------------------------------------------------------------
if have_dir orkservice/Api/src; then
    HITS=$(grep -rnE '\$DB|DB_PREFIX|->DataSet\(|->Execute\(|SELECT |INSERT |UPDATE |DELETE FROM' orkservice/Api/src)
    if [ -n "$HITS" ]; then
        printf '%s\n' "$HITS"
        fail 1 "SQL, \$DB or DB_PREFIX literal under orkservice/Api/src (database access belongs in system/lib/ork3/class.Api*.php)"
    else
        echo "ok   gate 1: no SQL under orkservice/Api/src"
    fi
else
    echo "ok   gate 1: orkservice/Api/src absent"
fi

# -- gate 2 ---------------------------------------------------------------------------------------------
HITS=$( { api_domain_files | xargs grep -Hn 'mysql_real_escape_string' 2>/dev/null; have_dir orkservice/Api && grep -rn 'mysql_real_escape_string' orkservice/Api; } 2>/dev/null)
if [ -n "$HITS" ]; then
    printf '%s\n' "$HITS"
    fail 2 "mysql_real_escape_string is a no-op shim (startup.php): bind parameters or cast with (int)"
else
    echo "ok   gate 2: no mysql_real_escape_string"
fi

# -- gate 3 ---------------------------------------------------------------------------------------------
G3_PATTERN='file_get_contents\(\s*\$|curl_init|fopen\(\s*\$|Common::url_exists|exif_imagetype\(\s*\$'
HITS=$( { have_dir orkservice/Api/src && grep -rnE "$G3_PATTERN" orkservice/Api/src; api_domain_files \
    | grep -vE '/class\.Api(DataGeocode|DataWeather)\.php$' | xargs grep -HnE "$G3_PATTERN" 2>/dev/null; } 2>/dev/null)
if [ -n "$HITS" ]; then
    printf '%s\n' "$HITS"
    fail 3 "outbound fetch with a caller-controlled target (only class.ApiDataGeocode.php and class.ApiDataWeather.php may call fixed upstream hosts)"
else
    echo "ok   gate 3: no outbound fetch of a caller-supplied URL"
fi

# -- gate 4 ---------------------------------------------------------------------------------------------
LINT_LIST=$( { have_dir orkservice/Api && find orkservice/Api -type f -name '*.php'; api_domain_files; } | sort)
if [ -z "$LINT_LIST" ]; then
    echo "ok   gate 4: no PHP files to lint"
else
    LINT_OUT=""
    LINT_RC=0
    COMMON=$(git rev-parse --path-format=absolute --git-common-dir 2>/dev/null)
    MAIN_ROOT=""
    [ -n "$COMMON" ] && MAIN_ROOT=$(dirname "$COMMON")
    CONTAINER=ork3-php8-app
    CONTAINER_ROOT=/var/www/ork.amtgard.com
    if [ "${ORK_API_GATES_LINT:-}" != "host" ] && command -v docker >/dev/null 2>&1 \
        && docker ps --format '{{.Names}}' 2>/dev/null | grep -qx "$CONTAINER" \
        && [ -n "$MAIN_ROOT" ] && case "$ROOT/" in "$MAIN_ROOT"/*) true ;; *) false ;; esac \
        && FIRST=$(printf '%s\n' "$LINT_LIST" | head -n 1) \
        && docker exec -w "$CONTAINER_ROOT${ROOT#"$MAIN_ROOT"}" "$CONTAINER" test -f "$FIRST" 2>/dev/null; then
        # (the container only serves the main checkout's mount: a clone elsewhere falls through to the host PHP)
        REL=${ROOT#"$MAIN_ROOT"}
        echo "info gate 4: linting with PHP 8.1 in the $CONTAINER container"
        LINT_OUT=$(printf '%s\n' "$LINT_LIST" | docker exec -i -w "$CONTAINER_ROOT$REL" "$CONTAINER" sh -c \
            'while read -r f; do php -l "$f" 2>&1 | grep -v "^No syntax errors" ; done; true' 2>&1)
        [ -n "$LINT_OUT" ] && LINT_RC=1
    else
        PHP_BIN=$(command -v php 2>/dev/null)
        if [ -z "$PHP_BIN" ]; then
            echo "WARN gate 4: php not found on PATH; syntax gate NOT run"
            LINT_RC=0
        else
            echo "info gate 4: notice: linting with host PHP $("$PHP_BIN" -r 'echo PHP_VERSION;'), not the 8.1 container (CI uses 8.1)"
            LINT_OUT=$(printf '%s\n' "$LINT_LIST" | while read -r f; do "$PHP_BIN" -l "$f" 2>&1 | grep -v '^No syntax errors'; done)
            [ -n "$LINT_OUT" ] && LINT_RC=1
        fi
    fi
    if [ "$LINT_RC" -ne 0 ]; then
        printf '%s\n' "$LINT_OUT"
        fail 4 "php -l reported a syntax error"
    else
        echo "ok   gate 4: php -l clean"
    fi
fi

# -- gate 5 ---------------------------------------------------------------------------------------------
G5_FILES=$(api_domain_files)
if [ -z "$G5_FILES" ]; then
    echo "ok   gate 5: no system/lib/ork3/class.Api*.php files"
else
    PHP_BIN=$(command -v php 2>/dev/null)
    if [ -z "$PHP_BIN" ]; then
        echo "WARN gate 5: php not found on PATH; sql-gate NOT run"
    else
        G5_OUT=$(printf '%s\n' "$G5_FILES" | tr '\n' '\0' | xargs -0 "$PHP_BIN" "$SCRIPT_DIR/sql-gate.php" 2>&1)
        G5_RC=$?
        G5_ESCAPES=$(printf '%s\n' "$G5_OUT" | grep '^escape ')
        G5_REST=$(printf '%s\n' "$G5_OUT" | grep -v '^escape ')
        if [ "$G5_RC" -ne 0 ]; then
            printf '%s\n' "$G5_REST"
            fail 5 "string-built SQL in class.Api*.php (sql-gate.php)"
        else
            echo "ok   gate 5: no string-built SQL"
        fi
        # Every honoured escape is listed, so reviewers and CI logs see what the gate was told to skip.
        if [ -n "$G5_ESCAPES" ]; then
            echo "info gate 5: $(printf '%s\n' "$G5_ESCAPES" | wc -l | tr -d ' ') sql-gate escape(s) in force:"
            printf '%s\n' "$G5_ESCAPES" | sed 's/^/       /'
        fi
    fi
fi

if [ "$FAILED" -ne 0 ]; then
    echo "api-spec gates: FAILED"
    exit 1
fi
echo "api-spec gates: all passed"
exit 0
