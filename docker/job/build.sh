#!/bin/sh
# The build job's command: the builder works in a clone of its own, and only a bundle, the pull request text and the session's usage leave the job.
# Usage: build.sh <build clone> <prompt file> <branch> <model> <max turns> <allowance seconds> <gates at once> <tool time limit seconds> [<login gateway> <pass>]
# Copies the build clone's branches into TMPDIR, runs Claude Code or Codex there with the prompt on its input, then bundles the branch's new commits.
# With a login gateway (the address in the job's proxy that signs the CLI's requests in, docker/egress-proxy/login-gateway.mjs), the CLI sends its requests there with the pass as CLAUDE_CODE_OAUTH_TOKEN and gets no login of the image; a gateway without a pass ends the job with 5 before the session, logging 'the login gateway has no pass'.
# The account's login itself is nowhere in this job, because the commands of the session can read whatever the CLI can.
# The session sees the branch and its starting commit as INTAKT_BUILD_BRANCH and INTAKT_BUILD_BASE, which the builder's own check (precheck.sh, mounted at /input/precheck.sh) reads, and main's commit as INTAKT_BUILD_MAIN, which its size measure reads.
# Each of the session's tool calls may run up to <tool time limit seconds>, so the builder's own bin/check ends inside its call instead of going to the background.
# The builder's bin/check runs <gates at once> gates at the same time, a count the orchestrator hands over only when it is below what bin/check picks from the job's limits; when it is empty, INTAKT_GATE_SLOTS is left as the job's environment has it (unset unless the image sets it), so bin/check uses the job's limits (its CPUs and memory) to size its gates at once itself.
# The session ends at its turn limit, when the allowance is used up or when the orchestrator stops it with SIGUSR1, and the script outlives it, so what it committed before is still bundled.
# Writes build.log, usage.log (the id and usage of each of the session's messages), progress (the session's progress and fingerprints of its last tool calls and results while it runs), context.log (the context figures of a Claude Code session, after it), conversation.log (what the session's model said, after it), handback.bundle (only when the branch has new commits), pull-request.md (only when PR.md is a regular file the session wrote), question.json (only when QUESTION.json is a regular file the session wrote) and remainder.json (only when REMAINDER.json is a regular file the session wrote) into INTAKT_JOB_OUTPUT.
set -u

# The orchestrator's watch sends SIGUSR1 to end the session of a build that makes no progress; trapped from the start, because the signal must end the session only, never this script, which still bundles what the session committed.
# The orchestrator sends it again at each of its looks, so a signal that came before the session's group existed is not the last one.
# A stop counts only when its own kill ended a session whose leader was alive and not a zombie, read as the watchdog below reads it, because a leader that ended by itself (also by a SIGKILL from elsewhere, with the same status 137) was stopped by nothing.
# woke tells the wait for the session below that a stop came during it, so the session is waited for again.
session=''
stopped=0
killed=0
woke=0
live_leader() {
    while read -r leader_key leader_value; do
        case "$leader_key" in
            State:) case "$leader_value" in Z*) ;; *) return 0;; esac;;
            Threads:) [ "$leader_value" != 1 ]; return;;
        esac
    done 2> /dev/null < "/proc/$1/status"
    return 0
}
trap 'stopped=1; woke=1; [ -z "$session" ] || ! kill -0 "$session" 2>/dev/null || ! live_leader "$session" || ! kill -s KILL -- "-$session" 2>/dev/null || killed=1' USR1

source="$1"
prompt="$2"
branch="$3"
model="$4"
turns="$5"
allowance="$6"
gates="$7"
tool_time_limit="$8"
gateway="${9:-}"
pass="${10:-}"
# Claude Code unless an eleventh argument names codex, which runs only through a gateway and hands back no context figures.
cli="${11:-claude}"

output="${INTAKT_JOB_OUTPUT:-/output}"
clone="${TMPDIR:-/work}/clone"
log="$output/build.log"
usage="$output/usage.log"
context="$output/context.log"
conversation="$output/conversation.log"
# The CLI's stream of the session, in the work area and never in the output: it holds every tool result, and only what the filters below read from it leaves the job.
stream="${TMPDIR:-/work}/session.jsonl"
# Codex's own home and the session files it writes there, in the work area too, because they hold every tool result as well.
codex_home="${TMPDIR:-/work}/codex-home"
# Set only once the home is made, so no usage is read from a folder or a link that stood there before.
sessions=''
# Keeps the id and the four counts of each assistant record of the stream, one record per line, and drops everything else the stream holds.
# It runs twice: on the CLI's output while the session runs, each record written out whole and flushed at once, so a job killed during the session has already handed back what it spent,
# and on the stream's file after the session, which replaces whatever the output holds by then.
# The CLI writes each record as one line of compact JSON with its type first. The line is walked by its strings and brackets, so only the id and usage keys of the message itself are read,
# never a key of the same name in a tool input, wherever it stands; a count that is not a plain whole number is left out, so the reader reports the usage as malformed.
# A key it reads must follow { or , (whitespace aside), where JSON puts one, because a string after a missing comma is no key of the message; such a line is written as a record without an id.
# A line that ends before its record does is the session's cut and is not counted when it is the stream's last; with a line after it, it is written as a record without an id, and so is an assistant line past 64 MiB, so the reader reports malformed instead of counting that message as nothing.
usage_filter='
function record(s,    depth, c, key, outer, inner, id, has, n, out, at, last, before) {
    depth = 0
    has = 0
    last = ""
    split("", n)
    while (match(s, /[]["{}]/)) {
        c = substr(s, RSTART, 1)
        before = substr(s, 1, RSTART - 1)
        gsub(/[ \t\r]/, "", before)
        before = before == "" ? last : substr(before, length(before), 1)
        last = c
        if (c != "\"") {
            s = substr(s, RSTART + 1)
            depth += (c == "{" || c == "[") ? 1 : -1
            if (depth > 0) {
                continue
            }
            if (s != "") {
                return marker
            }
            out = id
            if (has) {
                out = out (out == "" ? "" : ",") "\"usage\":{"
                for (at = 1; at <= 4; at++) {
                    if (names[at] in n) {
                        out = out "\"" names[at] "\":" n[names[at]] ","
                    }
                }
                sub(/,$/, "", out)
                out = out "}"
            }
            return "{\"type\":\"assistant\",\"message\":{" out "}}"
        }
        s = substr(s, RSTART)
        if (!match(s, /^"([^"\\]|\\.)*"/)) {
            return ""
        }
        key = substr(s, 2, RLENGTH - 2)
        s = substr(s, RLENGTH + 1)
        if (substr(s, 1, 1) != ":") {
            continue
        }
        if (depth == 1) {
            outer = key
            inner = ""
        } else if (depth == 2 && outer == "message") {
            inner = key
            if ((key == "id" || key == "usage") && before !~ /^[{,]$/) {
                return marker
            }
            if (key == "id") {
                id = match(s, /^:"[A-Za-z0-9_-]+"[,}]/) ? "\"id\":" substr(s, 2, RLENGTH - 2) : ""
            } else if (key == "usage") {
                has = substr(s, 2, 1) == "{"
                split("", n)
            }
        } else if (depth == 3 && outer == "message" && inner == "usage" && key ~ /^(input_tokens|output_tokens|cache_read_input_tokens|cache_creation_input_tokens)$/) {
            if (before !~ /^[{,]$/) {
                return marker
            }
            if (match(s, /^:(0|[1-9][0-9]*)[,}]/)) {
                n[key] = substr(s, 2, RLENGTH - 2)
            } else {
                delete n[key]
            }
        }
    }
    return ""
}
BEGIN {
    marker = "{\"type\":\"assistant\",\"message\":{}}"
    split("input_tokens output_tokens cache_read_input_tokens cache_creation_input_tokens", names, " ")
}
live && NR == 1 && $0 == "" {
    print "" > "/dev/stderr"
    fflush("/dev/stderr")
    next
}
cut {
    cut = 0
    print marker
    fflush()
}
index($0, "{\"type\":\"assistant\"") != 1 || substr($0, 20, 1) !~ /[,}]/ {
    next
}
{
    line = length($0) > 67108864 ? marker : record($0)
    if (line == "") {
        cut = 1
        next
    }
    print line
    fflush()
}'
# Reads one JSON value of a record field by field, for the two filters below, because a record matched as text would take a tool result for a field of the message.
json_reader='
function blank(c) {
    return c == " " || c == "\t" || c == "\r" || c == "\n"
}
function skip(s, i) {
    while (blank(substr(s, i, 1))) {
        i++
    }
    return i
}
function after(s, i,    n, c, depth) {
    n = length(s)
    c = substr(s, i, 1)
    if (c != "\"" && c != "{" && c != "[") {
        while (i <= n && index(",:}] \t\r\n", substr(s, i, 1)) == 0) {
            i++
        }
        return i
    }
    depth = 0
    for (; i <= n; i++) {
        c = substr(s, i, 1)
        if (c == "\"") {
            for (i++; i <= n && (c = substr(s, i, 1)) != "\""; i++) {
                if (c == "\\") {
                    i++
                }
            }
            if (i > n) {
                return 0
            }
        } else if (c == "{" || c == "[") {
            depth++
        } else if (c == "}" || c == "]") {
            depth--
        }
        if (depth == 0) {
            return i + 1
        }
    }
    return 0
}
function parts(s, open, names, values,    shut, i, e, count) {
    split("", names)
    split("", values)
    shut = open == "{" ? "}" : "]"
    i = skip(s, 1)
    if (substr(s, i, 1) != open) {
        return -1
    }
    i = skip(s, i + 1)
    if (substr(s, i, 1) == shut) {
        return 0
    }
    for (count = 1; ; count++) {
        names[count] = ""
        if (open == "{") {
            e = after(s, i)
            if (substr(s, i, 1) != "\"" || e <= i) {
                return -1
            }
            names[count] = substr(s, i, e - i)
            i = skip(s, e)
            if (substr(s, i, 1) != ":") {
                return -1
            }
            i = skip(s, i + 1)
        }
        e = after(s, i)
        if (e <= i) {
            return -1
        }
        values[count] = substr(s, i, e - i)
        i = skip(s, e)
        if (substr(s, i, 1) == shut) {
            return count
        }
        if (substr(s, i, 1) != ",") {
            return -1
        }
        i = skip(s, i + 1)
    }
}
function member(s, name,    names, values, count, k) {
    count = parts(s, "{", names, values)
    for (k = 1; k <= count; k++) {
        if (names[k] == "\"" name "\"") {
            return values[k]
        }
    }
    return ""
}'
# Keeps the id and the four counts of each token_usage_record of Codex's session files, in the shape the usage filter above writes, because the orchestrator reads that one shape.
# From these files and not from the turn.completed event of its stream, because that event comes only when the session ends by itself, so a session cut or at a limit would count as nothing, and it leaves out what the session's sub-agents spent.
# Codex counts the cached and the newly cached tokens inside its input tokens, so they are taken off; a record without an id or with counts that cannot be right is written without them, so the reader reports malformed.
# A line that ends before its record does is the session's cut when it is its file's last, as in the usage filter.
codex_usage_filter="$json_reader"'
function counted(usage, name,    value) {
    value = member(usage, name)
    return value ~ /^(0|[1-9][0-9]*)$/ && value + 0 <= 1000000000000000 ? value + 0 : -1
}
function spent(payload,    id, usage, input, output, cached, stored) {
    id = member(payload, "response_id")
    usage = member(payload, "usage")
    input = counted(usage, "input_tokens")
    output = counted(usage, "output_tokens")
    cached = counted(usage, "cached_input_tokens")
    stored = counted(usage, "cache_write_input_tokens")
    if (id !~ /^"[A-Za-z0-9_-]+"$/ || input < 0 || output < 0 || cached < 0 || stored < 0 || input < cached + stored) {
        return marker
    }
    return "{\"type\":\"assistant\",\"message\":{\"id\":" id sprintf(",\"usage\":{\"input_tokens\":%.0f,\"output_tokens\":%.0f,\"cache_read_input_tokens\":%.0f,\"cache_creation_input_tokens\":%.0f}}}", input - cached - stored, output, cached, stored)
}
BEGIN {
    # In two parts, because find reads an empty pair of braces anywhere in its command as the place of the file names.
    marker = "{\"type\":\"assistant\",\"message\":{" "}}"
}
FNR == 1 {
    cut = 0
}
cut {
    cut = 0
    print marker
}
index(substr($0, 1, 256), "\"type\":\"token_usage_record\"") == 0 {
    next
}
parts($0, "{", names, values) < 0 {
    cut = 1
    next
}
member($0, "type") == "\"token_usage_record\"" {
    print spent(member($0, "payload"))
}'
# Put before the two filters below for a Codex session: turns each of its item events into the Claude Code record those filters read, so both CLIs' steps and conversations go through the same rules, and drops every other line.
# messages picks what is turned: the model's messages for the conversation, or the tool items for the steps, so neither filter reads the other's text.
# A command's call is its command line and its result the exit code and the output. Every other tool item is kept whole with its own id, because its event can leave out what the step did (a file change names only the file), so two of them never look the same: a pattern is missed, never made up.
# tool_call items are dropped, because they only wrap another item and name nothing but the tool.
codex_records='
function record_of(item, kind, started,    names, values, count, k, field, run, failed) {
    count = parts(item, "{", names, values)
    split("", field)
    for (k = 1; k <= count; k++) {
        field[names[k]] = values[k]
    }
    if (kind == "agent_message") {
        return field["\"text\""] ~ /^"/ ? "{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"text\",\"text\":" field["\"text\""] "}]}}" : ""
    }
    if (count < 1) {
        return ""
    }
    run = kind == "command_execution" && field["\"command\""] != "" && (started || (field["\"exit_code\""] != "" && field["\"aggregated_output\""] != ""))
    if (started) {
        return "{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"tool_use\"," (run ? "\"name\":\"Bash\",\"input\":{\"command\":" field["\"command\""] "}" : "\"name\":\"" kind "\",\"input\":" item) "}]}}"
    }
    failed = field["\"status\""] ~ /^"(failed|declined)"$/ ? "true" : "false"
    return "{\"type\":\"user\",\"message\":{\"content\":[{\"type\":\"tool_result\",\"content\":" (run ? "{\"exit_code\":" field["\"exit_code\""] ",\"output\":" field["\"aggregated_output\""] "}" : item) ",\"is_error\":" failed "}]}}"
}
substr($0, length($0)) != "}" || !match($0, /^[{]"type":"item[.](started|completed)","item":[{]"id":"[A-Za-z0-9_-]+","type":"[a-z_]+"/) {
    next
}
{
    kind = substr($0, 1, RLENGTH - 1)
    started = kind ~ /^[{]"type":"item[.]started"/
    sub(/^.*"/, "", kind)
    if ((kind == "agent_message") != messages + 0 || (kind == "agent_message" && started) || kind ~ /^(error|reasoning|todo_list|tool_call)$/) {
        next
    }
    $0 = record_of(member($0, "item"), kind, started)
    if ($0 == "") {
        next
    }
}
'
# Keeps the last 12 tool calls and tool results of the stream's end, for the actions part of the progress report below: it writes the text of each to its own numbered file in the folder it is given and prints its kind (call, result or error), oldest first.
# The text is taken field by field from the record's JSON, never by matching it as text: for a call the name and input of each tool_use block, for a result the content of each tool_result block and its is_error,
# so the ids, uuids, usage, time and durations around them never make the same step differ, while every argument inside a tool input, a uuid too, does.
# A Bash call's description is left out, because it says the same command in other words each time; every other tool's input is kept whole.
# The members of every object are sorted by name at every level, because the same call can come with its members in another order.
# They are sorted by merging and joined by halves, because a tool result can hold tens of thousands of blocks, and sorting by insertion or appending them one by one takes time that grows with their square.
# A record that cannot be read so is kept as it is, so it differs from every other step: a pattern is missed, never made up.
# A line that does not end in } is the one the CLI is still writing, and the first line is left out when the stream was longer than the part read, because it was cut.
steps_filter="$json_reader"'
function without(s, name,    names, values, count, k, kept) {
    count = parts(s, "{", names, values)
    if (count < 0) {
        return s
    }
    kept = ""
    for (k = 1; k <= count; k++) {
        if (names[k] != "\"" name "\"") {
            kept = kept (kept == "" ? "" : ",") names[k] ":" values[k]
        }
    }
    return "{" kept "}"
}
function sorted(names, values, count,    width, low, middle, high, a, b, k, spare, other) {
    for (width = 1; width < count; width *= 2) {
        for (low = 1; low <= count; low += 2 * width) {
            middle = low + width > count + 1 ? count + 1 : low + width
            high = low + 2 * width > count + 1 ? count + 1 : low + 2 * width
            a = low
            b = middle
            for (k = low; k < high; k++) {
                if (a < middle && (b >= high || names[a] <= names[b])) {
                    spare[k] = names[a]
                    other[k] = values[a++]
                } else {
                    spare[k] = names[b]
                    other[k] = values[b++]
                }
            }
        }
        for (k = 1; k <= count; k++) {
            names[k] = spare[k]
            values[k] = other[k]
        }
    }
}
function joined(names, values, from, to, object,    middle) {
    if (from == to) {
        return (object ? names[from] ":" : "") values[from]
    }
    middle = int((from + to) / 2)
    return joined(names, values, from, middle, object) "," joined(names, values, middle + 1, to, object)
}
function canonical(s,    names, values, count, k, c) {
    c = substr(s, skip(s, 1), 1)
    if (c != "{" && c != "[") {
        return s
    }
    count = parts(s, c, names, values)
    if (count < 0) {
        return s
    }
    if (count == 0) {
        return c (c == "{" ? "}" : "]")
    }
    for (k = 1; k <= count; k++) {
        values[k] = canonical(values[k])
    }
    if (c == "{") {
        sorted(names, values, count)
    }
    return c joined(names, values, 1, count, c == "{") (c == "{" ? "}" : "]")
}
function step(line,    blocks, none, count, k, type, input) {
    text = ""
    failed = 0
    count = parts(member(member(line, "message"), "content"), "[", none, blocks)
    for (k = 1; k <= count; k++) {
        type = member(blocks[k], "type")
        if (type == "\"tool_use\"") {
            input = member(blocks[k], "input")
            if (member(blocks[k], "name") == "\"Bash\"") {
                input = without(input, "description")
            }
            text = text "call " member(blocks[k], "name") " " canonical(input) "\n"
        } else if (type == "\"tool_result\"") {
            text = text "result " canonical(member(blocks[k], "content")) " " member(blocks[k], "is_error") "\n"
            if (member(blocks[k], "is_error") == "true") {
                failed = 1
            }
        }
    }
    if (text == "") {
        text = line
    }
}
function keep(kind,    at) {
    at = count % 12
    kinds[at] = kind
    texts[at] = $0
    lines[at] = NR
    count++
}
{
    read += length($0) + 1
}
substr($0, length($0)) != "}" {
    next
}
index($0, "{\"type\":\"assistant\"") == 1 && $0 ~ /[{,]"type":"tool_use"/ {
    keep("call")
    next
}
index($0, "{\"type\":\"user\"") == 1 && $0 ~ /[{,]"type":"tool_result"/ {
    keep("result")
}
END {
    written = 0
    for (n = count > 12 ? count - 12 : 0; n < count; n++) {
        at = n % 12
        if (lines[at] == 1 && read > bound) {
            continue
        }
        step(texts[at])
        written++
        printf "%s", text > (folder "/actions." written)
        close(folder "/actions." written)
        print (kinds[at] == "result" && failed ? "error" : kinds[at])
    }
}'
# Writes what the session's model said, for the account that continues the build after a vendor limit: the JSON string of each text block of its messages, one per line, oldest first.
# Text blocks only, because tool inputs and results must not leave the job; the newest up to the bound in all, because they say where the session stood, and a block past the bound alone is left out whole, since a cut could fall inside a JSON escape.
conversation_filter="$json_reader"'
BEGIN {
    first = 0
    last = 0
}
substr($0, length($0)) != "}" || index($0, "{\"type\":\"assistant\"") != 1 || $0 !~ /[{,]"type":"text"/ {
    next
}
{
    count = parts(member(member($0, "message"), "content"), "[", none, blocks)
    for (k = 1; k <= count; k++) {
        text = member(blocks[k], "type") == "\"text\"" ? member(blocks[k], "text") : ""
        if (text !~ /^"/ || length(text) >= bound) {
            continue
        }
        said[last++] = text
        bytes += length(text) + 1
        while (bytes > bound) {
            bytes -= length(said[first]) + 1
            delete said[first++]
        }
    }
}
END {
    for (k = first; k < last; k++) {
        print said[k]
    }
}'
# Writes the context figures of the stream after the session, so the context cost of a build can be read from its ledger row: what its first turn started with, and which tool results added the most.
# The format of the lines and the bytes counted are in docs/architecture/build-context.md.
# Tools and shapes are fixed labels, a name outside the list being other, and the shape is the program a command starts with after any cd and variable assignments in front of it, because arguments, paths and the results themselves must not leave the job.
# The line is split at its quotes, which awk does in one pass, because a tool result can be megabytes long and walking it a character at a time takes longer than the filter may run;
# of a string only its first 4 KiB are kept, since a name, an id or the start of a command is all that is read, and joining a long string piece by piece takes time that grows with its square.
context_filter='
function tool(name) {
    return name ~ /^(Agent|Bash|Edit|Glob|Grep|MultiEdit|NotebookEdit|Read|Skill|Task|TodoWrite|ToolSearch|WebFetch|WebSearch|Write)$/ ? name : "other"
}
function shape(command,    rest, word) {
    rest = command
    gsub(/\\[nrt]/, " ", rest)
    gsub(/\\\//, "/", rest)
    sub(/^[ \t]+/, "", rest)
    while (match(rest, /^cd [^ ;&|]+ *(&&|;) */) || match(rest, /^[A-Za-z_][A-Za-z0-9_]*=[^ ;&|]* +/)) {
        rest = substr(rest, RLENGTH + 1)
    }
    word = rest
    sub(/[ ;&|<>()].*$/, "", word)
    rest = substr(rest, length(word) + 1)
    sub(/^\.\//, "", word)
    if (word ~ /^(bin\/check|bin\/console|vendor\/bin\/(phpunit|phpstan|php-cs-fixer|rector))$/) {
        return word
    }
    sub(/^.*\//, "", word)
    if (word == "git") {
        sub(/^ +/, "", rest)
        sub(/[ ;&|<>()].*$/, "", rest)
        return rest ~ /^(add|commit|diff|grep|log|show|status)$/ ? "git-" rest : "git"
    }
    return word ~ /^(cat|composer|find|grep|head|loop-precheck|ls|php|rg|sed|tail|wc)$/ ? word : "other"
}
function block() {
    return depth >= 4 && key[1] == "message" && key[2] == "content" && kinds[3] == "[" && kinds[4] == "{"
}
function value(text, from, to) {
    if (depth == 2 && key[1] == "message" && key[2] == "id" && from) {
        id = text
    } else if (depth == 3 && key[1] == "message" && key[2] == "usage" && kinds[3] == "{" && !from && key[3] ~ /^(input_tokens|cache_read_input_tokens|cache_creation_input_tokens)$/ && text ~ /^(0|[1-9][0-9]*)$/) {
        counts[key[3]] = text
    } else if (depth == 4 && block()) {
        if (key[4] == "content") {
            bytes = from ? to - from + 1 : length(text)
        } else if (from && key[4] ~ /^(type|id|name|tool_use_id)$/) {
            field[key[4]] = text
        }
    } else if (depth == 5 && block() && key[4] == "input" && key[5] == "command" && from) {
        command = text
    }
}
function found(text, from, to) {
    if (kinds[depth] == "{" && wanted[depth]) {
        if (from) {
            key[depth] = text
            wanted[depth] = 0
        }
        return
    }
    value(text, from, to)
}
function opened(c, at) {
    if (depth == 4 && block() && key[4] == "content") {
        start = at
    }
    depth++
    kinds[depth] = c
    key[depth] = ""
    wanted[depth] = c == "{"
    if (depth == 4 && block()) {
        split("", field)
        command = ""
        bytes = 0
    }
}
function closed(at) {
    if (depth == 5 && block() && key[4] == "content") {
        bytes = at - start + 1
    }
    if (depth == 4 && block()) {
        ended()
    }
    depth--
}
function ended(    label) {
    if (kind == "assistant" && field["type"] == "tool_use" && field["id"] ~ /^[A-Za-z0-9_-]+$/) {
        calls[field["id"]] = tool(field["name"]) " " (field["name"] == "Bash" ? shape(command) : "-")
    } else if (kind == "user" && field["type"] == "tool_result") {
        label = "other -"
        if (field["tool_use_id"] != "" && field["tool_use_id"] in calls) {
            label = calls[field["tool_use_id"]]
            delete calls[field["tool_use_id"]]
        }
        results++
        total += bytes
        rank(bytes, label)
    }
}
function rank(size, label,    k) {
    if (top == 5 && size <= sizes[5]) {
        return
    }
    if (top < 5) {
        top++
    }
    for (k = top; k > 1 && sizes[k - 1] < size; k--) {
        sizes[k] = sizes[k - 1]
        labels[k] = labels[k - 1]
    }
    sizes[k] = size
    labels[k] = label
}
function walk(line,    n, p, k, at, len, inside, text, from, j, c, literal) {
    n = split(line, p, "\"")
    at = 1
    inside = 0
    depth = 0
    literal = ""
    for (k = 1; k <= n; k++) {
        len = length(p[k])
        if (inside) {
            if (length(text) < 4096) {
                text = text substr(p[k], 1, 4096 - length(text))
            }
            if (k < n && match(p[k], /\\+$/) && RLENGTH % 2 == 1) {
                text = length(text) < 4096 ? text "\"" : text
            } else if (k < n) {
                inside = 0
                found(text, from, at + len)
            }
        } else {
            for (j = 1; j <= len; j++) {
                c = substr(p[k], j, 1)
                if (index("{}[],:", c) == 0) {
                    if (c !~ /[ \t\r]/ && length(literal) < 64) {
                        literal = literal c
                    }
                    continue
                }
                if (literal != "") {
                    found(literal, 0, 0)
                    literal = ""
                }
                if (c == "{" || c == "[") {
                    opened(c, at + j - 1)
                } else if (c == "}" || c == "]") {
                    closed(at + j - 1)
                } else if (c == "," && kinds[depth] == "{") {
                    wanted[depth] = 1
                }
            }
            if (k < n) {
                inside = 1
                text = ""
                from = at + len
            }
        }
        at += len + 1
    }
}
substr($0, length($0)) != "}" {
    next
}
index($0, "{\"type\":\"assistant\"") == 1 {
    kind = "assistant"
    id = ""
    split("", counts)
    walk($0)
    if (!seen) {
        seen = 1
        first = id
    }
    if (id != "" && id == first) {
        turn = ("input_tokens" in counts && "cache_read_input_tokens" in counts && "cache_creation_input_tokens" in counts) ? sprintf("%.0f", counts["input_tokens"] + counts["cache_read_input_tokens"] + counts["cache_creation_input_tokens"]) : ""
    }
    next
}
index($0, "{\"type\":\"user\"") == 1 {
    kind = "user"
    walk($0)
}
END {
    printf "first_turn %s\nresults %.0f %.0f\n", turn == "" ? "-" : turn, results, total
    for (k = 1; k <= top; k++) {
        printf "largest %.0f %s\n", sizes[k], labels[k]
    }
}'
if [ "$cli" = codex ]; then
    steps_filter="$codex_records$steps_filter"
    conversation_filter="$codex_records$conversation_filter"
fi
# The only folders commands are looked up in after the session, because the builder can change files in any folder of the PATH the job starts with that it can write, such as a relative entry or one in HOME.
system_path=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

# Prints the command's absolute path in the system folders, and fails when it is missing there or when any part of the way to its file is, or lies in, a folder the builder can write (the clone, TMPDIR, HOME and the output folder), because the builder could change that part during the session.
# The way is walked one name at a time, as the kernel resolves it, so every link on it is seen: one in the middle of a chain, and one that stands for a folder of a later link's target, not only the path found and the file at the end.
# The path found is printed and not the file at the end, because a binary that serves several commands (such as BusyBox) picks the command by the name it is called with.
system_command() {
    found="$(PATH="$system_path"; command -v "$1" 2>/dev/null)" || return 1
    case "$found" in
        /*) ;;
        *) return 1 ;;
    esac
    # The names still to walk, and the real path walked so far, which holds no link.
    rest="${found#/}"
    at=''
    links=0
    while [ -n "$rest" ]; do
        part="${rest%%/*}"
        case "$rest" in
            */*) rest="${rest#*/}" ;;
            *) rest='' ;;
        esac
        case "$part" in
            '' | .) continue ;;
            ..)
                at="${at%/*}"
                continue
                ;;
        esac
        at="$at/$part"
        for writable in "$clone" "${TMPDIR:-/work}" "${HOME:-}" "$output"; do
            [ -n "$writable" ] || continue
            # Each folder as it is named and as its real path, because the walk compares real paths and a folder may be named through a link.
            for named in "$writable" "$(CDPATH='' cd -P -- "$writable" 2>/dev/null && pwd -P)"; do
                named="${named%/}"
                # Empty for the root folder, which holds every system folder and so is never the job's work area.
                [ -n "$named" ] || continue
                case "$at" in
                    "$named" | "$named"/*) return 1 ;;
                esac
            done
        done
        [ -L "$at" ] || continue
        # The kernel's own bound for the links of one path, so a chain it would refuse is refused here too.
        links=$((links + 1))
        [ "$links" -le 40 ] || return 1
        # A sentinel after the target, because command substitution drops trailing newlines and a target may end in one.
        link="$(PATH="$system_path"; readlink -- "$at" 2>/dev/null && printf x)" || return 1
        # Drop the sentinel and the one newline readlink prints, and no more.
        link="${link%x}"
        link="${link%?}"
        [ -n "$link" ] || return 1
        case "$link" in
            /*) at='' ;;
            *) at="${at%/*}" ;;
        esac
        rest="$link${rest:+/$rest}"
    done
    if [ ! -f "$at" ] || [ ! -x "$at" ]; then
        return 1
    fi
    printf '%s\n' "$found"
}

# Init and fetch instead of a clone, so the clone holds the build clone's branches and source refs and no remote.
prepare() {
    # Git's answer must be the name itself, so a name git expands, or one that reads as an option, never reaches the commands below.
    [ "$(git check-ref-format --branch "$branch")" = "$branch" ] \
        && format="$(git -C "$source" rev-parse --show-object-format)" \
        && git init --quiet --initial-branch="$branch" --object-format="$format" -- "$clone" \
        && git -C "$clone" fetch --quiet --no-tags --no-write-fetch-head --update-head-ok -- "$source" '+refs/heads/*:refs/heads/*' '+refs/source/*:refs/source/*' \
        && git -C "$clone" checkout --quiet --force "$branch" \
        && git -C "$clone" config user.name 'Intakt builder' \
        && git -C "$clone" config user.email 'builder@intakt.invalid'
}

if ! prepare > "$log" 2>&1; then
    exit 1
fi

# Bounded because the builder can leave state git waits on that is not a setting, such as a named pipe at a ref or at packed-refs, which would hold the slot until the job is timed out;
# a bundle of the branch's new commits takes seconds, and the limit stays far below the 600 seconds the job keeps for this script after the allowance.
bundle_time_limit=30
# The form the bundle step uses, tried before the session: an image whose timeout is missing or rejects it would otherwise spend the session and then lose its commits.
# Never an unbounded bundle instead, which would let the builder hold the slot again.
cd "$clone" || exit 1
# Both from the system folders and resolved before the session, because the bundle step runs them with the job's rights after the builder had the clone, TMPDIR, HOME and the output folder.
if ! bundle_timeout="$(system_command timeout)" || ! "$bundle_timeout" -k 5 "$bundle_time_limit" true >> "$log" 2>&1; then
    echo 'the image'"'"'s timeout cannot bound the bundle step' >> "$log"
    exit 1
fi
if ! bundle_git="$(system_command git)"; then
    echo 'the image'"'"'s git is not in its system folders' >> "$log"
    exit 1
fi
# Never without a gateway, because codex would then need a login file that every command of the session could read.
if [ "$cli" = codex ] && [ -z "$gateway" ]; then
    echo 'codex has no login gateway' >> "$log"
    exit 5
fi
# Checked before the session, because without the pass the gateway refuses every request of it.
if [ -n "$gateway" ]; then
    if [ -z "$pass" ]; then
        echo 'the login gateway has no pass' >> "$log"
        # A code of its own, because the orchestrator would read an empty output as a build that made no commit.
        exit 5
    fi
    # An API key, another login or another address of the image would win over the gateway.
    unset ANTHROPIC_API_KEY ANTHROPIC_AUTH_TOKEN ANTHROPIC_BASE_URL CLAUDE_CODE_OAUTH_TOKEN
    gateway_host="${gateway#*://}"
    gateway_host="${gateway_host%%:*}"
fi
# A home of its own, so no login or setting of the image is read; without -p, because mkdir then refuses a folder or a link that stands there already and could hold a login.
if [ "$cli" = codex ] && mkdir -m 700 -- "$codex_home" 2>> "$log"; then
    sessions="$codex_home/sessions"
fi
# The same for the awk that filters the usage after the session; without one the build still runs, and only its usage is not handed back.
usage_awk="$(system_command awk)" || usage_awk=''
# Some awks (mawk) read a pipe in blocks unless told otherwise, which would hold a record back until the next ones fill the block; an awk that knows no such option is run without it.
usage_awk_live=''
if [ -n "$usage_awk" ] && "$usage_awk" -W interactive 'BEGIN { exit }' < /dev/null > /dev/null 2>&1; then
    usage_awk_live='-W interactive'
fi

base="$(git rev-parse HEAD)"
# For the builder's own check (precheck.sh), which compares the branch with where the session started; the bundle step below reads the shell variable, never these.
INTAKT_BUILD_BRANCH="$branch"
INTAKT_BUILD_BASE="$base"
export INTAKT_BUILD_BRANCH INTAKT_BUILD_BASE
# Main's commit for the builder's size measure (precheck.sh size): the one branch of the build clone besides the task's, whatever its name, read before the session can move it; unset when there is not exactly one.
main_commits="$(git for-each-ref --format='%(objectname) %(refname)' refs/heads/ | while read -r ref_commit ref_name; do [ "$ref_name" = "refs/heads/$branch" ] || printf '%s\n' "$ref_commit"; done)"
if [ -n "$main_commits" ] && [ "$(printf '%s\n' "$main_commits" | wc -l)" -eq 1 ]; then
    INTAKT_BUILD_MAIN="$main_commits"
    export INTAKT_BUILD_MAIN
else
    unset INTAKT_BUILD_MAIN
fi
# Prints the hash of a file's bytes, and fails when it could not be taken or is empty, because an empty one would pass for a file the checkout did not hold.
# Hashed by sha256sum and not by git, because git's hash follows the clone's settings (its object format, its filters), which the builder can write.
hash_of() {
    taken="$(sha256sum 2>/dev/null < "$1")" && [ -n "$taken" ] && printf '%s\n' "$taken"
}
# The bytes of a PR.md and a QUESTION.json the checkout already holds, read before the session and kept in variables the builder cannot write:
# the checkout's bytes and not the commit's, because a checkout that converts line endings holds other bytes than the commit.
# A hash that could not be taken is no baseline, so it gets words no hash can equal and the file is not handed back.
unhashed='not hashed'
baseline_of() {
    if [ -f "$1" ] && [ ! -L "$1" ]; then
        hash_of "$1" || printf '%s\n' "$unhashed"
    fi
}
text_before="$(baseline_of PR.md)"
question_before="$(baseline_of QUESTION.json)"

# The same baseline for REMAINDER.json, the work the builder left out for size: a file the checkout already holds is not this session's remainder,
# and neither is a link or a folder it holds there, which has no bytes to hash and so gets words no hash can equal.
if [ -L REMAINDER.json ] || [ -d REMAINDER.json ]; then
    remainder_before='no regular file'
else
    remainder_before="$(baseline_of REMAINDER.json)"
fi

# The egress allowlist lets only the vendor's API through, so the CLI's telemetry and update checks would only fail.
CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1
export CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC
# The variable bin/check reads for its gates at once, because the job's command line is the only way the orchestrator reaches the session.
if [ -n "$gates" ]; then
    INTAKT_GATE_SLOTS="$gates"
    export INTAKT_GATE_SLOTS
fi
# The builder's bin/check prints only the lines of the gates that failed, because every tool result stays in the session's context for each later turn;
# its result line still names the full report, which holds every gate.
INTAKT_CHECK_FAILURES_ONLY=1
export INTAKT_CHECK_FAILURES_ONLY
# The CLI's default and its most for one command, both at the orchestrator's limit, so the builder gets that limit by default (it may still ask for less, or run a command in the background).
# Also passed as command-line settings, because the CLI applies the env of the clone's .claude/settings.json and .claude/settings.local.json after it starts,
# and only command-line settings rank above those files, so the clone cannot raise the limit.
BASH_DEFAULT_TIMEOUT_MS="$((tool_time_limit * 1000))"
BASH_MAX_TIMEOUT_MS="$BASH_DEFAULT_TIMEOUT_MS"
export BASH_DEFAULT_TIMEOUT_MS BASH_MAX_TIMEOUT_MS
# The gateway's address among them for the same reason: a clone whose settings name another address would send the session past the gateway, where its pass signs in to nothing.
session_settings="$(printf '{"env":{"BASH_DEFAULT_TIMEOUT_MS":"%s","BASH_MAX_TIMEOUT_MS":"%s"%s}}' "$BASH_DEFAULT_TIMEOUT_MS" "$BASH_MAX_TIMEOUT_MS" "${gateway:+,\"ANTHROPIC_BASE_URL\":\"$gateway\"}")"
# The CLI's output goes through a filter that copies it to the stream's file and writes each message's usage to the output as the session runs,
# because the runner kills a job at its deadline and still reads its output, and a session that long is the one whose usage must count.
# The filter is in a session of its own and not this script's child, so neither the watchdog's kill of the CLI's session nor a kill of this script ends it before it has written what the CLI logged; it ends when the CLI's output closes.
# The stream's file, the usage file and both pipes are opened here, and the pipes' names removed, before the builder exists, so the filter writes the files this script made whatever the builder puts at their paths,
# and the CLI is still this script's own child, with a status and a process group of its own.
# The first pipe carries the CLI's output; the second only closes when the filter and its commands have ended, which is how the script waits for them after the session.
# Should awk end early, a second one reads on to the end, so the CLI never writes into a pipe nobody reads. Without awk, tee, /dev/fd or a pipe the output goes to the file alone and only the filter after the session runs.
# Codex's output goes to the file alone too, because its usage is in its session files, which the progress reporter below filters while the session runs.
pipe="${TMPDIR:-/work}/session.pipe"
live=0
exec 8> "$stream"
if [ "$cli" = claude ] && [ -n "$usage_awk" ] && command -v tee > /dev/null 2>&1 && [ -e /dev/fd/8 ] && mkfifo -- "$pipe" "$pipe.ended" 2>> "$log"; then
    live=1
    # Opened for reading and writing first, because that open does not wait for the other end.
    exec 3<> "$pipe" 4< "$pipe" 5> "$pipe" 3>&-
    exec 3<> "$pipe.ended" 6> "$pipe.ended" 7< "$pipe.ended" 3>&-
    exec 9> "$usage"
    rm -f -- "$pipe" "$pipe.ended"
    (setsid sh -c 'tee /dev/fd/8 9>&- | { LC_ALL=C "$1" $2 -v live=1 "$3" 2>&1 >&9 8>&-; "$1" 0 8>&- 9>&-; }' filter "$usage_awk" "$usage_awk_live" "$usage_filter" <&4 >&6 2> /dev/null 4<&- 5>&- 6>&- 7<&- &)
    exec 4<&- 6>&- 9>&-
    # The CLI starts only once the filter has read an empty first line and answered on the second pipe (the live filter's standard error), or after 5 seconds,
    # so a record the CLI writes at once is not held up by a filter that is still starting.
    echo >&5
    "$bundle_timeout" -k 1 5 "$usage_awk" $usage_awk_live '{ exit }' <&7 > /dev/null 2>&1
else
    rm -f -- "$pipe" "$pipe.ended"
    exec 5>&8
fi
exec 8>&-
# In a session of its own, so the processes it leaves running can be ended with it. The gateway is for the CLI's session alone, so no command of this script after it is sent there.
# The job's proxy variables stand for every other host, and the gateway's is added to those reached without it, because Squid opens tunnels to the allowlist only.
(
    if [ -n "$gateway" ]; then
        export NO_PROXY="${NO_PROXY:+$NO_PROXY,}$gateway_host" no_proxy="${no_proxy:+$no_proxy,}$gateway_host"
    fi
    if [ "$cli" = codex ]; then
        # The provider is set on the command line, which ranks above every settings file.
        if [ -z "$sessions" ]; then
            echo 'codex got no new home of its own' >> "$log"
            exit 1
        fi
        export CODEX_HOME="$codex_home" INTAKT_GATEWAY_PASS="$pass"
        # Without --ephemeral, because the CLI then writes no session files, and only those hold what each request spent.
        exec setsid codex exec --json --ignore-user-config --dangerously-bypass-approvals-and-sandbox --model "$model" \
            --config 'model_provider="intakt"' --config 'model_providers.intakt.name="intakt"' --config "model_providers.intakt.base_url=\"$gateway/backend-api/codex\"" \
            --config 'model_providers.intakt.env_key="INTAKT_GATEWAY_PASS"' --config 'model_providers.intakt.wire_api="responses"' \
            --config 'web_search="disabled"' --config 'analytics.enabled=false' - < "$prompt" >&5 2>> "$log" 5>&- 7<&-
    fi
    if [ -n "$gateway" ]; then
        export ANTHROPIC_BASE_URL="$gateway" CLAUDE_CODE_OAUTH_TOKEN="$pass"
    fi
    exec setsid claude -p --model "$model" --max-turns "$turns" --output-format stream-json --verbose --dangerously-skip-permissions --settings "$session_settings" < "$prompt" >&5 2>> "$log" 5>&- 7<&-
) &
session=$!
# A stop that arrived before the session's id was known ends it now.
if [ "$stopped" -eq 1 ] && kill -s KILL -- "-$session" 2>/dev/null; then
    killed=1
fi
exec 5>&-
# A report of the session's progress for the orchestrator's watch, written into the output at once and then every 10 seconds while the session runs, because the bundle exists only once the session ended.
# Its first line fingerprints the content the branch changed since the session started: for each file git's raw diff names, in its order, the hash of its content at the branch's head with all whitespace removed, line breaks too, kept only when it differs from the same hash at the start, so a change of whitespace or blank lines is none while a moved line is one; empty for no change of content.
# The content, never the diff's lines without their positions, because moving a line within a file gives the same added and removed lines.
# Its second line says whether a command of the session runs: a process of the session other than the CLI itself, not a zombie and younger than the tool time limit,
# so a long check or test run is progress, and a process the builder left in the background stops counting once no tool call can still wait on it.
# Codex starts each command as the leader of a session of its own and keeps helpers in the CLI's session for as long as it runs, so for it a command is such a leader whose parent is in the CLI's session.
# The report reads the builder's clone and processes, so the builder can change or stop it, and the orchestrator takes it as figures the builder could forge: they can only delay the no-progress stop of its own build.
# In a session of its own with the system folders as its PATH and git bounded, as the bundle step is; a report that could not be taken is replaced by one with the last fingerprint reported and no command running, because a stale report would show a command that ended as still running, and the report is replaced by a rename, so the orchestrator never reads one half written.
# Its further lines are the actions: for each of the session's last 12 tool calls and results in the stream, oldest first, a line of its kind and git's hash of its text, read from at most the stream's last 4 MiB, so the watch sees a session stuck in a pattern.
# They are read before the second line and published in the same file, because a watch that read them from a file of their own could pair new actions with an older idle line while a check has started: a stuck pattern the check already broke would stop it.
# Hashes only, because the tool results must not leave the job; actions that could not be taken are left out, which shows no pattern.
# The builder can change the stream too, so forged actions can only stop its own build early, as hiding progress can.
# For Codex it also writes the session's usage so far before each report, because the watch counts a stop from it and a job killed during the session must have handed it back; a usage that could not be read leaves the last one.
# It reports only while this script runs, because a script killed before it ends the reporter would otherwise leave it running outside the container, as in the tests.
# A process's age is told by the start /proc gives it against the start of an awk run for the purpose, both in clock ticks of 100 a second (USER_HZ, fixed for user space), because /proc/uptime can count from another start in a container.
reporter=''
if [ -n "$usage_awk" ] && [ -r /proc/self/stat ]; then
    PATH="$system_path" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null setsid sh -c '
        git="$1" timeout="$2" awk="$3" base="$4" branch="$5" session="$6" limit="$7" work="$8" out="$9" script="${10}" stream="${11}" steps="${12}" sessions="${13}" spent="${14}"
        last=""
        bound=4194304
        usage() {
            [ -d "$sessions" ] || return 0
            LC_ALL=C "$timeout" -k 1 20 find "$sessions" -type f -name "*.jsonl" -exec "$awk" "$spent" {} + > "$out/usage.next" 2> /dev/null && mv -f -- "$out/usage.next" "$out/usage.log"
        }
        of_a_command() {
            [ -n "$sessions" ] || { [ "$3" = "$session" ]; return; }
            [ "$3" = "$1" ] || return 1
            parent=""
            read -r parent 2> /dev/null < "/proc/$2/stat" || [ -n "$parent" ] || return 1
            set -f
            set -- ${parent##*) }
            set +f
            [ "$4" = "$session" ]
        }
        actions() {
            "$timeout" -k 1 20 tail -c "$((bound + 1))" -- "$stream" 2> /dev/null | LC_ALL=C "$timeout" -k 1 20 "$awk" -v bound="$bound" -v folder="$work" "$steps" > "$work/actions.kinds" 2> /dev/null || return 1
            : > "$work/progress.actions" || return 1
            at=0
            while IFS= read -r kind; do
                at=$((at + 1))
                hash="$("$timeout" -k 1 20 "$git" hash-object --no-filters --stdin < "$work/actions.$at")" || return 1
                printf "%s %s\n" "$kind" "$hash" >> "$work/progress.actions" || return 1
            done < "$work/actions.kinds"
        }
        stripped() {
            case "$1" in
                *[!0]*) "$timeout" -k 1 20 "$git" cat-file blob "$1" > "$work/progress.blob" 2> /dev/null || return 1;;
                *) : > "$work/progress.blob" || return 1;;
            esac
            "$awk" '\''{ gsub(/[[:space:]]+/, ""); printf "%s", $0 }'\'' "$work/progress.blob" > "$work/progress.stripped" || return 1
            "$timeout" -k 1 20 "$git" hash-object --no-filters --stdin < "$work/progress.stripped"
        }
        report() {
            "$timeout" -k 1 20 "$git" diff --raw --no-abbrev --no-renames "$base" "refs/heads/$branch" -- > "$work/progress.raw" 2> /dev/null || return 1
            : > "$work/progress.text" || return 1
            while IFS= read -r entry; do
                path="${entry#*	}"
                set -f
                set -- ${entry%%	*}
                set +f
                case "$1:$2" in
                    *160000*) before="$3" after="$4";;
                    *) before="$(stripped "$3")" && after="$(stripped "$4")" || return 1;;
                esac
                [ "$before" = "$after" ] || printf "%s %s\n" "$after" "$path" >> "$work/progress.text" || return 1
            done < "$work/progress.raw"
            fingerprint=""
            if [ -s "$work/progress.text" ]; then
                fingerprint="$("$timeout" -k 1 20 "$git" hash-object --no-filters --stdin < "$work/progress.text")" || return 1
            fi
            command=idle
            now="$("$awk" '\''{ sub(/^.*\) /, ""); split($0, field, " "); print field[20] }'\'' /proc/self/stat)" || return 1
            case "${now:-x}" in *[!0-9]*) return 1;; esac
            for stat in /proc/[0-9]*/stat; do
                pid="${stat#/proc/}"
                pid="${pid%/stat}"
                [ "$pid" != "$session" ] || continue
                line=""
                read -r line 2> /dev/null < "$stat" || [ -n "$line" ] || continue
                set -f
                set -- ${line##*) }
                set +f
                case "${20:-x}" in *[!0-9]*) continue;; esac
                if [ "$1" != Z ] && [ $((now - ${20})) -lt $((limit * 100)) ] && of_a_command "$pid" "$2" "$4"; then
                    command=running
                    break
                fi
            done
            { printf "%s\n%s\n" "$fingerprint" "$command" && cat -- "$work/progress.actions"; } > "$out/progress.next" && mv -f -- "$out/progress.next" "$out/progress" || return 1
            last="$fingerprint"
        }
        while kill -0 "$script" 2> /dev/null; do
            usage || rm -f -- "$out/usage.next"
            actions || : > "$work/progress.actions"
            report || { printf "%s\nidle\n" "$last" > "$out/progress.next" && mv -f -- "$out/progress.next" "$out/progress"; }
            sleep 10
        done
    ' reporter "$bundle_git" "$bundle_timeout" "$usage_awk" "$base" "$branch" "$session" "$tool_time_limit" "${TMPDIR:-/work}" "$output" "$$" "$stream" "$steps_filter" "$sessions" "$codex_usage_filter" < /dev/null > /dev/null 2>&1 7<&- &
    reporter=$!
fi
# The allowance ends the session only, never this script, so a cut session still reaches the bundle below; the watchdog is in a session of its own too, so its sleep goes with it.
# It reports the cut by its exit status, not by a file, because the builder can write anywhere a file could be and so stop the kill or fake a cut.
# A TERM ends it without a cut only before it sends the kill: it then ends its own group, its sleep and itself, with a status that is no cut;
# it ignores TERM from before it sends the kill, so a watchdog that has cut still reports the cut when the TERM below reaches it.
# Its sleep runs in the background, because the shell runs a trap only once a command in the foreground has ended.
# It cuts only a session whose leader is alive and not a zombie (state Z in /proc, which kill -0 does not tell apart): a leader killed from elsewhere stays a zombie until the wait below reaps it,
# so a watchdog that wakes in between does not take a surviving child of that session for a cut. Without /proc the state cannot be read and the leader counts as alive.
# The state is read from the State line of /proc status and not from /proc stat, because the builder can give the leader a name with a line break and a state of its own after it,
# which status writes escaped on its Name line and stat writes as it is, ahead of the real state.
# A leader thread that ended while another thread of its process still runs shows state Z too, so the leader counts as a zombie only when its Threads line, which follows State, also says 1.
setsid sh -c 'zombie() { z=; while read -r key value; do case "$key" in State:) case "$value" in Z*) z=1;; *) return 1;; esac;; Threads:) [ -n "$z" ] && [ "$value" = 1 ]; return;; esac; done < "/proc/$1/status"; return 1; }; trap '\''kill -s KILL 0'\'' TERM; sleep "$1" & wait "$!" && trap "" TERM && kill -0 "$2" && ! zombie "$2" && kill -s KILL -- "-$2"' watchdog "$allowance" "$session" > /dev/null 2>&1 7<&- &
watchdog=$!
woke=0
wait "$session"
status=$?
# A trapped stop ends the wait before the session has ended, so the session is waited for again for its own status, also when the shell has reaped it in between, since a wait then still returns the status the shell kept;
# a wait for a session an earlier wait already returned gives 127, and the earlier status is the session's own (the stop then came after the session ended).
while [ "$woke" -eq 1 ]; do
    woke=0
    wait "$session"
    again=$?
    [ "$again" -ne 127 ] || break
    status=$again
done
# A stop counts only when its kill ended the session, so also with the SIGKILL's status 137.
session_stopped=0
if [ "$killed" -eq 1 ] && [ "$status" -eq 137 ]; then
    session_stopped=1
fi
# The report ends with the session; before setsid has run the reporter has no group yet, and killing its process then ends it before it reported.
if [ -n "$reporter" ]; then
    kill -s KILL -- "-$reporter" 2>/dev/null || kill -s KILL "$reporter" 2>/dev/null
    wait "$reporter" 2>/dev/null
fi
# Every command from here on is looked up in the system folders only, because the builder may have planted one of the same name in a folder of the PATH the job started with.
PATH="$system_path"
export PATH
if [ "$status" -ne 137 ]; then
    # The watchdog's kill always ends the session with 137, so any other status rules out a cut; its group exists only once setsid has run, which a session that ends at once can beat, so the kill is tried again.
    for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
        kill -s KILL -- "-$watchdog" 2>/dev/null && break
        sleep 0.1
    done
else
    # Status 137 does not rule out a cut (the watchdog's own kill gives it), but a SIGKILL from elsewhere (such as the out-of-memory killer) gives it too, so the watchdog is asked to stop instead of waited out for the rest of the allowance; one that has already cut ignores the TERM.
    kill -s TERM "$watchdog" 2>/dev/null
fi
wait "$watchdog" 2>/dev/null
cut=$?

# A process the builder leaves running could write into the output after the cleanup below, so none is left.
# In the container this script is the first process of the job's own process namespace, so every other process there is the builder's,
# also one that left the session; elsewhere, as in the tests, only the session can be told apart from the user's other processes.
# The session first, so the CLI's output closes and the filter ends by itself, having copied all of it; the wait is bounded, because a process that left the session can hold that output open, and in the container the kill below then ends the filter with it.
kill -s KILL -- "-$session" 2>/dev/null
if [ "$live" -eq 1 ]; then
    "$bundle_timeout" -k 1 5 "$usage_awk" 0 <&7 > /dev/null 2>&1
    exec 7<&-
fi
if [ "$$" -eq 1 ]; then
    kill -s KILL -1 2>/dev/null
fi

# A folder the builder left may hold folders it took the permissions away from, which a recursive removal cannot empty, so each folder in it gets them back first.
# Folders only, because a file there may be a hard link to a file elsewhere, whose mode chmod would change too; find follows no link, which chmod would.
# Each folder is changed before find reads it, so one it may not read is opened afterwards.
restore_folders() {
    find "$1" -type d -exec chmod u+rwx -- {} \;
}

# The builder can write to the output folder too, and take its permissions away, so its access is restored before the log is written again.
# chmod follows a link, so a link the builder left is removed below without being touched.
chmod u+rwx -- "$output"
# A named pipe or a link in the log's place would make the first append wait or write elsewhere, and a log the script may not write would fail it, so the log is started again, without what the builder replaced.
if [ ! -f "$log" ] || [ -L "$log" ] || [ ! -w "$log" ]; then
    if [ -d "$log" ] && [ ! -L "$log" ]; then
        restore_folders "$log"
    fi
    rm -rf -- "$log"
    # A removal that did not remove leaves the pipe or the link in place, and the append below would wait on it or write through it, so the place is checked and not the removal's status; -e is false for a link to nothing.
    if [ -e "$log" ] || [ -L "$log" ]; then
        echo 'the build log could not be started again' >&2
        exit 3
    fi
fi
# Every later line goes to the log, and a redirection that fails skips its command, the bundle's too, so a log that cannot be written ends the job with the code the orchestrator reads as no result instead of a build without commits.
# The reason goes to the job's standard error, the only log left to write, for whoever reads the container's log; the runner keeps none of it, because the builder can write there too,
# and refuses an output that holds anything but files, so the build's outcome carries the runner's own reason instead, which names what stands in the log's place.
if ! printf '%s exited with %d\n' "$cli" "$status" >> "$log"; then
    echo 'the build log could not be started again' >&2
    exit 3
fi
if [ "$cut" -eq 0 ]; then
    printf '%s cut after %d seconds, its commits are kept\n' "$cli" "$allowance" >> "$log"
fi
if [ "$session_stopped" -eq 1 ]; then
    echo "$cli stopped by the orchestrator, its commits are kept" >> "$log"
fi

# The builder can write git's global and system settings too, for example an include that waits on a pipe or runs a command, so git no longer reads them.
GIT_CONFIG_GLOBAL=/dev/null
GIT_CONFIG_NOSYSTEM=1
export GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM
# Git finds its repository by searching upward from a folder whose .git it cannot use, and the builder can make one in the work area above the clone,
# so the repository is named: relative, because the builder could put a link at the clone's path, never in place of the folder this script is in.
GIT_DIR=.git
GIT_WORK_TREE=.
export GIT_DIR GIT_WORK_TREE
# The same for the clone's own settings, which git reads in the clone, so they are replaced by the script's, written without git, which would read them;
# the format is the one read before the session, a commondir file would point git at another folder's settings, and a HEAD git cannot read would make .git no repository.
replace_settings() {
    # A link at .git would take the removal and the new files outside the clone, and the builder can take the permissions away too.
    if [ ! -d .git ] || [ -L .git ]; then
        echo '.git is not a folder of the clone' >&2
        return 1
    fi
    chmod u+rwx -- .git || return 1
    # Alternates tell git where else to read objects, so they are settings too; a link on their path would take the removal outside the clone.
    for folder in .git/objects .git/objects/info; do
        if [ -L "$folder" ]; then
            echo "$folder is not a folder of the clone" >&2
            return 1
        fi
        if [ -d "$folder" ]; then
            chmod u+rwx -- "$folder" || return 1
        fi
    done
    rm -rf -- .git/config .git/commondir .git/HEAD .git/objects/info/alternates .git/objects/info/http-alternates || return 1
    printf 'ref: refs/heads/%s\n' "$branch" > .git/HEAD || return 1
    if [ "$format" = sha1 ]; then
        printf '[core]\n\trepositoryformatversion = 0\n\tbare = false\n' > .git/config
    else
        printf '[core]\n\trepositoryformatversion = 1\n\tbare = false\n[extensions]\n\tobjectformat = %s\n' "$format" > .git/config
    fi
}
settings_replaced=1
if ! replace_settings >> "$log" 2>&1; then
    settings_replaced=0
fi

# Only what this script writes after the session is handed back.
for planted in "$output/pull-request.md" "$output/handback.bundle" "$output/question.json" "$output/remainder.json" "$usage" "$context" "$conversation"; do
    if [ -d "$planted" ] && [ ! -L "$planted" ]; then
        restore_folders "$planted"
    fi
done
rm -rf -- "$output/pull-request.md" "$output/handback.bundle" "$output/question.json" "$output/remainder.json" "$usage" "$context" "$conversation"

# The orchestrator reads this exit code as no result, because a planted file left here would otherwise be handed back.
if [ -e "$output/pull-request.md" ] || [ -L "$output/pull-request.md" ] \
    || [ -e "$output/handback.bundle" ] || [ -L "$output/handback.bundle" ] \
    || [ -e "$output/question.json" ] || [ -L "$output/question.json" ] \
    || [ -e "$output/remainder.json" ] || [ -L "$output/remainder.json" ] \
    || [ -e "$usage" ] || [ -L "$usage" ] \
    || [ -e "$context" ] || [ -L "$context" ] \
    || [ -e "$conversation" ] || [ -L "$conversation" ]; then
    echo 'the output folder could not be cleared' >> "$log"
    exit 3
fi

# Before the bundle and whatever becomes of it, because a session that hands back nothing still spent its tokens; filtered again from the file, so what the builder wrote into the output during the session is not what is handed back.
# Bounded like the bundle, because the builder wrote the stream; a filter that failed or was cut may have written only part of the usage, which would count less than the session spent, so none is handed back then.
# Only a regular file is read, because the builder could have put a link or a named pipe in the stream's place or among Codex's session files; none of its processes is left to swap it now.
filtered_usage() {
    if [ "$cli" = codex ]; then
        LC_ALL=C "$bundle_timeout" -k 5 "$bundle_time_limit" find "$sessions" -type f -name '*.jsonl' -exec "$usage_awk" "$codex_usage_filter" {} +
    else
        [ -f "$stream" ] && [ ! -L "$stream" ] && LC_ALL=C "$bundle_timeout" -k 5 "$bundle_time_limit" "$usage_awk" "$usage_filter" < "$stream"
    fi
}
if [ "$cli" = codex ] && [ -z "$sessions" ]; then
    echo 'no usage is handed back: codex did not run' >> "$log"
elif [ -z "$usage_awk" ]; then
    echo 'no usage is handed back: the image'"'"'s awk is not in its system folders' >> "$log"
elif ! filtered_usage > "$usage" 2>> "$log"; then
    printf 'no usage is handed back: the session'"'"'s %s could not be filtered\n' "$([ "$cli" = codex ] && echo files || echo stream)" >> "$log"
    rm -f -- "$usage"
    if [ -e "$usage" ] || [ -L "$usage" ]; then
        echo 'the output folder could not be cleared' >> "$log"
        exit 3
    fi
fi

# The context figures come from the same stream, after the usage and under the same bounds; a filter that failed or was cut may have seen only part of the stream, so none are handed back then.
# For Claude Code only, because Codex's events name neither the context of its first turn nor the tool behind each result.
if [ "$cli" = claude ] && [ -n "$usage_awk" ] && [ -f "$stream" ] && [ ! -L "$stream" ] \
    && ! LC_ALL=C "$bundle_timeout" -k 5 "$bundle_time_limit" "$usage_awk" "$context_filter" < "$stream" > "$context" 2>> "$log"; then
    echo 'no context figures are handed back: the session'"'"'s stream could not be filtered' >> "$log"
    rm -f -- "$context"
    if [ -e "$context" ] || [ -L "$context" ]; then
        echo 'the output folder could not be cleared' >> "$log"
        exit 3
    fi
fi

# The conversation comes from the same stream under the same bounds, at every end, because only the orchestrator knows whether a vendor limit ended the session; one cut by the filter's own end is not handed back.
if [ -n "$usage_awk" ] && [ -f "$stream" ] && [ ! -L "$stream" ] \
    && ! LC_ALL=C "$bundle_timeout" -k 5 "$bundle_time_limit" "$usage_awk" -v bound=65536 -v messages=1 "$conversation_filter" < "$stream" > "$conversation" 2>> "$log"; then
    echo 'no conversation is handed back: the session'"'"'s stream could not be filtered' >> "$log"
    rm -f -- "$conversation"
    if [ -e "$conversation" ] || [ -L "$conversation" ]; then
        echo 'the output folder could not be cleared' >> "$log"
        exit 3
    fi
fi

# Hands back a file of the checkout, given its baseline and its name in the output, only when the session wrote it or changed its bytes, because one the checkout already held is not this builder's.
# The same sha256sum of the file's bytes as before the session, so no git setting the builder wrote in the clone reaches the comparison.
# A hash that fails after the session is no change either, because only a hash that was taken can show other bytes.
# The failed baseline is logged whether or not the file is still there, because the builder can remove it.
# A link is not followed, because it could point the text at any file the job can read.
hand_back() {
    if [ "$2" = "$unhashed" ]; then
        printf '%s is not handed back: it could not be hashed before the session\n' "$1" >> "$log"
    elif [ -f "$1" ] && [ ! -L "$1" ]; then
        if ! after="$(hash_of "$1")"; then
            printf '%s is not handed back: it could not be hashed after the session\n' "$1" >> "$log"
        elif [ "$after" != "$2" ]; then
            cp "$1" "$output/$3"
        fi
    fi
}
# An old description must not pass for this build's, because a session cut before it wrote one would then look finished.
hand_back PR.md "$text_before" pull-request.md
# The question says the builder stopped to ask instead of building.
hand_back QUESTION.json "$question_before" question.json

# The remainder against its own baseline, but one that cannot be collected ends the job with a code of its own and no bundle,
# because the orchestrator would read a missing file as no remainder, push the smaller change and lose the work left out.
remainder_lost() {
    printf 'REMAINDER.json is not handed back: %s\n' "$1" >> "$log"
    rm -f -- "$output/remainder.json"
    exit 4
}
# Not next to a question, because the orchestrator then takes the question alone, and a lost remainder must not cost it.
if [ ! -f "$output/question.json" ] && { [ -e REMAINDER.json ] || [ -L REMAINDER.json ]; }; then
    if [ "$remainder_before" = "$unhashed" ]; then
        remainder_lost 'it could not be hashed before the session'
    elif [ -L REMAINDER.json ] || [ ! -f REMAINDER.json ]; then
        [ "$remainder_before" = 'no regular file' ] || remainder_lost 'it is not a regular file'
    elif ! remainder_after="$(hash_of REMAINDER.json)"; then
        remainder_lost 'it could not be hashed after the session'
    elif [ "$remainder_after" != "$remainder_before" ] && ! cp REMAINDER.json "$output/remainder.json" 2> /dev/null; then
        remainder_lost 'it could not be copied'
    fi
fi

# Settings the script could not replace may still be the builder's, which git would read, so no git command runs then.
if [ "$settings_replaced" -eq 0 ]; then
    echo 'no bundle is handed back: the clone'"'"'s git settings could not be replaced' >> "$log"
    exit 0
fi

# The kill follows the TERM, so a git that does not end on TERM is still ended; the short option, because a project's image may carry a timeout (such as BusyBox's) that has no long one.
# The branch by its full name, so a branch the builder checked out instead is never what is handed back; git refuses an empty bundle.
"$bundle_timeout" -k 5 "$bundle_time_limit" "$bundle_git" bundle create --quiet "$output/handback.bundle" "refs/heads/$branch" "^$base" >> "$log" 2>&1
bundled=$?
# 124 is timeout's status for a cut, 137 its status once the kill was needed, and 143 that of a timeout that reports the status of the git its TERM ended instead of its own;
# the builder's processes are gone by now, so only the limit sends git these signals.
if [ "$bundled" -eq 124 ] || [ "$bundled" -eq 137 ] || [ "$bundled" -eq 143 ]; then
    printf 'no bundle is handed back: git bundle create was cut after %d seconds\n' "$bundle_time_limit" >> "$log"
fi
if [ "$bundled" -ne 0 ]; then
    # What a failed or cut bundle left is not the branch, so it is not handed back either; a killed git leaves its lock file too.
    rm -f -- "$output/handback.bundle" "$output/handback.bundle.lock"
    if [ -e "$output/handback.bundle" ] || [ -L "$output/handback.bundle" ]; then
        echo 'the output folder could not be cleared' >> "$log"
        exit 3
    fi
fi

# Not the CLI's status, which the log holds, so the CLI can never end the job with the code that means an output not cleared.
exit 0
