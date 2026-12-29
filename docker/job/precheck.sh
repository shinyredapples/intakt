#!/bin/sh
# The builder's own check, mounted read-only into the build job: it repeats the refusals of the hand-back that plain git can decide in the clone, so the builder fixes them in the same session.
# Usage: sh /input/precheck.sh, in the clone itself (not a linked worktree, where PR.md is looked up elsewhere); build.sh exports INTAKT_BUILD_BRANCH and INTAKT_BUILD_BASE (the branch's commit before the session) for it.
# Prints one line per refusal and exits with 1, or prints "precheck clean" and exits with 0; exits with 2 when it cannot check.
# Every line is fixed text, the reason the orchestrator would give (PrecheckScriptTest pins each to its case), and nothing read from the clone, because the output goes back to the model.
# Advice only in the builder's own runs: the orchestrator's hand-back check reads the bundle itself and decides, so nothing reads the result of a run in the clone (the committed-head size form below is the one the orchestrator reads).
# With "size <target characters>" it measures the change instead (see review_size below), also before a commit or PR.md exists.
# With "size <target characters> <commit>" it measures that commit in the repository git finds (GIT_DIR), with no checkout: the orchestrator's hand-back check runs it on the accepted head in the project's mirror, so the builder and the check count alike.
set -u

# The review size of everything the checkout holds against main, so the builder sees while it works whether its change stays within the size target.
# It counts the characters of the diff as the review measures it (headers, context, marks and line ends), a word diff for .md files; the base is the commit where the branch left main (INTAKT_BUILD_MAIN), so a later main counts nothing.
# The index is a copy, so staged additions survive (an ignored file added with -f too) and the checkout's own index and files stay as they are.
review_size() {
    target="${1:-}"
    head="${2:-}"
    case "$target" in
        '' | *[!0-9]* | 0*) echo 'review size: the target is not a positive whole number of characters, so nothing was measured'; exit 2 ;;
    esac
    if [ -z "${INTAKT_BUILD_MAIN:-}" ]; then
        echo 'review size: main'"'"'s commit is not set, so nothing was measured'
        exit 2
    fi
    export GIT_NO_REPLACE_OBJECTS=1
    if [ -n "$head" ]; then
        # Only an object ID, because anything else could read as an option of git.
        case "$head" in
            *[!0-9a-f]*) echo 'review size: the commit is no object ID, so nothing was measured'; exit 2 ;;
        esac
        if ! git rev-parse --verify --quiet "$head^{commit}" > /dev/null 2>&1; then
            echo 'review size: the commit is not in the repository, so nothing was measured'
            exit 2
        fi
        tip="$head"
    elif ! top="$(git rev-parse --show-toplevel 2> /dev/null)" || ! cd "$top"; then
        echo 'review size: run it inside the checkout, so nothing was measured'
        exit 2
    else
        tip=HEAD
    fi
    if ! fork="$(git merge-base "$INTAKT_BUILD_MAIN" "$tip" 2> /dev/null)"; then
        echo 'review size: the checkout shares no commit with main, so nothing was measured'
        exit 2
    fi
    if ! scratch="$(mktemp -d "${TMPDIR:-/tmp}/review-size.XXXXXX")"; then
        echo 'review size: no scratch folder could be made, so nothing was measured'
        exit 2
    fi
    trap 'rm -rf "$scratch"' EXIT
    # --text, because an attribute that marks a path binary would hide its lines; -M, because the review renders a moved file as a rename; the prefixes and the word pattern are given, because the checkout's configuration and attributes could set others.
    # The object IDs keep the clone's default abbreviation, because the review reads them at the width of its own repository, so the count can differ by a few characters between clones.
    flags='--text --no-color --no-ext-diff --no-textconv -M --no-relative --src-prefix=a/ --dst-prefix=b/'
    if [ -n "$head" ]; then
        set -- "$fork" "$head"
    elif ! real="$(git rev-parse --path-format=absolute --git-path index 2> /dev/null)"; then
        echo 'review size: git could not read the change, so nothing was measured'
        exit 2
    else
        export GIT_INDEX_FILE="$scratch/index"
        if ! { if [ -f "$real" ]; then cp "$real" "$scratch/index"; else git read-tree HEAD > /dev/null 2>&1; fi; } \
            || ! git add --all -- . > /dev/null 2>&1; then
            echo 'review size: git could not read the change, so nothing was measured'
            exit 2
        fi
        set -- --cached "$fork"
    fi
    if ! git diff $flags "$@" -- ':(exclude)*.md' > "$scratch/code" 2> /dev/null \
        || ! git diff $flags --word-diff=plain --word-diff-regex='[^[:space:]]+' "$@" -- '*.md' > "$scratch/prose.raw" 2> /dev/null \
        || ! git -c core.quotePath=false diff $flags --name-status "$@" -- '*.md' > "$scratch/names" 2> /dev/null \
        || ! trimmed_prose "$scratch/prose.raw" "$scratch/names" > "$scratch/prose" \
        || ! code="$(characters "$scratch/code")" \
        || ! prose="$(characters "$scratch/prose")"; then
        echo 'review size: git could not read the change, so nothing was measured'
        exit 2
    fi
    total=$((code + prose))
    if [ "$total" -gt "$target" ]; then
        echo "review size: $total characters against main (code $code, prose $prose), above the target of $target"
        exit 1
    fi
    echo "review size: $total characters against main (code $code, prose $prose), at or below the target of $target"
    exit 0
}

# An unchanged line of a word diff longer than 400 characters counts as 403, the way the review trims it; headers, hunk headers and lines holding a word diff mark stay whole.
# Characters are counted as bytes that do not continue a UTF-8 sequence, because awks differ in whether length() counts characters or bytes.
trimmed_prose() {
    # A "diff --git" line opens a file only when it names a path the diff changed (from the name-status list): a word diff prints unchanged text with no marker, so the same words inside a document are content.
    LC_ALL=C awk -v names="$2" '
        BEGIN {
            short = sprintf("%403s", ""); gsub(/ /, "x", short)
            while ((getline entry < names) > 0) {
                parts = split(entry, field, "\t")
                if (parts == 2) { header["diff --git a/" field[2] " b/" field[2]] = 1 }
                else if (parts == 3) { header["diff --git a/" field[2] " b/" field[3]] = 1 }
            }
        }
        { line[NR] = $0 }
        END {
            for (n = 1; n <= NR; n++) {
                text = line[n]
                if (text in header) { hunk = 0; print text; continue }
                if (text ~ /^@@/) { hunk = 1; print text; continue }
                if (!hunk || index(text, "[-") || index(text, "-]") || index(text, "{+") || index(text, "+}")) { print text; continue }
                rest = text; continued = gsub(/[\200-\277]/, "", rest)
                if (length(text) - continued > 400) { print short } else { print text }
            }
        }
    ' "$1"
}

# The characters of a rendered diff, line ends included, counted in a UTF-8 locale so a character of several bytes counts once.
characters() {
    count="$(LC_ALL=C.UTF-8 wc -m < "$1")" || return 1
    count="$(printf '%s' "$count" | tr -d ' ')"
    case "$count" in
        '' | *[!0-9]*) return 1 ;;
    esac
    printf '%s\n' "$count"
}

if [ "${1:-}" = size ]; then
    review_size "${2:-}" "${3:-}"
fi

branch="${INTAKT_BUILD_BRANCH:-}"
base="${INTAKT_BUILD_BASE:-}"
if [ -z "$branch" ] || [ -z "$base" ]; then
    echo 'precheck: the session'"'"'s branch and starting commit are not set, so nothing was checked'
    exit 2
fi

if ! top="$(git rev-parse --show-toplevel 2> /dev/null)" || ! cd "$top"; then
    echo 'precheck: run it inside the checkout, so nothing was checked'
    exit 2
fi

# A replace ref of the clone would make git read another object's content under an ID; the bundle packs the objects themselves, so the check reads them too.
export GIT_NO_REPLACE_OBJECTS=1

refused=0
refuse() {
    printf '%s\n' "$1"
    refused=1
}

# --literally, because only the ID is compared here: a format git would not write is the hand-back's to judge.
ids_match() {
    printf '%s\n' "$1" | while read -r id; do
        type="$(git cat-file -t "$id" 2> /dev/null < /dev/null)" || exit 1
        actual="$(git cat-file "$type" "$id" 2> /dev/null < /dev/null | git hash-object --literally -t "$type" --stdin 2> /dev/null)" || exit 1
        [ "$actual" = "$id" ] || exit 1
    done
}

# The branch by its full name, because only refs/heads/<branch> is bundled, whatever the checkout is on.
# The ref is read without peeling it to its commit, which would read the object and fail on a damaged one as it does on a missing branch.
if ! head="$(git rev-parse --verify --quiet "refs/heads/$branch" 2> /dev/null)" || [ "$head" = "$base" ]; then
    refuse 'the build made no commit on the task'"'"'s branch'
# The head itself first, because every check below reads it and would fail on a damaged one with another line.
elif [ "$(git cat-file -t "$head" 2> /dev/null)" != commit ] || ! ids_match "$head"; then
    refuse 'the bundle holds a commit git would not write'
else
    fast_forward=1
    # Stricter than the hand-back on a first build, which accepts any start on main, because the builder is told to build on the branch as it received it.
    if ! git merge-base --is-ancestor "$base" "$head" 2> /dev/null \
        || [ -n "$(git rev-list --max-parents=0 --max-count=1 "$head" --not "$base" 2> /dev/null)" ]; then
        refuse 'the bundle is not a fast-forward of the pushed branch, or does not start on main before the first push'
        fast_forward=0
    fi
    # Every new merge commit is refused, because the script is not told whether the build was asked to merge main; the prompt of a build that was says so.
    if [ -n "$(git rev-list --min-parents=2 --max-count=1 "$head" --not "$base" 2> /dev/null)" ]; then
        refuse 'the bundle holds a merge commit, and no merge of main was asked'
    fi
    # Only a fast-forward has new objects to walk; a branch behind the start has none, and its one line already says what to fix.
    if [ "$fast_forward" -eq 1 ]; then
        # Git refuses to bundle a commit whose objects it cannot traverse, so walk them as the bundle does.
        # The pack is written to nowhere: packing reads every blob, so a corrupt one fails here as it would in the bundle.
        # Neither reading nor packing compares an object with its ID, so each new object is hashed again: one stored under another object's ID is left out of what the commit needs.
        if ! objects="$(git rev-list --objects --no-object-names "$head" --not "$base" 2> /dev/null)"; then
            refuse 'the bundle holds a commit git would not write'
        elif [ -n "$objects" ] && { ! printf '%s\n' "$objects" | git pack-objects --stdout > /dev/null 2>&1 || ! ids_match "$objects"; }; then
            refuse 'the bundle holds a commit git would not write'
        fi
    fi
fi

# A link is not handed back, because build.sh copies PR.md only when it is a regular file.
if [ ! -f PR.md ] || [ -L PR.md ]; then
    refuse 'the build wrote no pull request text to PR.md'
fi

if [ "$refused" -ne 0 ]; then
    exit 1
fi
echo 'precheck clean'
