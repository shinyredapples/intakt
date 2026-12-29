# The per-job egress proxy (src/Core/Job/Infrastructure/EgressProxy.php). Intakt builds it on the engine and tags it with the digest of this folder's files (EgressProxyImage.php), so a change here makes a new image.
# Tag only, like .github/ci/databases.Dockerfile, because the build sandbox has no registry access: whoever has it appends @sha256:<index digest>.
FROM debian:trixie-slim

# ca-certificates by name, because the login gateway checks the vendor's certificate, and neither the base image nor a package that only recommends them brings them.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends ca-certificates nodejs squid \
    && rm -rf /var/lib/apt/lists/*

COPY entrypoint.sh /usr/local/bin/intakt-egress-proxy
# Made first, because BuildKit gives a folder that COPY creates the mode of the file, and in a folder of mode 0644 the proxy's user cannot open the gateway.
RUN install -d -m 0755 /usr/local/lib/intakt
# Run by node, and only for a job whose CLI signs in with a login.
COPY login-gateway.mjs /usr/local/lib/intakt/login-gateway.mjs
# With their modes set here, because COPY keeps the mode of the sources, and an entrypoint without the executable bit would not run. In a step of its own, because the engine's classic builder, which Intakt builds through, refuses COPY --chmod.
RUN chmod 0755 /usr/local/bin/intakt-egress-proxy \
    && chmod 0644 /usr/local/lib/intakt/login-gateway.mjs

# Debian's squid user, so the proxy never runs as root and needs no capability to drop privileges.
# By number and checked at build, because EgressProxyDefinition gives the tmpfs at /run/squid these ids: the proxy can write there and nobody else.
RUN test "$(id -u proxy):$(id -g proxy)" = 13:13
USER 13:13
# As that user, so an image whose gateway it cannot read fails here and not in every job that signs in.
RUN test -r /usr/local/lib/intakt/login-gateway.mjs

ENTRYPOINT ["/usr/local/bin/intakt-egress-proxy"]
