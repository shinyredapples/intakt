#!/bin/bash
# Builds the app image of a release tag, smoke-tests it and pushes it to GitHub's container registry as
# ghcr.io/<repository>:<version> (docs/releasing.md); the workflow's `latest` job moves :latest, one run at a time.
# Run by .github/workflows/release-image.yml from the workflow's own revision, so a tag cut before this script existed
# can still be published: the tag is checked out apart, in CONTEXT, and only built from there.
# Environment: TAG (vX.Y.Z), CONTEXT (the tag's checkout), REPOSITORY (owner/name), ACTOR and
# GHCR_TOKEN (the job's token, packages: write).
set -euo pipefail

release='^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'
if ! [[ ${TAG:-} =~ $release ]]; then
    echo "'${TAG:-}' is not a release tag (vX.Y.Z): nothing is built." >&2
    exit 1
fi
revision=$(git -C "$CONTEXT" rev-parse HEAD)
if [ "$(git -C "$CONTEXT" rev-parse "refs/tags/$TAG^{commit}" 2>/dev/null)" != "$revision" ]; then
    echo "The checkout in $CONTEXT is not the commit of $TAG: nothing is built." >&2
    exit 1
fi
version=${TAG#v}
image=ghcr.io/${REPOSITORY,,}
# A function, so a retry's fresh build carries the same labels and passes the same smoke test.
build() {
    # The source label links the package to the repository; a new package is still private until its visibility is
    # changed once in the package settings (docs/releasing.md).
    docker build "$@" \
        --label "org.opencontainers.image.source=https://github.com/$REPOSITORY" \
        --label "org.opencontainers.image.version=$version" \
        --label "org.opencontainers.image.revision=$revision" \
        --tag intakt:release "$CONTEXT"
    docker/smoke-test.sh intakt:release
}
build

printf '%s' "$GHCR_TOKEN" | docker login ghcr.io --username "$ACTOR" --password-stdin
docker tag intakt:release "$image:$version"

log=$(mktemp)
trap 'rm -f -- "$log"' EXIT
for attempt in 1 2 3; do
    echo "Push attempt $attempt of 3: $image:$version"
    if docker push "$image:$version" 2>&1 | tee "$log"; then
        echo "Pushed $image:$version ($revision)."
        exit 0
    fi
    # A repeated "unknown blob" points at what the registry answers about layers it says it has, so the last attempt
    # must not push the same built layers again.
    if [ "$attempt" = 2 ] && grep -q 'unknown blob' "$log"; then
        echo "Building $image:$version again without the cache before the last attempt."
        build --no-cache
        docker tag intakt:release "$image:$version"
    fi
done
echo "All 3 push attempts failed: $image:$version is not published." >&2
exit 1
