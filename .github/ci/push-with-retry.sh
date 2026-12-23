#!/bin/bash
# Defines push_with_retry for release-image.sh and publish-ci-image.sh, because GitHub's registry sometimes refuses a
# push of a good image, often with "unknown blob" (#5254, #5826). Both source this file under `set -euo pipefail`.

# push_with_retry <image> <rebuild>: pushes the tagged image, three attempts in all. <rebuild> is a function that builds
# the image again without the cache and tags it as <image>; what it refuses, a failed smoke test included, ends the run.
push_with_retry() {
    # Named apart from the callers' variables, because <rebuild> runs inside this function and would see these instead.
    local retried_image=$1 retried_build=$2 push_attempt
    # Not local, because the EXIT trap reads it after this function has returned.
    push_log=$(mktemp)
    trap 'rm -f -- "$push_log"' EXIT
    for push_attempt in 1 2 3; do
        echo "Push attempt $push_attempt of 3: $retried_image"
        if docker push "$retried_image" 2>&1 | tee "$push_log"; then
            return 0
        fi
        # A repeated "unknown blob" points at what the registry answers about layers it says it has, so the last attempt
        # must not push the same built layers again.
        if [ "$push_attempt" = 2 ] && grep -q 'unknown blob' "$push_log"; then
            echo "Building $retried_image again without the cache before the last attempt."
            "$retried_build"
        fi
    done
    echo "All 3 push attempts failed: $retried_image is not published." >&2
    return 1
}
