#!/bin/bash
set -euo pipefail

# The admin API can change the whole server, so the start stops on a listener off loopback: the Caddyfile hands CADDY_ADMIN to Caddy as it is, and a bare port such as :2019 binds every interface.
if [[ ! ${CADDY_ADMIN:-localhost:2019} =~ ^(localhost|127\.0\.0\.1|\[::1\]):[0-9]+$ ]]; then
    # The refused value stays out of the log: an operator may have pasted a URL that carries a password.
    echo "intakt: CADDY_ADMIN must be a port on localhost, 127.0.0.1 or [::1] (for example localhost:2019); the value set was refused" >&2
    exit 1
fi

# Each start writes its own draft (mode 0600 from mktemp) and links it into place; the link fails when another start linked first, so starts at once all read the one complete value.
kept_secret() {
    local draft
    if [[ ! -e $1 ]]; then
        draft=$(mktemp "$1.XXXXXX") || return 1
        od -An -N32 -tx1 /dev/urandom | tr -d ' \n' > "$draft" || { rm -f "$draft"; return 1; }
        ln "$draft" "$1" 2>/dev/null || true
        rm -f "$draft"
    fi
    cat "$1"
}

# A value set in the environment (-e or .env.local) wins; an empty one is made once and kept next to the project file on the data volume, so the sessions and tokens it signs survive a restart. Assigned apart from the export, because export would hide a failed write.
export_secret() {
    local name=$1 file value
    [[ -z ${!name:-} ]] || return 0
    if [[ -z ${INTAKT_CONFIG:-} ]]; then
        echo "intakt: set $name, or set INTAKT_CONFIG so a generated one can be kept next to the project file" >&2
        exit 1
    fi
    file="$(dirname "$INTAKT_CONFIG")/$2"
    value=$(kept_secret "$file") || value=
    if [[ ! $value =~ ^[0-9a-f]{64}$ ]]; then
        echo "intakt: could not make or read $name in $file; set $name or make its folder writable" >&2
        exit 1
    fi
    export "$name=$value"
}

export_secret APP_SECRET app-secret
export_secret MERCURE_JWT_SECRET mercure-jwt-secret
# Fail here with a clear message instead of in the hub.
: "${APP_SECRET:?set APP_SECRET}"
: "${MERCURE_JWT_SECRET:?set MERCURE_JWT_SECRET}"
# The Caddyfile reads MERCURE_JWT_ISSUER without a default, so a missing one is named here instead of ending the web process silently.
: "${MERCURE_JWT_ISSUER:?set MERCURE_JWT_ISSUER}"

# Read from the sample project's data file, so the seed, the key check and this start name one router; bash alone, because the value is one plain top-level line.
router_url() {
    # Quotes are refused, because YAML would strip them and this read would not.
    local line pattern="^router_url:[[:space:]]*([^[:space:]\"']+)[[:space:]]*\$"
    while IFS= read -r line || [[ -n $line ]]; do
        [[ $line =~ $pattern ]] && { echo "${BASH_REMATCH[1]}"; return 0; }
    done < config/sample-project.yaml
    return 1
}

# The Hugging Face router speaks the OpenAI API, so its token stands in for the openai_compatible variables unless the owner set either. Assigned apart from the export, because export would hide a failed read.
if [[ -n ${HF_TOKEN:-} && -z ${OPENAI_COMPATIBLE_BASE_URL:-} && -z ${OPENAI_COMPATIBLE_API_KEY:-} ]]; then
    router=$(router_url) || { echo "intakt: config/sample-project.yaml names no router_url, so HF_TOKEN cannot be used" >&2; exit 1; }
    export OPENAI_COMPATIBLE_BASE_URL=$router
    export OPENAI_COMPATIBLE_API_KEY=$HF_TOKEN
fi

READY_MARK=var/sample-ready
# Kept until the last container rebuild below is done, because the health check boots the console, which would compile a container into the cache folder this start is removing (#5285).
BOOT_MARK=var/booting
mkdir -p var
touch "$BOOT_MARK"
rm -f "$READY_MARK"

php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

# Resolved as Symfony's kernel resolves APP_CACHE_DIR and APP_BUILD_DIR, so the folder removed is the one the kernel compiles into.
kernel_dir() {
    local dir=$1
    [[ $dir == /* ]] || dir="$PWD/$dir"
    echo "$dir/$2"
}

# Kept from the last read of the kernel's values, so the sweep below follows the same .env files and environment as the console it runs in.
container_engine=

# The cache and build folders are removed by hand, because cache:clear kept the image's container after the seed; the warmup runs in a new process so it reads the current keys and project file.
rebuild_container() {
    local out env cache build
    local -a values
    # A plain assignment, so a read that fails ends the start here, before anything is removed.
    out=$(kernel_values)
    mapfile -t values <<< "$out"
    # The read prints each value behind its name; anything else (a line more or less, another order) would shift a value into another one's place, so nothing is removed then.
    if [[ ${#values[@]} -ne 4 || ${values[0]} != APP_ENV=* || ${values[1]} != APP_CACHE_DIR=* || ${values[2]} != APP_BUILD_DIR=* || ${values[3]} != INTAKT_CONTAINER_ENGINE=* ]]; then
        echo "intakt: the read of the kernel's environment, folders and container engine did not print exactly APP_ENV, APP_CACHE_DIR, APP_BUILD_DIR and INTAKT_CONTAINER_ENGINE, so its old container cannot be removed" >&2
        exit 1
    fi
    env=${values[0]#APP_ENV=}
    cache=${values[1]#APP_CACHE_DIR=}
    build=${values[2]#APP_BUILD_DIR=}
    container_engine=${values[3]#INTAKT_CONTAINER_ENGINE=}
    if [[ -z $env || $env == */* ]]; then
        echo "intakt: could not read the kernel's environment, so its old container cannot be removed" >&2
        exit 1
    fi
    if [[ -n $cache ]]; then sweep "$(kernel_dir "$cache" "$env")"; else sweep "var/cache/$env"; fi
    [[ -z $build ]] || sweep "$(kernel_dir "$build" "$env")"
    php bin/console cache:warmup --no-interaction
}

# Moved aside before it is removed, because a console that boots meanwhile (a docker exec, a health check) writes into the folder by its name, and rm stops with "Directory not empty" when a file appears in the folder it empties; the boot then fills a new folder instead. The aside name comes from mktemp, so a folder an interrupted start left cannot collide with it.
sweep() {
    local aside path
    local -a old
    # A link (also one whose target is gone) is removed as itself, so the kernel can create its folder at that path; the folder it points to is not touched, as with rm -rf.
    if [[ -L $1 ]]; then
        rm -f "$1"
        return 0
    fi
    [[ -e $1 ]] || return 0
    mapfile -d '' -t old < <(find "$1" -mindepth 1 -depth -print0)
    aside=$(mktemp -d "$1.old.XXXXXX")
    if mv -T "$1" "$aside"; then
        rm -rf "$aside"
        return 0
    fi
    # A rename across layers of the image's filesystem (EXDEV) makes mv copy and then delete the live folder, which a concurrent boot can fill again. Only what the folder held before the move is removed (children before their folders; a folder that a boot filled meanwhile stays), so what a concurrent boot compiled survives.
    for path in "${old[@]}"; do
        if [[ -d $path && ! -L $path ]]; then rmdir "$path" 2> /dev/null || true; else rm -f "$path"; fi
    done
    rm -rf "$aside"
}

# Prints APP_ENV, APP_CACHE_DIR, APP_BUILD_DIR and INTAKT_CONTAINER_ENGINE as NAME=value, one per line, as bin/console sees them: Symfony Runtime loads the dotenv files with the runtime options bin/console gets (a dotenv_path, an APP_ENV a dotenv file sets), and a value in the environment wins. The environment is APP_ENV also when an env_var_name option names another variable, because bin/console passes APP_ENV to the kernel. A value with a control character ends the read before anything is printed, because a line break would read as two values and bash drops a NUL byte, so either would name another folder. Built from the options here instead of through vendor/autoload_runtime.php, which takes the project folder from where vendor really lies; the project folder is the working folder, as for bin/console in the image.
kernel_values() {
    php -r '
        require "vendor/autoload.php";
        $options = $_SERVER["APP_RUNTIME_OPTIONS"] ?? $_ENV["APP_RUNTIME_OPTIONS"] ?? [];
        if (is_string($options)) {
            $options = json_decode($options, true, 512, JSON_THROW_ON_ERROR);
        }
        $options += ["project_dir" => getcwd()];
        new Symfony\Component\Runtime\SymfonyRuntime($options);
        $lines = "";
        foreach (["APP_ENV", "APP_CACHE_DIR", "APP_BUILD_DIR", "INTAKT_CONTAINER_ENGINE"] as $name) {
            $value = $_SERVER[$name] ?? "";
            if (!is_string($value) || 1 === preg_match("/[\\x00-\\x1f\\x7f]/", $value)) {
                fwrite(STDERR, "intakt: $name holds a control character, so its value cannot be read and nothing is removed\n");
                exit(1);
            }
            $lines .= "$name=$value\n";
        }
        echo $lines;
    '
}

# Assigned apart from the export, because export would hide a failed write, and a start without the token would leave the printed MCP setup unusable.
export_owner_token() {
    local file=${MCP_OWNER_KEPT_FILE:?set MCP_OWNER_KEPT_FILE to where the MCP owner token is kept} token
    token=$(kept_secret "$file") || token=
    if [[ ! $token =~ ^[0-9a-f]{64}$ ]]; then
        echo "intakt: could not make or read the MCP owner token in $file; set MCP_OWNER_TOKEN or make its folder writable" >&2
        exit 1
    fi
    export MCP_OWNER_TOKEN=$token
}

# The notes about providers without a key go to standard error, so discarding standard output leaves them in the start log; a mark on the data volume keeps a restart from printing them again.
# Notes that fail or a mark that cannot be written only print the notes again at the next start, which is no reason to stop this one; a failure leaves the mark unwritten for that retry.
print_provider_notes_once() {
    local mark
    mark="$(dirname "$INTAKT_CONFIG")/provider-notes-shown"
    [[ -e $mark ]] && return 0
    if ! php bin/console intakt:ai:tiers >/dev/null; then
        echo "intakt: could not print the provider notes; the next start tries again" >&2
        return 0
    fi
    touch "$mark" 2>/dev/null || true
}

# After the last warmup, because the container it reads holds the current projects, and before the ready mark and any worker, because a judge or sizing call whose CLI cannot run is a setup error that would otherwise turn every reviewed head into an error status.
check_startup_clis() {
    if ! php bin/console intakt:ai:check-startup-clis --no-interaction; then
        echo "intakt: a tier names a CLI that cannot run where its callers run (this container or the review image), or one whose check failed, so nothing is started; the project, tier and CLI are named above" >&2
        exit 1
    fi
}

# Set by compose.yaml for the demo. The image's container was built without the provider keys, which arrive only now, so it is built again before the seed reads them and again after it writes the project.
if [[ -n ${INTAKT_SAMPLE_REPOSITORY:-} ]]; then
    : "${INTAKT_CONFIG:?set INTAKT_CONFIG to the project file the sample project is written to}"
    # A token the owner set wins; otherwise one is made once and kept on the data volume, so the printed token keeps working after a restart. Writes are allowed for the demo, because its point is to start a review from a client.
    export MCP_OWNER_ACCESS="${MCP_OWNER_ACCESS:-mcp_tool_write}"
    [[ -n ${MCP_OWNER_TOKEN:-} ]] || export_owner_token
    rebuild_container
    php bin/console intakt:sample:seed "$INTAKT_SAMPLE_REPOSITORY" "$INTAKT_CONFIG"
    rebuild_container
    check_startup_clis
    # Only when compose runs this service, because a plain docker run of the image with a sample (the CI smoke start) is not the compose demo and the command refuses there.
    [[ -z ${INTAKT_COMPOSE_SERVICE:-} ]] || php bin/console intakt:demo:create
    print_provider_notes_once
    # Set last, so the health check is green only once the sample is seeded; cleared above on every start, so a restart is not healthy before the seed has run again.
    touch "$READY_MARK"
# The project file is read only while the container is compiled, so every start builds it again before any worker acts on old projects: the image compiled its own without a project file, and a restart after the file was changed or removed still holds the projects the last start compiled.
else
    rebuild_container
    check_startup_clis
fi
rm -f "$BOOT_MARK"

# Before any process starts, because a restart, an update or a host reboot ends workers without their cleanup, and the job containers, egress proxies and networks they left would hold their names until a sweep by hand; what a live job holds keeps its lock and stays. Only for the Docker engine, so an install without one (the demo) starts without a socket.
if [[ $container_engine == docker ]] && ! php bin/console intakt:job:sweep --no-interaction; then
    echo "intakt: could not sweep the resources of ended jobs from the Docker Engine, so nothing is started; the reason is above" >&2
    exit 1
fi

# Before any consumer starts, because a hard kill or a host reboot gives the consumers no time to give their messages back, which would then wait the 90-minute redeliver timeout; a delivery whose consumer still lives keeps its lock and stays. Also without the sweep, because every install queues on Doctrine. A reviewer message given back ends the hold its delivery took, so its reviewer starts again at once.
if ! php bin/console intakt:messenger:recover-async-deliveries --no-interaction; then
    echo "intakt: could not give back the deliveries of consumers an earlier start left, so nothing is started; the reason is above" >&2
    exit 1
fi

# Validating first prints why FrankenPHP rejects the Caddyfile, which the web process alone would end on without a reason.
frankenphp validate --config Caddyfile --adapter caddyfile

web() {
    exec frankenphp run --config Caddyfile --adapter caddyfile
}

# Plain php, not frankenphp php-cli, until the SIGTERM probe of plan task T28 passes on FrankenPHP 1.13.4.
# The limits end a consumer on purpose, so what it leaks is dropped; the loop below starts it again.
# Quiet, because nothing tells when a consumer has printed its start banner, which then followed the dashboard address; Symfony still prints an error at quiet verbosity.
# Several processes, not one with --concurrency (#2724): the issue's SIGTERM case failed (during a review the concurrent consumer still runs when the stop's grace ends, ConcurrentConsumerJourneyTest), so its rule keeps this form; a plain worker also finishes its running message first, so this is no regression, and --concurrency would add amphp/parallel to the image.
async() {
    exec php bin/console messenger:consume async --memory-limit="${WORKER_MEMORY_CEILING_MB}M" --time-limit=3600 --quiet
}

scheduler_watcher() {
    exec php bin/console messenger:consume scheduler_watcher scheduler_retention --memory-limit="${WORKER_MEMORY_CEILING_MB}M" --time-limit=3600 --quiet
}

# Its own consumer, because a watcher tick can take longer than the resume poll's five seconds and would hold back the resume of steps an outage interrupted.
scheduler_resume() {
    exec php bin/console messenger:consume scheduler_resume --memory-limit="${WORKER_MEMORY_CEILING_MB}M" --time-limit=3600 --quiet
}

declare -A running=()

start() {
    "$1" &
    running[$!]=$1
}

stop_all() {
    trap - TERM INT
    # The job table, not running: bash runs this trap between the two commands of start, so a child can be started and not yet recorded, and the final wait would hang on it.
    local -a children
    mapfile -t children < <(jobs -p)
    kill -TERM "${children[@]}" 2>/dev/null || true
    # A consumer ignores SIGTERM until its worker exists (upstream/messenger-consume-ignores-early-sigterm), so what still runs after a grace period inside Docker's 10 s stop timeout is killed.
    # A deadline, not a count of pauses, because on a loaded machine every pause overruns and 80 of them passed the stop timeout; read from the uptime, which a wall clock step cannot move (in hundredths of a second).
    local deadline=$(( $(uptime_ticks) + 800 ))
    while any_running "${children[@]}" && (( $(uptime_ticks) < deadline )); do
        sleep 0.1
    done
    kill -KILL "${children[@]}" 2>/dev/null || true
    wait
    exit "$1"
}

uptime_ticks() {
    local up
    read -r up _ < /proc/uptime
    echo $(( 10#${up/./} ))
}

any_running() {
    local pid
    for pid in "$@"; do
        kill -0 "$pid" 2>/dev/null && return 0
    done
    return 1
}

restart() {
    local name=${running[$1]}
    unset "running[$1]"

    # The web server is not started again here, because FrankenPHP restarts its own workers and Docker's restart policy restarts the container.
    if [[ $name == web ]]; then
        echo "intakt: the web server ended with status $2, stopping" >&2
        stop_all "$2"
    fi

    echo "intakt: $name ended with status $2, starting it again" >&2
    start "$name"
}

# A child killed by a signal while a command runs is reaped by bash and unknown to wait -n ("no such job"), so every child is checked by pid and its status taken with a plain wait, which still has it.
restart_ended() {
    local pid status
    for pid in "${!running[@]}"; do
        kill -0 "$pid" 2>/dev/null && continue
        status=0
        wait "$pid" 2>/dev/null || status=$?
        restart "$pid" "$status"
    done
}

# Bash runs the TERM trap only after a foreground command ends, so a call or pause that takes seconds would add them to the 8 s grace of stop_all and pass Docker's 10 s stop timeout; as a job it is waited for, because wait returns at once on a trapped signal, and stop_all ends it with the other jobs.
as_job() {
    "$@" &
    wait "$!"
}

# Asked from the poll below instead of waited for before it, so ended children still start again while the server comes up.
# Printed only once intakt:server:health passes (the hub, a ready worker thread and the admin endpoints), which never renders the board: a board that takes seconds to render must not be requested by the start, because the server renders every abandoned request to the end. Printed last, because the server's start output buried it.
# The probe is one background job per attempt, collected on a later pass of the poll, so a slow probe never holds the restart of an ended consumer; it is limited to PROBE_SECONDS (then killed after as long again if it ignores TERM), and the stop ends it with the other jobs.
# Attempts are spaced by a gap that doubles up to PROBE_MAX_GAP passes and there are PROBE_ATTEMPTS of them, so a server that never gets ready is not asked for days; after the last one the probe stops for this start and says so.
# The three limits can be set in the environment so a test reaches the last attempt in seconds.
PROBE_SECONDS=${INTAKT_PROBE_SECONDS-}
PROBE_ATTEMPTS=${INTAKT_PROBE_ATTEMPTS-}
PROBE_MAX_GAP=${INTAKT_PROBE_MAX_GAP-}
# A value that is not a number would end the script under set -u and take the consumer restarts with it, and timeout 0 sets no limit while no attempts or no gap would never print the address, so each falls back to its default. Counts are read as base 10 so 08 is not octal.
[[ $PROBE_SECONDS =~ ^([0-9]*[1-9][0-9]*(\.[0-9]+)?|0*\.[0-9]*[1-9][0-9]*)$ ]] || PROBE_SECONDS=10
[[ $PROBE_ATTEMPTS =~ ^[0-9]{1,6}$ ]] && (( 10#$PROBE_ATTEMPTS > 0 )) && PROBE_ATTEMPTS=$((10#$PROBE_ATTEMPTS)) || PROBE_ATTEMPTS=10
[[ $PROBE_MAX_GAP =~ ^[0-9]{1,6}$ ]] && (( 10#$PROBE_MAX_GAP > 0 )) && PROBE_MAX_GAP=$((10#$PROBE_MAX_GAP)) || PROBE_MAX_GAP=30
readonly PROBE_SECONDS PROBE_ATTEMPTS PROBE_MAX_GAP
address_shown=
probe_pid=
probe_attempts=0
probe_gap=1
probe_next=0
pass=0
print_dashboard_address() {
    address_shown=1
    echo "intakt: the dashboard is ready at http://localhost:${DASHBOARD_PORT}"
}

show_dashboard_address_once() {
    [[ -n ${INTAKT_SAMPLE_REPOSITORY:-} && -z $address_shown ]] || return 0
    pass=$((pass + 1))

    if [[ -n $probe_pid ]]; then
        kill -0 "$probe_pid" 2>/dev/null && return 0
        local status=0
        wait "$probe_pid" 2>/dev/null || status=$?
        probe_pid=
        if (( status == 0 )); then
            print_dashboard_address
            return 0
        fi
        if (( probe_attempts >= PROBE_ATTEMPTS )); then
            echo "intakt: the server did not report healthy after $probe_attempts checks, so the dashboard address is not printed (docker compose ps shows the container's health)" >&2
            address_shown=gave-up
            return 0
        fi
        probe_next=$((pass + probe_gap))
        probe_gap=$(( probe_gap * 2 > PROBE_MAX_GAP ? PROBE_MAX_GAP : probe_gap * 2 ))
        return 0
    fi

    (( pass >= probe_next )) || return 0
    probe_attempts=$((probe_attempts + 1))
    FRANKENPHP_ADMIN_URL="http://${CADDY_ADMIN:-localhost:2019}" timeout --kill-after="$PROBE_SECONDS" "$PROBE_SECONDS" php bin/console intakt:server:health --no-ansi >/dev/null 2>&1 &
    probe_pid=$!
}

trap 'stop_all 0' TERM INT

start web
for _ in $(seq "$MESSENGER_CONSUMERS"); do
    start async
done
start scheduler_watcher
start scheduler_resume

# A poll instead of wait -n, which blocks on the live children once it has forgotten a dead one; the second is also the pause before an ended consumer starts again, and it runs as a job, so the TERM trap runs at once instead of after it.
while :; do
    as_job sleep 1
    restart_ended
    show_dashboard_address_once
done
