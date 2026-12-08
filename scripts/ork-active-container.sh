#!/usr/bin/env bash
# Print the name of the app container that is serving traffic.
#
# For host cron wrappers. Under gb both colours stay up after a deploy (that is
# what makes `gb revert` instant), so "any running ork3-php8-app container" is
# no longer the live one, and each container has its own memcached: a cron job
# that lands in the idle colour warms a cache nobody reads.
#
#   docker exec -e ENVIRONMENT=PROD "$(/var/www/ORK3/scripts/ork-active-container.sh)" php ...
set -euo pipefail

state_file="${GB_STATE_FILE:-${GB_STATE_DIR:-/var/lib/ork3-greenblue}/active}"
slot=""
if [[ -f "$state_file" ]]; then
    slot="$(tr -d '[:space:]' <"$state_file")"
fi

case "$slot" in
    blue | green)
        name="ork3-php8-app-${slot}"
        ;;
    *)
        # No gb state yet (legacy greenblue.sh host, or local dev): fall back to
        # whichever app container is running.
        name="$(docker ps --filter "name=ork3-php8-app" --filter "status=running" --format '{{.Names}}' | head -1)"
        ;;
esac

if [[ -z "$name" ]] || ! docker ps --filter "name=^${name}$" --filter "status=running" --format '{{.Names}}' | grep -q .; then
    echo "ork-active-container: no running app container (slot='${slot}')" >&2
    exit 1
fi

echo "$name"
