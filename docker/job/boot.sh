#!/bin/sh
# The boot job's command: one boot of a commit's snapshot, with the harness of main placed after the install.
# Usage: boot.sh <snapshot> <harness> <install seconds> <boot seconds>
# The step reached, the install's error text and the harness's status line go to files in INTAKT_JOB_OUTPUT, the job's only way to hand its result back.
set -u

snapshot="$1"
harness="$2"
install_seconds="$3"
boot_seconds="$4"

output="${INTAKT_JOB_OUTPUT:-/output}"
work="${TMPDIR:-/work}/boot"

result() {
    printf '%s\n' "$1" > "$output/boot-result"
}

if ! mkdir -p "$work" || ! cp -R "$snapshot/." "$work/" || ! cd "$work"; then
    result 'not-prepared'
    exit 1
fi

# Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; the container is what keeps the commit's code away from the install.
timeout "$install_seconds" composer install --no-interaction --no-progress --no-scripts > /dev/null 2> "$work.log" < /dev/null
status=$?
# The end of the log only, because the runner refuses an output file past its size limit and composer's last lines name the failure.
tail -c 4000 "$work.log" > "$output/install.log"
case "$status" in
    0) ;;
    124) result 'install-timed-out'; exit 1 ;;
    # The shell's codes for a command it cannot execute or cannot find: a missing composer is the image's fault, never the commit's.
    126|127) result 'install-could-not-run'; exit 1 ;;
    *) result 'install-failed'; exit 1 ;;
esac

# A link is refused, because writing the harness through it would change a file outside the work area.
if [ -L bin ] || { [ -e bin ] && [ ! -d bin ]; }; then
    result 'bin-not-plain'
    exit 1
fi

# Removed before it is written, because the commit's own bin/instance may be a link, which writing would follow.
mkdir -p bin && rm -f bin/instance && cp "$harness" bin/instance || { result 'not-prepared'; exit 1; }

# bin/instance writes its status on descriptor 3 only; moved to stdout and its log to stderr, so no log line can pass for the status.
timeout "$boot_seconds" sh -c 'exec "$@" 3>&1 1>&2' sh php bin/instance > "$output/boot-status" 2> /dev/null < /dev/null
status=$?
if [ "$status" -eq 124 ]; then
    result 'boot-timed-out'
    exit 1
fi

printf '%s\n' "$status" > "$output/boot-exit"
result 'booted-run'
