#!/bin/sh
# The boot job's command: one boot of a commit's snapshot, with the harness of main placed after the install.
# Usage: boot.sh <snapshot> <harness> <install seconds> <boot seconds>
# The step reached, the end of the install's error text, the harness's status line and its exit code go to files in INTAKT_JOB_OUTPUT, the job's only way to hand its result back.
set -u

snapshot="$1"
harness="$2"
install_seconds="$3"
boot_seconds="$4"

output="${INTAKT_JOB_OUTPUT:-/output}"
work="${TMPDIR:-/work}/boot"
exit_code=''

# The job runner starts this script as the container's first process, which no process of the commit can kill, and kill -1 skips; outside a container (a test) nothing is killed, because -1 would reach every process of the user.
stop_the_commits_processes() {
    if [ "$$" -eq 1 ]; then
        kill -KILL -1 2> /dev/null
    fi
}

# The commit's code runs as the same user and can write the output directory, so its processes are stopped first and everything it put there is removed: the step and the exit code come from this script alone.
finish() {
    stop_the_commits_processes
    rm -rf "$output"/* "$output"/.[!.]* "$output"/..?* 2> /dev/null
    # Only a regular file, read to a bounded length, because the commit could leave a link to a device in its place.
    if [ -f "$work.log" ]; then
        # The end of the log only, because the runner refuses an output file past its size limit and composer's last lines name the failure.
        tail -c 4000 "$work.log" > "$output/install.log"
    fi
    if [ -n "$exit_code" ]; then
        if [ -f "$work.status" ]; then
            head -c 4000 "$work.status" > "$output/boot-status"
        fi
        printf '%s\n' "$exit_code" > "$output/boot-exit"
    fi
    printf '%s\n' "$1" > "$output/boot-result"
    exit 0
}

if ! mkdir -p "$work" || ! cp -R "$snapshot/." "$work/" || ! cd "$work"; then
    finish 'not-prepared'
fi

# Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; the container is what keeps the commit's code away from the install.
timeout "$install_seconds" composer install --no-interaction --no-progress --no-scripts > /dev/null 2> "$work.log" < /dev/null
status=$?
case "$status" in
    0) ;;
    124) finish 'install-timed-out' ;;
    # The shell's codes for a command it cannot execute or cannot find: a missing composer is the image's fault, never the commit's.
    126|127) finish 'install-could-not-run' ;;
    *) finish 'install-failed' ;;
esac

# Before the harness is placed, because a process a Composer plugin left running could replace it afterwards.
stop_the_commits_processes

# A link is refused, because writing the harness through it would change a file outside the work area.
if [ -L bin ] || { [ -e bin ] && [ ! -d bin ]; }; then
    finish 'bin-not-plain'
fi

# Removed before it is written, also as a folder, because the commit's own bin/instance may be a link, which writing would follow.
mkdir -p bin && rm -rf bin/instance && cp "$harness" bin/instance || finish 'not-prepared'

# bin/instance writes its status on descriptor 3 only; moved to stdout and its log to stderr, so no log line can pass for the status.
timeout "$boot_seconds" sh -c 'exec "$@" 3>&1 1>&2' sh php bin/instance > "$work.status" 2> /dev/null < /dev/null
status=$?
if [ "$status" -eq 124 ]; then
    finish 'boot-timed-out'
fi

exit_code="$status"
finish 'booted-run'
