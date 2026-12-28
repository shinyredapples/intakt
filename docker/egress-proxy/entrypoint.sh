#!/bin/sh
set -eu

# The whole config arrives from the orchestrator (EgressProxyDefinition), so the image holds no allowlist; the root is read-only, /run/squid a tmpfs.
: "${INTAKT_EGRESS_SQUID_CONF:?set INTAKT_EGRESS_SQUID_CONF}"
printf '%s\n' "$INTAKT_EGRESS_SQUID_CONF" > /run/squid/squid.conf

# Only for a job whose CLI signs in with a login. The login goes to the gateway on its standard input and leaves the environment first, so neither process below holds it where a dump of its environment or arguments would show it.
if [ -n "${INTAKT_EGRESS_LOGIN_TOKEN:-}" ]; then
    login="$INTAKT_EGRESS_LOGIN_TOKEN"
    unset INTAKT_EGRESS_LOGIN_TOKEN
    printf '%s\n%s\n%s\n' "$INTAKT_EGRESS_LOGIN_PASS" "$login" "${INTAKT_EGRESS_LOGIN_ACCOUNT:-}" | node /usr/local/lib/intakt/login-gateway.mjs "$INTAKT_EGRESS_LOGIN_PORT" "$INTAKT_EGRESS_LOGIN_UPSTREAM" &
fi

# In the foreground, so the container lives exactly as long as the proxy and its log is the container's output.
exec squid -N -f /run/squid/squid.conf
