#!/bin/sh
# The review job's command: one reviewer reads a read-only checkout of the exact head and reaches only its vendor through the job's proxy.
# Usage: review.sh <checkout> <head> <prompt file> <provider> <model> [<login file> [<diff file name> [<diff reader> [<probe folder> [<login gateway> <pass>]]]]]
# With a login gateway (claude_code only; the four slots before it may then be empty), the CLI sends its requests to that address in the job's proxy (docker/egress-proxy/login-gateway.mjs)
# with the pass as CLAUDE_CODE_OAUTH_TOKEN; the account's login itself is nowhere in this job, because whatever the CLI can read, a command it starts can read too.
# The login file is codex's alone: the gateway signs in to Claude Code's vendor only, so codex still gets its login in the job.
# Refuses with exit 1, before the CLI runs, a login that cannot be read, a login file for claude_code, a login gateway for codex or without its pass, a git older than 2.40, a checkout that is a link or writable, carries a repository setting a clone does not write,
# is not at <head> or differs from it, a job without the proxy, HOME or the CLI, and an answer file or a checkout it cannot open; otherwise runs the provider's CLI (claude_code or codex) in the checkout.
# The one exception to "differs from it": with a diff file name (the login slot may then be empty), the checkout's root holds that one plain,
# regular, untracked file with the whole diff of a review whose prompt cut it; any other name, a link, a folder or a path the head holds is refused.
# Claude Code reads that file with its Read tool; Codex, whose file tools are off, gets the diff reader (docker/job/read-review-diff.mjs, the eighth argument, codex only)
# as an MCP server, run with the image's node, whose one tool returns that file alone.
# With a probe folder (the ninth argument; the login, diff file name and diff reader slots may then be empty), either CLI also gets the probe tool
# (run-review-probe.mjs there, run with the image's node) as an MCP server that writes the probe into INTAKT_JOB_OUTPUT and waits for the answer.
# Also exits with 1 before the CLI runs when the log or its start line cannot be written, and after it when its exit line cannot.
# Writes review.log (refusals, '<provider> started' just before the CLI, the CLI's errors, '<provider> exited with <status>') and answer (the CLI's standard output) into INTAKT_JOB_OUTPUT.
# Each of its own lines starts on a new line, because git or the CLI may have left its last error without a line end.
# First, because bash as the image's sh takes its options from SHELLOPTS and BASHOPTS: tracing would write the login to the log, allexport would put it into the environment of every command,
# errexit, noclobber, pipefail and lastpipe would end the script or lose a reason where it expects to go on. The letters are those every POSIX shell knows; the loop turns off whatever else is on.
# posix stays as the shell was started, and globasciiranges, a default, keeps [0-9a-f] to these bytes. noexec cannot be turned off: such a shell runs nothing, so the job ends with 0, no log and no CLI.
set +abCefmuvx
set -f
# Before any other command, because a function bash imports from the image's environment stands in for the command of its name; only bash knows declare -F.
unset -f declare
for name in $(declare -F 2> /dev/null); do
    unset -f -- "$name"
done
# Next the other variables shells read, so neither this script nor a shell the CLI starts gets them, also from a shell such as dash, which only passes them on.
# Not unset where export -n works: in bash the first two are read-only, the third would end posix mode, and the fourth would close the file it names.
for name in SHELLOPTS BASHOPTS POSIXLY_CORRECT BASH_XTRACEFD; do
    if (export -n "$name") 2> /dev/null; then
        export -n "$name"
    elif (unset "$name") 2> /dev/null; then
        unset "$name"
    fi
done
# The history variables too, because bash with history and allexport on exports HISTSIZE and HISTFILESIZE before the script's first command.
unset BASH_ARGV0 BASH_COMPAT BASH_ENV BASH_LOADABLES_PATH CDPATH ENV EXECIGNORE FUNCNEST GLOBIGNORE GLOBSORT HISTFILE HISTFILESIZE HISTSIZE IFS OPTERR PS4 TIMEFORMAT TMOUT
for option in $(set -o | sed -n 's/[[:space:]][[:space:]]*on$//p') $(shopt -s 2> /dev/null | sed 's/[[:space:]].*//'); do
    case "$option" in
        posix | globasciiranges) ;;
        *)
            # Tried in a subshell, because a shell without the option ends at a failed set, and bash cannot change a few that are read-only.
            if (set +o "$option") 2> /dev/null; then
                set +o "$option"
            elif (shopt -u "$option") 2> /dev/null; then
                shopt -u "$option"
            fi
            ;;
    esac
done
set -u
set -f

output="${INTAKT_JOB_OUTPUT:-/output}"
# Made absolute, because the CLI runs in the checkout and the script writes the log after it as well.
case "$output" in
    /*) ;;
    *) output="$PWD/$output" ;;
esac
log="$output/review.log"
# true instead of :, because a redirection that fails on a special built-in ends the shell with a status of its own.
true > "$log" || exit 1

refuse() {
    printf '\nrefused: %s\n' "$1" >> "$log"
    exit 1
}

if [ "$#" -lt 5 ] || [ "$#" -gt 11 ]; then
    refuse 'usage: review.sh <checkout> <head> <prompt file> <provider> <model> [<login file> [<diff file name> [<diff reader> [<probe folder> [<login gateway> <pass>]]]]]'
fi

arguments="$#"
checkout="$1"
head="$2"
prompt="$3"
provider="$4"
model="$5"
login="${6:-}"
diff_file="${7:-}"
reader="${8:-}"
probes="${9:-}"
gateway="${10:-}"
pass="${11:-}"
index="${TMPDIR:-/work}/review-index"
hooks="${TMPDIR:-/work}/review-hooks"
attributes="${TMPDIR:-/work}/review-attributes"

# The image may export git variables (GIT_DIR, GIT_INDEX_FILE, GIT_CONFIG_COUNT and the like), NODE_OPTIONS, which would point git elsewhere or load code into the CLI.
# A function whose name posix mode refuses stays in the environment, where no shell command removes it and a bash the CLI starts would take it.
# Also refuses on a value with a line that starts with BASH_FUNC_, because env cannot tell such a line from a name, and refusing is the safe side (decided in #2017).
harden_environment() {
    for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
        unset "$name"
    done
    unset NODE_OPTIONS
    if env | grep -q '^BASH_FUNC_'; then
        refuse 'the image exports a shell function'
    fi
    GIT_CONFIG_GLOBAL=/dev/null
    GIT_CONFIG_NOSYSTEM=1
    GIT_ATTR_NOSYSTEM=1
    export GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM GIT_ATTR_NOSYSTEM
    # Whatever the image sets, because Codex names a spent plan's reset in local time without its zone, and Intakt reads it as UTC.
    TZ=UTC
    export TZ
}

# The job's internal network has no other way out, and with no bypass list every request of the CLI goes through the proxy.
require_the_proxy() {
    unset NO_PROXY no_proxy ALL_PROXY all_proxy
    proxy="${HTTPS_PROXY:-}"
    if [ -z "$proxy" ] || [ "${https_proxy:-}" != "$proxy" ] || [ "${HTTP_PROXY:-}" != "$proxy" ] || [ "${http_proxy:-}" != "$proxy" ]; then
        refuse 'the job has no egress proxy'
    fi
    if [ -z "${INTAKT_JOB_EGRESS:-}" ]; then
        refuse 'the job has no egress allowlist'
    fi
    if [ -n "${INTAKT_REDUCED_MODE:-}" ]; then
        refuse "the start check failed: $INTAKT_REDUCED_MODE"
    fi
}

# Pinned to the checkout, without its replace refs, which would make git compare the checkout against another commit's tree,
# with an index read from the head, because the checkout's own index could hide a change behind its flags or file times,
# with an empty hooks folder, because the checkout's .git/hooks would run on read-tree, and with an empty attributes file in place of
# the user's (under XDG_CONFIG_HOME or HOME, read even with GIT_CONFIG_GLOBAL set), whose rules could let a changed file compare equal.
checkout_git() {
    GIT_INDEX_FILE="$index" git --git-dir="$checkout/.git" --work-tree="$checkout" --no-replace-objects --no-optional-locks \
        -c core.untrackedCache=false -c core.hooksPath="$hooks" -c core.attributesFile="$attributes" "$@"
}

# Made anew, so nothing the job folder held before can stand in for them.
prepare_empty_git_files() {
    { rm -rf -- "$hooks" "$attributes" && mkdir -- "$hooks" && true > "$attributes"; } 2>> "$log" \
        || refuse 'the job folder cannot hold the empty hooks folder and attributes file'
}

# status needs --attr-source (git 2.40), and an older git would refuse every review with a reason that does not name the cause.
require_a_recent_git() {
    version="$(git --version 2>> "$log")"
    major="$(printf '%s\n' "$version" | sed -n 's/^git version \([0-9][0-9]*\)\.[0-9][0-9]*.*/\1/p')"
    minor="$(printf '%s\n' "$version" | sed -n 's/^git version [0-9][0-9]*\.\([0-9][0-9]*\).*/\1/p')"
    if [ -z "$major" ] || [ -z "$minor" ] || [ "$major" -lt 2 ] || { [ "$major" -eq 2 ] && [ "$minor" -lt 40 ]; }; then
        refuse "the checkout checks need git 2.40 or later, found: $version"
    fi
}

require_a_read_only_checkout() {
    # find does not descend into a link it is given, so a link to a folder would hide every writable entry in it; the job mounts a real folder.
    if [ -L "$checkout" ]; then
        refuse 'the checkout is a link'
    fi
    if [ ! -d "$checkout/.git" ] || [ -L "$checkout/.git" ]; then
        refuse 'the checkout has no .git folder of its own'
    fi
    # Every file and folder, because a writable file stays writable inside a read-only folder; an entry that cannot be checked refuses too.
    find "$checkout" -exec sh -c 'for path do [ ! -w "$path" ] || exit 1; done' intakt-review {} + 2>> "$log" \
        || refuse 'the checkout is writable'
}

# Only what git clone or git init writes on Linux, because any other setting (an fsmonitor, hooks, filters, an include,
# attributes such as ident that let a changed file compare equal) could run a command or hide a change.
require_only_clone_settings() {
    for file in commondir config.worktree objects/info/alternates info/attributes; do
        if [ -e "$checkout/.git/$file" ] || [ -L "$checkout/.git/$file" ]; then
            refuse "the checkout has .git/$file"
        fi
    done
    if [ ! -f "$checkout/.git/config" ] || [ -L "$checkout/.git/config" ]; then
        refuse 'the checkout has no regular .git/config'
    fi
    settings="$(git config --file "$checkout/.git/config" --list)" || refuse 'the checkout settings cannot be read'
    printf '%s\n' "$settings" | while IFS= read -r setting; do
        case "$setting" in
            core.repositoryformatversion=0 | core.repositoryformatversion=1 | core.filemode=true | core.bare=false \
                | core.logallrefupdates=true | extensions.objectformat=sha1 | extensions.objectformat=sha256 \
                | remote.origin.url=* | remote.origin.fetch=* | branch.*.remote=* | branch.*.merge=*) ;;
            *) exit 1 ;;
        esac
    done || refuse 'the checkout has a setting a clone does not write'
}

require_the_head() {
    case "$head" in
        *[!0-9a-f]* | '') refuse 'the head is not a commit id' ;;
    esac
    if [ "${#head}" -ne 40 ] && [ "${#head}" -ne 64 ]; then
        refuse 'the head is not a commit id'
    fi
    if [ "$(checkout_git rev-parse --verify --quiet 'HEAD^{commit}' 2>> "$log")" != "$head" ]; then
        refuse "the checkout is not at $head"
    fi
}

is_an_empty_folder() {
    [ -d "$1" ] && [ ! -L "$1" ] && entries="$(find "$1/." ! -name . -prune -print 2>> "$log")" && [ -z "$entries" ]
}

# A clone leaves every folder the head holds as a submodule (a gitlink) empty. The checks after this one do not look inside such a folder,
# so a file planted there would stay hidden, and git status starts git in a repository planted there, which runs that repository's fsmonitor.
require_empty_submodule_folders() {
    tab="$(printf '\t')"
    staged="$(checkout_git -c core.quotePath=false ls-files --stage 2>> "$log")" || refuse 'the head cannot be read'
    # The loop is a subshell of its own, so a refusal ends only the loop, hence the exit after it.
    printf '%s\n' "$staged" | sed -n "s/^160000 [^$tab]*$tab//p" | while IFS= read -r path; do
        case "$path" in
            # Not the folder's name but git's quoted form of it, and an empty folder with the quoted name could stand in for the real one.
            \"*) refuse 'the head has a submodule path with a character git quotes' ;;
        esac
        is_an_empty_folder "$checkout/$path" || refuse 'the checkout has a submodule folder that is not an empty folder'
    done || exit 1
}

# Untracked files are listed against the head's own .gitignore files only, never info/exclude; a .gitignore that is not the head's
# could ignore itself and what it hides, so git listing one among the ignored files refuses the checkout too.
require_no_change() {
    rm -f -- "$index"
    checkout_git read-tree HEAD 2>> "$log" || refuse 'the head cannot be read'
    require_empty_submodule_folders
    # Attributes from the empty tree, not the head's .gitattributes, so no ident, eol or encoding rule can make changed content compare equal.
    empty_tree="$(checkout_git hash-object -t tree --stdin < /dev/null 2>> "$log")" || refuse 'the head cannot be read'
    changes="$(checkout_git --attr-source="$empty_tree" status --porcelain --untracked-files=no --ignore-submodules=none 2>> "$log")" || refuse 'the checkout status cannot be read'
    if [ -n "$changes" ]; then
        refuse 'the checkout differs from the head'
    fi
    untracked="$(checkout_git ls-files --others --exclude-per-directory=.gitignore 2>> "$log")" || refuse 'the untracked files cannot be listed'
    # Empty without a diff file, so then any untracked file refuses; with one, it alone may be listed, or nothing when the head's .gitignore hides it.
    if [ -n "$untracked" ] && [ "$untracked" != "$diff_file" ]; then
        refuse 'the checkout has untracked files'
    fi
    if [ -n "$diff_file" ]; then
        require_the_diff_file
    fi
    ignored="$(checkout_git ls-files --others --ignored --directory --exclude-per-directory=.gitignore 2>> "$log")" || refuse 'the ignored files cannot be listed'
    printf '%s\n' "$ignored" | grep -Eq '(^|/)\.gitignore"?$'
    case "$?" in
        0) refuse 'the checkout has a .gitignore the head does not hold' ;;
        1) ;;
        *) refuse 'the ignored files cannot be searched' ;;
    esac
    rm -f -- "$index"
}

# Only the name Intakt gives (intakt-diff-, 32 lowercase hex digits, .diff), so the name holds no slash, no dot folder and no character git quotes,
# and the file sits at the checkout's root, where nothing of the head can lead it elsewhere.
require_a_diff_file_name() {
    digits="${diff_file#intakt-diff-}"
    digits="${digits%.diff}"
    case "$diff_file" in
        intakt-diff-*.diff) ;;
        *) refuse 'the diff file name is not one Intakt gives' ;;
    esac
    case "$digits" in
        *[!0-9a-f]* | '') refuse 'the diff file name is not one Intakt gives' ;;
    esac
    if [ "${#digits}" -ne 32 ]; then
        refuse 'the diff file name is not one Intakt gives'
    fi
}

# Codex has no tool of its own that reads a file, so it gets the diff only through the reader, and Claude Code, which reads the file itself, never gets a reader.
require_the_diff_reader() {
    if [ "$provider" = claude_code ]; then
        if gives_a_reader; then
            refuse 'a diff reader is given to codex alone'
        fi
        return
    fi
    if ! gives_a_reader; then
        refuse 'a diff file for codex needs the diff reader'
    fi
    if [ -L "$reader" ] || [ ! -f "$reader" ] || [ ! -r "$reader" ]; then
        refuse 'the diff reader cannot be read'
    fi
}

# Eight arguments give a reader even when the eighth is empty, as before the probe folder; with nine an empty slot is no reader.
gives_a_reader() {
    [ "$arguments" -eq 8 ] || [ -n "$reader" ]
}

# The folder is Intakt's read-only mount of this job alone; the tool in it is checked like the diff reader, so a link cannot stand in for it.
require_the_probe_tool() {
    if [ -L "$probes" ] || [ ! -d "$probes" ] || [ -L "$probes/run-review-probe.mjs" ] || [ ! -f "$probes/run-review-probe.mjs" ] || [ ! -r "$probes/run-review-probe.mjs" ]; then
        refuse 'the probe tool cannot be read'
    fi
}

# Listing with no ignore rule tells a diff copy a .gitignore hides from a path the head holds.
require_the_diff_file() {
    if [ -L "$checkout/$diff_file" ] || [ ! -f "$checkout/$diff_file" ]; then
        refuse 'the diff file is not a regular file'
    fi
    other="$(checkout_git ls-files --others -- "$diff_file" 2>> "$log")" || refuse 'the untracked files cannot be listed'
    if [ "$other" != "$diff_file" ]; then
        refuse 'the diff file is a path the head holds'
    fi
}

# Each way of signing in with its own provider alone, so a login file can never put the account's login back where Claude Code's commands could read it.
# A gateway without its pass would refuse every request of the CLI, so the job says so before it starts one.
require_the_providers_own_way_to_sign_in() {
    if [ "$provider" = claude_code ] && [ -n "$login" ]; then
        refuse 'a login file is given to codex alone'
    fi
    if [ -z "$gateway" ] && [ -z "$pass" ] && [ "$arguments" -lt 10 ]; then
        return
    fi
    if [ "$provider" != claude_code ]; then
        refuse 'a login gateway is given to claude_code alone'
    fi
    if [ -z "$gateway" ]; then
        refuse 'the login gateway has no address'
    fi
    if [ -z "$pass" ]; then
        refuse 'the login gateway has no pass'
    fi
    gateway_host="${gateway#*://}"
    gateway_host="${gateway_host%%:*}"
}

# Read before the CLI starts, so a failed or empty read refuses the job instead of letting the CLI fall back to another login.
# Kept unexported, and unset first, because a variable the image exports under this name would stay exported with the login in it.
read_the_login() {
    unset token
    token="$(cat -- "$login" 2>> "$log")" || refuse 'the login cannot be read'
    if [ -z "$token" ]; then
        refuse 'the login cannot be read'
    fi
}

# An API key, another login or another address of the image would win over the gateway.
drop_the_images_logins() {
    if [ -n "$gateway" ]; then
        unset ANTHROPIC_API_KEY ANTHROPIC_AUTH_TOKEN ANTHROPIC_BASE_URL CLAUDE_CODE_OAUTH_TOKEN
    fi
}

# Codex reads its login from auth.json in its home, so the login goes into a folder of its own in the job's work area, for the owner alone and never into an argument or the environment.
# A folder that exists already is refused, because it may hold files or a link the job did not write.
place_the_codex_login() {
    codex_home="${TMPDIR:-/work}/codex-home"
    (umask 077 && mkdir -- "$codex_home" && printf '%s' "$token" > "$codex_home/auth.json") 2>> "$log" || refuse 'the codex login cannot be placed'
}

# Only reads of the checkout for Claude Code, and no settings, so neither the head's settings nor a hook can give it more. dontAsk refuses whatever the
# allow rule does not name, a committed link out of the checkout included, because the CLI checks the place a link leads to as well; the deny rules
# name where codex's login is mounted, the CLI's environment and what else the job holds, so no read of them works whatever another rule allows.
# They are the second fence: the CLI enforces them on itself, so the login is kept out of the job instead of behind them.
# In a rule, // starts an absolute path.
run_claude_code() {
    set -- -p --model "$model" --output-format stream-json --verbose --tools Read,Grep,Glob --permission-mode dontAsk \
        --allowedTools "Read(/$checkout/**)" \
        --disallowedTools 'Read(//input/login)' "Read(/$prompt)" "Read(/$output/**)" "Read(/$HOME/**)" 'Read(//proc/**)' 'Read(//dev/**)' 'Read(//sys/**)' \
        --setting-sources '' --strict-mcp-config --no-session-persistence
    # The probe tool is its one MCP server, allowed by its own rule, because dontAsk refuses a tool no rule names; --strict-mcp-config keeps every other server out.
    if [ -n "$probes" ]; then
        set -- "$@" --mcp-config "{\"mcpServers\":{\"intakt_probe\":{\"type\":\"stdio\",\"command\":$probe_command,\"args\":[$probe_arguments]}}}" \
            --allowedTools 'mcp__intakt_probe__run_probe'
    fi
    # The job's proxy stands for every other host, and the gateway's alone is reached without it, because Squid opens tunnels to the allowlist only.
    if [ -n "$gateway" ]; then
        ANTHROPIC_BASE_URL="$gateway" CLAUDE_CODE_OAUTH_TOKEN="$pass" NO_PROXY="$gateway_host" no_proxy="$gateway_host" claude "$@"
    else
        claude "$@"
    fi
}

# Codex enables its shell and other tools by default, so each is switched off by name, as for the in-process Codex reviewer.
# Its login is in the job, so these switches and the two MCP servers, which take no path, are all that keeps the model from it: a tool switched back on could read auth.json.
run_codex() {
    # Into the CLI's environment alone; a key of the image is dropped before, because it would win over the login.
    if [ -n "$login" ]; then
        CODEX_HOME="$codex_home" run_codex_cli
    else
        run_codex_cli
    fi
}

run_codex_cli() {
    set -- exec --json --sandbox read-only --ephemeral --ignore-user-config --ignore-rules \
        --disable shell_tool --disable unified_exec --disable apps --disable plugins --disable browser_use \
        --disable in_app_browser --disable computer_use --disable multi_agent --disable image_generation \
        --disable view_image --disable hooks --model "$model" --config 'web_search="disabled"'
    # The reader and the probe tool are the only MCP servers, as the user config is ignored; required, so one that cannot start fails the run.
    if [ -n "$diff_file" ]; then
        set -- "$@" --config "mcp_servers.intakt_diff.command=$reader_command" --config "mcp_servers.intakt_diff.args=[$reader_arguments]" \
            --config 'mcp_servers.intakt_diff.enabled_tools=["read_diff"]' --config 'mcp_servers.intakt_diff.required=true'
        # The CLI cuts a tool's result in the model's context to its model's default budget, far below the ceiling a cut diff is over, yet logs it whole up to 1 MiB; at four bytes a token, as the CLI counts, this budget covers every result the log keeps whole, so a logged whole read is one the model got.
        set -- "$@" --config 'tool_output_token_limit=262144'
    fi
    # A probe waits for its install and run far past the CLI's tool-call limit, so the job's longest limit is its limit.
    if [ -n "$probes" ]; then
        set -- "$@" --config "mcp_servers.intakt_probe.command=$probe_command" --config "mcp_servers.intakt_probe.args=[$probe_arguments]" \
            --config 'mcp_servers.intakt_probe.enabled_tools=["run_probe"]' --config 'mcp_servers.intakt_probe.required=true' \
            --config "mcp_servers.intakt_probe.tool_timeout_sec=$probe_seconds"
    fi
    codex "$@" -
}

# A TOML basic string, which the CLI parses each setting's value as; a quote, a backslash or a control character would need an escape, so such a path is refused instead.
toml_string() {
    case "$1" in
        *[\"\\]* | *[[:cntrl:]]*) return 1 ;;
    esac
    printf '"%s"' "$1"
}

# Absolute, because the CLI starts the reader in the checkout; node is the image's own, found before the CLI starts, so a missing one refuses the job instead of the run.
prepare_the_diff_reader() {
    case "$checkout" in
        /*) diff_path="$checkout/$diff_file" ;;
        *) diff_path="$PWD/$checkout/$diff_file" ;;
    esac
    case "$reader" in
        /*) reader_path="$reader" ;;
        *) reader_path="$PWD/$reader" ;;
    esac
    find_node
    reader_command="$(toml_string "$node")" && reader_file="$(toml_string "$reader_path")" && diff_argument="$(toml_string "$diff_path")" \
        || refuse 'the diff reader cannot be given a path with a quote, a backslash or a control character'
    reader_arguments="$reader_file,$diff_argument"
}

find_node() {
    node="$(command -v node)"
    case "$node" in
        /*) ;;
        *) refuse 'the image has no node' ;;
    esac
}

# The same strings serve Claude Code's JSON and Codex's TOML, because a path with no quote, backslash or control character is written alike in both.
# MCP_TOOL_TIMEOUT is Claude Code's limit for a tool call, in milliseconds; the job's time limit ends a probe that waits longer.
prepare_the_probe_tool() {
    case "$probes" in
        /*) probes_path="$probes" ;;
        *) probes_path="$PWD/$probes" ;;
    esac
    find_node
    probe_command="$(toml_string "$node")" && probe_tool="$(toml_string "$probes_path/run-review-probe.mjs")" && probe_folder="$(toml_string "$probes_path")" \
        && probe_output="$(toml_string "$output")" \
        || refuse 'the probe tool cannot be given a path with a quote, a backslash or a control character'
    probe_arguments="$probe_tool,$probe_folder,$probe_output"
    probe_seconds=1800
    MCP_TOOL_TIMEOUT=$((probe_seconds * 1000))
    export MCP_TOOL_TIMEOUT
}

# The last step that can refuse, so what is opened here is what the CLI gets, and nothing but the start line stands between this and the CLI.
# Each file is opened once, and with command, because a redirection that fails on exec itself ends the shell with 2 and no reason.
prepare_the_cli() {
    case "$provider" in
        claude_code) cli=claude ;;
        *) cli=codex ;;
    esac
    if [ -z "${HOME:-}" ]; then
        refuse 'the job has no HOME'
    fi
    if [ "$provider" = codex ] && [ -n "$diff_file" ]; then
        prepare_the_diff_reader
    fi
    if [ -n "$probes" ]; then
        prepare_the_probe_tool
    fi
    command exec < "$prompt" || refuse 'the prompt cannot be read'
    cd -- "$checkout" || refuse 'the checkout cannot be entered'
    command -v "$cli" > /dev/null || refuse "the image has no $cli"
    command exec 2>> "$log" || refuse 'the log cannot be written'
    command exec > "$output/answer" || refuse 'the answer cannot be written'
    if [ "$provider" = claude_code ]; then
        drop_the_images_logins
        CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1
        export CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC
    elif [ -n "$login" ]; then
        unset OPENAI_API_KEY CODEX_API_KEY OPENAI_BASE_URL CODEX_HOME
    fi
}

harden_environment
require_the_proxy
case "$provider" in
    claude_code | codex) ;;
    *) refuse "no reviewer CLI for the provider $provider" ;;
esac
if [ ! -f "$prompt" ] || [ ! -r "$prompt" ]; then
    refuse 'the prompt cannot be read'
fi
# An empty login slot only in front of a diff file name, so a login file that went missing never turns into a review without a login.
if { [ "$#" -eq 6 ] || [ -n "$login" ]; } && { [ ! -f "$login" ] || [ ! -r "$login" ] || [ ! -s "$login" ]; }; then
    refuse 'the login cannot be read'
fi
require_the_providers_own_way_to_sign_in
# With a probe folder the diff file name and the reader may be empty, but a reader still needs a diff file.
if [ "$#" -ge 7 ] && { [ "$#" -lt 9 ] || [ -n "$diff_file" ]; }; then
    require_a_diff_file_name
    require_the_diff_reader
elif [ -n "$reader" ]; then
    refuse 'a diff reader needs a diff file'
fi
# With a login gateway behind it the probe folder's slot may be empty too.
if [ "$#" -eq 9 ] || [ -n "$probes" ]; then
    require_the_probe_tool
fi
require_a_recent_git
prepare_empty_git_files
require_a_read_only_checkout
require_only_clone_settings
require_the_head
require_no_change
if [ -n "$login" ]; then
    read_the_login
    place_the_codex_login
fi

prepare_the_cli

# The last thing before the CLI, so a job the engine stops later is known to have run it and may have spent tokens; no line, no CLI.
if ! printf '\n%s started\n' "$provider" >> "$log"; then
    rm -f -- "$output/answer"
    exit 1
fi
if [ "$provider" = claude_code ]; then
    run_claude_code
else
    run_codex
fi
# A failed write ends the job with 1, so a line of the CLI's own never stands in for this one; the start line in the log tells it from a refusal.
printf '\n%s exited with %d\n' "$provider" "$?" >> "$log" || exit 1

# Not the CLI's status, which the log holds, so the CLI can never end the job with the code of a refused checkout.
exit 0
