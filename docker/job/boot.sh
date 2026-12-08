#!/bin/sh
# The boot job's command: one boot of a commit's snapshot, with the harness of main placed after the install.
# Usage: boot.sh <snapshot> <harness> <install seconds> <boot seconds>
# The step reached is the script's exit code (the cases of InstanceBoot's BootStep), because the commit's code runs as the same user and can write the output directory, but cannot set the exit code of the container's first process.
# The end of the install's error text and the harness's status line go to files in INTAKT_JOB_OUTPUT; they only explain the step.
set -u

snapshot="$1"
harness="$2"
install_seconds="$3"
boot_seconds="$4"

output="${INTAKT_JOB_OUTPUT:-/output}"
work="${TMPDIR:-/work}/boot"

# The job runner starts this script as the container's first process, which no process of the commit can kill, and kill -1 skips; outside a container (a test) nothing is killed, because -1 would reach every process of the user.
stop_the_commits_processes() {
    if [ "$$" -eq 1 ]; then
        kill -KILL -1 2> /dev/null
    fi
}

# The commit could leave a folder it made unwritable, or entries the runner refuses to read, so its rights are given back before everything is removed, and an output that stays is a step of its own.
clear_the_output() {
    chmod -R u+rwx "$output" 2> /dev/null
    rm -rf "$output"/* "$output"/.[!.]* "$output"/..?* 2> /dev/null
    [ -z "$(ls -A "$output" 2> /dev/null)" ] || exit 88
}

finish() {
    stop_the_commits_processes
    clear_the_output
    # Only a regular file, read to a bounded length, because the commit could leave a link to a device in its place.
    if [ -f "$work.log" ]; then
        # The end of the log only, because the runner refuses an output file past its size limit and composer's last lines name the failure.
        tail -c 4000 "$work.log" > "$output/install.log" 2> /dev/null
    fi
    if [ -f "$work.status" ]; then
        head -c 4000 "$work.status" > "$output/boot-status" 2> /dev/null
    fi
    exit "$1"
}

# Seconds between a step's TERM and its KILL, because a process that ignores TERM would otherwise hold the script until the job's own limit ends the container, and the step would never be reported.
kill_grace=10

# A start check that could not reach what the job needs (a registry through its proxy) is the infrastructure's fault, so the install never starts and the head never goes back for it, as in review.sh.
if [ -n "${INTAKT_REDUCED_MODE:-}" ]; then
    finish 89
fi

if ! mkdir -p "$work" || ! cp -R "$snapshot/." "$work/" || ! cd "$work"; then
    finish 80
fi

# Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; the container is what keeps the commit's code away from the install.
timeout -k "$kill_grace" "$install_seconds" composer install --no-interaction --no-progress --no-scripts > /dev/null 2> "$work.log" < /dev/null
status=$?
case "$status" in
    0) ;;
    # 137 is timeout's own code when its KILL after the grace ended the step.
    124|137) finish 81 ;;
    # The shell's codes for a command it cannot execute or cannot find: a missing composer is the image's fault, never the commit's.
    126|127) finish 82 ;;
    *) finish 83 ;;
esac

# Before the harness is placed, because a process a Composer plugin left running could replace it afterwards.
stop_the_commits_processes

# A link is refused, because writing the harness through it would change a file outside the work area.
if [ -L bin ] || { [ -e bin ] && [ ! -d bin ]; }; then
    finish 84
fi

# Removed before it is written, also as a folder, because the commit's own bin/instance may be a link, which writing would follow.
mkdir -p bin && rm -rf bin/instance && cp "$harness" bin/instance || finish 80

# Removed, so a status file the install left in the work area cannot stand in for the harness's.
rm -f "$work.status"

# bin/instance writes its status on descriptor 3 only; moved to stdout and its log to stderr, so no log line can pass for the status.
timeout -k "$kill_grace" "$boot_seconds" sh -c 'exec "$@" 3>&1 1>&2' sh php bin/instance > "$work.status" 2> /dev/null < /dev/null
status=$?
case "$status" in
    0) finish 86 ;;
    124|137) finish 85 ;;
    *) finish 87 ;;
esac
