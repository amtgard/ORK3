#!/usr/bin/env bash
# GB_HOOK_POST_DEPLOY (prod): verify the active slot after the nginx flip.
#   - the vault secrets file is mounted AND readable by php-fpm's user
#     (skipped in plaintext mode, where no vault mount is configured)
#   - PHP, config and database answer on the slot's port
set -euo pipefail

STATE_FILE="${GB_STATE_FILE:-${GB_STATE_DIR:-/var/lib/ork3-greenblue}/active}"

active="green"
if [[ -f "$STATE_FILE" ]]; then
    read -r active <"$STATE_FILE" || true
    active="${active:-green}"
fi

case "$active" in
    blue)
        port="${GB_BLUE_PORT:-29080}"
        container="${GB_BLUE_CONTAINER:-ork3-php8-app-blue}"
        ;;
    green)
        port="${GB_GREEN_PORT:-19080}"
        container="${GB_GREEN_CONTAINER:-ork3-php8-app-green}"
        ;;
    *)
        echo "gb-prod-post-command: unknown active slot '${active}' in ${STATE_FILE}" >&2
        exit 1
        ;;
esac

secrets="skipped (no vault mount configured)"
if [[ -n "${GB_HEV_MOUNT_MAP:-}" ]]; then
    # Root can read anything; php-fpm runs as www-data, and that is who needs it.
    if ! docker exec -u www-data "$container" test -r /run/secrets/secrets.env 2>/dev/null; then
        echo "gb-prod-post-command: /run/secrets/secrets.env is missing or not readable by www-data in ${container}" >&2
        echo "gb-prod-post-command: check HEV render, GB_HEV_MOUNT_MAP, and the compose secrets volume" >&2
        exit 1
    fi
    secrets="ok"
fi

# healthz.php, not a page: see the comment in that file (cache poisoning).
health_path="${GB_HEALTH_PATH:-/healthz.php}"
if ! body="$(curl -sf --max-time 10 "http://127.0.0.1:${port}${health_path}")"; then
    echo "gb-prod-post-command: HTTP check failed http://127.0.0.1:${port}${health_path}" >&2
    exit 1
fi

echo "gb-prod-post-command: OK active=${active} container=${container} port=${port} secrets=${secrets} health=${body%%$'\n'*}"
