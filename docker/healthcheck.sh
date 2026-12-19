#!/bin/bash
set -euo pipefail

# Green only when the server is healthy (the hub healthy, a worker thread ready, every admin API endpoint answering) and the dashboard answers; in the demo also only once the entrypoint has seeded the sample, so `docker compose up --wait` returns when the page can be opened.
# The reader's URL is always set from the listener of this server (CADDY_ADMIN, or localhost:2019 when it is unset or empty, as in the Caddyfile), so an inherited FRANKENPHP_ADMIN_URL never points the check at another server (a bare port such as :2019 means localhost).
admin=${CADDY_ADMIN:-localhost:2019}
[[ $admin == :* ]] && admin="localhost${admin}"
export FRANKENPHP_ADMIN_URL="http://${admin}"

# Before the console boots, because a boot while the entrypoint rebuilds the container compiles one into the cache folder it is removing, which stopped the start (#5285); the seed's mark also waits for the demo's second rebuild.
if [[ -e var/booting ]]; then
    echo "intakt: the start is still building the container" >&2
    exit 1
fi
if [[ -n ${INTAKT_SAMPLE_REPOSITORY:-} && ! -e var/sample-ready ]]; then
    echo "intakt: the sample is not seeded yet" >&2
    exit 1
fi

php bin/console intakt:server:health --no-ansi

# The board is asked for under the host it is served under (the host and port of MERCURE_PUBLIC_URL, with or without a scheme), because the hub refuses its cookie to a page whose host is not its own or a parent domain of it and the board then logs that it rendered without live updates (#4757). A hub on 127.0.0.1 or [::1] refuses it to a page on localhost too, so a hub on a loopback name keeps that name, with the published dashboard port, the only port the dashboard answers a loopback name on.
dashboard_port=${DASHBOARD_PORT:-7781}
dashboard_host="localhost:${dashboard_port}"
public_hub=${MERCURE_PUBLIC_URL:-}
authority=''
# A scheme counts only at the start of the URL, so a `://` in the query or fragment never names the host.
scheme='^[A-Za-z][A-Za-z0-9+.-]*://'
if [[ $public_hub =~ $scheme ]]; then
    authority=${public_hub#"${BASH_REMATCH[0]}"}
elif [[ $public_hub == //* ]]; then
    authority=${public_hub#//}
fi
authority=${authority%%[/?#]*}
authority=${authority##*@}
if [[ $authority == \[* ]]; then
    name="${authority%%]*}]"
else
    name=${authority%%:*}
fi
case ${name,,} in
    '') ;;
    localhost | 127.0.0.1 | '[::1]') dashboard_host="${name,,}:${dashboard_port}" ;;
    *) dashboard_host=$authority ;;
esac

# The board renders the whole ledger, so a slow but working page must not turn the container red: curl waits 10 seconds, and the Docker timeout of 20 seconds leaves room for the server health command before it, so only a dashboard that does not answer in that time fails.
curl --fail --silent --show-error --max-time 10 --output /dev/null -H "Host: ${dashboard_host}" "http://localhost:${SERVER_PORT:-7781}/"
